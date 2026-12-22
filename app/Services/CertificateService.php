<?php

namespace App\Services;

use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\UserRole;
use App\Mail\CertificateReleased;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\FieldOffice;
use App\Models\Letterhead;
use App\Models\Signatory;
use App\Models\TrainingAssignment;
use App\Models\User;
use App\Notifications\CertificateDecided;
use App\Notifications\CertificatePendingApproval;
use App\Notifications\CertificateReissued;
use App\Notifications\MemberCertificateDecided;
use App\Support\BrandedQrCode;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\Fpdi;
use Throwable;

class CertificateService
{
    /** What serving on an examination day earns (spec 3.1); both wait for approval. */
    public const EXAM_DAY = [CertificateType::Appearance, CertificateType::Appreciation];

    /** Idempotent, so every route that records exam attendance can call it. */
    public function queueForExamDay(ExamAssignment $assignment, User $requestedBy): void
    {
        foreach (self::EXAM_DAY as $type) {
            $this->generatePending($type, $assignment, $requestedBy);
        }
    }

    /**
     * Take back what recording attendance queued, when that attendance is undone.
     *
     * Only the ones still awaiting approval: a released certificate has a
     * number and has already been emailed to the member, and deleting the row
     * would not unsend it. Those are counted and reported instead, so nobody is
     * told the undo was clean when it was not. A Designation Order comes from
     * the assignment, not from attendance, so it is never touched.
     *
     * @return array{withdrawn: int, kept: int}
     */
    public function withdrawAttendanceCertificates(ExamAssignment|TrainingAssignment $source): array
    {
        $certificates = Certificate::where('certifiable_type', $source::class)
            ->where('certifiable_id', $source->id)
            ->where('type', '!=', CertificateType::DesignationOrder)
            ->get();

        [$pending, $issued] = $certificates->partition(
            fn (Certificate $certificate) => $certificate->status === CertificateStatus::Pending,
        );

        // One at a time, through the model, so Auditable records each removal.
        $pending->each(fn (Certificate $certificate) => $certificate->delete());

        return ['withdrawn' => $pending->count(), 'kept' => $issued->count()];
    }

    /**
     * Queue a certificate for approval. Idempotent per (type, source record):
     * re-scans never create duplicates. Types with no approver (currently
     * only Completion — spec 3.2) are released immediately instead of ever
     * touching Pending: nobody holds `decide()` rights for a null approver
     * role, so leaving one pending would strand it forever.
     */
    public function generatePending(
        CertificateType $type,
        ExamAssignment|TrainingAssignment $source,
        User $requestedBy,
        bool $quietly = false,
    ): Certificate {
        $certificate = Certificate::firstOrCreate([
            'type' => $type,
            'certifiable_type' => $source::class,
            'certifiable_id' => $source->id,
        ], [
            'member_id' => $source->member_id,
            'field_office_id' => $source->field_office_id,
            'testing_center_id' => $source->testing_center_id,
            'status' => CertificateStatus::Pending,
            'requested_by' => $requestedBy->id,
        ]);

        if (! $certificate->wasRecentlyCreated) {
            return $certificate;
        }

        if (! $type->needsApproval()) {
            return $this->release($certificate, $requestedBy, $quietly);
        }

        if (! $quietly) {
            $this->notifyApprovers($certificate);
        }

        return $certificate;
    }

    /**
     * Approve + electronically release: snapshot the current signatory (later
     * signatory changes never touch issued certificates — spec 2.3), mint the
     * certificate number, render the PDF, email it, and mark it released so it
     * appears in the member's account.
     *
     * `$quietly` releases into the account with no email and no bell
     * notifications — for settling the legacy backlog at cutover, where
     * thousands of months-old certificates would otherwise flood inboxes.
     */
    public function release(Certificate $certificate, User $approver, bool $quietly = false): Certificate
    {
        $signatory = $this->signatoryFor($certificate);

        $certificate->update([
            'status' => CertificateStatus::Released,
            'certificate_no' => $this->mintNumber($certificate),
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'signatory_name' => $signatory?->name,
            'signatory_position' => $signatory?->position,
            // Snapshotted like name/position: replacing a signatory's uploaded
            // image must never re-sign certificates already issued.
            'signatory_signature_path' => $signatory?->signature_path,
            'released_at' => now(),
            // No PDF is saved: it is built when asked for (see pdf()).
            'letterhead_id' => Letterhead::active()?->id,
        ]);

        if ($quietly) {
            return $certificate;
        }

        $member = $certificate->member;
        if ($member?->email) {
            Mail::to($member->email)->send(new CertificateReleased($certificate));
        }

        $this->notifyRequester($certificate);
        $this->notifyMember($certificate);

        return $certificate;
    }

    /**
     * Bulk re-sign: swap the signatory on an already-released certificate and
     * regenerate its PDF, without touching certificate_no/status/released_at.
     * Ported from bulk-resign-certificates.php. Unlike the legacy version,
     * every certificate type is supported — the unified Blade template has no
     * per-type PDF-overlay geometry to account for.
     */
    public function resign(Certificate $certificate, Signatory $signatory): Certificate
    {
        // Before the update: a saved copy bears the superseded signatory.
        $this->discardSavedPdf($certificate);

        $certificate->update([
            'signatory_name' => $signatory->name,
            'signatory_position' => $signatory->position,
            'signatory_signature_path' => $signatory->signature_path,
        ]);

        return $certificate;
    }

    /**
     * Move a released certificate onto the current letterhead, without
     * changing its certificate_no/status/signatory (see
     * `certificates:regenerate-pdfs`).
     */
    public function regeneratePdf(Certificate $certificate, bool $notifyMember = true): Certificate
    {
        $this->discardSavedPdf($certificate);

        $certificate->update(['letterhead_id' => Letterhead::active()?->id]);

        // The member's copy has changed under them; nothing else tells them.
        if ($notifyMember) {
            $this->notifyMemberOfReissue($certificate);
        }

        return $certificate;
    }

    /** The certificate's PDF: the saved copy where one exists, otherwise built now. */
    public function pdf(Certificate $certificate): string
    {
        return $this->hasSavedPdf($certificate)
            ? Storage::disk('local')->get($certificate->pdf_path)
            : $this->renderBytes($certificate);
    }

    /**
     * Save released certificates to disk before the record they are built from
     * is deleted — without it they could no longer be produced.
     *
     * @param  class-string  $sourceClass
     * @param  iterable<int>  $sourceIds
     */
    public function keepCopies(string $sourceClass, iterable $sourceIds): void
    {
        Certificate::where('certifiable_type', $sourceClass)
            ->whereIn('certifiable_id', collect($sourceIds))
            ->where('status', CertificateStatus::Released)
            ->get()
            ->reject(fn (Certificate $certificate) => $this->hasSavedPdf($certificate))
            ->each(function (Certificate $certificate) {
                $path = "certificates/{$certificate->certificate_no}.pdf";
                Storage::disk('local')->put($path, $this->renderBytes($certificate));
                $certificate->update(['pdf_path' => $path]);
            });
    }

    private function hasSavedPdf(Certificate $certificate): bool
    {
        return $certificate->pdf_path && Storage::disk('local')->exists($certificate->pdf_path);
    }

    /** A saved copy is now out of date: keep it in history, then stop serving it. */
    private function discardSavedPdf(Certificate $certificate): void
    {
        if ($this->hasSavedPdf($certificate)) {
            Storage::disk('local')->move(
                $certificate->pdf_path,
                "certificates/history/{$certificate->certificate_no}-".now()->format('Ymd-His').'.pdf',
            );
        }

        $certificate->update(['pdf_path' => null]);
    }

    private function notifyMemberOfReissue(Certificate $certificate): void
    {
        $certificate->loadMissing('member.user');

        $certificate->member?->user?->notify(new CertificateReissued($certificate));
    }

    public function disapprove(Certificate $certificate, User $approver, string $remarks): Certificate
    {
        $certificate->update([
            'status' => CertificateStatus::Disapproved,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'disapproval_remarks' => $remarks,
        ]);

        $this->notifyRequester($certificate);
        $this->notifyMember($certificate);

        return $certificate;
    }

    /**
     * Bell-notify the certificate type's approver role (FO-scoped for Field
     * Director), plus both region-wide fallback approvers.
     *
     * ESD Admin is included because CertificatePolicy::decide() grants them
     * approval rights for every type region-wide — leaving them off this list
     * made them a fallback who never learns there is anything to fall back on.
     */
    private function notifyApprovers(Certificate $certificate): void
    {
        $approverRoles = $certificate->type->approverRoles();

        if ($approverRoles === []) {
            return;
        }

        $recipients = User::query()
            ->where(function ($query) use ($approverRoles, $certificate) {
                $query->whereIn('role', $approverRoles)
                    ->when(in_array(UserRole::FieldDirector, $approverRoles, true),
                        fn ($q) => $q->where('field_office_id', $certificate->administeringFieldOfficeId()));
            })
            ->orWhereIn('role', [UserRole::SuperAdmin, UserRole::EsdAdmin])
            ->get();

        Notification::send($recipients, new CertificatePendingApproval($certificate));
    }

    /**
     * Bell-notify the staff member who originally requested the certificate
     * once an approver has released or disapproved it.
     */
    private function notifyRequester(Certificate $certificate): void
    {
        if ($certificate->requestedBy) {
            $certificate->requestedBy->notify(new CertificateDecided($certificate));
        }
    }

    /**
     * Bell-notify the certificate's OWNING member (not the staff requester
     * above) via their linked self-service account, if they have one — the
     * in-app half of "approved/disapproved," alongside the release email.
     */
    private function notifyMember(Certificate $certificate): void
    {
        $certificate->loadMissing('member.user');

        if ($certificate->member?->user) {
            $certificate->member->user->notify(new MemberCertificateDecided($certificate));
        }
    }

    private function mintNumber(Certificate $certificate): string
    {
        return sprintf(
            'RO8-%s-%s-%05d',
            $certificate->type->code(),
            now()->year,
            $certificate->id,
        );
    }

    /**
     * Render a live, non-persisted preview of what this certificate's PDF
     * would look like right now — before it's approved/released, so an
     * approver isn't deciding blind. Fills in the certificate number, current
     * active signatory, and issue date that release() would normally
     * mint/snapshot, on an in-memory clone so nothing is written to the
     * database or disk. Watermarked so it can never pass for the real thing.
     */
    public function previewPdf(Certificate $certificate): string
    {
        $preview = clone $certificate;
        $preview->certificate_no = $preview->certificate_no ?: $this->mintNumber($certificate);

        if (! $preview->signatory_name) {
            $signatory = $this->signatoryFor($certificate);
            $preview->signatory_name = $signatory?->name;
            $preview->signatory_position = $signatory?->position;
        }

        $preview->released_at ??= now();

        return $this->renderBytes($preview, watermark: true);
    }

    /** The training's own signatory while still active, else the office's. */
    private function signatoryFor(Certificate $certificate): ?Signatory
    {
        $source = $certificate->certifiable;
        $chosen = $source instanceof TrainingAssignment ? $source->training?->signatory : null;

        if ($chosen?->active) {
            return $chosen;
        }

        // An examination is signed for where it was held, not where the member is based.
        $center = $source instanceof ExamAssignment
            ? $source->examinationSchool?->school?->testing_center_id
            : null;

        return Signatory::currentFor($certificate->administeringFieldOfficeId(), $center ?? $certificate->testing_center_id);
    }

    /** A PDF built later must still find records that have since been archived. */
    private function loadForRender(Certificate $certificate): void
    {
        $archived = fn ($query) => $query->withTrashed();

        $certificate->loadMissing(['member' => $archived, 'member.fieldOffice', 'certifiable']);
        $source = $certificate->certifiable;

        if ($source instanceof ExamAssignment) {
            $source->loadMissing(['examination' => $archived]);
        } elseif ($source instanceof TrainingAssignment) {
            $source->loadMissing(['training' => $archived, 'training.exam' => $archived]);
        }
    }

    private function renderBytes(Certificate $certificate, bool $watermark = false): string
    {
        $this->loadForRender($certificate);

        $letterhead = $certificate->letterhead ?? Letterhead::active();

        // A PDF letterhead (e.g. the official CSC RO VIII template) can't be
        // composited as an HTML <img> background, so it gets its own FPDI
        // renderer that imports the real PDF page and draws content on top.
        // Image letterheads (or none) keep the existing dompdf/HTML path.
        if ($letterhead?->isPdf() && Storage::disk('local')->exists($letterhead->file_path)) {
            return $this->renderPdfWithPdfLetterhead($certificate, $letterhead, $watermark);
        }

        // A4 portrait, matching both the official CSC letterhead's own page
        // geometry and the FPDI path above (which draws on a 210x297mm page).
        return Pdf::loadView('certificates.certificate', [
            'certificate' => $certificate,
            'qrDataUri' => $this->qrDataUri(route('verify-certificate', $certificate->certificate_no)),
            'verifyUrl' => route('verify-certificate', $certificate->certificate_no),
            'letterheadDataUri' => $this->letterheadDataUri($letterhead),
            'signatureDataUri' => $this->signatureDataUri($certificate),
            'watermark' => $watermark,
            'fontDir' => $this->fontDir(),
        ])->setPaper('a4', 'portrait')->output();
    }

    /**
     * Mirrors the legacy streaming PDF builders (api/appreciation-pdf-builder.php,
     * appearance-pdf-builder.php, completion-pdf-builder.php) content, fonts
     * (Times), and Y-coordinates almost exactly, drawn with FPDF onto the true
     * imported letterhead PDF page. One deliberate departure from legacy: the
     * bottom QR is always the branded certificate-verification QR (linking to
     * `verify-certificate`) rather than legacy's static feedback-survey image,
     * and it appears for every type instead of only exam-linked ones — a
     * functional upgrade the legacy system never had, kept in the same visual
     * slot/size legacy used for its QR.
     */
    private function renderPdfWithPdfLetterhead(Certificate $certificate, Letterhead $letterhead, bool $watermark = false): string
    {
        $member = $certificate->member;
        $source = $certificate->certifiable;
        $verifyUrl = route('verify-certificate', $certificate->certificate_no);

        $PW = 210.0;
        $PH = 297.0;
        $ML = 25.4;
        $MR = 25.4;
        $cw = $PW - $ML - $MR;
        $black = [0, 0, 0];

        $pdf = new Fpdi('P', 'mm', 'A4');
        $pdf->SetMargins($ML, 10, $MR);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();

        $letterheadPath = Storage::disk('local')->path($letterhead->file_path);
        (new TemplatePdfService)->importBackground($pdf, $letterheadPath, $PW, $PH);

        // A designation is a three-page letter, not a certificate: it has its
        // own layout, no "Issued this…" line and no verification QR.
        if ($certificate->type->value === 'designation_order') {
            $this->drawDesignationLetter($pdf, $letterheadPath, $certificate, $member, $source, $PW, $PH, $ML, $cw, $watermark);

            return $pdf->Output('S');
        }

        $setRGB = fn (array $c) => $pdf->SetTextColor($c[0], $c[1], $c[2]);
        $putCtr = function (float $y, string $style, float $sz, array $rgb, string $text) use ($pdf, $ML, $cw, $setRGB) {
            $setRGB($rgb);
            $pdf->SetFont('Times', $style, $sz);
            $pdf->SetXY($ML, $y);
            $pdf->Cell($cw, 0, $this->latin1($text), 0, 0, 'C');
        };
        $multiCtr = function (float $y, string $style, float $sz, array $rgb, float $lh, string $text) use ($pdf, $ML, $cw, $setRGB) {
            $setRGB($rgb);
            $pdf->SetFont('Times', $style, $sz);
            $pdf->SetXY($ML, $y);
            $pdf->MultiCell($cw, $lh, $this->latin1($text), 0, 'C');

            return $pdf->GetY();
        };

        match ($certificate->type->value) {
            'appreciation' => $this->drawAppreciation($pdf, $putCtr, $member, $certificate, $source, $ML, $cw, $black),
            'appearance' => $this->drawAppearance($pdf, $putCtr, $multiCtr, $member, $certificate, $source, $ML, $cw, $black),
            'completion' => $this->drawCompletion($pdf, $putCtr, $multiCtr, $member, $certificate, $source, $cw, $black),
        };

        $this->drawSignatory($pdf, $putCtr, $certificate, $PW, $black);

        // Verification QR — something legacy never had. Legacy's centre slot
        // held a feedback-survey QR baked into its template, and its own
        // appreciation signatory collided with it; this sits clear of every
        // layout in the bottom-right corner, above the letterhead's footer.
        $qrSize = 20.0;
        $qrX = $PW - $MR - $qrSize;
        $qrY = 234.0;
        $qrFile = tempnam(sys_get_temp_dir(), 'proctad_cert_qr_').'.png';
        file_put_contents($qrFile, BrandedQrCode::png($verifyUrl));
        $pdf->Image($qrFile, $qrX, $qrY, $qrSize, $qrSize);
        @unlink($qrFile);

        $pdf->SetTextColor(61, 61, 61);
        $pdf->SetFont('Times', 'I', 6);
        $pdf->SetXY($qrX - 15, $qrY + $qrSize + 0.5);
        $pdf->MultiCell($qrSize + 30, 2.6, $this->latin1(
            "Scan to verify authenticity\n{$certificate->certificate_no}"
        ), 0, 'C');

        if ($watermark) {
            $this->drawPreviewWatermark($pdf, $PW);
        }

        return $pdf->Output('S');
    }

    /**
     * Top banner stamp so a not-yet-approved render can never be mistaken
     * for (or passed off as) the real issued certificate. Deliberately drawn
     * with plain FPDF primitives only (Rect fill + text) — this project's
     * FPDF/FPDI build has neither the rotation nor alpha-transparency
     * extensions, so a diagonal translucent watermark isn't available.
     */
    private function drawPreviewWatermark(Fpdi $pdf, float $pageWidth): void
    {
        $pdf->SetFillColor(200, 0, 0);
        $pdf->Rect(0, 0, $pageWidth, 12, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Times', 'B', 14);
        $pdf->SetXY(0, 2.5);
        $pdf->Cell($pageWidth, 7, $this->latin1('PREVIEW ONLY - NOT YET APPROVED OR ISSUED'), 0, 0, 'C');
    }

    /**
     * Where the signatory block sits and how it is set — chosen per type by
     * the draw method, then drawn once by drawSignatory().
     *
     * @var array{y?: float, name?: array{0: string, 1: float}, upper?: bool, lines?: list<array{0: string, 1: float, 2: ?string, 3: float}>, image?: array{0: float, 1: float}}
     */
    private array $signatoryLayout = [];

    /** Legacy prints a fixed reporting time; examinations do not record one. */
    private const REPORTING_TIME = '5:30 A.M.';

    /** Days before the examination by which a designation must be answered (legacy). */
    private const DESIGNATION_REPLY_DAYS = 4;

    /**
     * Port of legacy appreciation-pdf-builder.php: a stacked layout presented
     * to the member by name, for the role they served in, dated the day they
     * served and signed as Chair of the Regional Examination Committee.
     */
    private function drawAppreciation($pdf, callable $putCtr, $member, Certificate $certificate, $source, float $ML, float $cw, array $black): void
    {
        $putCtr(80, '', 12, $black, 'This');
        $putCtr(87, 'B', 22, $black, 'CERTIFICATE OF APPRECIATION');
        $putCtr(96, '', 12, $black, 'is presented to');
        $putCtr(111, 'BU', 20, $black, $this->nameFirstMiLast($member, comma: false));
        $putCtr(123, '', 12, $black, 'in grateful recognition of your invaluable service as');
        $putCtr(136, 'B', 18, $black, $source?->role?->label() ?? 'Test Administrator');

        $examDate = $certificate->sourceDateRaw();
        $paragraph = 'during the conduct of the '.($examDate?->format('F j, Y') ?? '').' '
            .$this->examTypeName($source).' examination held at '
            .($this->venueText($source) ?? $this->issuingPlace($certificate)).'.';

        $pdf->SetTextColor(...$black);
        $pdf->SetFont('Times', '', 12);
        $pdf->SetXY($ML, 148);
        $pdf->MultiCell($cw, 5, $this->latin1($paragraph), 0, 'C');
        $pdf->SetXY($ML, $pdf->GetY());
        $pdf->MultiCell($cw, 5, $this->latin1('Your service contributed significantly to the successful conduct of the examination.'), 0, 'C');

        $yGiven = max($pdf->GetY(), 170);
        $served = $this->servedOn($certificate);
        $putCtr($yGiven, '', 12, $black, 'Given this '.$this->ordinal((int) $served->format('j')).' day of '.$served->format('F Y').', Palo, Leyte');

        $this->signatoryLayout = [
            'y' => $yGiven + 45,
            'name' => ['B', 11],
            'upper' => true,
            'lines' => [
                ['', 10, $certificate->signatory_position, 6],
                ['', 9, 'Chair, Regional Examination Committee', 12],
            ],
            'image' => [30.0, 18.0],
        ];
    }

    /**
     * Port of legacy appearance-pdf-builder.php, both of its paths: an
     * examination ("attended and appeared in the <exam> <Month Year> on
     * <date> at <venue>.") and a training or briefing ("attended and
     * participated in the <title> on the <day> of <Month Year>, for the
     * <exam>.").
     */
    private function drawAppearance($pdf, callable $putCtr, callable $multiCtr, $member, Certificate $certificate, $source, float $ML, float $cw, array $black): void
    {
        if ($source instanceof ExamAssignment) {
            $date = $certificate->sourceDateRaw();
            $venue = $this->venueText($source);
            $connective = ' attended and appeared in the ';
            $rest = trim($this->examTypeName($source).' '.($date?->format('F Y') ?? ''))
                .' on '.($date?->format('j F Y') ?? '')
                .($venue !== null ? ' at '.$venue : '').'.';
        } else {
            $training = $source?->training;
            $date = $training?->training_date;
            $exam = $training?->exam;
            $connective = ' attended and participated in the ';
            $rest = ($training?->title ?? 'Training')
                .' on the '.($date?->format('j') ?? '').' of '.($date?->format('F Y') ?? '')
                .($exam !== null ? ' for the '.trim($this->examTypeName($exam).' '.$exam->exam_date?->format('F Y')) : '')
                .'.';
        }

        $this->drawCertifyStatement(
            $pdf, $putCtr, $multiCtr, $certificate, $ML, $cw, $black,
            name: $this->nameLastFirst($member),
            segThanks: $connective,
            segRest: $rest,
        );
    }

    /**
     * Legacy appearance layout: the title alone, then "This is to certify
     * that NAME <connective> <rest>." with the name packed inline (Times BU
     * 20) and the remainder wrapping only when it overflows, then "Issued this
     * Nth day of Month Year at <place> for whatever lawful purpose this may
     * serve."
     */
    private function drawCertifyStatement($pdf, callable $putCtr, callable $multiCtr, Certificate $certificate, float $ML, float $cw, array $black, string $name, string $segThanks, string $segRest): void
    {
        $putCtr(65.6, 'B', 18, $black, 'CERTIFICATE OF APPEARANCE');

        $segCertify = 'This is to certify that ';

        $yStart = 86.0;
        $lh = 7.5;

        $pdf->SetFont('Times', '', 15);
        $wCertify = $pdf->GetStringWidth($this->latin1($segCertify));
        $wThanks = $pdf->GetStringWidth($this->latin1($segThanks));
        $wRest = $pdf->GetStringWidth($this->latin1($segRest));
        $pdf->SetFont('Times', 'BU', 20);
        $wName = $pdf->GetStringWidth($this->latin1($name));

        $wPacked = $wCertify + $wName + $wThanks;

        if ($wPacked <= $cw) {
            $pdf->SetXY($ML + ($cw - $wPacked) / 2, $yStart);
            $pdf->SetTextColor(...$black);
            $pdf->SetFont('Times', '', 15);
            $pdf->Cell($wCertify, $lh, $this->latin1($segCertify), 0, 0, 'L');
            $pdf->SetFont('Times', 'BU', 20);
            $pdf->Cell($wName, $lh, $this->latin1($name), 0, 0, 'L');
            $pdf->SetFont('Times', '', 15);
            $pdf->Cell($wThanks, $lh, $this->latin1($segThanks), 0, 0, 'L');

            if ($wPacked + $wRest <= $cw) {
                $pdf->Cell($wRest, $lh, $this->latin1($segRest), 0, 0, 'L');
                $afterBody = $yStart + $lh;
            } else {
                $afterBody = $multiCtr($yStart + $lh + 1.0, '', 15, $black, $lh, $segRest);
            }
        } else {
            $pdf->SetXY($ML + max(0, ($cw - $wCertify - $wName) / 2), $yStart);
            $pdf->SetTextColor(...$black);
            $pdf->SetFont('Times', '', 15);
            $pdf->Cell($wCertify, $lh, $this->latin1($segCertify), 0, 0, 'L');
            $pdf->SetFont('Times', 'BU', 20);
            $pdf->Cell($wName, $lh, $this->latin1($name), 0, 0, 'L');
            $afterBody = $multiCtr($yStart + $lh + 4.0, '', 15, $black, $lh, ltrim($segThanks).$segRest);
        }

        $yIssued = max($afterBody + 14, 134.3);
        $issue = $this->servedOn($certificate);
        $issuedLine = 'Issued this '.$this->ordinal((int) $issue->format('j')).' day of '.$issue->format('F Y')
            .' at '.$this->issuingPlace($certificate).' for whatever lawful purpose this may serve.';

        $pdf->SetFont('Times', '', 15);
        if ($pdf->GetStringWidth($this->latin1($issuedLine)) <= $cw) {
            $putCtr($yIssued, '', 15, $black, $issuedLine);
            $afterIssued = $yIssued + 7.5;
        } else {
            $afterIssued = $multiCtr($yIssued, '', 15, $black, 7.5, $issuedLine);
        }

        $this->signatoryLayout = [
            'y' => max($afterIssued + 22, 174.1),
            'name' => ['B', 14],
            'upper' => true,
            'lines' => [['', 14, $certificate->signatory_position, 5.7]],
            'image' => [50.0, 15.0],
        ];
    }

    /**
     * Port of legacy completion-pdf-builder.php's stacked layout. One fix:
     * legacy set the training title on a single 27pt line, which ran off both
     * edges of the page for long titles ("…sher Course on Examination
     * Administration (AM Se…"). It now shrinks to fit, then wraps.
     */
    private function drawCompletion($pdf, callable $putCtr, callable $multiCtr, $member, Certificate $certificate, $source, float $cw, array $black): void
    {
        $training = $source?->training;
        $title = $training?->title ?? 'Training';

        $y = 65.0;
        $putCtr($y, '', 14, $black, 'This');
        $putCtr($y += 16, 'B', 33, $black, 'Certificate of Completion');
        $putCtr($y += 16, '', 14, $black, 'is awarded to');
        $putCtr($y += 11, 'B', 27, $black, $this->nameFirstMiLast($member, comma: true));
        $putCtr($y += 16, '', 14, $black, 'for having successfully completed');
        $y += 11;

        $size = 27;
        $pdf->SetFont('Times', 'B', $size);
        while ($size > 18 && $pdf->GetStringWidth($this->latin1($title)) > $cw) {
            $pdf->SetFont('Times', 'B', --$size);
        }

        if ($pdf->GetStringWidth($this->latin1($title)) <= $cw) {
            $putCtr($y, 'B', $size, $black, $title);
            $y += 16;
        } else {
            $y = $multiCtr($y - 4, 'B', $size, $black, 8, $title) + 8;
        }

        $putCtr($y, '', 14, $black, 'conducted onsite by the');
        $putCtr($y += 8, '', 14, $black, 'Civil Service Commission Regional Office VIII on');
        $putCtr($y += 8, '', 14, $black, $training?->training_date?->format('F j, Y') ?? '');

        $this->signatoryLayout = [
            'y' => max($y + 20, 220.0),
            'name' => ['B', 16],
            'upper' => false,
            'lines' => [['', 12, $certificate->signatory_position, 6]],
            'image' => [50.0, 15.0],
        ];
    }

    /**
     * The signatory block every certificate ends with, from the certificate's
     * own snapshot so re-rendering reproduces what was issued: the
     * e-signature just above the printed name, as legacy placed it.
     */
    private function drawSignatory($pdf, callable $putCtr, Certificate $certificate, float $PW, array $black): void
    {
        $layout = $this->signatoryLayout;

        if (! $certificate->signatory_name || $layout === []) {
            return;
        }

        $y = $layout['y'];
        $signatureFile = $this->signatureTempFile($certificate);

        if ($signatureFile !== null) {
            [$w, $h] = $this->fitSignature($signatureFile, $layout['image'][0], $layout['image'][1]);
            $pdf->Image($signatureFile, ($PW - $w) / 2, $y - $h - 2, $w, $h, 'PNG');
            @unlink($signatureFile);
        }

        $name = $layout['upper'] ? mb_strtoupper($certificate->signatory_name) : $certificate->signatory_name;
        $putCtr($y, $layout['name'][0], $layout['name'][1], $black, $name);

        foreach ($layout['lines'] as [$style, $size, $text, $offset]) {
            if (filled($text)) {
                $putCtr($y + $offset, $style, $size, $black, (string) $text);
            }
        }
    }

    /**
     * Port of legacy designation-pdf-builder.php — the three-page designation
     * letter: (1) the designation with its duties, signed by the Local
     * Examination Committee chair; (2) the Data Privacy Notice and Pledge of
     * Commitment, a fixed page from the official template; (3) the
     * confirmation slip. Pages 1 and 3 sit on the active letterhead.
     */
    private function drawDesignationLetter(Fpdi $pdf, string $letterheadPath, Certificate $certificate, $member, $source, float $PW, float $PH, float $ML, float $cw, bool $watermark): void
    {
        $black = [0, 0, 0];
        $blue = [0, 0, 153];
        $red = [221, 10, 10];

        $examDate = $certificate->sourceDateRaw();
        $examDateStr = $examDate?->format('F j, Y') ?? '';
        $deadline = $examDate?->copy()->subDays(self::DESIGNATION_REPLY_DAYS)->format('F j, Y') ?? '';
        $role = $source?->role?->label() ?? 'Test Administrator';
        $school = $source instanceof ExamAssignment ? $source->examinationSchool?->school?->name : null;
        $officeName = $this->issuingOffice($certificate)?->name ?? 'CSC Field Office';
        $signerName = $certificate->signatory_name ? mb_strtoupper($certificate->signatory_name) : 'FIELD OFFICE DIRECTOR';
        $signerPosition = $certificate->signatory_position ?: 'Director II';

        $put = function (float $y, string $style, float $size, array $rgb, string $text, string $align = 'L') use ($pdf, $ML, $cw) {
            $pdf->SetTextColor(...$rgb);
            $pdf->SetFont('Helvetica', $style, $size);
            $pdf->SetXY($ML, $y);
            $pdf->Cell($cw, 0, $this->latin1($text), 0, 0, $align);
        };
        $write = function (string $style, float $size, array $rgb, float $lh, string $text) use ($pdf) {
            $pdf->SetTextColor(...$rgb);
            $pdf->SetFont('Helvetica', $style, $size);
            $pdf->Write($lh, $this->latin1($text));
        };

        // ── Page 1: the designation ─────────────────────────────────────────
        $put(49.8, '', 11, $black, ($certificate->released_at ?? now())->format('F j, Y'));
        $put(63.6, 'B', 14, $black, $this->nameLastFirst($member));
        $put(70.9, '', 12, $black, (string) $member->agency);
        if ($member->email) {
            $put(77.4, 'I', 12, $black, $member->email);
        }
        if ($member->mobile_number) {
            $put(83.9, 'I', 12, $black, $member->mobile_number);
        }

        $lh = 6.4;
        $pdf->SetXY($ML, 96.9);
        $write('', 12, $black, $lh, 'You are hereby designated as ');
        $write('B', 12, $black, $lh, $role);
        $write('', 12, $black, $lh, ' in the '.$this->examTypeName($source).' on ');
        $write('B', 12, $black, $lh, $examDateStr);
        $write('', 12, $black, $lh, ', '.self::REPORTING_TIME.' at the ');
        $write('B', 12, $black, $lh, ($school ?? 'designated venue').'.');

        $afterBody = max($pdf->GetY() + 12, 118.0);
        $put($afterBody, '', 12, $black, 'You have the following duties and responsibilities:');

        $duties = [
            "Study carefully the procedures for conducting the examination as outlined in the Examiner's Manual and Guide attached to this email;",
            'Perform and follow strictly all instructions/guidelines prescribed in the conduct of the examination;',
            'Maintain the integrity of the examination: report immediately to superiors all cases of collusion, cheating, coaching during examination;',
            'Secure the confidentiality of all test materials received; and',
            'Undertake measures to prevent pilferage or loss of any test material.',
        ];
        $yList = $afterBody + 5.6 + 3.0;
        $pdf->SetTextColor(...$black);
        $pdf->SetFont('Helvetica', '', 12);
        foreach ($duties as $i => $duty) {
            $pdf->SetXY($ML, $yList);
            $pdf->Cell(8.0, 5.6, ($i + 1).'.', 0, 0, 'L');
            $pdf->SetXY($ML + 8.0, $yList);
            $pdf->MultiCell($cw - 8.0, 5.6, $this->latin1($duty), 0, 'L');
            $yList = $pdf->GetY() + 0.5;
        }

        $put(max($pdf->GetY() + 4, 174.0), '', 12, $black, 'Violation of these duties and responsibilities may hold you administratively liable.');

        $signatureFile = $this->signatureTempFile($certificate);
        if ($signatureFile !== null) {
            [$w, $h] = $this->fitSignature($signatureFile, 50.0, 15.0);
            $pdf->Image($signatureFile, $ML, 193.8 - $h, $w, $h, 'PNG');
            @unlink($signatureFile);
        }
        $put(194.0, 'B', 12, $black, $signerName);
        $put(199.6, 'I', 12, $black, $signerPosition);
        $put(205.3, 'I', 12, $black, 'Local Examination Committee - Chair');

        $lhNote = 5.2;
        $pdf->SetXY($ML, 222.0);
        $write('B', 11, $blue, $lhNote, 'NOTE: ');
        $write('', 11, $blue, $lhNote, 'Please confirm by completing the lower portion of this form and submitting it to this '
            .'Office immediately upon receipt. You may also confirm via email. However, if you are unavailable on ');
        $write('', 11, $red, $lhNote, $examDateStr.',');
        $write('', 11, $blue, $lhNote, ' kindly inform us not later than ');
        $write('', 11, $red, $lhNote, $deadline.',');
        $write('', 11, $blue, $lhNote, ' as we are finalizing the examination preparations. This Office reserves the right to '
            .'modify assignments as may be required to ensure the orderly and efficient administration of the examination.');

        if ($watermark) {
            $this->drawPreviewWatermark($pdf, $PW);
        }

        // ── Page 2: Data Privacy Notice and Pledge of Commitment ─────────────
        $pdf->AddPage();
        $pdf->setSourceFile(resource_path('templates/designation-template.pdf'));
        $pdf->useTemplate($pdf->importPage(2), 0, 0, $PW, $PH);

        // ── Page 3: confirmation slip ────────────────────────────────────────
        $pdf->AddPage();
        (new TemplatePdfService)->importBackground($pdf, $letterheadPath, $PW, $PH);

        $put(80.0, 'B', 14, $black, 'CONFIRMATION SLIP', 'C');

        $pdf->SetXY($ML, 94.0);
        $write('B', 12, $black, 6.0, ($certificate->signatory_name ?: 'Field Office Director').', Local Examination Committee');
        $pdf->SetXY($ML, 101.0);
        $write('', 12, $black, 6.0, $officeName);
        $put(113.0, '', 11, $black, '(Please check the appropriate box)');

        $pdf->SetTextColor(...$black);
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->SetXY($ML, 121.0);
        $pdf->Cell(8.0, 5.6, '[ ]', 0, 0, 'L');
        $pdf->SetXY($ML + 8.0, 121.0);
        $pdf->MultiCell($cw - 8.0, 5.6, $this->latin1('I hereby accept the designation, swear to discharge the duties and responsibilities '
            .'attached to it, and confirm my availability to serve as '.$role.'.'), 0, 'L');
        $y = $pdf->GetY() + 3.0;
        $pdf->SetXY($ML, $y);
        $pdf->Cell(8.0, 5.6, '[ ]', 0, 0, 'L');
        $pdf->SetXY($ML + 8.0, $y);
        $pdf->MultiCell($cw - 8.0, 5.6, $this->latin1('Sorry, I am not available on the above date and hereby return this designation paper.'), 0, 'L');

        $pdf->SetXY($ML, $pdf->GetY() + 6.0);
        $write('BI', 12, $black, 6.0, 'You may confirm by returning this slip to the '.$officeName
            .' or by replying to this email with your confirmation or non-availability not later than ');
        $write('BI', 12, $red, 6.0, $deadline.'.');

        $ySigLine = max($pdf->GetY() + 22.0, 220.0);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Line($ML + $cw / 4, $ySigLine, $ML + $cw * 3 / 4, $ySigLine);
        $put($ySigLine + 2.0, '', 10, $black, '(Signature over Printed Name/Date)', 'C');
    }

    /** The examination type's name, e.g. "Career Service Examination - Pen and Paper Test …". */
    private function examTypeName($source): string
    {
        $exam = $source instanceof ExamAssignment ? $source->examination : $source;

        return $exam?->examType?->name ?? $exam?->type ?? 'Examination';
    }

    /** "<school>, <testing center>, <province>" — legacy's venue line. */
    private function venueText($source): ?string
    {
        if (! $source instanceof ExamAssignment) {
            return null;
        }

        $school = $source->examinationSchool?->school;

        if ($school === null) {
            return null;
        }

        $parts = [$school->name];
        $center = $school->testingCenter;

        if ($center !== null) {
            $parts[] = $center->name;
            $province = $this->provinceOf($center->administeringFieldOfficeId());

            if ($province !== null && ! str_contains($center->name, $province)) {
                $parts[] = $province;
            }
        }

        return implode(', ', $parts);
    }

    /** The province in an office's address — the last part after a comma. */
    private function provinceOf(?int $officeId): ?string
    {
        $address = $officeId !== null ? FieldOffice::whereKey($officeId)->value('address') : null;

        return $address !== null && str_contains($address, ',') ? trim(Str::afterLast($address, ',')) : null;
    }

    /**
     * The office a certificate is issued from: the one administering the
     * venue's testing center for an examination, else the member's own
     * administering office.
     */
    private function issuingOffice(Certificate $certificate): ?FieldOffice
    {
        $source = $certificate->certifiable;
        $officeId = ($source instanceof ExamAssignment
            ? $source->examinationSchool?->school?->testingCenter?->administeringFieldOfficeId()
            : null) ?? $certificate->member?->administeringFieldOfficeId();

        return $officeId !== null ? FieldOffice::find($officeId) : null;
    }

    /** Where a certificate says it was issued: that office's address. */
    private function issuingPlace(Certificate $certificate): string
    {
        return $this->issuingOffice($certificate)?->address ?: 'Palo, Leyte';
    }

    /**
     * The day the member served — what legacy dated its certificates by: the
     * recorded attendance, else the day of the event itself.
     */
    private function servedOn(Certificate $certificate): Carbon
    {
        $attended = $certificate->certifiable?->attendance_confirmed_at;

        return $attended !== null
            ? Carbon::parse($attended)
            : ($certificate->sourceDateRaw() ?? $certificate->released_at ?? now());
    }

    /** "LAST, FIRST M., JR." — the appearance and designation form. */
    private function nameLastFirst($member): string
    {
        $mi = $member->middle_name ? ' '.mb_strtoupper(mb_substr($member->middle_name, 0, 1)).'.' : '';
        $sfx = $member->suffix ? ', '.mb_strtoupper($member->suffix) : '';

        return mb_strtoupper($member->last_name).', '.mb_strtoupper($member->first_name).$mi.$sfx;
    }

    /** "FIRST M. LAST" — appreciation without a comma before the suffix, completion with one. */
    private function nameFirstMiLast($member, bool $comma): string
    {
        $mi = $member->middle_name ? ' '.mb_strtoupper(mb_substr($member->middle_name, 0, 1)).'.' : '';
        $sfx = $member->suffix ? ($comma ? ', ' : ' ').mb_strtoupper($member->suffix) : '';

        return mb_strtoupper($member->first_name).$mi.' '.mb_strtoupper($member->last_name).$sfx;
    }

    /**
     * FPDF core fonts are Latin-1 — convert all DB-sourced display strings.
     * Common “smart” punctuation (en/em dashes, curly quotes, ellipsis,
     * bullet) lives outside Latin-1, so mb_convert_encoding would otherwise
     * turn each into a literal "?" (e.g. a source title "TEA Batch 1 – 2026").
     * Transliterate those to their closest ASCII equivalents first so they
     * render as intended.
     */
    private function latin1(string $text): string
    {
        $text = strtr($text, [
            "\u{2013}" => '-',    // – en dash
            "\u{2014}" => '-',    // — em dash
            "\u{2012}" => '-',    // ‒ figure dash
            "\u{2015}" => '-',    // ― horizontal bar
            "\u{2018}" => "'",    // ‘ left single quote
            "\u{2019}" => "'",    // ’ right single quote / apostrophe
            "\u{201A}" => "'",    // ‚ single low quote
            "\u{201C}" => '"',    // “ left double quote
            "\u{201D}" => '"',    // ” right double quote
            "\u{201E}" => '"',    // „ double low quote
            "\u{2022}" => '-',    // • bullet
            "\u{2026}" => '...',  // … ellipsis
            "\u{00A0}" => ' ',    // non-breaking space
        ]);

        return mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    }

    private function ordinal(int $n): string
    {
        $s = 'th';
        if (! in_array($n % 100, [11, 12, 13])) {
            $s = match ($n % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            };
        }

        return $n.$s;
    }

    /**
     * Absolute path to the bundled certificate fonts, for the template's
     *
     * @font-face rules. Slashes are normalized because base_path() yields
     * backslashes on Windows, and a backslash is an escape character inside
     * a CSS url() — dompdf would silently fail to load the font and fall
     * back to a default face. Must stay inside dompdf's chroot (base_path),
     * and must be a local path: config `enable_remote` is false.
     */
    private function fontDir(): string
    {
        return str_replace('\\', '/', base_path('resources/fonts'));
    }

    /**
     * The active letterhead image as a data URI so dompdf can composite it as
     * the certificate background (spec 2.3: letterhead is region-wide and
     * updatable without touching previously issued certificates — this reads
     * the currently active one at render time only). Falls back to null (the
     * template then draws its own self-contained frame) when no letterhead is
     * active or the file is missing.
     */
    /**
     * FPDF can't read from a Laravel disk, so the snapshotted signature is
     * spooled to a temp file for Image(). Caller unlinks it.
     */
    private function signatureTempFile(Certificate $certificate): ?string
    {
        $path = $certificate->signatory_signature_path;

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        $temp = tempnam(sys_get_temp_dir(), 'proctad_cert_sig_').'.png';
        file_put_contents($temp, Storage::disk('local')->get($path));

        return $temp;
    }

    /**
     * Scale a signature to fit the box above the printed name without
     * distorting it — uploads vary wildly in aspect ratio.
     *
     * @return array{0: float, 1: float} width, height in mm
     */
    private function fitSignature(string $file, float $maxW, float $maxH): array
    {
        $size = @getimagesize($file);

        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return [$maxW, $maxH];
        }

        $scale = min($maxW / $size[0], $maxH / $size[1]);

        return [$size[0] * $scale, $size[1] * $scale];
    }

    /**
     * The signature image snapshotted onto this certificate at release, inlined
     * for dompdf. Reads the certificate's own snapshot — never the signatory's
     * current file — so re-rendering an old certificate reproduces the
     * signature it was issued with.
     */
    private function signatureDataUri(Certificate $certificate): ?string
    {
        $path = $certificate->signatory_signature_path;

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path));
    }

    private function letterheadDataUri(?Letterhead $letterhead): ?string
    {
        if ($letterhead === null || ! Storage::disk('local')->exists($letterhead->file_path)) {
            return null;
        }

        $contents = Storage::disk('local')->get($letterhead->file_path);
        $mime = Storage::disk('local')->mimeType($letterhead->file_path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }

    /**
     * Branded QR (ProCTAD logo centered, ECC H) as a PNG data URI for dompdf;
     * falls back to null (the template then prints the verification URL as
     * text) if GD is unavailable.
     */
    private function qrDataUri(string $url): ?string
    {
        try {
            return BrandedQrCode::dataUri($url);
        } catch (Throwable) {
            return null;
        }
    }
}

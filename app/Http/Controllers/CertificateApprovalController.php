<?php

namespace App\Http\Controllers;

use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Jobs\ReleaseCertificate;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\TestingCenter;
use App\Models\TrainingAssignment;
use App\Services\CertificateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CertificateApprovalController extends Controller
{
    /**
     * The approval queue: Field Directors see all pending certificate types
     * for their own Field Office — Appearance/Designation Order as the
     * primary approver, plus Appreciation as a local fallback for when
     * Management isn't available. Management sees pending Appreciation
     * certificates region-wide (spec 2.3 / 4.1 / 4.2). Super Admin/ESD Admin
     * see everything region-wide too, as the region-wide fallback.
     */
    /** Rows per page. The queue can hold thousands (an imported backlog), so it pages. */
    private const PER_PAGE = 50;

    /** What the approver reviews first (spec 4.2): exam type, role and attendance. */
    private function serviceDetails(Certificate $certificate): ?string
    {
        $source = $certificate->certifiable;

        if (! $source instanceof ExamAssignment && ! $source instanceof TrainingAssignment) {
            return null;
        }

        return implode(' · ', array_filter([
            $source instanceof ExamAssignment ? $source->examination?->type : $source->training?->type->label(),
            $source instanceof ExamAssignment ? $source->role->label() : null,
            $source->attendance_confirmed_at
                ? 'Attendance confirmed '.$source->attendance_confirmed_at->format('M d, Y g:i A')
                : 'Attendance not confirmed',
        ]));
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $types = Certificate::approvableTypesFor($user);

        abort_if($types === [], 403);

        $filters = $this->filters($request, $types);

        // Scoping lives on the model so the sidebar badge counts exactly what
        // this queue lists — see Certificate::scopePendingApprovalFor().
        $base = Certificate::query()->pendingApprovalFor($user);

        $pending = $this->filtered($base, $filters)
            ->with([
                'member:id,proctad_id,first_name,middle_name,last_name,suffix',
                'testingCenter:id,name',
                'requestedBy:id,name',
                // The source line reads the examination or training: loaded
                // here in one query each, not one per row.
                'certifiable' => fn (MorphTo $morph) => $morph->morphWith([
                    ExamAssignment::class => ['examination:id,title,type,exam_date'],
                    TrainingAssignment::class => ['training:id,title,type,training_date'],
                ]),
            ])
            // Oldest first: the queue should drain in the order people have
            // been waiting, not bury older requests under newer ones.
            ->oldest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Certificate $certificate) => [
                'id' => $certificate->id,
                'type' => $certificate->type->value,
                'type_label' => $certificate->type->label(),
                'member' => [
                    'id' => $certificate->member->id,
                    'proctad_id' => $certificate->member->proctad_id,
                    'name' => $certificate->member->name,
                ],
                'testing_center_id' => $certificate->testing_center_id,
                'testing_center' => $certificate->testingCenter?->name,
                'source' => $certificate->sourceDescription(),
                'source_date' => $certificate->sourceDate(),
                'service' => $this->serviceDetails($certificate),
                'requested_by' => $certificate->requestedBy?->name ?? 'System',
                // Approving your own request is allowed — a Field Director must be
                // able to cover for an absent FO Admin — but it should be a
                // conscious act, not something that happens without being noticed.
                'self_requested' => $certificate->requested_by === $user->id,
                'requested_at' => $certificate->created_at->format('M d, Y H:i'),
                'requested_ago' => $certificate->created_at->diffForHumans(),
                // diffInDays() returns a float (whole + fractional days) as
                // of Carbon 3 — round to 2 decimal places for display.
                'waiting_days' => round($certificate->created_at->diffInDays(now()), 2),
            ]);

        // Drawn from the queue itself rather than the full centre list: even a
        // field-office approver covers several centres, and offering ones with
        // nothing waiting only makes the filter emptier to use.
        $testingCenters = TestingCenter::whereIn('id', (clone $base)->whereNotNull('testing_center_id')->distinct()->pluck('testing_center_id'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $countsByType = (clone $base)->selectRaw('type, count(*) as aggregate')->groupBy('type')->pluck('aggregate', 'type');
        $oldest = (clone $base)->min('created_at');

        return Inertia::render('Approvals/Index', [
            'pending' => $pending,
            'filters' => $filters,
            'stats' => [
                'total' => (int) $countsByType->sum(),
                'oldest_waiting_days' => $oldest ? round(Carbon::parse($oldest)->diffInDays(now()), 2) : 0,
                'by_type' => collect($types)->map(fn (CertificateType $type) => [
                    'value' => $type->value,
                    'label' => $type->label(),
                    'count' => (int) ($countsByType[$type->value] ?? 0),
                ])->values(),
            ],
            // Approved in bulk and still being released by the worker.
            'releasing' => Certificate::query()
                ->where('status', CertificateStatus::Pending)
                ->whereNotNull('release_queued_at')
                ->whereIn('type', $types)
                ->when(! $user->role->isRegionWide(), fn (Builder $q) => $q->inJurisdictionOf($user))
                ->count(),
            'types' => collect($types)->map(fn (CertificateType $type) => ['value' => $type->value, 'label' => $type->label()])->values(),
            'testingCenters' => $testingCenters->count() > 1 ? $testingCenters : null,
        ]);
    }

    /**
     * @param  list<CertificateType>  $types
     * @return array{search: ?string, type: ?string, testing_center_id: ?int}
     */
    private function filters(Request $request, array $types): array
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_map(fn (CertificateType $type) => $type->value, $types))],
            'testing_center_id' => ['nullable', 'integer'],
        ]);

        return [
            'search' => filled($validated['search'] ?? null) ? trim($validated['search']) : null,
            'type' => $validated['type'] ?? null,
            'testing_center_id' => isset($validated['testing_center_id']) ? (int) $validated['testing_center_id'] : null,
        ];
    }

    /** @param  array{search: ?string, type: ?string, testing_center_id: ?int}  $filters */
    private function filtered(Builder $base, array $filters): Builder
    {
        return (clone $base)
            ->when($filters['type'], fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['testing_center_id'], fn (Builder $q, int $id) => $q->where('testing_center_id', $id))
            ->when($filters['search'], fn (Builder $q, string $term) => $q->whereHas('member', fn (Builder $m) => $m
                ->where('proctad_id', 'like', "%{$term}%")
                ->orWhere('legacy_proctad_id', 'like', "%{$term}%")
                ->orWhere('first_name', 'like', "%{$term}%")
                ->orWhere('last_name', 'like', "%{$term}%")));
    }

    /**
     * The certificates a bulk action covers: the ticked ones, or — with
     * `all_matching` — every one in this approver's queue that matches the
     * filters, across all pages.
     *
     * @return Collection<int, Certificate>
     */
    private function bulkTargets(Request $request): Collection
    {
        $user = $request->user();

        if ($request->boolean('all_matching')) {
            $types = Certificate::approvableTypesFor($user);
            abort_if($types === [], 403);

            return $this->filtered(Certificate::query()->pendingApprovalFor($user), $this->filters($request, $types))
                ->oldest('id')
                ->get();
        }

        $validated = $request->validate([
            'certificate_ids' => ['required', 'array', 'min:1'],
            'certificate_ids.*' => ['integer', Rule::exists('certificates', 'id')],
        ]);

        return Certificate::whereIn('id', $validated['certificate_ids'])->get();
    }

    public function approve(Request $request, Certificate $certificate, CertificateService $certificates): RedirectResponse
    {
        Gate::authorize('decide', $certificate);

        $certificates->release($certificate, $request->user());

        return back()->with('success', "{$certificate->type->label()} {$certificate->certificate_no} approved, released, and emailed to {$certificate->member->name}.");
    }

    public function disapprove(Request $request, Certificate $certificate, CertificateService $certificates): RedirectResponse
    {
        Gate::authorize('decide', $certificate);

        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:500'],
        ]);

        $certificates->disapprove($certificate, $request->user(), $validated['remarks']);

        return back()->with('success', 'Certificate request disapproved.');
    }

    /**
     * Approve many at once. Each release renders a PDF and sends an email, so
     * they go to the queue (ReleaseCertificate) rather than running inside
     * this request, which timed out on large batches. Queued certificates
     * leave the approval queue immediately. Certificates no longer eligible
     * (already decided, or outside this user's authority) are skipped rather
     * than failing the batch.
     */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $user = $request->user();

        $queued = 0;
        $skipped = 0;

        $this->bulkTargets($request)->each(function (Certificate $certificate) use (&$queued, &$skipped, $user) {
            if (! $user->can('decide', $certificate) || $certificate->release_queued_at !== null) {
                $skipped++;

                return;
            }

            $certificate->update(['release_queued_at' => now()]);
            ReleaseCertificate::dispatch($certificate->id, $user->id);
            $queued++;
        });

        $message = "Approved {$queued} certificate(s). They are being released and emailed in the background, and leave this queue now.";
        if ($skipped > 0) {
            $message .= " Skipped {$skipped} no longer eligible.";
        }

        return back()->with('success', $message);
    }

    /**
     * Disapprove many at once with one shared reason. No PDF or email per
     * certificate, so it stays in the request.
     */
    public function bulkDisapprove(Request $request, CertificateService $certificates): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:500'],
        ]);

        $disapproved = 0;
        $skipped = 0;

        $this->bulkTargets($request)->each(function (Certificate $certificate) use (&$disapproved, &$skipped, $user, $certificates, $validated) {
            if (! $user->can('decide', $certificate)) {
                $skipped++;

                return;
            }

            $certificates->disapprove($certificate, $user, $validated['remarks']);
            $disapproved++;
        });

        $message = "Disapproved {$disapproved} certificate(s).";
        if ($skipped > 0) {
            $message .= " Skipped {$skipped} no longer eligible.";
        }

        return back()->with('success', $message);
    }
}

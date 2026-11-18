<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\User;
use App\Services\CertificateService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Releases one certificate off the request cycle, for bulk approval.
 *
 * Each release mints a number, renders a PDF and sends an email; approving a
 * few hundred inside one request ran until it timed out, leaving the batch
 * half done with nothing saying where it stopped. Single approvals stay
 * synchronous so the approver sees the result at once.
 *
 * Release is not idempotent — a second run would mint a second number — so
 * the job takes a lock and re-checks that the certificate is still pending
 * and still the approver's to decide, as of now rather than as of dispatch.
 */
class ReleaseCertificate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        private readonly int $certificateId,
        private readonly int $approverId,
    ) {}

    public function handle(CertificateService $certificates): void
    {
        Cache::lock("certificate-release:{$this->certificateId}", 120)->block(30, function () use ($certificates) {
            $certificate = Certificate::find($this->certificateId);
            $approver = User::find($this->approverId);

            if ($certificate === null || $certificate->status !== CertificateStatus::Pending) {
                return;
            }

            if ($approver === null || ! $approver->can('decide', $certificate)) {
                $certificate->update(['release_queued_at' => null]);

                return;
            }

            $certificates->release($certificate, $approver);
            $certificate->update(['release_queued_at' => null]);
        });
    }

    /** Back into the approval queue, so a failed release is not lost from view. */
    public function failed(?Throwable $exception): void
    {
        Certificate::whereKey($this->certificateId)
            ->where('status', CertificateStatus::Pending)
            ->update(['release_queued_at' => null]);
    }
}

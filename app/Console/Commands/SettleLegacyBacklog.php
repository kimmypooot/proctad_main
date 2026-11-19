<?php

namespace App\Console\Commands;

use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Models\Certificate;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\User;
use App\Services\CertificateService;
use Illuminate\Console\Command;

/**
 * Cutover step, run once right after proctad:migrate-legacy: settles what the
 * legacy system left open, without emailing anyone.
 *
 *   1. Trainings dated before today that legacy never closed are marked
 *      completed (on their training date) — they have taken place.
 *   2. TEA attendees still without their Certificate of Completion get one,
 *      as completing the training in the app would have issued.
 *   3. Every certificate still pending is approved and released into the
 *      member's account under --by.
 *
 * All of it is quiet: no release emails and no bell notifications. Months-old
 * certificates arriving by the thousand would bury the inboxes people watch
 * for real assignments. Members find them under My Certificates.
 */
class SettleLegacyBacklog extends Command
{
    protected $signature = 'proctad:settle-legacy-backlog
        {--by= : Email or username of the official recorded as approver}
        {--dry-run : Report what would be done without changing anything}';

    protected $description = 'Close past trainings and quietly release the imported pending certificates';

    public function handle(CertificateService $certificates): int
    {
        $login = (string) $this->option('by');
        $approver = User::where('email', $login)->orWhere('username', $login)->first();

        if ($login === '' || ! $approver || ! $approver->is_active || ! $approver->role->isStaff()) {
            $this->error('Pass --by= with the email or username of an active staff account to record as approver.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $cutoff = now();

        // 1. Past trainings left open.
        $trainings = Training::whereNull('completed_at')->whereDate('training_date', '<', today())->get();
        $this->info(($dry ? 'Would close' : 'Closing')." {$trainings->count()} past training(s).");
        if (! $dry) {
            foreach ($trainings as $training) {
                $training->update(['completed_at' => $training->training_date->copy()->endOfDay()]);
            }
        }

        // 2. Completion certificates owed to TEA attendees.
        $owed = TrainingAssignment::whereNotNull('attendance_confirmed_at')
            ->whereHas('training', fn ($q) => $q->whereNotNull('completed_at')->orWhereIn('id', $trainings->pluck('id')))
            ->with('training')
            ->get()
            ->filter(fn (TrainingAssignment $a) => $a->training->type->issuesCompletionCertificate())
            ->reject(fn (TrainingAssignment $a) => Certificate::where('type', CertificateType::Completion)
                ->where('certifiable_type', TrainingAssignment::class)
                ->where('certifiable_id', $a->id)
                ->exists());
        $this->info(($dry ? 'Would issue' : 'Issuing')." {$owed->count()} missing Certificate(s) of Completion.");
        if (! $dry) {
            foreach ($owed as $assignment) {
                $certificates->generatePending(CertificateType::Completion, $assignment, $approver, quietly: true);
            }
        }

        // 3. The pending backlog, as it stood when the command started.
        $pending = Certificate::where('status', CertificateStatus::Pending)
            ->whereNull('release_queued_at')
            ->where('created_at', '<=', $cutoff);
        $total = (clone $pending)->count();
        $this->info(($dry ? 'Would release' : 'Releasing')." {$total} pending certificate(s), approved by {$approver->name}.");

        if ($dry || $total === 0) {
            $this->newLine();
            $this->info($dry ? 'DRY RUN — nothing changed.' : 'Done.');

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($total);
        $failed = 0;
        $pending->chunkById(100, function ($chunk) use ($certificates, $approver, $bar, &$failed) {
            foreach ($chunk as $certificate) {
                try {
                    $certificates->release($certificate, $approver, quietly: true);
                } catch (\Throwable $e) {
                    $failed++;
                    $this->newLine();
                    $this->warn("  {$certificate->id}: {$e->getMessage()}");
                }
                $bar->advance();
            }
        });
        $bar->finish();
        $this->newLine(2);

        $this->info('Released '.($total - $failed)." certificate(s) quietly; {$failed} failed.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\CertificateType;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\TrainingAssignment;
use App\Models\User;
use App\Services\CertificateService;
use Illuminate\Console\Command;

/**
 * Catches up attendance recorded before it did these things by itself: queues
 * the missing exam-day Certificates of Appearance (for approval, without
 * notifying anyone) and ticks "PROCTAD training" for TEA attendees. Safe to
 * run again.
 */
class BackfillAttendance extends Command
{
    protected $signature = 'proctad:backfill-attendance
        {--by= : Email or username recorded as requesting the certificates}
        {--dry-run : Report what would be done without changing anything}';

    protected $description = 'Queue missing exam-day Appearance certificates and tick TEA eligibility';

    public function handle(CertificateService $certificates): int
    {
        $login = (string) $this->option('by');
        $requester = User::where('email', $login)->orWhere('username', $login)->first();

        if ($login === '' || ! $requester || ! $requester->is_active || ! $requester->role->isStaff()) {
            $this->error('Pass --by= with the email or username of an active staff account.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');

        $owed = ExamAssignment::whereNotNull('attendance_confirmed_at')
            ->whereNotIn('id', Certificate::where('type', CertificateType::Appearance)
                ->where('certifiable_type', ExamAssignment::class)
                ->select('certifiable_id'));
        $this->info(($dry ? 'Would queue' : 'Queueing')." {$owed->count()} Certificate(s) of Appearance for approval.");

        $attended = TrainingAssignment::whereNotNull('attendance_confirmed_at')->with('training', 'member');
        $this->info(($dry ? 'Would check' : 'Checking')." {$attended->count()} training attendance record(s) for eligibility.");

        if ($dry) {
            $this->info('DRY RUN — nothing changed.');

            return self::SUCCESS;
        }

        $owed->lazyById()->each(fn (ExamAssignment $a) => $certificates->generatePending(CertificateType::Appearance, $a, $requester, quietly: true));
        $attended->lazyById()->each(fn (TrainingAssignment $a) => $a->syncEligibility());

        $this->info('Done.');

        return self::SUCCESS;
    }
}

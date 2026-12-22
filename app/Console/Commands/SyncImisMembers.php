<?php

namespace App\Console\Commands;

use App\Services\ImisSignatorySync;
use App\Services\ImisSync;
use Illuminate\Console\Command;

/**
 * The nightly run of ImisSync — the same sync as the Users page's "Sync from
 * IMIS" button — so a promotion or transfer recorded in IMIS shows in PROCTAD
 * by morning even if nobody presses it.
 */
class SyncImisMembers extends Command
{
    protected $signature = 'proctad:sync-imis-members {--dry-run : List what would change without saving it}';

    protected $description = 'Update Commission employees\' PROCTAD accounts and test-administrator records from IMIS';

    public function handle(ImisSync $sync, ImisSignatorySync $signatories): int
    {
        $dry = (bool) $this->option('dry-run');

        $signing = $signatories->run($dry);
        foreach ($signing ?? ['The signatory list could not be read from IMIS; left as it is.'] as $line) {
            $this->line("  signatory {$line}");
        }
        $result = $sync->run($dry);

        if ($result === null) {
            $this->error('The IMIS directory could not be read. Check IMIS_DIRECTORY_URL and IMIS_DIRECTORY_TOKEN.');

            return self::FAILURE;
        }

        foreach ($result['changes'] as $line) {
            $this->line("  updated  {$line}");
        }
        foreach ($result['warnings'] as $line) {
            $this->warn("  clash    {$line}");
        }

        $this->newLine();
        $this->info(($dry ? 'DRY RUN — nothing saved. ' : '')
            ."{$result['updated']} record(s) updated, {$result['unchanged']} already current, "
            ."{$result['no_account']} without a PROCTAD account yet, {$result['clashes']} clash(es).");

        return self::SUCCESS;
    }
}

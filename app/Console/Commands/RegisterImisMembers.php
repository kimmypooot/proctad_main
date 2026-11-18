<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Services\ImisAccounts;
use App\Services\ImisDirectory;
use App\Services\ImisMemberRegistrar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Registers, ahead of their first sign-in, every CSC employee IMIS has cleared
 * as a test administrator: makes the PROCTAD account stub and the registry
 * record the same way signing in would (ImisAccounts, ImisMemberRegistrar).
 * Safe to run again — people who already have both are skipped.
 */
class RegisterImisMembers extends Command
{
    protected $signature = 'proctad:register-imis-members {--dry-run : List who would be registered without changing anything}';

    protected $description = 'Create the account and registry record for IMIS-cleared test administrators who have not signed in yet';

    public function handle(ImisDirectory $directory, ImisAccounts $accounts, ImisMemberRegistrar $registrar): int
    {
        $people = $directory->members(refresh: true);

        if ($people === null) {
            $this->error('The IMIS directory could not be read. Check IMIS_DIRECTORY_URL and IMIS_DIRECTORY_TOKEN.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $done = $skipped = $failed = 0;

        foreach ($people as $person) {
            $imis = [
                'id' => $person['imis_id'], 'username' => $person['username'], 'email' => $person['email'],
                'fname' => $person['fname'], 'lname' => $person['lname'], 'mname' => $person['mname'],
                'given_name' => $person['given_name'], 'suffix' => $person['suffix'], 'sex' => $person['sex'],
                'position' => $person['position'], 'photo_url' => $person['raw_photo_url'],
                'office_type' => $person['office_type'], 'office_code' => $person['office_code'],
            ];

            $existing = $accounts->find($imis, UserRole::Member);

            if ($existing === false) {
                $this->warn("  clash   {$person['name']} <{$person['email']}> — username/email belongs to another account; not touched");
                $failed++;

                continue;
            }

            if ($existing?->member()->exists()) {
                $skipped++;

                continue;
            }

            $label = $existing ? 'record ' : 'account';
            $this->line("  {$label} {$person['name']} <{$person['email']}> — {$person['office_name']}");

            if ($dry) {
                $done++;

                continue;
            }

            $ok = DB::transaction(function () use ($accounts, $registrar, $existing, $imis) {
                $user = $accounts->fill($existing ?: null, $imis, UserRole::Member, $accounts->fieldOffice($imis));
                $user->save();

                return $registrar->register($user, $imis) !== null;
            });

            $ok ? $done++ : $failed++;
        }

        $verb = $dry ? 'would be registered' : 'registered';
        $this->info("{$done} {$verb}, {$skipped} already registered, {$failed} skipped.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

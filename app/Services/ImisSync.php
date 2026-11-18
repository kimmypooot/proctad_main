<?php

namespace App\Services;

use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bring every Commission employee's PROCTAD account and test-administrator
 * record up to date with IMIS, the hub: name, role and office on the account
 * (as signing in would); name, sex, birthday, mobile, position, agency and
 * office on the record. Shared by the Users page's "Sync from IMIS" and the
 * nightly proctad:sync-imis-members, so both do exactly the same thing.
 *
 * Only people who already have a PROCTAD account are touched; making records
 * for those who have none is proctad:register-imis-members. Unchanged records
 * are not written, so it is safe to run at any time.
 */
class ImisSync
{
    /** Where the last run's outcome is kept, for the Users page. */
    public const LAST_RUN_KEY = 'imis.sync.last';

    /** The record fields reported when they change. */
    private const REPORTED = ['first_name', 'middle_name', 'last_name', 'suffix', 'sex', 'date_of_birth', 'mobile_number', 'agency', 'position', 'field_office_id'];

    public function __construct(
        private readonly ImisDirectory $directory,
        private readonly ImisAccounts $accounts,
        private readonly ImisMemberRegistrar $registrar,
    ) {}

    /**
     * @return array{updated: int, unchanged: int, no_account: int, clashes: int, changes: list<string>, warnings: list<string>}|null
     *                                                                                                                                null when IMIS cannot be read
     */
    public function run(bool $dryRun = false, ?User $by = null): ?array
    {
        $staff = $this->directory->staff(refresh: true);
        $members = $this->directory->members();

        if ($staff === null || $members === null) {
            return null;
        }

        $result = ['updated' => 0, 'unchanged' => 0, 'no_account' => 0, 'clashes' => 0, 'changes' => [], 'warnings' => []];

        DB::beginTransaction();

        try {
            foreach ($staff->concat($members) as $person) {
                $this->syncPerson($person, $result);
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        if (! $dryRun) {
            Cache::forever(self::LAST_RUN_KEY, [
                'at' => now()->toIso8601String(),
                'by' => $by?->name ?? 'Scheduled sync',
                'updated' => $result['updated'],
                'unchanged' => $result['unchanged'],
                'clashes' => $result['clashes'],
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $person  a directory row
     * @param  array<string, mixed>  $result
     */
    private function syncPerson(array $person, array &$result): void
    {
        $imis = [
            'id' => $person['imis_id'], 'username' => $person['username'], 'email' => $person['email'],
            'fname' => $person['fname'], 'lname' => $person['lname'], 'mname' => $person['mname'],
            'given_name' => $person['given_name'], 'suffix' => $person['suffix'], 'sex' => $person['sex'],
            'position' => $person['position'], 'photo_url' => $person['raw_photo_url'],
            'office_type' => $person['office_type'], 'office_code' => $person['office_code'],
        ];

        $user = $this->accounts->find($imis, $person['role']);

        if ($user === false) {
            $result['clashes']++;
            $result['warnings'][] = "{$person['name']} <{$person['email']}> — username/email belongs to another account; not touched";

            return;
        }

        if ($user === null) {
            $result['no_account']++;

            return;
        }

        // The account, as signing in would leave it: linked to IMIS, with
        // IMIS's name, role and office.
        $this->accounts->fill($user, $imis, $person['role'], $this->accounts->fieldOffice($imis))->save();

        $before = Member::where('user_id', $user->id)->first()?->only(self::REPORTED);
        $after = $this->registrar->refresh($user, $imis)?->only(self::REPORTED);

        $changes = $before === null || $after === null
            ? []
            : array_diff_assoc(array_map('strval', $after), array_map('strval', $before));

        if ($changes === []) {
            $result['unchanged']++;

            return;
        }

        $result['updated']++;
        $result['changes'][] = "{$person['name']} — ".collect($changes)
            ->map(fn (string $value, string $field) => $field === 'date_of_birth'
                ? 'birthday set'
                : str_replace('_', ' ', $field).': '.($before[$field] ?: '—')." → {$value}")
            ->implode('; ');
    }
}

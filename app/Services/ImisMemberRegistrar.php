<?php

namespace App\Services;

use App\Enums\EligibilityRequirement;
use App\Enums\MemberStatus;
use App\Enums\UserRole;
use App\Models\Member;
use App\Models\User;
use App\Support\ImisMemberProfile;
use App\Support\PersonName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registers a Commission employee as a test administrator without anyone
 * clicking Register. IMIS grants the `member` role to CSC RO VIII employees who
 * serve as test administrators; that grant is the clearance, so their registry
 * record (and PROCTAD ID) is made the first time they sign in, from what IMIS
 * knows about them.
 *
 * Idempotent: an account that already has a record is left alone, and an older
 * record for the same email that was never linked to a login is adopted rather
 * than duplicated. Never throws — a failure here must not stop someone signing
 * in; they are simply still on the "not registered yet" list.
 */
class ImisMemberRegistrar
{
    /** @param  array<string, mixed>  $imis  the person, as IMIS's sign-in hand-off sends it */
    public function register(User $user, array $imis): ?Member
    {
        if ($user->role !== UserRole::Member) {
            // Signing in does not make a staff member a test administrator —
            // but one who already is keeps their record current, like anyone.
            return $this->refresh($user, $imis);
        }

        return $this->registerEmployee($user, $imis);
    }

    /**
     * Bring the account's existing record, if it has one, up to date with
     * IMIS — whatever their role; nothing is created. Sign-in uses it for
     * staff, and proctad:sync-imis-members for everyone, so a promotion
     * recorded in IMIS reaches PROCTAD without waiting for a sign-in.
     *
     * @param  array<string, mixed>  $imis
     */
    public function refresh(User $user, array $imis): ?Member
    {
        $member = Member::where('user_id', $user->id)->first();

        if ($member === null) {
            return null;
        }

        try {
            return $this->sync($member, $user, $this->profile($imis));
        } catch (Throwable $e) {
            Log::warning('Could not sync test administrator from IMIS', ['user' => $user->id, 'message' => $e->getMessage()]);

            return $member;
        }
    }

    /**
     * IMIS is the authority on its employees' details. The hand-off carries
     * name, sex and position; birthday and mobile come from the person lookup
     * — fetched outside any transaction, and simply absent if IMIS cannot
     * answer.
     *
     * @param  array<string, mixed>  $imis
     * @return array<string, string>
     */
    private function profile(array $imis): array
    {
        $person = is_int($imis['id'] ?? null) ? app(ImisDirectory::class)->person($imis['id']) : null;

        return ImisMemberProfile::attributes(array_merge($imis, $person ?? []));
    }

    /**
     * The same registration for any Commission employee, whatever their
     * PROCTAD role — also staff who proctor, registered from the Users page
     * (UserController::registerImisMember). Sign-in uses register() above,
     * which leaves staff alone: holding a staff role does not make someone a
     * test administrator; an administrator registering them does.
     *
     * @param  array<string, mixed>  $imis
     */
    public function registerEmployee(User $user, array $imis): ?Member
    {
        $profile = $this->profile($imis);

        try {
            return DB::transaction(function () use ($user, $imis, $profile) {
                if ($existing = Member::where('user_id', $user->id)->first()) {
                    return $this->sync($existing, $user, $profile);
                }

                // A record made before the account existed becomes theirs: by
                // email (as MemberController::resolveAccount matches), else by
                // name — most legacy records were registered with a personal
                // address, not the @csc.gov.ph one IMIS holds.
                $legacy = Member::whereNull('user_id')->where('email', $user->email)->first()
                    ?? $this->sameEmployeeByName($user, $imis);

                if ($legacy === false) {
                    // Several records fit. Making another would duplicate the
                    // person; picking one could hand someone else's service
                    // record to them. An administrator links it.
                    Log::warning('IMIS test administrator matches several PROCTAD records by name; not linked', ['user' => $user->id]);

                    return null;
                }

                if ($legacy !== null) {
                    $legacy->forceFill(['user_id' => $user->id])->save();

                    return $this->sync($legacy, $user, $profile);
                }

                $member = Member::create($profile + [
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    // Required, and IMIS leaves it blank for some; correctable on the record.
                    'sex' => 'male',
                    'email' => $user->email,
                    'mobile_number' => $user->mobile_number,
                    // Their office decides their reach: the regional office is
                    // region-wide, a field office confines them to its centers.
                    'field_office_id' => $user->field_office_id,
                    'testing_center_id' => null,
                    'status' => MemberStatus::Active,
                    'user_id' => $user->id,
                ]);

                foreach (EligibilityRequirement::cases() as $requirement) {
                    $member->requirements()->create(['requirement' => $requirement]);
                }

                return $member;
            });
        } catch (Throwable $e) {
            Log::warning('Could not register IMIS test administrator', ['user' => $user->id, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * An unlinked Commission-employee record for the same person under another
     * email. Matched on first and last name, and on the middle initial when
     * both sides have one; external test administrators are never candidates
     * (a namesake at another agency is someone else). Null when nothing fits;
     * false when more than one does.
     *
     * @param  array<string, mixed>  $imis
     */
    private function sameEmployeeByName(User $user, array $imis): Member|false|null
    {
        $first = $this->name($imis['given_name'] ?? null) ?? $this->name($user->first_name);
        $last = $this->name($imis['lname'] ?? null) ?? $this->name($user->last_name);

        if ($first === null || $last === null) {
            return null;
        }

        $candidates = Member::whereNull('user_id')
            ->whereNotNull('field_office_id')
            ->whereRaw('UPPER(TRIM(first_name)) = ?', [mb_strtoupper($first)])
            ->whereRaw('UPPER(TRIM(last_name)) = ?', [mb_strtoupper($last)])
            ->get();

        $initial = PersonName::middleInitial($imis['mname'] ?? null);

        if ($initial !== null) {
            $candidates = $candidates->filter(fn (Member $member) => $member->middle_name === null
                || PersonName::middleInitial($member->middle_name) === $initial);
        }

        return match ($candidates->count()) {
            0 => null,
            1 => $candidates->first(),
            default => false,
        };
    }

    /**
     * Bring the record up to date with IMIS, the authority on its employees:
     * name, sex, birthday, mobile, position and agency (only what IMIS holds —
     * a blank there never blanks a value here), and the office, which decides
     * their reach (Member::isRegionWide, staffJurisdictionRule). A transfer or
     * promotion recorded in IMIS reaches PROCTAD at the next sign-in.
     *
     * @param  array<string, string>  $profile
     */
    private function sync(Member $member, User $user, array $profile): Member
    {
        $member->fill($profile);

        if ($user->field_office_id !== null && $member->field_office_id !== $user->field_office_id) {
            $member->forceFill(['field_office_id' => $user->field_office_id, 'testing_center_id' => null]);
        }

        if ($member->isDirty()) {
            $member->save();
        }

        return $member;
    }

    private function name(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

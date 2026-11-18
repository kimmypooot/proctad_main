<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\FieldOffice;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * How an IMIS person becomes a PROCTAD account stub. Shared by the sign-in
 * (ImisSsoController) and the bulk registration command so the two can never
 * disagree about who an account belongs to or what it is filled with.
 *
 * `$imis` is the person as IMIS's hand-off sends them: id, username, fname,
 * mname, lname, email, photo_url, office_type, office_code.
 */
class ImisAccounts
{
    /**
     * The staff account for this IMIS user: by its IMIS id, else an unlinked
     * account with the same username or email. Null when there is none (one is
     * created); false when the match is a member and IMIS grants a staff role,
     * which must never promote a member on a matching email (unless it is
     * plainly the same employee — see isSameEmployee), or when the
     * username/email is taken by an account linked to a different IMIS user.
     *
     * @param  array<string, mixed>  $imis
     */
    public function find(array $imis, UserRole $role): User|false|null
    {
        if ($linked = User::where('imis_user_id', $imis['id'])->first()) {
            return $linked;
        }

        $matches = User::where(fn ($query) => $query->where('username', $imis['username'])->orWhere('email', $imis['email']))->get();

        if ($matches->isEmpty()) {
            return null;
        }

        $match = $matches->first();

        if ($matches->count() !== 1 || $match->imis_user_id !== null) {
            return false;
        }

        return $match->role->isStaff() || ! $role->isStaff() || $this->isSameEmployee($match, $imis) ? $match : false;
    }

    /**
     * Whether a member account is plainly the IMIS employee themselves, so IMIS
     * may give it a staff role. An email alone never is — whoever controls a
     * matching address could otherwise be handed staff access. Username AND
     * email both matching is: PROCTAD never gives a member account a username
     * (they sign in with Google), so the only member accounts that have one
     * came from the legacy employee table (users_cscro8) — Commission staff
     * imported as plain members, who IMIS has since given a staff role.
     *
     * @param  array<string, mixed>  $imis
     */
    private function isSameEmployee(User $account, array $imis): bool
    {
        return filled($account->username)
            && mb_strtolower($account->username) === mb_strtolower((string) ($imis['username'] ?? ''))
            && mb_strtolower((string) $account->email) === mb_strtolower((string) ($imis['email'] ?? ''));
    }

    /**
     * The PROCTAD field office for the person's IMIS unit.
     *
     * @param  array<string, mixed>  $imis
     */
    public function fieldOffice(array $imis): ?FieldOffice
    {
        return match ($imis['office_type'] ?? null) {
            'regional_support_unit' => FieldOffice::where('is_regional', true)->first(),
            'field_office', 'satellite_office' => FieldOffice::where('imis_code', $imis['office_code'] ?? '')->first(),
            default => null,
        };
    }

    /**
     * The account (new or existing) filled in from IMIS, not yet saved: name,
     * role and office are IMIS's to say, and a new stub gets an unguessable
     * password because it never signs in with one.
     *
     * @param  array<string, mixed>  $imis
     */
    public function fill(?User $user, array $imis, UserRole $role, ?FieldOffice $office): User
    {
        $user ??= new User;
        $first = trim((string) ($imis['fname'] ?? ''));
        $last = trim((string) ($imis['lname'] ?? ''));

        $user->forceFill([
            'imis_user_id' => $imis['id'],
            'name' => trim("{$first} {$last}") ?: $imis['username'],
            'first_name' => $first ?: null,
            'middle_name' => ($imis['mname'] ?? '') ?: null,
            'last_name' => $last ?: null,
            'username' => $imis['username'],
            'email' => $imis['email'],
            'role' => $role,
            // Regional roles can have no office; keep what is known if IMIS has none.
            'field_office_id' => $office?->id ?? ($role->isFieldOfficeScoped() ? null : $user->field_office_id),
            // Keeps the current photo when IMIS has none to give.
            'google_avatar' => $this->photoUrl($imis) ?? $user->google_avatar,
        ]);

        if (! $user->exists) {
            $user->forceFill([
                'password' => Str::random(64),
                'must_change_password' => false,
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
        }

        return $user;
    }

    /**
     * The person's IMIS photo (a public URL on the IMIS host), kept in
     * `google_avatar`, which both the header and the profile already show.
     * Only an http(s) URL that fits the column.
     *
     * @param  array<string, mixed>  $imis
     */
    private function photoUrl(array $imis): ?string
    {
        $url = $imis['photo_url'] ?? null;

        return is_string($url) && strlen($url) <= 255 && preg_match('#^https?://#i', $url) ? $url : null;
    }
}

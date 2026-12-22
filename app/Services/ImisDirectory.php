<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The staff who hold a ProCTAD role in IMIS, read server-to-server from IMIS
 * (GET /api/v1/proctad/users, bearer token). IMIS is the only place staff are
 * managed, so the Users page lists this rather than the local stubs, which only
 * exist once someone has signed in.
 *
 * Returns null whenever the directory cannot be used (not configured, IMIS
 * down, malformed answer) so the caller can fall back to the local accounts.
 * Only a good answer is cached; a failure is retried on the next request.
 */
class ImisDirectory
{
    private const CACHE_KEY = 'imis.directory.people';

    private const TTL_SECONDS = 300;

    public function enabled(): bool
    {
        return filled(config('services.imis.directory_url')) && filled(config('services.imis.directory_token'));
    }

    /**
     * The office heads who sign (IMIS GET /api/v1/proctad/signatories). Not
     * cached: only a sync reads it. Null when IMIS cannot answer.
     *
     * @return Collection<int, array{id: int, name: string, position: string, office_code: string, office_type: string}>|null
     */
    public function signatories(): ?Collection
    {
        if (! $this->enabled()) {
            return null;
        }

        $url = preg_replace('#/users/?$#', '/signatories', (string) config('services.imis.directory_url'));

        try {
            $response = Http::withToken((string) config('services.imis.directory_token'))->acceptJson()->timeout(8)->get($url);
        } catch (Throwable $e) {
            Log::warning('IMIS signatories unreachable', ['message' => $e->getMessage()]);

            return null;
        }

        $rows = $response->successful() ? $response->json('data') : null;

        return is_array($rows)
            ? collect($rows)->filter(fn ($row) => is_array($row) && is_int($row['id'] ?? null)
                && filled($row['name'] ?? null) && isset($row['position'], $row['office_code'], $row['office_type']))->values()
            : null;
    }

    /**
     * Commission staff: every role except the PROCTAD Member.
     *
     * @return Collection<int, array<string, mixed>>|null
     */
    public function staff(bool $refresh = false): ?Collection
    {
        return $this->people($refresh)?->reject(fn (array $row) => $row['role'] === UserRole::Member)->values();
    }

    /**
     * CSC employees IMIS has cleared as test administrators (the `member` code,
     * named "regional" in IMIS). Those in a regional-office unit can be assigned
     * anywhere in Region VIII (Member::isRegionWide).
     *
     * @return Collection<int, array<string, mixed>>|null
     */
    public function members(bool $refresh = false): ?Collection
    {
        return $this->people($refresh)?->filter(fn (array $row) => $row['role'] === UserRole::Member)->values();
    }

    /**
     * IMIS's test administrators who are not in the PROCTAD registry: no local
     * account yet (`user_id` null — they have not opened PROCTAD), or an account
     * with no member record (`user_id` set; they can be registered). Matched to
     * accounts by IMIS id, else username/email, as ImisSsoController does.
     *
     * @return Collection<int, array<string, mixed>>|null
     */
    public function unregisteredMembers(bool $refresh = false): ?Collection
    {
        $members = $this->members($refresh);

        if ($members === null) {
            return null;
        }

        $accounts = User::query()->with('member:id,user_id')
            ->where(fn ($q) => $q
                ->whereIn('imis_user_id', $members->pluck('imis_id'))
                ->orWhereIn(DB::raw('LOWER(username)'), $members->pluck('username')->map(fn ($v) => mb_strtolower($v)))
                ->orWhereIn(DB::raw('LOWER(email)'), $members->pluck('email')->filter()))
            ->get(['id', 'imis_user_id', 'username', 'email']);

        $find = fn (array $p) => $accounts->first(fn ($a) => $a->imis_user_id === $p['imis_id']
            || mb_strtolower((string) $a->username) === mb_strtolower($p['username'])
            || ($p['email'] !== '' && mb_strtolower((string) $a->email) === $p['email']));

        return $members
            ->map(fn (array $p) => $p + ['account' => $find($p)])
            ->reject(fn (array $p) => $p['account']?->member !== null)
            ->map(fn (array $p) => [
                'key' => 'imis-'.$p['imis_id'],
                'name' => $p['name'],
                'email' => $p['email'],
                'username' => $p['username'],
                'position' => $p['position'],
                'photo_url' => $p['photo_url'],
                'office_label' => $p['office_name'],
                'region_wide' => $p['office_type'] === 'regional_support_unit',
                'user_id' => $p['account']?->id,
            ])
            ->values();
    }

    /** @return Collection<int, array<string, mixed>>|null */
    /**
     * One person in full (IMIS GET /api/v1/proctad/users/{id}): the directory
     * row plus their birthday and PDS mobile number, which a test
     * administrator's record keeps. Fetched when needed and never cached —
     * those details stay out of the cached directory. Null when IMIS cannot
     * answer or does not list the person.
     *
     * @return array<string, mixed>|null
     */
    public function person(int $imisId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $response = Http::withToken((string) config('services.imis.directory_token'))
                ->acceptJson()->timeout(5)
                ->get(rtrim((string) config('services.imis.directory_url'), '/').'/'.$imisId);
        } catch (Throwable $e) {
            Log::warning('IMIS person lookup unreachable', ['message' => $e->getMessage()]);

            return null;
        }

        $person = $response->successful() ? $response->json('data') : null;

        return is_array($person) && ($person['id'] ?? null) === $imisId ? $person : null;
    }

    /**
     * The IMIS id of the person behind a PROCTAD account: its link, else — for
     * an account that has not signed in through IMIS yet — the directory entry
     * with the same username or email, as ImisAccounts::find matches at sign-in.
     */
    public function idFor(User $account): ?int
    {
        if ($account->imis_user_id !== null) {
            return $account->imis_user_id;
        }

        $username = mb_strtolower((string) $account->username);
        $email = mb_strtolower((string) $account->email);

        $match = $this->people()?->first(fn (array $person) => ($username !== '' && mb_strtolower((string) $person['username']) === $username)
            || ($email !== '' && mb_strtolower((string) $person['email']) === $email));

        return $match['imis_id'] ?? null;
    }

    private function people(bool $refresh = false): ?Collection
    {
        if (! $this->enabled()) {
            return null;
        }

        if ($refresh) {
            Cache::forget(self::CACHE_KEY);
        }

        if (is_array($cached = Cache::get(self::CACHE_KEY))) {
            return collect($cached);
        }

        try {
            $response = Http::withToken((string) config('services.imis.directory_token'))
                ->acceptJson()->timeout(8)->get(config('services.imis.directory_url'));
        } catch (Throwable $e) {
            Log::warning('IMIS directory unreachable', ['message' => $e->getMessage()]);

            return null;
        }

        $rows = $response->successful() ? $response->json('data') : null;

        if (! is_array($rows)) {
            Log::warning('IMIS directory refused', ['status' => $response->status()]);

            return null;
        }

        $staff = collect($rows)
            ->filter(fn ($row) => is_array($row) && is_int($row['id'] ?? null) && is_string($row['username'] ?? null))
            ->map(fn (array $row) => $this->normalize($row))
            // A role this app does not know cannot sign in either (ImisSsoController).
            ->filter(fn (array $row) => $row['role'] !== null)
            ->sortBy(fn (array $row) => mb_strtolower($row['name']))
            ->values();

        Cache::put(self::CACHE_KEY, $staff->all(), self::TTL_SECONDS);

        return $staff;
    }

    /** @param  array<string, mixed>  $row */
    private function normalize(array $row): array
    {
        $first = trim((string) ($row['fname'] ?? ''));
        $last = trim((string) ($row['lname'] ?? ''));
        $photo = $row['photo_url'] ?? null;

        return [
            'imis_id' => $row['id'],
            'username' => $row['username'],
            'email' => strtolower((string) ($row['email'] ?? '')),
            'first_name' => $first ?: null,
            'middle_name' => ($row['mname'] ?? '') ?: null,
            'last_name' => $last ?: null,
            'name' => trim("{$first} {$last}") ?: ($row['name'] ?? null) ?: $row['username'],
            'position' => ($row['position'] ?? '') ?: null,
            'given_name' => ($row['given_name'] ?? '') ?: null,
            'suffix' => ($row['suffix'] ?? '') ?: null,
            'sex' => in_array($row['sex'] ?? null, ['male', 'female'], true) ? $row['sex'] : null,
            // Kept as IMIS sends it (honorific included): the account's own name fields.
            'fname' => (string) ($row['fname'] ?? ''),
            'lname' => (string) ($row['lname'] ?? ''),
            'mname' => (string) ($row['mname'] ?? ''),
            'raw_photo_url' => $row['photo_url'] ?? null,
            'photo_url' => is_string($photo) && preg_match('#^https?://#i', $photo) ? $photo : null,
            'role' => UserRole::tryFrom((string) ($row['role_code'] ?? '')),
            'office_name' => ($row['office_name'] ?? '') ?: null,
            'office_code' => ($row['office_code'] ?? '') ?: null,
            'office_type' => ($row['office_type'] ?? '') ?: null,
            'imis_active' => ($row['active'] ?? true) !== false,
        ];
    }
}

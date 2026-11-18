<?php

namespace App\Support;

use App\Models\Member;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What IMIS says about a Commission employee, as the fields of their PROCTAD
 * test-administrator record. IMIS is the authority on these for its own
 * employees, so the registration form takes them from here and every IMIS
 * sign-in brings them up to date (ImisMemberRegistrar).
 *
 * `$imis` is the person as IMIS sends them — the sign-in hand-off, a directory
 * row, or the full person lookup (which adds `birthday` and `mobile`). Only
 * values IMIS actually holds are returned, so a field IMIS leaves blank never
 * blanks what PROCTAD already has.
 */
final class ImisMemberProfile
{
    /** The fields IMIS fills, in the order the form shows them. */
    public const FIELDS = ['first_name', 'middle_name', 'last_name', 'suffix', 'sex', 'date_of_birth', 'mobile_number', 'agency', 'position'];

    /**
     * @param  array<string, mixed>  $imis
     * @return array<string, string>
     */
    public static function attributes(array $imis): array
    {
        $sex = mb_strtolower(trim((string) ($imis['sex'] ?? '')));

        return array_filter([
            // given_name is the plain first name; fname may carry an honorific.
            'first_name' => self::text($imis['given_name'] ?? null) ?? self::text($imis['fname'] ?? null),
            'middle_name' => self::text($imis['mname'] ?? null),
            'last_name' => self::text($imis['lname'] ?? null),
            'suffix' => self::text($imis['suffix'] ?? null),
            'sex' => in_array($sex, ['male', 'female'], true) ? $sex : null,
            'date_of_birth' => self::date($imis['birthday'] ?? null),
            'mobile_number' => self::mobile($imis['mobile'] ?? null),
            'agency' => Member::CSC_AGENCY,
            'position' => self::text($imis['position'] ?? null),
        ], fn (?string $value) => $value !== null);
    }

    /**
     * The first Philippine mobile number in a PDS entry, in the form PROCTAD
     * accepts (09XXXXXXXXX or +639XXXXXXXXX). A PDS often holds two
     * ("0951… / 0906…") or spaces them out ("0917 123 4567").
     */
    public static function mobile(mixed $value): ?string
    {
        $digits = preg_replace('/[\s\-().]/', '', (string) $value);

        if (! preg_match('/(\+?63|0)(9\d{9})/', (string) $digits, $match)) {
            return null;
        }

        return str_starts_with($match[1], '+') ? '+63'.$match[2] : '0'.$match[2];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}

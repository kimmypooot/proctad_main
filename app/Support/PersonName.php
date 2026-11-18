<?php

namespace App\Support;

/**
 * How a person's name is displayed: the middle name is shown as its initial
 * ("JUAN D. CRUZ"), never in full. The full middle name is still recorded and
 * edited as entered — only display shortens it, the way the certificates
 * always have.
 */
final class PersonName
{
    /** "DELA CRUZ" → "D."; an already-initialled "D." stays "D.". */
    public static function middleInitial(?string $middle): ?string
    {
        $middle = trim((string) $middle);

        return $middle === '' ? null : mb_strtoupper(mb_substr($middle, 0, 1)).'.';
    }

    /** "CRUZ, JUAN D. JR." */
    public static function lastFirst(?string $first, ?string $middle, ?string $last, ?string $suffix = null): string
    {
        $given = self::join([$first, self::middleInitial($middle), $suffix]);

        return trim(collect([trim((string) $last), $given])->filter()->implode(', '));
    }

    /** "JUAN D. CRUZ JR." */
    public static function firstLast(?string $first, ?string $middle, ?string $last, ?string $suffix = null): string
    {
        return self::join([$first, self::middleInitial($middle), $last, $suffix]);
    }

    /** @param  list<?string>  $parts */
    private static function join(array $parts): string
    {
        return trim(collect($parts)->map(fn (?string $part) => trim((string) $part))->filter()->implode(' '));
    }
}

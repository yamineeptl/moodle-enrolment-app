<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/** Parses ISO-8601 timestamps; values without an offset are Pacific/Auckland local time. */
final class LocalTime
{
    public const ZONE = 'Pacific/Auckland';

    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?\s*(Z|[+-]\d{2}(?::?\d{2})?)?$/i';

    /**
     * @return int|null UTC epoch seconds, or null if malformed / not a real instant
     *                  (impossible dates, or local times skipped by the DST jump).
     *                  Fractional seconds are truncated. Local times that occur twice
     *                  (DST fall-back hour) resolve to the later, standard-time occurrence (PHP behaviour).
     */
    public static function parse(string $value): ?int
    {
        if (!preg_match(self::PATTERN, Text::trim($value), $m)) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        $h = (int) $m[4];
        $mi = (int) $m[5];
        $s = (isset($m[6]) && $m[6] !== '') ? (int) $m[6] : 0;
        if ($y < 1900 || $y > 2100 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) {
            return null;
        }

        if (isset($m[7]) && $m[7] !== '') {
            return self::withOffset($m[7], gmmktime($h, $mi, $s, $mo, $d, $y));
        }

        $wall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new \DateTimeZone(self::ZONE));
        // A skipped (non-existent) local time is silently shifted by PHP; detect that.
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $wall) {
            return null;
        }
        return $dt->getTimestamp();
    }

    private static function withOffset(string $offset, int $asIfUtc): ?int
    {
        if (strcasecmp($offset, 'Z') === 0) {
            return $asIfUtc;
        }
        $sign = $offset[0] === '-' ? -1 : 1;
        $digits = str_replace(':', '', substr($offset, 1));
        $hh = (int) substr($digits, 0, 2);
        $mm = strlen($digits) > 2 ? (int) substr($digits, 2, 2) : 0;
        if ($hh > 23 || $mm > 59) {
            return null;
        }
        return $asIfUtc - $sign * ($hh * 3600 + $mm * 60);
    }

    public static function formatUtc(int $epoch): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }
}
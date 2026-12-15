<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/** String normalisation helpers (names, emails). */
final class Text
{
    private const SPACE = '\s\x{00A0}\x{FEFF}\x{200B}-\x{200D}\x{2060}';

    /** Trim ASCII + unicode whitespace, BOMs and zero-width characters. */
    public static function trim(string $s): string
    {
        return preg_replace('/^[' . self::SPACE . ']+|[' . self::SPACE . ']+$/u', '', $s) ?? '';
    }

    public static function email(string $s): string
    {
        return mb_strtolower(self::trim($s));
    }

    public static function isValidEmail(string $e): bool
    {
        if ($e === '' || strlen($e) > 254 || substr_count($e, '@') !== 1) {
            return false;
        }
        [$local, $domain] = explode('@', $e);
        if ($local === '' || strlen($local) > 64) {
            return false;
        }
        if (!preg_match('/^[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+(\.[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+)*$/', $local)) {
            return false;
        }
        $label = '[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?';
        return (bool) preg_match('/^' . $label . '(\.' . $label . ')+$/u', $domain)
            && mb_strlen(substr($domain, (int) strrpos($domain, '.') + 1)) >= 2;
    }

    /**
     * Display-name normalisation: trim, NFC, collapse whitespace, strip control characters.
     * Case is only repaired when the whole name is ALL CAPS or all lower case, so "McDonald"
     * and "O'Brien" are left alone.
     */
    public static function name(string $s): string
    {
        $s = self::trim($s);
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if ($n !== false) {
                $s = $n;
            }
        }
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? $s;
        $s = self::trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        if ($s === '') {
            return '';
        }
        $mixed = preg_match('/\p{Lu}/u', $s) && preg_match('/\p{Ll}/u', $s);
        if ($mixed) {
            return $s;
        }
        return preg_replace_callback(
            '/(^|[\s\-\'’.])(\p{L})/u',
            static fn (array $m): string => $m[1] . mb_strtoupper($m[2]),
            mb_strtolower($s)
        ) ?? $s;
    }

    public static function course(string $s): string
    {
        return mb_strtoupper(self::trim($s));
    }
}
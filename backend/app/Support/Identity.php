<?php

namespace App\Support;

/**
 * Compares people the way staff do: the same phone number written differently ("012 345 678",
 * "+855 12 345 678", "12345678" from a spreadsheet that dropped the 0) is one number, and the same
 * name in a different order, case or spelling ("Sok Dara", "DARA Sok", "Sokdara") is one name.
 * Accounts, registrations, the check-in desk search and the attendee import all match through here.
 */
class Identity
{
    /** Name similarity at which two names are taken to be the same person's. */
    public const SAME_NAME = 0.85;

    /** Name similarity worth showing staff as a possible match. */
    public const SIMILAR_NAME = 0.7;

    /**
     * One canonical form per phone number: digits only, local numbers with their leading 0 and the
     * country code (config app.phone_country_code) replaced by it. Foreign numbers keep a leading +.
     * Null when the value is not a phone number.
     */
    public static function phone(mixed $value): ?string
    {
        // Khmer digits count as digits.
        $value = trim(strtr((string) $value, array_combine(mb_str_split('០១២៣៤៥៦៧៨៩'), range('0', '9'))));
        // Spreadsheets turn long numbers into 1.2345678E+7.
        if (preg_match('/^\d+(\.\d+)?e\+?\d+$/i', $value)) $value = number_format((float) $value, 0, '', '');
        if ($value === '' || preg_match('/\p{L}/u', $value)) return null;

        $international = str_starts_with($value, '+') || str_starts_with($value, '00');
        $digits = preg_replace('/\D+/', '', $value);
        if (str_starts_with($value, '00')) $digits = substr($digits, 2);
        $code = (string) config('app.phone_country_code', '855');

        if ($code !== '' && str_starts_with($digits, $code) && ($international || strlen($digits) >= strlen($code) + 8)) {
            $digits = '0'.ltrim(substr($digits, strlen($code)), '0');
        } elseif ($international) {
            return strlen($digits) >= 6 ? '+'.$digits : null;
        } elseif ($code !== '' && in_array(strlen($digits), [8, 9], true) && $digits[0] !== '0') {
            $digits = '0'.$digits;
        }

        return strlen($digits) >= 6 ? $digits : null;
    }

    public static function email(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));

        return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    /** Lower case words without punctuation, titles or Latin accents ("Mr. Sók-Dara" → ["sok", "dara"]). */
    public static function nameTokens(mixed $value): array
    {
        $value = mb_strtolower(trim((string) $value));
        if (class_exists(\Normalizer::class)) {
            // Only accents on Latin letters: Khmer vowel signs are combining marks too.
            $value = preg_replace('/(?<=\p{Latin})\p{Mn}+/u', '', \Normalizer::normalize($value, \Normalizer::FORM_D)) ?? $value;
        }
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_diff($words, ['mr', 'mrs', 'ms', 'miss', 'dr', 'prof']));
    }

    /**
     * 1.0 for the same name, falling towards 0 the more it differs. Word order, spacing between
     * words, a missing middle name and small spelling differences ("Sokha" / "Sokhar") score high.
     */
    public static function nameSimilarity(mixed $first, mixed $second): float
    {
        return self::tokenSimilarity(self::nameTokens($first), self::nameTokens($second));
    }

    /**
     * nameSimilarity() for names already split with nameTokens(), to compare many names quickly.
     * Below $atLeast the result is only known to be lower (0.0 is returned without the slow comparison).
     */
    public static function tokenSimilarity(array $a, array $b, float $atLeast = 0.0): float
    {
        if ($a === [] || $b === []) return 0.0;

        $sortedA = $a; sort($sortedA);
        $sortedB = $b; sort($sortedB);
        if ($sortedA === $sortedB || implode('', $a) === implode('', $b)) return 1.0;

        // Every word of a two-plus word name inside the other: an extra middle or family name.
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        if (count($short) >= 2 && array_diff($short, $long) === []) return 0.9;

        // Names whose lengths differ this much can't reach $atLeast.
        $lengthA = mb_strlen(implode('', $a));
        $lengthB = mb_strlen(implode('', $b));
        if (min($lengthA, $lengthB) / max($lengthA, $lengthB) < $atLeast) return 0.0;

        return max(self::closeness(implode('', $a), implode('', $b)), self::closeness(implode('', $sortedA), implode('', $sortedB)));
    }

    /** 1 - edit distance / length, by character so Khmer names compare as well as Latin ones. */
    private static function closeness(string $first, string $second): float
    {
        if (! preg_match('/[^\x00-\x7F]/', $first.$second)) {
            return 1 - levenshtein($first, $second) / max(strlen($first), strlen($second), 1);
        }
        $a = mb_str_split($first);
        $b = mb_str_split($second);
        $longest = max(count($a), count($b));
        if ($longest === 0) return 0.0;

        $previous = range(0, count($b));
        foreach ($a as $i => $charA) {
            $current = [$i + 1];
            foreach ($b as $j => $charB) {
                $current[$j + 1] = min($previous[$j + 1] + 1, $current[$j] + 1, $previous[$j] + ($charA === $charB ? 0 : 1));
            }
            $previous = $current;
        }

        return 1 - $previous[count($b)] / $longest;
    }
}

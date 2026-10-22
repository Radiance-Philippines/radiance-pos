<?php
/**
 * How OSPOS writes a typed first or last name (Persons::nameize, str_name_case): tamtamchik/namecase 1.0.6
 * (Yuri Tkachenko, MIT, https://github.com/tamtamchik/namecase), the library RadOSPOS ships in vendor/, ported line
 * by line. The original uses mb_ereg (Oniguruma); this port uses PCRE with Unicode word rules ((*UCP)), so it needs no
 * mbregex on the host. tests/PeopleNamecaseTest.php pins it to the original's output, run on PHP 7.4.
 *   "juan dela cruz" -> "Juan Dela Cruz", "JUAN" -> "Juan", "Juan dela Cruz" (mixed case) stays as typed.
 */
final class People_namecase
{
    /** Irish exceptions */
    private const EXCEPTIONS = [
        '\bMacEdo' => 'Macedo',
        '\bMacEvicius' => 'Macevicius',
        '\bMacHado' => 'Machado',
        '\bMacHar' => 'Machar',
        '\bMacHin' => 'Machin',
        '\bMacHlin' => 'Machlin',
        '\bMacIas' => 'Macias',
        '\bMacIulis' => 'Maciulis',
        '\bMacKie' => 'Mackie',
        '\bMacKle' => 'Mackle',
        '\bMacKlin' => 'Macklin',
        '\bMacKmin' => 'Mackmin',
        '\bMacQuarie' => 'Macquarie',
    ];

    /** General replacements (the original's order) */
    private const REPLACEMENTS = [
        '\bAl(?=\s+\w)' => 'al',          // al Arabic or forename Al.
        '\b(Bin|Binti|Binte)\b' => 'bin', // bin, binti, binte Arabic
        '\bAp\b' => 'ap',                 // ap Welsh.
        '\bBen(?=\s+\w)' => 'ben',        // ben Hebrew or forename Ben.
        '\bDell([ae])\b' => 'dell$1',     // della and delle Italian.
        '\bD([aeiou])\b' => 'd$1',        // da, de, di Italian; du French; do Brasil
        '\bD([ao]s)\b' => 'd$1',          // das, dos Brasileiros
        '\bDe([lrn])\b' => 'de$1',        // del Italian; der/den Dutch/Flemish.
        '\bEl\b' => 'el',                 // el Greek or El Spanish.
        '\bLa\b' => 'la',                 // la French or La Spanish.
        '\bL([eo])\b' => 'l$1',           // lo Italian; le French.
        '\bTe([rn])\b' => 'te$1',         // ten/ter Dutch/Flemish
        '\bVan(?=\s+\w)' => 'van',        // van German or forename Van.
        '\bVon\b' => 'von',               // von Dutch/Flemish
    ];

    /** Spanish conjunctions */
    private const CONJUNCTIONS = ['Y', 'E', 'I'];

    private const ROMAN = '\b((?:[Xx]{1,3}|[Xx][Ll]|[Ll][Xx]{0,3})?(?:[Ii]{1,3}|[Ii][VvXx]|[Vv][Ii]{0,3})?)\b';

    public static function name_case(string $string): string
    {
        if ($string === '' || !mb_check_encoding($string, 'UTF-8')) {
            return $string; // (not UTF-8: left as it came, never turned into "?")
        }
        if (self::skip_mixed($string)) {
            return $string; // the "lazy" option: a name typed in mixed case is left alone
        }
        $string = self::capitalize($string);
        $string = self::update_irish($string);
        foreach (self::REPLACEMENTS as $pattern => $replacement) {
            $string = self::replace($pattern, $replacement, $string);
        }
        $string = self::callback(self::ROMAN, static fn (array $m): string => mb_strtoupper($m[0]), $string);
        foreach (self::CONJUNCTIONS as $conjunction) {
            $string = self::replace('\b' . $conjunction . '\b', mb_strtolower($conjunction), $string);
        }

        return $string;
    }

    private static function capitalize(string $string): string
    {
        $string = mb_strtolower($string);
        $string = self::callback('\b\w', static fn (array $m): string => mb_strtoupper($m[0]), $string);

        // lowercase 's
        return self::callback('\'\w\b', static fn (array $m): string => mb_strtolower($m[0]), $string);
    }

    /** As the original: its first-letter test looks at the first BYTE */
    private static function skip_mixed(string $string): bool
    {
        $first_letter_lower = $string[0] == mb_strtolower($string[0]);
        $all_lower_or_upper = mb_strtolower($string) == $string || mb_strtoupper($string) == $string;

        return !($first_letter_lower || $all_lower_or_upper);
    }

    private static function update_irish(string $string): string
    {
        if (self::match('^.*?\bMac[A-Za-z]{2,}[^aciozj]\b', $string) || self::match('^.*?\bMc', $string)) {
            $string = self::callback('\b(Ma?c)([A-Za-z]+)', static fn (array $m): string => $m[1] . mb_strtoupper(mb_substr($m[2], 0, 1)) . mb_substr($m[2], 1), $string);
            foreach (self::EXCEPTIONS as $pattern => $replacement) {
                $string = self::replace($pattern, $replacement, $string);
            }
        }

        return self::replace('Macmurdo', 'MacMurdo', $string);
    }

    /** A word character as the original's mb_ereg (Oniguruma) has it: letters, combining marks, digits, connectors */
    private const WORD = '[\p{L}\p{M}\p{Nd}\p{Pc}]';

    /**
     * \w and \b spelled out as Oniguruma's, so every PCRE version gives the original's result: PHP 8.5's PCRE2 does not
     * count a combining mark as a word character, so "ŞAHİN" (İ lowercases to i + U+0307) became "Şahi̇N"
     */
    private static function pattern(string $pattern): string
    {
        $w = self::WORD;
        $pattern = str_replace(['\b', '\w'], ["(?:(?<={$w})(?!{$w})|(?<!{$w})(?={$w}))", $w], $pattern);

        return '/(*UCP)' . str_replace('/', '\/', $pattern) . '/u';
    }

    private static function match(string $pattern, string $string): bool
    {
        return preg_match(self::pattern($pattern), $string) === 1;
    }

    private static function replace(string $pattern, string $replacement, string $string): string
    {
        $result = preg_replace(self::pattern($pattern), $replacement, $string);

        return is_string($result) ? $result : $string;
    }

    private static function callback(string $pattern, callable $callback, string $string): string
    {
        $result = preg_replace_callback(self::pattern($pattern), $callback, $string);

        return is_string($result) ? $result : $string;
    }
}

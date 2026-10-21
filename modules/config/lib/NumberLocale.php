<?php
namespace RposConfig;

/**
 * The shop's number format (Settings > Wika at rehiyon > number_locale, e.g. en_PH), as OSPOS uses it through PHP's
 * intl NumberFormatter: the example under the field, reading a typed number (parse_decimals) and the currency a
 * locale implies (Config::ajax_check_number_locale). Without intl the plain format (1,234.56) is used.
 */
final class NumberLocale
{
    /** A locale name NumberFormatter accepts: language, then optional script / region parts (en, en_PH, fil-PH) */
    public static function valid(string $locale): bool
    {
        if (!preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8}){0,3}$/', $locale)) {
            return false;
        }
        if (!class_exists(\NumberFormatter::class)) {
            return true;
        }
        try {
            $fmt = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);

            return $fmt->format(1234567890.123) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A typed number in the locale's format -> plain text ("1,234.50" -> "1234.5"; a whole number has no decimals),
     * or null when it is not a number. $locale '' is the plain format; $grouping false: no thousands separator.
     * Exact on the text, no floating point.
     */
    public static function parse(string $text, string $locale, bool $grouping): ?string
    {
        [$decimal, $group] = self::symbols($locale);
        $clean = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim($text));
        if ($grouping && $group !== '') {
            $clean = str_replace($group, '', $clean);
        }
        if ($decimal !== '.') {
            $clean = str_replace($decimal, '.', $clean);
        }
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $clean, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        $whole = ltrim($m[2], '0');
        $fraction = rtrim($m[3] ?? '', '0');
        $number = ($whole === '' ? '0' : $whole) . ($fraction !== '' ? '.' . $fraction : '');

        return ($m[1] === '-' && $number !== '0') ? '-' . $number : $number;
    }

    /** [decimal separator, thousands separator] of the locale */
    public static function symbols(string $locale): array
    {
        if ($locale === '' || !class_exists(\NumberFormatter::class)) {
            return ['.', ','];
        }
        try {
            $fmt = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);

            return [(string) $fmt->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL), (string) $fmt->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL)];
        } catch (\Throwable $e) {
            return ['.', ','];
        }
    }

    /**
     * Config::ajax_check_number_locale: a changed locale brings its own currency symbol and code; an unchanged one keeps
     * what was typed (or the locale's when blank). Returns the example 1,234,567,890.12 as the shop would show it.
     * @return array{success: bool, save_number_locale: string, number_locale_example: string, currency_symbol: string, currency_code: string}
     */
    public static function check(string $locale, string $saved_locale, string $symbol, string $code, bool $grouping): array
    {
        if (!self::valid($locale)) {
            return ['success' => false, 'save_number_locale' => $saved_locale, 'number_locale_example' => '', 'currency_symbol' => $symbol, 'currency_code' => $code];
        }
        if (!class_exists(\NumberFormatter::class)) {
            return ['success' => true, 'save_number_locale' => $locale, 'number_locale_example' => $symbol . ($grouping ? '1,234,567,890.12' : '1234567890.12'), 'currency_symbol' => $symbol, 'currency_code' => $code];
        }
        $fmt = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        if ($locale !== $saved_locale) {
            $symbol = (string) $fmt->getSymbol(\NumberFormatter::CURRENCY_SYMBOL);
            $code = (string) $fmt->getTextAttribute(\NumberFormatter::CURRENCY_CODE);
            $saved_locale = $locale;
        } else {
            $symbol = $symbol === '' ? (string) $fmt->getSymbol(\NumberFormatter::CURRENCY_SYMBOL) : $symbol;
            $code = $code === '' ? (string) $fmt->getTextAttribute(\NumberFormatter::CURRENCY_CODE) : $code;
        }
        if (!$grouping) {
            $fmt->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        }
        $fmt->setSymbol(\NumberFormatter::CURRENCY_SYMBOL, $symbol);
        $example = $fmt->format(1234567890.12300);

        return ['success' => $example !== false, 'save_number_locale' => $saved_locale, 'number_locale_example' => (string) $example, 'currency_symbol' => $symbol, 'currency_code' => $code];
    }

    /** to_currency(1234567890.123) as the Locale tab shows it beside the field */
    public static function example(string $locale, string $symbol, int $decimals, bool $grouping): string
    {
        if (!class_exists(\NumberFormatter::class) || !self::valid($locale)) {
            return $symbol . ($grouping ? '1,234,567,890' : '1234567890') . ($decimals > 0 ? '.' . substr('12', 0, $decimals) : '');
        }
        $fmt = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        $fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
        $fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
        if (!$grouping) {
            $fmt->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        }
        $fmt->setSymbol(\NumberFormatter::CURRENCY_SYMBOL, $symbol);

        return (string) $fmt->format(1234567890.12300);
    }
}

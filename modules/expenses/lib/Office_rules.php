<?php
require_once dirname(__DIR__, 2) . '/config/lib/NumberLocale.php';

/**
 * What the four office screens (gift cards, expenses, expense categories, cash-ups) check the same way. Plain PHP,
 * no framework, unit-tested (tests/ExpensesRulesTest.php, the grant on a shop file in tests/ExpensesStoreTest.php):
 * - the grant: a permission of the screen's own module;
 * - a typed amount is read in the shop's number format (Settings > Wika at rehiyon: number_locale and the thousands
 *   separator, modules/config NumberLocale) exactly, never through a float; more decimals than the column holds, or
 *   more digits than its DECIMAL(15,2) takes, is refused (OSPOS's parse_decimals() read "12abc" as 12 and MySQL
 *   rounded 1.005 to 1.01);
 * - text is stored as it was typed, and a value longer than its OSPOS column is refused, never cut;
 * - a date and time is read in the shop's own format (dateformat + timeformat), strictly: OSPOS's
 *   date_create_from_format() failed with a PHP error on anything else (an empty page), or rolled 13/45/2026 over
 *   into another date.
 * An error is [language key, arguments] (the arguments already in the person's language).
 */
final class Office_rules
{
    /** varchar(255): every text column these screens write except expenses.payment_type */
    public const TEXT_MAX = 255;

    /** expenses.payment_type is varchar(40) */
    public const PAYMENT_TYPE_MAX = 40;

    /** DECIMAL(15,2): 13 digits before the point */
    public const WHOLE_DIGITS = 13;

    /**
     * The person holds a permission of this module ({permissions}.module_id). Not Grants::has_module's name prefix:
     * "expenses_" would let the expenses_categories grant alone open Expenses. RadOSPOS's has_module_grant refused
     * that, but it also refused someone holding only "expenses" (it took expenses_categories for a sub-permission
     * of Expenses that must be held as well); here the Expenses grant opens Expenses.
     */
    public static function granted(object $db, int $person_id, string $module_id): bool
    {
        return (int) $db->value(
            // an archived stock location's permission (#123: kept, for its reports) opens nothing
            'SELECT COUNT(*) FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id LEFT JOIN {stock_locations} l ON l.location_id = p.location_id
             WHERE g.person_id = :person AND p.module_id = :module AND (p.location_id IS NULL OR l.deleted = 0)',
            ['person' => $person_id, 'module' => $module_id]
        ) > 0;
    }

    /** A posted text field as it was typed ('' when missing or not text) */
    public static function text(array $post, string $field): string
    {
        $value = $post[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    /** Longer than the column holds (MySQL counts characters) */
    public static function too_long(string $value, int $max = self::TEXT_MAX): bool
    {
        return mb_strlen($value, 'UTF-8') > $max;
    }

    /** @return array{0: string, 1: list<string>} */
    public static function too_long_error(string $label_key, int $max = self::TEXT_MAX): array
    {
        return ['rpos_office_too_long', [\Radiance\Lang::line($label_key), (string) $max]];
    }

    /**
     * A typed amount in centavos. Blank: null when $required (the caller says it is missing), else 0. Not a number in
     * the shop's format: 'number'; more than 2 decimals: 'decimals'; more than DECIMAL(15,2) holds: 'number'.
     * @return int|string|null centavos, or 'number' / 'decimals', or null for a missing required amount
     */
    public static function amount(string $text, bool $required, ?string $locale = null, ?bool $grouping = null): int|string|null
    {
        if (trim($text) === '') {
            return $required ? null : 0;
        }
        $locale ??= \Radiance\AppConfig::get('number_locale', 'en_PH');
        $grouping ??= self::grouping();
        $plain = \RposConfig\NumberLocale::parse($text, $locale, $grouping);
        if ($plain === null) {
            return 'number';
        }
        [$whole, $fraction] = array_pad(explode('.', ltrim($plain, '-'), 2), 2, '');
        if (strlen($fraction) > 2) {
            return 'decimals';
        }
        if (strlen(ltrim($whole, '0')) > self::WHOLE_DIGITS) {
            return 'number';
        }

        return \Radiance\Money::parse($plain, 2);
    }

    /** The shop groups thousands (Settings > Wika at rehiyon: thousands_separator) */
    public static function grouping(): bool
    {
        $value = \Radiance\AppConfig::get('thousands_separator', '1');

        return $value !== '' && $value !== '0';
    }

    /**
     * The amount's error for the form: [key, args]
     * @param string $number_key the module's own "must be a number" line
     */
    public static function amount_error(int|string|null $result, string $label_key, string $required_key, string $number_key): ?array
    {
        if (is_int($result)) {
            return null;
        }
        if ($result === null) {
            return [$required_key, []];
        }
        if ($result === 'decimals') {
            return ['rpos_office_amount_decimals', [\Radiance\Lang::line($label_key), '2']];
        }

        return [$number_key, []];
    }

    /**
     * A date and time typed in the shop's format (dateformat . ' ' . timeformat, PHP date() letters), as
     * 'Y-m-d H:i:s'; null when it is not one (strict: no overflow, nothing left over)
     */
    public static function datetime(string $text, string $format): ?string
    {
        $text = trim($text);
        if ($text === '' || $format === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!' . $format, $text);
        $errors = DateTimeImmutable::getLastErrors();
        // a warning is an impossible date that PHP would roll over (13/45/2026); an error is text that does not fit
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format('Y-m-d H:i:s');
    }

    /** A stored timestamp shown in the shop's format (OSPOS to_datetime(strtotime(...))) */
    public static function show_datetime(?string $stored, string $format): string
    {
        $time = strtotime((string) $stored);

        return date($format, $time === false ? 0 : $time);
    }

    /**
     * jQuery validate's "number" rule, which RadOSPOS's gift card form applied to a series number:
     * -12, 1,234, 1.5, .5 (but not 1e5, 12a or an empty text)
     */
    public static function jquery_number(string $text): bool
    {
        return $text !== '' && preg_match('/^(?:-?\d+|-?\d{1,3}(?:,\d{3})+)?(?:\.\d+)?$/', $text) === 1;
    }

    /**
     * SQL text of a centavos column as MySQL writes its DECIMAL(15,2) ("150.00", "-0.50"), for LIKE searches
     * (OSPOS searched expenses.amount and cash_up.closed_amount_total with LIKE '%text%')
     */
    public static function decimal_sql(string $column): string
    {
        return "((CASE WHEN $column < 0 THEN '-' ELSE '' END) || (abs($column) / 100) || '.' || substr('0' || (abs($column) % 100), -2))";
    }

    /** CodeIgniter's like(): '%text%' with %, _ and ! taken literally (ESCAPE '!') */
    public static function like(string $text): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
    }

    /** The line of an error ([key, args]) */
    public static function message(array $error): string
    {
        [$key, $args] = $error + [1 => []];

        return \Radiance\Lang::line($key, ...array_map('strval', $args));
    }
}

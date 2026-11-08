<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The cash-up form (Cashups::save, the running total), checked on the server.
 * Plain PHP, unit-tested.
 * - Open Date, Close Date: required, in the shop's date and time format (anything else is refused with a message, never a PHP error).
 * - Open Cash, In/Out Cash, Closed Cash, Dues, Cards, Checks: amounts in the shop's number format, at most 2 decimals;
 *   blank is 0.00 (what the form starts with; MySQL's strict mode refuses a blank).
 * - Total: Cashups::_calculate_total() of the amounts saved, worked out again on the server (never the
 *   read-only field as the page posted it):
 *       Closed Cash - Open Cash - In/Out Cash + Dues + Cards + Checks
 * - Opened By, Closed By: an employee (not deleted), or the one the cash-up already has. Notes: the box ticked.
 *   Description: at most 255 characters. Deleted (a saved cash-up only): ticked marks it deleted, unticked brings it
 *   back.
 */
final class Cashup_rules
{
    /** The six amounts of the form, in its order, with their labels */
    public const AMOUNTS = [
        'open_amount_cash' => 'cashups_open_amount_cash',
        'transfer_amount_cash' => 'cashups_transfer_amount_cash',
        'closed_amount_cash' => 'cashups_closed_amount_cash',
        'closed_amount_due' => 'cashups_closed_amount_due',
        'closed_amount_card' => 'cashups_closed_amount_card',
        'closed_amount_check' => 'cashups_closed_amount_check',
    ];

    /**
     * The count by denomination of the close screen (#94): the peso bills and coins and the 25-centavo coin, in
     * centavos, largest first (P1000, 500, 200, 100, 50, 20, 10, 5, 1, 0.25)
     */
    public const DENOMINATIONS = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 100, 25];

    /** How many of one denomination may be typed (six digits) */
    public const PIECES_MAX = 999999;

    /** Cashups::_calculate_total(), in centavos */
    public static function total(int $open, int $transfer, int $closed_cash, int $due, int $card, int $check): int
    {
        return $closed_cash - $open - $transfer + $due + $card + $check;
    }

    /**
     * The count by denomination as posted (denomination[100000] = '2', ...): each a whole number from 0, blank or 0
     * is none. 'posted': the form had the count at all (the close screen); 'pieces': denomination => how many, only
     * those above 0.
     * @param array<string, mixed> $post
     * @return array{posted: bool, pieces: array<int, int>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function denominations(array $post): array
    {
        $given = $post['denomination'] ?? null;
        if (!is_array($given)) {
            return ['posted' => false, 'pieces' => [], 'errors' => []];
        }
        $pieces = [];
        $errors = [];
        foreach (self::DENOMINATIONS as $value) {
            $text = $given[$value] ?? $given[(string) $value] ?? '';
            $text = is_string($text) ? trim($text) : '';
            if ($text === '') {
                continue;
            }
            if (!ctype_digit($text) || (int) $text > self::PIECES_MAX) {
                $errors['denomination_' . $value] = ['rpos_cashups_denomination_invalid', [self::denomination_label($value)]];
                continue;
            }
            if ((int) $text > 0) {
                $pieces[$value] = (int) $text;
            }
        }

        return ['posted' => true, 'pieces' => $pieces, 'errors' => $errors];
    }

    /** What a count by denomination adds up to, in centavos */
    public static function denominations_total(array $pieces): int
    {
        $total = 0;
        foreach ($pieces as $value => $count) {
            $total += (int) $value * (int) $count;
        }

        return $total;
    }

    /** A denomination as the count shows it: "1000", "0.25" (the currency symbol is put before it by the view) */
    public static function denomination_label(int $value): string
    {
        return $value % 100 === 0 ? (string) intdiv($value, 100) : sprintf('%d.%02d', intdiv($value, 100), $value % 100);
    }

    /**
     * Closing a cash count (#94): the drawer's cash must be counted (Closed Cash typed, or counted by denomination),
     * and a drawer SHORT or OVER (counted - expected not 0.00) needs a remark in Description, saying why.
     * $short_over null: not worked out (nothing to check but the count).
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function close_errors(bool $counted, ?int $short_over, string $description, callable $money, ?int $gcash_short_over = null): array
    {
        if (!$counted) {
            return ['closed_amount_cash' => ['rpos_cashups_count_required', []]];
        }
        if ($short_over !== null && $short_over !== 0 && trim($description) === '') {
            return ['description' => [$short_over < 0 ? 'rpos_cashups_remark_short' : 'rpos_cashups_remark_over', [$money(abs($short_over))]]];
        }
        // GCash off too (#166): said why in the same remark
        if ($gcash_short_over !== null && $gcash_short_over !== 0 && trim($description) === '') {
            return ['description' => ['rpos_cashups_remark_gcash', [$money(abs($gcash_short_over))]]];
        }

        return [];
    }

    /**
     * Cashups::ajax_cashup_total(): the total of what is typed so far; an amount that does not read as one counts 0,
     * as parse_decimals()'s false did
     * @param array<string, mixed> $post
     */
    public static function typed_total(array $post): int
    {
        $v = [];
        foreach (array_keys(self::AMOUNTS) as $field) {
            $amount = Office_rules::amount(Office_rules::text($post, $field), false);
            $v[$field] = is_int($amount) ? $amount : 0;
        }

        return self::total($v['open_amount_cash'], $v['transfer_amount_cash'], $v['closed_amount_cash'], $v['closed_amount_due'], $v['closed_amount_card'], $v['closed_amount_check']);
    }

    /**
     * @param array<string, mixed> $post $_POST
     * @param array{existing: ?array, date_format: string, employee: callable(int): ?array} $ctx
     * @return array{cashup: array<string, mixed>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $ctx): array
    {
        $errors = [];
        $existing = $ctx['existing'];
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $row = [];

        foreach (['open_date' => 'cashups_open_date', 'close_date' => 'cashups_close_date'] as $field => $label) {
            $text = Office_rules::text($post, $field);
            $row[$field] = null;
            if (trim($text) === '') {
                $errors[$field] = ['cashups_date_required', []];
            } elseif (($row[$field] = Office_rules::datetime($text, $ctx['date_format'])) === null) {
                $errors[$field] = ['rpos_office_date_invalid', [$L($label), date($ctx['date_format'])]];
            }
        }

        foreach (self::AMOUNTS as $field => $label) {
            $amount = Office_rules::amount(Office_rules::text($post, $field), false);
            if (($error = Office_rules::amount_error($amount, $label, 'cashups_amount_required', 'cashups_amount_number')) !== null) {
                $errors[$field] = $error;
            }
            $row[$field] = is_int($amount) ? $amount : 0;
        }
        $row['closed_amount_total'] = self::total($row['open_amount_cash'], $row['transfer_amount_cash'], $row['closed_amount_cash'], $row['closed_amount_due'], $row['closed_amount_card'], $row['closed_amount_check']);
        if (strlen(ltrim((string) abs($row['closed_amount_total']), '0')) > Office_rules::WHOLE_DIGITS + 2) {
            $errors['closed_amount_total'] = ['cashups_amount_number', []];
        }

        foreach (['open_employee_id' => 'cashups_open_employee', 'close_employee_id' => 'cashups_close_employee'] as $field => $label) {
            $posted = Office_rules::text($post, $field);
            $kept = $existing !== null && (string) (int) $existing[$field] === $posted;
            if (!ctype_digit($posted) || (!$kept && ($ctx['employee'])((int) $posted) === null)) {
                $errors[$field] = ['rpos_office_employee_invalid', [$L($label)]];
            }
            $row[$field] = ctype_digit($posted) ? (int) $posted : 0;
        }

        $row['note'] = isset($post['note']) ? 1 : 0;
        $row['description'] = Office_rules::text($post, 'description');
        if (Office_rules::too_long($row['description'])) {
            $errors['description'] = Office_rules::too_long_error('cashups_description');
        }
        // never from the form (no Deleted box any more): the list's Delete / Restore change it
        $row['deleted'] = (int) ($existing['deleted'] ?? 0);

        return ['cashup' => $row, 'errors' => $errors];
    }
}

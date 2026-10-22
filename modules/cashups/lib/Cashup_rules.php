<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The cash-up form (RadOSPOS views/cashups/form.php + Cashups::save / ajax_cashup_total), checked on the server.
 * Plain PHP, unit-tested.
 * - Open Date, Close Date: required, in the shop's date and time format (RadOSPOS: a PHP error on anything else).
 * - Open Cash, In/Out Cash, Closed Cash, Dues, Cards, Checks: amounts in the shop's number format, at most 2 decimals;
 *   blank is 0.00 (what the form starts with; MySQL's strict mode refused a blank in RadOSPOS).
 * - Total: Cashups::_calculate_total() of the amounts saved, worked out again on the server (RadOSPOS saved the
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

    /** Cashups::_calculate_total(), in centavos */
    public static function total(int $open, int $transfer, int $closed_cash, int $due, int $card, int $check): int
    {
        return $closed_cash - $open - $transfer + $due + $card + $check;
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
        $row['deleted'] = $existing !== null && isset($post['deleted']) ? 1 : 0;

        return ['cashup' => $row, 'errors' => $errors];
    }
}

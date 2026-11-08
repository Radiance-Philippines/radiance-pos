<?php
require_once __DIR__ . '/Office_rules.php';

/**
 * The expense form (Expenses::save), checked on the server. Plain PHP, unit-tested.
 * - Date: required, in the shop's date and time format.
 * - Supplier: optional, picked from the suggestions (suppliers, as Suppliers::suggest lists them). Tax Code: optional.
 * - Amount: required; Tax: optional (blank is 0.00, what the form starts with); both amounts in the shop's number
 *   format, at most 2 decimals.
 * - Payment Type: one the form offers (get_payment_options: the locale's order, no Due / Check), or the type the
 *   expense already has (the dropdown keeps it, so saving never changes it, never falls back to the first option).
 * - Category: a category not deleted, or the one the expense already has (deleted since). Created By: an employee,
 *   or the one the expense already has, never just any id posted.
 * - Description: optional. Every text at most its column (255; the payment type 40), refused when longer.
 * - Branch (#211; owner, 2026-11-02, dialog: "Expenses get a branch"): blank is the whole shop (shop-wide), else a
 *   branch the form offers (a stock location not archived), or the one the expense already has; a form that sends no
 *   Branch at all (an older caller) leaves a saved expense's branch as it is and makes a new one shop-wide.
 * - Deleted (a saved expense only): ticked marks the expense deleted, unticked brings it back (Expenses::save).
 */
final class Expense_rules
{
    /**
     * get_payment_options() for the shop's payment_options_order: the LOCKED English labels (pos-glossary §0);
     * UPI when the shop's country codes include IN
     * @return array<string, string> value => label
     */
    public static function payment_options(string $order, string $country_codes): array
    {
        $types = match ($order) {
            'debitcreditcash' => ['Debit Card', 'Credit Card', 'Cash'],
            'debitcashcredit' => ['Debit Card', 'Cash', 'Credit Card'],
            'creditdebitcash' => ['Credit Card', 'Debit Card', 'Cash'],
            'creditcashdebit' => ['Credit Card', 'Cash', 'Debit Card'],
            'cashgcash' => ['Cash', 'GCash'],
            default => ['Cash', 'Debit Card', 'Credit Card'],
        };
        if (stripos($country_codes, 'IN') !== false) {
            $types[] = 'UPI';
        }

        return array_combine($types, $types);
    }

    /**
     * @param array<string, mixed> $post $_POST
     * @param array{
     *   existing: ?array, date_format: string, payment_options: array<string, string>,
     *   category: callable(int): ?array, supplier: callable(int): ?array, employee: callable(int): ?array,
     *   location?: callable(int): bool
     * } $ctx location: whether a branch may be chosen (a stock location not archived)
     * @return array{expense: array<string, mixed>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $ctx): array
    {
        $errors = [];
        $existing = $ctx['existing'];
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $kept = static fn (string $field, string $posted): bool => $existing !== null && $existing[$field] !== null && (string) $existing[$field] === $posted;

        $date_text = Office_rules::text($post, 'date');
        $date = null;
        if (trim($date_text) === '') {
            $errors['date'] = ['expenses_date_required', []];
        } else {
            $date = Office_rules::datetime($date_text, $ctx['date_format']);
            if ($date === null) {
                $errors['date'] = ['rpos_office_date_invalid', [$L('expenses_date'), date($ctx['date_format'])]];
            }
        }

        $supplier_id = null;
        $posted_supplier = Office_rules::text($post, 'supplier_id');
        if ($posted_supplier !== '') {
            if (ctype_digit($posted_supplier) && ($kept('supplier_id', $posted_supplier) || ($ctx['supplier'])((int) $posted_supplier) !== null)) {
                $supplier_id = (int) $posted_supplier;
            } else {
                $errors['supplier_name'] = ['rpos_office_choose', [$L('expenses_supplier_name')]];
            }
        }

        $tax_code = Office_rules::text($post, 'supplier_tax_code');
        if (Office_rules::too_long($tax_code)) {
            $errors['supplier_tax_code'] = Office_rules::too_long_error('expenses_supplier_tax_code');
        }

        $amount = Office_rules::amount(Office_rules::text($post, 'amount'), true);
        if (($error = Office_rules::amount_error($amount, 'expenses_amount', 'expenses_amount_required', 'expenses_amount_number')) !== null) {
            $errors['amount'] = $error;
        }
        $tax = Office_rules::amount(Office_rules::text($post, 'tax_amount'), false);
        if (($error = Office_rules::amount_error($tax, 'expenses_tax_amount', 'rpos_office_tax_amount_number', 'rpos_office_tax_amount_number')) !== null) {
            $errors['tax_amount'] = $error;
        }

        $payment = Office_rules::text($post, 'payment_type');
        if (!isset($ctx['payment_options'][$payment]) && !$kept('payment_type', $payment)) {
            $errors['payment_type'] = ['rpos_office_payment_invalid', []];
        } elseif (Office_rules::too_long($payment, Office_rules::PAYMENT_TYPE_MAX)) {
            $errors['payment_type'] = Office_rules::too_long_error('expenses_payment', Office_rules::PAYMENT_TYPE_MAX);
        }

        $category = Office_rules::text($post, 'expense_category_id');
        if ($category === '') {
            $errors['category'] = ['expenses_category_required', []];
        } elseif (!ctype_digit($category) || (!$kept('expense_category_id', $category) && ($ctx['category'])((int) $category) === null)) {
            $errors['category'] = ['rpos_office_category_invalid', []];
        }

        $employee = Office_rules::text($post, 'employee_id');
        if (!ctype_digit($employee) || (!$kept('employee_id', $employee) && ($ctx['employee'])((int) $employee) === null)) {
            $errors['employee_id'] = ['rpos_office_employee_invalid', [$L('expenses_employee')]];
        }

        $description = Office_rules::text($post, 'description');
        if (Office_rules::too_long($description)) {
            $errors['description'] = Office_rules::too_long_error('expenses_description');
        }

        [$location, $location_error] = self::location($post, $existing !== null && isset($existing['location_id']) ? (int) $existing['location_id'] : null, $existing !== null, $ctx['location'] ?? null);
        if ($location_error !== null) {
            $errors['location_id'] = $location_error;
        }

        return [
            'expense' => [
                'date' => $date,
                'supplier_id' => $supplier_id,
                'supplier_tax_code' => $tax_code,
                'amount' => is_int($amount) ? $amount : 0,
                'tax_amount' => is_int($tax) ? $tax : 0,
                'payment_type' => $payment,
                'expense_category_id' => ctype_digit($category) ? (int) $category : 0,
                'description' => $description,
                'employee_id' => ctype_digit($employee) ? (int) $employee : 0,
                // never from the form (no Deleted box any more): the list's Delete / Restore change it
                'deleted' => (int) ($existing['deleted'] ?? 0),
                'location_id' => $location,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * The Branch posted (#211): '' the whole shop (null), a branch $may_choose allows, or the one already saved ($kept);
     * no Branch posted at all: the saved one as it is ($saved: the expense exists), else shop-wide
     * @param callable(int): bool|null $may_choose
     * @return array{0: ?int, 1: array{0: string, 1: list<string>}|null} the branch (null: shop-wide), the error
     */
    public static function location(array $post, ?int $kept, bool $saved, ?callable $may_choose): array
    {
        if (!array_key_exists('location_id', $post)) {
            return [$saved ? $kept : null, null];
        }
        $text = Office_rules::text($post, 'location_id');
        if ($text === '') {
            return [null, null];
        }
        if (ctype_digit($text) && strlen($text) <= 10 && ((int) $text === $kept || ($may_choose !== null && $may_choose((int) $text)))) {
            return [(int) $text, null];
        }

        return [$kept, ['rpos_expenses_branch_invalid', []]];
    }
}

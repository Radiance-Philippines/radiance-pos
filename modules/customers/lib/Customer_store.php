<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_store.php';

/**
 * The customer reads and writes (RadOSPOS models/Customer.php): the person and the customer row in one
 * Db::transaction(), the soft delete (or, with "enforce privacy", the scrambled delete), the CSV import through
 * Db::in_batches(), and the figures the list and the Stats tab show (Customer::get_stats), on integers.
 */
final class Customer_store
{
    /** sales.sale_status of a completed sale */
    public const COMPLETED = 0;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Customer::get_info: the customer with its person, or null */
    public function customer(int $person_id): ?array
    {
        return $this->db->row('SELECT c.*, p.* FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.person_id = :id', ['id' => $person_id]);
    }

    /** Customer::check_email_exists: another customer, not deleted, has this email (a blank email never clashes) */
    public function email_taken(string $email, ?int $person_id): bool
    {
        if ($email === '') {
            return false;
        }

        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE p.email = :e AND c.deleted = 0' . ($person_id !== null ? ' AND c.person_id != :id' : ''),
            ['e' => $email] + ($person_id !== null ? ['id' => $person_id] : [])
        ) > 0;
    }

    /** Customer::check_account_number_exists: another customer (deleted ones too: the unique key covers them) */
    public function account_taken(string $account_number, ?int $person_id): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {customers} WHERE account_number = :a' . ($person_id !== null ? ' AND person_id != :id' : ''),
            ['a' => $account_number] + ($person_id !== null ? ['id' => $person_id] : [])
        ) > 0;
    }

    /**
     * Customer::save_customer: $person_id null (or not a customer) adds one
     * @param array<string, mixed> $person People_rules::parse()'s person
     * @param array<string, mixed> $customer Customer_rules::parse()'s customer
     * @return int the customer's person id
     */
    public function save(?int $person_id, array $person, array $customer): int
    {
        return $this->db->transaction(function (object $db) use ($person_id, $person, $customer): int {
            if ($person_id !== null && $this->customer($person_id) === null) {
                $person_id = null;
            }
            $new = $person_id === null;
            $before = $new ? null : $this->customer($person_id);
            $person_id = People_store::save($db, $person_id, $person);
            if ($new) {
                $db->insert('customers', ['person_id' => $person_id] + $customer + ['deleted' => 0]);
            } else {
                $db->update('customers', $customer, 'person_id = :id', ['id' => $person_id]);
            }
            // the activity log (#97): an SC / PWD / NAAC / Solo Parent code or a discount given, changed or taken off
            [$was, $is] = \Radiance\Activity::changed($before ?? ['discount_code' => '', 'discount' => 0, 'discount_type' => 0], $customer, ['discount_code', 'discount', 'discount_type']);
            if ($was !== []) {
                \Radiance\Activity::log($db, 'customer.discount', 'customers', $person_id, trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')) . ' · ' . ((string) ($before['discount_code'] ?? '') !== '' ? (string) $before['discount_code'] : '—') . ' → ' . ((string) ($customer['discount_code'] ?? '') !== '' ? (string) $customer['discount_code'] : '—'), $was, $is);
            }

            return $person_id;
        });
    }

    /**
     * Customer::delete for each ticked customer, in one transaction: deleted = 1, or with enforce_privacy the person's
     * details wiped and the customer's reset (the name becomes the id), as OSPOS
     * @param list<int> $person_ids
     * @return list<array{person_id: int, email: string}> the customers deleted, with the email they had (for MailChimp)
     */
    public function delete(array $person_ids, bool $enforce_privacy): array
    {
        if ($person_ids === []) {
            return [];
        }

        return $this->db->transaction(function (object $db) use ($person_ids, $enforce_privacy): array {
            $done = [];
            foreach ($person_ids as $id) {
                $row = $this->customer((int) $id);
                if ($row === null) {
                    continue;
                }
                if ($enforce_privacy) {
                    $db->update('people', [
                        'first_name' => (string) $id, 'last_name' => (string) $id, 'phone_number' => '', 'email' => '', 'gender' => null,
                        'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
                    ], 'person_id = :id', ['id' => $id]);
                    $db->update('customers', [
                        'consent' => 0, 'company_name' => null, 'account_number' => null, 'tax_id' => '', 'taxable' => 0, 'discount' => 0,
                        'discount_type' => 0, 'package_id' => null, 'points' => null, 'sales_tax_code_id' => null, 'deleted' => 1,
                    ], 'person_id = :id', ['id' => $id]);
                } else {
                    $db->update('customers', ['deleted' => 1], 'person_id = :id', ['id' => $id]);
                }
                $done[] = ['person_id' => (int) $id, 'email' => (string) $row['email']];
            }

            return $done;
        });
    }

    /**
     * The CSV import's checked rows (Customer_import::check), written in batches (Db::in_batches): a person and a
     * customer each
     * @param list<array{person: array<string, mixed>, customer: array<string, mixed>}> $rows
     * @return int rows written
     */
    public function import(array $rows): int
    {
        return $this->db->in_batches($rows, static function (object $db, array $row): void {
            $person_id = People_store::save($db, null, $row['person']);
            $db->insert('customers', ['person_id' => $person_id] + $row['customer'] + ['deleted' => 0]);
        });
    }

    /**
     * "Total Spent" for a page of the list (get_stats()->total per row, one query): payments less cash refunds of the
     * customer's completed sales that have item lines
     * @param list<int> $person_ids
     * @return array<int, int> person id => centavos
     */
    public function totals(array $person_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $person_ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT s.customer_id, SUM(p.payment_amount - p.cash_refund) AS total
             FROM {sales} s JOIN {sales_payments} p ON p.sale_id = s.sale_id
             WHERE s.customer_id IN (' . implode(',', $ids) . ') AND s.sale_status = :completed
               AND EXISTS (SELECT 1 FROM {sales_items} i WHERE i.sale_id = s.sale_id)
             GROUP BY s.customer_id',
            ['completed' => self::COMPLETED]
        );

        return array_map('intval', array_column($rows, 'total', 'customer_id'));
    }

    /**
     * Customer::get_stats, the Stats tab, as MySQL computed it: one row per payment of each completed sale that has item
     * lines (a sale paid in two payments counts its lines and quantity twice, as there), then
     * total / min / max / average of the payment amounts less cash refunds (AVG keeps 6 decimals), the average of each
     * sale's average line discount (6 decimals, then 10, then ROUND to the currency decimals, half up), the quantity
     * (ROUND to the quantity decimals, half up)
     * @return array{total: int, min: int, max: int, average_micro: int, avg_discount: string, quantity: string}|null
     *   money in centavos; average_micro in millionths of a peso; null when the customer has no such sale
     */
    public function stats(int $person_id, int $totals_decimals, int $quantity_decimals): ?array
    {
        $rows = $this->db->select(
            'WITH lines AS (
                SELECT s.sale_id, SUM(i.discount) AS discount_sum, COUNT(*) AS line_count, SUM(i.quantity_purchased) AS quantity
                FROM {sales} s JOIN {sales_items} i ON i.sale_id = s.sale_id
                WHERE s.customer_id = :id GROUP BY s.sale_id
             )
             SELECT p.payment_amount - p.cash_refund AS amount, l.discount_sum, l.line_count, l.quantity
             FROM {sales} s JOIN {sales_payments} p ON p.sale_id = s.sale_id JOIN lines l ON l.sale_id = s.sale_id
             WHERE s.customer_id = :id AND s.sale_status = :completed',
            ['id' => $person_id, 'completed' => self::COMPLETED]
        );

        return self::summarize($rows, $totals_decimals, $quantity_decimals);
    }

    /** The arithmetic of stats(), on the joined rows (each: amount, discount_sum, line_count, quantity) */
    public static function summarize(array $rows, int $totals_decimals, int $quantity_decimals): ?array
    {
        if ($rows === []) {
            return null;
        }
        $amounts = array_map(static fn (array $r): int => (int) $r['amount'], $rows);
        $total = array_sum($amounts);
        $n = count($rows);
        // AVG(DECIMAL(15,2)) has 6 decimals; each sale's AVG(discount) too, the AVG of those 10
        $discount_micro = 0;
        $quantity = 0;
        foreach ($rows as $r) {
            $discount_micro += \Radiance\Money::round_div((int) $r['discount_sum'] * 10000, max(1, (int) $r['line_count']));
            $quantity += (int) $r['quantity'];
        }
        $discount_e10 = \Radiance\Money::round_div($discount_micro * 10000, $n);
        $td = max(0, min(10, $totals_decimals));
        $qd = max(0, min(3, $quantity_decimals));

        return [
            'total' => $total,
            'min' => min($amounts),
            'max' => max($amounts),
            'average_micro' => \Radiance\Money::round_div($total * 10000, $n),
            'avg_discount' => \Radiance\Money::to_decimal(\Radiance\Money::rescale($discount_e10, 10, $td), $td),
            'quantity' => \Radiance\Money::to_decimal(\Radiance\Money::rescale($quantity, 3, $qd), $qd),
        ];
    }
}

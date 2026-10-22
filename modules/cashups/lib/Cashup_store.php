<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';
require_once __DIR__ . '/Cashup_rules.php';

/**
 * The cash-up reads and writes (RadOSPOS models/Cashup.php) and the figures RadOSPOS fills in when a cash-up is closed
 * (Cashups::view), on the shop's file. Every write is one Db::transaction(); deleting marks the cash-up deleted.
 *
 * Closing (Cashups::view, an open cash-up: all four closed amounts 0): the close date becomes now, and
 *   Closed Cash = Open Cash + In/Out Cash
 *               + the Cash payments of the completed sales, returns and invoices since the open date
 *                 (reports/Summary_payments: SUM(payment_amount - cash_refund) of the payment type exactly "Cash";
 *                 GCash, Cash Adjustment and gift cards are not Cash there)
 *               - every expense not deleted whose payment type CONTAINS "Cash" (Expense::get_payments_summary with
 *                 only_cash: a LIKE, so GCash expenses come off too), over the same days
 *   Dues   = the Due payments;   Cards = the Debit Card and Credit Card payments;   Checks = the Check payments
 *   Total  = Closed Cash - Open Cash - In/Out Cash + Dues + Cards + Checks (Cashups::_calculate_total)
 * With the shop's date_or_time_format off (the usual), "since the open date" is whole days: DATE(sale_time) and
 * DATE(expense date) from the open DAY to today; with it on, sale_time / date between the open moment and now.
 * The sales' payments are summed as stored (centavos), so the figures equal RadOSPOS's for the same day. (core/Pos
 * Takings works one sale at a time and the Daily Sales summary takes every completed sale; the cash-up takes only
 * the POS, invoice and return sales, as reports/Summary_payments does, so it has its own sum.)
 */
final class Cashup_store
{
    /** reports/Summary_payments with sale_type 'complete': POS, invoice and return sales, completed */
    private const SALE_TYPES = [0, 1, 4];

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Cashup::get_info(): the cash-up (deleted or not) with the two employees' names, or null */
    public function cashup(int $cashup_id): ?array
    {
        return $this->db->row(
            'SELECT c.*, o.first_name AS open_first_name, o.last_name AS open_last_name, x.first_name AS close_first_name, x.last_name AS close_last_name
             FROM {cash_up} c
             LEFT JOIN {people} o ON o.person_id = c.open_employee_id
             LEFT JOIN {people} x ON x.person_id = c.close_employee_id
             WHERE c.cashup_id = :id',
            ['id' => $cashup_id]
        );
    }

    /** Cashups::view: a saved cash-up whose four closed amounts are all 0 is being closed */
    public static function is_open(array $cashup): bool
    {
        return (int) $cashup['closed_amount_cash'] === 0 && (int) $cashup['closed_amount_due'] === 0
            && (int) $cashup['closed_amount_card'] === 0 && (int) $cashup['closed_amount_check'] === 0;
    }

    /**
     * The figures the close form starts with (see the class comment)
     * @param string $now 'Y-m-d H:i:s', the shop's time
     * @param bool $date_and_time the shop's date_or_time_format
     * @return array{close_date: string, closed_amount_cash: int, closed_amount_due: int, closed_amount_card: int, closed_amount_check: int, closed_amount_total: int, cash_sales: int, cash_expenses: int}
     */
    public function closing(array $cashup, string $now, bool $date_and_time): array
    {
        $open = (int) $cashup['open_amount_cash'];
        $transfer = (int) $cashup['transfer_amount_cash'];
        $from = (string) $cashup['open_date'];
        $payments = $this->payments($from, $now, $date_and_time);
        $cash_sales = $payments[\Radiance\Pos\Payment::CASH] ?? 0;
        $cash_expenses = $this->cash_expenses($from, $now, $date_and_time);
        $cash = $open + $transfer + $cash_sales - $cash_expenses;
        $due = $payments[\Radiance\Pos\Payment::DUE] ?? 0;
        $card = ($payments['Debit Card'] ?? 0) + ($payments['Credit Card'] ?? 0);
        $check = $payments['Check'] ?? 0;

        return [
            'close_date' => $now,
            'closed_amount_cash' => $cash,
            'closed_amount_due' => $due,
            'closed_amount_card' => $card,
            'closed_amount_check' => $check,
            'closed_amount_total' => Cashup_rules::total($open, $transfer, $cash, $due, $card, $check),
            'cash_sales' => $cash_sales,
            'cash_expenses' => $cash_expenses,
        ];
    }

    /**
     * reports/Summary_payments' "Payments" rows: per payment type (grouped without regard to case, as MySQL did; the
     * type compared exactly afterwards, as Cashups::view's ==), SUM(payment_amount - cash_refund) of the completed
     * POS, invoice and return sales in the range
     * @return array<string, int> payment type => centavos
     */
    public function payments(string $from, string $to, bool $date_and_time): array
    {
        [$range, $params] = self::range('s.sale_time', $from, $to, $date_and_time);
        $rows = $this->db->select(
            'SELECT p.payment_type, SUM(p.payment_amount - p.cash_refund) AS trans_amount
             FROM {sales} s LEFT JOIN {sales_payments} p ON p.sale_id = s.sale_id
             WHERE s.sale_status = 0 AND s.sale_type IN (' . implode(', ', self::SALE_TYPES) . ') AND ' . $range . '
             GROUP BY p.payment_type',
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            if ($row['payment_type'] !== null) {
                $out[(string) $row['payment_type']] = (int) $row['trans_amount'];
            }
        }

        return $out;
    }

    /** Expense::get_payments_summary(only_cash, not deleted): the amounts of the expenses whose type contains "Cash" */
    public function cash_expenses(string $from, string $to, bool $date_and_time): int
    {
        [$range, $params] = self::range('e.date', $from, $to, $date_and_time);

        return (int) $this->db->value(
            "SELECT COALESCE(SUM(e.amount), 0) FROM {expenses} e WHERE e.deleted = 0 AND e.payment_type LIKE :cash ESCAPE '!' AND " . $range,
            $params + ['cash' => Office_rules::like(\Radiance\Pos\Payment::CASH)]
        );
    }

    /**
     * The range condition: whole days (DATE(column) BETWEEN the two days) or the two moments (column BETWEEN them)
     * @return array{0: string, 1: array<string, string>}
     */
    public static function range(string $column, string $from, string $to, bool $date_and_time): array
    {
        if ($date_and_time) {
            return ["$column BETWEEN :range_from AND :range_to", ['range_from' => $from, 'range_to' => $to]];
        }
        $next = (new DateTimeImmutable(substr($to, 0, 10)))->modify('+1 day')->format('Y-m-d');

        return ["$column >= :range_from AND $column < :range_to", ['range_from' => substr($from, 0, 10), 'range_to' => $next]];
    }

    /**
     * Cashup::save(): a new cash-up ($cashup_id null, or not a cash-up) or the changed one
     * @return int the cash-up's id
     */
    public function save(?int $cashup_id, array $cashup): int
    {
        return $this->db->transaction(function (object $db) use ($cashup_id, $cashup): int {
            if ($cashup_id !== null && $this->cashup($cashup_id) !== null) {
                $db->update('cash_up', $cashup, 'cashup_id = :id', ['id' => $cashup_id]);

                return $cashup_id;
            }

            return $db->insert('cash_up', $cashup);
        });
    }

    /** Cashup::delete_list(): the ticked cash-ups marked deleted, in one transaction */
    public function delete(array $cashup_ids): int
    {
        if ($cashup_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($cashup_ids): int {
            $done = 0;
            foreach ($cashup_ids as $id) {
                $done += $db->exec('UPDATE {cash_up} SET deleted = 1 WHERE cashup_id = :id', ['id' => (int) $id]);
            }

            return $done;
        });
    }
}

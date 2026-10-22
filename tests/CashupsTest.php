<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/cashups on a real SQLite shop file (tests/TaxesStoreTest.php's shop): the figures a cash-up is closed with
 * (RadOSPOS Cashups::view: reports/Summary_payments' payments of the completed sales, returns and invoices, less the
 * expenses whose type contains "Cash"), in date mode and in date-and-time mode; the Total's arithmetic; the form's
 * checks; saving, deleting and the list. tools comparison: every day of two shops matched RadOSPOS's own SQL.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashups_list.php';

final class CashupsTest extends TestCase
{
    private Db $db;
    private string $file;
    private Cashup_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashups');
        $this->store = new Cashup_store($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    /** @param list<array{0: string, 1: int, 2: int, 3?: int}> $payments type, amount, refund, cash adjustment */
    private function sale(string $time, int $status, int $type, array $payments): void
    {
        $this->db->transaction(function (Db $db) use ($time, $status, $type, $payments): void {
            $id = $db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => $status, 'sale_type' => $type]);
            foreach ($payments as $p) {
                $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $p[0], 'payment_amount' => $p[1], 'cash_refund' => $p[2], 'cash_adjustment' => $p[3] ?? 0, 'employee_id' => 1, 'payment_time' => $time]);
            }
        });
    }

    private function expense(string $date, int $amount, string $type, int $deleted = 0): void
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM {expense_categories}') === 0) {
            $this->db->insert('expense_categories', ['category_name' => 'Utilities', 'category_description' => '', 'deleted' => 0]);
        }
        $this->db->insert('expenses', ['date' => $date, 'amount' => $amount, 'payment_type' => $type, 'expense_category_id' => 1, 'description' => '', 'employee_id' => 1, 'deleted' => $deleted]);
    }

    private function day(): void
    {
        $this->sale('2026-10-22 07:59:00', 0, 0, [['Cash', 50000, 12050]]);            // 379.50 cash (change given 120.50)
        $this->sale('2026-10-22 09:00:00', 0, 0, [['GCash', 20000, 0]]);               // not Cash
        $this->sale('2026-10-22 10:00:00', 0, 0, [['Cash', 10000, 0], ['Cash Adjustment', -25, 0, 1]]); // the rounding is not Cash
        $this->sale('2026-10-22 11:00:00', 0, 4, [['Cash', -5000, 0]]);                // a return
        $this->sale('2026-10-22 12:00:00', 0, 1, [['Debit Card', 30000, 0]]);          // an invoice
        $this->sale('2026-10-22 13:00:00', 1, 0, [['Cash', 99900, 0]]);                // suspended
        $this->sale('2026-10-22 13:30:00', 2, 0, [['Cash', 88800, 0]]);                // canceled
        $this->sale('2026-10-22 14:00:00', 0, 2, [['Cash', 77700, 0]]);                // a work order
        $this->sale('2026-10-22 18:00:00', 0, 0, [['Due', 15000, 0], ['Credit Card', 7000, 0], ['Check', 3000, 0], ['Gift Card:1', 4000, 0]]);
        $this->sale('2026-10-22 15:00:00', 0, 0, []);                                  // no payment
        $this->sale('2026-10-21 23:59:59', 0, 0, [['Cash', 100000, 0]]);               // the day before
        $this->sale('2026-10-23 00:00:00', 0, 0, [['Cash', 100000, 0]]);               // the day after
        $this->expense('2026-10-22 09:00:00', 5000, 'Cash');
        $this->expense('2026-10-22 19:00:00', 2000, 'GCash');                         // contains "Cash": comes off
        $this->expense('2026-10-22 10:00:00', 1000, 'Debit Card');
        $this->expense('2026-10-22 10:00:00', 99900, 'Cash', 1);                      // deleted
        $this->expense('2026-10-21 10:00:00', 500, 'Cash');
    }

    public function test_closing_with_whole_days(): void
    {
        $this->day();
        $open = ['open_amount_cash' => 100000, 'transfer_amount_cash' => 20000, 'open_date' => '2026-10-22 09:30:00'];
        $payments = $this->store->payments('2026-10-22 09:30:00', '2026-10-22 21:00:00', false);
        ksort($payments);
        $this->assertSame(['Cash' => 42950, 'Cash Adjustment' => -25, 'Check' => 3000, 'Credit Card' => 7000, 'Debit Card' => 30000, 'Due' => 15000, 'GCash' => 20000, 'Gift Card:1' => 4000], $payments);
        $closing = $this->store->closing($open, '2026-10-22 21:00:00', false);
        $this->assertSame([
            'close_date' => '2026-10-22 21:00:00',
            // 1,000.00 + 200.00 + (379.50 + 100.00 - 50.00) - (50.00 + 20.00)
            'closed_amount_cash' => 155950,
            'closed_amount_due' => 15000,
            'closed_amount_card' => 37000,
            'closed_amount_check' => 3000,
            // 1,559.50 - 1,000.00 - 200.00 + 150.00 + 370.00 + 30.00
            'closed_amount_total' => 90950,
            'cash_sales' => 42950,
            'cash_expenses' => 7000,
        ], $closing);

        // opened the day before and closed today: both days
        $two_days = $this->store->closing(['open_date' => '2026-10-21 08:00:00'] + $open, '2026-10-22 21:00:00', false);
        $this->assertSame(155950 + 100000 - 500, $two_days['closed_amount_cash']);
    }

    public function test_closing_with_date_and_time(): void
    {
        $this->day();
        $open = ['open_amount_cash' => 100000, 'transfer_amount_cash' => -10000, 'open_date' => '2026-10-22 08:00:00'];
        $closing = $this->store->closing($open, '2026-10-22 17:00:00', true);
        // 07:59 and 18:00 sales are outside; the 19:00 GCash expense too
        $this->assertSame(100000 - 10000 + (10000 - 5000) - 5000, $closing['closed_amount_cash']);
        $this->assertSame([0, 30000, 0], [$closing['closed_amount_due'], $closing['closed_amount_card'], $closing['closed_amount_check']]);
        $this->assertSame($closing['closed_amount_cash'] - 100000 + 10000 + 30000, $closing['closed_amount_total']);
    }

    public function test_the_total_and_what_the_form_takes(): void
    {
        $this->assertSame(90950, Cashup_rules::total(100000, 20000, 155950, 15000, 37000, 3000));
        $this->assertSame(-120000, Cashup_rules::typed_total(['open_amount_cash' => '1,000.00', 'transfer_amount_cash' => '200', 'closed_amount_cash' => 'abc']), 'not a number counts 0');

        $ctx = ['existing' => null, 'date_format' => 'm/d/Y h:i:s A', 'employee' => static fn (int $id): ?array => $id === 1 ? ['person_id' => 1] : null];
        $post = [
            'open_date' => '10/22/2026 08:00:00 AM', 'close_date' => '10/22/2026 09:00:00 PM', 'open_employee_id' => '1', 'close_employee_id' => '1',
            'open_amount_cash' => '1,000.00', 'transfer_amount_cash' => '200.00', 'closed_amount_cash' => '1,559.50', 'closed_amount_due' => '150.00',
            'closed_amount_card' => '370.00', 'closed_amount_check' => '30.00', 'closed_amount_total' => '999,999.99', 'note' => '1', 'description' => 'Hapon', 'deleted' => '1',
        ];
        $parsed = Cashup_rules::parse($post, $ctx);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame([
            'open_date' => '2026-10-22 08:00:00', 'close_date' => '2026-10-22 21:00:00', 'open_amount_cash' => 100000, 'transfer_amount_cash' => 20000,
            'closed_amount_cash' => 155950, 'closed_amount_due' => 15000, 'closed_amount_card' => 37000, 'closed_amount_check' => 3000,
            'closed_amount_total' => 90950, 'open_employee_id' => 1, 'close_employee_id' => 1, 'note' => 1, 'description' => 'Hapon', 'deleted' => 0,
        ], $parsed['cashup'], 'the Total is worked out again; a new cash-up has no Deleted box');

        $bad = Cashup_rules::parse(['open_date' => '', 'close_date' => '10/22/2026', 'closed_amount_cash' => '1.555', 'closed_amount_due' => 'x', 'open_employee_id' => '9', 'description' => str_repeat('d', 256)] + $post, $ctx);
        $this->assertSame(['open_date', 'close_date', 'closed_amount_cash', 'closed_amount_due', 'open_employee_id', 'description'], array_keys($bad['errors']));
        $this->assertSame(['cashups_date_required', []], $bad['errors']['open_date']);
        $this->assertSame(['cashups_amount_number', []], $bad['errors']['closed_amount_due']);
        $this->assertSame('Choose Opened By from the list.', Office_rules::message($bad['errors']['open_employee_id']));

        // blank amounts are 0.00; a saved cash-up keeps its (deleted) employee
        $kept = Cashup_rules::parse(['closed_amount_due' => '', 'open_employee_id' => '9'] + $post, ['existing' => ['open_employee_id' => 9, 'close_employee_id' => 1]] + $ctx);
        $this->assertSame([], $kept['errors']);
        $this->assertSame([0, 9, 1], [$kept['cashup']['closed_amount_due'], $kept['cashup']['open_employee_id'], $kept['cashup']['deleted']]);
    }

    public function test_saving_reopening_deleting_and_the_list(): void
    {
        $this->day();
        $row = ['open_date' => '2026-10-22 09:30:00', 'close_date' => '2026-10-22 09:30:00', 'open_amount_cash' => 100000, 'transfer_amount_cash' => 20000,
            'closed_amount_cash' => 0, 'closed_amount_due' => 0, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => -120000,
            'open_employee_id' => 1, 'close_employee_id' => 1, 'note' => 0, 'description' => 'Umaga', 'deleted' => 0];
        $id = $this->store->save(null, $row);
        $saved = $this->store->cashup($id);
        $this->assertTrue(Cashup_store::is_open($saved), 'opened: its closed amounts are 0');
        $this->assertSame('Test', $saved['open_first_name']);
        $closing = $this->store->closing($saved, '2026-10-22 21:00:00', false);
        $this->store->save($id, array_intersect_key($closing, $row) + $row);
        $this->assertFalse(Cashup_store::is_open($this->store->cashup($id)), 'closed: shows what was saved from now on');
        $this->assertSame([155950, 90950], [(int) $this->store->cashup($id)['closed_amount_cash'], (int) $this->store->cashup($id)['closed_amount_total']]);

        $other = $this->store->save(null, ['open_date' => '2026-10-21 08:00:00'] + $row);
        $list = function (array $get, array $flags = []): array {
            $query = new Table_query(Cashups_list::spec(['start_date' => '2026-10-22', 'end_date' => '2026-10-22', 'flags' => $flags + ['is_deleted' => false]]));
            [$sql, $params] = $query->rows_sql($query->state($get, 25));

            return array_map('intval', array_column($this->db->select($sql, $params), 'cashup_id'));
        };
        $this->assertSame([$id], $list([]), 'opened on the day');
        $this->assertSame([$id], $list(['search' => '909.50']), 'the total as MySQL writes it');
        $this->assertSame([$id], $list(['search' => 'Test Cashier']));
        $this->assertSame([], $list(['search' => 'nobody']));
        $this->assertSame(1, $this->store->delete([$id]));
        $this->assertSame([], $list([]));
        $this->assertSame([$id], $list([], ['is_deleted' => true]));
        $this->assertNotNull($other);
    }
}

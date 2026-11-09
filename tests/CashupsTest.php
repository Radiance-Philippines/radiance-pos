<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/cashups on a real SQLite shop file (tests/TaxesStoreTest.php's shop): the figures a cash-up is closed with
 * (Cashups::view: reports/Summary_payments' payments of the completed sales, returns and invoices, less the
 * expenses paid in Cash: #211, a count closed before keeps every type containing "Cash"), in date mode and in
 * date-and-time mode; the Total's arithmetic; the form's
 * checks; saving, deleting and the list. tools comparison: every day of two shops matched the reference SQL.
 * Reconciling at close (#94): what the drawer should hold line by line (closing()'s own arithmetic), SHORT / OVER, the
 * shift's other payments, the count by denomination, the checks of a close, the BIR readings reading the same cash-up,
 * the figures, the slip and the list in words.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashups_list.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_sales.php';

final class CashupsTest extends TestCase
{
    private Db $db;
    private string $file;
    private Cashup_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office', 'rpos_cashups'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashups');
        rpos_test_live_tables($this->db);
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
        $this->expense('2026-10-22 19:00:00', 2000, 'GCash');                         // not cash (#211): stays, but in a count closed before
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
            // 1,000.00 + 200.00 + (379.50 + 100.00 - 50.00) - 50.00 (the GCash expense is not cash, #211)
            'closed_amount_cash' => 157950,
            'closed_amount_due' => 15000,
            'closed_amount_card' => 37000,
            'closed_amount_check' => 3000,
            // 1,579.50 - 1,000.00 - 200.00 + 150.00 + 370.00 + 30.00
            'closed_amount_total' => 92950,
            'cash_sales' => 42950,
            'cash_expenses' => 5000,
            // #212: no cash-in or cash-out in this count
            'wallet_cash' => 0,
            'cash_moves' => 0,
        ], $closing);

        // opened the day before and closed today: both days
        $two_days = $this->store->closing(['open_date' => '2026-10-21 08:00:00'] + $open, '2026-10-22 21:00:00', false);
        $this->assertSame(157950 + 100000 - 500, $two_days['closed_amount_cash']);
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
        $this->assertSame('Choose Opened by from the list.', Office_rules::message($bad['errors']['open_employee_id']));

        // blank amounts are 0.00; a saved cash-up keeps its (deleted) employee
        $kept = Cashup_rules::parse(['closed_amount_due' => '', 'open_employee_id' => '9'] + $post, ['existing' => ['open_employee_id' => 9, 'close_employee_id' => 1, 'deleted' => 1]] + $ctx);
        $this->assertSame([], $kept['errors']);
        $this->assertSame([0, 9, 1], [$kept['cashup']['closed_amount_due'], $kept['cashup']['open_employee_id'], $kept['cashup']['deleted']], 'archived stays archived when saved');
        // no Deleted box any more (owner, 2026-11-08): a posted one is not read; the list's Delete / Restore change it
        $shown = Cashup_rules::parse(['deleted' => '1'] + $post, ['existing' => ['open_employee_id' => 1, 'close_employee_id' => 1, 'deleted' => 0]] + $ctx);
        $this->assertSame(0, $shown['cashup']['deleted']);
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
        $this->assertSame([157950, 92950], [(int) $this->store->cashup($id)['closed_amount_cash'], (int) $this->store->cashup($id)['closed_amount_total']]);
        $this->assertSame(Cashup_store::CASH_ONLY, $this->store->cash_rule($this->store->cashup($id)), 'closed from #211 on: kept with the count');

        $other = $this->store->save(null, ['open_date' => '2026-10-21 08:00:00'] + $row);
        $list = function (array $get, string $status = 'active'): array {
            $query = new Table_query(Cashups_list::spec(['start_date' => '2026-10-22', 'end_date' => '2026-10-22', 'flags' => [], 'status' => $status]));
            [$sql, $params] = $query->rows_sql($query->state($get, 25));

            return array_map('intval', array_column($this->db->select($sql, $params), 'cashup_id'));
        };
        $this->assertSame([$id], $list([]), 'opened on the day');
        $this->assertSame([$id], $list(['search' => '929.50']), 'the total as MySQL writes it');
        $this->assertSame([$id], $list(['search' => 'Test Cashier']));
        $this->assertSame([], $list(['search' => 'nobody']));
        $this->assertSame(1, $this->store->delete([$id]));
        $this->assertSame([], $list([]));
        // Delete moves it to Archived (owner, 2026-11-08: a soft delete, no Deleted box); All has both
        $this->assertSame([$id], $list([], 'archived'));
        $this->assertSame(1, $this->store->restore([$id]));
        $this->assertSame([$id], $list([]), 'Restore: Active again');
        $this->assertNotNull($other);
    }

    // =========================================================================================================
    // Reconciling the drawer at close (#94)
    // =========================================================================================================

    public function test_what_the_drawer_should_hold_line_by_line(): void
    {
        $this->day();
        $this->sale('2026-10-22 16:00:00', 0, 0, [['Withholding Tax', 2000, 0], ['Cash', 8000, 0]]);
        $this->sale('2026-10-22 16:30:00', 0, 0, [['Gift Card:2', 1000, 0]]);
        $open = ['open_amount_cash' => 100000, 'transfer_amount_cash' => 20000, 'open_date' => '2026-10-22 09:30:00'];
        $closing = $this->store->closing($open, '2026-10-22 21:00:00', false);
        $r = $this->store->reconcile($open, '2026-10-22 21:00:00', false, 160000);
        // 1,000.00 + (379.50 + 100.00 + 80.00) - 50.00 + 200.00 - 50.00 = 1,659.50
        $this->assertSame([100000, 20000, 55950, 5000, 5000, 165950], [$r['opening'], $r['transfer'], $r['cash_sales'], $r['cash_refunds'], $r['cash_expenses'], $r['expected']]);
        $this->assertSame($closing['closed_amount_cash'], $r['expected'], 'closing()\'s own arithmetic (the BIR readings\' too)');
        $this->assertSame($closing['cash_sales'], $r['cash_sales'] - $r['cash_refunds']);
        $this->assertSame($r['opening'] + $r['cash_sales'] - $r['cash_refunds'] + $r['transfer'] - $r['cash_expenses'], $r['expected']);
        $this->assertSame([160000, -5950], [$r['counted'], $r['short_over']], 'SHORT by 59.50');
        $this->assertSame(1000, $this->store->reconcile($open, '2026-10-22 21:00:00', false, 166950)['short_over'], 'OVER by 10.00');
        $this->assertNull($this->store->reconcile($open, '2026-10-22 21:00:00', false, null)['short_over'], 'not counted yet');
        $other = $r['other'];
        ksort($other);
        // every other payment as recorded, the gift cards as one line; never Cash
        $this->assertSame(['Cash Adjustment' => -25, 'Check' => 3000, 'Credit Card' => 7000, 'Debit Card' => 30000, 'Due' => 15000, 'GCash' => 20000, 'Gift Card' => 5000, 'Withholding Tax' => 2000], $other);
        $this->assertSame(['Cash' => -5000], $this->store->payments('2026-10-22 09:30:00', '2026-10-22 21:00:00', false, [4]), 'the returns alone');
        $this->assertSame([], $this->store->payments('2026-10-22 09:30:00', '2026-10-22 21:00:00', false, [2]), 'a work order is never in it');
    }

    // =========================================================================================================
    // Only real cash expenses come off the drawer (#211); a count closed before keeps its figures
    // =========================================================================================================

    /** A count closed before #211, as its rows are in a shop's file: closed, no rpos_cash_rules row */
    private function closed_before(string $open, string $close, int $counted): int
    {
        return (int) $this->db->insert('cash_up', ['open_date' => $open, 'close_date' => $close, 'open_amount_cash' => 100000, 'transfer_amount_cash' => 0,
            'closed_amount_cash' => $counted, 'closed_amount_due' => 0, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => $counted - 100000,
            'open_employee_id' => 1, 'close_employee_id' => 1, 'note' => 0, 'description' => '', 'deleted' => 0]);
    }

    public function test_only_cash_expenses_come_off_and_closed_counts_keep_their_figures(): void
    {
        $this->day();
        $this->expense('2026-10-22 11:00:00', 3000, 'cash');                          // the column ignores case: cash
        $this->expense('2026-10-22 11:30:00', 4000, 'Cash Adjustment');               // not an expense type; never cash
        // the rule itself: exactly the type Cash (the stored, never a translated label), or (before) every type containing it
        $this->assertSame(5000 + 3000, $this->store->cash_expenses('2026-10-22 00:00:00', '2026-10-22 23:59:59', false));
        $this->assertSame(5000 + 3000 + 2000 + 4000, $this->store->cash_expenses('2026-10-22 00:00:00', '2026-10-22 23:59:59', false, null, Cashup_store::ANY_CASH));

        // a count closed before #211: worked out again exactly as it was closed (GCash came off), its SHORT / OVER the same
        $old = $this->closed_before('2026-10-22 09:30:00', '2026-10-22 21:00:00', 150000);
        $before = $this->store->cashup($old);
        $this->assertSame(Cashup_store::ANY_CASH, $this->store->cash_rule($before));
        $r = $this->store->reconcile($before, '2026-10-22 21:00:00', false, 150000);
        // 1,000.00 + 429.50 - (50.00 + 30.00 + 20.00 + 40.00)
        $this->assertSame([14000, 100000 + 42950 - 14000, 150000 - (100000 + 42950 - 14000)], [$r['cash_expenses'], $r['expected'], $r['short_over']]);
        $this->assertSame($r['expected'], $this->store->closing($before, '2026-10-22 21:00:00', false)['closed_amount_cash']);
        // and so the BIR reading of its day: its withdrawal as it was printed
        $drawer = Bir_sales::drawer((new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']))->cashups('2026-10-22'));
        $this->assertSame(14000, $drawer['withdrawal']);
        // changed by the owner afterwards (a correction): still its own rule
        $this->store->save($old, ['description' => 'Recount']);
        $this->assertSame(Cashup_store::ANY_CASH, (new Cashup_store($this->db))->cash_rule($this->store->cashup($old)));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_cash_rules}'), 'nothing written for a count closed before');

        // a count open now (opened before #211 or after): only the cash ones, in the preview as at the close
        $id = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        $open = $this->store->cashup($id);
        $this->assertSame(Cashup_store::CASH_ONLY, $this->store->cash_rule($open));
        $this->assertSame(8000, $this->store->reconcile($open, '2026-10-22 21:00:00', true, null)['cash_expenses']);
        // what a form sends (closed amounts) never decides it: the count as stored does
        $this->assertSame(Cashup_store::CASH_ONLY, $this->store->cash_rule(['closed_amount_cash' => 99] + $open));
        $result = $this->store->close_shift($id, 1, 140000, [], 'Kulang', '2026-10-22 21:00:00', false);
        $this->assertTrue($result['ok']);
        $this->assertSame([Cashup_store::CASH_ONLY, '2026-10-22 21:00:00'], array_values((array) $this->db->row('SELECT expense_rule, set_at FROM {rpos_cash_rules} WHERE cashup_id = :id', ['id' => $id])));
        $fresh = new Cashup_store($this->db);
        $this->assertSame(Cashup_store::CASH_ONLY, $fresh->cash_rule($fresh->cashup($id)), 'closed from #211 on: read the same later');
        $this->assertSame(8000, $fresh->reconcile($fresh->cashup($id), '2026-10-22 21:00:00', true, 140000)['cash_expenses']);
        // the old count beside it is unchanged
        $this->assertSame(14000, $fresh->reconcile($fresh->cashup($old), '2026-10-22 21:00:00', false, 150000)['cash_expenses']);
    }

    public function test_the_z_readings_less_withdrawal_takes_only_cash_from_now_and_a_reading_from_before_is_unchanged(): void
    {
        // owner, 2026-11-02: "Cash only, like sales"
        $this->day();
        $this->expense('2026-10-21 12:00:00', 700, 'GCash');
        $bir = new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']);
        // the 21st, closed before #211: its reading as it was printed, the GCash expense in its Less Withdrawal (5.00 + 7.00)
        $old = $this->closed_before('2026-10-21 08:00:00', '2026-10-21 22:00:00', 198800);
        $before = Bir_sales::drawer($bir->cashups('2026-10-21'));
        $this->assertSame([1200, 198800 - (100000 - 1200 + 100000)], [$before['withdrawal'], $before['short_over']]);
        $this->assertSame(Cashup_store::ANY_CASH, $this->store->cash_rule($this->store->cashup($old)));

        // the 22nd, a shift opened and closed from #211 on: the 20.00 GCash expense (19:00) is not taken out of the drawer
        $id = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        // the drawer really holds 1,000.00 + 100.00 cash sold - 50.00 cash refunded - 50.00 cash expense = 1,000.00
        $this->assertTrue($this->store->close_shift($id, 1, 100000, [], '', '2026-10-22 21:00:00', false)['ok']);
        $after = Bir_sales::drawer($bir->cashups('2026-10-22'));
        $this->assertSame(5000, $after['withdrawal'], 'only the 50.00 paid in Cash');
        $this->assertSame([100000, 37000, 3000, 5000 + 37000 + 3000], [$after['cash'], $after['card'], $after['check'], $after['payments']]);
        $this->assertSame(0, $after['short_over'], 'the drawer counted right reads even (the old rule would have said 20.00 over)');
        // and the 21st still reads as it did
        $this->assertSame($before, Bir_sales::drawer((new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']))->cashups('2026-10-21')));
    }

    public function test_a_count_closed_through_the_full_form_keeps_the_cash_rule(): void
    {
        $this->day();
        $row = ['open_date' => '2026-10-22 09:30:00', 'close_date' => '2026-10-22 09:30:00', 'open_amount_cash' => 100000, 'transfer_amount_cash' => 0,
            'closed_amount_cash' => 0, 'closed_amount_due' => 0, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => -100000,
            'open_employee_id' => 1, 'close_employee_id' => 1, 'note' => 0, 'description' => '', 'deleted' => 0];
        $id = $this->store->save_counted(null, $row, null, 1, '2026-10-22 09:30:00');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_cash_rules}'), 'open: no rule kept yet');
        $closed = ['close_date' => '2026-10-22 21:00:00', 'closed_amount_cash' => 150000, 'closed_amount_total' => 50000] + $row;
        $this->store->save_counted($id, $closed, null, 1, '2026-10-22 21:00:00');
        $this->assertSame(Cashup_store::CASH_ONLY, (string) $this->db->value('SELECT expense_rule FROM {rpos_cash_rules} WHERE cashup_id = :id', ['id' => $id]));
        $this->assertSame(5000, (new Cashup_store($this->db))->closing($this->store->cashup($id), '2026-10-22 21:00:00', false)['cash_expenses']);
    }

    public function test_the_count_by_denomination_and_the_close_checks(): void
    {
        $this->assertSame([100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 100, 25], Cashup_rules::DENOMINATIONS);
        $this->assertSame(['1000', '20', '1', '0.25'], array_map([Cashup_rules::class, 'denomination_label'], [100000, 2000, 100, 25]));
        $this->assertSame(['posted' => false, 'pieces' => [], 'errors' => []], Cashup_rules::denominations([]));
        $count = Cashup_rules::denominations(['denomination' => ['100000' => '2', '50000' => '', '2000' => ' 3 ', '25' => '6', '100' => '0']]);
        $this->assertSame(['posted' => true, 'pieces' => [100000 => 2, 2000 => 3, 25 => 6], 'errors' => []], $count);
        $this->assertSame(206150, Cashup_rules::denominations_total($count['pieces']), '2 x 1000 + 3 x 20 + 6 x 0.25');
        $bad = Cashup_rules::denominations(['denomination' => ['100000' => 'x', '500' => '-1', '100' => '1.5', '25' => '1000000', '7' => '9']]);
        $this->assertSame(['denomination_100000', 'denomination_500', 'denomination_100', 'denomination_25'], array_keys($bad['errors']), 'only the shop\'s denominations are read');
        $this->assertSame('How many ₱1000: type a whole number (0 or more).', str_replace('1000', '₱1000', Office_rules::message($bad['errors']['denomination_100000'])));

        $money = static fn (int $c): string => '₱' . number_format($c / 100, 2);
        $this->assertSame(['closed_amount_cash' => ['rpos_cashups_count_required', []]], Cashup_rules::close_errors(false, null, 'any', $money), 'closing needs the cash counted');
        $this->assertSame(['description' => ['rpos_cashups_remark_short', ['₱39.50']]], Cashup_rules::close_errors(true, -3950, '  ', $money));
        $this->assertSame(['description' => ['rpos_cashups_remark_over', ['₱10.00']]], Cashup_rules::close_errors(true, 1000, '', $money));
        $this->assertSame('The drawer is short by ₱39.50: write why.', Office_rules::message(Cashup_rules::close_errors(true, -3950, '', $money)['description']));
        $this->assertSame([], Cashup_rules::close_errors(true, -3950, 'Sukli sa GCash', $money), 'a remark says why');
        $this->assertSame([], Cashup_rules::close_errors(true, 0, '', $money), 'even: no remark needed');
    }

    public function test_closing_with_a_count_and_the_readings_still_read_it(): void
    {
        $this->day();
        $id = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        $open = $this->store->cashup($id);
        $r = $this->store->reconcile($open, '2026-10-22 21:00:00', false, null);
        // counted: 13 x 100 + 1 x 50 + 5 x 20 = 1,450.00 against what should be there
        $pieces = [10000 => 13, 5000 => 1, 2000 => 5];
        $counted = Cashup_rules::denominations_total($pieces);
        $closing = $this->store->closing($open, '2026-10-22 21:00:00', false);
        $row = array_intersect_key($closing, $open) + ['closed_amount_cash' => $counted] + $open;
        $row['closed_amount_cash'] = $counted;
        $row['closed_amount_total'] = Cashup_rules::total(100000, 0, $counted, $closing['closed_amount_due'], $closing['closed_amount_card'], $closing['closed_amount_check']);
        $row['description'] = 'Kulang, binilang ulit';
        unset($row['cashup_id'], $row['open_first_name'], $row['open_last_name'], $row['close_first_name'], $row['close_last_name']);
        $this->assertSame($id, $this->store->save_counted($id, $row, $pieces, 1, '2026-10-22 21:00:00'));
        $this->assertFalse(Cashup_store::is_open($this->store->cashup($id)));
        $this->assertSame(['denominations' => $pieces, 'counted' => 145000, 'employee_id' => 1, 'counted_at' => '2026-10-22 21:00:00'], $this->store->count($id));
        $this->assertSame('{"10000":13,"5000":1,"2000":5}', (string) $this->db->value('SELECT denominations FROM {rpos_cash_counts} WHERE cashup_id = :id', ['id' => $id]));
        // null leaves the count, [] removes it (counted as one amount instead)
        $this->store->save_counted($id, $row, null, 1, '2026-10-22 21:05:00');
        $this->assertNotNull($this->store->count($id));
        $this->store->save_counted($id, $row, [], 1, '2026-10-22 21:05:00');
        $this->assertNull($this->store->count($id));

        // the BIR Z-Reading's drawer lines read the same cash-up: its SHORT/OVER is counted - expected
        $short_over = $counted - $r['expected'];
        $drawer = Bir_sales::drawer((new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']))->cashups('2026-10-22'));
        $this->assertNotNull($drawer);
        $this->assertSame([100000, $counted, $short_over], [$drawer['opening'], $drawer['cash'], $drawer['short_over']]);
        $this->assertSame($short_over, $this->store->reconcile($this->store->cashup($id), '2026-10-22 21:00:00', false, (int) $this->store->cashup($id)['closed_amount_cash'])['short_over']);
    }

    public function test_the_figures_the_slip_and_the_list_say_it_in_words(): void
    {
        \Radiance\Lang::load('rpos_cashups');
        $figures = ['opening' => 100000, 'transfer' => -5000, 'cash_sales' => 55950, 'cash_refunds' => 5000, 'cash_expenses' => 7000, 'expected' => 138950, 'counted' => 135000, 'short_over' => -3950,
            'other' => ['GCash' => 20000, 'Withholding Tax' => 2000]];
        $money = static fn (int $c): string => '₱' . number_format($c / 100, 2);
        $signed = static fn (int $c): string => ($c > 0 ? '+' : ($c < 0 ? '-' : '')) . $money(abs($c));
        $text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $html))));
        $html = $this->view('reconcile_figures', ['figures' => $figures, 'money' => $money, 'signed' => $signed]);
        foreach (['Opening cash ₱1,000.00', '+ Cash sales ₱559.50', '− Cash refunds (returns) ₱50.00', '± Cash added or taken out -₱50.00', '− Cash expenses ₱70.00', '= Should be in the drawer ₱1,389.50', 'Cash counted ₱1,350.00',
            'SHORT The drawer has ₱39.50 less than it should.', 'GCash ₱200.00', 'Withholding Tax ₱20.00'] as $line) {
            $this->assertStringContainsString($line, $text($html), $line);
        }
        $this->assertStringContainsString('rpos-cashup-verdict rpos-cashup-short', $html);
        $this->assertStringContainsString('OVER The drawer has ₱10.00 more than it should.', $text($this->view('reconcile_figures', ['figures' => ['counted' => 139950, 'short_over' => 1000] + $figures, 'money' => $money, 'signed' => $signed])));
        $this->assertStringContainsString('BALANCED The drawer holds exactly what it should.', $text($this->view('reconcile_figures', ['figures' => ['counted' => 138950, 'short_over' => 0] + $figures, 'money' => $money, 'signed' => $signed])));
        $pending = $this->view('reconcile_figures', ['figures' => ['counted' => null, 'short_over' => null, 'other' => []] + $figures, 'money' => $money, 'signed' => $signed]);
        $this->assertStringContainsString('Cash counted —', $text($pending));
        $this->assertStringContainsString('rpos-cashup-pending', $pending);
        $this->assertStringContainsString('No other payments in this shift.', $text($pending));
        $this->assertStringContainsString('Fix the Opened on and Closed on', $this->view('reconcile_figures', ['figures' => null, 'money' => $money, 'signed' => $signed]));

        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        $cashup = ['cashup_id' => 12, 'deleted' => 0, 'description' => 'Sukli <GCash>', 'open_first_name' => 'Ana', 'open_last_name' => 'Reyes', 'close_first_name' => 'Ben', 'close_last_name' => 'Cruz'];
        $slip = $this->view('slip', ['cashup' => $cashup, 'open' => false, 'figures' => $figures, 'count' => ['denominations' => [100000 => 1, 2000 => 17], 'counted' => 134000, 'employee_id' => 2, 'counted_at' => ''],
            'paper' => '80', 'shop' => 'Botika', 'address' => 'Pasig', 'opened' => '10/22/2026 08:00:00 AM', 'closed' => '10/22/2026 09:00:00 PM', 'printed' => '10/22/2026 09:01:00 PM',
            'money' => $money, 'signed' => $signed, 'amount_text' => static fn (int $c): string => number_format($c / 100, 2), 'currency_symbol' => '₱']);
        $this->assertStringContainsString('@page { size: 80mm auto; margin: 3mm; }', $slip);
        foreach (['Botika', 'Cash count slip #12', 'Opened by Ana Reyes', 'Closed by Ben Cruz', 'Closed on 10/22/2026 09:00:00 PM', '= Should be in the drawer ₱1,389.50', 'Cash counted ₱1,350.00', 'SHORT ₱39.50',
            '₱1000 × 1 1,000.00', '₱20 × 17 340.00', 'Total of the count ₱1,340.00', 'GCash ₱200.00', 'Sukli <GCash>', 'Counted by', 'Checked by', 'Printed 10/22/2026 09:01:00 PM'] as $line) {
            $this->assertStringContainsString($line, $text($slip), $line);
        }
        $this->assertStringContainsString('href="http://shop.test/demo/cashups/slip/12?paper=a4"', $slip, 'the other paper');
        $a4 = $this->view('slip', ['cashup' => $cashup, 'open' => true, 'figures' => ['counted' => null, 'short_over' => null] + $figures, 'count' => null, 'paper' => 'a4', 'shop' => '', 'address' => '',
            'opened' => 'x', 'closed' => '', 'printed' => 'y', 'money' => $money, 'signed' => $signed, 'amount_text' => $money, 'currency_symbol' => '₱']);
        $this->assertStringContainsString('@page { size: A4 portrait; margin: 15mm; }', $a4);
        $this->assertStringContainsString('Still open: the drawer is not counted yet.', $text($a4));
        $this->assertStringNotContainsString('Closed by', $text($a4));

        // the list marks each count, and its slip is beside it
        $controller = (string) file_get_contents(dirname(__DIR__) . '/modules/cashups/Cashups.php');
        $this->assertStringContainsString("'short_over' => ['title' => \$L('rpos_cashups_short_over')", $controller);
        $this->assertStringContainsString("rpos_url('cashups/slip/'", $controller);
    }

    private function view(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/modules/cashups/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}

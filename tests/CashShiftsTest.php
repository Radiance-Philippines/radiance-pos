<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The cash count by shift (#110; owner, 2026-10-25: "gawing madali at straight forward ang pag gamit ng cash count ...
 * isang button para sa pag verify ng opening cash - shift 1 - mag hahide ito pag may record na. isang button para sa
 * pag verify ng closing cash - shift 1. ganun den para sa shift 2.") on a real shop file: shifts numbered by order in
 * the day, one open at a time, the closing verified with the count (SHORT / OVER worked out, never typed), each
 * shift's drawer over its own times (so Shift 2 never counts Shift 1's sales) while a cash count from before keeps
 * OSPOS's whole days, the BIR Z-Reading adding the two shifts up once, and the page's buttons shown only when due.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_sales.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/');
}

final class CashShiftsTest extends TestCase
{
    private Db $db;
    private string $file;
    private Cashup_store $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office', 'rpos_cashups'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashshifts');
        rpos_test_live_tables($this->db);
        $this->store = new Cashup_store($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    /** @param list<array{0: string, 1: int, 2?: int}> $payments type, amount, change given */
    private function sale(string $time, int $type, array $payments): void
    {
        $this->db->transaction(function (Db $db) use ($time, $type, $payments): void {
            $id = $db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => 0, 'sale_type' => $type]);
            foreach ($payments as $p) {
                $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $p[0], 'payment_amount' => $p[1], 'cash_refund' => $p[2] ?? 0, 'cash_adjustment' => 0, 'employee_id' => 1, 'payment_time' => $time]);
            }
        });
    }

    /** Two shifts on 2026-10-22: Shift 1 balanced, Shift 2 short by 10.00 */
    private function two_shifts(): array
    {
        $first = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        $this->sale('2026-10-22 09:00:00', 0, [['Cash', 60000, 10000]]);          // 500.00 cash in
        $this->sale('2026-10-22 10:00:00', 0, [['GCash', 20000], ['Credit Card', 7000]]);
        $one = $this->store->close_shift($first, 1, 150000, [], '', '2026-10-22 12:00:00', false);
        $second = $this->store->open_for(1, 50000, '2026-10-22 13:00:00');
        $this->sale('2026-10-22 14:00:00', 0, [['Cash', 30000]]);
        $this->sale('2026-10-22 15:00:00', 4, [['Cash', -5000]]);                  // a return
        if ((int) $this->db->value('SELECT COUNT(*) FROM {expense_categories}') === 0) {
            $this->db->insert('expense_categories', ['category_name' => 'Utilities', 'category_description' => '', 'deleted' => 0]);
        }
        $this->db->insert('expenses', ['date' => '2026-10-22 16:00:00', 'amount' => 2000, 'payment_type' => 'Cash', 'expense_category_id' => 1, 'description' => '', 'employee_id' => 1, 'deleted' => 0]);
        // counted 720.00 by bill and coin: 7 x 100 + 1 x 20
        $two = $this->store->close_shift($second, 1, 72000, [10000 => 7, 2000 => 1], 'Kulang ng 10, sukli', '2026-10-22 20:00:00', false);

        return [$first, $second, $one, $two];
    }

    public function test_a_drawer_closed_short_alerts_the_reports_people_not_the_one_who_counted(): void
    {
        // #175: Olivia (Reports) has a phone for alerts; Shift 1 balances (no alert), Shift 2 is 10.00 short
        $this->db->insert('people', ['person_id' => 2, 'first_name' => 'Olivia', 'last_name' => 'Owner', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'olivia', 'password' => 'x', 'person_id' => 2, 'deleted' => 0, 'hash_version' => 2, 'language_code' => 'en-US']);
        $this->db->exec("INSERT OR IGNORE INTO {modules} (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports')");
        $this->db->exec("INSERT OR IGNORE INTO {permissions} (permission_id, module_id) VALUES ('reports', 'reports')");
        $this->db->insert('grants', ['permission_id' => 'reports', 'person_id' => 2, 'menu_group' => 'home']);
        $this->db->exec("INSERT INTO {rpos_phones} (person_id, public_key, linked_at, push_token) VALUES (2, 'k', '2026-10-22 07:00:00', 'fcm-olivia:" . str_repeat('A', 40) . "')");
        \Radiance\Support::forget();
        $this->two_shifts();
        $rows = $this->db->select('SELECT person_id, kind, title, body, path FROM {rpos_push_queue}');
        $this->assertCount(1, $rows);
        $this->assertSame([2, 'cash_short', 'Shift 2, counted by Test Cashier · Kulang ng 10, sukli', 'cashups'], [(int) $rows[0]['person_id'], $rows[0]['kind'], $rows[0]['body'], $rows[0]['path']]);
        $this->assertMatchesRegularExpression('/closing: short \D*10\.00$/', $rows[0]['title']);
        \Radiance\Support::forget();
    }

    public function test_shifts_are_numbered_by_order_in_the_day_one_open_at_a_time(): void
    {
        $this->assertSame([], $this->store->day_shifts('2026-10-22'));
        $first = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        $this->assertSame($first, $this->store->open_for(1, 99900, '2026-10-22 09:00:00'), 'Shift 2 opens only after Shift 1 is closed');
        $this->assertSame([1], array_column($this->store->day_shifts('2026-10-22'), 'shift'));
        $this->assertSame(1, $this->store->shift_number($this->store->cashup($first)));
        $this->assertSame(['ok' => true, 'error' => null, 'shift' => 1], $this->store->close_shift($first, 1, 100000, [], '', '2026-10-22 12:00:00', false));
        $this->assertSame(['ok' => false, 'error' => 'rpos_cashups_already_closed', 'shift' => 1], $this->store->close_shift($first, 1, 100000, [], '', '2026-10-22 12:01:00', false), 'closed once');
        $second = $this->store->open_for(1, 50000, '2026-10-22 13:00:00');
        $this->assertNotSame($first, $second);
        $day = $this->store->day_shifts('2026-10-22');
        $this->assertSame([[1, $first, false], [2, $second, true]], array_map(static fn (array $r): array => [$r['shift'], (int) $r['cashup_id'], $r['open']], $day));
        // the next day starts at Shift 1 again; a deleted count leaves the order
        $this->store->close_shift($second, 1, 50000, [], '', '2026-10-22 20:00:00', false);
        $next = $this->store->open_for(1, 0, '2026-10-23 08:00:00');
        $this->assertSame(1, $this->store->shift_number($this->store->cashup($next)));
        $this->db->exec('UPDATE {cash_up} SET deleted = 1 WHERE cashup_id = :id', ['id' => $first]);
        $this->assertSame(1, $this->store->shift_number($this->store->cashup($second)));
    }

    public function test_closing_writes_the_count_and_works_out_short_or_over(): void
    {
        [$first, $second, $one, $two] = $this->two_shifts();
        $this->assertSame([true, 1, true, 2], [$one['ok'], $one['shift'], $two['ok'], $two['shift']]);
        $c1 = $this->store->cashup($first);
        $c2 = $this->store->cashup($second);
        // Shift 1: 1,000.00 + 500.00 = 1,500.00 counted 1,500.00; the card as recorded, GCash never in the drawer
        $this->assertSame([150000, 0, 7000, 0, '2026-10-22 12:00:00', 1, '', 0], [(int) $c1['closed_amount_cash'], (int) $c1['closed_amount_due'], (int) $c1['closed_amount_card'],
            (int) $c1['closed_amount_check'], $c1['close_date'], (int) $c1['close_employee_id'], $c1['description'], (int) $c1['note']]);
        $this->assertSame(Cashup_rules::total(100000, 0, 150000, 0, 7000, 0), (int) $c1['closed_amount_total']);
        $r1 = $this->store->reconcile($c1, (string) $c1['close_date'], false, (int) $c1['closed_amount_cash']);
        $this->assertSame([150000, 0], [$r1['expected'], $r1['short_over']]);
        // Shift 2: its own times only: 500.00 + 300.00 - 50.00 - 20.00 = 730.00; counted 720.00: SHORT 10.00
        $r2 = $this->store->reconcile($c2, (string) $c2['close_date'], false, (int) $c2['closed_amount_cash']);
        $this->assertSame([50000, 30000, 5000, 2000, 73000, 72000, -1000], [$r2['opening'], $r2['cash_sales'], $r2['cash_refunds'], $r2['cash_expenses'], $r2['expected'], $r2['counted'], $r2['short_over']]);
        $this->assertSame([], $r2['other'], "Shift 1's GCash and card are not Shift 2's");
        $this->assertSame(['Kulang ng 10, sukli', 1], [$c2['description'], (int) $c2['note']], 'the remark is the Description, Notes ticked');
        $this->assertSame(['denominations' => [10000 => 7, 2000 => 1], 'counted' => 72000, 'employee_id' => 1, 'counted_at' => '2026-10-22 20:00:00'], $this->store->count($second));
        $this->assertSame('2026-10-22 20:00:00', $this->store->shift($second)['closed_at']);
        $this->assertNull($this->store->open_count());
    }

    public function test_a_cash_count_from_before_keeps_ospos_whole_days(): void
    {
        $this->sale('2026-10-21 07:00:00', 0, [['Cash', 10000]]);
        $this->sale('2026-10-21 22:00:00', 0, [['Cash', 20000]]);
        // OSPOS's New Cashup: no shift row
        $old = (int) $this->db->insert('cash_up', Cashup_store::opening_row(1, 100000, '2026-10-21 08:00:00'));
        $row = $this->store->cashup($old);
        $this->assertNull($this->store->shift($old));
        $this->assertSame(100000 + 30000, $this->store->closing($row, '2026-10-21 21:00:00', false)['closed_amount_cash'], 'whole days, as OSPOS');
        $this->assertSame(100000, $this->store->closing($row, '2026-10-21 21:00:00', true)['closed_amount_cash'], 'date and time on: its own times, as OSPOS');
        // the same opening as a shift: its own times whatever the setting
        $shift = $this->store->open_for(1, 100000, '2026-10-21 08:00:01');
        $this->assertSame($old, $shift, 'the old count is still open: nothing new');
        $this->db->exec('UPDATE {cash_up} SET closed_amount_cash = 130000 WHERE cashup_id = :id', ['id' => $old]);
        $shift = $this->store->open_for(1, 100000, '2026-10-21 08:00:01');
        $this->assertSame(100000, $this->store->closing($this->store->cashup($shift), '2026-10-21 21:00:00', false)['closed_amount_cash']);
    }

    public function test_a_drawer_closed_at_zero_is_closed(): void
    {
        $id = $this->store->open_for(1, 0, '2026-10-22 08:00:00');
        $this->sale('2026-10-22 09:00:00', 0, [['GCash', 20000]]);
        $this->assertTrue($this->store->close_shift($id, 1, 0, [], '', '2026-10-22 12:00:00', false)['ok']);
        $row = $this->store->cashup($id);
        $this->assertTrue(Cashup_store::is_open($row), "OSPOS's all-zero rule alone would call it open");
        $this->assertFalse($this->store->still_open($row));
        $this->assertNull($this->store->open_count(), 'the next shift can open');
    }

    public function test_the_z_reading_adds_the_two_shifts_up_once(): void
    {
        $this->two_shifts();
        $engine = new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']);
        $cashups = $engine->cashups('2026-10-22');
        $this->assertCount(2, $cashups);
        $drawer = Bir_sales::drawer($cashups);
        // payments: 500.00 (Shift 1's cash) + 70.00 (card) + 250.00 (Shift 2's cash less the return): each once
        $this->assertSame(['cash' => 222000, 'check' => 0, 'card' => 7000, 'opening' => 150000, 'withdrawal' => 2000, 'payments' => 82000, 'short_over' => -1000, 'count' => 2], $drawer);
    }

    public function test_the_page_shows_only_the_button_that_is_due(): void
    {
        $buttons = function (array $shifts, ?int $next, ?array $stale = null): array {
            $html = $this->view('today', ['shifts' => $shifts, 'next' => $next, 'stale' => $stale, 'today' => '10/22/2026', 'stale_day' => '10/21/2026',
                'time' => static fn (string $s): string => substr($s, 11, 5), 'money' => static fn (int $c): string => '₱' . number_format($c / 100, 2)]);
            preg_match_all('/<button type="button" id="(rpos-cashup-[a-z]+-[a-z0-9]+)"/', $html, $m);

            return [$m[1], $html];
        };
        $row = static fn (int $id, bool $open, int $short_over = 0): array => ['cashup_id' => $id, 'open' => $open, 'open_amount_cash' => 100000, 'open_date' => '2026-10-22 08:00:00',
            'close_date' => '2026-10-22 12:00:00', 'closed_amount_cash' => 100000 + $short_over, 'open_first_name' => 'Ana', 'open_last_name' => 'Reyes', 'close_first_name' => 'Ben',
            'close_last_name' => 'Cruz', 'expected' => $open ? 120000 : null, 'short_over' => $open ? null : $short_over];

        [$ids, $html] = $buttons([], 1);
        $this->assertSame(['rpos-cashup-open-1'], $ids, 'the day starts with Opening, Shift 1');
        $this->assertStringContainsString('Verify the opening cash — Shift 1', $html);
        $this->assertStringContainsString('hx-get="http://shop.test/demo/cashups/opening"', $html);
        $this->assertStringContainsString('hx-trigger="rpos-cashup-today from:body"', $html, 'drawn again after each save');
        $this->assertStringContainsString('Opens after Shift 1 is closed.', $html);

        [$ids, $html] = $buttons([1 => $row(5, true)], null);
        $this->assertSame(['rpos-cashup-close-1'], $ids, 'Shift 1 open: only its Closing');
        $this->assertStringContainsString('hx-get="http://shop.test/demo/cashups/closing/5"', $html);
        $this->assertStringContainsString('Should be in the drawer now', $html);

        [$ids, $html] = $buttons([1 => $row(5, false, -250)], 2);
        $this->assertSame(['rpos-cashup-open-2'], $ids, 'Shift 1 closed: Opening, Shift 2');
        $this->assertStringContainsString('SHORT ₱2.50', $html);
        $this->assertStringContainsString('cashups/slip/5', $html);

        [$ids] = $buttons([1 => $row(5, false), 2 => $row(6, true)], null);
        $this->assertSame(['rpos-cashup-close-2'], $ids);

        [$ids, $html] = $buttons([1 => $row(5, false), 2 => $row(6, false, 100)], 3);
        $this->assertSame([], $ids, 'both closed: no button');
        $this->assertStringContainsString('Both shifts of today are closed.', $html);
        $this->assertStringContainsString('OVER ₱1.00', $html);

        // a shift left open yesterday: its closing first, nothing opens until it is closed
        [$ids, $html] = $buttons([], null, $row(4, true) + ['shift' => 2]);
        $this->assertSame(['rpos-cashup-close-stale'], $ids);
        $this->assertStringContainsString('Verify the closing cash — Shift 2 of 10/21/2026', $html);

        // the page: no New Cashup, the list as the history
        $manage = (string) file_get_contents(dirname(__DIR__) . '/modules/cashups/views/manage.php');
        $this->assertStringNotContainsString("cashups_new", $manage);
        $this->assertStringContainsString('<?= $today_html ?>', $manage);
        $this->assertStringContainsString("rpos_t('rpos_cashups_history')", $manage);
    }

    public function test_the_opening_and_closing_forms(): void
    {
        $opening = $this->view('opening', ['shift' => 2, 'blocked' => null, 'amount_text' => '1,000.00', 'default_text' => '₱1,000.00', 'who' => 'Ana Reyes', 'when' => '10/22/2026 01:00:00 PM',
            'errors' => [], 'currency_symbol' => '₱', 'currency_after' => false]);
        $this->assertStringContainsString('Shift 2', $opening);
        $this->assertMatchesRegularExpression('#hx-post="http://shop.test/demo/cashups/open_shift"#', $opening);
        $this->assertMatchesRegularExpression('#name="open_amount_cash" id="open_amount_cash" value="1,000.00"#', $opening);
        $blocked = $this->view('opening', ['shift' => 2, 'blocked' => 1, 'amount_text' => '', 'default_text' => '', 'who' => '', 'when' => '', 'errors' => [], 'currency_symbol' => '₱', 'currency_after' => false]);
        $this->assertStringContainsString('Shift 1 is still open: verify its closing cash first.', $blocked);
        $this->assertStringNotContainsString('<form', $blocked);

        $figures = ['opening' => 50000, 'transfer' => 0, 'cash_sales' => 30000, 'cash_refunds' => 5000, 'cash_expenses' => 2000, 'expected' => 73000, 'counted' => null, 'short_over' => null, 'other' => []];
        $parts = static fn (array $f, string $state): array => ['counted' => $f['counted'], 'pieces' => [], 'errors' => [], 'figures' => $f, 'figures_html' => '<div data-rpos-cashup-figures>' . $state . '</div>',
            'typed' => array_fill_keys(Cashup_rules::DENOMINATIONS, ''), 'lines' => array_fill_keys(Cashup_rules::DENOMINATIONS, ''), 'count_total' => '', 'locked' => false, 'state' => $state];
        $data = ['cashup' => ['cashup_id' => 6], 'shift' => 2, 'still_open' => true, 'parts' => $parts($figures, 'pending'), 'total_text' => '', 'remark' => '', 'opened' => '10/22/2026 01:00:00 PM',
            'opened_by' => 'Ana Reyes', 'opening' => '₱500.00', 'errors' => [], 'currency_symbol' => '₱', 'currency_after' => false];
        $closing = $this->view('closing', $data);
        $this->assertMatchesRegularExpression('#hx-post="http://shop.test/demo/cashups/close_shift/6"#', $closing);
        $this->assertStringContainsString('data-rpos-cashup-close="http://shop.test/demo/cashups/closing_figures/6"', $closing);
        $this->assertStringContainsString('name="closed_amount_cash"', $closing);
        $this->assertStringContainsString('name="denomination[100000]"', $closing);
        $this->assertMatchesRegularExpression('#data-rpos-cashup-remark hidden>#', $closing, 'no remark while even or not counted');
        $this->assertStringNotContainsString('name="closed_amount_due"', $closing, 'Dues, Cards, Checks are worked out, never typed');
        $short = $this->view('closing', ['parts' => $parts(['counted' => 72000, 'short_over' => -1000] + $figures, 'short'), 'total_text' => '720.00'] + $data);
        $this->assertMatchesRegularExpression('#data-rpos-cashup-remark>#', $short, 'short: the remark shows');
        $refused = $this->view('closing', ['parts' => $parts(['counted' => 72000, 'short_over' => -1000] + $figures, 'short'), 'errors' => ['remark' => ['rpos_cashups_remark_short', ['₱10.00']]]] + $data);
        $this->assertStringContainsString('The drawer is short by ₱10.00: write why.', $refused);
        $closed = $this->view('closing', ['still_open' => false] + $data);
        $this->assertStringContainsString('This shift is already closed.', $closed);
        $this->assertStringNotContainsString('<form', $closed);

        // the slip says which shift it is
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        $money = static fn (int $c): string => '₱' . number_format($c / 100, 2);
        $slip = $this->view('slip', ['cashup' => ['cashup_id' => 6, 'deleted' => 0, 'description' => ''], 'open' => false, 'figures' => ['counted' => 72000, 'short_over' => -1000] + $figures,
            'count' => null, 'shift' => 2, 'paper' => '80', 'shop' => 'Botika', 'address' => '', 'opened' => 'x', 'closed' => 'y', 'printed' => 'z', 'money' => $money, 'signed' => $money,
            'amount_text' => $money, 'currency_symbol' => '₱']);
        $this->assertStringContainsString('<div class="rpos-cashup-slip-shift">Shift 2</div>', $slip);
    }

    private function view(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/modules/cashups/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The drawer's own cash in and out, move by move (#249, modules/cashups/lib/Cash_moves.php, migrations/0042): a shift's
 * expected cash adds the moves not voided; a move is voided, never deleted. And the handover second (#248): a sale rung
 * in the second a shift closed and the next opened is counted once, in the shift it was rung in.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_sales.php';

final class CashMovesTest extends TestCase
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
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashmoves');
        rpos_test_live_tables($this->db);
        $this->store = new Cashup_store($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function sale(string $time, int $cash): int
    {
        return $this->db->transaction(function (Db $db) use ($time, $cash): int {
            $id = $db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => 0, 'sale_type' => 0]);
            $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => 'Cash', 'payment_amount' => $cash, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 1, 'payment_time' => $time]);

            return $id;
        });
    }

    private function expected(int $cashup_id, string $at): int
    {
        return $this->store->closing($this->store->cashup($cashup_id), $at, false)['closed_amount_cash'];
    }

    public function test_the_drawers_own_cash_in_and_out_moves_its_expected_cash(): void
    {
        $shift = $this->store->open_for(1, 100000, '2026-11-08 08:00:00');
        $this->sale('2026-11-08 09:00:00', 11200);
        $moves = $this->store->moves();
        $fund = $moves->add($shift, 'in', 50000, 'fund', 'Pondo for coins', 1, '2026-11-08 09:10:00');
        $pickup = $moves->add($shift, 'out', 30000, 'pickup', 'Safe drop', 1, '2026-11-08 10:00:00');
        $this->assertSame(20000, $moves->total($shift), 'in 500.00, out 300.00');
        $this->assertSame(100000 + 11200 + 20000, $this->expected($shift, '2026-11-08 11:00:00'));

        // a mistake is voided with its reason, never deleted
        $this->assertTrue($moves->void($pickup, 1, 'Wrong amount', '2026-11-08 10:05:00'));
        $this->assertFalse($moves->void($pickup, 1, 'again', '2026-11-08 10:06:00'), 'once');
        $this->assertSame(50000, $moves->total($shift));
        $this->assertCount(2, $moves->list($shift), 'the voided one stays on the list');
        $this->assertSame('Wrong amount', $moves->move($pickup)['void_reason']);

        // the line by line of the close screen and the slip
        $lines = $this->store->reconcile($this->store->cashup($shift), '2026-11-08 11:00:00', false, null);
        $this->assertSame(50000, $lines['cash_moves']);
        $this->assertSame(100000 + 11200 + 50000, $lines['expected']);
        $this->assertSame([$fund, $pickup], array_map('intval', array_column($lines['moves'], 'move_id')));

        // only real moves: in or out, above 0, a known reason
        foreach ([['sideways', 100, 'fund'], ['in', 0, 'fund'], ['out', -5, 'pickup'], ['in', 100, 'lunch']] as [$dir, $amount, $why]) {
            try {
                $moves->add($shift, $dir, $amount, $why, '', 1, '2026-11-08 11:00:00');
                $this->fail("$dir $amount $why was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('a cash move needs', $e->getMessage());
            }
        }
    }

    public function test_a_sale_in_the_handover_second_is_counted_once_in_the_shift_it_was_rung_in(): void
    {
        // #248, as the PM found it: a cash sale in the second Shift 1 closes and Shift 2 opens
        $first = $this->store->open_for(1, 100000, '2026-10-22 08:00:00');
        $this->sale('2026-10-22 09:30:00', 11200);
        $this->assertSame(111200, $this->expected($first, '2026-10-22 09:30:00'));
        $this->assertTrue($this->store->close_shift($first, 1, 111200, [], '', '2026-10-22 09:30:00', false)['ok']);
        $second = $this->store->open_for(1, 100000, '2026-10-22 09:30:00');
        $this->assertSame(100000, $this->expected($second, '2026-10-22 11:00:00'), 'not in Shift 2 as well (it said 1,112.00)');

        // a sale rung in that same second after Shift 2 opened is Shift 2's, and Shift 1 read again keeps its own
        $this->sale('2026-10-22 09:30:00', 5000);
        $this->assertSame(105000, $this->expected($second, '2026-10-22 11:00:00'));
        $this->assertSame(111200, $this->store->reconcile($this->store->cashup($first), '2026-10-22 09:30:00', false, 111200)['expected'], 'Shift 1 read again');

        // a few seconds later, as before: each its own
        $third_day = $this->store->close_shift($second, 1, 105000, [], '', '2026-10-22 12:00:00', false);
        $this->assertTrue($third_day['ok']);
        $third = $this->store->open_for(1, 100000, '2026-10-22 12:00:05');
        $this->sale('2026-10-22 12:00:07', 2000);
        $this->assertSame(102000, $this->expected($third, '2026-10-22 13:00:00'));
    }

    public function test_a_shift_that_opens_and_closes_in_one_second_keeps_its_sales(): void
    {
        // the PM's review (2026-11-08): Shift 1 opens, sells ₱112 and closes in one second, Shift 2 opens and closes in
        // that same second; read again later, Shift 1 still takes its own sale (the shift before it is an earlier one)
        $first = $this->store->open_for(1, 100000, '2026-11-08 09:00:00');
        $this->sale('2026-11-08 09:00:00', 11200);
        $this->assertTrue($this->store->close_shift($first, 1, 110000, [], '', '2026-11-08 09:00:00', false)['ok']);
        $second = $this->store->open_for(1, 100000, '2026-11-08 09:00:00');
        $this->assertTrue($this->store->close_shift($second, 1, 100000, [], '', '2026-11-08 09:00:00', false)['ok']);
        $again = $this->store->reconcile($this->store->cashup($first), '2026-11-08 09:00:00', false, 110000);
        $this->assertSame(111200, $again['expected'], 'not ₱1,000.00 (the sale counted in neither)');
        $this->assertSame(100000, $this->expected($second, '2026-11-08 09:00:00'));
    }

    public function test_the_bir_readings_take_the_drawers_cash_moves(): void
    {
        // a ₱1,000.00 change fund put in through Drawer in/out, ₱300.00 picked up, a ₱112.00 cash sale: counted exactly
        $shift = $this->store->open_for(1, 100000, '2026-11-08 08:00:00');
        $this->store->moves()->add($shift, 'in', 100000, 'fund', '', 1, '2026-11-08 08:30:00');
        $this->store->moves()->add($shift, 'out', 30000, 'pickup', '', 1, '2026-11-08 10:00:00');
        $this->sale('2026-11-08 09:00:00', 11200);
        $this->assertTrue($this->store->close_shift($shift, 1, 100000 + 100000 - 30000 + 11200, [], '', '2026-11-08 11:00:00', false)['ok']);
        $engine = new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']);
        $cashups = $engine->cashups_between('2026-11-08 00:00:00', '2026-11-09 00:00:00');
        $this->assertSame(70000, $cashups[0]['cash_moves'], 'in 1,000.00 less out 300.00');
        $drawer = Bir_sales::drawer($cashups);
        $this->assertSame(0, $drawer['short_over'], 'not OVER by the moves (it read 700.00 over before)');
        $this->assertSame(-70000, $drawer['withdrawal'], 'Less Withdrawal: no expense, less the 700.00 net put in');
    }
}

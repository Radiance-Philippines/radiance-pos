<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * GCash checked at a shift's closing (#166; owner's dialog 2026-10-29: "Yes, check GCash too"): the shift's GCash
 * payments (refunds off) against what the cashier read from the GCash app, short / over worked out like the drawer's,
 * kept with the shift, and a remark asked for when GCash is off.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';

final class CashGcashTest extends TestCase
{
    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office', 'rpos_cashups'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashgcash');
        rpos_test_live_tables($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function sale(string $time, int $type, array $payments): void
    {
        $id = $this->db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => 0, 'sale_type' => $type]);
        foreach ($payments as [$kind, $amount]) {
            $this->db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $kind, 'payment_amount' => $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 1, 'payment_time' => $time]);
        }
    }

    public function test_gcash_is_checked_against_the_app_and_kept_with_the_shift(): void
    {
        $store = new Cashup_store($this->db);
        $id = $store->open_for(1, 100000, '2026-10-29 08:00:00', 1);
        $this->sale('2026-10-29 09:00:00', 0, [['GCash', 45000]]);
        $this->sale('2026-10-29 09:30:00', 0, [['Cash', 20000], ['GCash', 5000]]);
        $this->sale('2026-10-29 10:00:00', 4, [['GCash', -5000]]);           // a return paid back by GCash
        $at = '2026-10-29 12:00:00';
        $f = $store->reconcile($store->cashup($id), $at, false, 120000, 44000);
        $this->assertSame([45000, 44000, -1000], [$f['gcash_expected'], $f['gcash_counted'], $f['gcash_short_over']]);
        $this->assertSame([0, null], [$f['short_over'], $store->reconcile($store->cashup($id), $at, false, 120000)['gcash_short_over']], 'not typed: no verdict');

        $money = static fn (int $c): string => number_format($c / 100, 2);
        $this->assertSame(['description' => ['rpos_cashups_remark_gcash', ['10.00']]], Cashup_rules::close_errors(true, 0, '', $money, -1000), 'GCash off: a remark');
        $this->assertSame([], Cashup_rules::close_errors(true, 0, 'Customer sent 440 only', $money, -1000));
        $this->assertSame([], Cashup_rules::close_errors(true, 0, '', $money, 0));

        $this->assertTrue($store->close_shift($id, 1, 120000, [], 'Customer sent 440 only', $at, false, 44000)['ok']);
        $this->assertSame(44000, (new Cashup_store($this->db))->gcash_counted($id));
        // a shop that takes no GCash: nothing kept
        $other = $store->open_for(1, 0, '2026-10-29 13:00:00', 1);
        $store->close_shift($other, 1, 0, [], '', '2026-10-29 14:00:00', false);
        $this->assertNull((new Cashup_store($this->db))->gcash_counted($other));
    }
}

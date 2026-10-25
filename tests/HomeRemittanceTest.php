<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/home/lib/Home_remittance.php: My Remittance as RadOSPOS computes it (Summary_dashboards::
 * getEmployeeRemittanceData / getEmployeeSalesData, C-050). On the pgt copy (2026-10-22) all 390 employee-days with
 * completed sales gave the same branch amounts and the same 3,328 payment rows, in the same order, as RadOSPOS's own
 * SQL on the MySQL database; 3,000 random sums matched MySQL's DECIMAL arithmetic printed by to_currency.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/home/lib/Home_remittance.php';

final class HomeRemittanceTest extends TestCase
{
    private Db $db;
    private string $file;
    private Home_remittance $remittance;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('home_remittance');
        $this->remittance = new Home_remittance($this->db);
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'thousands_separator' => '1']);
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'warehouse', 'deleted' => 0]);
        foreach ([1 => 'PARACETAMOL', 2 => 'VITAMIN C'] as $id => $name) {
            $this->db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 1000, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    /** @param list<array{0: int, 1: int, 2: int, 3: int, 4?: int}> $lines [quantity thousandths, price centavos, discount, location, discount_type] */
    private function sale(int $id, string $time, int $employee, int $status, array $lines, array $payments): void
    {
        $this->db->insert('sales', ['sale_id' => $id, 'sale_time' => $time, 'employee_id' => $employee, 'sale_status' => $status, 'sale_type' => 0]);
        foreach ($lines as $i => $l) {
            $this->db->insert('sales_items', ['sale_id' => $id, 'item_id' => 1 + $i % 2, 'line' => $i + 1, 'quantity_purchased' => $l[0], 'item_cost_price' => 500, 'item_unit_price' => $l[1], 'discount' => $l[2], 'discount_type' => $l[4] ?? 0, 'item_location' => $l[3]]);
        }
        foreach ($payments as [$type, $amount, $refund]) {
            $this->db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund, 'payment_time' => $time, 'employee_id' => $employee]);
        }
    }

    public function testOneLineExactly(): void
    {
        // 2 x 10.00 less 20%: 16.00; 1.5 x 3.33 less 12.5%: 4.370625; a return keeps its sign
        $this->assertSame([1600, 0], Home_remittance::line(2000, 1000, 2000));
        $this->assertSame([437, 625000], Home_remittance::line(1500, 333, 1250));
        $this->assertSame([-1600, 0], Home_remittance::line(-2000, 1000, 2000));
        $this->assertSame([0, 0], Home_remittance::line(0, 1000, 0));
        $this->expectException(RangeException::class);
        Home_remittance::line(2 ** 31, 1, 0);
    }

    public function testRoundsHalfToEvenOnceAsToCurrency(): void
    {
        $this->assertSame(437, Home_remittance::round_half_even(437, 625000));    // 4.370625 -> 4.37
        $this->assertSame(2, Home_remittance::round_half_even(1, 5000000));       // 0.015 -> 0.02
        $this->assertSame(2, Home_remittance::round_half_even(2, 5000000));       // 0.025 -> 0.02
        $this->assertSame(3, Home_remittance::round_half_even(2, 5000001));
        $this->assertSame(-2, Home_remittance::round_half_even(-1, -5000000));    // -0.015 -> -0.02
        $this->assertSame(0, Home_remittance::round_half_even(0, -5000000));      // -0.005 -> 0.00
        // parts that add up past a centavo, and mixed signs (a return the same day)
        $this->assertSame(10, Home_remittance::round_half_even(8, 15000000));     // 8 + 1.5 = 9.5 -> 10 (even)
        $this->assertSame(99, Home_remittance::round_half_even(100, -6000000));   // 99.4 -> 99
        // currency decimals 0 and 1: rounded once from the exact value (12.505 -> 13, not 12.50 -> 12)
        $this->assertSame(1300, Home_remittance::round_half_even(1250, 5000000, 0));
        $this->assertSame(1200, Home_remittance::round_half_even(1250, 0, 0));    // 12.50 -> 12
        $this->assertSame(1250, Home_remittance::round_half_even(1249, 5000000, 1)); // 12.495 -> 12.5
    }

    public function testTheDayAsRadosposCountsIt(): void
    {
        $this->assertSame(['2026-10-22 00:00:00', '2026-10-23 00:00:00'], Home_remittance::bounds('2026-10-22', '2026-10-22'));
        $this->assertSame(['2026-12-31 00:00:00', '2027-01-01 00:00:00'], Home_remittance::bounds('2026-12-31', '2026-12-31'));
        $this->expectException(InvalidArgumentException::class);
        Home_remittance::bounds('22/10/2026', '2026-10-22');
    }

    public function testTheBranchesAndTheSalesList(): void
    {
        // the cashier (4) today: two sales at "stock", one at the warehouse; a line with a FIXED 20.00 discount comes
        // off as 20% (RadOSPOS's SQL reads every discount as a percent)
        $this->sale(10, '2026-10-22 08:00:00', 4, 0, [[2000, 1000, 0, 1], [1000, 5000, 2000, 1, 1]], [['Cash', 10000, 4000]]);
        $this->sale(11, '2026-10-22 09:30:00', 4, 0, [[1500, 333, 1250, 1]], [['GCash', 20000, 0], ['Cash', 0, 15629]]);
        $this->sale(12, '2026-10-22 23:59:59', 4, 0, [[1000, 1250, 0, 2]], [['Cash', 1250, 0]]);
        // midnight of the next day is still in (BETWEEN ... AND DATE_ADD(day, INTERVAL 1 DAY))
        $this->sale(13, '2026-10-23 00:00:00', 4, 0, [[1000, 100, 0, 1]], [['Cash', 100, 0]]);
        // left out: a suspended sale, a canceled one, another employee's, yesterday's
        $this->sale(14, '2026-10-22 10:00:00', 4, 1, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);
        $this->sale(15, '2026-10-22 10:00:00', 4, 2, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);
        $this->sale(16, '2026-10-22 10:00:00', 3, 0, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);
        $this->sale(17, '2026-10-21 23:59:59', 4, 0, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);

        // stock: 20.00 + 40.00 + 4.370625 + 1.00 = 65.370625 -> 65.37; warehouse 12.50
        $this->assertSame([
            ['location_id' => 1, 'location_name' => 'stock', 'sale_price' => 6537],
            ['location_id' => 2, 'location_name' => 'warehouse', 'sale_price' => 1250],
        ], $this->remittance->branches(4, '2026-10-22', '2026-10-22'));
        $this->assertSame('₱65.37', \Radiance\Money::format(6537));

        // one row per payment; a sale's payments by type (the order MySQL's index gave: Cash before GCash)
        $this->assertSame([
            ['sale_id' => 10, 'amount_due' => 6000, 'amount_tendered' => 10000, 'change_due' => 4000],
            ['sale_id' => 11, 'amount_due' => -15629, 'amount_tendered' => 0, 'change_due' => 15629],
            ['sale_id' => 11, 'amount_due' => 20000, 'amount_tendered' => 20000, 'change_due' => 0],
            ['sale_id' => 12, 'amount_due' => 1250, 'amount_tendered' => 1250, 'change_due' => 0],
            ['sale_id' => 13, 'amount_due' => 100, 'amount_tendered' => 100, 'change_due' => 0],
        ], $this->remittance->sales(4, '2026-10-22', '2026-10-22'));

        // someone with no sales today: nothing; and only their own figures
        $this->assertSame([], $this->remittance->branches(2, '2026-10-22', '2026-10-22'));
        $this->assertSame([], $this->remittance->sales(2, '2026-10-22', '2026-10-22'));
        $this->assertSame([['location_id' => 1, 'location_name' => 'stock', 'sale_price' => 9900]], $this->remittance->branches(3, '2026-10-22', '2026-10-22'));
    }

    public function testTheOwnWeekIsEachDayOfMySalesToday(): void
    {
        require_once __DIR__ . '/../modules/home/lib/Home_dashboard.php';
        // the cashier (4) over the 7 days to 2026-10-22 (#96): their own completed sales only, each day as Home's "My
        // sales today" adds it up (the item lines less the discount, the sales with a payment)
        $this->sale(20, '2026-10-16 09:00:00', 4, 0, [[2000, 1000, 0, 1]], [['Cash', 2000, 0]]);
        $this->sale(21, '2026-10-18 09:00:00', 4, 0, [[1000, 5000, 2000, 1], [1000, 1250, 0, 2]], [['Cash', 6000, 750]]);
        $this->sale(22, '2026-10-22 08:00:00', 4, 0, [[1500, 333, 1250, 1]], [['GCash', 437, 0]]);
        $this->sale(23, '2026-10-22 09:00:00', 4, 0, [[1000, 100, 0, 1]], [['Cash', 100, 0]]);
        // left out: before the week, a canceled sale, another employee's
        $this->sale(24, '2026-10-15 23:59:59', 4, 0, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);
        $this->sale(25, '2026-10-20 10:00:00', 4, 2, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);
        $this->sale(26, '2026-10-20 10:00:00', 3, 0, [[1000, 9900, 0, 1]], [['Cash', 9900, 0]]);

        $week = Home_dashboard::my_week($this->remittance, 4, '2026-10-22');
        $this->assertSame(['2026-10-16', '2026-10-17', '2026-10-18', '2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22'], array_column($week, 'date'));
        // 16th 20.00; 18th 40.00 + 12.50; 22nd 4.370625 + 1.00 = 5.37
        $this->assertSame([2000, 0, 5250, 0, 0, 0, 537], array_column($week, 'amount'));
        $this->assertSame([1, 0, 1, 0, 0, 0, 2], array_column($week, 'sales'));
        // the last point is "My sales today"
        $this->assertSame(array_sum(array_column($this->remittance->branches(4, '2026-10-22', '2026-10-22'), 'sale_price')), $week[6]['amount']);
        // the other employee's week is theirs
        $this->assertSame([0, 0, 0, 0, 9900, 0, 0], array_column(Home_dashboard::my_week($this->remittance, 3, '2026-10-22'), 'amount'));
    }
}

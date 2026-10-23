<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/home/lib/Home_dashboard.php: the Home page's low-stock and expiring panels (owner, 2026-10-24). Low stock
 * is the Low Inventory report's rule (stock items, not deleted, at or below the reorder level, in a location that
 * is not deleted), the closest to running out first; expiring is the receivings' expiry dates of items still in
 * stock there, from 30 days back to 60 days ahead, one line per item, location and date. The charts shape the report
 * engine's answers (Transactions and Items summary, the last 7 days); each panel shows only with its screen's grant.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/home/lib/Home_dashboard.php';

final class HomeDashboardTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('home_dashboard');
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'warehouse', 'deleted' => 0]);
        $this->db->insert('stock_locations', ['location_id' => 3, 'location_name' => 'closed', 'deleted' => 1]);
        // name, deleted, stock_type, reorder level (thousandths), quantity per location (thousandths)
        $items = [
            1 => ['PARACETAMOL', 0, 0, 10000, [1 => 4000, 2 => 50000]],
            2 => ['VITAMIN C', 0, 0, 5000, [1 => -2000]],
            3 => ['GONE ITEM', 1, 0, 5000, [1 => 0]],
            4 => ['SERVICE FEE', 0, 1, 5000, [1 => 0]],
            5 => ['ZINC', 0, 0, 5000, [1 => 5000, 3 => 0]],
            6 => ['ASCORBIC', 0, 0, 0, [1 => 12000]],
        ];
        foreach ($items as $id => [$name, $deleted, $type, $reorder, $quantities]) {
            $this->db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 1000,
                'reorder_level' => $reorder, 'deleted' => $deleted, 'stock_type' => $type, 'allow_alt_description' => 0, 'is_serialized' => 0]);
            foreach ($quantities as $location => $quantity) {
                $this->db->insert('item_quantities', ['item_id' => $id, 'location_id' => $location, 'quantity' => $quantity]);
            }
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    public function testLowStockIsTheLowInventoryReportsRule(): void
    {
        $low = (new Home_dashboard($this->db))->low_stock();
        // VITAMIN C (-2 vs 5), PARACETAMOL at stock (4 vs 10), ZINC at stock (5 vs 5: at its level counts);
        // not: PARACETAMOL at the warehouse (50), a deleted item, a non-stock item, the closed location, ASCORBIC (12 vs 0)
        $this->assertSame(3, $low['count']);
        $this->assertSame(['VITAMIN C', 'PARACETAMOL', 'ZINC'], array_column($low['rows'], 'name'));
        $this->assertSame(['quantity' => -2000, 'reorder_level' => 5000, 'location_name' => 'stock'], array_intersect_key($low['rows'][0], ['location_name' => 0, 'quantity' => 0, 'reorder_level' => 0]));
    }

    public function testExpiringIsWhatIsStillInStockFromThirtyDaysBackToSixtyAhead(): void
    {
        $this->db->insert('receivings', ['receiving_id' => 1, 'receiving_time' => '2026-09-01 10:00:00', 'employee_id' => 1]);
        // item, location, expiry: in stock and in the window (twice the same batch: one line), expired 10 days ago,
        // too far ahead, too long expired, out of stock at that location, a deleted item, no date
        $lines = [[1, 1, '2026-11-01'], [1, 1, '2026-11-01'], [6, 1, '2026-10-14'], [6, 1, '2027-01-30'], [5, 1, '2026-09-01'],
            [2, 1, '2026-11-15'], [3, 1, '2026-11-02'], [1, 2, null], [1, 2, '2026-12-20']];
        foreach ($lines as $i => [$item, $location, $date]) {
            $this->db->insert('receivings_items', ['receiving_id' => 1, 'item_id' => $item, 'line' => $i + 1, 'description' => '', 'expiration' => $date,
                'quantity_purchased' => 1000, 'item_cost_price' => 500, 'item_unit_price' => 1000, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'receiving_quantity' => 1000]);
        }
        $soon = (new Home_dashboard($this->db))->expiring('2026-10-24');
        $this->assertSame(3, $soon['count']);
        $this->assertSame([['ASCORBIC', '2026-10-14', true], ['PARACETAMOL', '2026-11-01', false], ['PARACETAMOL', '2026-12-20', false]],
            array_map(static fn (array $r): array => [$r['name'], $r['expiration'], $r['expired']], $soon['rows']));
        $this->assertSame('warehouse', $soon['rows'][2]['location_name']);
    }

    public function testEachPanelNeedsTheGrantOfTheScreenItSummarises(): void
    {
        foreach (['reports_inventory', 'reports_items'] as $permission) {
            $this->db->insert('permissions', ['permission_id' => $permission, 'module_id' => 'reports', 'location_id' => null]);
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 1, 'menu_group' => '--']);
        }
        $this->assertSame(['today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'], Home_dashboard::panels($this->db, 1));
        // the manager: sales and the Transactions summary, not the stock or items reports
        $this->assertSame(['today', 'sales_week', 'notices', 'news'], Home_dashboard::panels($this->db, 3));
        // the cashier: sales only, so no shop-wide figures
        $this->assertSame(['today', 'notices', 'news'], Home_dashboard::panels($this->db, 4));
        // no grants at all: only what everyone has
        $this->assertSame(['notices', 'news'], Home_dashboard::panels($this->db, 99));
    }

    public function testTheWeeksSalesAreTheTransactionsSummaryRowsDayByDay(): void
    {
        $this->assertSame('2026-10-18', Home_dashboard::first_day('2026-10-24'));
        $report = ['rows' => [
            ['sale_date' => '2026-10-20', 'sales' => 21, 'quantity' => 85, 'subtotal' => 42000, 'tax' => 4497, 'total' => 37503],
            ['sale_date' => '2026-10-24', 'sales' => 1, 'quantity' => 2, 'subtotal' => -1500, 'tax' => 0, 'total' => -1500],
        ]];
        $days = Home_dashboard::week_sales($report, '2026-10-24');
        $this->assertSame(['2026-10-18', '2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24'], array_column($days, 'date'));
        // the Subtotal (tax never taken off), a day without sales as 0, a day of returns below 0 as it is
        $this->assertSame([0, 0, 42000, 0, 0, 0, -1500], array_column($days, 'amount'));
        $this->assertSame([0, 0, 21, 0, 0, 0, 1], array_column($days, 'sales'));
        $this->assertSame(0, array_sum(array_column(Home_dashboard::week_sales([], '2026-10-24'), 'amount')));
    }

    public function testTheBestSellersAreTheItemsSummarysTopFiveByQuantity(): void
    {
        $row = static fn (string $name, int $quantity): array => ['item_name' => $name, 'category' => '-', 'unit_price' => 100, 'quantity' => $quantity, 'subtotal' => $quantity * 100];
        $report = ['columns' => [['key' => 'item_name'], ['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0]], 'rows' => [
            $row('ZINC', 3), $row('ALCOHOL', 12), $row('RETURNED', -2), $row('BIOGESIC', 12), $row('NONE', 0),
            $row('SYRINGE', 7), $row('MASK', 5), $row('GAUZE', 4),
        ]];
        $top = Home_dashboard::top_items($report);
        $this->assertSame(0, $top['scale']);
        // the most first, ties by name, nothing sold 0 or less, five at most
        $this->assertSame(['ALCOHOL', 'BIOGESIC', 'SYRINGE', 'MASK', 'GAUZE'], array_column($top['rows'], 'name'));
        $this->assertSame([12, 12, 7, 5, 4], array_column($top['rows'], 'quantity'));
        $this->assertSame(1200, $top['rows'][0]['subtotal']);
        $this->assertSame(['scale' => 0, 'rows' => []], Home_dashboard::top_items([]));
    }
}

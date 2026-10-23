<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/home/lib/Home_dashboard.php: the Home page's low-stock and expiring panels (owner, 2026-10-24). Low stock
 * is the Low Inventory report's rule (stock items, not deleted, at or below the reorder level, in a location that
 * is not deleted), the closest to running out first; expiring is the receivings' expiry dates of items still in
 * stock there, from 30 days back to 60 days ahead, one line per item, location and date.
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
}

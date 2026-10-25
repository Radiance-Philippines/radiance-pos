<?php
use PHPUnit\Framework\TestCase;

/*
 * Start from Low stock (modules/orders/lib/Order_suggest, #78): the quantity to order from the shop's own sales, on a
 * test shop with a sales history (tests/OrdersStoreTest.php's shop). A day's sales over the window (30 / 60 / 90 days:
 * completed sales less returns at that location; suspended, cancelled, older and other locations' sales left out)
 * x (lead time + days of cover), at least the reorder level, less what is in stock and on order, never below 0, up to
 * whole packs; each line's reason in plain words; the item's supplier, else the one it was last received from.
 */
require_once __DIR__ . '/OrdersStoreTest.php';
require_once __DIR__ . '/../modules/orders/lib/Order_suggest.php';

final class OrdersSuggestTest extends TestCase
{
    private Db $db;
    private string $file;
    private DateTimeImmutable $now;
    private int $sale = 0;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_orders_test_shop('orders_suggest');
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_orders');
        $this->now = new DateTimeImmutable('2026-10-25 18:00:00');
        $item = static fn (string $name, int $pack, ?int $supplier, int $reorder, int $type = 0, int $deleted = 0): array => ['name' => $name, 'description' => '', 'category' => 'MEDICINE', 'item_type' => 0,
            'stock_type' => $type, 'supplier_id' => $supplier, 'item_number' => null, 'cost_price' => 100, 'unit_price' => 150, 'reorder_level' => $reorder, 'receiving_quantity' => $pack,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => $deleted, 'hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each', 'low_sell_item_id' => 0];
        // 1 BIOGESIC (packs of 10, 3 in stock), 2 ADVIL, 3 NEOZEP come from the shop; then:
        $this->db->insert('items', $item('CETIRIZINE', 1000, null, 10000));        // 4: no sales, reorder level 10
        $this->db->insert('items', $item('LOSARTAN', 1000, null, 0));              // 5: stock below 0, no sales
        $this->db->insert('items', $item('SERVICE FEE', 1000, null, 5000, 1));     // 6: not a stocked item
        $this->db->insert('items', $item('OLD SYRUP', 1000, null, 5000, 0, 1));    // 7: deleted
        $this->db->insert('items', $item('AMOXICILLIN', 1000, null, 0));           // 8: sold 50 to 90 days ago
        foreach ([[2, 9000], [3, 5000], [4, 4000], [5, -5000], [8, 0]] as [$id, $q]) {
            $this->db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => $q]);
        }
        // ADVIL: 42 sold in the last 30 days at the stock location (40 + 4, less a return of 2), and what does not count
        $this->sell(2, 40000, '2026-10-01 10:00:00');
        $this->sell(2, 4000, '2026-10-24 10:00:00');
        $this->sell(2, -2000, '2026-10-24 11:00:00', 0, 4);
        $this->sell(2, 99000, '2026-10-20 10:00:00', 1);          // suspended
        $this->sell(2, 99000, '2026-10-20 11:00:00', 2);          // cancelled
        $this->sell(2, 99000, '2026-10-20 12:00:00', 0, 0, 2);    // the branch's
        $this->sell(2, 99000, '2026-09-01 10:00:00');             // 54 days ago
        // BIOGESIC: 30 in the last 30 days, packs of 10
        $this->sell(1, 30000, '2026-10-10 10:00:00');
        // NEOZEP: 30 in the last 30 days, 5 in stock, 20 already on an open order
        $this->sell(3, 30000, '2026-10-12 10:00:00');
        (new Order_store($this->db))->create(['supplier_id' => 4, 'location_id' => 1, 'employee_id' => 1, 'comment' => ''], [['item_id' => 3, 'quantity' => 20000, 'receiving_quantity' => 1000, 'cost_price' => 250]], '2026-10-20 09:00:00');
        // AMOXICILLIN: 60 sold 50 to 90 days ago (in the 60 and 90 day windows only); last received from MERCURY
        $this->sell(8, 30000, '2026-09-05 10:00:00');
        $this->sell(8, 30000, '2026-08-01 10:00:00');
        $this->db->insert('receivings', ['receiving_time' => '2026-08-01 08:00:00', 'supplier_id' => 4, 'employee_id' => 1, 'payment_type' => 'Cash', 'comment' => '', 'reference' => null]);
        $this->db->insert('receivings_items', ['receiving_id' => 1, 'item_id' => 8, 'line' => 1, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => 50000, 'item_cost_price' => 100, 'item_unit_price' => 150, 'item_location' => 1, 'receiving_quantity' => 1000]);
    }

    protected function tearDown(): void
    {
        rpos_orders_test_drop($this->file);
    }

    private function sell(int $item_id, int $quantity, string $time, int $status = 0, int $type = 0, int $location = 1): void
    {
        $id = $this->db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => $status, 'sale_type' => $type]);
        $this->db->insert('sales_items', ['sale_id' => $id, 'item_id' => $item_id, 'description' => '', 'serialnumber' => '', 'line' => ++$this->sale, 'quantity_purchased' => $quantity,
            'item_cost_price' => 100, 'item_unit_price' => 150, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'print_option' => 0]);
    }

    /** @return array<int, array> item_id => row, for 30 days, lead 7, cover 14 at the stock location */
    private function rows(int $window = 30, int $lead = 7, int $cover = 14): array
    {
        $out = [];
        foreach ((new Order_suggest($this->db))->rows(1, $window, $lead, $cover, $this->now) as $row) {
            $out[$row['item_id']] = $row;
        }

        return $out;
    }

    public function test_the_rule_on_one_item(): void
    {
        // sold 42 in 30 days = 1.4 a day; x (7 + 14) = 29.4 needed; 9 in stock -> 20.4 short -> 21
        $b = Order_suggest::line(42000, 30, 7, 14, 9000, 0, 0, 1000);
        $this->assertSame([29400, 29400, 20400, 21, 21000], [$b['needed'], $b['target'], $b['short'], $b['packs'], $b['order']]);
        $this->assertSame('sold 42 in 30 days, 29.4 needed for 7 + 14 days, 9 in stock, 0 on order → order 21', Order_suggest::reason($b));
        // the reorder level is the floor
        $b = Order_suggest::line(3000, 30, 7, 14, 2000, 0, 10000, 1000);
        $this->assertSame([2100, 10000, 8], [$b['needed'], $b['target'], $b['packs']]);
        $this->assertSame('sold 3 in 30 days, 2.1 needed for 7 + 14 days, reorder level 10, 2 in stock, 0 on order → order 8', Order_suggest::reason($b));
        // on order is taken off, never below 0: no overstock
        $b = Order_suggest::line(30000, 30, 7, 14, 5000, 20000, 0, 1000);
        $this->assertSame([21000, 0, 0], [$b['needed'], $b['short'], $b['packs']]);
        $this->assertSame('sold 30 in 30 days, 21 needed for 7 + 14 days, 5 in stock, 20 on order → nothing to order', Order_suggest::reason($b));
        // up to whole packs: 21 short in packs of 10 -> 3 packs (30), as Radiance Store rounds
        $b = Order_suggest::line(30000, 30, 7, 14, 0, 0, 0, 10000);
        $this->assertSame([3, 30000], [$b['packs'], $b['order']]);
        $this->assertSame('sold 30 in 30 days, 21 needed for 7 + 14 days, 0 in stock, 0 on order → order 3 packs of 10 (30)', Order_suggest::reason($b));
        // below 0 in stock counts as empty, so nothing is ordered for an item that does not sell
        $this->assertSame(0, Order_suggest::line(0, 30, 7, 14, -5000, 0, 0, 1000)['packs']);
        $this->assertSame(5, Order_suggest::line(0, 30, 7, 14, -5000, 0, 5000, 1000)['packs'], 'up to its reorder level from empty');
        $this->assertSame('no sales in 30 days, reorder level 5, -5 in stock (counted as 0), 0 on order → order 5', Order_suggest::reason(Order_suggest::line(0, 30, 7, 14, -5000, 0, 5000, 1000)));
        // returns larger than sales are no sales
        $this->assertSame(0, Order_suggest::line(-4000, 30, 7, 14, 0, 0, 0, 1000)['needed']);
        $this->assertSame('no sales in 30 days, reorder level 10, 4 in stock, 0 on order → order 6', Order_suggest::reason(Order_suggest::line(0, 30, 7, 14, 4000, 0, 10000, 1000)));
    }

    public function test_the_shops_history_gives_each_items_quantity(): void
    {
        $rows = $this->rows();
        $this->assertSame([2, 1, 4], array_keys($rows), 'by supplier (UNILAB), then name; no supplier last; nothing for NEOZEP (on order), LOSARTAN (below 0, no sales), the service, the deleted item or AMOXICILLIN (no sales in 30 days)');
        $this->assertSame([42000, 9000, 21], [$rows[2]['basis']['sold'], $rows[2]['basis']['stock'], $rows[2]['basis']['packs']], 'ADVIL: 40 + 4 - 2 returned; suspended, cancelled, the branch\'s and older sales left out');
        $this->assertSame('sold 42 in 30 days, 29.4 needed for 7 + 14 days, 9 in stock, 0 on order → order 21', Order_suggest::reason($rows[2]['basis']));
        $this->assertSame([2, 10000, 3000, 20000], [$rows[1]['basis']['packs'], $rows[1]['basis']['pack'], $rows[1]['basis']['stock'], $rows[1]['basis']['order']], 'BIOGESIC: 21 needed, 3 in stock, 18 short -> 2 packs of 10');
    }

    public function test_the_window_and_the_days_change_the_quantity(): void
    {
        $rows = $this->rows(90);
        $this->assertArrayHasKey(8, $rows, 'AMOXICILLIN sold 60 in the last 90 days');
        // AMOXICILLIN: 60 / 90 days x 21 days = 14
        $this->assertSame([60000, 14000, 14], [$rows[8]['basis']['sold'], $rows[8]['basis']['needed'], $rows[8]['basis']['packs']]);
        $this->assertSame(4, $rows[8]['supplier_id'], 'no supplier on the item: the one it was last received from');
        $this->assertSame('MERCURY', $rows[8]['supplier_name']);
        $this->assertSame(0, $rows[4]['supplier_id'], 'never received: no supplier');
        $this->assertSame(3, $this->rows()[2]['supplier_id'], 'the item\'s own supplier');
        $this->assertArrayNotHasKey(8, $this->rows(30));
        $this->assertSame([9800, 1], [$this->rows(30, 0, 7)[2]['basis']['needed'], $this->rows(30, 0, 7)[2]['basis']['packs']], 'ADVIL with no lead time and a week of cover: 9.8 needed, 9 in stock, 0.8 short -> 1');
        $this->assertSame([30, 60, 90], Order_rules::WINDOWS);
        $this->assertSame(30, Order_rules::window('45'), 'only the windows offered');
        $this->assertSame(60, Order_rules::window('60'));
        $this->assertSame(7, Order_rules::days('', Order_rules::LEAD_DAYS));
        $this->assertSame(7, Order_rules::days('7.5', Order_rules::LEAD_DAYS), 'whole days only');
        $this->assertSame(7, Order_rules::days('366', Order_rules::LEAD_DAYS));
        $this->assertSame(0, Order_rules::days('0', Order_rules::LEAD_DAYS));
        $this->assertSame(10, Order_rules::typed_days('10', 7));
        $this->assertSame(7, Order_rules::typed_days(null, 7));
    }

    public function test_a_page_of_the_lines_is_the_same_lines_in_the_same_order_under_their_groups(): void
    {
        // #119: three suppliers' groups of 3, 1 and 4 lines (cost_raw 1..8), then every page size and every page
        $groups = [];
        $n = 0;
        foreach ([[5, 'UNILAB', 3], [6, 'MERCURY', 1], [0, '', 4]] as [$id, $name, $count]) {
            $lines = [];
            for ($i = 0; $i < $count; $i++) {
                $n++;
                $lines[] = ['item_id' => 100 + $n, 'cost_raw' => $n];
            }
            $groups[] = ['supplier_id' => $id, 'name' => $name, 'lines' => $lines, 'total' => 'ignored'];
        }
        $all = [];
        foreach ($groups as $group) {
            foreach ($group['lines'] as $line) {
                $all[] = [$group['supplier_id'], $line['item_id']];
            }
        }
        foreach ([1, 2, 3, 5, 8, 25] as $limit) {
            $seen = [];
            for ($offset = 0; $offset < count($all); $offset += $limit) {
                $page = Order_suggest::page($groups, $offset, $limit);
                $this->assertLessThanOrEqual($limit, array_sum(array_map(static fn (array $g): int => count($g['lines']), $page)));
                foreach ($page as $group) {
                    $this->assertSame(array_sum(array_column($group['lines'], 'cost_raw')), $group['total'], 'a page\'s group total is its lines\'');
                    foreach ($group['lines'] as $line) {
                        $seen[] = [$group['supplier_id'], $line['item_id']];
                    }
                }
            }
            $this->assertSame($all, $seen, "every line once, in order, under its own group (pages of $limit)");
        }
        $this->assertSame([], Order_suggest::page($groups, 8, 25), 'past the last line: nothing');
    }

    public function test_the_ticks_of_every_page_are_read_and_checked(): void
    {
        // #119: what Low stock posts in "ticked" (rpos-orders.js): every ticked line with its quantity, and the supplier for
        // the lines without one
        $this->assertSame(['lines' => [12 => '3', 7 => '1.5'], 'none' => 6001], Order_rules::ticked('{"lines":{"12":"3","7":"1.5"},"none":"6001"}'));
        $this->assertSame(['lines' => [12 => '3'], 'none' => null], Order_rules::ticked('{"lines":{"12":3},"none":null}'));
        $this->assertSame(['lines' => [], 'none' => null], Order_rules::ticked('{"lines":{}}'), 'everything cleared: nothing to order');
        // not that field: the page's own pick[] / packs[] count
        foreach (['', 'x', '[]', '{"lines":["12"]}', '{"lines":{"abc":"1"}}', '{"lines":{"0":"1"}}', '{"lines":{"12":[1]}}', '{"none":"5"}'] as $bad) {
            $this->assertNull(Order_rules::ticked($bad), $bad);
        }
        $many = json_encode(['lines' => array_fill_keys(range(1, Order_rules::MAX_TICKED + 1), '1')]);
        $this->assertNull(Order_rules::ticked((string) $many), 'at most MAX_TICKED lines');
        $this->assertSame(['lines' => [5 => '2'], 'none' => null], Order_rules::ticked('{"lines":{"5":"2"},"none":"-3"}'), 'a supplier id is a whole number');
    }
}

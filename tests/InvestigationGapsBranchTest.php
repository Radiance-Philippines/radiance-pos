<?php
use PHPUnit\Framework\TestCase;

/*
 * The Investigation's selling gaps (#139) for one branch (#199; the JVM investigation, 2026-11-01: the receiving in a
 * gap and the main receiver were looked for shop-wide): on a test shop file (migrations/0001, the tests' shop_ prefix)
 * with two branches, Amlodipine sells at Lacson every day of June to August but July 10-30, at zero stock from July 9.
 * During the gap Xan receives Amlodipine and two more deliveries at Mandalagan, and Yvo one delivery at Lacson. Asked
 * for Lacson, the gap has no receiving of its own and Yvo received most there; asked for every branch, Xan's
 * receiving and Xan, as before.
 */
require_once __DIR__ . '/../modules/investigation/lib/Investigation_checks.php';

final class InvestigationGapsBranchTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-gaps-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('gaps_branch_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        foreach ([1 => 'Ana', 2 => 'Yvo', 3 => 'Xan'] as $id => $first) {
            $db->insert('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => strtolower($first) . 'test', 'password' => 'x', 'person_id' => $id]);
        }
        $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'Lacson', 'deleted' => 0]);
        $db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Mandalagan', 'deleted' => 0]);
        foreach ([1 => ['Amlodipine', 400, 800], 2 => ['Vitamin C', 200, 500]] as $id => [$name, $cost, $price]) {
            $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => $cost, 'unit_price' => $price, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
        }
        $sale = 0;
        $ring = static function (string $at, int $item, int $price) use ($db, &$sale): void {
            $id = ++$sale;
            $db->insert('sales', ['sale_id' => $id, 'sale_time' => $at, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'invoice_number' => null, 'sale_status' => 0, 'sale_type' => 0]);
            $db->insert('sales_items', ['sale_id' => $id, 'item_id' => $item, 'line' => 1, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => 1000, 'item_cost_price' => 0,
                'item_unit_price' => $price, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'print_option' => 0]);
        };
        for ($t = strtotime('2026-06-01'); $t <= strtotime('2026-08-31'); $t += 86400) {
            $day = date('Y-m-d', $t);
            $ring($day . ' 10:15:00', 2, 500); // the shop is open every day
            if ($day <= '2026-07-09' || $day >= '2026-07-31') {
                $ring($day . ' 10:20:00', 1, 800);
            }
        }
        $move = static fn (int $item, int $who, string $at, string $why, int $location, int $qty) => $db->insert('inventory', ['trans_items' => $item, 'trans_user' => $who, 'trans_date' => $at, 'trans_comment' => $why, 'trans_location' => $location, 'trans_inventory' => $qty]);
        $move(1, 2, '2026-06-01 08:00:00', 'Count: opening stock', 1, 39000);
        $move(1, 1, '2026-07-09 10:20:00', 'POS 950', 1, -39000);
        // during the gap: Xan at Mandalagan (Amlodipine, then two more), Yvo at Lacson (Vitamin C)
        foreach ([[10, 3, '2026-07-15 09:00:00', 1, 2], [11, 3, '2026-07-16 09:00:00', 2, 2], [12, 3, '2026-07-17 09:00:00', 2, 2], [20, 2, '2026-07-20 09:00:00', 2, 1]] as [$id, $who, $at, $item, $location]) {
            $db->insert('receivings', ['receiving_id' => $id, 'receiving_time' => $at, 'supplier_id' => null, 'employee_id' => $who, 'comment' => '', 'payment_type' => 'Cash', 'reference' => null]);
            $db->insert('receivings_items', ['receiving_id' => $id, 'item_id' => $item, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 20000, 'item_cost_price' => 400,
                'item_unit_price' => 800, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'receiving_quantity' => 1000]);
            $move($item, $who, $at, 'RECV ' . $id, $location, 20000);
        }
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    /** @return array<string, mixed> Amlodipine's gap */
    private function gap(?int $location): array
    {
        $found = (new Investigation_checks($this->db, '2026-06-01 00:00:00', '2026-09-01 00:00:00', $location))->selling_gaps();
        $rows = array_values(array_filter($found['rows'], static fn (array $r): bool => $r['item'] === 'Amlodipine'));
        $this->assertCount(1, $rows, 'one gap');
        $this->assertSame(['2026-07-09', '2026-07-31', true], [$rows[0]['from'], $rows[0]['to'], $rows[0]['zero']]);

        return $rows[0] + ['by_receiver' => $found['by_receiver']];
    }

    public function test_one_branch_looks_for_its_own_receiving_and_receiver(): void
    {
        $lacson = $this->gap(1);
        $this->assertNull($lacson['receiving_id'], 'Mandalagan\'s receiving is not Lacson\'s');
        $this->assertNull($lacson['received_at']);
        $this->assertSame([2, 'Yvo Test'], [$lacson['receiver_id'], $lacson['receiver']], 'who received most at Lacson then');
        $this->assertSame([2], array_keys($lacson['by_receiver']));
        // a branch with none of the item's sales has no gap to show
        $this->assertSame([], (new Investigation_checks($this->db, '2026-06-01 00:00:00', '2026-09-01 00:00:00', 2))->selling_gaps()['rows']);
    }

    public function test_every_branch_looks_shop_wide_as_before(): void
    {
        $all = $this->gap(null);
        $this->assertSame([10, '2026-07-15 09:00:00', 'Xan Test'], [$all['receiving_id'], $all['received_at'], $all['received_by']]);
        $this->assertSame([3, 'Xan Test'], [$all['receiver_id'], $all['receiver']], 'three receivings in the gap, the most');
    }
}

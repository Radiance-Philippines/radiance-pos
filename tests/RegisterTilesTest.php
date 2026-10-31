<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../modules/sales/Sales_tiles.php';

/*
 * The Sales register's tiles (#188, modules/sales/Sales_tiles): which items a tab shows, a page at a time, with their
 * stock at the register's branch; the best sellers of the branch; the search (the register's own rule: name or item
 * number, then kits); the tab asked for, checked.
 *
 * The shop: two branches (1 Lacson, 2 Mandalagan); 30 medicines (M01..M30, stock 10 + n at Lacson, 100 + n at
 * Mandalagan, none for M30 there), 3 vitamins (one a service without stock, one deleted), a kit item (item_type 1,
 * never a tile), an amount-entry item, two kits.
 */
final class RegisterTilesTest extends TestCase
{
    private Db $db;
    private string $file;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-10-31 18:00:00');
        $this->file = sys_get_temp_dir() . '/rpos-register-tiles-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('register_tiles' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_merge(array_keys(require __DIR__ . '/../core/schema_map.php'), ['rpos_migrations']);
        $this->db->pdo()->exec((string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        $this->db->transaction(function (Db $db): void {
            $db->insert('people', ['person_id' => 1, 'first_name' => 'Kim', 'last_name' => 'Cruz', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => 'kim', 'password' => 'x', 'person_id' => 1, 'deleted' => 0, 'hash_version' => 2]);
            $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'Lacson', 'deleted' => 0]);
            $db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Mandalagan', 'deleted' => 0]);
            for ($n = 1; $n <= 30; $n++) {
                $this->item($db, $n, sprintf('M%02d Medicine', $n), 'MEDICINE', 'MED-' . $n, 100 * $n);
                $db->insert('item_quantities', ['item_id' => $n, 'location_id' => 1, 'quantity' => (10 + $n) * 1000]);
                if ($n !== 30) {
                    $db->insert('item_quantities', ['item_id' => $n, 'location_id' => 2, 'quantity' => (100 + $n) * 1000]);
                }
            }
            $this->item($db, 31, 'Vitamin C 500mg', 'VITAMINS', '4800000000031', 650);
            $db->insert('item_quantities', ['item_id' => 31, 'location_id' => 1, 'quantity' => 0]);
            $this->item($db, 32, 'Vitamin Consult', 'VITAMINS', null, 5000, ['stock_type' => 1]);
            $this->item($db, 33, 'Vitamin E (old)', 'VITAMINS', null, 900, ['deleted' => 1]);
            $this->item($db, 34, 'Flu Kit price', 'KITS', null, 2000, ['item_type' => 1]);
            $this->item($db, 35, 'Open amount 50% off', '', 'OPEN-1', 0, ['item_type' => 2]);
            $db->insert('item_kits', ['item_kit_id' => 1, 'item_kit_number' => 'KIT-FLU', 'name' => 'Flu Care Pack', 'description' => '']);
            $db->insert('item_kits', ['item_kit_id' => 2, 'item_kit_number' => 'KIT-VIT', 'name' => 'Vitamin Bundle', 'description' => '']);
            foreach ([[1, 1], [1, 2], [2, 31]] as [$kit, $item]) {
                $db->insert('item_kit_items', ['item_kit_id' => $kit, 'item_id' => $item, 'quantity' => 1000, 'kit_sequence' => 0]);
            }
        });
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function item(Db $db, int $id, string $name, string $category, ?string $number, int $price, array $extra = []): void
    {
        $db->insert('items', $extra + ['item_id' => $id, 'name' => $name, 'category' => $category, 'item_number' => $number, 'description' => '', 'cost_price' => (int) ($price / 2),
            'unit_price' => $price, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'hsn_code' => '']);
    }

    /** A sale of [item id => quantity] at a branch, $days before now ($status 0 completed, 1 suspended) */
    private function sale(int $location, int $days, array $lines, int $status = 0): void
    {
        $this->db->transaction(function (Db $db) use ($location, $days, $lines, $status): void {
            $id = $db->insert('sales', ['sale_time' => $this->now->modify('-' . $days . ' days')->format('Y-m-d H:i:s'), 'employee_id' => 1, 'sale_status' => $status, 'sale_type' => 0]);
            $line = 0;
            foreach ($lines as $item => $qty) {
                $db->insert('sales_items', ['sale_id' => $id, 'item_id' => $item, 'line' => ++$line, 'quantity_purchased' => $qty * 1000, 'item_cost_price' => 0, 'item_unit_price' => 100, 'item_location' => $location]);
            }
        });
    }

    private function names(array $page): array
    {
        return array_map(static fn (array $t): string => $t['name'], $page['tiles']);
    }

    public function testATabShowsTheItemsToSellAPageAtATimeByName(): void
    {
        $tiles = new Sales_tiles($this->db, 1);
        $this->assertTrue($tiles->has_items());
        $this->assertSame(['MEDICINE', 'VITAMINS'], $tiles->categories(), 'no empty category, no deleted item\'s, no kit item\'s');

        $first = $tiles->page('all', '', '', 1);
        $this->assertSame(33, $first['total'], '30 medicines, 2 vitamins, the amount entry; not the deleted one, not the kit item');
        $this->assertCount(Sales_tiles::PAGE, $first['tiles']);
        $this->assertTrue($first['more']);
        $this->assertSame('M01 Medicine', $first['tiles'][0]['name']);
        $second = $tiles->page('all', '', '', 2);
        $this->assertCount(33 - Sales_tiles::PAGE, $second['tiles']);
        $this->assertFalse($second['more']);
        $this->assertSame([], array_intersect($this->names($first), $this->names($second)), 'no tile twice');
        $this->assertContains('Open amount 50% off', $this->names($second), 'an amount-entry item is sold as the search offers it');
        $this->assertSame([], $tiles->page('all', '', '', 3)['tiles'], 'past the end: nothing');

        $vitamins = $tiles->page('cat', 'VITAMINS', '', 1);
        $this->assertSame(['Vitamin C 500mg', 'Vitamin Consult'], $this->names($vitamins));
        $this->assertFalse($vitamins['more']);
        $this->assertSame(['31', '32'], array_column($vitamins['tiles'], 'value'), 'a tile carries what the search would pick: the item id');
    }

    public function testATileShowsItsStockAtTheRegistersBranch(): void
    {
        $lacson = array_column((new Sales_tiles($this->db, 1))->page('all', '', '', 2)['tiles'], 'stock', 'item_id');
        $mandalagan = array_column((new Sales_tiles($this->db, 2))->page('all', '', '', 2)['tiles'], 'stock', 'item_id');
        $this->assertSame(40000, (int) $lacson[30], 'M30 at Lacson: 40');
        $this->assertSame(0, (int) $mandalagan[30], 'M30 has no row at Mandalagan: 0');
        $first = array_column((new Sales_tiles($this->db, 2))->page('all', '', '', 1)['tiles'], 'stock', 'item_id');
        $this->assertSame(101000, (int) $first[1], 'M01 at Mandalagan: 101');
        $vitamins = array_column((new Sales_tiles($this->db, 1))->page('cat', 'VITAMINS', '', 1)['tiles'], null, 'item_id');
        $this->assertSame(0, (int) $vitamins[31]['stock'], 'out of stock: 0');
        $this->assertNull($vitamins[32]['stock'], 'a service keeps no stock');
        $this->assertSame(650, (int) $vitamins[31]['price']);
    }

    public function testTheBestSellersAreTheBranchsOwnMostSoldLately(): void
    {
        $tiles = new Sales_tiles($this->db, 1);
        $this->assertSame(['ids' => [], 'days' => 0], $tiles->best($this->now), 'no sales yet: no Best sellers');

        // the last 30 days at Lacson: M05 x9, M02 x7 (5 + 2), M09 x4 less a return of 1, M01 x50 in a suspended sale
        // only; Mandalagan's sale; older ones: M11, M12 60 days ago, M20, M21 200 days ago
        $this->sale(1, 2, [5 => 9, 2 => 5]);
        $this->sale(1, 10, [2 => 2, 9 => 4]);
        $this->sale(1, 12, [9 => -1]);
        $this->sale(1, 1, [1 => 50], 1);
        $this->sale(2, 3, [7 => 80]);
        $this->sale(1, 60, [11 => 3, 12 => 3]);
        $this->sale(1, 200, [20 => 1, 21 => 1]);

        // 3 items in 30 days, 5 in 90 (fewer than BEST_ENOUGH): the last 365 days, all 7 of them
        $best = $tiles->best($this->now);
        $this->assertSame(365, $best['days']);
        $this->assertSame([5, 2, 9, 11, 12, 20, 21], $best['ids'], 'most sold first, then by name; the return taken off, the suspended sale and the other branch not counted');

        // 6 more items in 90 days: 11, enough
        $this->sale(1, 45, [13 => 1, 14 => 1, 15 => 1, 16 => 1, 17 => 1, 18 => 1]);
        $best = $tiles->best($this->now);
        $this->assertSame(90, $best['days']);
        $this->assertSame([5, 2, 9, 11, 12, 13, 14, 15, 16, 17, 18], $best['ids']);

        // enough in 30 days: those only
        $this->sale(1, 5, [3 => 1, 4 => 1, 6 => 1, 8 => 1, 10 => 1]);
        $best = $tiles->best($this->now);
        $this->assertSame(30, $best['days']);
        $this->assertSame([5, 2, 9, 3, 4, 6, 8, 10], $best['ids']);
        $page = $tiles->page('best', '', '', 1, $best['ids']);
        $this->assertSame(['M05 Medicine', 'M02 Medicine', 'M09 Medicine', 'M03 Medicine'], array_slice($this->names($page), 0, 4), 'the tiles keep the best sellers\' order');
        $this->assertFalse($page['more']);

        $this->assertSame([7], (new Sales_tiles($this->db, 2))->best($this->now)['ids'], 'Mandalagan\'s own');
    }

    public function testTheSearchFindsItemsByNameOrNumberThenKits(): void
    {
        $tiles = new Sales_tiles($this->db, 1);
        $vit = $tiles->page('best', '', 'vit', 1);
        $this->assertSame(['Vitamin C 500mg', 'Vitamin Consult', 'Vitamin Bundle'], $this->names($vit), 'whatever tab is open; the items, then the kits');
        $this->assertSame('KIT 2', $vit['tiles'][2]['value'], 'a kit\'s value is the search\'s "KIT 2"');
        $this->assertSame(1, $vit['tiles'][2]['parts'], 'how many items the kit holds');
        $this->assertSame(['M12 Medicine'], $this->names($tiles->page('all', '', 'MED-12', 1)), 'by item number');
        $this->assertSame(['Vitamin C 500mg'], $this->names($tiles->page('all', '', '4800000000031', 1)), 'a barcode');
        $this->assertSame(['Open amount 50% off'], $this->names($tiles->page('all', '', '50%', 1)), '% is a letter, not a wildcard');
        $this->assertSame([], $tiles->page('all', '', 'zzqx', 1)['tiles']);
        $this->assertSame(0, $tiles->page('all', '', 'zzqx', 1)['total']);
        $this->assertSame(['Flu Care Pack'], $this->names($tiles->page('all', '', 'KIT-FLU', 1)), 'a kit by its number');

        $medicine = $tiles->page('all', '', 'medicine', 1);
        $this->assertSame(30, $medicine['total']);
        $this->assertTrue($medicine['more']);
        $this->assertCount(6, $tiles->page('all', '', 'medicine', 2)['tiles']);

        // an item number that is the text exactly first, then the names that start with it, then the rest by name
        $this->db->transaction(function (Db $db): void {
            $this->item($db, 40, 'Zinc 10mg Tablet', 'MINERALS', 'ZN', 500);
            $this->item($db, 41, 'Amazing Zinc Syrup', 'MINERALS', 'ZN-2', 900);
            $this->item($db, 42, 'Ascorbic Acid + Zinc', 'MINERALS', null, 700);
        });
        $this->assertSame(['Zinc 10mg Tablet', 'Amazing Zinc Syrup'], $this->names($tiles->page('all', '', 'zn', 1)));
        $this->assertSame(['Zinc 10mg Tablet', 'Amazing Zinc Syrup', 'Ascorbic Acid + Zinc'], $this->names($tiles->page('all', '', 'zinc', 1)));
    }

    public function testTheKitsTabAndAnEmptyShop(): void
    {
        $tiles = new Sales_tiles($this->db, 1);
        $this->assertTrue($tiles->has_kits());
        $kits = $tiles->page('kits', '', '', 1);
        $this->assertSame(['Flu Care Pack', 'Vitamin Bundle'], $this->names($kits));
        $this->assertSame(['KIT 1', 'KIT 2'], array_column($kits['tiles'], 'value'));

        $this->db->transaction(function (Db $db): void {
            foreach (['item_kit_items', 'item_kits', 'item_quantities', 'items'] as $table) {
                $db->exec('DELETE FROM {' . $table . '}');
            }
        });
        $this->assertFalse($tiles->has_items(), 'nothing to sell: the register says how to add an item');
        $this->assertSame([], $tiles->categories());
        $this->assertSame(0, $tiles->page('all', '', '', 1)['total']);
    }

    public function testTheTabAskedForIsChecked(): void
    {
        $cats = ['MEDICINE', 'VITAMINS'];
        $this->assertSame(['best', ''], Sales_tiles::tab('', $cats, true, true), 'none asked: Best sellers');
        $this->assertSame(['all', ''], Sales_tiles::tab('', $cats, false, true), 'no best sellers yet: All items');
        $this->assertSame(['all', ''], Sales_tiles::tab('best', $cats, false, true));
        $this->assertSame(['cat', 'VITAMINS'], Sales_tiles::tab('cat:VITAMINS', $cats, true, true));
        $this->assertSame(['best', ''], Sales_tiles::tab('cat:SNACKS', $cats, true, true), 'a category the shop does not have');
        $this->assertSame(['kits', ''], Sales_tiles::tab('kits', $cats, true, true));
        $this->assertSame(['best', ''], Sales_tiles::tab('kits', $cats, true, false), 'no kits');
        $this->assertSame(['all', ''], Sales_tiles::tab('all', $cats, true, true));
    }

    public function testATileWithoutAPictureShowsItsLetterOnASteadyColour(): void
    {
        $this->assertSame('P', Sales_tiles::letter('paracetamol'));
        $this->assertSame('3', Sales_tiles::letter('3-in-1 Coffee'));
        $this->assertSame('Ñ', Sales_tiles::letter(' ñame'));
        $this->assertSame('#', Sales_tiles::letter('(+)'));
        $hue = Sales_tiles::hue('Biogesic 500mg');
        $this->assertSame($hue, Sales_tiles::hue(' biogesic 500MG '), 'the same name, the same colour');
        foreach (['A', 'Bb', 'Ccc', 'Paracetamol', 'Neozep', 'Vitamin C'] as $name) {
            $this->assertGreaterThanOrEqual(0, Sales_tiles::hue($name));
            $this->assertLessThan(8, Sales_tiles::hue($name));
        }
    }

    public function testATilesPictureIsTheItemsOwnFileNeverAThumbnail(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-tile-pics-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            if (function_exists('imagecreatetruecolor')) {
                $image = imagecreatetruecolor(600, 300);
                imagepng($image, $dir . '/12.png');
                touch($dir . '/12_thumb.png');
                $this->assertSame('12.png', Sales_tiles::picture($dir, '12.png'));
                $this->assertSame('12.png', Sales_tiles::picture($dir, '12'), 'an old OSPOS name without its extension');
                $tile = Sales_tiles::tile_file($dir, '12.png');
                $this->assertSame($dir . '/12_tile.png', $tile);
                [$w, $h] = getimagesize($tile);
                $this->assertSame([Sales_tiles::TILE, Sales_tiles::TILE / 2], [$w, $h], 'at most TILE px each way, its shape kept');
                $this->assertSame('12.png', Sales_tiles::picture($dir, '12'), 'never its own tile copy');
            }
            $this->assertNull(Sales_tiles::picture($dir, ''));
            $this->assertNull(Sales_tiles::picture($dir, '../../etc/passwd'));
            $this->assertNull(Sales_tiles::picture($dir, 'missing.jpg'));
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }
}

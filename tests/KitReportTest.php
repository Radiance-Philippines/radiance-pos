<?php
use PHPUnit\Framework\TestCase;

/*
 * The Kits v2 conversion report (#256 W2: modules/item_kits/lib/Kit_report, core/Pos/KitMap, tools/kits-report.php) on
 * a new shop file with every migration, holding the golden fixtures' kit shapes (tests/golden/fixtures/kits-0001..0018:
 * a kit item A at ₱499.00 with no stock and ₱150.00 off, or no kit item and 10% off; B ₱120.00 x2, C ₱80.50 with stock,
 * D a ₱15.00 service) under each price option. The report's "register today" must be what the golden recordings say
 * the old register charged, and the new price what docs/KITS-REDESIGN.md §5 maps it to (the owner's answers: ₱ off the
 * list's way, a ₱0.00 kit its items less its discount with "Check this price"). The shop file is opened read-only: the
 * report writes nothing.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class KitReportTest extends TestCase
{
    private static string $dir = '';
    /** @var array<int, array<string, mixed>> item_kit_id => its report entry */
    private static array $kits = [];
    private static array $report = [];
    private static string $before = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rpos-kit-report-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700, true);
        $file = self::$dir . '/pos.sqlite';
        rpos_new_shop_build($file, ['company' => 'Kit Report Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("UPDATE app_config SET value = '0' WHERE key IN ('default_sales_discount')");
        // A the kit item (no stock, item type Kit), B and C with stock, D a service, E deleted
        $insert = $pdo->prepare('INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number, tax_category_id, low_sell_item_id)'
            . " VALUES (?, ?, 'Kits', '', ?, ?, 0, 0, ?, ?, ?, NULL, 1, ?)");
        foreach ([[101, 'Kit box A', 30000, 49900, 1, 1, 0], [102, 'Gauze B', 6000, 12000, 0, 0, 0], [103, 'Betadine C', 5000, 8050, 0, 0, 0], [104, 'Wound care D', 0, 1500, 1, 0, 0], [105, 'Old plaster E', 500, 1000, 0, 0, 1]] as [$id, $name, $cost, $price, $stock, $type, $deleted]) {
            $insert->execute([$id, $name, $cost, $price, $stock, $type, $deleted, $id]);
        }
        $pdo->exec('INSERT INTO item_quantities (item_id, location_id, quantity) SELECT item_id, 1, 100000 FROM items WHERE item_id BETWEEN 101 AND 105');
        $kit = $pdo->prepare("INSERT INTO item_kits (item_kit_id, item_kit_number, name, item_id, kit_discount, kit_discount_type, price_option, print_option, description) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, '')");
        $part = $pdo->prepare('INSERT INTO item_kit_items (item_kit_id, item_id, quantity, kit_sequence) VALUES (?, ?, ?, ?)');
        // [id, name, kit item, discount x100, type (0 percent, 1 amount), price option, print option, with E]
        foreach ([
            [1, 'All priced, kit item, P150 off', 101, 15000, 1, 0, 0, false],
            [2, 'All priced, 10% off, priced only', 0, 1000, 0, 0, 1, false],
            [3, 'Kit only, kit item, P150 off', 101, 15000, 1, 1, 0, false],
            [4, 'Kit only, no kit item, 10% off', 0, 1000, 0, 1, 0, false],
            [5, 'Kit and stock, kit item, P150 off', 101, 15000, 1, 2, 0, false],
            [6, 'Kit and stock, 10% off', 0, 1000, 0, 2, 0, false],
            [7, 'With a deleted item', 0, 1000, 0, 0, 0, true],
        ] as [$id, $name, $kit_item, $discount, $type, $price_option, $print_option, $with_e]) {
            $kit->execute([$id, $name, $kit_item, $discount, $type, $price_option, $print_option]);
            foreach ([[102, 2000], [103, 1000], [104, 1000]] as $seq => [$item, $quantity]) {
                $part->execute([$id, $item, $quantity, $seq]);
            }
            if ($with_e) {
                $part->execute([$id, 105, 1000, 3]);
            }
        }
        // every handle let go first: the connection closes and checkpoints its WAL now, not after the hash below
        $insert = $kit = $part = $pdo = null;
        self::$before = hash_file('sha256', $file);

        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/kits-report.php', self::$dir, '--at=2026-11-09 10:00:00'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p), $err . $out);
        self::$report = (array) json_decode($out, true);
        foreach (self::$report['kits'] ?? [] as $entry) {
            self::$kits[(int) $entry['item_kit_id']] = $entry;
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir(self::$dir);
    }

    /** [list today, register today, new price, change, check_price, reasons without the prefix] */
    private static function line(int $id): array
    {
        $k = self::$kits[$id];

        return [$k['old']['list'], $k['old']['register'], $k['new']['price'], $k['change'], $k['new']['check_price'], array_map(static fn (string $r): string => substr($r, strlen('rpos_kits_why_')), $k['reasons'])];
    }

    public function test_the_register_today_is_what_the_golden_recordings_charged(): void
    {
        // tests/golden/README.md §1.4: kits-0001.. (kit item, P150 off) and the no kit item 10% off kits
        $this->assertSame(['684.50', '301.95', '349.00', '0.00', '320.50', '288.45'], array_map(static fn (int $id): string => self::$kits[$id]['old']['register'], [1, 2, 3, 4, 5, 6]));
        $this->assertSame(['684.50', '301.95', '349.00', '0.00', '669.50', '288.45'], array_map(static fn (int $id): string => self::$kits[$id]['old']['list'], [1, 2, 3, 4, 5, 6]), 'the list (and the labels)');
    }

    public function test_each_kit_maps_as_the_plan_says(): void
    {
        // all priced: the kit item becomes one more item; P150 off once a kit, the money the same
        $this->assertSame(['684.50', '684.50', '684.50', '0.00', false, ['kit_item_kept', 'amount_once']], self::line(1));
        $this->assertSame(['items', 'amount', '150.00'], [self::$kits[1]['new']['pricing'], self::$kits[1]['new']['off_kind'], self::$kits[1]['new']['off_value']]);
        // all priced, a percent: the same to the centavo; the "priced only" printing goes
        $this->assertSame(['301.95', '301.95', '301.95', '0.00', false, ['same', 'print']], self::line(2));
        // kit only with its kit item: its own price is what the kit item's line charged
        $this->assertSame(['349.00', '349.00', '349.00', '0.00', false, ['kit_item_kept', 'own_from_kit_item']], self::line(3));
        $this->assertSame(['own', '349.00'], [self::$kits[3]['new']['pricing'], self::$kits[3]['new']['own_price']]);
        // kit only without a kit item rang P0.00: its items less its 10%, with "Check this price"
        $this->assertSame(['0.00', '0.00', '301.95', '301.95', true, ['was_free']], self::line(4));
        // kit and stock: the list's figure as its own price (the owner's P-off answer: the list's way)
        $this->assertSame(['669.50', '320.50', '669.50', '349.00', false, ['kit_item_kept', 'own_from_list']], self::line(5));
        $this->assertSame(['288.45', '288.45', '288.45', '0.00', false, ['own_from_list']], self::line(6));
    }

    public function test_a_kit_with_a_deleted_item_is_not_rung_and_the_counts_add_up(): void
    {
        $this->assertTrue(self::$kits[7]['not_rung']);
        $this->assertContains('rpos_kits_why_deleted_item', self::$kits[7]['reasons']);
        $this->assertTrue(self::$kits[7]['items'][3]['deleted']);
        $this->assertSame(['kits' => 7, 'same' => 4, 'changed' => 2, 'check_price' => 1, 'not_rung' => 1], self::$report['counts']);
        // the old kit item, listed (question 4: left as an ordinary item)
        $this->assertSame([['item_id' => 101, 'name' => 'Kit box A', 'deleted' => false, 'kits' => 3]], self::$report['kit_items']);
        $this->assertFalse(self::$report['switch'], 'kits_v2 off, as migration 0045 leaves every shop');
    }

    public function test_the_shop_file_is_left_as_it_was(): void
    {
        $this->assertSame(self::$before, hash_file('sha256', self::$dir . '/pos.sqlite'), 'opened read-only: nothing written');
    }
}

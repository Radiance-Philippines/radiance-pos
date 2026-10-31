<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Schema;

/*
 * modules/item_kits Item_kit_store on a real SQLite shop file (tests/TaxesStoreTest.php's shop): a kit and its items
 * saved in one transaction, the kit number check, deleting, the list's totals, the item suggestions, and the proof
 * that a kit saved by this screen rings up at the register (core/Pos Register on SqliteStore) exactly as the same kit
 * written the way the shops' data has it.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/item_kits/Item_kit_rules.php';
require_once __DIR__ . '/../modules/item_kits/Item_kit_store.php';

final class ItemKitsStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Item_kit_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'items', 'item_kits', 'sales', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('kits_store');
        $this->store = new Item_kit_store($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    /** The kit form as the screen posts it, through the rules (what Item_kits::save does) */
    private function save_through_screen(?int $id, array $post): int
    {
        $held = [];
        foreach ($id !== null ? $this->store->items($id) : [] as $row) {
            $held[(int) $row['item_id']] = true;
        }
        $parsed = Item_kit_rules::parse($post, [
            'existing' => $id !== null ? $this->store->kit($id) : null,
            'existing_items' => $held,
            'item' => fn (int $item_id): ?array => $this->store->item($item_id),
            'number_taken' => fn (string $n): bool => $this->store->number_taken($n, $id),
            'allow_duplicates' => false,
        ]);
        $this->assertSame([], $parsed['errors']);

        return $this->store->save($id, $parsed['kit'], $parsed['items']);
    }

    private static function post(array $over = []): array
    {
        return $over + [
            'item_kit_number' => 'KIT-FLU', 'name' => 'Flu Care Kit', 'kit_item_id' => '3', 'kit_discount_type' => '0', 'kit_discount' => '10',
            'price_option' => '0', 'print_option' => '0', 'description' => '',
            'item_kit_qty' => ['2' => '1', '1' => '2'], 'item_kit_seq' => ['2' => '1', '1' => '1'],
        ];
    }

    public function test_a_kit_and_its_items_are_saved_together_in_order(): void
    {
        $id = $this->save_through_screen(null, self::post());
        $this->assertSame(1, $id);
        $this->assertSame(['item_kit_id' => 1, 'item_kit_number' => 'KIT-FLU', 'name' => 'Flu Care Kit', 'item_id' => 3, 'kit_discount' => 1000, 'kit_discount_type' => 0, 'price_option' => 0, 'print_option' => 0, 'description' => ''], $this->db->row('SELECT * FROM {item_kits}'));
        // equal sequences keep the order they were posted in (Item_kit_items::save inserted them in that order)
        $this->assertSame([[2, 1000, 1], [1, 2000, 1]], array_map(static fn (array $r): array => [(int) $r['item_id'], (int) $r['quantity'], (int) $r['kit_sequence']], $this->store->items(1)));
        $this->assertSame('Flu Care Kit', $this->store->kit(1)['item_name']);

        // saving again replaces the items
        $this->save_through_screen(1, self::post(['item_kit_qty' => ['1' => '3'], 'item_kit_seq' => ['1' => '0']]));
        $this->assertSame([[1, 3000, 0]], array_map(static fn (array $r): array => [(int) $r['item_id'], (int) $r['quantity'], (int) $r['kit_sequence']], $this->store->items(1)));
    }

    public function test_the_kit_number_is_checked_as_the_shop_compared_it(): void
    {
        $this->save_through_screen(null, self::post());
        $this->assertTrue($this->store->number_taken('kit-flu  ', null));
        $this->assertFalse($this->store->number_taken('KIT-FLU', 1), 'its own number');
        $this->assertFalse($this->store->number_taken('KIT-COLD', null));
    }

    public function test_deleting_a_kit_takes_its_items_and_leaves_its_kit_item(): void
    {
        $this->save_through_screen(null, self::post());
        $this->assertSame(1, $this->store->delete([1, 0]));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {item_kit_items}'));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {items} WHERE item_id = 3'));
    }

    public function test_the_list_totals_and_the_item_suggestions(): void
    {
        $this->save_through_screen(null, self::post());
        $rows = $this->store->with_totals($this->db->select('SELECT * FROM {item_kits}'), 2, 4);
        // wholesale 4.75 x 2 + 6.00 = 15.50; retail 20.00 + 13.00 + 7.99 = 40.99, less 10% (4.099, rounded 4.10) = 36.89
        $this->assertSame('15.5', $rows[0]['total_cost_price']->text());
        $this->assertSame('36.89', $rows[0]['total_unit_price']->text());

        $money = static fn (int $c): string => '₱' . \Radiance\Money::to_decimal($c, 2);
        $this->assertSame([['value' => 1, 'label' => 'Biogesic | ₱6.50']], $this->store->item_suggestions('bio', ['name', 'unit_price', ''], false, $money));
        // the kit-type item is not offered as a component, and is the only "Kit Item" choice
        $this->assertSame([], $this->store->item_suggestions('flu care', ['name', 'unit_price', ''], false, $money));
        $this->assertSame([['value' => 3, 'label' => 'Flu Care Kit']], $this->store->kit_item_suggestions('care'));
        $this->db->exec('UPDATE {items} SET deleted = 1 WHERE item_id = 1');
        $this->assertSame([], $this->store->item_suggestions('bio', ['name'], false, $money));
    }

    /**
     * The proof: kits saved through the kit form's rules and store (shop A) and written the way the shops' data has them
     * (shop B: Item_kit::save inserts the posted fields as typed, Item_kit_items::save the posted quantities and
     * sequences; MySQL keeps them in their columns) hold the same rows and ring the same sale to the centavo, for each
     * price option, print option and discount type.
     */
    public function test_a_kit_saved_here_rings_up_as_the_same_stored_kit(): void
    {
        [$stored, $stored_file] = rpos_catalogue_test_shop('kits_stored');
        $stored_store = new Item_kit_store($stored);
        try {
            $cases = [
                ['0', '0', '0', '10'], ['0', '1', '1', '12.5'], ['1', '0', '1', '5'],
                ['1', '2', '0', '3.25'], ['2', '1', '0', '0'], ['2', '2', '1', '1.5'], ['0', '2', '0', '33.33'],
            ];
            $id = null;
            foreach ($cases as $n => [$price_option, $print_option, $type, $discount]) {
                $post = self::post([
                    'item_kit_number' => 'KIT-' . $n, 'price_option' => $price_option, 'print_option' => $print_option, 'kit_discount_type' => $type, 'kit_discount' => $discount,
                    'item_kit_qty' => ['1' => '2', '4' => '1.5', '2' => '1'], 'item_kit_seq' => ['1' => '0', '4' => '1', '2' => '2'],
                ]);
                $id = $this->save_through_screen($id, $post);

                // shop B: Item_kits::save's own data, through the column conversion MySQL did
                $stored->exec('DELETE FROM {item_kits}');
                $kit = ['item_kit_id' => 1, 'name' => $post['name'], 'item_kit_number' => $post['item_kit_number'], 'item_id' => Schema::store('item_kits', 'item_id', $post['kit_item_id']),
                    'kit_discount' => Schema::store('item_kits', 'kit_discount', $post['kit_discount']), 'kit_discount_type' => Schema::store('item_kits', 'kit_discount_type', $post['kit_discount_type']),
                    'price_option' => Schema::store('item_kits', 'price_option', $post['price_option']), 'print_option' => Schema::store('item_kits', 'print_option', $post['print_option']), 'description' => $post['description']];
                $stored->insert('item_kits', $kit);
                foreach ($post['item_kit_qty'] as $item_id => $quantity) {
                    $stored->insert('item_kit_items', ['item_kit_id' => 1, 'item_id' => (int) $item_id, 'quantity' => Schema::store('item_kit_items', 'quantity', $quantity), 'kit_sequence' => Schema::store('item_kit_items', 'kit_sequence', $post['item_kit_seq'][$item_id])]);
                }

                foreach (['item_kits', 'item_kit_items'] as $table) {
                    $this->assertSame($stored->select('SELECT * FROM {' . $table . '} ORDER BY rowid'), $this->db->select('SELECT * FROM {' . $table . '} ORDER BY rowid'), "$table, case $n");
                }
                $here = rpos_catalogue_ring($this->db, [['KIT 1', '1'], ['1', '1']]);
                $there = rpos_catalogue_ring($stored, [['KIT 1', '1'], ['1', '1']]);
                $this->assertTrue($here['complete'], "case $n completes");
                $this->assertNotEmpty($here['lines']);
                $this->assertSame($there['display'], $here['display'], "the page, case $n");
                $this->assertSame($there['saved'], $here['saved'], "the saved sale, case $n");
                // and the list's totals agree too
                $this->assertEquals(
                    $stored_store->with_totals($stored->select('SELECT * FROM {item_kits}'), 2, 4),
                    $this->store->with_totals($this->db->select('SELECT * FROM {item_kits}'), 2, 4)
                );
            }
        } finally {
            rpos_catalogue_test_remove($stored_file);
        }
    }
}

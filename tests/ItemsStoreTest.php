<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/items on a real SQLite shop file built from migrations/0001_schema.sql (with the tests' shop_
 * prefix): saving an item writes its quantity rows and inventory rows as Items::save does, the inventory dialog's
 * arithmetic in thousandths, deleting, the notices, the attributes. And the list query (Items_list) on the same data.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/items/Item_rules.php';
require_once __DIR__ . '/../modules/items/Items_list.php';
require_once __DIR__ . '/../modules/items/Item_store.php';

if (!function_exists('rpos_items_test_shop')) {
    /**
     * A shop file with the shop's tables (prefixed shop_, as tests/bootstrap.php sets DB_PREFIX), two stock locations,
     * a manager (1) on both, a cashier (2) on the first only, two suppliers, one tax category
     * @return array{0: Db, 1: string}
     */
    function rpos_items_test_shop(string $group): array
    {
        $file = sys_get_temp_dir() . '/rpos-items-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($group, ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $sql = preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql'));
        $db->pdo()->exec($sql);
        rpos_test_live_tables($db);
        $person = static fn (string $first): array => ['first_name' => $first, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach (['Manager', 'Cashier', 'Unilab', 'Mercury'] as $first) {
            $db->insert('people', $person($first));
        }
        $db->insert('employees', ['username' => 'manager', 'password' => 'x', 'person_id' => 1]);
        $db->insert('employees', ['username' => 'cashier', 'password' => 'x', 'person_id' => 2]);
        $db->insert('suppliers', ['person_id' => 3, 'company_name' => 'UNILAB INC', 'agency_name' => '', 'category' => 0]);
        $db->insert('suppliers', ['person_id' => 4, 'company_name' => 'MERCURY', 'agency_name' => '', 'category' => 0]);
        $db->insert('stock_locations', ['location_name' => 'stock', 'deleted' => 0]);
        $db->insert('stock_locations', ['location_name' => 'branch', 'deleted' => 0]);
        $db->insert('tax_categories', ['tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        foreach (['items', 'sales'] as $sort => $module) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort + 1, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module . '_stock', 'module_id' => $module, 'location_id' => 1]);
            $db->insert('permissions', ['permission_id' => $module . '_branch', 'module_id' => $module, 'location_id' => 2]);
        }
        foreach ([[1, 'items'], [1, 'items_stock'], [1, 'items_branch'], [1, 'sales_stock'], [2, 'sales'], [2, 'sales_stock']] as [$id, $permission]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => $id, 'menu_group' => 'home']);
        }

        return [$db, $file];
    }
}

final class ItemsStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Item_store $store;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_items_test_shop('items_store');
        $this->store = new Item_store($this->db, 1);
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1', 'allow_duplicate_barcodes' => '0']);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function parsed(array $item = [], array $quantities = [1 => 10000, 2 => 0], array $taxes = []): array
    {
        return [
            'item' => $item + [
                'name' => 'Biogesic', 'description' => '', 'category' => 'MEDICINE', 'item_type' => 0, 'stock_type' => 0,
                'supplier_id' => 3, 'item_number' => '4800016644702', 'cost_price' => 475, 'unit_price' => 650,
                'reorder_level' => 1000, 'receiving_quantity' => 1000, 'allow_alt_description' => 0, 'is_serialized' => 0,
                'deleted' => 0, 'hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each', 'tax_category_id' => 1,
            ],
            'quantities' => $quantities,
            'taxes' => $taxes,
        ];
    }

    private function save(?int $id, array $parsed, ?array $attributes = [], bool $destination_tax = true): int
    {
        // the comment Items::save gives a new item's first rows (#199: never "Manual Edit of Quantity" again)
        return $this->store->save($id, $parsed, [1 => 'stock', 2 => 'branch'], $attributes, ['destination_tax' => $destination_tax, 'comment' => Stock_reasons::comment(Stock_reasons::NEW_ITEM), 'picture' => null, 'remove_picture' => false]);
    }

    public function test_a_new_item_gets_a_quantity_and_an_inventory_row_at_every_location(): void
    {
        $id = $this->save(null, $this->parsed());
        $item = $this->store->item($id);
        $this->assertSame(['Biogesic', 475, 650, $id], [$item['name'], $item['cost_price'], $item['unit_price'], $item['low_sell_item_id']], 'a new item sells from its own stock');
        $this->assertSame([1 => 10000, 2 => 0], $this->store->quantities($id));
        $rows = $this->db->select('SELECT trans_location, trans_inventory, trans_user, trans_comment FROM {inventory} WHERE trans_items = :id ORDER BY trans_location', ['id' => $id]);
        $this->assertSame([
            ['trans_location' => 1, 'trans_inventory' => 10000, 'trans_user' => 1, 'trans_comment' => 'New item'],
            ['trans_location' => 2, 'trans_inventory' => 0, 'trans_user' => 1, 'trans_comment' => 'New item'],
        ], $rows, 'even a 0 has its row: it is what puts the item on the list');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $this->db->value('SELECT trans_date FROM {inventory} LIMIT 1'));
        // C-026 notices: one per location, to the people with that location
        $notices = $this->db->select('SELECT n.notice_id, n.title, n.stock_location, n.category, (SELECT group_concat(person_id) FROM {notice_persons} p WHERE p.notice_id = n.notice_id) AS people FROM {notices} n ORDER BY n.notice_id');
        $this->assertSame(['ITEM BIOGESIC INVENTORY UPDATE', 1, 'UPDATE', '1,2'], [$notices[0]['title'], $notices[0]['stock_location'], $notices[0]['category'], $notices[0]['people']]);
        $this->assertSame([2, '1'], [$notices[1]['stock_location'], $notices[1]['people']]);
        // each with its place (#207): the item, which the board's button opens
        $this->assertSame([['items', $id], ['items', $id]], array_map(static fn (array $n): array => [$n['target_route'], $n['target_id']], $this->db->select('SELECT target_route, target_id FROM {notices} ORDER BY notice_id')));
    }

    public function test_editing_writes_only_the_moved_quantity_and_announces_a_new_price(): void
    {
        $id = $this->save(null, $this->parsed());
        $this->db->exec('DELETE FROM {notice_persons}');
        $this->db->exec('DELETE FROM {notices}');
        $this->save($id, $this->parsed(['unit_price' => 700], [1 => 12500, 2 => 0]));
        $this->assertSame([1 => 12500, 2 => 0], $this->store->quantities($id));
        $this->assertSame([10000, 2500], array_map('intval', array_column($this->db->select('SELECT trans_inventory FROM {inventory} WHERE trans_items = :id AND trans_location = 1 ORDER BY trans_id', ['id' => $id]), 'trans_inventory')));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {inventory} WHERE trans_items = :id AND trans_location = 2', ['id' => $id]), 'the unmoved location gets no new row');
        $titles = array_column($this->db->select('SELECT title, message FROM {notices} ORDER BY notice_id'), 'message', 'title');
        $this->assertSame($id . ' | <b>BIOGESIC</b> | Updated SRP from ₱6.50 to ₱7.00', $titles['ITEM BIOGESIC SRP UPDATE']);
        $this->assertSame(['items', $id], array_values($this->db->row("SELECT target_route, target_id FROM {notices} WHERE title = 'ITEM BIOGESIC SRP UPDATE'")));
        $this->assertStringContainsString('Current quantity [10.000] | Update quantity [2.5] | New total quantity [12.5] on [stock]', $titles['ITEM BIOGESIC INVENTORY UPDATE']);
        $this->assertSame($id, (int) $this->store->item($id)['low_sell_item_id']);
    }

    public function test_the_base_tax_system_replaces_the_items_taxes(): void
    {
        $id = $this->save(null, $this->parsed([], [1 => 0, 2 => 0], [['name' => 'VAT', 'percent' => 12000], ['name' => 'Local', 'percent' => 1500]]), [], false);
        $this->save($id, $this->parsed([], [1 => 0, 2 => 0], [['name' => 'VAT', 'percent' => 12000]]), [], false);
        $this->assertSame([['name' => 'VAT', 'percent' => 12000]], $this->db->select('SELECT name, percent FROM {items_taxes} WHERE item_id = :id', ['id' => $id]));
    }

    public function test_inventory_adjust_adds_a_row_and_moves_the_quantity_in_thousandths(): void
    {
        $id = $this->save(null, $this->parsed([], [1 => 1500, 2 => 0]));
        $this->assertSame(['old' => 1500, 'change' => -250, 'total' => 1250], $this->store->adjust($id, 1, '-0.25', 'expired', 'broken'));
        $this->assertSame(['old' => 1250, 'change' => 200, 'total' => 1450], $this->store->adjust($id, 1, '0.2', 'over'));
        $this->assertSame(['old' => 0, 'change' => 3000, 'total' => 3000], $this->store->adjust($id, 2, '3', 'transfer', 'from Lacson'));
        $this->assertSame([1 => 1450, 2 => 3000], $this->store->quantities($id));
        $this->assertSame([1500, -250, 200], array_map('intval', array_column($this->db->select('SELECT trans_inventory FROM {inventory} WHERE trans_items = :id AND trans_location = 1 ORDER BY trans_id', ['id' => $id]), 'trans_inventory')));
        $this->assertSame(1450, (int) $this->db->value('SELECT SUM(trans_inventory) FROM {inventory} WHERE trans_items = :id AND trans_location = 1', ['id' => $id]), 'the ledger adds up to the quantity');
        // #199: "<reason>: <remarks>", or the reason alone
        $this->assertSame(['Expired / damaged: broken', 'Over', 'Transfer / pull-out: from Lacson'], array_column($this->db->select("SELECT trans_comment FROM {inventory} WHERE trans_items = :id AND trans_comment <> 'New item' ORDER BY trans_id", ['id' => $id]), 'trans_comment'));
        $this->assertNull($this->store->adjust($id, 1, 'abc', 'lacking'), 'not a number: nothing written');
        // no reason, Other without what happened, a cut reason on an add, Over on a cut, the import's own: nothing written
        foreach ([['-1', '', ''], ['-1', 'broken', ''], ['-1', 'other', ' '], ['+1', 'lacking', ''], ['+1', 'staff', 'Ana'], ['-1', 'over', ''], ['-1', 'import', ''], ['-1', 'new_item', '']] as [$change, $reason, $note]) {
            $this->assertNull($this->store->adjust($id, 1, $change, $reason, $note), $change . ' ' . $reason);
        }
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM {inventory} WHERE trans_items = :id AND trans_location = 1', ['id' => $id]));
        $this->assertSame(1450, $this->store->quantities($id)[1]);
        $this->assertNotNull($this->store->adjust($id, 1, '-1', 'other', 'eaten by rats'));
        $this->assertNotNull($this->store->adjust($id, 1, '-0.2', 'count', 'Counted on the phone (Pixel 9)'), 'the phone count\'s own reason');
        $this->assertSame(['Count: Counted on the phone (Pixel 9)', 'Other: eaten by rats'], array_column($this->db->select('SELECT trans_comment FROM {inventory} WHERE trans_items = :id ORDER BY trans_id DESC LIMIT 2', ['id' => $id]), 'trans_comment'));
        $notice = $this->db->value("SELECT message FROM {notices} WHERE message LIKE '%broken%'");
        $this->assertSame($id . " | <b>BIOGESIC</b> | Current quantity [1.500] | Update quantity [-0.25] | New total quantity [1.25]\n\nComments: Expired / damaged: broken", $notice);
        // the Investigation still reads every one as a stock change by hand, none of them without a reason
        require_once __DIR__ . '/../modules/investigation/lib/Investigation_checks.php';
        $cuts = (new Investigation_checks($this->db, '2000-01-01 00:00:00', '2100-01-01 00:00:00'))->stock_adjustments();
        $comments = array_column($cuts['rows'], 'trans_comment');
        sort($comments);
        $this->assertSame(['Count: Counted on the phone (Pixel 9)', 'Expired / damaged: broken', 'Other: eaten by rats'], $comments);
        $this->assertSame([false], array_values(array_unique(array_column($cuts['rows'], 'no_reason'))));
    }

    /**
     * LR Pharmacy, 2026-10-24 ("cannot update quantity", #56): the shop's grants name people gone from people (old
     * orphans, carried over as they are). The adjust's notice skips them instead of failing the whole save.
     */
    public function test_an_adjust_still_saves_when_a_grant_names_a_person_who_is_gone(): void
    {
        $id = $this->save(null, $this->parsed([], [1 => 1000, 2 => 0]));
        $this->db->pdo()->exec('PRAGMA foreign_keys = OFF');
        $this->db->insert('grants', ['permission_id' => 'items_stock', 'person_id' => 77, 'menu_group' => '--']);
        $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
        $this->assertSame(['old' => 1000, 'change' => 5000, 'total' => 6000], $this->store->adjust($id, 1, '5', 'over', 'counted'));
        $this->assertSame(6000, $this->store->quantities($id)[1]);
        $notice = (int) $this->db->value("SELECT notice_id FROM {notices} WHERE message LIKE '%counted%'");
        $this->assertSame([1, 2], array_map('intval', array_column($this->db->select('SELECT person_id FROM {notice_persons} WHERE notice_id = :id ORDER BY person_id', ['id' => $notice]), 'person_id')), 'the people who are there get it');
    }

    public function test_an_adjust_at_a_location_without_a_quantity_row_creates_it(): void
    {
        $id = $this->save(null, $this->parsed([], [1 => 0, 2 => 0]));
        $this->db->exec('DELETE FROM {item_quantities} WHERE item_id = :id AND location_id = 2', ['id' => $id]);
        $this->store->adjust($id, 2, '4', 'over');
        $this->assertSame(4000, $this->store->quantities($id)[2]);
    }

    public function test_deleting_zeroes_quantities_and_puts_each_ledger_back_to_zero(): void
    {
        $a = $this->save(null, $this->parsed(['item_number' => 'A'], [1 => 5000, 2 => 2000]));
        $b = $this->save(null, $this->parsed(['item_number' => 'B'], [1 => -3000, 2 => 0]));
        $this->assertSame(2, $this->store->delete([$a, $b], 'Deleted'));
        foreach ([$a, $b] as $id) {
            $this->assertSame(1, (int) $this->store->item($id)['deleted']);
            $this->assertSame([1 => 0, 2 => 0], $this->store->quantities($id));
        }
        $sums = $this->db->select('SELECT trans_items, trans_location, SUM(trans_inventory) AS total FROM {inventory} GROUP BY trans_items, trans_location ORDER BY trans_items, trans_location');
        $this->assertSame([[$a, 1, 0], [$a, 2, 0], [$b, 1, 0], [$b, 2, 0]], array_map(static fn (array $r): array => [(int) $r['trans_items'], (int) $r['trans_location'], (int) $r['total']], $sums), 'every location is reset, a negative ledger too (not only the first location with positive stock)');
        $this->assertSame('Deleted', $this->db->value('SELECT trans_comment FROM {inventory} WHERE trans_inventory = -5000'));
    }

    public function test_a_failure_saves_nothing(): void
    {
        $before = (int) $this->db->value('SELECT COUNT(*) FROM {inventory}');
        try {
            // a supplier that does not exist: the foreign key refuses the item row
            $this->save(null, $this->parsed(['supplier_id' => 99]));
            $this->fail('the save should have failed');
        } catch (PDOException $e) {
        }
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {items}'));
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM {inventory}'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {notices}'));
    }

    public function test_barcodes_are_unique_unless_the_shop_allows_duplicates(): void
    {
        $id = $this->save(null, $this->parsed());
        $this->assertTrue($this->store->barcode_taken('4800016644702', null));
        $this->assertFalse($this->store->barcode_taken('4800016644702', $id), 'its own barcode');
        \Radiance\AppConfig::set_all(['allow_duplicate_barcodes' => '1']);
        $this->assertFalse($this->store->barcode_taken('4800016644702', null));
    }

    public function test_attributes_link_found_or_new_values(): void
    {
        $this->db->insert('attribute_definitions', ['definition_name' => 'Brand', 'definition_type' => 'TEXT', 'definition_flags' => 1]);
        $this->db->insert('attribute_definitions', ['definition_name' => 'Type', 'definition_type' => 'DROPDOWN', 'definition_flags' => 1]);
        $this->db->insert('attribute_definitions', ['definition_name' => 'Size', 'definition_type' => 'DECIMAL', 'definition_flags' => 1]);
        $branded = $this->db->insert('attribute_values', ['attribute_value' => 'Branded']);
        $this->db->insert('attribute_links', ['attribute_id' => $branded, 'definition_id' => 2]); // a dropdown choice (no item)
        $id = $this->save(null, $this->parsed(), [
            1 => ['type' => 'TEXT', 'value' => 'UNILAB', 'attribute_id' => null],
            2 => ['type' => 'DROPDOWN', 'value' => (string) $branded, 'attribute_id' => $branded],
            3 => ['type' => 'DECIMAL', 'value' => 500, 'attribute_id' => null],
        ]);
        $second = $this->save(null, $this->parsed(['item_number' => 'X']), [1 => ['type' => 'TEXT', 'value' => 'UNILAB', 'attribute_id' => null]]);
        $links = $this->db->select('SELECT l.item_id, l.definition_id, v.attribute_value, v.attribute_decimal FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id WHERE l.item_id IS NOT NULL ORDER BY l.item_id, l.definition_id');
        $this->assertSame([
            [$id, 1, 'UNILAB', null], [$id, 2, 'Branded', null], [$id, 3, null, 500], [$second, 1, 'UNILAB', null],
        ], array_map(static fn (array $r): array => [(int) $r['item_id'], (int) $r['definition_id'], $r['attribute_value'], $r['attribute_decimal']], $links));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM {attribute_values} WHERE attribute_value = 'UNILAB'"), 'the same text is one value');
        // attributes hidden (#155): the item form asks for none, and saving leaves the item's links as they are
        $this->save($id, $this->parsed(), null);
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_links} WHERE item_id = :id', ['id' => $id]));
        // saving again with no attributes removes the item's links (not the dropdown's choices)
        $this->save($id, $this->parsed());
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_links} WHERE item_id = :id', ['id' => $id]));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_links} WHERE item_id IS NULL'));
    }

    public function test_bulk_update_sets_the_same_fields_on_every_item(): void
    {
        $a = $this->save(null, $this->parsed(['item_number' => 'A']), [], false);
        $b = $this->save(null, $this->parsed(['item_number' => 'B', 'name' => 'Neozep']), [], false);
        $this->db->insert('items_taxes', ['item_id' => $a, 'name' => 'OLD', 'percent' => 5000]);
        $this->assertSame(2, $this->store->bulk_update([$a, $b], ['unit_price' => 999, 'category' => 'PAIN'], [['name' => 'VAT', 'percent' => 12000]]));
        foreach ([$a, $b] as $id) {
            $item = $this->store->item($id);
            $this->assertSame([999, 'PAIN', 475], [$item['unit_price'], $item['category'], $item['cost_price']]);
            $this->assertSame([['name' => 'VAT', 'percent' => 12000]], $this->db->select('SELECT name, percent FROM {items_taxes} WHERE item_id = :id', ['id' => $id]));
        }
        $this->assertSame(['Biogesic', 'Neozep'], [$this->store->item($a)['name'], $this->store->item($b)['name']], 'what was not typed stays');
        $this->store->bulk_update([$a], ['reorder_level' => 5000], null);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {items_taxes} WHERE item_id = :id', ['id' => $a]), 'taxes left alone');
    }

    public function test_import_writes_new_and_updated_items_with_their_stock_moves(): void
    {
        $this->db->insert('attribute_definitions', ['definition_name' => 'Brand', 'definition_type' => 'TEXT', 'definition_flags' => 1]);
        $old = $this->save(null, $this->parsed(['item_number' => '4800'], [1 => 10000, 2 => 0]));
        $rows = [
            ['item_id' => null, 'item' => ['name' => 'Neozep', 'category' => 'COLDS', 'cost_price' => 500, 'unit_price' => 700, 'description' => '', 'allow_alt_description' => 0, 'is_serialized' => 0, 'item_number' => '4802'], 'taxes' => [], 'quantities' => [1 => 7000, 2 => 0], 'attributes' => [1 => ['type' => 'TEXT', 'value' => 'UNILAB', 'attribute_id' => null]]],
            ['item_id' => $old, 'item' => ['unit_price' => 800], 'taxes' => [], 'quantities' => [1 => 4000, 2 => null], 'attributes' => []],
        ];
        $this->assertSame(2, $this->store->import($rows, 'Quantity Imported from CSV'));
        $new = (int) $this->db->value("SELECT item_id FROM {items} WHERE name = 'Neozep'");
        $this->assertSame([1 => 7000, 2 => 0], $this->store->quantities($new));
        $this->assertSame([7000, 0], array_map('intval', array_column($this->db->select('SELECT trans_inventory FROM {inventory} WHERE trans_items = :id ORDER BY trans_location', ['id' => $new]), 'trans_inventory')), 'a new item: a row at every location, so it is listed');
        $this->assertSame(800, $this->store->item($old)['unit_price']);
        $this->assertSame(4000, $this->store->quantities($old)[1]);
        $this->assertSame(4000, (int) $this->db->value('SELECT SUM(trans_inventory) FROM {inventory} WHERE trans_items = :id AND trans_location = 1', ['id' => $old]), 'the update writes the difference (-6), so the ledger still adds up');
        $this->assertSame('Import: Quantity Imported from CSV', $this->db->value('SELECT trans_comment FROM {inventory} WHERE trans_items = :id ORDER BY trans_id DESC LIMIT 1', ['id' => $old]), 'the reason Import (#199)');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {inventory} WHERE trans_items = :id AND trans_location = 2', ['id' => $old]), 'a blank location is left alone');
        $this->assertSame('UNILAB', $this->db->value('SELECT v.attribute_value FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id WHERE l.item_id = :id', ['id' => $new]));
    }

    // ------------------------------------------------------------------ the list query on the same data

    private function listed(array $get, array $extra_rows = []): array
    {
        $filters = Items_list::filters($get, [1, 2], 1, date('Y-m-d'));
        $query = new Table_query(Items_list::spec($filters, array_map('intval', array_column($this->db->select("SELECT definition_id FROM {attribute_definitions} WHERE definition_flags & 1 AND definition_type != 'GROUP'"), 'definition_id'))));
        $state = $query->state($get, 25);
        [$count_sql, $count_params] = $query->count_sql($state);
        $total = (int) $this->db->value($count_sql, $count_params);
        [$sql, $params] = $query->rows_sql(Table_query::clamp($state, $total));

        return ['total' => $total, 'names' => array_column($this->db->select($sql, $params), 'name')];
    }

    public function test_the_list_shows_every_item_at_the_location(): void
    {
        $a = $this->save(null, $this->parsed(['name' => 'ALAXAN', 'item_number' => null, 'category' => 'PAIN'], [1 => 0, 2 => 4000]));
        $this->save(null, $this->parsed(['name' => 'BIOGESIC', 'item_number' => '480', 'supplier_id' => 4, 'description' => 'paracetamol'], [1 => 12000, 2 => 0]));
        $c = $this->save(null, $this->parsed(['name' => 'CETIRIZINE 10MG_TAB', 'item_number' => '481', 'is_serialized' => 1], [1 => -1000, 2 => 0]));
        $this->save(null, $this->parsed(['name' => 'TEMP ITEM', 'item_number' => '482', 'item_type' => 3], [1 => 0, 2 => 0]));
        $this->db->exec("UPDATE {inventory} SET trans_date = '2020-01-01 10:00:00' WHERE trans_items = :id", ['id' => $c]);
        $this->store->delete([$a], 'Deleted');
        $this->db->insert('items', ['name' => 'NEVER MOVED', 'category' => 'X', 'description' => '', 'cost_price' => 0, 'unit_price' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);

        // every item, moved or not: no date range any more (owner, 2026-11-08, on the old date picker: "pede na ba to
        // tangalin???"); a date sent is not read
        // (NEVER MOVED, put in without a stock row, isn't at the location at all)
        $this->assertSame(['total' => 2, 'names' => ['BIOGESIC', 'CETIRIZINE 10MG_TAB']], $this->listed([]), 'not deleted, not temporary');
        $this->assertSame(2, $this->listed(['start_date' => '2021-01-01', 'end_date' => '2021-01-02'])['total'], 'a date sent changes nothing');
        $this->assertSame(['total' => 1, 'names' => ['ALAXAN']], $this->listed(['status' => 'archived']), 'Archived: the deleted one (owner, 2026-11-08)');
        $this->assertSame(3, $this->listed(['status' => 'all'])['total'], 'All: both');
        $this->assertSame(['total' => 1, 'names' => ['TEMP ITEM']], $this->listed(['filters' => ['temporary']]));
        $this->assertSame(['total' => 1, 'names' => ['CETIRIZINE 10MG_TAB']], $this->listed(['filters' => ['low_inventory']]), 'out of stock: quantity at or below 0');
        $this->assertSame(['total' => 1, 'names' => ['CETIRIZINE 10MG_TAB']], $this->listed(['filters' => ['is_serialized']]));
        $this->assertSame(['total' => 1, 'names' => ['CETIRIZINE 10MG_TAB']], $this->listed(['filters' => ['no_description']]));
        $this->assertSame(['total' => 1, 'names' => ['ALAXAN']], $this->listed(['status' => 'archived', 'filters' => ['empty_upc']]), 'Archived with another filter');
        $this->assertSame(['total' => 1, 'names' => ['BIOGESIC']], $this->listed(['search' => 'mercury']), 'the supplier company is searched');
        $this->assertSame(['total' => 1, 'names' => ['CETIRIZINE 10MG_TAB']], $this->listed(['search' => 'g_t']), '_ is a letter, not a wildcard');
        $this->assertSame(['total' => 2, 'names' => ['BIOGESIC', 'CETIRIZINE 10MG_TAB']], $this->listed(['search' => '48']), 'the barcode is searched');
        $this->assertSame(['total' => 0, 'names' => []], $this->listed(['search' => 'paracetamol']), 'the description is not searched');
        $this->assertSame(['CETIRIZINE 10MG_TAB', 'BIOGESIC'], $this->listed(['sort' => 'name', 'order' => 'desc'])['names']);
        $this->assertSame(['CETIRIZINE 10MG_TAB', 'BIOGESIC'], $this->listed(['sort' => 'quantity'])['names'], 'quantities sort as numbers (-1 before 12)');
        $this->assertSame(['total' => 2, 'names' => ['BIOGESIC', 'CETIRIZINE 10MG_TAB']], $this->listed(['stock_location' => '2']), 'the other location');
        $this->assertSame(['total' => 2, 'names' => ['BIOGESIC', 'CETIRIZINE 10MG_TAB']], $this->listed(['stock_location' => '9']), 'a location not granted falls back to the default');
    }

    public function test_search_attributes_looks_in_the_attribute_values_only(): void
    {
        $this->db->insert('attribute_definitions', ['definition_name' => 'Brand', 'definition_type' => 'TEXT', 'definition_flags' => 1]);
        $this->save(null, $this->parsed(['name' => 'BIOGESIC', 'item_number' => '1', 'supplier_id' => null]), [1 => ['type' => 'TEXT', 'value' => 'UNILAB', 'attribute_id' => null]]);
        $this->save(null, $this->parsed(['name' => 'UNILAB SAMPLE', 'item_number' => '2', 'supplier_id' => null]));
        $this->assertSame(['BIOGESIC'], $this->listed(['search' => 'unilab', 'filters' => ['search_custom']])['names']);
        $this->assertSame(['UNILAB SAMPLE'], $this->listed(['search' => 'unilab'])['names']);
    }

    public function test_request_filters_are_checked(): void
    {
        $f = Items_list::filters(['start_date' => '2026-02-30', 'end_date' => "2026-10-21' OR 1=1", 'stock_location' => '2', 'filters' => ['low_inventory', 'evil', ['x']]], [1, 2], 1, '2026-10-21');
        $this->assertSame('2010-01-01', $f['start_date']);
        $this->assertSame('2026-10-21', $f['end_date']);
        $this->assertSame(2, $f['location_id']);
        $this->assertSame(['empty_upc' => false, 'low_inventory' => true, 'is_serialized' => false, 'no_description' => false, 'search_custom' => false, 'temporary' => false], $f['flags']);
    }

    public function test_date_ranges(): void
    {
        $r = Items_list::date_ranges(new DateTimeImmutable('2026-10-21'), 1);
        $this->assertSame(['2026-10-21', '2026-10-21'], $r['datepicker_today']);
        $this->assertSame(['2026-10-15', '2026-10-21'], $r['datepicker_last_7']);
        $this->assertSame(['2026-09-01', '2026-09-30'], $r['datepicker_last_month']);
        $this->assertSame(['2025-10-01', '2025-10-21'], $r['datepicker_same_month_to_same_day_last_year']);
        $this->assertSame(['2010-01-01', '2026-10-21'], $r['datepicker_all_time']);
        $this->assertSame(['2026-01-01', '2027-09-30'], $r['datepicker_this_year'], 'to the end of this month next year');
        $this->assertSame(['2025-01-01', '2025-12-31'], $r['datepicker_last_year']);
        $this->assertCount(14, $r);
    }

    public function test_the_stock_cards_pages_are_its_moves_in_order(): void
    {
        // #119: 23 moves of one item at location 1 (some in the same second), 2 at location 2
        $id = (int) $this->db->insert('items', ['name' => 'PAGED', 'category' => 'MED', 'description' => '', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        for ($i = 0; $i < 25; $i++) {
            $this->db->insert('inventory', ['trans_items' => $id, 'trans_user' => 1, 'trans_date' => '2026-10-' . sprintf('%02d', 1 + intdiv($i, 3)) . ' 10:00:00',
                'trans_comment' => 'move ' . $i, 'trans_location' => $i % 12 === 11 ? 2 : 1, 'trans_inventory' => 1000 * ($i + 1)]);
        }
        $all = $this->store->moves($id, 1);
        $this->assertCount(23, $all);
        $this->assertSame(23, $this->store->moves_count($id, 1));
        $this->assertSame('move 24', $all[0]['trans_comment'], 'newest first');
        foreach ([1, 4, 10, 25, 100] as $limit) {
            $pages = [];
            for ($offset = 0; $offset < 23; $offset += $limit) {
                $pages = array_merge($pages, $this->store->moves($id, 1, $limit, $offset));
            }
            $this->assertSame($all, $pages, "pages of $limit: the same moves in the same order");
        }
        $this->assertSame([], $this->store->moves($id, 1, 10, 30));
    }
}

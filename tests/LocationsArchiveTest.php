<?php
use PHPUnit\Framework\TestCase;
use Radiance\Grants;
use Radiance\Lang;
use RposConfig\ReservedName;
use RposConfig\Store;

/*
 * Stock locations are archived, never deleted, and restored by Radiance support (#123; owner, 2026-10-26: "branch
 * archive only not deleted. contact radiance support to return."): modules/config/lib/Store.php's archive and restore,
 * the save that no longer removes a location's grants, the lists that pick a location to do something (they never
 * offer an archived one), the reading ones that do, named "(archived)", the employee form, and the module grants.
 * The 403 of a restore by anyone but "super" is tests/LocationsArchiveHttpTest.php.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/receivings/Receivings_store.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/items/Items_list.php';
require_once __DIR__ . '/../modules/reports/Report_page.php';
require_once __DIR__ . '/../modules/reports/Report_dashboard.php';

final class LocationsArchiveTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('locations_archive');
        Lang::use('en-US');
        foreach (['rpos_reports', 'rpos_config', 'reports'] as $file) {
            Lang::load($file);
        }
        $this->db->insert('modules', ['name_lang_key' => 'module_receivings', 'desc_lang_key' => 'module_receivings_desc', 'sort' => 60, 'module_id' => 'receivings']);
        $this->db->insert('permissions', ['permission_id' => 'receivings', 'module_id' => 'receivings']);
        $this->db->insert('grants', ['permission_id' => 'receivings', 'person_id' => 2, 'menu_group' => 'home']);
        $this->db->insert('items', ['item_id' => 1, 'name' => 'GAUZE', 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 1000,
            'reorder_level' => 0, 'deleted' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        // two more branches: the admin (2) and super (1) hold them, as everyone who holds the module
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Branch 2'], ['id' => null, 'name' => 'Branch 3']]);
        // Lea (20) works only at Branch 3: she holds the Items module only through its items permission
        $this->db->insert('people', ['person_id' => 20, 'first_name' => 'Lea', 'last_name' => 'Branch', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'lea20', 'password' => '-', 'person_id' => 20, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        foreach (['items_Branch_3', 'sales_Branch_3'] as $permission) {
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 20, 'menu_group' => '--']);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function grants_of(string $permission): array
    {
        return array_map('intval', array_column($this->db->select('SELECT person_id FROM {grants} WHERE permission_id = :p ORDER BY person_id', ['p' => $permission]), 'person_id'));
    }

    private function activity(string $action): array
    {
        return $this->db->select('SELECT summary, what_id AS row_id FROM {rpos_activity} WHERE action = :a ORDER BY activity_id', ['a' => $action]);
    }

    public function test_archiving_keeps_the_branch_its_permissions_and_grants(): void
    {
        $this->assertSame([1, 2, 3, 4, 20], $this->grants_of('sales_Branch_3'));
        $this->assertSame('Branch 3', Store::archive_location($this->db, 3));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {stock_locations} WHERE location_id = 3'), 'OSPOS\'s own soft delete: a copy back to OSPOS still works');
        $this->assertSame([1, 2, 3, 4, 20], $this->grants_of('sales_Branch_3'), 'who held it keeps holding it, for its reports');
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM {permissions} WHERE location_id = 3"));
        $this->assertSame([1 => 'stock', 2 => 'Branch 2'], Store::locations($this->db));
        $this->assertSame([3 => 'Branch 3'], Store::archived_locations($this->db));
        $this->assertSame([['summary' => 'Branch 3', 'row_id' => '3']], array_map(static fn (array $r): array => ['summary' => (string) $r['summary'], 'row_id' => (string) $r['row_id']], $this->activity('settings.location_archived')));
        // a location left out of a save is archived the same way (OSPOS deleted its grants)
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock']]);
        $this->assertSame([1, 2, 3, 4], $this->grants_of('sales_Branch_2'));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {stock_locations} WHERE location_id = 2'));
        $this->assertCount(2, $this->activity('settings.location_archived'));
        // the last one is never archived; an archived one is not archived again
        foreach ([[1, 'last'], [3, 'not_active']] as [$id, $why]) {
            try {
                Store::archive_location($this->db, $id);
                $this->fail('archived ' . $id);
            } catch (DomainException $e) {
                $this->assertSame($why, $e->getMessage());
            }
        }
        // its name stays its own: a new location by that name is refused, with the way back said
        try {
            Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Branch 3']]);
            $this->fail('a second Branch 3');
        } catch (ReservedName $e) {
            $this->assertTrue($e->archived);
            $this->assertSame('An archived branch has this name. Contact Radiance support to restore it, or choose another name.', Lang::line($e->message_key()));
        }
    }

    public function test_restoring_brings_it_back_and_makes_up_what_an_old_archive_lost(): void
    {
        Store::archive_location($this->db, 3);
        $this->assertSame('Branch 3', Store::restore_location($this->db, 3));
        $this->assertSame([1 => 'stock', 2 => 'Branch 2', 3 => 'Branch 3'], Store::locations($this->db));
        $this->assertSame([1, 2, 3, 4, 20], $this->grants_of('sales_Branch_3'), 'the same people as before');
        $this->assertCount(1, $this->activity('settings.location_restored'));
        // a location deleted before #123 lost its permissions (OSPOS's delete): they are made again, granted to no one;
        // an item added since gets its 0 there
        $this->db->insert('stock_locations', ['location_id' => 9, 'location_name' => 'Old shop', 'deleted' => 1]);
        $this->db->insert('items', ['item_id' => 2, 'name' => 'COTTON', 'category' => 'MED', 'description' => '', 'cost_price' => 10, 'unit_price' => 25,
            'reorder_level' => 0, 'deleted' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        Store::restore_location($this->db, 9);
        $this->assertSame(['items_Old_shop', 'receivings_Old_shop', 'sales_Old_shop'], array_column($this->db->select('SELECT permission_id FROM {permissions} WHERE location_id = 9 ORDER BY permission_id'), 'permission_id'));
        $this->assertSame([], $this->grants_of('sales_Old_shop'));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {item_quantities} WHERE location_id = 9'));
        // a name taken meanwhile by another location: refused, nothing changed
        $this->db->insert('stock_locations', ['location_id' => 10, 'location_name' => 'Branch 2', 'deleted' => 1]);
        try {
            Store::restore_location($this->db, 10);
            $this->fail('two Branch 2');
        } catch (ReservedName $e) {
            $this->assertSame('Branch 2', $e->name);
        }
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {stock_locations} WHERE location_id = 10'));
        $this->expectException(DomainException::class);
        Store::restore_location($this->db, 1);
    }

    public function test_operations_never_offer_an_archived_branch_and_reading_does_named_so(): void
    {
        $this->assertSame([2, 3], array_keys((new Receivings_store($this->db))->locations(2)), 'the admin receives at both new branches');
        $this->assertTrue(Grants::has_module($this->db, 20, 'items'));
        $this->assertContains(20, (new Receivings_store($this->db))->people_at(-1));
        Store::archive_location($this->db, 3);
        // the lists a person picks a location from to do something
        $this->assertSame([2 => 'Branch 2'], (new Receivings_store($this->db))->locations(2), 'receivings (and orders: the same list)');
        $this->assertSame([1 => 'stock', 2 => 'Branch 2'], (new Notice_store($this->db))->allowed_locations(2), 'items: quantities, notices');
        $this->assertSame([1 => 'stock', 2 => 'Branch 2'], (new Chat_store($this->db))->locations(2), 'the branch channels');
        $this->assertNotContains(20, (new Receivings_store($this->db))->people_at(-1), 'an archived branch\'s people are not its staff');
        // the controllers' own lists (the register's, Items', the labels', Settings' and the orders'): each reads deleted = 0
        foreach ([[Sales::class, 'locations', __DIR__ . '/../modules/sales/Sales.php'], [Items::class, 'locations', __DIR__ . '/../modules/items/Items.php'],
            [Barcodes::class, 'item_location', __DIR__ . '/../modules/barcodes/Barcodes.php'], [Orders::class, 'all_locations', __DIR__ . '/../modules/orders/Orders.php']] as [$class, $method, $path]) {
            $source = (string) file_get_contents($path);
            $at = strpos($source, 'function ' . $method . '(');
            $this->assertNotFalse($at, $class . '::' . $method);
            $this->assertMatchesRegularExpression('/deleted = 0/', substr($source, $at, 900), $class . '::' . $method . ' filters the archived out');
        }
        $this->assertStringContainsString('deleted = 0', substr((string) file_get_contents(__DIR__ . '/../modules/config/lib/Store.php'), (int) strpos((string) file_get_contents(__DIR__ . '/../modules/config/lib/Store.php'), 'function locations('), 400), 'Settings, the setup, the BIR machines');
        // its permission opens nothing: Lea held Items only through Branch 3
        $this->assertFalse(Grants::has_module($this->db, 20, 'items'));
        // the employee form does not offer it; a save keeps it for whoever held it
        $store = new Employee_store($this->db);
        $this->assertArrayNotHasKey('sales_Branch_3', $store->offered_permissions());
        $this->assertArrayHasKey('sales_Branch_3', $store->permissions());
        $target = $store->grants(2);
        $this->assertArrayHasKey('sales_Branch_3', $target);
        $tree = Employee_rules::tree($store->modules(), array_map(static fn (string $p, string $m): array => ['permission_id' => $p, 'module_id' => $m], array_keys($store->offered_permissions()), $store->offered_permissions()),
            $target, $store->grants(1), true, static fn (string $p): string => $p, static fn (string $p): ?string => null);
        $posted = ['grants' => [], 'menu_group' => []];
        foreach ($tree as $module) {
            if ($module['granted']) {
                $posted['grants'][] = $module['module_id'];
                $posted['menu_group'][$module['module_id']] = $module['menu_group'] ?? 'home';
            }
            foreach ($module['subs'] as $sub) {
                if ($sub['granted']) {
                    $posted['grants'][] = $sub['permission_id'];
                }
            }
        }
        $this->assertNotContains('sales_Branch_3', $posted['grants'], 'not on the form');
        $saved = Employee_rules::parse_grants($posted, $tree, $target, $store->permissions());
        $this->assertArrayHasKey('sales_Branch_3', $saved['grants'], 'kept by the save');
        // reading: the reports and BIR forms list it, named so
        $this->assertSame([1 => 'stock', 2 => 'Branch 2', 3 => 'Branch 3 (archived)'], Report_page::person_locations($this->db, 2, 'sales'));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use RposConfig\ReservedName;
use RposConfig\Rules;
use RposConfig\Store;

/*
 * Settings writes on a real shop schema (migrations/0001_ospos_schema.sql, in a temporary SQLite file): app_config rows,
 * the office icon, the category dropdown, stock locations with the permissions / grants / quantities OSPOS gives them,
 * reward packages and tables. The test bootstrap names tables ospos_<name>, so the schema is loaded with that prefix.
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';

final class ConfigStoreTest extends TestCase
{
    private string $file;
    private Db $db;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'config', 'rpos_config'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-configtest-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('configtest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $this->db->pdo()->exec(self::schema(DB_PREFIX));
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO ospos_app_config (key, value) VALUES ('company', 'PGT Pharmacy'), ('company_logo', 'company_logo.png'), ('application_status', '1')");
        foreach (['items', 'sales', 'receivings', 'config', 'office', 'home'] as $i => $module) {
            $pdo->exec("INSERT INTO ospos_modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_$module', 'module_{$module}_desc', " . ($module === 'office' ? 999 : 10 * $i) . ", '$module')");
            $pdo->exec("INSERT INTO ospos_permissions (permission_id, module_id) VALUES ('$module', '$module')");
        }
        $pdo->exec("INSERT INTO ospos_permissions (permission_id, module_id) VALUES ('sales_delete', 'sales')");
        foreach ([1 => 'super', 2 => 'admin', 3 => 'cashier', 4 => 'gone'] as $id => $user) {
            $pdo->exec("INSERT INTO ospos_people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ($id, '$user', '', '', '', '', '', '', '', '', '', '')");
            $pdo->exec("INSERT INTO ospos_employees (username, password, person_id, deleted) VALUES ('$user', 'x', $id, " . ($id === 4 ? 1 : 0) . ')');
        }
        // super and admin hold every module (admin's on the office menu); the cashier only sales; "gone" is deleted
        foreach ([[1, 'items', 'home'], [1, 'sales', 'home'], [1, 'receivings', 'home'], [2, 'items', 'office'], [2, 'sales', 'office'], [2, 'receivings', 'both'], [3, 'sales', 'home'], [4, 'items', 'home']] as [$person, $module, $menu]) {
            $pdo->exec("INSERT INTO ospos_grants (permission_id, person_id, menu_group) VALUES ('$module', $person, '$menu')");
        }
        // location 1 "stock" as a copied shop has it: its three permissions, granted with OSPOS's "--" menu group
        $pdo->exec("INSERT INTO ospos_stock_locations (location_id, location_name, deleted) VALUES (1, 'stock', 0)");
        foreach (['items', 'sales', 'receivings'] as $module) {
            $pdo->exec("INSERT INTO ospos_permissions (permission_id, module_id, location_id) VALUES ('{$module}_stock', '$module', 1)");
            $pdo->exec("INSERT INTO ospos_grants (permission_id, person_id, menu_group) VALUES ('{$module}_stock', 1, '--')");
        }
        $pdo->exec("INSERT INTO ospos_grants (permission_id, person_id, menu_group) VALUES ('sales_stock', 3, '--')");
        foreach ([['Biogesic', 0], ['Neozep', 0], ['Old item', 1]] as $i => [$name, $deleted]) {
            $pdo->exec("INSERT INTO ospos_items (name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, deleted) VALUES ('$name', 'Meds', '', 100, 150, 0, 0, $deleted)");
            $pdo->exec('INSERT INTO ospos_item_quantities (item_id, location_id, quantity) VALUES (' . ($i + 1) . ', 1, 5000)');
        }
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    /** migrations/0001_ospos_schema.sql with every table named <prefix><table> */
    private static function schema(string $prefix): string
    {
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql');
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $tables[] = 'rpos_migrations';
        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return preg_replace_callback('/"(' . implode('|', array_map('preg_quote', $tables)) . ')"/', static fn (array $m): string => '"' . $prefix . $m[1] . '"', $sql);
    }

    private function config(string $key): mixed
    {
        return $this->db->value('SELECT value FROM {app_config} WHERE key = :k', ['k' => $key]);
    }

    public function test_app_config_rows_are_updated_or_added_as_text(): void
    {
        Store::save_config($this->db, ['company' => 'PGT Pharmacy & Co.', 'date_or_time_format' => '', 'lines_per_page' => '25', 'nothing' => null]);
        $this->assertSame('PGT Pharmacy & Co.', $this->config('company'));
        $this->assertSame('', $this->config('date_or_time_format'), 'an unticked box is saved as an empty value, never NULL (C-056)');
        $this->assertSame('', $this->config('nothing'));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM {app_config} WHERE key = 'company'"));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {app_config} WHERE value IS NULL'));
    }

    public function test_saving_information_without_a_logo_keeps_the_logo(): void
    {
        $values = Rules::info(['company' => 'PGT', 'address' => 'Bago City', 'phone' => '0966 763 8737', 'return_policy' => 'none', 'email' => '', 'website' => '', 'fax' => ''])['values'];
        Store::save_config($this->db, $values);
        $this->assertSame('company_logo.png', $this->config('company_logo'), 'C-058: RadOSPOS cleared it here');
        $this->assertSame('PGT', $this->config('company'));
    }

    public function test_a_save_by_someone_else_keeps_the_shop_switched_on(): void
    {
        $result = Rules::general(['application_status' => '', 'application_notice' => '', 'lines_per_page' => '30'], false);
        Store::save_config($this->db, $result['values']);
        $this->assertSame('1', $this->config('application_status'), 'C-052');
        $this->assertSame('30', $this->config('lines_per_page'));
        $this->assertNull($this->config('application_notice'), 'not written at all');
    }

    public function test_the_office_icon_and_the_category_dropdown(): void
    {
        Store::set_office_group($this->db, false);
        $this->assertFalse(Store::office_group_shown($this->db));
        $this->assertSame(0, (int) $this->db->value("SELECT sort FROM {modules} WHERE module_id = 'office'"));
        Store::set_office_group($this->db, true);
        $this->assertSame(999, (int) $this->db->value("SELECT sort FROM {modules} WHERE module_id = 'office'"));

        Store::set_category_dropdown($this->db, true);
        $this->assertSame(['definition_name' => 'ospos_category', 'definition_type' => 'DROPDOWN', 'deleted' => 0], $this->db->row('SELECT definition_name, definition_type, deleted FROM {attribute_definitions} WHERE definition_id = -1'));
        Store::set_category_dropdown($this->db, false);
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {attribute_definitions} WHERE definition_id = -1'));
        Store::set_category_dropdown($this->db, true);
        $this->assertSame(0, (int) $this->db->value('SELECT deleted FROM {attribute_definitions} WHERE definition_id = -1'), 'brought back, not added twice');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_definitions}'));
    }

    public function test_adding_a_location_creates_its_permissions_grants_and_quantities(): void
    {
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Main Branch']]);
        $id = (int) $this->db->value("SELECT location_id FROM {stock_locations} WHERE location_name = 'Main Branch'");
        $this->assertGreaterThan(1, $id);
        $this->assertSame(
            [['permission_id' => 'items_Main_Branch', 'module_id' => 'items'], ['permission_id' => 'receivings_Main_Branch', 'module_id' => 'receivings'], ['permission_id' => 'sales_Main_Branch', 'module_id' => 'sales']],
            $this->db->select('SELECT permission_id, module_id FROM {permissions} WHERE location_id = :id ORDER BY permission_id', ['id' => $id])
        );
        // granted to each employee who holds the module, with the menu group of that module grant; never to the
        // deleted employee, and the cashier (sales only) gets no items / receivings access through it
        $this->assertSame(
            [
                ['permission_id' => 'items_Main_Branch', 'person_id' => 1, 'menu_group' => 'home'],
                ['permission_id' => 'items_Main_Branch', 'person_id' => 2, 'menu_group' => 'office'],
                ['permission_id' => 'receivings_Main_Branch', 'person_id' => 1, 'menu_group' => 'home'],
                ['permission_id' => 'receivings_Main_Branch', 'person_id' => 2, 'menu_group' => 'both'],
                ['permission_id' => 'sales_Main_Branch', 'person_id' => 1, 'menu_group' => 'home'],
                ['permission_id' => 'sales_Main_Branch', 'person_id' => 2, 'menu_group' => 'office'],
                ['permission_id' => 'sales_Main_Branch', 'person_id' => 3, 'menu_group' => 'home'],
            ],
            $this->db->select("SELECT permission_id, person_id, menu_group FROM {grants} WHERE permission_id LIKE '%Main_Branch' ORDER BY permission_id, person_id")
        );
        // a 0 quantity for every item that is not deleted
        $this->assertSame([[1, 0], [2, 0]], array_map(fn ($r) => [(int) $r['item_id'], (int) $r['quantity']], $this->db->select('SELECT item_id, quantity FROM {item_quantities} WHERE location_id = :id ORDER BY item_id', ['id' => $id])));
        $this->assertSame([1 => 'stock', $id => 'Main Branch'], Store::locations($this->db));
    }

    public function test_renaming_a_location_keeps_who_may_use_it(): void
    {
        Store::save_locations($this->db, [['id' => 1, 'name' => 'Bodega Uno']]);
        $this->assertSame('Bodega Uno', $this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = 1'));
        $this->assertSame(['items_Bodega_Uno', 'receivings_Bodega_Uno', 'sales_Bodega_Uno'], array_column($this->db->select('SELECT permission_id FROM {permissions} WHERE location_id = 1 ORDER BY permission_id'), 'permission_id'));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM {permissions} WHERE permission_id LIKE '%_stock'"));
        $this->assertSame(
            [['items_Bodega_Uno', 1, '--'], ['receivings_Bodega_Uno', 1, '--'], ['sales_Bodega_Uno', 1, '--'], ['sales_Bodega_Uno', 3, '--']],
            array_map(fn ($r) => [$r['permission_id'], (int) $r['person_id'], $r['menu_group']], $this->db->select("SELECT permission_id, person_id, menu_group FROM {grants} WHERE permission_id LIKE '%Bodega_Uno' ORDER BY permission_id, person_id")),
            'the same people, the same menu group (OSPOS re-granted the renamed location to every employee)'
        );
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM {item_quantities} WHERE location_id = 1'), 'stock stays where it is');
    }

    public function test_removing_a_location_archives_it_and_keeps_its_permissions(): void
    {
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Annex']]);
        $annex = (int) $this->db->value("SELECT location_id FROM {stock_locations} WHERE location_name = 'Annex'");
        $grants = (int) $this->db->value("SELECT COUNT(*) FROM {grants} WHERE permission_id LIKE '%Annex'");
        $this->assertGreaterThan(0, $grants);
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock']]);
        // archived (#123; owner, 2026-10-26: "branch archive only not deleted"): OSPOS's soft delete, nothing removed
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {stock_locations} WHERE location_id = :id', ['id' => $annex]));
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM {permissions} WHERE location_id = :id', ['id' => $annex]));
        $this->assertSame($grants, (int) $this->db->value("SELECT COUNT(*) FROM {grants} WHERE permission_id LIKE '%Annex'"), 'who held it keeps holding it, for its reports');
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {item_quantities} WHERE location_id = :id', ['id' => $annex]), 'its quantities stay (history)');

        // the same name again: refused, the archived one is restored by Radiance support instead (OSPOS looked the new
        // one up by name, found the deleted one and deleted the new one at once)
        try {
            Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Annex']]);
            $this->fail('a second Annex');
        } catch (\RposConfig\ReservedName $e) {
            $this->assertTrue($e->archived);
        }
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM {stock_locations} WHERE location_name = 'Annex' AND deleted = 0"));
    }

    public function test_a_location_named_like_a_permission_saves_nothing(): void
    {
        try {
            Store::save_locations($this->db, [['id' => 1, 'name' => 'Renamed'], ['id' => null, 'name' => 'delete']]);
            $this->fail('sales_delete is a permission already');
        } catch (ReservedName $e) {
            $this->assertSame('delete', $e->name);
        }
        $this->assertSame([1 => 'stock'], Store::locations($this->db), 'all or nothing: the rename is undone too');
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM {permissions} WHERE permission_id LIKE '%_stock'"));
    }

    public function test_two_locations_can_swap_names(): void
    {
        Store::save_locations($this->db, [['id' => 1, 'name' => 'stock'], ['id' => null, 'name' => 'Annex']]);
        $annex = (int) $this->db->value("SELECT location_id FROM {stock_locations} WHERE location_name = 'Annex'");
        Store::save_locations($this->db, [['id' => 1, 'name' => 'Annex'], ['id' => $annex, 'name' => 'stock']]);
        $this->assertSame([1 => 'Annex', $annex => 'stock'], Store::locations($this->db));
        $this->assertSame(1, (int) $this->db->value("SELECT location_id FROM {permissions} WHERE permission_id = 'sales_Annex'"));
    }

    public function test_rewards_are_saved_only_while_they_are_on(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO ospos_customers_packages (package_id, package_name, points_percent, deleted) VALUES (1, 'Default', 0, 0), (2, 'Bronze', 10, 0)");
        Store::save_rewards($this->db, false, []);
        $this->assertSame('0', $this->config('customer_reward_enable'));
        $this->assertCount(2, Store::rewards($this->db), 'off: the packages are left alone');

        Store::save_rewards($this->db, true, [['id' => 2, 'name' => 'Bronze+', 'points' => 12.5], ['id' => null, 'name' => 'Gold', 'points' => 30.0]]);
        $this->assertSame('1', $this->config('customer_reward_enable'));
        $rewards = Store::rewards($this->db);
        $this->assertSame(['Bronze+', 'Gold'], array_column($rewards, 'name'));
        $this->assertSame([12.5, 30.0], array_column($rewards, 'points'));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {customers_packages} WHERE package_id = 1'), 'not posted: deleted');
    }

    public function test_tables_are_saved_only_while_they_are_on(): void
    {
        $this->db->pdo()->exec("INSERT INTO ospos_dinner_tables (dinner_table_id, name, status, deleted) VALUES (1, 'Delivery', 0, 0), (2, 'Take Away', 1, 0)");
        Store::save_tables($this->db, true, [['id' => 2, 'name' => 'Take Out'], ['id' => null, 'name' => 'Mesa 1']]);
        $this->assertSame([2 => 'Take Out', 3 => 'Mesa 1'], Store::tables($this->db));
        $this->assertSame(1, (int) $this->db->value('SELECT status FROM {dinner_tables} WHERE dinner_table_id = 2'), 'an occupied table stays occupied');
        $this->assertSame(0, (int) $this->db->value('SELECT status FROM {dinner_tables} WHERE dinner_table_id = 3'));
        Store::save_tables($this->db, false, []);
        $this->assertSame('0', $this->config('dinner_table_enable'));
        $this->assertCount(2, Store::tables($this->db));
    }

    public function test_the_tax_option_lists_are_ospos_s(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO ospos_tax_codes (tax_code_id, tax_code, tax_code_name, city, state, deleted) VALUES (1, 'DEFAULT', 'default', '', '', 0), (2, 'OLD', 'old', '', '', 1)");
        $pdo->exec("INSERT INTO ospos_tax_categories (tax_category_id, tax_category, tax_group_sequence, deleted) VALUES (1, 'VAT', 10, 0)");
        $this->assertSame(['' => '', '1' => 'default'], Store::tax_code_options($this->db));
        $this->assertSame([0 => '', 1 => 'VAT'], Store::tax_category_options($this->db));
        $this->assertSame([0 => ''], Store::tax_jurisdiction_options($this->db));
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * The people modules' test shop: a real SQLite file built from migrations/0001_ospos_schema.sql (with the tests' ospos_
 * prefix, tests/bootstrap.php), holding what RadOSPOS's pgt copy has for people: the super user (1), an admin (2) with
 * every grant on the office menu, a manager (3) with some grants, a cashier (4), two customers, two suppliers, one stock
 * location, the modules and permissions with their sub-permissions. The other People / Customers / Suppliers /
 * Employees tests require this file for rpos_people_test_shop(). And the shared person code (People_store) is tested here.
 */
require_once __DIR__ . '/../modules/people/lib/People_rules.php';
require_once __DIR__ . '/../modules/people/lib/People_store.php';

if (!function_exists('rpos_people_test_shop')) {
    /** @return array{0: Db, 1: string} the connection and the file */
    function rpos_people_test_shop(string $group): array
    {
        $file = sys_get_temp_dir() . '/rpos-people-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($group, ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $sql = preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql'));
        $db->pdo()->exec($sql);
        rpos_test_live_tables($db);
        $person = static fn (int $id, string $first, string $last, string $email = ''): array => ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => $email, 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([[1, 'Bassan Jr.', 'Saba', 'admin@radianceph.com'], [2, 'Company', 'Admin', ''], [3, 'Rosemarie', 'Saba', ''], [4, 'Johanna', 'Maquirang', ''], [7, 'Rosemarie', 'Saba', ''], [8, 'Sc', 'Reference', 'sc@example.com'], [11, 'Trigeia', 'Pharma', ''], [12, 'Mercury', 'Drugs', '']] as [$id, $first, $last, $email]) {
            $db->insert('people', $person($id, $first, $last, $email));
        }
        static $hash = null;
        $hash ??= password_hash('secret-password', PASSWORD_DEFAULT); // once: bcrypt is slow on purpose
        foreach ([1 => 'super', 2 => 'admin', 3 => 'rosvil21', 4 => 'johanna'] as $id => $username) {
            $db->insert('employees', ['username' => $username, 'password' => $hash, 'person_id' => $id, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        $db->insert('customers', ['person_id' => 7, 'discount' => 2000, 'discount_type' => 1, 'discount_code' => 'SC', 'taxable' => 1, 'consent' => 1, 'date' => '2025-01-28 15:20:40', 'employee_id' => 1, 'account_number' => 'ACC-7']);
        $db->insert('customers', ['person_id' => 8, 'discount' => 500, 'discount_type' => 0, 'discount_code' => '', 'taxable' => 1, 'consent' => 1, 'date' => '2026-10-20 20:29:42', 'employee_id' => 2]);
        $db->insert('suppliers', ['person_id' => 11, 'company_name' => 'TRIGEIA PHARMA', 'agency_name' => 'TRIGEIA', 'category' => 0, 'account_number' => 'PGTPH01']);
        $db->insert('suppliers', ['person_id' => 12, 'company_name' => 'MERCURY DRUGS', 'agency_name' => '', 'category' => 0]);
        $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
        $db->insert('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $db->insert('tax_codes', ['tax_code_id' => 2, 'tax_code' => 'OLD', 'tax_code_name' => 'gone', 'city' => '', 'state' => '', 'deleted' => 1]);
        foreach ([[1, 'Default', 0], [2, 'Bronze', 0], [3, 'Retired', 1]] as [$id, $name, $deleted]) {
            $db->insert('customers_packages', ['package_id' => $id, 'package_name' => $name, 'points_percent' => 0.0, 'deleted' => $deleted]);
        }
        $modules = ['home' => 1, 'customers' => 10, 'items' => 20, 'suppliers' => 40, 'reports' => 50, 'sales' => 70, 'employees' => 80, 'config' => 900, 'office' => 999];
        foreach ($modules as $module => $sort) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
        }
        foreach ([['items_stock', 'items', 1], ['sales_stock', 'sales', 1], ['sales_delete', 'sales', null], ['sales_change_price', 'sales', null], ['reports_sales', 'reports', null], ['reports_customers', 'reports', null], ['reports_expenses_categories', 'reports', null], ['reports_employees', 'reports', null]] as [$id, $module, $location]) {
            $db->insert('permissions', ['permission_id' => $id, 'module_id' => $module, 'location_id' => $location]);
        }
        $everything = array_column($db->select('SELECT permission_id FROM {permissions}'), 'permission_id');
        foreach ($everything as $permission) {
            $group = isset($modules[$permission]) ? (in_array($permission, ['config', 'employees', 'office'], true) ? 'office' : 'home') : '--';
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 1, 'menu_group' => $permission === 'home' ? 'both' : $group]);
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 2, 'menu_group' => $permission === 'home' ? 'both' : $group]);
        }
        // the manager: customers, items at the stock location, sales with delete, reports (sales only), employees; no config
        foreach ([['home', 'both'], ['customers', 'home'], ['items', 'home'], ['items_stock', '--'], ['sales', 'home'], ['sales_stock', '--'], ['sales_delete', '--'], ['reports', 'home'], ['reports_sales', '--'], ['employees', 'office']] as [$permission, $group]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 3, 'menu_group' => $group]);
        }
        // the cashier: sales at the stock location
        foreach ([['home', 'both'], ['sales', 'home'], ['sales_stock', '--']] as [$permission, $group]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 4, 'menu_group' => $group]);
        }
        // "See the whole shop's sales" (#96) as the release gives it: super, the admin and the manager (Transactions and
        // Employees), not the cashier
        rpos_test_shop_sales_migration($db);

        return [$db, $file];
    }

    function rpos_people_test_drop(string $file): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($file . $suffix);
        }
    }
}

final class PeopleShopTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('people_shop');
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    public function testSavesANewPersonAndUpdatesAnExistingOne(): void
    {
        $parsed = People_rules::parse(['first_name' => 'juan', 'last_name' => 'dela cruz', 'email' => 'JUAN@Example.com', 'gender' => '1', 'comments' => "line 1\nline 2"], false);
        $this->assertSame([], $parsed['errors']);
        $id = $this->db->transaction(static fn (object $db): int => People_store::save($db, null, $parsed['person']));
        $row = $this->db->row('SELECT * FROM {people} WHERE person_id = :id', ['id' => $id]);
        $this->assertSame(['Juan', 'Dela Cruz', 'juan@example.com', 1, "line 1\nline 2"], [$row['first_name'], $row['last_name'], $row['email'], $row['gender'], $row['comments']]);

        $parsed = People_rules::parse(['first_name' => 'Juan', 'last_name' => 'Dela cruz', 'email' => '', 'city' => 'Bacolod'], false);
        People_store::save($this->db, $id, $parsed['person']);
        $row = $this->db->row('SELECT * FROM {people} WHERE person_id = :id', ['id' => $id]);
        $this->assertSame(['Juan', 'Dela cruz', '', null, 'Bacolod'], [$row['first_name'], $row['last_name'], $row['email'], $row['gender'], $row['city']]);
    }

    public function testTheTickedIdsAreWholeNumbersOnce(): void
    {
        $this->assertSame([3, 7, 12], People_store::ids(['ids' => ['3', '7', '3', '-1', '0', 'x', '12', ['9'], '1.5']]));
        $this->assertSame([], People_store::ids(['ids' => '7']));
        $this->assertSame([], People_store::ids([]));
    }

    public function testTheShopHasThePgtPeople(): void
    {
        $this->assertSame(4, (int) $this->db->value('SELECT COUNT(*) FROM {employees}'));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {customers}'));
        // OSPOS's 17, and "See the whole shop's sales" (#96, migrations/0012)
        $this->assertSame(18, (int) $this->db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = 1'));
        $this->assertSame([], $this->db->select('PRAGMA foreign_key_check'));
    }
}

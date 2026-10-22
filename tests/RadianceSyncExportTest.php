<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/radiance_sync Sync_export on a real SQLite shop file (migrations/0001, the tests' ospos_ prefix): the manifest's
 * JSON (keys, order, types), a page's phpMyAdmin CSV (quoting, NULL, empty, DECIMAL text from the scaled integers,
 * FLOAT), the secrets left out, RadOSPOS's paging (whole key groups, until, limit bounds, defaults), the order inside a
 * key group, the refusals, and that the connection cannot write once the bridge locked it. The byte-for-byte comparison
 * with RadOSPOS itself (MySQL pgt vs its SQLite copy) is in the bridge's commit notes; this pins the rules.
 */
require_once __DIR__ . '/../modules/radiance_sync/Sync_export.php';

final class RadianceSyncExportTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-sync-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('sync_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $this->db->pdo()->exec((string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function seed(): void
    {
        $db = $this->db;
        foreach ([['company', 'Shop "One", Inc.'], ['address', "Line 1\nLine 2"], ['smtp_pass', 'hunter2'], ['encryption_key', 'k'], ['msg_pwd', 'p'], ['timezone', 'Asia/Manila'], ['notice', '']] as [$k, $v]) {
            $db->insert('app_config', ['key' => $k, 'value' => $v]);
        }
        $person = static fn (int $id, string $first): array => ['person_id' => $id, 'first_name' => $first, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        $db->insert('people', $person(1, 'Super'));
        $db->insert('people', $person(2, 'Cashier'));
        $db->insert('employees', ['username' => 'super', 'password' => '$2y$10$secrethash', 'person_id' => 1, 'hash_version' => 2, 'language' => null, 'language_code' => '']);
        $db->insert('employees', ['username' => 'cashier', 'password' => '$2y$10$otherhash', 'person_id' => 2, 'hash_version' => 2, 'language' => 'english', 'language_code' => 'en-US']);
        $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
        $item = static fn (int $id, string $name, int $cost, int $price): array => ['item_id' => $id, 'name' => $name, 'category' => '-', 'supplier_id' => null, 'item_number' => null, 'description' => '', 'cost_price' => $cost, 'unit_price' => $price, 'reorder_level' => 0, 'receiving_quantity' => 1000, 'allow_alt_description' => 0, 'is_serialized' => 0, 'tax_category_id' => null, 'qty_per_pack' => 1500, 'pack_name' => 'Each', 'low_sell_item_id' => 0, 'hsn_code' => ''];
        $db->insert('items', $item(10, '1 CC "SYRINGE"', 375, 1200));
        $db->insert('items', $item(20, 'Paracetamol, 500mg', -5, 0));
        $db->insert('items', $item(30, 'Gauze', 1, 99999999999));
        foreach ([1, 2, 3, 5, 8] as $sale) {
            $db->insert('sales', ['sale_id' => $sale, 'sale_time' => '2025-01-26 14:38:38', 'customer_id' => null, 'employee_id' => 1, 'comment' => $sale === 2 ? '' : null, 'invoice_number' => null, 'quote_number' => null, 'sale_status' => 0, 'dinner_table_id' => null, 'work_order_number' => null, 'sale_type' => 0]);
        }
        // sale 1 has three lines; written in line order, which is not InnoDB's (item_id, line) order
        foreach ([[1, 20, 1], [1, 10, 2], [1, 10, 3], [2, 30, 1], [3, 10, 1], [5, 20, 1], [5, 30, 2], [8, 10, 1]] as [$sale, $id, $line]) {
            $db->insert('sales_items', ['sale_id' => $sale, 'item_id' => $id, 'description' => null, 'serialnumber' => null, 'line' => $line, 'quantity_purchased' => 1250, 'item_cost_price' => 375, 'item_unit_price' => 1200, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'print_option' => 0]);
        }
        // payments: sale 1 paid by GCash (id 5) and Cash (id 4), written newest first
        foreach ([[5, 1, 'GCash', 20000, 0], [4, 1, 'Cash', -5, 9500], [6, 2, 'Cash', 0, 0]] as [$id, $sale, $type, $amount, $refund]) {
            $db->insert('sales_payments', ['payment_id' => $id, 'sale_id' => $sale, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund, 'cash_adjustment' => 0, 'employee_id' => 1, 'payment_time' => '2025-01-26 14:38:38', 'reference_code' => '']);
        }
        foreach ([[1, 'Default', 0.0], [2, 'Bronze', 10.0], [3, 'Odd', 0.5], [4, 'Precise', 12.3457]] as [$id, $name, $percent]) {
            $db->insert('customers_packages', ['package_id' => $id, 'package_name' => $name, 'points_percent' => $percent, 'deleted' => 0]);
        }
        $db->insert('migrations', ['version' => 20210714140000]);
    }

    private function export(): Sync_export
    {
        return new Sync_export($this->db);
    }

    /** a page's CSV as one string */
    private function csv(array $query): array
    {
        $page = $this->export()->page($query);
        if ($page['status'] === 200) {
            $page['csv'] = implode('', iterator_to_array($page['lines'], false));
            unset($page['lines']);
        }

        return $page;
    }

    public function test_the_manifest_is_radospos_json(): void
    {
        $manifest = $this->export()->manifest('pgt', 'ospos_pgt', 1792662205);
        $this->assertSame(['source', 'tenant', 'database', 'application_version', 'schema_version', 'company', 'server_time', 'page_max', 'tables'], array_keys($manifest));
        $this->assertSame('ospos', $manifest['source']);
        $this->assertSame('3.3.6', $manifest['application_version'], 'RadOSPOS config.php when app_config has no application_version');
        $this->assertSame('20210714140000', $manifest['schema_version'], 'MySQL sends BIGINT as text');
        $this->assertSame('Shop "One", Inc.', $manifest['company']);
        $this->assertSame(20000, $manifest['page_max']);
        $this->assertCount(38, $manifest['tables'], 'every exportable table the shop file has');
        $byName = array_column($manifest['tables'], null, 'name');
        $this->assertSame(['name' => 'ospos_app_config', 'key' => null, 'rows' => 7], $byName['ospos_app_config'], 'credential rows count, as RadOSPOS counts them');
        $this->assertSame(['name' => 'ospos_sales', 'key' => 'sale_id', 'rows' => 5, 'until' => 8], $byName['ospos_sales']);
        $this->assertSame(['name' => 'ospos_sales_items', 'key' => 'sale_id', 'rows' => 8, 'until' => 8], $byName['ospos_sales_items']);
        $this->assertSame(['name' => 'ospos_cash_up', 'key' => 'cashup_id', 'rows' => 0, 'until' => 0], $byName['ospos_cash_up']);
        $this->assertArrayNotHasKey('ospos_radiance_nonces', $byName);
        $this->assertArrayNotHasKey('ospos_sessions', $byName);
        $this->assertSame(array_map(static fn (string $t): string => 'ospos_' . $t, array_keys(Sync_export::TABLES)), array_keys($byName), 'RadOSPOS\'s order');
        $json = json_encode($manifest);
        $this->assertStringStartsWith('{"source":"ospos","tenant":"pgt","database":"ospos_pgt","application_version":"3.3.6","schema_version":"20210714140000","company":"Shop \"One\", Inc.","server_time":1792662205,"page_max":20000,"tables":[{"name":"ospos_app_config","key":null,"rows":7},{"name":"ospos_attribute_definitions","key":"definition_id","rows":0,"until":0},', $json);
    }

    public function test_the_manifest_follows_the_shop_file(): void
    {
        $this->db->insert('app_config', ['key' => 'application_version', 'value' => '3.5.1']);
        $this->db->exec('DELETE FROM {migrations}');
        $this->db->exec("DELETE FROM {app_config} WHERE `key` = 'company'");
        $this->db->pdo()->exec('DROP TABLE ospos_customers_points');
        $manifest = $this->export()->manifest('pgt', 'pos.sqlite', 1);
        $this->assertSame('3.5.1', $manifest['application_version']);
        $this->assertNull($manifest['schema_version'], 'no migration recorded');
        $this->assertNull($manifest['company'], 'no company setting');
        $this->assertNotContains('ospos_customers_points', array_column($manifest['tables'], 'name'), 'a table the file lacks is left out');
        $this->assertSame(['status' => 404, 'error' => 'unknown_table'], $this->export()->page(['name' => 'ospos_customers_points']));
    }

    public function test_a_page_is_phpmyadmin_csv_with_exact_decimals(): void
    {
        $page = $this->csv(['name' => 'ospos_items', 'after' => '0', 'until' => '30', 'limit' => '20000']);
        $this->assertSame(['status' => 200, 'table' => 'ospos_items', 'next' => 30, 'done' => true], array_diff_key($page, ['csv' => 1]));
        $this->assertSame(
            '"name","category","supplier_id","item_number","description","cost_price","unit_price","reorder_level","receiving_quantity","item_id","pic_filename","allow_alt_description","is_serialized","stock_type","item_type","deleted","tax_category_id","qty_per_pack","pack_name","low_sell_item_id","hsn_code"' . "\n"
            . '"1 CC ""SYRINGE""","-",NULL,NULL,,"3.75","12.00","0.000","1.000","10",NULL,"0","0","0","0","0",NULL,"1.500","Each","0",' . "\n"
            . '"Paracetamol, 500mg","-",NULL,NULL,,"-0.05","0.00","0.000","1.000","20",NULL,"0","0","0","0","0",NULL,"1.500","Each","0",' . "\n"
            . '"Gauze","-",NULL,NULL,,"0.01","999999999.99","0.000","1.000","30",NULL,"0","0","0","0","0",NULL,"1.500","Each","0",' . "\n",
            $page['csv']
        );
    }

    public function test_floats_print_as_mysql_prints_a_float(): void
    {
        $page = $this->csv(['name' => 'customers_packages', 'until' => '9']);
        $this->assertSame('"package_id","package_name","points_percent","deleted"' . "\n" . '"1","Default","0","0"' . "\n" . '"2","Bronze","10","0"' . "\n" . '"3","Odd","0.5","0"' . "\n" . '"4","Precise","12.3457","0"' . "\n", $page['csv']);
        $this->assertSame('12.3457', Sync_export::float_text(12.345678));
        $this->assertSame('1e20', Sync_export::float_text(1e20));
        $this->assertSame('-2.5', Sync_export::float_text(-2.5));
        $this->assertSame('100000', Sync_export::float_text(100000.0));
    }

    public function test_secrets_never_leave(): void
    {
        $employees = $this->csv(['name' => 'ospos_employees', 'until' => '2']);
        $this->assertSame('"username","person_id","deleted","language","language_code"' . "\n" . '"super","1","0",NULL,' . "\n" . '"cashier","2","0","english","en-US"' . "\n", $employees['csv']);
        $this->assertStringNotContainsString('$2y$', $employees['csv']);
        $config = $this->csv(['name' => 'ospos_app_config']);
        $this->assertSame('"key","value"' . "\n" . '"company","Shop ""One"", Inc."' . "\n" . '"address","Line 1' . "\n" . 'Line 2"' . "\n" . '"timezone","Asia/Manila"' . "\n" . '"notice",' . "\n", $config['csv']);
        foreach (['hunter2', 'smtp_pass', 'encryption_key', 'msg_pwd'] as $secret) {
            $this->assertStringNotContainsString($secret, $config['csv']);
        }
    }

    public function test_a_page_holds_whole_key_groups_up_to_until(): void
    {
        // limit 2: row 2 is sale 1's second line, so the page is the whole of sale 1 (three lines)
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '0', 'until' => '8', 'limit' => '2']);
        $this->assertSame([1, false], [$page['next'], $page['done']]);
        $this->assertSame(['1,10,2', '1,10,3', '1,20,1'], self::keys($page['csv'], [0, 1, 4]));
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '1', 'until' => '8', 'limit' => '2']);
        $this->assertSame([3, false], [$page['next'], $page['done']]);
        $this->assertSame(['2,30,1', '3,10,1'], self::keys($page['csv'], [0, 1, 4]));
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '3', 'until' => '8', 'limit' => '2']);
        $this->assertSame([5, false], [$page['next'], $page['done']]);
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '5', 'until' => '8', 'limit' => '2']);
        $this->assertSame([8, true], [$page['next'], $page['done']], 'fewer rows than the limit: the last page');
        $this->assertSame(['8,10,1'], self::keys($page['csv'], [0, 1, 4]));
        // a sale rung after the manifest (sale 9) stays out: the fetch stops at until
        $this->db->insert('sales', ['sale_id' => 9, 'sale_time' => '2025-01-27 08:00:00', 'employee_id' => 1, 'sale_status' => 0, 'sale_type' => 0]);
        $this->db->insert('sales_items', ['sale_id' => 9, 'item_id' => 10, 'line' => 1, 'quantity_purchased' => 1000, 'item_cost_price' => 1, 'item_unit_price' => 1, 'item_location' => 1]);
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '5', 'until' => '8', 'limit' => '2']);
        $this->assertSame(['8,10,1'], self::keys($page['csv'], [0, 1, 4]));
        // a boundary row exactly at until is the last page
        $page = $this->csv(['name' => 'ospos_sales_items', 'after' => '3', 'until' => '5', 'limit' => '1']);
        $this->assertSame([5, true], [$page['next'], $page['done']]);
    }

    public function test_rows_inside_a_key_group_keep_innodb_order(): void
    {
        $page = $this->csv(['name' => 'ospos_sales_payments', 'after' => '0', 'until' => '8', 'limit' => '20000']);
        $this->assertSame(
            '"payment_id","sale_id","payment_type","payment_amount","cash_refund","cash_adjustment","employee_id","payment_time","reference_code"' . "\n"
            . '"4","1","Cash","-0.05","95.00","0","1","2025-01-26 14:38:38",' . "\n"
            . '"5","1","GCash","200.00","0.00","0","1","2025-01-26 14:38:38",' . "\n"
            . '"6","2","Cash","0.00","0.00","0","1","2025-01-26 14:38:38",' . "\n",
            $page['csv']
        );
    }

    public function test_paging_parameters_as_radospos_reads_them(): void
    {
        // no after / until: until 0, an empty last page
        $page = $this->csv(['name' => 'ospos_sales']);
        $this->assertSame([0, true], [$page['next'], $page['done']]);
        $this->assertSame(1, substr_count($page['csv'], "\n"), 'the header only');
        // limit 0 or text: 5000; negative: 1; huge: 20000
        $this->assertSame(8, $this->csv(['name' => 'ospos_sales', 'until' => '8', 'limit' => '0'])['next']);
        $this->assertSame(8, $this->csv(['name' => 'ospos_sales', 'until' => '8', 'limit' => 'abc'])['next']);
        $this->assertSame([1, false], array_values(array_intersect_key($this->csv(['name' => 'ospos_sales', 'until' => '8', 'limit' => '-5']), ['next' => 1, 'done' => 1])));
        $this->assertSame(8, $this->csv(['name' => 'ospos_sales', 'until' => '8', 'limit' => '999999'])['next']);
        // numbers read as PHP (int) reads them
        $this->assertSame([2, false], array_values(array_intersect_key($this->csv(['name' => 'ospos_sales', 'after' => '1x', 'until' => '8abc', 'limit' => '1y']), ['next' => 1, 'done' => 1])));
        // after past until: nothing, done at until
        $page = $this->csv(['name' => 'ospos_sales', 'after' => '8', 'until' => '3', 'limit' => '5']);
        $this->assertSame([3, true, 1], [$page['next'], $page['done'], substr_count($page['csv'], "\n")]);
        // the name may come without the prefix; a table in one page ignores after/until
        $this->assertSame('ospos_sales', $this->csv(['name' => 'sales', 'until' => '8'])['table']);
        $whole = $this->csv(['name' => 'ospos_app_config', 'after' => '5', 'until' => '1', 'limit' => '1']);
        $this->assertSame([0, true, 5], [$whole['next'], $whole['done'], substr_count($whole['csv'], "\n") - 1]);
    }

    public function test_refusals(): void
    {
        foreach ([[], ['name' => ''], ['name' => 'ospos_sessions'], ['name' => 'ospos_radiance_nonces'], ['name' => 'OSPOS_ITEMS'], ['name' => ['ospos_items']], ['name' => 'ospos_rpos_migrations'], ['name' => 'ospos_items;--']] as $query) {
            $this->assertSame(['status' => 404, 'error' => 'unknown_table'], $this->export()->page($query), json_encode($query));
        }
        // a table read in one page refuses more than 50,000 rows
        $this->db->pdo()->exec("INSERT INTO ospos_dinner_tables (dinner_table_id, name, status, deleted) WITH RECURSIVE c(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM c WHERE x < 50001) SELECT x, 't' || x, 0, 0 FROM c");
        $this->assertSame(['status' => 413, 'error' => 'table_too_large'], $this->export()->page(['name' => 'ospos_dinner_tables']));
        $this->db->exec('DELETE FROM {dinner_tables} WHERE dinner_table_id = 50001');
        $this->assertSame(200, $this->export()->page(['name' => 'ospos_dinner_tables'])['status']);
    }

    public function test_once_locked_the_connection_only_reads(): void
    {
        $export = $this->export();
        $export->lock_read_only();
        $this->assertSame(200, $this->csv(['name' => 'ospos_sales', 'until' => '8'])['status']);
        $this->assertSame(38, count($export->manifest('pgt', 'x', 1)['tables']));
        $this->expectException(PDOException::class);
        $this->db->exec("UPDATE {items} SET name = 'x' WHERE item_id = 10");
    }

    public function test_the_bridge_reads_only(): void
    {
        // the only write in the module is the nonce (Sync_auth::remember_nonce); every read in Sync_export is a SELECT
        $export = (string) file_get_contents(__DIR__ . '/../modules/radiance_sync/Sync_export.php');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE)\b/', $export);
        $auth = (string) file_get_contents(__DIR__ . '/../modules/radiance_sync/Sync_auth.php');
        preg_match_all('/\b(INSERT INTO|UPDATE|DELETE FROM|CREATE TABLE IF NOT EXISTS)\s+(\{[a-z_]+\})/', $auth, $m);
        $this->assertSame(['{radiance_nonces}'], array_values(array_unique($m[2])));
    }

    /** the columns $at of each row (sales_items: sale_id, item_id, line), comma-joined */
    private static function keys(string $csv, array $at): array
    {
        $rows = array_slice(array_filter(explode("\n", $csv)), 1);

        return array_map(static function (string $row) use ($at): string {
            $values = array_map(static fn (string $v): string => trim($v, '"'), explode(',', $row));

            return implode(',', array_map(static fn (int $i): string => $values[$i], $at));
        }, $rows);
    }
}

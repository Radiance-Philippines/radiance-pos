<?php
use PHPUnit\Framework\TestCase;
use Radiance\Activity;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Register;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Voids;

/*
 * The activity log, the shop's audit trail (#97; owner, 2026-10-25: "every action logged"; core/Activity, migrations/0014,
 * modules/activity_log): a row has who, when, what, the record, the details, the address, the device and its BIR
 * machine; the file refuses to change or remove a row and no code prunes it; a settings save logs only what changed and
 * never a secret's value; the shop's mode is logged once when it changes; the places that do something each write
 * their row (sales, voids, receivings, items, customers' discount codes, employees and permissions, cash counts, BIR
 * machines, settings, sign-in); a file without the log (before tools/migrate.php) and the money engine's MemoryStore
 * write nothing; the screen's filters, SQL, CSV and names. And migration 0014 keeps every old void readable.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/activity_log/lib/Activity_list.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_store.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';
require_once __DIR__ . '/../modules/items/Item_rules.php';
require_once __DIR__ . '/../modules/items/Item_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_machines.php';
require_once __DIR__ . '/../modules/receivings/Receivings_store.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/golden/GoldenReplay.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/');
}

final class ActivityLogTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$this->db, $this->file] = rpos_catalogue_test_shop('activity');
        rpos_test_live_tables($this->db);
        $_SESSION = ['rpos_person_id' => 1];
    }

    protected function tearDown(): void
    {
        Activity::$machine = null;
        $_SESSION = [];
        rpos_catalogue_test_remove($this->file);
    }

    /** @return list<array<string, mixed>> the log, oldest first */
    private function log(?Db $db = null): array
    {
        return ($db ?? $this->db)->select('SELECT * FROM {rpos_activity} ORDER BY activity_id');
    }

    private function actions(?Db $db = null): array
    {
        return array_column($this->log($db), 'action');
    }

    // =========================================================================================================

    public function test_a_row_has_who_when_what_and_where(): void
    {
        Activity::$machine = static fn (object $db): ?int => 7;
        $id = Activity::log($this->db, 'sale.note', 'sales', 12, "a note\nwith a line break", ['a' => 1], ['b' => 2.0]);
        $row = $this->log()[0];
        $this->assertSame($id, (int) $row['activity_id']);
        $this->assertSame([1, 'sale.note', 'sales', '12', 'a note with a line break', '{"a":1}', '{"b":2.0}', '', 'cli', 7],
            [(int) $row['person_id'], $row['action'], $row['what_table'], $row['what_id'], $row['summary'], $row['before_json'], $row['after_json'], $row['ip'], $row['device'], (int) $row['machine_id']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['at']);
        // who may be given (a sign-in refused: nobody); a machine that cannot be read is none
        Activity::$machine = static function (object $db): ?int {
            throw new RuntimeException('no cookie key');
        };
        Activity::log($this->db, 'auth.failed', 'employees', '', 'nobody · login_invalid_username_and_password', null, null, 0);
        $this->assertSame([0, null, null, null], [(int) $this->log()[1]['person_id'], $this->log()[1]['machine_id'], $this->log()[1]['before_json'], $this->log()[1]['after_json']]);
        // the money engine's MemoryStore (the golden master) writes nothing; a SqliteStore writes into its file
        $this->assertNull(Activity::log(new MemoryStore(), 'sale.completed', 'sales', 1));
        $this->assertNotNull(Activity::log(new SqliteStore($this->db), 'sale.completed', 'sales', 1));
    }

    public function test_the_log_is_append_only_and_never_pruned(): void
    {
        Activity::log($this->db, 'sale.note', 'sales', 1, 'kept');
        foreach (["UPDATE {rpos_activity} SET summary = 'changed'", 'DELETE FROM {rpos_activity}'] as $sql) {
            try {
                $this->db->exec($sql);
                $this->fail($sql . ' was allowed');
            } catch (PDOException $e) {
                $this->assertStringContainsString('radiance-pos: the activity log is never', $e->getMessage());
            }
        }
        $this->assertSame(['kept'], array_column($this->log(), 'summary'));
        // nothing in the code, the tools or the deploy scripts changes or removes a row of it
        $root = dirname(__DIR__);
        foreach (['core', 'modules', 'tools', 'deploy', 'live-hub'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $text = (string) file_get_contents((string) $f);
                $this->assertDoesNotMatchRegularExpression('/(UPDATE|DELETE\s+FROM|DROP\s+TABLE)\s+[{"`]?rpos_activity/i', $text, (string) $f);
            }
        }
    }

    public function test_a_settings_save_logs_what_changed_and_never_a_secret(): void
    {
        $this->assertNull(Activity::settings($this->db, ['company' => 'A'], ['company' => 'A']), 'nothing changed: no row');
        Activity::settings($this->db, ['company' => 'Botika A', 'smtp_pass' => 'ENC-OLD', 'receipt_template' => 'receipt_default'],
            ['company' => 'Botika B', 'smtp_pass' => 'ENC-NEW', 'mailchimp_api_key' => 'ENC-KEY', 'receipt_template' => 'receipt_default', 'bir_vat_status' => 'vat']);
        $row = $this->log()[0];
        $this->assertSame('settings.saved', $row['action']);
        $this->assertSame('company: Botika A → Botika B; smtp_pass: (changed); mailchimp_api_key: (changed); bir_vat_status: "" → vat', $row['summary']);
        foreach (['ENC-OLD', 'ENC-NEW', 'ENC-KEY'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($row));
        }
        $this->assertSame(['company' => 'Botika B', 'smtp_pass' => '(changed)', 'mailchimp_api_key' => '(changed)', 'bir_vat_status' => 'vat'], json_decode($row['after_json'], true));
        // through Settings' own save (one line in modules/config Store::save_config): what was stored before -> what is saved
        \RposConfig\Store::save_config($this->db, ['company' => 'Bagong Botika', 'tax_included' => '0']);
        $last = $this->log()[1];
        $this->assertSame(['settings.saved', 'company'], [$last['action'], $last['what_id']]);
        $this->assertStringStartsWith('company: "" → Bagong Botika', $last['summary']);
        $this->assertStringNotContainsString('tax_included', $last['summary'], 'a value saved as it was is no change');
    }

    public function test_changed_keeps_only_the_keys_that_changed(): void
    {
        $this->assertSame([['unit_price' => 11200], ['unit_price' => 12000]], Activity::changed(['unit_price' => 11200, 'cost_price' => 8000], ['unit_price' => 12000, 'cost_price' => '8000'], ['unit_price', 'cost_price']));
        $this->assertSame([[], []], Activity::changed(['a' => 1], ['b' => 2], ['a']), 'a key not saved is not a change');
        $this->assertSame([['a' => null], ['a' => 1]], Activity::changed(null, ['a' => 1], ['a']), 'a new record: every key');
    }

    public function test_the_shops_mode_is_logged_once_when_it_changes(): void
    {
        $normal = ['mode' => 'normal', 'at' => null];
        Activity::mode_seen($this->db, $normal);
        $this->assertSame([], $this->log(), 'a shop that was never in another mode: nothing to say');
        $maintenance = ['mode' => 'maintenance', 'at' => '2026-10-25 10:00:00'];
        Activity::mode_seen($this->db, $maintenance);
        Activity::mode_seen($this->db, $maintenance);
        $_SESSION = ['rpos_person_id' => 2];
        Activity::mode_seen($this->db, $maintenance);
        $this->assertSame(['shop.mode'], $this->actions(), 'once, whoever sees it next');
        Activity::mode_seen($this->db, $normal);
        $this->assertSame([['maintenance (set 2026-10-25 10:00:00)', 1], ['normal', 2]], array_map(static fn (array $r): array => [$r['summary'], (int) $r['person_id']], $this->log()));
    }

    public function test_a_file_without_the_log_writes_nothing(): void
    {
        [$old, $old_file] = rpos_catalogue_test_shop('activity_old');
        try {
            $this->assertFalse(Activity::ready($old));
            $log = ini_set('error_log', $old_file . '.log');
            try {
                $this->assertNull(Activity::log($old, 'sale.completed', 'sales', 1));
            } finally {
                ini_set('error_log', (string) $log);
                @unlink($old_file . '.log');
            }
            $this->assertSame([], Activity::notes($old, 1));
            Activity::mode_seen($old, ['mode' => 'ban', 'at' => null]);
        } finally {
            rpos_catalogue_test_remove($old_file);
        }
    }

    public function test_every_action_written_has_its_name_and_every_name_is_written(): void
    {
        $root = dirname(__DIR__);
        $code = '';
        foreach (['core', 'modules'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (str_ends_with((string) $f, '.php') && !str_contains((string) $f, 'Activity_list.php')) {
                    $code .= file_get_contents((string) $f);
                }
            }
        }
        preg_match_all('/Activity::log\(([^;]*)/s', $code, $calls);
        $written = [];
        foreach ($calls[1] as $call) {
            preg_match_all("/'([a-z_]+\.[a-z_]+)'/", $call, $m);
            $written = array_merge($written, $m[1]);
        }
        // SaveRows names the sale's action in action(): those are literal there
        preg_match('/private static function action\(.*?\n    \}/s', (string) file_get_contents($root . '/core/Pos/SaveRows.php'), $action);
        preg_match_all("/'(sale\.[a-z_]+)'/", $action[0], $m);
        $written = array_unique(array_merge($written, $m[1], ['settings.saved', 'shop.mode']));
        $this->assertSame([], array_values(array_diff($written, array_keys(Activity_list::ACTIONS))), 'a written action without a name');
        $this->assertSame([], array_values(array_diff(array_keys(Activity_list::ACTIONS), $written)), 'a named action nothing writes');
    }

    // =========================================================================================================
    // What each place writes

    public function test_sales_voids_and_their_reasons_are_logged(): void
    {
        $store = new SqliteStore($this->db);
        $ring = function (string $time, bool $suspend = false) use ($store): int {
            $register = new Register($store, 1, new DateTimeImmutable($time));
            $page = $register->add('1');
            if ($suspend) {
                $register->suspend();

                return (int) $this->db->value('SELECT MAX(sale_id) FROM {sales}');
            }
            $register->add_payment('Cash', '200');

            return (int) $store->transaction(fn () => $register->complete())['sale_id_num'];
        };
        $sale = $ring('2026-10-25 09:00:00');
        $suspended = $ring('2026-10-25 09:05:00', true);
        $edit = new Sales_edit($this->db, $store, new Radiance\Pos\Shop($store->config()));
        $this->assertSame([], $edit->void($sale, 1, '2026-10-25 10:00:00', 'wrong_price', 'P120 not P112')['errors']);
        $register = new Register($store, 1, new DateTimeImmutable('2026-10-25 10:05:00'));
        $register->unsuspend($suspended);
        $store->transaction(fn () => $register->cancel());
        $rows = $this->log();
        $this->assertSame(['sale.completed', 'sale.suspended', 'sale.voided', 'sale.canceled'], array_column($rows, 'action'));
        $this->assertMatchesRegularExpression('/^POS ' . $sale . ' · 1 line · Cash \d+\.\d{2}$/u', $rows[0]['summary']);
        $this->assertSame('POS ' . $sale . ' · wrong_price: P120 not P112', $rows[2]['summary']);
        $this->assertSame(['status' => 0], json_decode($rows[2]['before_json'], true));
        $this->assertSame(['code' => 'wrong_price', 'text' => 'P120 not P112'], json_decode($rows[2]['after_json'], true)['reason']);
    }

    public function test_items_stock_cash_counts_machines_and_receivings_are_logged(): void
    {
        $items = new Item_store($this->db, 1);
        $this->assertNotNull($items->adjust(1, 1, '+5', 'over', 'counted'));
        $item = $items->item(1);
        $parsed = ['item' => ['name' => $item['name'], 'unit_price' => (int) $item['unit_price'] + 500, 'cost_price' => (int) $item['cost_price']], 'quantities' => [], 'taxes' => []];
        $items->save(1, $parsed, [1 => 'stock'], [], ['destination_tax' => true, 'comment' => '', 'picture' => null, 'remove_picture' => false]);
        (new Cashup_store($this->db))->open_for(1, 100000, '2026-10-25 08:00:00');
        $machine = (new Bir_machines($this->db))->save(null, ['name' => 'Counter 1', 'location_id' => 1, 'min' => 'MIN-1', 'serial_no' => 'SN-1', 'ptu_no' => '', 'ptu_date' => ''], '2026-10-25 08:00:00');
        (new Bir_machines($this->db))->save($machine, ['name' => 'Front', 'location_id' => 1, 'min' => 'MIN-1', 'serial_no' => 'SN-1', 'ptu_no' => 'PTU-1', 'ptu_date' => ''], '2026-10-25 08:10:00');
        $this->db->insert('receivings', ['receiving_id' => 5, 'receiving_time' => '2026-10-25 08:00:00', 'supplier_id' => null, 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => null]);
        $this->assertSame(1, (new Receivings_store($this->db))->delete([5], 1, '2026-10-25 09:00:00'));
        $rows = $this->log();
        $this->assertSame(['item.stock', 'item.price', 'cashup.opened', 'machine.saved', 'machine.saved', 'receiving.deleted'], array_column($rows, 'action'));
        $this->assertStringContainsString('→', $rows[0]['summary']);
        $this->assertSame(['unit_price' => (int) $item['unit_price']], json_decode($rows[1]['before_json'], true));
        $this->assertSame(['name' => 'Counter 1', 'ptu_no' => ''], array_intersect_key(json_decode($rows[4]['before_json'], true), ['name' => 1, 'ptu_no' => 1]));
        $this->assertSame(5, (int) json_decode($rows[5]['before_json'], true)['receiving']['receiving_id'], 'a deleted receiving is kept in the log');
    }

    public function test_customers_discount_codes_and_employees_permissions_are_logged(): void
    {
        [$db, $file] = rpos_people_test_shop('activity_people');
        try {
            $customers = new Customer_store($db);
            $person = People_rules::parse(['first_name' => 'Lola', 'last_name' => 'Santos', 'email' => ''], false)['person'];
            $base = ['consent' => 1, 'account_number' => null, 'tax_id' => '', 'company_name' => null, 'taxable' => 1, 'date' => '2026-10-22 09:00:00', 'employee_id' => 1];
            $id = $customers->save(null, $person, $base + ['discount' => 0, 'discount_type' => 0, 'discount_code' => '']);
            $customers->save($id, $person, $base + ['discount' => 2000, 'discount_type' => 0, 'discount_code' => 'SC']);
            $customers->save($id, $person, $base + ['discount' => 2000, 'discount_type' => 0, 'discount_code' => 'SC']);
            $employees = new Employee_store($db);
            $employees->save(4, ['first_name' => 'Johanna', 'last_name' => 'Maquirang'], ['username' => 'johanna'], ['sales' => 'home', 'sales_delete' => '--']);
            $rows = $this->log($db);
            $this->assertSame(['customer.discount', 'employee.saved'], array_column($rows, 'action'), 'a save that changes no code is not logged');
            $this->assertSame('Lola Santos · — → SC', $rows[0]['summary']);
            $this->assertSame('johanna · +sales_delete · −home, −sales_stock', $rows[1]['summary'], 'what was given and what was taken away');
            $this->assertStringNotContainsString('password', (string) $rows[1]['after_json'] === '' ? '' : implode(',', array_keys(json_decode($rows[1]['after_json'], true)['employee'])));
        } finally {
            rpos_catalogue_test_remove($file);
        }
    }

    // =========================================================================================================
    // The screen: modules/activity_log

    public function test_the_lists_filters_sql_and_csv(): void
    {
        $f = Activity_list::filters(['start_date' => '2026-10-25', 'end_date' => '2026-10-01', 'person' => '7', 'group' => 'sale', 'search' => 'POS'], '2026-10-31', [1, 7]);
        $this->assertSame(['start_date' => '2026-10-01', 'end_date' => '2026-10-25', 'person' => 7, 'group' => 'sale', 'search' => 'POS'], $f);
        $this->assertSame([null, null, '2026-10-31'], [Activity_list::filters(['person' => '99', 'group' => 'drop'], '2026-10-31', [1])['person'], Activity_list::filters(['group' => 'drop'], '2026-10-31', [1])['group'], Activity_list::filters(['start_date' => '31/10/2026'], '2026-10-31', [])['start_date']]);
        $this->assertSame(0, Activity_list::filters(['person' => '0'], '2026-10-31', [])['person'], 'nobody signed in');

        $_SESSION = ['rpos_person_id' => 1];
        Activity::log($this->db, 'sale.voided', 'sales', 3, 'POS 3 · duplicate');
        Activity::log($this->db, 'settings.saved', 'app_config', 'company', 'company: A → B');
        Activity::log($this->db, 'auth.failed', 'employees', '', '=HYPERLINK("x") · login_invalid_username_and_password', null, null, 0);
        $today = date('Y-m-d');
        [$sql, $params] = Activity_list::rows_sql(Activity_list::filters(['group' => 'sale'], $today, [1]), 10);
        $this->assertSame(['sale.voided'], array_column($this->db->select($sql, $params), 'action'));
        [$sql, $params] = Activity_list::rows_sql(Activity_list::filters(['person' => '0'], $today, [1]), 10);
        $this->assertSame(['auth.failed'], array_column($this->db->select($sql, $params), 'action'));
        [$sql, $params] = Activity_list::rows_sql(Activity_list::filters(['search' => 'company'], $today, [1]), 10);
        $this->assertSame(['settings.saved'], array_column($this->db->select($sql, $params), 'action'));
        [$sql, $params] = Activity_list::rows_sql(Activity_list::filters([], $today, [1]), 10);
        $rows = $this->db->select($sql, $params);
        $this->assertSame(['auth.failed', 'settings.saved', 'sale.voided'], array_column($rows, 'action'), 'newest first');
        $csv = Activity_list::csv($rows, static fn (string $a): string => strtoupper($a));
        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)));
        $this->assertSame(['activity_id', 'at', 'person_id', 'username', 'name', 'action', 'action_name', 'table', 'record', 'summary', 'before', 'after', 'ip', 'device', 'machine'], $lines[0]);
        $this->assertSame("'=HYPERLINK(\"x\") · login_invalid_username_and_password", $lines[1][9], 'a typed formula stays text');
        $this->assertSame(['sale.voided', 'SALE.VOIDED', 'sales', '3', 'super'], [$lines[3][5], $lines[3][6], $lines[3][7], $lines[3][8], $lines[3][3]]);
        $this->assertSame('-12.00', Activity_list::cell('-12.00'), 'a number stays a number');

        $this->assertSame('Chrome · Android', Activity_list::device('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36'));
        $this->assertSame('Safari · iOS', Activity_list::device('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('cli', Activity_list::device('cli'));
        $this->assertSame('<a href="http://shop.test/demo/sales/receipt/3" target="_blank" rel="noopener">POS 3</a>', Activity_list::record_html(['what_table' => 'sales', 'what_id' => '3']));
        $this->assertSame(['sale', 'other'], [Activity_list::group_of('sale.voided'), Activity_list::group_of('mystery.thing')]);
        $this->assertSame('mystery.thing', Activity_list::label_key('mystery.thing'));
        // the list's query (modules/table) reads the same rows
        $query = new Table_query(Activity_list::spec(Activity_list::filters([], $today, [1])));
        [$sql, $params] = $query->rows_sql(Table_query::clamp($query->state([], 25), 3));
        $this->assertCount(3, $this->db->select($sql, $params));
    }

    public function test_the_screen_is_for_managers_and_has_no_way_to_change_a_row(): void
    {
        $controller = (string) file_get_contents(dirname(__DIR__) . '/modules/activity_log/Activity_log.php');
        $this->assertStringContainsString("Grants::has_module(\$this->db, \$this->person_id, 'config') || \\Radiance\\Support::is(\$this->db, \$this->person_id)", $controller);
        preg_match_all('/public function ([a-z_]+)\(/', $controller, $m);
        $this->assertSame(['index', 'search', 'print', 'csv'], $m[1], 'read-only: no address saves, changes or removes anything');
        $this->assertStringContainsString("'activity.printed'", $controller);
        $this->assertStringContainsString("'activity.exported'", $controller);
    }

    // =========================================================================================================
    // Migration 0014 on a shop that already has voids

    public function test_old_voids_still_read_after_0014(): void
    {
        $file = sys_get_temp_dir() . '/rpos-old-voids-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('old_voids' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        try {
            $tables = array_keys(require dirname(__DIR__) . '/core/schema_map.php');
            $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
            $db->pdo()->exec($prefixed((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql')));
            foreach (['0009_discount_buyers.sql', '0010_machines.sql'] as $migration) {
                $db->pdo()->exec($prefixed((string) file_get_contents(dirname(__DIR__) . '/migrations/' . $migration)));
            }
            $db->insert('people', ['person_id' => 1, 'first_name' => 'Ana', 'last_name' => 'Cruz', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => 'ana', 'password' => 'x', 'person_id' => 1, 'deleted' => 0, 'hash_version' => 2]);
            $db->insert('sales', ['sale_id' => 9, 'sale_time' => '2026-10-24 10:00:00', 'customer_id' => null, 'employee_id' => 1, 'comment' => 'as rung', 'sale_status' => 2, 'sale_type' => 0]);
            $db->insert('rpos_voids', ['sale_id' => 9, 'was_status' => 0, 'voided_at' => '2026-10-24 11:00:00', 'voided_by' => 1]);
            $before = $db->select('SELECT * FROM {sales}');
            $this->assertFalse(Voids::has_reasons($db));
            $this->assertNull(Voids::latest($db, 9)['reason_code']);

            $db->pdo()->exec($prefixed((string) file_get_contents(dirname(__DIR__) . '/migrations/0014_void_reasons.sql')));
            $fresh = Db::connect('old_voids_again' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file]);
            $void = Voids::latest($fresh, 9);
            $this->assertSame([9, '2026-10-24 11:00:00', 'Ana Cruz', null, ''], [$void['sale_id'], $void['voided_at'], $void['voided_by_name'], $void['reason_code'], $void['reason_text']]);
            $this->assertSame($before, $fresh->select('SELECT * FROM {sales}'), 'no row of an old sale was touched');
            $this->assertTrue(Activity::ready($fresh));
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }
}

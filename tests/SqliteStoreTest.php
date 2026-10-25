<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Receiving;
use Radiance\Pos\Register;
use Radiance\Pos\RegisterState;
use Radiance\Pos\SqliteStore;

require_once __DIR__ . '/golden/GoldenReplay.php';

/**
 * The money engine on the shop's real file: golden scenarios (tests/golden) played through Register + SqliteStore
 * on a fresh SQLite file built from migrations/0001_ospos_schema.sql and the scenario's shop (the same seed the
 * golden replay builds, plus the cashier as an employee, which the file's foreign keys require). What every page
 * showed, the reprints, the takings and, at the end, every saved row of every table the fixture lists (each column
 * at its own scale) must match what RadOSPOS saved. The register's sale is also carried between the steps the way
 * the web register carries it (RegisterState, through text), and the writes run in the store's transaction as the
 * controller runs them.
 *
 * By default a sample: the first three scenarios of every family (all 19). RPOS_SQLITE_ALL=1 plays all 395.
 */
final class SqliteStoreTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scenarios(): array
    {
        $all = getenv('RPOS_SQLITE_ALL') === '1';
        $per_family = [];
        $out = [];
        foreach (GoldenReplay::ids() as $id) {
            $family = explode('-', $id)[0];
            $per_family[$family] = ($per_family[$family] ?? 0) + 1;
            if ($all || $per_family[$family] <= 3) {
                $out[$id] = [$id];
            }
        }

        return $out;
    }

    public function test_the_sample_covers_every_family(): void
    {
        $families = [];
        foreach (array_keys(self::scenarios()) as $id) {
            $families[explode('-', $id)[0]] = true;
        }
        $this->assertGreaterThanOrEqual(19, count($families));
    }

    #[DataProvider('scenarios')]
    public function test_the_shop_file_saves_what_ospos_saved(string $id): void
    {
        $diffs = SqliteGoldenReplay::run($id);
        $this->assertSame([], $diffs, "$id on SQLite differs from RadOSPOS:\n  " . implode("\n  ", array_slice($diffs, 0, 12)));
    }

    public function test_two_registers_never_share_an_invoice_number(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'numbers');
        $store = new SqliteStore($db);
        SqliteGoldenReplay::seed_basic($db);
        $db->exec("UPDATE {app_config} SET `value` = '1' WHERE `key` = 'invoice_enable'");
        $db->exec("UPDATE {app_config} SET `value` = 'INV{ISEQ:4}' WHERE `key` = 'sales_invoice_format'");
        $now = new DateTimeImmutable('2026-10-21 10:00:00');
        $a = new Register($store, 1, $now);
        $b = new Register($store, 1, $now);
        foreach ([$a, $b] as $register) {
            $register->change_mode('sale_invoice');
            $register->select_customer('101');
            $register->add('1');
            $register->add_payment('Cash', '200');
        }
        $first = $store->transaction(fn () => $a->complete());
        $second = $store->transaction(fn () => $b->complete());
        $this->assertSame('INV0001', $first['invoice_number']);
        $this->assertSame('INV0002', $second['invoice_number']);
        $this->assertSame('2', $store->config()['last_used_invoice_number']);
        SqliteGoldenReplay::remove($file);
    }

    public function test_a_refused_value_undoes_the_whole_sale_and_nothing_else(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'refused');
        $store = new SqliteStore($db);
        SqliteGoldenReplay::seed_basic($db);
        $register = new Register($store, 1, new DateTimeImmutable('2026-10-21 10:00:00'));
        $register->add('1');
        $register->edit_item(1, ['price' => '99999999999999', 'quantity' => '10', 'discount' => '0', 'description' => '', 'serialnumber' => '']);
        $register->add_payment('Cash', '99999999999999');
        $this->assertNull($store->transaction(fn () => $register->complete()));
        foreach (['sales', 'sales_items', 'sales_payments', 'inventory'] as $table) {
            $this->assertSame([], $store->rows($table), "$table after a refused sale");
        }
        $this->assertSame(100000, $store->rows('item_quantities', ['item_id' => 1])[0]['quantity']);
        SqliteGoldenReplay::remove($file);
    }

    public function test_the_item_lookup_finds_what_the_memory_store_finds(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'find');
        $store = new SqliteStore($db);
        SqliteGoldenReplay::seed_basic($db);
        // item 1 and 2 from the seed (no number); numbers that are other items' ids, padded, in another case, deleted, shared
        $items = [10 => ['2', 0], 11 => ['ABC-1 ', 0], 12 => ['abc-1', 0], 13 => ['0042', 0], 14 => ['77', 1], 15 => ['77', 0], 16 => ['4800016123456', 1],
            17 => ['4800016123456', 0], 18 => [null, 1], 19 => ['10', 0], 20 => ['100%', 0], 21 => ['1_0', 0]];
        foreach ($items as $id => [$number, $deleted]) {
            $db->insert('items', ['name' => "Item $id", 'category' => 'Test', 'item_number' => $number, 'description' => '', 'cost_price' => 100, 'unit_price' => 200,
                'item_id' => $id, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => $deleted, 'hsn_code' => '']);
        }
        $memory = new MemoryStore(SqliteGoldenReplay::dump($db));
        foreach (['1', '2', '10', '11', '14', '18', '77', 'abc-1', 'ABC-1', 'abc-1   ', '0042', '42', '4800016123456', '100%', '100', '1_0', '1x0', '999', '', ' ', 'ABC'] as $text) {
            foreach ([false, true] as $deleted) {
                $this->assertSame($memory->find_item($text, $deleted)['item_id'] ?? null, $store->find_item($text, $deleted)['item_id'] ?? null, "find_item('$text', " . var_export($deleted, true) . ')');
                $this->assertSame($memory->receivable_item_id($text, $deleted), $store->receivable_item_id($text, $deleted), "receivable_item_id('$text', " . var_export($deleted, true) . ')');
            }
        }
        $this->assertSame($memory->find_item('2', false), $store->find_item('2', false), 'the whole row');
        SqliteGoldenReplay::remove($file);
    }

    public function test_the_customer_total_is_one_sum_with_the_rows_of_the_loop(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'paid');
        $store = new SqliteStore($db);
        SqliteGoldenReplay::seed_basic($db);
        $db->insert('people', ['first_name' => 'Other', 'last_name' => '102', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => 102]);
        $db->insert('customers', ['person_id' => 102, 'taxable' => 1, 'tax_id' => '', 'discount' => 0, 'discount_type' => 0, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
        // sale => [customer, status, has a line, payments [amount, refund] in centavos]
        $sales = [
            1 => [101, 0, true, [[11200, 0], [5000, 3800]]],   // counted: 112.00 + (50.00 - 38.00)
            2 => [101, 0, false, [[9900, 0]]],                 // no item line: not counted
            3 => [101, 1, true, [[7000, 0]]],                  // suspended: not counted
            4 => [101, 2, true, [[6000, 0]]],                  // canceled: not counted
            5 => [102, 0, true, [[123456, 0]]],                // another customer
            6 => [101, 0, true, []],                           // no payment
            7 => [101, 0, true, [[-30000, 0], [1, 0]]],        // a return: negative
        ];
        foreach ($sales as $id => [$customer, $status, $line, $payments]) {
            $db->insert('sales', ['sale_time' => '2026-10-0' . $id . ' 10:00:00', 'customer_id' => $customer, 'employee_id' => 1, 'sale_id' => $id, 'sale_status' => $status, 'sale_type' => 0]);
            if ($line) {
                $db->insert('sales_items', ['sale_id' => $id, 'item_id' => 1, 'line' => 1, 'quantity_purchased' => 1000, 'item_cost_price' => 6000, 'item_unit_price' => 11200, 'discount' => 0, 'item_location' => 1]);
            }
            foreach ($payments as [$amount, $refund]) {
                $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => 'Cash', 'payment_amount' => $amount, 'cash_refund' => $refund, 'employee_id' => 1, 'payment_time' => '2026-10-01 10:00:00']);
            }
        }
        $memory = new MemoryStore(SqliteGoldenReplay::dump($db));
        foreach ([101 => '-175.99', 102 => '1234.56', 103 => null] as $customer => $expected) {
            $sql = $store->customer_paid($customer);
            $loop = $memory->customer_paid($customer);
            $this->assertSame($expected, $sql?->text(2), "customer $customer");
            $this->assertEquals($loop, $sql, "customer $customer: the SQL sum is the loop's Num");
        }
        $this->assertSame('0', (new \Radiance\Pos\Takings(new \Radiance\Pos\Shop($store->config()), $store))->customer_total(103)->text());
        SqliteGoldenReplay::remove($file);
    }

    public function test_the_sale_survives_the_session_as_text(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'state');
        $store = new SqliteStore($db);
        SqliteGoldenReplay::seed_basic($db);
        $now = new DateTimeImmutable('2026-10-21 10:00:00');
        $register = new Register($store, 1, $now);
        $register->select_customer('101');
        $register->add('1');
        $register->add_payment('Cash', '50');
        $saved = RegisterState::save($register);

        $again = new Register($store, 1, $now);
        $this->assertTrue(RegisterState::load($again, $saved));
        $page = $again->index();
        $this->assertSame(101, $page['customer_id']);
        $this->assertCount(1, $page['lines']);
        $this->assertSame('50', $page['payments_total']->text());

        // a tampered or foreign value starts a fresh sale instead of loading it
        $this->assertFalse(RegisterState::load(new Register($store, 1, $now), 'O:8:"stdClass":0:{}'));
        $this->assertFalse(RegisterState::load(new Register($store, 1, $now), str_replace('i:101;', 's:3:"101";', $saved)));
        SqliteGoldenReplay::remove($file);
    }
}

/**
 * GoldenReplay's own seed and comparisons (bound to its private scope), with the shop moved into a SQLite file and
 * the steps played on a Register over SqliteStore.
 */
final class SqliteGoldenReplay
{
    /** The writes the web register runs inside one store transaction (modules/sales) */
    public const WRITES = ['complete', 'suspend', 'cancel', 'delete_sale', 'recv_complete'];

    public static function run(string $id): array
    {
        $replay = Closure::bind(fn (string $id) => new GoldenReplay($id), null, GoldenReplay::class)($id);
        $file = self::fresh_file();
        $db = self::connect($file, 'golden');
        $play = Closure::bind(function () use ($db): array {
            $this->seed();
            $memory = $this->store;
            SqliteGoldenReplay::copy_shop($db, $memory->dump());
            $store = new SqliteStore($db);
            $baseline = json_decode((string) file_get_contents(GoldenReplay::dir() . '/harness/baseline.json'), true);
            $config = array_merge($baseline['config'], $this->scenario['config'] ?? [], $this->fixture['effective']['config']);
            $now = new \DateTimeImmutable(($this->fixture['clock']['recorded'] ?? '2026-10-21') . ' 10:00:00', new \DateTimeZone($config['timezone'] ?? 'Asia/Manila'));
            $register = new Register($store, 1, $now);
            $this->receiving = new Receiving($store, 1, $now);
            $state = null;
            $sales_open = false;
            $recv_open = false;
            foreach ($this->fixture['steps'] as $index => $step) {
                $op = $step['op'];
                $input = $step['input'];
                $is_recv = str_starts_with($op, 'recv_');
                // each request gets a new register with the sale carried as the session carries it
                $register = new Register($store, 1, $now);
                RegisterState::load($register, $state);
                $this->register = $register;
                if (!$is_recv && !$sales_open) {
                    $register->index();
                    $sales_open = true;
                }
                if ($is_recv && !$recv_open) {
                    $this->receiving->index();
                    $recv_open = true;
                }
                if (isset($step['ui_blocked'])) {
                    $state = RegisterState::save($register);
                    continue;
                }
                $post = (array) ($step['request']['post'] ?? []);
                $action = function () use ($op, $input, $post, $step, $register) {
                    switch ($op) {
                        case 'mode': return $register->change_mode($post['mode']);
                        case 'customer': return $register->select_customer((string) $post['customer']);
                        case 'remove_customer': return $register->remove_customer();
                        case 'add':
                            $page = null;
                            foreach ($step['requests'] ?? [$step['request']] as $request) {
                                $page = $register->add((string) $request['post']['item']);
                            }

                            return $page;
                        case 'edit': return $register->edit_item((int) $input['line'], $post);
                        case 'delete_item': return $register->delete_item((int) $input['line']);
                        case 'pay': return $register->add_payment((string) $post['payment_type'], (string) $post['amount_tendered']);
                        case 'delete_payment': return $register->delete_payment((string) $input['type']);
                        case 'comment': return $register->set_comment((string) $post['comment']);
                        case 'invoice_number': return $register->set_invoice_number($post['sales_invoice_number'] ?? null);
                        case 'price_work_orders': return $register->set_price_work_orders($post['price_work_orders'] ?? null);
                        case 'payment_type': return $register->set_payment_type($post['selected_payment_type'] ?? null);
                        case 'complete':
                            GoldenReplay::type_buyer_id($register);

                            return $register->complete();
                        case 'suspend': return $register->suspend();
                        case 'unsuspend': return $register->unsuspend((int) $post['suspended_sale_id']);
                        case 'cancel': return $register->cancel();
                        case 'delete_sale': return $register->delete_sale((int) $input['sale']);
                        case 'recv_mode': return $this->receiving->change_mode((string) $post['mode']);
                        case 'recv_supplier': return $this->receiving->select_supplier((string) $post['supplier']);
                        case 'recv_add': return $this->receiving->add((string) $post['item']);
                        case 'recv_edit': return $this->receiving->edit_item((int) $input['line'], $post);
                        case 'recv_complete': return $this->receiving->complete($post['payment_type'] ?? null, $post['amount_tendered'] ?? null);
                    }
                    throw new \RuntimeException("unknown op $op");
                };
                $page = in_array($op, SqliteGoldenReplay::WRITES, true) ? $store->transaction($action) : $action();
                $state = RegisterState::save($register);
                $where = "steps/$index($op)";
                $this->compare_page($step['page'] ?? null, $page, "$where/page");
                if (isset($step['reprint'])) {
                    $sale_id = (int) $step['reprint']['sale_id_num'];
                    $this->compare_page($step['reprint'], $register->receipt($sale_id), "$where/reprint");
                    $this->compare_takings($step['takings'], $register->takings($sale_id), "$where/takings");
                }
                if ($op === 'complete' || $op === 'cancel') {
                    $sales_open = false;
                }
                if ($op === 'recv_complete') {
                    $recv_open = false;
                }
            }
            // the comparison reads a MemoryStore: the file's rows, exactly as stored
            $this->store = new MemoryStore(SqliteGoldenReplay::dump($db));
            $this->compare_db();

            return $this->diffs;
        }, $replay, GoldenReplay::class);
        try {
            return $play();
        } catch (\Throwable $e) {
            return ['exception: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()];
        } finally {
            self::remove($file);
        }
    }

    public static function fresh_file(): string
    {
        return sys_get_temp_dir() . '/rpos-sqlitestore-' . bin2hex(random_bytes(5)) . '.sqlite';
    }

    public static function remove(string $file): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($file . $suffix);
        }
    }

    /** A new shop file from the migration (tables named with DB_PREFIX when the tests define one) */
    public static function connect(string $file, string $group): Db
    {
        $db = Db::connect($group . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0001_ospos_schema.sql');
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        if ($prefix !== '') {
            $tables = array_merge(array_keys(require dirname(__DIR__) . '/core/schema_map.php'), ['rpos_migrations']);
            $sql = (string) preg_replace_callback('/"([a-z0-9_]+)"/', fn ($m) => in_array($m[1], $tables, true) ? '"' . $prefix . $m[1] . '"' : $m[0], $sql);
        }
        $db->pdo()->exec($sql);
        // radiance-pos's own tables the register writes (the special-discount buyers, migrations/0009)
        rpos_test_live_tables($db);

        return $db;
    }

    /** The seeded shop's rows (MemoryStore::dump(), as stored) into the file, parents first, plus the cashier */
    public static function copy_shop(Db $db, array $tables): void
    {
        $db->transaction(function (Db $db) use ($tables): void {
            $order = array_keys(require dirname(__DIR__) . '/core/schema_map.php');
            foreach ($order as $table) {
                if ($table === 'employees') {
                    $db->insert('people', ['first_name' => 'Golden', 'last_name' => 'Cashier', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => 1]);
                    $db->insert('employees', ['username' => 'golden', 'password' => '', 'person_id' => 1, 'deleted' => 0, 'hash_version' => 2]);
                }
                foreach ($tables[$table] ?? [] as $row) {
                    $db->insert($table, $row);
                }
            }
        });
    }

    /** Every table of the file, rows as stored, in the file's order */
    public static function dump(Db $db): array
    {
        $out = [];
        foreach (array_keys(require dirname(__DIR__) . '/core/schema_map.php') as $table) {
            $rows = $db->select('SELECT * FROM {' . $table . '} ORDER BY rowid');
            if ($rows !== []) {
                $out[$table] = $rows;
            }
        }

        return $out;
    }

    /** A small shop for the unit tests: destination VAT 12% included, two items, a customer, the cashier */
    public static function seed_basic(Db $db): void
    {
        $store = new MemoryStore();
        foreach (['tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2', 'cash_rounding_code' => '1',
            'currency_symbol' => '₱', 'thousands_separator' => '1', 'sales_invoice_format' => '{CO}', 'invoice_enable' => '0',
            'default_sales_discount' => '0', 'default_sales_discount_type' => '0', 'line_sequence' => '', 'last_used_invoice_number' => '0'] as $key => $value) {
            $store->seed('app_config', ['key' => $key, 'value' => $value]);
        }
        $store->seed('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $store->seed('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $store->seed('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $store->seed('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => '12', 'tax_rounding_code' => 1]);
        $store->seed('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
        foreach ([1 => '112.00', 2 => '300.00'] as $id => $price) {
            $store->seed('items', ['name' => "Item $id", 'category' => 'Test', 'description' => '', 'cost_price' => '60.00', 'unit_price' => $price,
                'item_id' => $id, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '']);
            $store->seed('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => '100']);
        }
        $store->seed('people', ['first_name' => 'Customer', 'last_name' => '101', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => 101]);
        $store->seed('customers', ['person_id' => 101, 'taxable' => 1, 'tax_id' => '', 'discount' => '0', 'discount_type' => 0, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
        self::copy_shop($db, $store->dump());
    }
}

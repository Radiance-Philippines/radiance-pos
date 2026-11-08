<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Register;
use Radiance\Pos\Schema;
use Radiance\Pos\SqliteStore;

/*
 * modules/taxes Tax_store on a real SQLite shop file built from migrations/0001_schema.sql (with the tests'
 * shop_ prefix): the three tabs' saves (by id, a removed code brought back, what is in use is never removed), the tax
 * rates, and the proof that a tax rate saved by this screen charges at the register (core/Pos Register on SqliteStore)
 * exactly what the same rate written the way the shops' data has it charges.
 */
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/taxes/Tax_rules.php';
require_once __DIR__ . '/../modules/taxes/Tax_store.php';

if (!function_exists('rpos_catalogue_test_shop')) {
    /**
     * A shop file with the shop's tables (prefixed shop_), the shop's money settings (destination-based VAT 12%, prices
     * without tax), the cashier (person 1), one stock location, three items (two standard with VAT, one kit-type item)
     * with stock, and the tax rows a copied shop has: code 1 DEFAULT, category 1 VAT, jurisdiction 1 Philippines,
     * rate 1 (12%, Half Up)
     * @return array{0: Db, 1: string}
     */
    function rpos_catalogue_test_shop(string $group): array
    {
        $file = sys_get_temp_dir() . '/rpos-catalogue-' . bin2hex(random_bytes(4)) . '.sqlite';
        $GLOBALS['rpos_catalogue_groups'][$file] = $group . bin2hex(random_bytes(3));
        $db = Db::connect($GLOBALS['rpos_catalogue_groups'][$file], ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_merge(array_keys(require __DIR__ . '/../core/schema_map.php'), ['rpos_migrations']);
        $sql = preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql'));
        $db->pdo()->exec($sql);
        $config = [
            'tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'default_tax_jurisdiction' => '1', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0',
            'cash_decimals' => '2', 'cash_rounding_code' => '1', 'currency_symbol' => '₱', 'thousands_separator' => '1',
            'sales_invoice_format' => '{CO}', 'invoice_enable' => '0', 'default_sales_discount' => '0',
            'default_sales_discount_type' => '0', 'line_sequence' => '', 'last_used_invoice_number' => '0',
            'number_locale' => 'en_PH', 'dateformat' => 'm/d/Y', 'timezone' => 'Asia/Manila', 'allow_duplicate_barcodes' => '0',
        ];
        $db->transaction(function (Db $db) use ($config): void {
            foreach ($config as $key => $value) {
                $db->insert('app_config', ['key' => $key, 'value' => $value]);
            }
            $db->insert('people', ['person_id' => 1, 'first_name' => 'Test', 'last_name' => 'Cashier', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => 'super', 'password' => 'x', 'person_id' => 1, 'deleted' => 0, 'hash_version' => 2]);
            $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
            $db->insert('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
            $db->insert('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
            $db->insert('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
            $db->insert('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => 120000, 'tax_rounding_code' => 1]);
            $items = [
                1 => ['Biogesic', 475, 650, 0, 0, 1],
                2 => ['Neozep', 600, 799, 0, 0, 1],
                3 => ['Flu Care Kit', 0, 2000, 1, 0, 1],
                4 => ['Vitamin C (no stock)', 1000, 1525, 0, 1, 1],
            ];
            foreach ($items as $id => [$name, $cost, $price, $type, $stock_type, $category]) {
                $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MEDICINE', 'description' => '', 'cost_price' => $cost, 'unit_price' => $price,
                    'item_type' => $type, 'stock_type' => $stock_type, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => $category, 'hsn_code' => '']);
                $db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 100000]);
            }
        });
        \Radiance\AppConfig::set_all($config);

        return [$db, $file];
    }

    function rpos_catalogue_test_remove(string $file): void
    {
        // its connection closed first: a full run otherwise kept every removed file open (out of handles at 1024)
        if (isset($GLOBALS['rpos_catalogue_groups'][$file])) {
            Db::disconnect($GLOBALS['rpos_catalogue_groups'][$file]);
            unset($GLOBALS['rpos_catalogue_groups'][$file]);
        }
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($file . $suffix);
        }
    }

    /**
     * Ring a sale on the shop's file through the money engine: each [item, quantity] added, paid in exact cash,
     * completed; returns what the page showed before Complete and every row the sale wrote (ids and times left out)
     * @param list<array{0: string, 1: string}> $lines
     */
    function rpos_catalogue_ring(Db $db, array $lines): array
    {
        $store = new SqliteStore($db);
        $register = new Register($store, 1, new DateTimeImmutable('2026-10-22 10:00:00'));
        foreach ($lines as $i => [$item, $quantity]) {
            $register->add($item);
            if ($quantity !== '1') {
                $page = $register->index();
                $line = end($page['lines']);
                $register->edit_item((int) $line['line'], ['price' => $line['price']->text(), 'quantity' => $quantity, 'discount' => $line['discount']->text(), 'discount_type' => (string) $line['discount_type'], 'description' => '', 'serialnumber' => '']);
            }
        }
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        $shown = $register->index();
        $sale = $store->transaction(fn () => $register->complete());
        $saved = [];
        foreach (['sales_items', 'sales_items_taxes', 'sales_taxes', 'sales_payments'] as $table) {
            $saved[$table] = array_map(static function (array $row): array {
                unset($row['sale_id'], $row['sales_taxes_id'], $row['payment_id'], $row['payment_time']);

                return $row;
            }, $db->select('SELECT * FROM {' . $table . '} ORDER BY rowid'));
        }

        return ['display' => $shown['display'], 'taxes' => $shown['taxes'], 'lines' => $shown['lines'], 'saved' => $saved, 'complete' => $sale !== null];
    }
}

final class TaxesStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Tax_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'taxes', 'enum', 'sales', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('taxes_store');
        $this->store = new Tax_store($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function codes(): array
    {
        return $this->db->select('SELECT tax_code_id, tax_code, tax_code_name, deleted FROM {tax_codes} ORDER BY tax_code_id');
    }

    public function test_a_renamed_tax_code_keeps_its_id_so_its_rates_stay(): void
    {
        $rows = Tax_rules::code_rows(['tax_code' => ['VAT12'], 'tax_code_name' => ['default'], 'city' => [''], 'state' => [''], 'tax_code_id' => ['1']])['rows'];
        $this->assertSame([], $this->store->save_codes($rows));
        $this->assertSame([['tax_code_id' => 1, 'tax_code' => 'VAT12', 'tax_code_name' => 'default', 'deleted' => 0]], $this->codes());
        $this->assertSame(1, (int) $this->db->value('SELECT rate_tax_code_id FROM {tax_rates} WHERE tax_rate_id = 1'));
    }

    public function test_an_unused_code_is_removed_and_a_new_row_with_its_code_brings_it_back(): void
    {
        $this->db->insert('tax_codes', ['tax_code_id' => 2, 'tax_code' => 'EVAT', 'tax_code_name' => 'Expanded', 'city' => '', 'state' => '', 'deleted' => 0]);
        $keep_default = ['tax_code' => ['DEFAULT'], 'tax_code_name' => ['default'], 'city' => [''], 'state' => [''], 'tax_code_id' => ['1']];
        $this->assertSame([], $this->store->save_codes(Tax_rules::code_rows($keep_default)['rows']));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {tax_codes} WHERE tax_code_id = 2'));

        // a new row (-1) typed "evat " is the removed EVAT again (Tax_code::exists looked among removed rows too)
        $again = ['tax_code' => ['evat ', 'DEFAULT'], 'tax_code_name' => ['Expanded VAT', 'default'], 'city' => ['', ''], 'state' => ['', ''], 'tax_code_id' => ['-1', '1']];
        $this->assertSame([], $this->store->save_codes(Tax_rules::code_rows($again)['rows']));
        $this->assertSame([
            ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'deleted' => 0],
            ['tax_code_id' => 2, 'tax_code' => 'evat ', 'tax_code_name' => 'Expanded VAT', 'deleted' => 0],
        ], $this->codes());
    }

    public function test_a_code_in_use_is_never_removed_and_nothing_is_saved(): void
    {
        $this->db->insert('tax_codes', ['tax_code_id' => 2, 'tax_code' => 'EVAT', 'tax_code_name' => 'Expanded', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->db->insert('tax_codes', ['tax_code_id' => 3, 'tax_code' => 'CUST', 'tax_code_name' => 'Customers', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->db->insert('people', ['person_id' => 101, 'first_name' => 'A', 'last_name' => 'Customer', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('customers', ['person_id' => 101, 'taxable' => 1, 'tax_id' => '', 'discount' => 0, 'discount_type' => 0, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1, 'sales_tax_code_id' => 3]);
        // only EVAT posted: DEFAULT (a rate's and the shop's default) and CUST (a customer's) are in use
        $rows = Tax_rules::code_rows(['tax_code' => ['EVAT2'], 'tax_code_name' => ['x'], 'city' => [''], 'state' => [''], 'tax_code_id' => ['2']])['rows'];
        $this->assertSame([1 => 'DEFAULT', 3 => 'CUST'], $this->store->save_codes($rows));
        $this->assertSame('EVAT', $this->db->value('SELECT tax_code FROM {tax_codes} WHERE tax_code_id = 2'));
        $this->assertSame(0, (int) $this->db->value('SELECT SUM(deleted) FROM {tax_codes}'));
        $this->assertSame([1], $this->store->codes_in_use([1, 2]));
    }

    public function test_a_category_used_by_an_item_a_rate_or_the_default_stays(): void
    {
        $this->db->insert('tax_categories', ['tax_category_id' => 2, 'tax_category' => 'ZERO', 'tax_group_sequence' => 20, 'deleted' => 0]);
        $this->db->insert('tax_categories', ['tax_category_id' => 3, 'tax_category' => 'ITEMS', 'tax_group_sequence' => 30, 'deleted' => 0]);
        $this->db->exec('UPDATE {items} SET tax_category_id = 3 WHERE item_id = 4');
        $this->assertSame([1, 3], $this->store->categories_in_use([1, 2, 3]));
        $only_zero = Tax_rules::category_rows(['tax_category' => ['ZERO'], 'tax_group_sequence' => ['20'], 'tax_category_id' => ['2']])['rows'];
        $this->assertSame([1 => 'VAT', 3 => 'ITEMS'], $this->store->save_categories($only_zero));

        // an item that is deleted does not hold it
        $this->db->exec('UPDATE {items} SET deleted = 1 WHERE item_id = 4');
        $keep_vat = Tax_rules::category_rows(['tax_category' => ['VAT', 'NEW'], 'tax_group_sequence' => ['10', '40'], 'tax_category_id' => ['1', '-1']])['rows'];
        $this->assertSame([], $this->store->save_categories($keep_vat));
        $this->assertSame(
            [[1, 'VAT', 10, 0], [2, 'ZERO', 20, 1], [3, 'ITEMS', 30, 1], [4, 'NEW', 40, 0]],
            array_map(static fn (array $r): array => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, array_values($r)), $this->db->select('SELECT tax_category_id, tax_category, tax_group_sequence, deleted FROM {tax_categories} ORDER BY tax_category_id'))
        );
    }

    public function test_a_jurisdiction_in_use_stays_and_a_new_one_is_added(): void
    {
        $post = ['jurisdiction_name' => ['Manila'], 'tax_group' => ['LGU'], 'tax_type' => ['1'], 'reporting_authority' => ['City'], 'tax_group_sequence' => ['20'], 'cascade_sequence' => ['2'], 'jurisdiction_id' => ['-1']];
        $parsed = Tax_rules::jurisdiction_rows($post, $this->store->tax_groups());
        $this->assertSame([1 => 'Philippines'], $this->store->save_jurisdictions($parsed['rows']));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {tax_jurisdictions}'));

        $post = ['jurisdiction_name' => ['Philippines', 'Manila'], 'tax_group' => ['VAT', 'LGU'], 'tax_type' => ['0', '1'], 'reporting_authority' => ['BIR', 'City'], 'tax_group_sequence' => ['10', '20'], 'cascade_sequence' => ['1', '2'], 'jurisdiction_id' => ['1', '-1']];
        $this->assertSame([], $this->store->save_jurisdictions(Tax_rules::jurisdiction_rows($post, $this->store->tax_groups())['rows']));
        $this->assertSame(['jurisdiction_name' => 'Manila', 'tax_group' => 'LGU', 'tax_type' => 1, 'reporting_authority' => 'City', 'tax_group_sequence' => 20, 'cascade_sequence' => 2, 'deleted' => 0],
            $this->db->row('SELECT jurisdiction_name, tax_group, tax_type, reporting_authority, tax_group_sequence, cascade_sequence, deleted FROM {tax_jurisdictions} WHERE jurisdiction_id = 2'));
    }

    public function test_tax_rates_are_saved_updated_deleted_and_never_twice(): void
    {
        $rate = ['rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => 125000, 'tax_rounding_code' => 3];
        $this->assertNull($this->store->save_rate(null, $rate), 'a second rate for the same code, category and jurisdiction');
        $this->assertSame(1, $this->store->save_rate(1, $rate));
        $this->assertSame(['tax_rate' => 125000, 'tax_rounding_code' => 3], $this->db->row('SELECT tax_rate, tax_rounding_code FROM {tax_rates} WHERE tax_rate_id = 1'));
        // an id that is not there is a new rate (Tax::save)
        $this->db->insert('tax_categories', ['tax_category_id' => 2, 'tax_category' => 'ZERO', 'tax_group_sequence' => 20, 'deleted' => 0]);
        $new = $this->store->save_rate(99, ['rate_tax_category_id' => 2] + $rate);
        $this->assertSame(2, $new);
        $this->assertSame('default', $this->store->rate(2)['tax_code_name']);
        $this->assertSame(1, $this->store->delete_rates([2, 0, -3]));
        $this->assertNull($this->store->rate(2));
    }

    /**
     * The proof: the same rates saved through the Taxes screen's rules and store (shop A) and
     * written the way the shops' data has them (shop B: Tax::save inserts the posted fields and parse_tax()'s float, MySQL keeps DECIMAL(15,4);
     * Tax_jurisdiction::save the posted text) hold the same rows and ring the same sale to the centavo.
     */
    public function test_a_rate_saved_here_charges_what_the_same_stored_rate_charges(): void
    {
        [$stored, $stored_file] = rpos_catalogue_test_shop('taxes_stored');
        try {
            foreach ([['12.5', '3', '2.75', '5'], ['12', '1', '1.5', '6'], ['7.25', '7', '0.5', '2']] as [$vat, $vat_rounding, $lgu, $lgu_rounding]) {
                // shop A: the screens
                $post = ['jurisdiction_name' => ['Philippines', 'Manila'], 'tax_group' => ['VAT', 'LGU'], 'tax_type' => ['0', '1'], 'reporting_authority' => ['BIR', 'City'], 'tax_group_sequence' => ['10', '20'], 'cascade_sequence' => ['1', '2'], 'jurisdiction_id' => ['1', (string) ($this->db->value('SELECT jurisdiction_id FROM {tax_jurisdictions} WHERE tax_group = :g', ['g' => 'LGU']) ?? '-1')]];
                $parsed = Tax_rules::jurisdiction_rows($post, $this->store->tax_groups());
                $this->assertSame([], $parsed['errors']);
                $this->assertSame([], $this->store->save_jurisdictions($parsed['rows']));
                $context = ['codes' => [1 => 'default'], 'categories' => [1 => 'VAT'], 'jurisdictions' => [1 => 'Philippines', 2 => 'Manila'], 'locale' => 'en_PH', 'grouping' => true];
                $one = Tax_rules::rate(['rate_tax_code_id' => '1', 'rate_tax_category_id' => '1', 'rate_jurisdiction_id' => '1', 'tax_rate' => $vat, 'tax_rounding_code' => $vat_rounding], $context);
                $two = Tax_rules::rate(['rate_tax_code_id' => '1', 'rate_tax_category_id' => '1', 'rate_jurisdiction_id' => '2', 'tax_rate' => $lgu, 'tax_rounding_code' => $lgu_rounding], $context);
                $this->assertSame([], $one['errors'] + $two['errors']);
                $this->store->save_rate(1, $one['rate']);
                $second = $this->db->value('SELECT tax_rate_id FROM {tax_rates} WHERE rate_jurisdiction_id = 2');
                $this->assertNotNull($this->store->save_rate($second !== null ? (int) $second : null, $two['rate']));

                // shop B: the stored writes, through the column conversion MySQL did (strict mode)
                $stored->exec('DELETE FROM {tax_rates} WHERE tax_rate_id > 1');
                $stored->exec('DELETE FROM {tax_jurisdictions} WHERE jurisdiction_id > 1');
                $f = new NumberFormatter('en_PH', NumberFormatter::DECIMAL);
                $stored->insert('tax_jurisdictions', ['jurisdiction_id' => 2, 'jurisdiction_name' => 'Manila', 'tax_group' => 'LGU', 'tax_type' => Schema::store('tax_jurisdictions', 'tax_type', '1'),
                    'reporting_authority' => 'City', 'tax_group_sequence' => Schema::store('tax_jurisdictions', 'tax_group_sequence', '20'), 'cascade_sequence' => Schema::store('tax_jurisdictions', 'cascade_sequence', '2'), 'deleted' => 0]);
                $stored->update('tax_rates', ['tax_rate' => Schema::store('tax_rates', 'tax_rate', $f->parse($vat)), 'tax_rounding_code' => Schema::store('tax_rates', 'tax_rounding_code', $vat_rounding)], 'tax_rate_id = 1');
                $stored->insert('tax_rates', ['tax_rate_id' => (int) ($second ?? 2), 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 2, 'tax_rate' => Schema::store('tax_rates', 'tax_rate', $f->parse($lgu)), 'tax_rounding_code' => Schema::store('tax_rates', 'tax_rounding_code', $lgu_rounding)]);

                foreach (['tax_rates', 'tax_jurisdictions'] as $table) {
                    $this->assertSame($stored->select('SELECT * FROM {' . $table . '} ORDER BY rowid'), $this->db->select('SELECT * FROM {' . $table . '} ORDER BY rowid'), "$table, VAT $vat / LGU $lgu");
                }
                $lines = [['1', '3'], ['2', '7'], ['4', '1']];
                $here = rpos_catalogue_ring($this->db, $lines);
                $there = rpos_catalogue_ring($stored, $lines);
                $this->assertTrue($here['complete']);
                $this->assertCount(2, $here['taxes'], 'both tax groups charged');
                $this->assertSame($there['display'], $here['display'], "the page, VAT $vat / LGU $lgu");
                $this->assertSame($there['saved'], $here['saved'], "the saved sale, VAT $vat / LGU $lgu");
            }
        } finally {
            rpos_catalogue_test_remove($stored_file);
        }
    }
}

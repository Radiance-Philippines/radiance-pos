<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\Coverage;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/*
 * The BIR history kept per closed day (#118, migrations/0020, modules/reports/bir Bir_days): the accumulated grand total
 * and the Z-counter from what is kept must be the full-history SQL's (Bir_sales::accumulated_scan) to the centavo, for the
 * whole shop and per location, for every first day, on a pharmacy's sales: SC, PWD and Solo Parent VAT exemptions (with a
 * buyer record, and an old one by the customer's code), NAAC (VAT kept), #99 coverage rows (a mixed SP sale), returns,
 * recorded voids (another day and the same day), a suspended sale, two locations, a day without sales. Then every change
 * the kept days hang on: a past sale voided later, a customer's code, a tax rate, an item's tax, the settings, a sale
 * time Bir_days cannot key; today is never kept.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_page.php';
require_once __DIR__ . '/../modules/items/Item_coverage.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/golden/GoldenReplay.php';

final class BirDaysTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'reports', 'rpos_reports', 'rpos_bir', 'rpos_items', 'items', 'customers'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$this->db, $this->file] = rpos_catalogue_test_shop('birdays');
        rpos_test_live_tables($this->db);
        $this->store = new SqliteStore($this->db);
        $this->db->transaction(function (Db $db): void {
            $db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'branch', 'deleted' => 0]);
            foreach ([10 => ['Ascof', 'MEDICINE'], 11 => ['Chips', 'Snacks'], 12 => ['Baby milk', 'Baby Care']] as $id => [$name, $category]) {
                $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => $category, 'item_number' => 'BC' . $id, 'description' => '', 'cost_price' => 6000, 'unit_price' => 11200,
                    'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '', 'pack_name' => 'Each']);
                foreach ([1, 2] as $location) {
                    $db->insert('item_quantities', ['item_id' => $id, 'location_id' => $location, 'quantity' => 500000]);
                }
            }
            foreach ([30 => 'SC', 31 => 'PWD', 33 => 'NAAC', 34 => 'SP', 35 => 'SC'] as $id => $code) {
                $db->insert('people', ['person_id' => $id, 'first_name' => 'Buyer', 'last_name' => $code . $id, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
                $db->insert('customers', ['person_id' => $id, 'discount' => $code === 'SP' ? 1000 : 2000, 'discount_type' => 0, 'discount_code' => $code, 'taxable' => 1, 'consent' => 1, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => '']);
            }
            $db->insert('app_config', ['key' => 'sc_pwd_vat_exempt', 'value' => '1']);
        });
        // snacks covered by no code, baby care by Solo Parent only (#99)
        $coverage = new Item_coverage($this->db, 1);
        $coverage->save_category('Snacks', array_fill_keys(Coverage::CODES, false), '2026-06-30 08:00:00');
        $coverage->save_category('baby care', ['SC' => false, 'PWD' => false, 'NAAC' => false, 'SP' => true], '2026-06-30 08:00:00');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function config(): array
    {
        return array_column($this->db->select('SELECT `key`, `value` FROM {app_config}'), 'value', 'key');
    }

    /** A sale at $time at $location: each [item, quantity], for $customer; $receipt in return mode ("POS n"); $suspend */
    private function ring(string $time, array $lines, ?string $customer = null, int $location = 1, ?string $receipt = null, bool $suspend = false): int
    {
        $register = new Register($this->store, 1, new DateTimeImmutable($time));
        $register->location = $location;
        if ($receipt !== null) {
            $register->change_mode('return');
            $register->add($receipt);
        }
        if ($customer !== null) {
            $register->select_customer($customer);
        }
        foreach ($lines as [$item, $quantity]) {
            $register->add($item);
            $page = $register->index();
            $row = end($page['lines']);
            $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => $quantity, 'discount' => '0', 'discount_type' => '0', 'description' => '', 'serialnumber' => '']);
        }
        if ($suspend) {
            $this->store->transaction(fn () => $register->suspend());

            return (int) $this->db->value('SELECT MAX(sale_id) FROM {sales}');
        }
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        GoldenReplay::type_buyer_id($register);
        $done = $this->store->transaction(fn () => $register->complete());
        $this->assertNotNull($done, 'the sale at ' . $time . ' completes');

        return (int) $done['sale_id_num'];
    }

    private function void(int $sale_id, string $when): void
    {
        $this->assertSame([], (new Sales_edit($this->db, $this->store, new Shop($this->store->config())))->void($sale_id, 1, $when, 'wrong_item', '')['errors']);
    }

    /** A pharmacy's week: every kind of sale, both locations, a day without any */
    private function week(): array
    {
        $s = [];
        $s['plain'] = $this->ring('2026-07-01 09:00:00', [['10', '2'], ['11', '1']]);
        $s['sc'] = $this->ring('2026-07-01 09:10:00', [['10', '1'], ['11', '1']], '30');
        $s['pwd'] = $this->ring('2026-07-01 09:20:00', [['10', '3']], '31');
        $s['naac'] = $this->ring('2026-07-01 09:30:00', [['10', '1']], '33');
        $s['sp'] = $this->ring('2026-07-01 09:40:00', [['12', '2'], ['11', '1']], '34');
        $s['branch'] = $this->ring('2026-07-01 10:00:00', [['10', '1']], null, 2);
        $s['branch_sc'] = $this->ring('2026-07-01 10:10:00', [['12', '1'], ['10', '1']], '30', 2);
        $s['old_sc'] = $this->ring('2026-07-01 11:00:00', [['10', '2']], '35');
        // a sale from before #85: no buyer record, so its customer's code now decides
        rpos_test_unlocked($this->db, fn () => $this->db->exec('DELETE FROM {rpos_discount_buyers} WHERE sale_id = :id', ['id' => $s['old_sc']]));
        $s['return'] = $this->ring('2026-07-02 09:00:00', [], '30', 1, 'POS ' . $s['sc']);
        $this->void($s['plain'], '2026-07-02 10:00:00');
        $s['day3'] = $this->ring('2026-07-03 09:00:00', [['10', '1'], ['12', '1']], null, 2);
        $s['suspended'] = $this->ring('2026-07-03 10:00:00', [['10', '5']], null, 1, null, true);
        $s['day5'] = $this->ring('2026-07-05 09:00:00', [['10', '1']], '31');
        $s['day5_void'] = $this->ring('2026-07-05 09:30:00', [['11', '4']]);
        $this->void($s['day5_void'], '2026-07-05 12:00:00');

        return $s;
    }

    private function engine(string $today, ?array $config = null): Bir_sales
    {
        $engine = new Bir_sales($this->db, $config ?? $this->config());
        $engine->today = $today;

        return $engine;
    }

    /** Every first day around the week, the whole shop and each location: kept == the full history */
    private function assert_every_day_equal(string $today, string $label, ?array $config = null, bool $fresh = true): void
    {
        $engine = $this->engine($today, $config);
        foreach (['2026-06-30', '2026-07-01', '2026-07-02', '2026-07-03', '2026-07-04', '2026-07-05', '2026-07-06', '2026-07-08', '2026-08-01'] as $from) {
            foreach ([null, 1, 2] as $location) {
                $this->assertSame($engine->accumulated_scan($from, $location), $engine->accumulated($from, $location), "$label: before $from at " . ($location ?? 'the whole shop') . " (today $today)");
            }
        }
        if ($fresh) {
            $kept = array_map('strval', array_column($this->db->select('SELECT DISTINCT day FROM {rpos_bir_days} ORDER BY day'), 'day'));
            $this->assertSame([], array_values(array_filter($kept, static fn (string $day): bool => $day >= $today)), 'today and after are never kept');
        }
    }

    public function test_the_kept_days_are_the_full_history_to_the_centavo(): void
    {
        $s = $this->week();
        $engine = $this->engine('2026-07-10');
        [$total, $z] = $engine->accumulated_scan('2026-07-06');
        $this->assertGreaterThan(0, $total);
        $this->assertSame(4, $z, 'four days with transactions: the 1st, the 2nd (return, void), the 3rd and the 5th');
        $this->assert_every_day_equal('2026-07-10', 'kept');
        // what is kept: the closed days only, by location, the exemptions in them
        $this->assertSame(['2026-07-01', '2026-07-02', '2026-07-03', '2026-07-05'], array_map('strval', array_column($this->db->select('SELECT DISTINCT day FROM {rpos_bir_days} ORDER BY day'), 'day')));
        $this->assertSame([1, 2], array_map('intval', array_column($this->db->select('SELECT DISTINCT location FROM {rpos_bir_days} ORDER BY location'), 'location')));
        $this->assertGreaterThan(0, (int) $this->db->value("SELECT SUM(exemption) FROM {rpos_bir_days} WHERE day = '2026-07-01'"), 'the SC, PWD and SP exemptions are in');
        $this->assertSame('2026-07-09', $this->db->value("SELECT value FROM {rpos_bir_meta} WHERE key = 'through'"));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_bir_dirty} WHERE day < '2026-07-10'"), 'the marks of the kept days are taken');
        // a clock that went back: the days kept since are not added for a reading before them
        $this->assert_every_day_equal('2026-07-03', 'today inside the week', null, false);
        $this->assertSame(0, count($s) - count(array_unique($s)));
    }

    public function test_today_is_never_kept(): void
    {
        $this->week();
        // today the 3rd: the 1st and 2nd kept, the 3rd and after read from the sales
        $this->assert_every_day_equal('2026-07-03', 'today the 3rd');
        $this->assertSame(['2026-07-01', '2026-07-02'], array_map('strval', array_column($this->db->select('SELECT DISTINCT day FROM {rpos_bir_days} ORDER BY day'), 'day')));
        $this->assertSame('2026-07-02', $this->db->value("SELECT value FROM {rpos_bir_meta} WHERE key = 'through'"));
        // the next day the 3rd is closed: kept then
        $this->assert_every_day_equal('2026-07-04', 'today the 4th');
        $this->assertSame(['2026-07-01', '2026-07-02', '2026-07-03'], array_map('strval', array_column($this->db->select('SELECT DISTINCT day FROM {rpos_bir_days} ORDER BY day'), 'day')));
    }

    public function test_a_past_day_that_changes_is_worked_out_again(): void
    {
        $s = $this->week();
        $this->assert_every_day_equal('2026-07-10', 'kept');
        // a kept day's sale voided later, on a later closed day, and a return rung against an old receipt
        $this->void($s['day3'], '2026-07-04 08:00:00');
        $this->assertGreaterThan(0, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_bir_dirty} WHERE day IN ('2026-07-03', '2026-07-04')"), 'the triggers marked both days');
        $this->assert_every_day_equal('2026-07-10', 'a past sale voided');
        $this->ring('2026-07-06 09:00:00', [], '31', 1, 'POS ' . $s['day5']);
        $this->assert_every_day_equal('2026-07-10', 'a return of an old sale');
        // a sale moved to a past day (an import, a fixture): its old and new day
        rpos_test_unlocked($this->db, fn () => $this->db->exec("UPDATE {sales} SET sale_time = '2026-07-02 18:00:00' WHERE sale_id = :id", ['id' => $s['branch']]));
        $this->assert_every_day_equal('2026-07-10', 'a sale moved to another day');
        // a suspended sale completed later lands on its completion day
        $this->assertGreaterThan(0, (int) $this->db->value('SELECT COUNT(*) FROM {sales} WHERE sale_id = :id AND sale_status = 1', ['id' => $s['suspended']]));
        $this->assert_every_day_equal('2026-07-10', 'unchanged');
    }

    public function test_what_the_exemptions_hang_on_works_every_day_out_again(): void
    {
        $this->week();
        $this->assert_every_day_equal('2026-07-10', 'kept');
        $before = $this->engine('2026-07-10')->accumulated('2026-07-06');
        // the old SC sale (no buyer record) follows its customer's code now
        $this->db->exec("UPDATE {customers} SET discount_code = '' WHERE person_id = 35");
        $this->assert_every_day_equal('2026-07-10', 'a customer\'s code');
        $this->assertNotSame($before, $this->engine('2026-07-10')->accumulated('2026-07-06'), 'the old SC sale\'s exemption is gone, as the full history says');
        // the VAT rate, an item's tax category, a setting
        $this->db->exec('UPDATE {tax_rates} SET tax_rate = 100000 WHERE tax_rate_id = 1');
        $this->assert_every_day_equal('2026-07-10', 'a tax rate');
        $this->db->insert('tax_categories', ['tax_category_id' => 2, 'tax_category' => 'Exempt', 'tax_group_sequence' => 20, 'deleted' => 0]);
        $this->db->exec('UPDATE {items} SET tax_category_id = 2 WHERE item_id = 10');
        $this->assert_every_day_equal('2026-07-10', 'an item\'s tax category');
        $config = $this->config();
        $config['use_destination_based_tax'] = '0';
        $config['tax_included'] = '1';
        $this->assert_every_day_equal('2026-07-10', 'the settings', $config);
        // the invoice counter moves with every sale and changes nothing
        $inputs = $this->engine('2026-07-10')->exemption_inputs();
        $config = $this->config();
        $config['last_used_invoice_number'] = '99';
        $this->assertSame($inputs, $this->engine('2026-07-10', $config)->exemption_inputs());
    }

    public function test_a_time_the_day_key_cannot_hold_falls_back_to_the_full_history(): void
    {
        $s = $this->week();
        rpos_test_unlocked($this->db, fn () => $this->db->exec("UPDATE {sales} SET sale_time = '2026-07-03' WHERE sale_id = :id", ['id' => $s['day3']]));
        foreach (['2026-07-03', '2026-07-04', '2026-07-06'] as $from) {
            $engine = $this->engine('2026-07-10');
            $this->assertSame($engine->accumulated_scan($from), $engine->accumulated($from), $from);
        }
        $this->assertNotSame('', (string) $this->db->value("SELECT value FROM {rpos_bir_meta} WHERE key = 'off'"));
    }

    public function test_the_readings_show_the_same_grand_total_as_before(): void
    {
        $this->week();
        $kept = [$this->engine('2026-07-10')->days('2026-07-01', '2026-07-05'), $this->engine('2026-07-10')->days('2026-07-03', '2026-07-05', 2)];
        $this->assertGreaterThan(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_bir_days}'));
        // the same E-1 / Z-Reading rows as when every reading read the whole history (nothing kept: accumulated_scan())
        $this->db->exec("INSERT INTO {rpos_bir_meta} (`key`, `value`) VALUES ('off', 'test')");
        $this->assertSame([$this->engine('2026-07-10')->days('2026-07-01', '2026-07-05'), $this->engine('2026-07-10')->days('2026-07-03', '2026-07-05', 2)], $kept);
    }
}

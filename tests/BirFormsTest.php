<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\Num;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use RposConfig\Rules;

/*
 * The BIR forms (#74; modules/reports/bir) on a real shop file: the catalogue test shop (VAT 12% inside the prices,
 * destination tax, tests/TaxesStoreTest.php) with sales rung through the money engine, so every tax row is the one a
 * cashier's sale writes. Day 1 holds one of each kind: a plain VAT sale, a sale with a 10% line discount plus a
 * VAT-exempt and a zero-rated item, an SC sale with VAT charged (the default) from before the buyer records (#85: its
 * record taken away, so the books fall back to the customer's code), a PWD sale with Settings' SC/PWD VAT exemption
 * on and its buyer record, a sale canceled afterwards (a void) and a return; day 2 one more sale (the NAAC and Solo
 * Parent books ring their own). Checked: each sale's VAT
 * block equals the BIR receipt's (Sales_print::bir), the E-1 day's columns worked out by hand, the history (grand
 * total, Z-counter), the Z-Reading's drawer from a cash-up, the SC/PWD books, the 2550Q / 2551Q lines, the 2307 per
 * supplier and month, the inventory list as of a day, the CSV files' column order, and who may open what.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_page.php';
require_once __DIR__ . '/../modules/suppliers/lib/Supplier_rules.php';
require_once __DIR__ . '/../modules/suppliers/lib/Supplier_store.php';
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/ReportsPageTest.php: whichever loads first sets it
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class BirFormsTest extends TestCase
{
    private Db $db;
    private string $file;
    /** @var array<string, int> scenario name => sale id */
    private array $ids = [];

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'reports', 'rpos_reports', 'rpos_config', 'rpos_bir', 'rpos_people', 'suppliers', 'config'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$this->db, $this->file] = rpos_catalogue_test_shop('bir');
        rpos_test_live_tables($this->db);
        $db = $this->db;
        $db->transaction(function (Db $db): void {
            // a VAT-exempt category (no rate) and a zero-rated one (0%), and the items of the scenario
            $db->insert('tax_categories', ['tax_category_id' => 2, 'tax_category' => 'EXEMPT', 'tax_group_sequence' => 10, 'deleted' => 0]);
            $db->insert('tax_categories', ['tax_category_id' => 3, 'tax_category' => 'ZERO', 'tax_group_sequence' => 10, 'deleted' => 0]);
            $db->insert('tax_rates', ['tax_rate_id' => 3, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 3, 'rate_jurisdiction_id' => 1, 'tax_rate' => 0, 'tax_rounding_code' => 1]);
            foreach ([10 => ['Insulin', 112, 2, 8000], 11 => ['Export pack', 50, 3, 3000], 12 => ['Ascof', 112, 1, 8960]] as $id => [$name, $price, $category, $cost]) {
                $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MEDICINE', 'item_number' => 'BC' . $id, 'description' => '', 'cost_price' => $cost, 'unit_price' => $price * 100,
                    'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => $category, 'hsn_code' => '', 'pack_name' => 'Each']);
                $db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 50000]);
            }
            foreach ([[30, 'Lola', 'Santos', 'SC', '111-222-333'], [31, 'Pedro', 'Reyes', 'PWD', ''], [32, 'Ana', 'Cruz', '', '']] as [$id, $first, $last, $code, $tin]) {
                $db->insert('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
                $db->insert('customers', ['person_id' => $id, 'discount' => $code !== '' ? 2000 : 0, 'discount_type' => 0, 'discount_code' => $code, 'taxable' => 1, 'consent' => 1, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => $tin]);
            }
        });

        // day 1 (2026-07-01)
        $this->ids['plain'] = $this->ring('2026-07-01 10:00:00', [['12', '1']]);
        $this->ids['mixed'] = $this->ring('2026-07-01 11:00:00', [['12', '1', '10'], ['10', '1'], ['11', '1']]);
        $this->ids['sc'] = $this->ring('2026-07-01 12:00:00', [['12', '1']], '30', false, ['id_number' => 'OSCA-1001']);
        // a sale from before #85 kept no buyer record: made here by taking the record away, which the shop file itself
        // refuses since #97 (migrations/0014's lock), so the lock is lifted on this test file for that one change
        $db->exec('DROP TRIGGER "ospos_rpos_discount_buyers__locked_delete"');
        $db->exec('DELETE FROM {rpos_discount_buyers} WHERE sale_id = :id', ['id' => $this->ids['sc']]);
        $this->setting('sc_pwd_vat_exempt', '1');
        $this->ids['pwd'] = $this->ring('2026-07-01 13:00:00', [['12', '1']], '31', false, ['id_number' => 'PWD-0042']);
        $this->setting('sc_pwd_vat_exempt', '0');
        $this->ids['void'] = $this->ring('2026-07-01 14:00:00', [['1', '2']]);
        $db->exec('UPDATE {sales} SET sale_status = 2 WHERE sale_id = :id', ['id' => $this->ids['void']]);
        $this->ids['return'] = $this->ring('2026-07-01 15:00:00', [['12', '1']], null, true);
        // day 2
        $this->ids['day2'] = $this->ring('2026-07-02 09:00:00', [['2', '1']]);
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function setting(string $key, string $value): void
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM {app_config} WHERE `key` = :k', ['k' => $key]) === 0) {
            $this->db->insert('app_config', ['key' => $key, 'value' => $value]);
        } else {
            $this->db->update('app_config', ['value' => $value], '`key` = :k', ['k' => $key]);
        }
    }

    private function config(): array
    {
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }

        return $config;
    }

    /**
     * Ring a sale through the money engine at $time: each [item, quantity, line discount %], for $customer, paid in
     * exact cash, with what the cashier typed in the buyer fields ($buyer: id_number, name, tin, child_name,
     * child_birth_date); in return mode the items come back
     * @param list<array{0: string, 1: string, 2?: string}> $lines
     */
    private function ring(string $time, array $lines, ?string $customer = null, bool $return = false, array $buyer = []): int
    {
        $store = new SqliteStore($this->db);
        $register = new Register($store, 1, new DateTimeImmutable($time));
        if ($return) {
            $register->change_mode('return');
        }
        if ($customer !== null) {
            $register->select_customer($customer);
        }
        foreach ($lines as $line) {
            $register->add($line[0]);
            if ($line[1] !== '1' || isset($line[2])) {
                $page = $register->index();
                $row = end($page['lines']);
                $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => ($return ? '-' : '') . $line[1],
                    'discount' => $line[2] ?? $row['discount']->text(), 'discount_type' => '0', 'description' => '', 'serialnumber' => '']);
            }
        }
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        $register->set_buyer($buyer);
        $this->assertNotNull($store->transaction(fn () => $register->complete()), 'the sale at ' . $time . ' completes');

        return (int) $this->db->value('SELECT MAX(sale_id) FROM {sales}');
    }

    /** A CSV file's rows (CRLF lines; an empty line is one empty cell) */
    private static function csv_rows(string $csv): array
    {
        return array_map(static fn (string $line): array => $line === '' ? [''] : str_getcsv($line, ',', '"', ''), explode("\r\n", substr($csv, 0, -2)));
    }

    private function sales_engine(): Bir_sales
    {
        return new Bir_sales($this->db, $this->config());
    }

    private function page(string $page, array $context = []): Bir_page
    {
        return new Bir_page($page, $this->db, $this->config(), $context + ['now' => '2026-10-25 10:00:00', 'user' => 'super', 'software' => 'Radiance POS 3.0.0',
            'receivings' => true, 'settings' => true, 'locations' => [1 => 'stock']]);
    }

    // =========================================================================================================

    public function test_each_sale_has_the_bir_receipts_vat_block(): void
    {
        $store = new SqliteStore($this->db);
        $shop = new Shop($this->config());
        $sales = $this->sales_engine()->sales('2026-07-01', '2026-07-02');
        $this->assertCount(7, $sales);
        foreach ($sales as $s) {
            $bir = Sales_print::bir($store, $shop, $s['id'], ['customer_id' => $s['customer_id'], 'total' => Num::zero(), 'discount' => Num::zero()], $s['exempt_sale']);
            $this->assertSame($bir['vat_sales']->round(2)->to_scaled(2), $s['vatable'], 'VATable sales of ' . $s['number']);
            $this->assertSame($bir['non_vat']->round(2)->to_scaled(2), $s['exempt'], 'VAT-exempt sales of ' . $s['number']);
            $this->assertSame($bir['zero_rated']->round(2)->to_scaled(2), $s['zero'], 'zero-rated sales of ' . $s['number']);
            $this->assertSame($bir['vat']->round(2)->to_scaled(2), $s['vat'], 'VAT of ' . $s['number']);
            $this->assertSame($bir['vat_exemption']->to_scaled(2), $s['exempt_vat'], 'VAT exemption of ' . $s['number']);
            // the identity the books rest on (whole quantities: no rounding left)
            $this->assertSame($s['vatable'] + $s['exempt'] + $s['zero'], $s['gross'] - $s['disc_ex'] - ($s['vat'] + $s['disc_vat'] + $s['exempt_vat']), $s['number']);
        }
        $by = array_column($sales, null, 'id');
        $this->assertSame([Bir_sales::SALE, 27400, 1120, 120, 1000, 1080, 9000, 11200, 5000], array_map(fn ($k) => $by[$this->ids['mixed']][$k], ['kind', 'gross', 'discount', 'disc_vat', 'disc_ex', 'vat', 'vatable', 'exempt', 'zero']));
        $this->assertSame(['SC', false, 11200, 2240, 240, 960, 8000], array_map(fn ($k) => $by[$this->ids['sc']][$k], ['code', 'exempt_sale', 'gross', 'discount', 'disc_vat', 'vat', 'vatable']));
        // the PWD sale lost the VAT inside its price (112.00 -> 100.00), then the 20%: 80.00 VAT-exempt
        $this->assertSame(['PWD', true, 10000, 1200, 11200, 2000, 0, 8000], array_map(fn ($k) => $by[$this->ids['pwd']][$k], ['code', 'exempt_sale', 'base', 'exempt_vat', 'gross', 'discount', 'vat', 'exempt']));
        $this->assertSame([Bir_sales::VOID, 1300, 139, 1161], array_map(fn ($k) => $by[$this->ids['void']][$k], ['kind', 'gross', 'vat', 'vatable']));
        $this->assertSame([Bir_sales::RETURN, -11200, -1200, -10000], array_map(fn ($k) => $by[$this->ids['return']][$k], ['kind', 'amount', 'vat', 'vatable']));
    }

    public function test_the_sales_summary_day_adds_up_as_worked_out_by_hand(): void
    {
        [$day1, $day2] = $this->sales_engine()->days('2026-07-01', '2026-07-02');
        $expected = [
            'gross' => 62300, 'vatable' => 17000, 'vat' => 4939, 'exempt' => 19200, 'zero' => 5000,
            'sc_disc' => 2000, 'pwd_disc' => 2000, 'other_disc' => 1000, 'returns' => 10000, 'voids' => 1161, 'deductions' => 16161,
            'sc_vat' => 240, 'pwd_vat' => 1200, 'other_vat' => 120, 'return_vat' => 1200, 'others_vat' => 139, 'vat_adjustment' => 2899,
            'vat_payable' => 2040, 'net' => 41200, 'residual' => 0, 'acc_beg' => 0, 'acc_end' => 62300, 'reset' => 0, 'z' => 1,
            'beg_si' => 'POS ' . $this->ids['plain'], 'end_si' => 'POS ' . $this->ids['void'], 'beg_void' => 'POS ' . $this->ids['void'], 'beg_return' => 'POS ' . $this->ids['return'],
            // #85: NAAC and Solo Parent discounts are recorded now (none on this day)
            'manual' => null, 'naac_disc' => 0, 'sp_disc' => 0, 'overrun' => null, 'income' => null,
        ];
        $actual = array_intersect_key($day1, $expected);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        // E-1's own formulas: 22 = 17+18+19+20+21, 23 = 8-22, 24 = 6-16-8
        $this->assertSame($day1['vat'] - $day1['vat_adjustment'], $day1['vat_payable']);
        $this->assertSame($day1['gross'] - $day1['deductions'] - $day1['vat'], $day1['net']);
        // the VAT payable is the VAT the standing receipts charged, less the returned VAT
        $this->assertSame(1200 + 1080 + 960 - 1200, $day1['vat_payable']);
        // day 2 carries the grand total and the Z-counter on, also when it is asked for alone (from the history)
        $this->assertSame([62300, 62300 + 799, 2, 713, 86], [$day2['acc_beg'], $day2['acc_end'], $day2['z'], $day2['vatable'], $day2['vat_payable']]);
        [$alone] = $this->sales_engine()->days('2026-07-02', '2026-07-02');
        $this->assertSame([62300, 63099, 2], [$alone['acc_beg'], $alone['acc_end'], $alone['z']]);
        $this->assertSame([62300, 1], $this->sales_engine()->accumulated('2026-07-02'));
        // a stock location no sale is at: nothing, from no history
        $this->assertSame([], $this->sales_engine()->days('2026-07-01', '2026-07-02', 2));
        $this->assertSame([0, 0], $this->sales_engine()->accumulated('2026-07-02', 2));
    }

    public function test_the_z_reading_drawer_and_payments(): void
    {
        $engine = $this->sales_engine();
        $sales = $engine->sales('2026-07-01', '2026-07-01');
        // what was paid equals the cash-up's own sum of the day (Cashup_store::payments), and the Z's Net Amount
        $payments = $engine->payments($sales);
        $this->assertSame(['Cash' => 43240], $payments);
        $this->assertSame((new Cashup_store($this->db))->payments('2026-07-01', '2026-07-01', false), $payments);
        $this->assertSame([], $engine->cashups('2026-07-01'));
        $this->assertNull(Bir_sales::drawer([]));
        // a cash-up closed with one peso more than the sales: SHORT/OVER 1.00+
        $this->db->insert('cash_up', ['open_date' => '2026-07-01 08:00:00', 'close_date' => '2026-07-01 18:00:00', 'open_amount_cash' => 100000, 'transfer_amount_cash' => 0,
            'note' => 0, 'closed_amount_cash' => 100000 + 43240 + 100, 'closed_amount_card' => 0, 'closed_amount_check' => 0, 'closed_amount_total' => 43340, 'description' => '',
            'open_employee_id' => 1, 'close_employee_id' => 1, 'deleted' => 0, 'closed_amount_due' => 0]);
        $drawer = Bir_sales::drawer($engine->cashups('2026-07-01'));
        $this->assertSame(['cash' => 143340, 'check' => 0, 'card' => 0, 'opening' => 100000, 'withdrawal' => 0, 'payments' => 43240, 'short_over' => 100, 'count' => 1], $drawer);
        $this->assertSame('1.00+', Bir_format::short_over($drawer['short_over']));

        $html = $this->page('z_reading')->html($this->page('z_reading')->inputs(['day' => '2026-07-01']));
        $text = html_entity_decode(strip_tags($html));
        foreach (['Z-READING REPORT', 'Present Accumulated Sales:623.00', 'Net Amount:432.40', 'SC Disc. :20.00', 'PWD TRANS :12.00', 'SHORT/OVER:1.00+', 'Z Counter No. :1'] as $line) {
            $this->assertStringContainsString(str_replace(' ', '', $line), (string) preg_replace('/\s+/', '', $text), $line);
        }
        // one X-Reading per cashier: the void and the refund beside the payments
        $x = html_entity_decode(strip_tags($this->page('x_reading')->html($this->page('x_reading')->inputs(['day' => '2026-07-01']))));
        $flat = (string) preg_replace('/\s+/', '', $x);
        foreach (['X-READINGREPORT', 'Cashier:TestCashier', 'VOID13.00', 'REFUND112.00', 'TotalPayments:432.40', 'SHORT/OVER:1.00+'] as $line) {
            $this->assertStringContainsString($line, $flat);
        }
    }

    public function test_the_sc_and_pwd_books(): void
    {
        $page = $this->page('sales_book');
        $in = $page->inputs(['book' => 'sc', 'from' => '2026-07-01', 'to' => '2026-07-31']);
        [$file, $csv] = $page->csv($in);
        $this->assertSame('bir-sc-sales-book-2026-07-01-2026-07-31.csv', $file);
        $rows = self::csv_rows($csv);
        $header = array_search('Date [1]', array_column($rows, 0), true);
        $this->assertSame(['Date [1]', 'Name of Senior Citizen (SC) [2]', 'OSCA ID No./ SC ID No. [3]', 'SC TIN', 'SI/OR Number [4]', 'Sales (inclusive of VAT) [5]', 'VAT Amount [6]',
            'VAT Exempt Sales [7=5-6]', 'Discount 5% [8]', 'Discount 20% [8]', 'Net Sales [9=7-8]', 'Remarks'], $rows[$header]);
        // the SC sale charged VAT (the default): its VAT inside the shelf price, no VAT-exempt sales, a remark
        $this->assertSame(['07/01/2026', 'Lola Santos', '', '111-222-333', 'POS ' . $this->ids['sc'], '112.00', '12.00', '0.00', '0.00', '22.40', '89.60', 'VAT was charged (not VAT-exempt)'], $rows[$header + 1]);
        $this->assertSame('Total', $rows[$header + 2][0]);

        $in = $page->inputs(['book' => 'pwd', 'from' => '2026-07-01', 'to' => '2026-07-31']);
        [, $csv] = $page->csv($in);
        $rows = self::csv_rows($csv);
        $header = array_search('Date [1]', array_column($rows, 0), true);
        // the PWD sale was VAT-exempt: Annex E-3's own arithmetic, [7] = [5] - [6], [9] = [7] - [8]; its ID number is the
        // one the cashier typed, kept with the sale (#85); the SC sale above, from before the records, has none
        $this->assertSame(['07/01/2026', 'Pedro Reyes', 'PWD-0042', '', 'POS ' . $this->ids['pwd'], '112.00', '12.00', '100.00', '0.00', '20.00', '80.00', ''], $rows[$header + 1]);
        // no NAAC or Solo Parent sale in July: the books say so, and their CSV has only the header and an empty total
        $this->assertStringContainsString('No sales to these customers', html_entity_decode($this->page('sales_book')->html(['page' => 'sales_book', 'book' => 'naac', 'from' => '2026-07-01', 'to' => '2026-07-31', 'location' => null])));
        [$file, $csv] = $page->csv(['page' => 'sales_book', 'book' => 'sp', 'from' => '2026-07-01', 'to' => '2026-07-31', 'location' => null]);
        $this->assertSame('bir-sp-sales-book-2026-07-01-2026-07-31.csv', $file);
        $this->assertStringContainsString('Solo Parent Sales Book/Report', $csv);
    }

    public function test_the_naac_and_solo_parent_books_and_e1_read_the_buyer_records(): void
    {
        // #85: an NAAC (20%, VAT kept: RR 13-2020) and a Solo Parent (10%, VAT-exempt) customer, and an SC sale whose
        // customer is PWD by the time the books are read: each sale is in the book of the code it was rung with
        $this->db->transaction(function (Db $db): void {
            foreach ([[33, 'Lydia', 'De Vega', 'NAAC', 2000, ''], [34, 'Maria', 'Clara', 'SP', 1000, '444-555-666']] as [$id, $first, $last, $code, $discount, $tin]) {
                $db->insert('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
                $db->insert('customers', ['person_id' => $id, 'discount' => $discount, 'discount_type' => 0, 'discount_code' => $code, 'taxable' => 1, 'consent' => 1, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => $tin]);
            }
        });
        $this->setting('sc_pwd_vat_exempt', '1');
        $naac = $this->ring('2026-08-03 10:00:00', [['12', '1']], '33', false, ['id_number' => 'PNSTM-555']);
        $sp = $this->ring('2026-08-03 11:00:00', [['12', '1']], '34', false, ['id_number' => 'SPIC-9', 'child_name' => 'Baby Clara', 'child_birth_date' => '2024-01-15']);
        $sc = $this->ring('2026-08-03 12:00:00', [['12', '1']], '30', false, ['id_number' => 'OSCA-2002', 'name' => 'Lola M. Santos']);
        $this->db->exec("UPDATE {customers} SET discount_code = 'PWD' WHERE person_id = 30");

        $by = array_column($this->sales_engine()->sales('2026-08-03', '2026-08-03'), null, 'id');
        // NAAC keeps its VAT with the exemption on: 20% off 112.00 = 89.60, 9.60 VAT inside, no VAT exemption
        $this->assertSame(['NAAC', true, false, 11200, 2240, 240, 960, 0, 'PNSTM-555'], array_map(fn ($k) => $by[$naac][$k], ['code', 'recorded', 'exempt_sale', 'gross', 'discount', 'disc_vat', 'vat', 'exempt_vat', 'buyer_id']));
        // Solo Parent: 112.00 -> 100.00 without VAT, less 10% = 90.00 VAT-exempt
        $this->assertSame(['SP', true, 10000, 1200, 11200, 1000, 0, 9000], array_map(fn ($k) => $by[$sp][$k], ['code', 'exempt_sale', 'base', 'exempt_vat', 'gross', 'discount', 'vat', 'exempt']));
        // the SC sale: the record's code, name and TIN (the customer's Tax Id, as prefilled), not the customer's code now
        $this->assertSame(['SC', 'Lola M. Santos', 'OSCA-2002', '111-222-333'], array_map(fn ($k) => $by[$sc][$k], ['code', 'buyer', 'buyer_id', 'buyer_tin']));

        // E-1: the NAAC and Solo Parent discounts in their own columns and in the deductions; their VAT under Others [19]
        [$day] = $this->sales_engine()->days('2026-08-03', '2026-08-03');
        $expected = ['gross' => 33600, 'sc_disc' => 2000, 'pwd_disc' => 0, 'naac_disc' => 2000, 'sp_disc' => 1000, 'other_disc' => 0, 'deductions' => 5000,
            'vat' => 3600, 'sc_vat' => 1200, 'pwd_vat' => 0, 'other_vat' => 240 + 1200, 'vat_adjustment' => 2640, 'vat_payable' => 960, 'vatable' => 8000, 'exempt' => 17000, 'net' => 25000, 'residual' => 0];
        $actual = array_intersect_key($day, $expected);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $page = $this->page('sales_summary');
        [, $csv] = $page->csv($page->inputs(['from' => '2026-08-03', 'to' => '2026-08-03']));
        $rows = self::csv_rows($csv);
        $this->assertSame(['20.00', '20.00', '10.00', '0.00', '50.00'], [$rows[12][11], $rows[12][13], $rows[12][14], $rows[12][15], $rows[12][18]]);
        $this->assertSame(['20.00', '10.00'], [$rows[13][13], $rows[13][14]], 'the totals line adds them up');
        $z = (string) preg_replace('/\s+/', '', html_entity_decode(strip_tags($this->page('z_reading')->html($this->page('z_reading')->inputs(['day' => '2026-08-03'])))));
        foreach (['NAACDisc.:20.00', 'SoloParentDisc.:10.00', 'LessDiscount:50.00', 'SCDisc.:20.00'] as $line) {
            $this->assertStringContainsString($line, $z);
        }

        // Annex E-4: BIR's own columns, the PNSTM ID, what the buyer paid
        $book = $this->page('sales_book');
        [$file, $csv] = $book->csv($book->inputs(['book' => 'naac', 'from' => '2026-08-01', 'to' => '2026-08-31']));
        $this->assertSame('bir-naac-sales-book-2026-08-01-2026-08-31.csv', $file);
        $rows = self::csv_rows($csv);
        $header = array_search('Date [1]', array_column($rows, 0), true);
        $this->assertSame(['Date [1]', 'Name of National Athlete/Coach [2]', 'PNSTM ID No. [3]', 'SI / OR Number [4]', 'Gross Sales/Receipts [5]', 'Sales Discount [8]', 'Net Sales [9=7-8]', 'Remarks'], $rows[$header]);
        $this->assertSame(['08/03/2026', 'Lydia De Vega', 'PNSTM-555', 'POS ' . $naac, '112.00', '22.40', '89.60', ''], $rows[$header + 1]);
        // Annex E-5: the SPIC, the child and its age on the day, the VAT-exempt arithmetic as in E-2
        [, $csv] = $book->csv($book->inputs(['book' => 'sp', 'from' => '2026-08-01', 'to' => '2026-08-31']));
        $rows = self::csv_rows($csv);
        $header = array_search('Date [1]', array_column($rows, 0), true);
        $this->assertSame(['Date [1]', 'Name of Solo Parent [2]', 'SPIC No. [3]', 'Name of child', 'Birth Date of child', 'Age of child', 'SI / OR Number [4]', 'Gross Sales [5]',
            'VAT Amount', 'VAT Exempt Sales', 'Discount [8]', 'Net Sales [9=7-8]', 'Remarks'], $rows[$header]);
        $this->assertSame(['08/03/2026', 'Maria Clara', 'SPIC-9', 'Baby Clara', '01/15/2024', '2', 'POS ' . $sp, '112.00', '12.00', '100.00', '10.00', '90.00', ''], $rows[$header + 1]);
        $this->assertSame(['Total', '', '', '', '', '', '', '112.00', '12.00', '100.00', '10.00', '90.00', ''], $rows[$header + 2]);
        // the SC book has the SC sale by its record; the PWD book (the customer's code now) does not
        [, $csv] = $book->csv($book->inputs(['book' => 'sc', 'from' => '2026-08-01', 'to' => '2026-08-31']));
        $rows = self::csv_rows($csv);
        $header = array_search('Date [1]', array_column($rows, 0), true);
        $this->assertSame(['08/03/2026', 'Lola M. Santos', 'OSCA-2002', '111-222-333', 'POS ' . $sc, '112.00', '12.00', '100.00', '0.00', '20.00', '80.00', ''], $rows[$header + 1]);
        $this->assertStringContainsString('No sales to these customers', html_entity_decode($book->html($book->inputs(['book' => 'pwd', 'from' => '2026-08-01', 'to' => '2026-08-31']))));
        $screen = html_entity_decode($book->html($book->inputs(['book' => 'naac', 'from' => '2026-08-01', 'to' => '2026-08-31'])));
        $this->assertStringContainsString('RR 13-2020', $screen);
        $this->assertStringContainsString('PNSTM-555', $screen);
        $this->assertStringContainsString('National Athletes and Coaches Sales Book/Report', $book->print_html($book->inputs(['book' => 'naac', 'from' => '2026-08-01', 'to' => '2026-08-31'])));
        // the Reports page lists each book on its own
        $this->assertContains('bir/sales_book?book=sp', array_column(Bir_catalog::listing(['reports', 'reports_sales']), 0));

        // 2551Q: an NAAC discount stays in the gross sales the 3% is on (RR 13-2020), the SC and Solo Parent ones do not:
        // 440.39 of July + 80.00 (SC) + 89.60 + 22.40 (NAAC) + 90.00 (Solo Parent)
        $percentage = $this->page('percentage_tax');
        [, $csv] = $percentage->csv($percentage->inputs(['quarter' => '2026-07']));
        $this->assertStringContainsString('"Schedule 1 - 1","PT010 3%",722.39,21.67', $csv);
    }

    public function test_the_sales_summary_csv_follows_annex_e1(): void
    {
        $page = $this->page('sales_summary');
        [$file, $csv] = $page->csv($page->inputs(['from' => '2026-07-01', 'to' => '2026-07-02']));
        $this->assertSame('bir-sales-summary-2026-07-01-2026-07-02.csv', $file);
        $this->assertStringNotContainsString("\xEF\xBB\xBF", $csv);
        $rows = self::csv_rows($csv);
        // the 9 header lines, the title, then BIR's columns in BIR's order
        $this->assertSame(['TIN: '], $rows[2]);
        $this->assertSame(['BIR SALES SUMMARY  REPORT'], $rows[9]);
        $this->assertSame(['Date [1]', 'Beginning SI/OR No. [2]', 'Ending SI/OR No. [3]', 'Grand Accum. Sales Ending Balance [4]', 'Grand Accum. Beg.Balance [5]',
            'Sales Issued w/ Manual SI/OR (per RR 16-2018)', 'Gross Sales for the Day [6]', 'VATable Sales [7]', 'VAT Amount [8]', 'VAT-Exempt Sales [9]', 'Zero-Rated Sales [10]',
            'Deductions - Discount: SC [11]', 'Deductions - Discount: PWD [12]', 'Deductions - Discount: NAAC', 'Deductions - Discount: Solo Parent', 'Deductions - Discount: Others [13]',
            'Deductions - Returns [14]', 'Deductions - Voids [15]', 'Deductions - Total Deductions [16]', 'Adjustment on VAT - Discount: SC [17]', 'Adjustment on VAT - Discount: PWD [18]',
            'Adjustment on VAT - Discount: Others [19]', 'Adjustment on VAT - VAT on Returns [20]', 'Adjustment on VAT - Others [21]', 'Adjustment on VAT - Total VAT Adjustment [22]',
            'VAT Payable [23]', 'Net Sales [24]', 'Sales Overrun /Overflow [25]', 'Total Income [26]', 'Reset Counter [27]', 'Z -Counter [28]', 'Remarks [29]'], $rows[11]);
        $this->assertSame(['07/01/2026', 'POS ' . $this->ids['plain'], 'POS ' . $this->ids['void'], '623.00', '0.00', '', '623.00', '170.00', '49.39', '192.00', '50.00',
            '20.00', '20.00', '0.00', '0.00', '10.00', '100.00', '11.61', '161.61', '2.40', '12.00', '1.20', '12.00', '1.39', '28.99', '20.40', '412.00', '', '', '0', '1', 'voids: 1; returns: 1'], $rows[12]);
        $this->assertSame(['Total', '', '', '', '', '', '630.99'], array_slice($rows[14], 0, 7));
        // the screen and the print carry the same figures
        $this->assertStringContainsString('412.00', $page->html($page->inputs(['from' => '2026-07-01', 'to' => '2026-07-02'])));
        $print = $page->print_html($page->inputs(['from' => '2026-07-01', 'to' => '2026-07-02']));
        $this->assertStringContainsString('BIR SALES SUMMARY  REPORT', $print);
        $this->assertStringContainsString('size: A4 landscape', $print);
    }

    public function test_the_vat_and_percentage_tax_worksheets(): void
    {
        $this->purchases();
        $page = $this->page('vat_return');
        $in = $page->inputs(['quarter' => '2026-07']);
        [$file, $csv] = $page->csv($in);
        $this->assertSame('bir-2550q-2026-07.csv', $file);
        $lines = [];
        foreach (self::csv_rows($csv) as $row) {
            $lines[$row[0]] = $row;
        }
        $this->assertSame(['Item', 'Description', 'A', 'B', 'Source'], $lines['Item']);
        // sales after discounts and returns: 170.00 + day 2's 7.13 VATable; output tax 12% of it, as the form computes
        $this->assertSame(['31', 'VATable Sales / Output Tax Due', '177.13', '21.26', 'This POS'], $lines['31']);
        $this->assertSame(['192.00', '50.00'], [$lines['33'][2], $lines['32'][2]]);
        // purchases from the VAT-registered supplier: 1,456.00 at cost = 1,300.00 + 156.00 input VAT; the non-VAT one in 48A
        $this->assertSame(['1300.00', '156.00'], [$lines['44'][2], $lines['44'][3]]);
        $this->assertSame('100.00', $lines['48'][2]);
        // Schedule 2's suggestion: the exempt share of all sales (192.00 of 419.13) of the input tax
        $this->assertSame(\Radiance\Money::round_div(15600 * 19200, 17713 + 5000 + 19200), (int) round((float) $lines['53'][3] * 100));
        $this->assertSame(['10', 'Registered Address'], array_slice($lines['10'], 0, 2));
        $this->assertSame('Type it in eBIRForms', $lines['35'][4]);
        // without the Receivings report permission the purchases are not read
        $hidden = $this->page('vat_return', ['receivings' => false]);
        $this->assertStringContainsString('need the Receivings report permission', $hidden->html($hidden->inputs(['quarter' => '2026-07'])));

        $percentage = $this->page('percentage_tax');
        [, $csv] = $percentage->csv($percentage->inputs(['quarter' => '2026-07']));
        // the 3% on what the customers owed after discounts, less returns: 432.40 + 7.99
        $this->assertStringContainsString('"Schedule 1 - 1","PT010 3%",440.39,13.21', $csv);
        // a quarter of the CREATE years is at 1%
        [, $old] = $percentage->csv($percentage->inputs(['quarter' => '2022-01']));
        $this->assertStringContainsString('"Schedule 1 - 1","PT010 1%",0.00,0.00', $old);
    }

    /** Suppliers with their BIR details and a quarter's receivings (Q3 2026), plus two of Q4 2025 for the medicine code */
    private function purchases(): void
    {
        $this->db->transaction(function (Db $db): void {
            foreach ([[20, 'VAT CORP', 'Vat', 'Corp', '201-277-095-00298', ['C', 'V', 'WC158', 'VAT Corporation Inc.', '1 Lacson St, Bacolod City', '6100']],
                [21, 'JUAN SUPPLY', 'Juan', 'Dela Cruz', '123456789', ['I', 'N', 'WI158', '', '', '']],
                [22, 'UNSET INC', 'Un', 'Set', '', null],
                [23, 'PHARMA MAKER', 'Pharma', 'Maker', '987-654-321-000', ['C', 'V', 'WC850', '', '', '']]] as [$id, $company, $first, $last, $tin, $bir]) {
                $db->insert('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => 'Main St', 'address_2' => '', 'city' => 'Bago City', 'state' => '', 'zip' => '6101', 'country' => '', 'comments' => '']);
                $db->insert('suppliers', ['person_id' => $id, 'company_name' => $company, 'agency_name' => '', 'category' => 0, 'tax_id' => $tin]);
                if ($bir !== null) {
                    $db->insert('rpos_bir_suppliers', ['person_id' => $id, 'payee_type' => $bir[0], 'vat_status' => $bir[1], 'atc' => $bir[2], 'registered_name' => $bir[3], 'registered_address' => $bir[4], 'zip' => $bir[5]]);
                }
            }
            $n = 0;
            foreach ([['2026-07-05 10:00:00', 20, 10000, 8960], ['2026-08-10 10:00:00', 20, 5000, 11200], ['2026-09-01 10:00:00', 21, 2000, 5000],
                ['2026-07-20 10:00:00', null, 1000, 1000], ['2026-08-15 10:00:00', 22, 1000, 2000],
                ['2025-10-05 10:00:00', 23, 1000, 11200], ['2025-10-20 10:00:00', 23, 2000, 11200]] as [$time, $supplier, $quantity, $cost]) {
                $id = $db->insert('receivings', ['receiving_time' => $time, 'supplier_id' => $supplier, 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => 'R' . ++$n]);
                $db->insert('receivings_items', ['receiving_id' => $id, 'item_id' => 12, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => $quantity,
                    'item_cost_price' => $cost, 'item_unit_price' => 11200, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
            }
        });
    }

    public function test_the_2307_for_each_supplier(): void
    {
        $this->purchases();
        $list = (new Bir_purchases($this->db))->certificates(Bir_period::quarter('2026-07', 1));
        // in the order of their names: "Dela Cruz, Juan", "UNSET INC", "VAT Corporation Inc."
        $this->assertSame([21, 22, 20], array_column($list, 'supplier_id'));
        $by = array_column($list, null, 'supplier_id');
        // VAT-registered corporation: each month's cost net of VAT, 1% withheld (WC158)
        $vat = $by[20];
        $this->assertSame(['VAT Corporation Inc.', '201-277-095-00298', '1 Lacson St, Bacolod City', '6100', []], [$vat['name'], $vat['tin'], $vat['address'], $vat['zip'], $vat['missing']]);
        $this->assertSame([['atc' => 'WC158', 'months' => [80000, 50000, 0], 'total' => 130000, 'tax' => 1300]], $vat['rows']);
        // a non-VAT individual: the whole amount, "Last, First", the address on the form
        $this->assertSame(['Dela Cruz, Juan', '123-456-789', 'Main St, Bago City', '6101'], [$by[21]['name'], $by[21]['tin'], $by[21]['address'], $by[21]['zip']]);
        $this->assertSame([['atc' => 'WI158', 'months' => [0, 0, 10000], 'total' => 10000, 'tax' => 100]], $by[21]['rows']);
        // without BIR details: listed, nothing withheld, what is missing said
        $this->assertSame(['rpos_bir_missing_tin', 'rpos_bir_missing_payee_type', 'rpos_bir_missing_atc'], $by[22]['missing']);
        $this->assertSame(0, $by[22]['tax']);
        // the 1/2% medicine code applies from October 10, 2025: an earlier receiving is at 1% (WC158)
        $q4 = (new Bir_purchases($this->db))->certificates(Bir_period::quarter('2025-10', 1));
        $this->assertSame([['atc' => 'WC158', 'months' => [10000, 0, 0], 'total' => 10000, 'tax' => 100], ['atc' => 'WC850', 'months' => [20000, 0, 0], 'total' => 20000, 'tax' => 100]], $q4[0]['rows']);
        // the shop withholds only from its start date: earlier receivings are left out
        $this->assertSame([], (new Bir_purchases($this->db))->certificates(Bir_period::quarter('2026-07', 1), '2026-10-01'));

        // the print is BIR's layout, one supplier or all, A4 portrait
        $this->setting('business_tin', '111-222-333-00000');
        $this->setting('bir_signatory_name', 'Rosa Owner');
        $page = $this->page('certificates');
        $print = $page->print_html($page->inputs(['quarter' => '2026-07', 'supplier' => '20']));
        $this->assertSame(1, substr_count($print, 'class="rpos-bir-2307"'));
        foreach (['Certificate of Creditable Tax Withheld At Source', 'Part I – Payee Information', 'Part II – Payor Information', 'Income Payments Subject to Expanded Withholding Tax',
            'Money Payments Subject to Withholding of Business Tax', 'CONFORME:', 'Rosa Owner', 'size: A4 portrait', '07/01/2026', '09/30/2026', '1,300.00', '13.00'] as $text) {
            $this->assertStringContainsString($text, html_entity_decode($print), $text);
        }
        $this->assertSame(3, substr_count($page->print_html($page->inputs(['quarter' => '2026-07'])), 'class="rpos-bir-2307"'));
        [$file, $csv] = $page->csv($page->inputs(['quarter' => '2026-07']));
        $this->assertSame('bir-2307-2026-07.csv', $file);
        $rows = self::csv_rows($csv);
        $this->assertSame(["Payee's Name", 'TIN', 'Individual or corporation', 'ATC', '1st Month of the Quarter (Jul 2026)', '2nd Month of the Quarter (Aug 2026)', '3rd Month of the Quarter (Sep 2026)',
            'Total', 'Tax Withheld for the Quarter', 'Regular supplier', 'Still needed'], $rows[2]);
        $this->assertSame(['Total', '', '', '', '800.00', '520.00', '100.00', '1420.00', '14.00', '', ''], end($rows));
    }

    public function test_the_2550q_purchases_and_what_is_not_classified(): void
    {
        $this->purchases();
        $q = (new Bir_purchases($this->db))->quarter('2026-07-01', '2026-09-30');
        $this->assertSame([145600, 130000, 15600], [$q['vat']['amount'], $q['vat']['net'], $q['vat']['input']]);
        $this->assertSame(10000, $q['non_vat']['amount']);
        $this->assertSame(['amount' => 3000, 'suppliers' => [22 => 2000], 'no_supplier' => 1000, 'no_supplier_count' => 1], $q['unclassified']);
        $this->assertSame(5, $q['count']);
    }

    public function test_the_inventory_list_as_of_a_day(): void
    {
        // a movement after the year's end: the list as of December 31 shows the quantity before it
        $this->db->insert('inventory', ['trans_items' => 12, 'trans_user' => 1, 'trans_date' => '2026-01-05 10:00:00', 'trans_comment' => 'Manual', 'trans_location' => 1, 'trans_inventory' => -3000]);
        $this->db->exec('UPDATE {item_quantities} SET quantity = quantity - 3000 WHERE item_id = 12');
        $rows = array_column((new Bir_inventory($this->db))->rows('2025-12-31'), null, 'item_id');
        $this->assertSame(['BC12', 'Ascof', 'stock', 50000, 'Each', 8960, 448000], [$rows[12]['code'], $rows[12]['name'], $rows[12]['location'], $rows[12]['quantity'], $rows[12]['unit'], $rows[12]['cost'], $rows[12]['total']]);
        // kits and "no stock" items are not stock
        $this->assertArrayNotHasKey(3, $rows);
        $this->assertArrayNotHasKey(4, $rows);
        // today: the July sales and return moved it on (50 - 3 - 1 - 1 - 1 - 1 + 1 = 44)
        $today = array_column((new Bir_inventory($this->db))->rows('2026-10-25'), null, 'item_id');
        $this->assertSame(44000, $today[12]['quantity']);

        $this->setting('bir_inventory_method', 'fifo');
        $page = $this->page('inventory_list');
        [$file, $csv] = $page->csv($page->inputs(['as_of' => '2025-12-31']));
        $this->assertSame('bir-inventory-list-2025-12-31.csv', $file);
        $rows = self::csv_rows($csv);
        $this->assertSame(['MERCHANDISE/ RAW MATERIALS / GOODS IN PROCESS / FINISHED GOODS INVENTORY'], $rows[1]);
        $this->assertSame(['As of December 31, 2025'], $rows[2]);
        $this->assertSame(['PRODUCT / INVENTORY CODE', 'ITEM DESCRIPTION', 'LOCATION (Note 1) ADDRESS', 'LOCATION (Note 1) CODE', 'LOCATION (Note 1) REMARKS', 'INVENTORY VALUATION METHOD (Note 2)',
            'UNIT PRICE', 'QUANTITY IN STOCKS', 'UNIT OF MEASUREMENT (In weight or volume) e.g., kilos, grams, liters, etc.)', 'TOTAL WEIGHT / VOLUME', 'TOTAL COST'], $rows[3]);
        $ascof = array_values(array_filter($rows, static fn (array $r): bool => $r[0] === 'BC12'))[0];
        $this->assertSame(['BC12', 'Ascof', '', 'O', 'stock', 'FIFO', '89.60', '50.000', 'Each', '', '4480.00'], $ascof);
    }

    public function test_the_inventory_list_marks_an_archived_branchs_stock_and_counts_it(): void
    {
        // #123 (owner, 2026-10-26: "mark archive"): a branch archived with 5 Ascof and 2 Insulin still on its shelves
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Old branch', 'deleted' => 1]);
        $this->db->insert('item_quantities', ['item_id' => 12, 'location_id' => 2, 'quantity' => 5000]);
        $this->db->insert('item_quantities', ['item_id' => 10, 'location_id' => 2, 'quantity' => 2000]);
        $rows = array_values(array_filter((new Bir_inventory($this->db))->rows('2025-12-31'), static fn (array $r): bool => $r['location_id'] === 2));
        $this->assertSame([[12, 5000, 44800, true], [10, 2000, 16000, true]], array_map(static fn (array $r): array => [$r['item_id'], $r['quantity'], $r['total'], $r['archived']], $rows));
        $active = array_values(array_filter((new Bir_inventory($this->db))->rows('2025-12-31'), static fn (array $r): bool => $r['location_id'] === 1));
        $this->assertFalse($active[0]['archived']);

        $this->setting('bir_inventory_method', 'fifo');
        $page = $this->page('inventory_list');
        [, $csv] = $page->csv($page->inputs(['as_of' => '2025-12-31']));
        $lines = self::csv_rows($csv);
        $old = array_values(array_filter($lines, static fn (array $r): bool => ($r[4] ?? '') === 'Old branch (archived)'));
        $this->assertSame([['BC12', 'Ascof', '', 'O', 'Old branch (archived)', 'FIFO', '89.60', '5.000', 'Each', '', '448.00'],
            ['BC10', 'Insulin', '', 'O', 'Old branch (archived)', 'FIFO', '80.00', '2.000', 'Each', '', '160.00']], $old, 'listed, marked, the location still code O (owned)');
        // the total is every unit the shop holds: the active branch's and the archived one's
        $total = array_values(array_filter($lines, static fn (array $r): bool => ($r[0] ?? '') === 'Total'))[0];
        $sum = 0;
        $body = array_slice($lines, 4, (int) array_search($total, $lines, true) - 4);
        foreach ($body as $r) {
            $sum += (int) round((float) $r[10] * 100);
        }
        $this->assertSame(['O'], array_values(array_unique(array_column($body, 3))), 'only item rows between the head and the total');
        $this->assertSame('Total', $total[0]);
        $this->assertSame(number_format($sum / 100, 2, '.', ''), $total[10]);
        $this->assertContains('160.00', array_column($old, 10));
        // the screen says so, the print marks it too
        $html = $page->html($page->inputs(['as_of' => '2025-12-31']));
        $this->assertStringContainsString('The list includes the stock still recorded at Old branch (archived)', $html);
        $this->assertStringContainsString('Old branch (archived)', $page->print_html($page->inputs(['as_of' => '2025-12-31'])));
    }

    public function test_without_the_shops_sales_only_ones_own_x_reading(): void
    {
        // #96: a second cashier rang the day's first sale
        $this->db->insert('people', ['person_id' => 5, 'first_name' => 'Other', 'last_name' => 'Cashier', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'other', 'password' => 'x', 'person_id' => 5, 'deleted' => 0, 'hash_version' => 2]);
        rpos_test_unlocked($this->db, fn () => $this->db->exec('UPDATE {sales} SET employee_id = 5 WHERE sale_id = :id', ['id' => $this->ids['plain']]));
        $tapes = function (array $context): string {
            $page = $this->page('x_reading', $context);

            return (string) preg_replace('/\s+/', '', html_entity_decode(strip_tags($page->html($page->inputs(['day' => '2026-07-01'])))));
        };
        // who sees the shop's sales: every cashier's reading
        $all = $tapes([]);
        $this->assertStringContainsString('Cashier:TestCashier', $all);
        $this->assertStringContainsString('Cashier:OtherCashier', $all);
        $this->assertStringNotContainsString('Onlyyourown', $all);
        // a cashier limited to their own: theirs only, and why
        $mine = $tapes(['employee' => 5]);
        $this->assertStringContainsString('Cashier:OtherCashier', $mine);
        $this->assertStringNotContainsString('Cashier:TestCashier', $mine);
        $this->assertStringContainsString('OnlyyourownX-Reading', $mine);
        $this->assertSame(1, substr_count($mine, 'X-READINGREPORT'));
        $this->assertStringNotContainsString('Cashier:OtherCashier', $tapes(['employee' => 1]));
        // and the print view the same
        $page = $this->page('x_reading', ['employee' => 5]);
        $print = (string) preg_replace('/\s+/', '', html_entity_decode(strip_tags($page->print_html($page->inputs(['day' => '2026-07-01'])))));
        $this->assertStringContainsString('Cashier:OtherCashier', $print);
        $this->assertStringNotContainsString('Cashier:TestCashier', $print);
        // nobody's sales that day: the empty state, never another cashier's
        $none = $tapes(['employee' => 77]);
        $this->assertStringNotContainsString('X-READINGREPORT', $none);
        $this->assertStringContainsString(str_replace(' ', '', Lang::line('rpos_bir_no_sales_day')), $none);

        // what the Reports page lists and opens: of the sales forms only the X-Reading
        $grants = ['reports', 'reports_sales', 'reports_receivings', 'reports_inventory'];
        $this->assertSame([['bir/x_reading', 'rpos_bir_x_reading'], ['bir/certificates', 'rpos_bir_certificates'], ['bir/inventory_list', 'rpos_bir_inventory_list']], Bir_catalog::listing($grants, false));
        $this->assertSame(Bir_catalog::listing($grants), Bir_catalog::listing($grants, true));
        foreach (array_keys(Bir_catalog::PAGES) as $form) {
            $this->assertTrue(Bir_catalog::may_open($form, $grants, true), $form);
            $this->assertSame(in_array($form, ['x_reading', 'certificates', 'inventory_list'], true), Bir_catalog::may_open($form, $grants, false), $form);
        }
        $this->assertFalse(Bir_catalog::may_open('x_reading', ['reports'], false), 'the X-Reading still needs Transactions');
        $this->assertFalse(Bir_catalog::may_open('nothing', $grants, true));
    }

    public function test_who_may_open_what(): void
    {
        // each form needs the grant of the records it reads
        $this->assertSame('reports_sales', Bir_catalog::page('sales_summary')['perm']);
        $this->assertSame('reports_sales', Bir_catalog::page('z_reading')['perm']);
        $this->assertSame('reports_sales', Bir_catalog::page('vat_return')['perm']);
        $this->assertSame('reports_receivings', Bir_catalog::page('certificates')['perm']);
        $this->assertSame('reports_inventory', Bir_catalog::page('inventory_list')['perm']);
        $this->assertNull(Bir_catalog::page('nothing'));
        // the Reports page's BIR card lists only what the person may open; none of it for a cashier
        $this->assertSame([], Bir_catalog::listing(['home', 'sales', 'sales_stock']));
        $sales_only = array_column(Bir_catalog::listing(['reports', 'reports_sales']), 0);
        $this->assertContains('bir/sales_summary', $sales_only);
        $this->assertNotContains('bir/certificates', $sales_only);
        $this->assertNotContains('bir/inventory_list', $sales_only);
        $this->assertSame([['bir/certificates', 'rpos_bir_certificates']], Bir_catalog::listing(['reports', 'reports_receivings']));
        // the grants as the controller checks them (Grants::has), on the people test shop's manager (reports_sales only)
        [$people, $file] = rpos_people_test_shop('bir_grants');
        try {
            $this->assertTrue(\Radiance\Grants::has($people, 3, Bir_catalog::page('sales_summary')['perm']));
            $this->assertFalse(\Radiance\Grants::has($people, 3, Bir_catalog::page('certificates')['perm']));
            $this->assertFalse(\Radiance\Grants::has($people, 4, Bir_catalog::page('z_reading')['perm']));
            $this->assertFalse(\Radiance\Grants::has_module($people, 4, 'reports'));
        } finally {
            rpos_people_test_drop($file);
        }
        // a stock location the person does not hold, a date that is not one, a range over a year: refused
        foreach ([[['location' => '7'], 403], [['from' => '2026-02-30'], 400], [['from' => '2024-01-01', 'to' => '2026-01-01'], 400]] as [$get, $status]) {
            try {
                $this->page('sales_summary')->inputs($get);
                $this->fail('refused: ' . json_encode($get));
            } catch (Bir_refusal $e) {
                $this->assertSame($status, $e->status);
            }
        }
        try {
            $this->page('vat_return')->inputs(['quarter' => '2026-08']);
            $this->fail('a month that starts no quarter');
        } catch (Bir_refusal $e) {
            $this->assertSame(400, $e->status);
        }
    }

    public function test_tin_quarters_and_codes(): void
    {
        $this->assertSame(['201277095', '00298'], Bir_shop::tin_parts('201-277-095-00298'));
        $this->assertSame(['005688783', '00000'], Bir_shop::tin_parts('005-688-783-000'));
        $this->assertSame(['946184796', '00003'], Bir_shop::tin_parts('946-184-796-0003'));
        $this->assertSame(['123456789', null], Bir_shop::tin_parts('123456789'));
        $this->assertSame(['123456789', '00012'], Bir_shop::tin_parts('123456789', '12'));
        $this->assertSame([null, null], Bir_shop::tin_parts('12-34'));
        $this->assertSame('201-277-095-00298', Bir_shop::format_tin('201 277 095 298'));
        $this->assertSame('n/a', Bir_shop::format_tin('n/a'));
        $shop = new Bir_shop(['business_tin' => '111-222-333', 'bir_branch_code' => '001', 'bir_vat_status' => 'vat', 'company' => 'PGT Pharmacy', 'bir_registered_name' => 'Juana Cruz']);
        $this->assertSame(['VAT REG TIN', '111-222-333-00001', 'Juana Cruz', 'PGT Pharmacy'], [$shop->tin_label(), $shop->tin(), $shop->registered_name(), $shop->trade_name()]);
        $this->assertSame('NON-VAT REG TIN', (new Bir_shop(['bir_vat_status' => 'non_vat']))->tin_label());

        $q = Bir_period::quarter('2026-07', 1);
        $this->assertSame(['2026-07-01', '2026-09-30', 3, ['2026-07', '2026-08', '2026-09'], '12/2026'], [$q['from'], $q['to'], $q['number'], $q['months'], $q['year_end']]);
        // a fiscal year from July: July is its 1st quarter, and the year ends in June
        $f = Bir_period::quarter('2026-07', 7);
        $this->assertSame([1, '06/2027'], [$f['number'], $f['year_end']]);
        $this->assertSame([3, '06/2027'], [Bir_period::quarter('2027-01', 7)['number'], Bir_period::quarter('2027-01', 7)['year_end']]);
        $this->assertNull(Bir_period::quarter('2026-08', 1));
        $this->assertSame('2026-07', Bir_period::last_closed_quarter('2026-10-25', 1));
        $this->assertSame('2026-10', Bir_period::quarter_key_of('2026-12-31', 1));
        $this->assertSame(['2026-10', '2026-07', '2026-04'], array_slice(array_keys(Bir_period::recent_quarters('2026-10-25', 1)), 0, 3));

        $this->assertSame('WC158', Bir_atc::on('WC850', '2025-10-09'));
        $this->assertSame('WC850', Bir_atc::on('WC850', '2025-10-10'));
        $this->assertSame(['1%', '2%', '0.5%'], [Bir_atc::rate_text('WI158'), Bir_atc::rate_text('WC160'), Bir_atc::rate_text('WC850')]);
        $this->assertSame(50, Bir_atc::tax(10000, 'WC850'));
        $this->assertTrue(Bir_atc::fits('WI158', 'I'));
        $this->assertFalse(Bir_atc::fits('WI158', 'C'));

        $this->assertSame(['1,206.00', '-6.02', '—', '1206.00', '', '0.86-', '0.00'], [Bir_format::amount(120600), Bir_format::amount(-602), Bir_format::amount(null), Bir_format::csv(120600), Bir_format::csv(null), Bir_format::short_over(-86), Bir_format::short_over(0)]);
        // a name a spreadsheet would run as a formula is quoted; a negative amount stays a number
        $this->assertSame("'=HYPERLINK(1),-6.02\r\n", Bir_format::csv_text([['=HYPERLINK(1)', '-6.02']]));
    }

    public function test_the_supplier_forms_bir_fields(): void
    {
        $taken = static fn (string $a): bool => false;
        $base = ['company_name' => 'UNILAB INC', 'category' => '0', 'first_name' => 'Uni', 'last_name' => 'Lab'];
        $this->assertNull(Supplier_rules::parse($base, $taken)['bir'], 'an older post without the BIR fields keeps the stored ones');
        $parsed = Supplier_rules::parse($base + ['bir_payee_type' => 'C', 'bir_vat_status' => 'V', 'bir_atc' => 'WC158', 'bir_registered_name' => ' Unilab, Inc. ', 'bir_registered_address' => '', 'bir_zip' => '1550'], $taken);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['payee_type' => 'C', 'vat_status' => 'V', 'atc' => 'WC158', 'registered_name' => 'Unilab, Inc.', 'registered_address' => '', 'zip' => '1550'], $parsed['bir']);
        $bad = Supplier_rules::parse($base + ['bir_payee_type' => 'X', 'bir_vat_status' => 'V', 'bir_atc' => 'WC999', 'bir_zip' => '15500'], $taken)['errors'];
        $this->assertSame(['rpos_people_choose', ['rpos_bir_supplier_payee_type']], $bad['bir_payee_type']);
        $this->assertSame(['rpos_people_choose', ['rpos_bir_supplier_atc']], $bad['bir_atc']);
        $this->assertSame(['rpos_bir_zip_invalid', []], $bad['bir_zip']);
        // a WC code (corporations) for an individual is refused
        $this->assertSame(['rpos_bir_supplier_atc_payee', []], Supplier_rules::parse($base + ['bir_payee_type' => 'I', 'bir_atc' => 'WC158'], $taken)['errors']['bir_atc']);

        $store = new Supplier_store($this->db);
        $id = $store->save(null, $parsed['person'], $parsed['supplier'], $parsed['bir']);
        $row = $store->supplier($id);
        $this->assertSame(['C', 'V', 'WC158', 'Unilab, Inc.', '1550'], [$row['bir_payee_type'], $row['bir_vat_status'], $row['bir_atc'], $row['bir_registered_name'], $row['bir_zip']]);
        // saved again without them: kept; with them changed: replaced (one row per supplier)
        $store->save($id, $parsed['person'], $parsed['supplier']);
        $this->assertSame('WC158', $store->supplier($id)['bir_atc']);
        $store->save($id, $parsed['person'], $parsed['supplier'], ['atc' => ''] + $parsed['bir']);
        $this->assertSame(['', 1], [$store->supplier($id)['bir_atc'], (int) $this->db->value('SELECT COUNT(*) FROM {rpos_bir_suppliers} WHERE person_id = :id', ['id' => $id])]);
        // a supplier without a BIR row reads as nothing set
        $this->db->insert('people', ['person_id' => 90, 'first_name' => 'No', 'last_name' => 'Row', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('suppliers', ['person_id' => 90, 'company_name' => 'NO ROW', 'agency_name' => '', 'category' => 0]);
        $this->assertSame(['', '', ''], [$store->supplier(90)['bir_payee_type'], $store->supplier(90)['bir_vat_status'], $store->supplier(90)['bir_atc']]);
    }

    public function test_the_tax_settings_take_the_bir_fields(): void
    {
        $ok = Rules::tax(['bir_registered_name' => 'Juana Cruz', 'bir_vat_status' => 'vat', 'bir_branch_code' => '00002', 'bir_rdo_code' => '077', 'bir_zip_code' => '6101',
            'bir_taxpayer_class' => 'micro', 'bir_twa' => '', 'bir_twa_since' => '2026-02-01', 'bir_inventory_method' => 'weighted_average', 'bir_income_tax_option' => 'graduated'], [], [], []);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['Juana Cruz', 'vat', '00002', '077', '6101', 'micro', '0', '2026-02-01', 'weighted_average'], array_map(static fn (string $k): string => $ok['values'][$k],
            ['bir_registered_name', 'bir_vat_status', 'bir_branch_code', 'bir_rdo_code', 'bir_zip_code', 'bir_taxpayer_class', 'bir_twa', 'bir_twa_since', 'bir_inventory_method']));
        $bad = Rules::tax(['bir_vat_status' => 'maybe', 'bir_branch_code' => '0001', 'bir_rdo_code' => '07-7', 'bir_zip_code' => '61', 'bir_twa_since' => '2026-02-30'], [], [], []);
        $this->assertSame(['bir_vat_status', 'bir_branch_code', 'bir_rdo_code', 'bir_zip_code', 'bir_twa_since'], array_keys($bad['errors']));
        $this->assertSame([], $bad['values']);
        // nothing posted: nothing written (an older Settings page keeps the stored values)
        $this->assertArrayNotHasKey('bir_vat_status', Rules::tax(['tax_id' => 'x'], [], [], [])['values']);
    }
}

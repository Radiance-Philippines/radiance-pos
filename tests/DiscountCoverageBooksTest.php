<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Pos\Coverage;
use Radiance\Pos\Num;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use RposConfig\Checks;

/*
 * Which goods the special discounts cover (#99) on a real shop file (the catalogue test shop: 12% VAT inside the prices,
 * destination tax): the marks Items > Categories and the item form save (Item_coverage) and how the register reads
 * them (SqliteStore), the sale's own record (rpos_sale_coverage) written in its transaction, the receipts (the BIR
 * receipt's VAT block, the default receipt's marks), the BIR books (E-1's special and ordinary discounts, the SC and NAAC
 * books with only the covered lines, a return of a mixed sale, the 2551Q's NAAC base), a BIR machine's figures, and the
 * setup check's review list. With no mark, nothing of today's figures moves.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_page.php';
require_once __DIR__ . '/../modules/items/Item_coverage.php';
require_once __DIR__ . '/../modules/sales/Sales_receipt.php';
require_once __DIR__ . '/../modules/sales/lang.php';
require_once __DIR__ . '/../modules/config/lib/Checks.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/golden/GoldenReplay.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/');
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class DiscountCoverageBooksTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'reports', 'rpos_reports', 'rpos_config', 'rpos_bir', 'rpos_setup', 'rpos_items', 'items', 'customers'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$this->db, $this->file] = rpos_catalogue_test_shop('cover');
        rpos_test_live_tables($this->db);
        $this->store = new SqliteStore($this->db);
        $this->db->transaction(function (Db $db): void {
            foreach ([10 => ['Ascof', 'MEDICINE'], 11 => ['Chips', 'Snacks '], 12 => ['Baby milk', 'Baby Care']] as $id => [$name, $category]) {
                $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => $category, 'item_number' => 'BC' . $id, 'description' => '', 'cost_price' => 6000, 'unit_price' => 11200,
                    'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '', 'pack_name' => 'Each']);
                $db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 500000]);
            }
            foreach ([30 => 'SC', 31 => 'PWD', 33 => 'NAAC', 34 => 'SP'] as $id => $code) {
                $db->insert('people', ['person_id' => $id, 'first_name' => 'Buyer', 'last_name' => $code, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
                $db->insert('customers', ['person_id' => $id, 'discount' => $code === 'SP' ? 1000 : 2000, 'discount_type' => 0, 'discount_code' => $code, 'taxable' => 1, 'consent' => 1, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => '']);
            }
            $db->insert('app_config', ['key' => 'sc_pwd_vat_exempt', 'value' => '1']);
        });
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function config(): array
    {
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }

        return $config;
    }

    private function coverage(): Item_coverage
    {
        return new Item_coverage($this->db, 1);
    }

    /** The pharmacy's marks: snacks covered by no code, baby care by Solo Parent only, medicine by all but Solo Parent */
    private function mark(): void
    {
        $this->coverage()->save_category('Snacks', array_fill_keys(Coverage::CODES, false), '2026-06-30 08:00:00');
        $this->coverage()->save_category('baby care', ['SC' => false, 'PWD' => false, 'NAAC' => false, 'SP' => true], '2026-06-30 08:00:00');
        $this->coverage()->save_category('MEDICINE', ['SP' => false], '2026-06-30 08:00:00');
    }

    /**
     * Ring a sale at $time: each [item, quantity, line discount %], for $customer, paid in exact cash, the buyer's ID
     * typed; on $machine when given; $receipt in return mode ("POS n")
     */
    private function ring(string $time, array $lines, ?string $customer = null, ?string $receipt = null, ?int $machine = null): int
    {
        $register = new Register($this->store, 1, new DateTimeImmutable($time));
        $register->machine = $machine !== null ? new Bir_counter($this->db, $machine) : null;
        if ($receipt !== null) {
            $register->change_mode('return');
            $register->add($receipt);
        }
        if ($customer !== null) {
            $register->select_customer($customer);
        }
        foreach ($lines as $line) {
            $register->add($line[0]);
            if (isset($line[2])) {
                $page = $register->index();
                $row = end($page['lines']);
                $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => $line[1], 'discount' => $line[2], 'discount_type' => '0', 'description' => '', 'serialnumber' => '']);
            }
        }
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        GoldenReplay::type_buyer_id($register);
        $done = $this->store->transaction(fn () => $register->complete());
        $this->assertNotNull($done, 'the sale at ' . $time . ' completes');

        return (int) $done['sale_id_num'];
    }

    private function sales(string $from = '2026-07-01', string $to = '2026-07-02'): array
    {
        return array_column((new Bir_sales($this->db, $this->config()))->sales($from, $to), null, 'id');
    }

    // ------------------------------------------------------------------------------------------------ the marks

    public function test_the_screens_marks_are_what_the_register_reads(): void
    {
        $this->assertTrue($this->coverage()->ready());
        // no mark: covered by every code, as before
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_DEFAULT, 'category' => 'Snacks'], $this->store->discount_coverage(11, 'SC'));
        $this->mark();
        // the category's own text without its trailing space, compared without case
        $this->assertSame(['covered' => false, 'source' => Coverage::FROM_CATEGORY, 'category' => 'Snacks'], $this->store->discount_coverage(11, 'PWD'));
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_CATEGORY, 'category' => 'Baby Care'], $this->store->discount_coverage(12, 'SP'));
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_DEFAULT, 'category' => 'MEDICINE'], $this->store->discount_coverage(10, 'SC'));
        // an item's own marks win over its category's, and can be taken away again
        $this->coverage()->save_items([11], ['SC' => true, 'PWD' => false, 'NAAC' => false, 'SP' => false], '2026-06-30 09:00:00');
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_ITEM, 'category' => 'Snacks'], $this->store->discount_coverage(11, 'SC'));
        $this->assertSame(['SC' => true, 'PWD' => false, 'NAAC' => false, 'SP' => false], $this->coverage()->item_marks(11));
        $this->coverage()->save_items([11], null, '2026-06-30 09:05:00');
        $this->assertNull($this->coverage()->item_marks(11));
        $this->assertFalse($this->store->discount_coverage(11, 'SC')['covered']);
        // who and when
        $stamp = $this->db->row("SELECT updated_at, updated_by FROM {rpos_category_coverage} WHERE category = 'snacks' AND code = 'SC'");
        $this->assertSame(['2026-06-30 08:00:00', 1], [(string) $stamp['updated_at'], (int) $stamp['updated_by']]);
        // the form's post: nothing (an old form, Bulk Edit's "do nothing"), the category's, or its own
        $this->assertNull(Item_coverage::parse([]));
        $this->assertNull(Item_coverage::parse(['rpos_cover_mode' => '']));
        $this->assertSame(['mode' => 'category', 'marks' => null], Item_coverage::parse(['rpos_cover_mode' => 'category', 'rpos_cover' => ['SC' => '1']]));
        $this->assertSame(['mode' => 'own', 'marks' => ['SC' => true, 'PWD' => false, 'NAAC' => true, 'SP' => false]], Item_coverage::parse(['rpos_cover_mode' => 'own', 'rpos_cover' => ['SC' => '1', 'NAAC' => '1', 'XX' => '1']]));
    }

    public function test_the_categories_list_and_the_setup_checks_review(): void
    {
        $this->db->insert('items', ['item_id' => 13, 'name' => 'Shampoo', 'category' => 'Personal Care', 'item_number' => 'BC13', 'description' => '', 'cost_price' => 100, 'unit_price' => 200,
            'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '', 'pack_name' => 'Each']);
        $rows = array_column($this->coverage()->categories(), null, 'category');
        $this->assertArrayHasKey('Snacks', $rows, 'the trailing space dropped');
        $this->assertSame([Coverage::CODES, Coverage::CODES, ['PWD', 'NAAC'], []], [$rows['Snacks']['review'], $rows['Personal Care']['review'], $rows['Baby Care']['review'], $rows['MEDICINE']['review']]);
        $this->assertSame(Item_coverage::all_covered(), $rows['Snacks']['marks']);
        $review = Item_coverage::review($this->db);
        $this->assertSame(['Baby Care', 'Personal Care', 'Snacks'], array_column($review['categories'], 'category'));
        $this->assertTrue($review['sp_everything']);
        $ids = array_column(Checks::shop(['rpos_cash_open_required' => '1'], [], $review), 'id');
        $this->assertSame(['coverage_review', 'coverage_sp_everything'], $ids);
        $this->assertStringContainsString('3 categories do not look like medicine', Checks::shop(['rpos_cash_open_required' => '1'], [], $review)[0]['message']);
        // reviewed: a saved mark (covered or not) takes a category off the list; any Solo Parent mark answers that warning
        $this->mark();
        $this->coverage()->save_category('Personal Care', array_fill_keys(Coverage::CODES, true), '2026-06-30 08:00:00');
        $review = Item_coverage::review($this->db);
        $this->assertSame([[], false], [$review['categories'], $review['sp_everything']]);
        $this->assertSame([], Checks::shop(['rpos_cash_open_required' => '1'], [], $review));
        $rows = array_column($this->coverage()->categories(), null, 'category');
        $this->assertSame(['SC' => false, 'PWD' => false, 'NAAC' => false, 'SP' => true], $rows['Baby Care']['marks']);
        $this->assertTrue($rows['Baby Care']['saved']);
        // the review words: English and Filipino
        $this->assertSame([Coverage::CODES, Coverage::CODES, [], ['PWD', 'NAAC']], array_map([Item_coverage::class, 'doubtful'], ['Mga Pagkain', 'TOILETRIES', 'Antibiotics', 'Infant formula']));
    }

    /** A modules/items view with its data, as HTML */
    private static function view(string $name, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/modules/items/views/' . $name . '.php';

        return (string) ob_get_clean();
    }

    public function test_the_screens_draw_the_marks(): void
    {
        $this->mark();
        $rows = array_column($this->coverage()->categories(), null, 'category');
        $snacks = self::view('categories_row', ['row' => $rows['Snacks']]);
        $this->assertSame(4, substr_count($snacks, 'role="switch" aria-checked="false"'), 'every code switched off');
        $this->assertStringContainsString('hx-post="http://shop.test/demo/items/save_category"', $snacks);
        $this->assertStringContainsString(htmlspecialchars('{"category":"Snacks","code":"SC","covered":"1"}', ENT_QUOTES), $snacks);
        $this->assertStringContainsString('disabled' . " hx-post=\"http://shop.test/demo/items/save_category\" hx-vals=\"" . htmlspecialchars('{"category":"Snacks","all":"0"}', ENT_QUOTES), $snacks, 'Cover none is done already');
        // a category no one saved, whose name is not medicine's: the review badge, and Cover all offered to keep it
        $this->db->insert('items', ['item_id' => 13, 'name' => 'Shampoo', 'category' => 'Personal Care', 'item_number' => 'BC13', 'description' => '', 'cost_price' => 100, 'unit_price' => 200,
            'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '', 'pack_name' => 'Each']);
        $care = self::view('categories_row', ['row' => $this->coverage()->category('personal care')]);
        $this->assertStringContainsString('Not medicine? Review', $care);
        $this->assertSame(4, substr_count($care, 'aria-checked="true"'));
        $this->assertStringNotContainsString('disabled hx-post="http://shop.test/demo/items/save_category" hx-vals="' . htmlspecialchars('{"category":"Personal Care","all":"1"}', ENT_QUOTES), $care);
        $page = self::view('categories', ['rows_html' => $snacks . $care, 'count' => 2, 'ready' => true]);
        $this->assertStringContainsString('At a drugstore, generic and branded medicines only.', $page);
        $this->assertStringContainsString('VAT stays', $page);
        // the item form's block: its category's marks, or its own
        $form = (string) preg_replace('/\s+/', ' ', strip_tags(self::view('coverage', ['category' => 'Baby Care', 'category_marks' => $this->coverage()->category_marks('Baby Care'), 'own' => null])));
        $this->assertStringContainsString('Same as its category (Baby Care): Solo Parent', $form);
        $own = self::view('coverage', ['category' => 'Snacks', 'category_marks' => $this->coverage()->category_marks('Snacks'), 'own' => ['SC' => true, 'PWD' => false, 'NAAC' => false, 'SP' => false]]);
        $this->assertStringContainsString('value="own" checked', $own);
        $this->assertStringContainsString('name="rpos_cover[SC]" value="1" checked', $own);
        $this->assertStringContainsString('Same as its category (Snacks): none', (string) preg_replace('/\s+/', ' ', strip_tags($own)));
        $bulk = self::view('coverage_bulk', ['chosen' => null]);
        $this->assertStringContainsString('name="rpos_cover_mode" value="" checked', $bulk, 'Bulk Edit does nothing unless asked');
        // the item form and Bulk Edit take each block with one line
        $this->assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__) . '/modules/items/views/form.php'), '$coverage_html'));
        $this->assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__) . '/modules/items/views/bulk.php'), '$coverage_html'));
    }

    // ------------------------------------------------------------------------------------------------ the sale and the receipts

    public function test_a_mixed_sale_keeps_its_coverage_and_prints_it(): void
    {
        $this->mark();
        $id = $this->ring('2026-07-01 10:00:00', [['10', '1'], ['11', '1']], '30');
        $this->assertSame([[10, 'SC', 1, 1], [11, 'SC', 0, 0]], array_map(static fn (array $r): array => [(int) $r['item_id'], $r['code'], (int) $r['covered'], (int) $r['vat_exempt']],
            $this->db->select('SELECT * FROM {rpos_sale_coverage} WHERE sale_id = :id ORDER BY item_id', ['id' => $id])));
        // the BIR receipt's VAT block: the chips VATable, the medicine exempt with its VAT exemption
        $shop = new Shop($this->config());
        $this->assertTrue(Sales_print::was_vat_exempt($this->store, $shop, $id, $this->store->customer(30)));
        $bir = Sales_print::bir($this->store, $shop, $id, ['customer_id' => 30, 'total' => Num::zero(), 'discount' => Num::zero()], true);
        $this->assertSame(['100', '80', '0', '12', '12'], [$bir['vat_sales']->text(), $bir['non_vat']->text(), $bir['zero_rated']->text(), $bir['vat']->text(), $bir['vat_exemption']->text()]);

        $print = function (string $template, int $id, array $more = []): string {
            AppConfig::set_all($more + ['receipt_template' => $template, 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'receipt_show_taxes' => '1'] + $this->config());
            $register = new Register($this->store, 1, new DateTimeImmutable('2026-07-01 12:00:00'));
            $sale = $this->store->rows('sales', ['sale_id' => $id])[0];
            $r = (new Sales_receipt($this->db, $this->store, $register, 1))->data($register->receipt($id), $sale, (string) $sale['sale_time'], 1);
            $r['kind'] = 'invoice';
            ob_start();
            require dirname(__DIR__) . '/modules/sales/views/' . $template . '.php';

            return (string) preg_replace('/\s+/', ' ', strip_tags((string) ob_get_clean()));
        };
        $default = $print('receipt_default', $id);
        $this->assertStringContainsString('Ascof [SC]', $default);
        $this->assertStringNotContainsString('Chips [SC]', $default);
        $this->assertStringContainsString('[SC] = with the SC discount; the other items at their own price, with VAT.', $default);
        // C1 (#404): a VAT shop's default receipt breaks the VAT down under CHANGE, the exempt sales and the exemption in it
        // (the special block keeps only its note)
        $this->assertStringContainsString('CHANGE ₱0.00 VATable Sales ₱100.00 VAT Amount (12%) ₱12.00 VAT-Exempt Sales ₱80.00 Zero-Rated Sales ₱0.00 VAT Exemption ₱12.00', $default);
        $this->assertStringNotContainsString('VAT-Exempt Sales:', $default);
        $this->assertStringContainsString('SC Discount', $default, 'the covered line names its code');
        // a non-VAT shop's default receipt: no breakdown; the special block says what the discount was on, as before
        $non_vat = $print('receipt_default', $id, ['bir_vat_status' => 'non_vat']);
        $this->assertStringNotContainsString('VATable Sales', $non_vat);
        $this->assertStringContainsString('VAT-Exempt Sales: ₱80.00', $non_vat);
        $this->assertStringContainsString('VAT Exemption: ₱12.00', $non_vat);
        foreach (['receipt_short', 'receipt_tablet_long', 'receipt_tablet_short', 'receipt_bir'] as $template) {
            $html = $print($template, $id);
            $this->assertStringContainsString('Ascof [SC]', $html, $template);
            $this->assertStringContainsString('[SC] = with the SC discount', $html, $template);
        }
        $this->assertStringContainsString('VAT Exemption : ₱12.00', $print('receipt_bir', $id));

        // an SC sale whose lines are all covered prints exactly as before: no marks, no note
        $all = $this->ring('2026-07-01 11:00:00', [['10', '1']], '30');
        $this->assertSame([], $this->store->sale_coverage($all));
        $html = $print('receipt_default', $all);
        $this->assertStringNotContainsString('[SC]', $html);
        $this->assertStringContainsString('SC Discount', $html);
    }

    // ------------------------------------------------------------------------------------------------ the BIR books

    public function test_e1_counts_only_the_covered_lines_as_the_special_sale(): void
    {
        $this->mark();
        $mixed = $this->ring('2026-07-01 10:00:00', [['10', '1'], ['11', '1', '10']], '30');      // Ascof SC 20% VAT-free; chips with a 10% promo
        $naac = $this->ring('2026-07-01 11:00:00', [['10', '1'], ['11', '1']], '33');              // NAAC keeps its VAT
        $sp = $this->ring('2026-07-01 12:00:00', [['12', '1'], ['10', '1']], '34');                // the baby milk only
        $by = $this->sales();

        $s = $by[$mixed];
        // gross 224.00 = 212.00 shelf + the 12.00 the medicine's exemption took off; discounts 20.00 (SC) + 11.20 (promo, 1.20 VAT inside)
        $this->assertSame(['SC', true, true, 21200, 3120, 22400, 1080, 9000, 8000, 1200, 120], array_map(fn ($k) => $s[$k], ['code', 'exempt_sale', 'partial', 'base', 'discount', 'gross', 'vat', 'vatable', 'exempt', 'exempt_vat', 'disc_vat']));
        $this->assertSame(['lines' => 1, 'base' => 10000, 'discount' => 2000, 'disc20' => 2000, 'disc5' => 0, 'odd_discount' => false, 'vat' => 0, 'disc_vat' => 0, 'exempt_vat' => 1200, 'gross' => 11200, 'disc_ex' => 2000, 'amount' => 8000], $s['special']);
        $this->assertSame([1000, 120], [$s['odisc_ex'], $s['odisc_vat']], 'the promo on the chips is an ordinary discount, net of its VAT');
        $this->assertSame($s['vatable'] + $s['exempt'] + $s['zero'], $s['gross'] - $s['disc_ex'] - ($s['vat'] + $s['disc_vat'] + $s['exempt_vat']));

        $n = $by[$naac];
        $this->assertSame(['NAAC', false, 22400, 2240, 2160], array_map(fn ($k) => $n[$k], ['code', 'exempt_sale', 'gross', 'discount', 'vat']));
        $this->assertSame([11200, 2240, 960, 240, 8960], [$n['special']['gross'], $n['special']['discount'], $n['special']['vat'], $n['special']['disc_vat'], $n['special']['amount']]);
        $this->assertSame([0, 0], [$n['odisc_ex'], $n['odisc_vat']]);
        $p = $by[$sp];
        $this->assertSame([1, 10000, 1000, 1200], [$p['special']['lines'], $p['special']['base'], $p['special']['discount'], $p['special']['exempt_vat']]);

        [$day] = (new Bir_sales($this->db, $this->config()))->days('2026-07-01', '2026-07-01');
        // SC [11] 20.00, NAAC 20.00 (22.40 less its 2.40 VAT), Solo Parent 10.00; Others [13] the promo's 10.00
        $this->assertSame([2000, 0, 2000, 1000, 1000], [$day['sc_disc'], $day['pwd_disc'], $day['naac_disc'], $day['sp_disc'], $day['other_disc']]);
        // VAT adjustments: SC [17] its exemption 12.00; Others [19] the promo's 1.20 + NAAC's 2.40 + Solo Parent's exemption 12.00
        $this->assertSame([1200, 1560], [$day['sc_vat'], $day['other_vat']]);
        // VATable: the promo chips 90.00, NAAC's medicine 80.00 and chips 100.00, Solo Parent's medicine 100.00; exempt:
        // the SC medicine 80.00 and the baby milk 90.00
        $this->assertSame([37000, 17000], [$day['vatable'], $day['exempt']]);
        $this->assertSame(0, $day['residual']);
        $this->assertSame($day['gross'] - $day['deductions'] - $day['vat'], $day['net']);
    }

    public function test_the_special_books_list_only_the_covered_lines_and_a_return_takes_them_back(): void
    {
        $this->mark();
        $mixed = $this->ring('2026-07-01 10:00:00', [['10', '1'], ['11', '1']], '30');
        $this->ring('2026-07-01 10:30:00', [['11', '1']], '30');                                 // the snack alone: no SC sale at all
        $naac = $this->ring('2026-07-01 11:00:00', [['10', '1'], ['11', '1']], '33');
        // the marks change; the return of the mixed sale gives back what it was rung with
        $this->coverage()->save_category('MEDICINE', ['SC' => false], '2026-07-02 08:00:00');
        $return = $this->ring('2026-07-02 09:00:00', [], null, 'POS ' . $mixed);
        $this->assertSame([10 => true, 11 => false], array_map(static fn (array $r): bool => $r['covered'], $this->store->sale_coverage($return)));

        $page = new Bir_page('sales_book', $this->db, $this->config(), ['now' => '2026-10-25 10:00:00', 'user' => 'super', 'software' => 'Radiance POS 3.0.0', 'receivings' => true, 'settings' => true, 'locations' => [1 => 'stock']]);
        $rows = (fn (array $in): array => $this->book_rows($in))->call($page, ['book' => 'sc', 'from' => '2026-07-01', 'to' => '2026-07-02', 'location' => null]);
        $this->assertSame(['POS ' . $mixed, 'POS ' . $return], array_column($rows, 'number'), 'the snack-only sale is not an SC sale');
        $this->assertSame([11200, 1200, 10000, 2000, 2000, 8000, true], array_map(fn ($k) => $rows[0][$k], ['sales', 'vat', 'exempt', 'disc20', 'discount', 'net', 'partial']));
        $this->assertStringContainsString('Only the 1 items the discount covers (the other 1 are ordinary sales)', $rows[0]['remarks']);
        // a return gives back the VAT-free price (as every return of an exempt sale: no exemption of its own)
        $this->assertSame([-10000, 0, -10000, -2000, -8000], array_map(fn ($k) => $rows[1][$k], ['sales', 'vat', 'exempt', 'discount', 'net']));
        $this->assertStringContainsString('Return', $rows[1]['remarks']);
        $naac_rows = (fn (array $in): array => $this->book_rows($in))->call($page, ['book' => 'naac', 'from' => '2026-07-01', 'to' => '2026-07-02', 'location' => null]);
        $this->assertSame([['POS ' . $naac, 11200, 1200, 2240, 8960]], array_map(static fn (array $r): array => [$r['number'], $r['sales'], $r['vat'], $r['discount'], $r['net']], $naac_rows));
        // the return day: the chips' VAT comes back as VAT on returns, the medicine as VAT-exempt
        [, $day2] = (new Bir_sales($this->db, $this->config()))->days('2026-07-01', '2026-07-02');
        $this->assertSame([10000 + 8000, 1200, -10000, -8000], [$day2['returns'], $day2['return_vat'], $day2['vatable'], $day2['exempt']]);
        // the 2551Q: NAAC's 20% stays in the 3% base, only on the line its code covered
        $by = $this->sales('2026-07-01', '2026-07-01');
        $this->assertSame(2240, $by[$naac]['special']['discount']);
    }

    public function test_a_machine_keeps_the_ordinary_discount_beside_the_invoice(): void
    {
        $this->mark();
        $machine = (new Bir_machines($this->db))->save(null, ['name' => 'Counter 1', 'location_id' => 1, 'min' => 'MIN-1', 'serial_no' => 'SN-1', 'ptu_no' => 'PTU-1', 'ptu_date' => '2026-01-15'], '2026-06-30 08:00:00');
        $mixed = $this->ring('2026-07-01 10:00:00', [['10', '1'], ['11', '1', '10']], '30', null, $machine);
        $plain = $this->ring('2026-07-01 11:00:00', [['10', '1']], '30', null, $machine);
        $entries = $this->db->select('SELECT e.sale_id, d.odisc_ex, d.odisc_vat FROM {rpos_machine_sales} e LEFT JOIN {rpos_machine_discounts} d ON d.entry_id = e.entry_id ORDER BY e.entry_id');
        $this->assertSame([[$mixed, 1000, 120], [$plain, null, null]], array_map(static fn (array $r): array => [(int) $r['sale_id'], $r['odisc_ex'] === null ? null : (int) $r['odisc_ex'], $r['odisc_vat'] === null ? null : (int) $r['odisc_vat']], $entries));
        $day = Bir_sales::day_row('2026-07-01', (new Bir_machines($this->db))->events($machine, '2026-07-01 00:00:00', '2026-07-02 00:00:00'));
        $this->assertSame([4000, 1000, 2400, 120], [$day['sc_disc'], $day['other_disc'], $day['sc_vat'], $day['other_vat']]);
        // the same day worked out from the sales agrees
        [$worked] = (new Bir_sales($this->db, $this->config()))->days('2026-07-01', '2026-07-01');
        $this->assertSame([$worked['sc_disc'], $worked['other_disc'], $worked['sc_vat'], $worked['other_vat']], [$day['sc_disc'], $day['other_disc'], $day['sc_vat'], $day['other_vat']]);
    }

    public function test_without_a_mark_the_books_are_as_before(): void
    {
        // the same carts in a shop that never marked anything: every line covered, no coverage kept, no ordinary part
        $mixed = $this->ring('2026-07-01 10:00:00', [['10', '1'], ['11', '1']], '30');
        $this->assertSame([], $this->store->sale_coverage($mixed));
        $s = $this->sales()[$mixed];
        $this->assertSame([false, 0, 0, 20000, 4000, 2400], [$s['partial'], $s['odisc_ex'], $s['odisc_vat'], $s['base'], $s['discount'], $s['exempt_vat']]);
        $this->assertSame(['lines' => 2, 'base' => 20000, 'discount' => 4000, 'disc20' => 4000, 'disc5' => 0, 'odd_discount' => false, 'vat' => 0, 'disc_vat' => 0, 'exempt_vat' => 2400, 'gross' => 22400, 'disc_ex' => 4000, 'amount' => 16000], $s['special']);
        [$day] = (new Bir_sales($this->db, $this->config()))->days('2026-07-01', '2026-07-01');
        $this->assertSame([4000, 0, 2400, 0], [$day['sc_disc'], $day['other_disc'], $day['sc_vat'], $day['other_vat']]);
    }
}

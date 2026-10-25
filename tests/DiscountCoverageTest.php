<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\Coverage;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Register;
use Radiance\Pos\RegisterState;
use Radiance\Pos\SaveRows;

/*
 * Which goods the special discounts cover (#99; core/Pos/Coverage, migrations/0015) at the register, on an in-memory
 * shop: with no mark every line is covered (today's money, the golden master's); a category or item unmarked for a code
 * keeps its price and VAT for that code's buyer while the covered lines get the discount and, for SC / PWD / Solo
 * Parent with the shop's exemption on, lose their VAT; NAAC keeps its VAT; each code has its own marks. Destination tax
 * (the shops' setup: 12% inside the price), the base system with the VAT inside the price and with it added on top, a
 * customer chosen after the items, kits, suspended and resumed sales, a return by receipt of a mixed sale (as rung, even
 * after the marks change) and the reprint.
 */
final class DiscountCoverageTest extends TestCase
{
    private MemoryStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'customers', 'giftcards'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        $this->store = self::shop('destination');
    }

    /**
     * A shop with 12% VAT: 'destination' (the shops' own: a tax code whose jurisdiction is inside the price),
     * 'included' (the base system, each item's own 12% inside its price) or 'added' (the base system, added on top).
     * Items: 1 Ascof (Medicine), 2 Chips (Snacks), 3 Walker (Medical Supplies), 4 Baby milk (Baby Care), 5 Glucose
     * drink (Snacks), all 112.00 (100.00 when the VAT is added on top). Customers: 101 SC, 102 PWD, 103 NAAC, 104 SP,
     * 105 a customer with a plain 5% discount and no code.
     */
    private static function shop(string $tax): MemoryStore
    {
        $store = new MemoryStore();
        $config = ['tax_included' => $tax === 'added' ? '0' : '1', 'use_destination_based_tax' => $tax === 'destination' ? '1' : '0', 'default_tax_code' => '1',
            'default_tax_category' => '1', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2', 'cash_rounding_code' => '1',
            'currency_symbol' => '₱', 'thousands_separator' => '1', 'sales_invoice_format' => '{CO}', 'invoice_enable' => '1', 'sales_quote_format' => 'Q-{QCO}',
            'work_order_format' => 'W{WSEQ:000000}', 'work_order_enable' => '1', 'default_sales_discount' => '0', 'default_sales_discount_type' => '0',
            'sc_pwd_vat_exempt' => '1', 'line_sequence' => ''];
        if ($tax === 'destination') {
            $config['tax_included'] = '0';
        }
        foreach ($config as $key => $value) {
            $store->seed('app_config', ['key' => $key, 'value' => $value]);
        }
        $store->seed('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $store->seed('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $store->seed('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $store->seed('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => '12', 'tax_rounding_code' => 1]);
        $price = $tax === 'added' ? '100.00' : '112.00';
        foreach ([1 => ['Ascof', 'Medicine'], 2 => ['Chips', 'Snacks'], 3 => ['Walker', 'Medical Supplies'], 4 => ['Baby milk', 'Baby Care'], 5 => ['Glucose drink', 'Snacks ']] as $id => [$name, $category]) {
            $store->seed('items', ['name' => $name, 'category' => $category, 'description' => '', 'cost_price' => '60.00', 'unit_price' => $price, 'item_id' => $id,
                'item_number' => 'BC' . $id, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '']);
            $store->seed('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => '100']);
            if ($tax !== 'destination') {
                $store->seed('items_taxes', ['item_id' => $id, 'name' => 'VAT', 'percent' => '12']);
            }
        }
        foreach ([101 => ['SC', '20'], 102 => ['PWD', '20'], 103 => ['NAAC', '20'], 104 => ['SP', '10'], 105 => ['', '5']] as $id => [$code, $discount]) {
            $store->seed('people', ['first_name' => 'Customer', 'last_name' => (string) $id, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
                'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => $id]);
            $store->seed('customers', ['person_id' => $id, 'taxable' => 1, 'tax_id' => '', 'discount' => $discount, 'discount_type' => 0, 'discount_code' => $code,
                'package_id' => null, 'points' => null, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
        }
        // the pharmacy's marks: snacks are covered by no code, medical supplies by SC only, baby care by Solo Parent only,
        // medicine by every code but Solo Parent's (a medicine for the child is the item's own mark), and the glucose
        // drink (a snack) is covered for SC as an item of its own
        foreach (Coverage::CODES as $code) {
            $store->mark_category('Snacks', $code, false);
            $store->mark_category('Medical Supplies', $code, $code === 'SC');
            $store->mark_category('Baby Care', $code, $code === 'SP');
        }
        $store->mark_category('medicine', 'SP', false);
        $store->mark_item(5, 'SC', true);

        return $store;
    }

    private function register(?MemoryStore $store = null): Register
    {
        return new Register($store ?? $this->store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
    }

    /** A register with these items for $customer (the customer first, as cashiers do) */
    private function rung(string $customer, array $items, ?MemoryStore $store = null): Register
    {
        $register = $this->register($store);
        $register->select_customer($customer);
        foreach ($items as $item) {
            $register->add($item);
        }

        return $register;
    }

    /** item_id => [unit price, discount %, line total after discount] as the page shows them */
    private static function lines(array $page): array
    {
        $out = [];
        foreach ($page['lines'] as $line) {
            $out[$line['item_id']] = [$line['price']->text(2), $line['discount']->text(2), $line['discounted_total']->round(2)->text(2)];
        }
        ksort($out);

        return $out;
    }

    private static function tax(array $page): string
    {
        return $page['taxes'] === [] ? '0.00' : $page['taxes'][0]['sale_tax_amount']->round(2)->text(2);
    }

    private function config(string $key, string $value, ?MemoryStore $store = null): void
    {
        ($store ?? $this->store)->update('app_config', ['key' => $key], ['value' => $value]);
    }

    // ------------------------------------------------------------------------------------------------ the default

    public function test_without_a_mark_every_line_is_covered_as_before(): void
    {
        $store = new MemoryStore();
        foreach (['Snacks', 'Medicine'] as $category) {
            $this->assertSame(['covered' => true, 'source' => Coverage::FROM_DEFAULT, 'category' => ''], $store->discount_coverage(1, 'SC'), $category);
        }
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_DEFAULT], Coverage::resolve(null, null));
        $this->assertSame(['covered' => false, 'source' => Coverage::FROM_CATEGORY], Coverage::resolve(null, false));
        $this->assertSame(['covered' => true, 'source' => Coverage::FROM_ITEM], Coverage::resolve(true, false));
        $this->assertSame('Snacks', Coverage::category('Snacks  '));
        // the same SC sale of a medicine and a snack in a shop that never marked anything: both lines 20% and VAT-free
        $plain = self::shop('destination');
        foreach (Coverage::CODES as $code) {
            foreach (['Snacks', 'Medical Supplies', 'Baby Care', 'medicine'] as $category) {
                $plain->mark_category($category, $code, null);
            }
        }
        $plain->mark_item(5, 'SC', null);
        $page = $this->rung('101', ['1', '2'], $plain)->index();
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['100.00', '20.00', '80.00']], self::lines($page));
        $this->assertSame(['160', [], true], [$page['total']->text(), $page['taxes'], $page['vat_exempt']]);
        $this->assertSame(['code' => 'SC', 'lines' => 2, 'covered' => 2, 'vat_exempt' => 2], $page['special']);
        $register = $this->rung('101', ['1', '2'], $plain);
        $register->add_payment('Cash', '160');
        $register->set_buyer(['id_number' => 'OSCA-1']);
        $register->complete();
        $this->assertSame([], $plain->sale_coverage(1), 'an all-covered sale keeps no coverage rows (as every sale before #99)');
    }

    // ------------------------------------------------------------------------------------------------ mixed carts

    public function test_sc_gets_the_discount_and_the_exemption_only_on_the_covered_lines(): void
    {
        $register = $this->rung('101', ['1', '2', '3', '5']);
        $page = $register->index();
        // Ascof, the walker (SC's medical supply) and the glucose drink (the item's own mark): 112.00 -> 100.00 -> 80.00;
        // the chips keep their price, VAT inside
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00'], 3 => ['100.00', '20.00', '80.00'], 5 => ['100.00', '20.00', '80.00']], self::lines($page));
        $this->assertSame(['352', '12.00', true], [$page['total']->text(), self::tax($page), $page['vat_exempt']]);
        $this->assertSame('112', $page['taxes'][0]['sale_tax_basis']->text());
        $this->assertSame(['code' => 'SC', 'lines' => 4, 'covered' => 3, 'vat_exempt' => 3], $page['special']);
        $special = array_column(array_map(static fn (array $l): array => ['id' => $l['item_id']] + $l['special'], $page['lines']), null, 'id');
        $this->assertSame([false, false, Coverage::FROM_CATEGORY, 'Snacks'], [$special[2]['covered'], $special[2]['vat_exempt'], $special[2]['source'], $special[2]['category']]);
        $this->assertSame([true, true, Coverage::FROM_ITEM], [$special[5]['covered'], $special[5]['vat_exempt'], $special[5]['source']]);
        $this->assertSame([true, Coverage::FROM_DEFAULT, 'Medicine'], [$special[1]['covered'], $special[1]['source'], $special[1]['category']]);

        $register->add_payment('Cash', '352');
        $register->set_buyer(['id_number' => 'OSCA-1001']);
        $this->assertSame('POS 1', $register->complete()['sale_id']);
        $items = array_column($this->store->rows('sales_items'), null, 'item_id');
        $this->assertSame([10000, 2000], [$items[1]['item_unit_price'], $items[1]['discount']]);
        $this->assertSame([11200, 0], [$items[2]['item_unit_price'], $items[2]['discount']]);
        $taxes = $this->store->rows('sales_taxes');
        $this->assertCount(1, $taxes);
        $this->assertSame([120000, 1120000], [$taxes[0]['sale_tax_amount'], $taxes[0]['sale_tax_basis']]);   // 12.0000 on 112.0000
        $this->assertSame([2], array_values(array_unique(array_column($this->store->rows('sales_items_taxes'), 'item_id'))), 'only the chips were taxed');
        $this->assertSame([
            1 => ['code' => 'SC', 'covered' => true, 'vat_exempt' => true], 2 => ['code' => 'SC', 'covered' => false, 'vat_exempt' => false],
            3 => ['code' => 'SC', 'covered' => true, 'vat_exempt' => true], 5 => ['code' => 'SC', 'covered' => true, 'vat_exempt' => true],
        ], $this->store->sale_coverage(1));
    }

    public function test_pwd_has_marks_of_its_own(): void
    {
        // the walker is SC's (RR 7-2010 Sec. 6(b)), not a PWD's (RR 5-2017: medicines at a drugstore)
        $page = $this->rung('102', ['1', '3', '5'])->index();
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 3 => ['112.00', '0.00', '112.00'], 5 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['304', '24.00'], [$page['total']->text(), self::tax($page)]);
        $this->assertSame(['code' => 'PWD', 'lines' => 3, 'covered' => 1, 'vat_exempt' => 1], $page['special']);
    }

    public function test_naac_keeps_its_vat_and_takes_the_discount_only_on_covered_lines(): void
    {
        // NAAC is not VAT-exempt (RR 13-2020): Ascof 20% off 112.00 with its VAT inside; the chips at 112.00
        $register = $this->rung('103', ['1', '2']);
        $page = $register->index();
        $this->assertSame([1 => ['112.00', '20.00', '89.60'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['201.6', '21.60', false], [$page['total']->text(), self::tax($page), $page['vat_exempt']]);
        $this->assertSame(['code' => 'NAAC', 'lines' => 2, 'covered' => 1, 'vat_exempt' => 0], $page['special']);
        $register->add_payment('Cash', '201.60');
        $register->set_buyer(['id_number' => 'PNSTM-1']);
        $register->complete();
        $this->assertSame([1 => ['code' => 'NAAC', 'covered' => true, 'vat_exempt' => false], 2 => ['code' => 'NAAC', 'covered' => false, 'vat_exempt' => false]], $this->store->sale_coverage(1));
    }

    public function test_solo_parent_covers_the_childs_goods_only(): void
    {
        // the baby milk (Solo Parent's own mark): 112.00 -> 100.00 -> less 10% = 90.00; the adult medicine at its price
        $page = $this->rung('104', ['4', '1'])->index();
        $this->assertSame([1 => ['112.00', '0.00', '112.00'], 4 => ['100.00', '10.00', '90.00']], self::lines($page));
        $this->assertSame(['202', '12.00'], [$page['total']->text(), self::tax($page)]);
        // a medicine prescribed for the child: its own mark
        $this->store->mark_item(1, 'SP', true);
        $page = $this->rung('104', ['4', '1'])->index();
        $this->assertSame([1 => ['100.00', '10.00', '90.00'], 4 => ['100.00', '10.00', '90.00']], self::lines($page));
        // and an SC buyer never gets the baby milk
        $page = $this->rung('101', ['4'])->index();
        $this->assertSame([4 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['code' => 'SC', 'lines' => 1, 'covered' => 0, 'vat_exempt' => 0], $page['special']);
    }

    public function test_the_exemption_off_keeps_every_vat_and_only_moves_the_discount(): void
    {
        $this->config('sc_pwd_vat_exempt', '0');
        $page = $this->rung('101', ['1', '2'])->index();
        $this->assertSame([1 => ['112.00', '20.00', '89.60'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['201.6', '21.60', false], [$page['total']->text(), self::tax($page), $page['vat_exempt']]);
        $this->assertSame(['code' => 'SC', 'lines' => 2, 'covered' => 1, 'vat_exempt' => 0], $page['special']);
    }

    public function test_a_customer_chosen_after_the_items_discounts_only_the_covered_lines(): void
    {
        $register = $this->register();
        $register->add('1');
        $register->add('2');
        $page = $register->select_customer('101');
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
        // another customer without a code: OSPOS's own rule again (a line with a discount keeps it, the others take the
        // customer's) and no special marks
        $page = $register->select_customer('105');
        $this->assertSame([1 => ['112.00', '20.00', '89.60'], 2 => ['112.00', '5.00', '106.40']], self::lines($page));
        $this->assertArrayNotHasKey('special', $page);
        $this->assertArrayNotHasKey('special', $page['lines'][0]);
        // and an item scanned for an SC customer that the code does not cover gets the shop's default discount
        $this->config('default_sales_discount', '3');
        $page = $this->rung('101', ['2'])->index();
        $this->assertSame([2 => ['112.00', '3.00', '108.64']], self::lines($page));
    }

    public function test_the_base_tax_system_with_the_vat_inside_or_on_top(): void
    {
        $store = self::shop('included');
        $page = $this->rung('101', ['1', '2'], $store)->index();
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['192', '12.00'], [$page['total']->text(), self::tax($page)]);
        $register = $this->rung('101', ['1', '2'], $store);
        $register->add_payment('Cash', '192');
        $register->set_buyer(['id_number' => 'OSCA-2']);
        $register->complete();
        $this->assertSame([2], array_values(array_unique(array_column($store->rows('sales_items_taxes'), 'item_id'))));
        $this->assertSame(['covered' => false, 'vat_exempt' => false], array_intersect_key($store->sale_coverage(1)[2], ['covered' => 0, 'vat_exempt' => 0]));

        // VAT added on top: nothing to take off a covered price (100.00 less 20% = 80.00, no VAT added); the chips get it
        $store = self::shop('added');
        $page = $this->rung('101', ['1', '2'], $store)->index();
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['100.00', '0.00', '100.00']], self::lines($page));
        $this->assertSame(['192', '12.00'], [$page['total']->text(), self::tax($page)]);
    }

    public function test_a_kit_discounts_only_its_covered_parts(): void
    {
        $this->store->seed('item_kits', ['item_kit_id' => 1, 'name' => 'Flu kit', 'description' => '', 'item_kit_number' => 'KIT-FLU', 'item_id' => 0,
            'kit_discount' => '0', 'kit_discount_type' => 0, 'price_option' => 0, 'print_option' => 0]);
        foreach ([[1, 1], [2, 2]] as [$item, $sequence]) {
            $this->store->seed('item_kit_items', ['item_kit_id' => 1, 'item_id' => $item, 'quantity' => '1', 'kit_sequence' => $sequence]);
        }
        $page = $this->rung('101', ['KIT 1'])->index();
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
    }

    // ------------------------------------------------------------------------------------------------ saved sales

    public function test_a_return_of_a_mixed_sale_gives_back_what_was_rung_even_after_the_marks_change(): void
    {
        $register = $this->rung('101', ['1', '2']);
        $register->add_payment('Cash', '192');
        $register->set_buyer(['id_number' => 'OSCA-1001']);
        $register->complete();
        // the shop changes its marks afterwards: the medicine unmarked, the snacks marked
        $this->store->mark_category('Medicine', 'SC', false);
        $this->store->mark_category('Snacks', 'SC', true);

        $return = $this->register();
        $return->change_mode('return');
        $page = $return->add('POS 1');
        $this->assertSame([1 => ['100.00', '20.00', '-80.00'], 2 => ['112.00', '0.00', '-112.00']], self::lines($page));
        $this->assertSame(['-192', '-12.00'], [$page['total']->text(), self::tax($page)]);
        $special = array_column(array_map(static fn (array $l): array => ['id' => $l['item_id']] + $l['special'], $page['lines']), null, 'id');
        $this->assertSame([true, Coverage::FROM_SALE, false, Coverage::FROM_SALE], [$special[1]['covered'], $special[1]['source'], $special[2]['covered'], $special[2]['source']]);
        $return->add_payment('Cash', '-192');
        $this->assertSame('POS 2', $return->complete()['sale_id']);
        // the return keeps the same coverage, so the books take back exactly what the sale gave
        $kept = $this->store->sale_coverage(2);
        ksort($kept);
        $this->assertSame([1 => ['code' => 'SC', 'covered' => true, 'vat_exempt' => true], 2 => ['code' => 'SC', 'covered' => false, 'vat_exempt' => false]], $kept);
        $this->assertSame([-120000], array_column($this->store->rows('sales_taxes', ['sale_id' => 2]), 'sale_tax_amount'));

        // the reprint of the sale shows its lines as rung
        $receipt = $this->register()->receipt(1);
        $this->assertSame(['code' => 'SC', 'lines' => 2, 'covered' => 1, 'vat_exempt' => 1], $receipt['special']);
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00']], self::lines($receipt));
    }

    public function test_an_all_covered_sale_returns_covered_after_its_category_is_unmarked(): void
    {
        // rung before any mark (as every sale before #99): it keeps no rows, and a return gives the exemption back
        $register = $this->rung('101', ['1']);
        $register->add_payment('Cash', '80');
        $register->set_buyer(['id_number' => 'OSCA-1']);
        $register->complete();
        $this->assertSame([], $this->store->sale_coverage(1));
        $this->store->mark_category('Medicine', 'SC', false);
        $return = $this->register();
        $return->change_mode('return');
        $page = $return->add('POS 1');
        $this->assertSame([1 => ['100.00', '20.00', '-80.00']], self::lines($page));
        $this->assertSame(['-80', []], [$page['total']->text(), $page['taxes']]);
    }

    public function test_a_suspended_mixed_sale_resumes_as_it_was_rung(): void
    {
        $register = $this->rung('101', ['1', '2']);
        $register->suspend();
        $this->assertSame([1 => ['code' => 'SC', 'covered' => true, 'vat_exempt' => true], 2 => ['code' => 'SC', 'covered' => false, 'vat_exempt' => false]], $this->store->sale_coverage(1));
        $this->store->mark_category('Snacks', 'SC', true);
        $register = $this->register();
        $page = $register->unsuspend(1);
        $this->assertSame([1 => ['100.00', '20.00', '80.00'], 2 => ['112.00', '0.00', '112.00']], self::lines($page));
        $this->assertSame(['192', '12.00'], [$page['total']->text(), self::tax($page)]);
        // completed: the coverage it was rung with, in place of the suspended copy's
        $register->add_payment('Cash', '192');
        $register->set_buyer(['id_number' => 'OSCA-9']);
        $this->assertSame('POS 1', $register->complete()['sale_id']);
        $this->assertSame(SaveRows::COMPLETED, (int) $this->store->rows('sales')[0]['sale_status']);
        $this->assertFalse($this->store->sale_coverage(1)[2]['covered']);
    }

    // ------------------------------------------------------------------------------------------------ the wording

    public function test_the_items_wording_follows_the_language_pack_rules(): void
    {
        $lines = static function (string $code): array {
            $lang = [];
            include dirname(__DIR__) . "/language/$code/rpos_items_lang.php";

            return $lang;
        };
        $en = $lines('en-US');
        $tl = $lines('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl), 'same keys, same order');
        $banned = ['/\binventor(y|ies)\b/iu', '/\bcashier\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu', '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu'];
        $code = '';
        foreach (array_merge(glob(dirname(__DIR__) . '/modules/items/{*.php,views/*.php}', GLOB_BRACE), [dirname(__DIR__) . '/modules/setup/views/wizard.php']) as $file) {
            $code .= file_get_contents($file);
        }
        foreach ($en as $key => $english) {
            preg_match_all('/%\d+|%s/', $english, $a);
            preg_match_all('/%\d+|%s/', $tl[$key], $b);
            $this->assertSame($a[0], $b[0], "$key placeholders");
            foreach ($banned as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $tl[$key], "$key has a banned word");
            }
            if (str_starts_with($key, 'rpos_items_cover') || $key === 'rpos_items_categories') {
                $this->assertStringContainsString("'" . $key . "'", $code, "$key is not used");
            }
        }
        preg_match_all("/'(rpos_items_cover[a-z_]*|rpos_items_categories)'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), array_keys($en))), 'every key used exists');
    }

    public function test_another_customer_drops_the_saved_coverage_and_the_cart_survives_the_session(): void
    {
        $register = $this->rung('101', ['1', '2']);
        $register->add_payment('Cash', '192');
        $register->set_buyer(['id_number' => 'OSCA-1']);
        $register->complete();
        $return = $this->register();
        $return->change_mode('return');
        $return->add('POS 1');
        // the cart between two requests keeps each line's saved coverage
        $again = $this->register();
        $this->assertTrue(RegisterState::load($again, RegisterState::save($return)));
        $by_item = static fn (Register $r): array => array_column(array_map(static fn ($line): array => [$line->item_id, $line->special_covered], $r->cart->lines), 1, 0);
        $this->assertSame([2 => false, 1 => true], $by_item($again), 'a return loads the lines last-first');
        // a different customer: the lines are that customer's to cover now
        $again->select_customer('102');
        $this->assertSame([2 => null, 1 => null], $by_item($again));
    }
}

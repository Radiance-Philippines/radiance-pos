<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Register;
use Radiance\Sync\Recheck;

/*
 * The server's re-check of a sale a device sent (radiance-pos-apps#6, P2.4; docs/SYNC.md section 9; DESIGN.md §7:
 * "the server re-checks every sale with the PHP engine"; core/Sync/Recheck): sales the server's own engine rang and saved
 * check ok, whichever tax system the shop has (by jurisdiction or by item, VAT in the price or on top), with a line
 * discount, a sale discount and an SC customer's VAT exemption; a rate changed since the sale changes nothing (#231: the
 * sale as stored); a sale whose figures were changed (a line's VAT, a VAT group, the amount paid) is a mismatch that
 * names each figure both ways, and a line saved without the VAT it should carry is caught.
 */
final class SyncRecheckTest extends TestCase
{
    private MemoryStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'customers', 'employees', 'giftcards'] as $file) {
            Lang::load($file);
        }
    }

    private function shop(bool $destination, bool $included, bool $exempt = false): void
    {
        $this->store = new MemoryStore();
        foreach (['tax_included' => $included ? '1' : '0', 'use_destination_based_tax' => $destination ? '1' : '0', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2', 'cash_rounding_code' => '1', 'currency_symbol' => '₱',
            'thousands_separator' => '1', 'sales_invoice_format' => '{CO}', 'invoice_enable' => '1', 'sales_quote_format' => 'Q-{QCO}', 'work_order_format' => 'W{WSEQ:000000}',
            'work_order_enable' => '1', 'default_sales_discount' => '0', 'default_sales_discount_type' => '0', 'sc_pwd_vat_exempt' => $exempt ? '1' : '0', 'line_sequence' => ''] as $key => $value) {
            $this->store->seed('app_config', ['key' => $key, 'value' => $value]);
        }
        $this->store->seed('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->store->seed('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $this->store->seed('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => $included ? 0 : 1,
            'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $this->store->seed('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => '12', 'tax_rounding_code' => 1]);
        foreach ([1 => ['Ascof', '112.00', 1], 2 => ['Cotton balls', '45.50', 1], 3 => ['Reading glasses', '38.30', 0]] as $id => [$name, $price, $taxed]) {
            $this->store->seed('items', ['name' => $name, 'category' => 'Medicine', 'description' => '', 'cost_price' => '10.00', 'unit_price' => $price, 'item_id' => $id,
                'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'tax_category_id' => $taxed ? 1 : 0, 'hsn_code' => '']);
            $this->store->seed('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => '100']);
            if ($taxed) {
                $this->store->seed('items_taxes', ['item_id' => $id, 'name' => 'VAT', 'percent' => '12']);
            }
        }
        $this->store->seed('people', ['person_id' => 30, 'first_name' => 'Lola', 'last_name' => 'Santos']);
        $this->store->seed('customers', ['person_id' => 30, 'discount' => '20', 'discount_type' => 0, 'discount_code' => 'SC', 'taxable' => 1, 'consent' => 1,
            'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => '']);
    }

    /** A sale rung by the engine; its id */
    private function sell(?int $customer = null, string $line_discount = ''): int
    {
        $register = new Register($this->store, 1, new DateTimeImmutable('2026-11-07 10:00:00'));
        if ($customer !== null) {
            $register->select_customer((string) $customer);
            $register->set_buyer(['id_number' => 'OSCA-1001', 'name' => 'Lola Santos']);
        }
        $register->add('1');
        $register->add('1');
        $register->add('2');
        $register->add('3');
        if ($line_discount !== '') {
            $page = $register->edit_item(1, ['price' => '112.00', 'quantity' => '1', 'discount' => $line_discount, 'discount_type' => '0']);
            $this->assertArrayNotHasKey('error', $page);
        }
        $register->add_payment('Cash', '1000.00');
        $this->assertNotNull($register->complete(), 'the engine completed the sale');
        $sales = $this->store->rows('sales');

        return (int) end($sales)['sale_id'];
    }

    /** What Recheck::sale() reads from a shop file, from the MemoryStore */
    private function rows(int $sale_id): array
    {
        // the MemoryStore keeps no buyer or coverage table: the customer's own code then, every line covered
        $by = function (string $table) use ($sale_id): array {
            try {
                return $this->store->rows($table, ['sale_id' => $sale_id]);
            } catch (\InvalidArgumentException) {
                return [];
            }
        };

        return [
            'sale' => $by('sales')[0],
            'items' => $by('sales_items'),
            'item_taxes' => $by('sales_items_taxes'),
            'taxes' => $by('sales_taxes'),
            'payments' => $by('sales_payments'),
            'buyer' => $by('rpos_discount_buyers')[0] ?? null,
            'coverage' => $by('rpos_sale_coverage'),
        ];
    }

    private function check(int $sale_id, ?array $rows = null): array
    {
        $rows ??= $this->rows($sale_id);
        $customer = $rows['sale']['customer_id'] === null ? null : $this->store->customer((int) $rows['sale']['customer_id']);
        $now = [
            'items' => $this->store->rows('items'),
            'items_taxes' => $this->store->rows('items_taxes'),
            'rates' => array_map(fn (array $r): array => $r + ['tax_group' => 'VAT', 'tax_type' => (int) ($this->store->rows('tax_jurisdictions')[0]['tax_type']), 'cascade_sequence' => 1, 'j_sequence' => 10, 'c_sequence' => 10],
                $this->store->rows('tax_rates')),
        ];

        return Recheck::compare($this->store->config(), $rows, $customer, $now);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function setups(): iterable
    {
        yield 'by jurisdiction, VAT in the price' => [true, true];
        yield 'by jurisdiction, VAT on top' => [true, false];
        yield 'by item, VAT in the price' => [false, true];
        yield 'by item, VAT on top' => [false, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('setups')]
    public function test_a_sale_the_engine_saved_checks_ok(bool $destination, bool $included): void
    {
        $this->shop($destination, $included);
        $this->assertSame(['status' => 'ok', 'detail' => []], $this->check($this->sell()));
        $this->assertSame(['status' => 'ok', 'detail' => []], $this->check($this->sell(null, '10')), 'with a line discount');
    }

    public function test_an_sc_customers_vat_exempt_sale_checks_ok(): void
    {
        $this->shop(true, true, true);
        $sale = $this->sell(30);
        $rows = $this->rows($sale);
        $this->assertSame([], $rows['item_taxes'], 'the engine exempted the SC sale');
        $this->assertSame(['status' => 'ok', 'detail' => []], $this->check($sale));
    }

    public function test_a_rate_changed_since_the_sale_changes_nothing(): void
    {
        $this->shop(true, true);
        $sale = $this->sell();
        $this->store->update('tax_rates', ['tax_rate_id' => 1], ['tax_rate' => '13']);
        $this->store->update('app_config', ['key' => 'default_tax_code'], ['value' => '9']);
        $this->assertSame('ok', $this->check($sale)['status'], 'the sale\'s own stored rates (#231)');
    }

    public function test_changed_figures_are_a_mismatch_named_both_ways(): void
    {
        $this->shop(true, true);
        $sale = $this->sell();
        $rows = $this->rows($sale);
        $rows['item_taxes'][0]['item_tax_amount'] += 100;
        $rows['taxes'][0]['sale_tax_amount'] -= 1;
        $rows['payments'][0]['payment_amount'] -= 5000;
        $result = $this->check($sale, $rows);
        $this->assertSame('mismatch', $result['status']);
        $this->assertSame(['line_tax', 'vat_group', 'total'], array_column($result['detail'], 'what'));
        $line = $result['detail'][0];
        $this->assertSame((float) $line['server'] + 0.01, (float) $line['device'], 'the device\'s figure and the server\'s, both named');
        $this->assertNotSame($result['detail'][2]['device'], $result['detail'][2]['server']);
    }

    public function test_a_line_saved_without_its_vat_is_caught(): void
    {
        $this->shop(true, true);
        $sale = $this->sell();
        $rows = $this->rows($sale);
        $first = $rows['item_taxes'][0];
        $rows['item_taxes'] = array_values(array_filter($rows['item_taxes'], static fn (array $t): bool => $t !== $first));
        $result = $this->check($sale, $rows);
        $this->assertSame('mismatch', $result['status']);
        $this->assertContains('line_tax', array_column($result['detail'], 'what'));
    }
}

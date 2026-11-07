<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Register;

/*
 * A receipt printed again is the sale as it was saved (#231; BIR: a reprint must say what the sale was; owner,
 * 2026-11-07, dialog "Oo, gawin"): its VAT lines, the totals they make (subtotal, total, change) and each line's T come
 * from its stored rows, never from today's rates, a rate deleted since, or today's in-price / on-top setting. Before, a
 * reprint worked its totals out again (Register::load_sale_data() through cart_taxes()): 12% made 13% reprinted the
 * subtotal smaller, and "added on top" reprinted a bigger total under the same "12% VAT" line. The receipt right after
 * Complete is untouched. Both tax setups the shops use: by jurisdiction (destination) and by item (base).
 */
final class ReprintTaxesTest extends TestCase
{
    private MemoryStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'customers', 'employees', 'giftcards'] as $file) {
            Lang::load($file);
        }
    }

    private function shop(bool $destination, bool $included): void
    {
        $this->store = new MemoryStore();
        foreach (['tax_included' => $included ? '1' : '0', 'use_destination_based_tax' => $destination ? '1' : '0', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2', 'cash_rounding_code' => '1', 'currency_symbol' => '₱',
            'thousands_separator' => '1', 'sales_invoice_format' => '{CO}', 'invoice_enable' => '1', 'sales_quote_format' => 'Q-{QCO}', 'work_order_format' => 'W{WSEQ:000000}',
            'work_order_enable' => '1', 'default_sales_discount' => '0', 'default_sales_discount_type' => '0', 'sc_pwd_vat_exempt' => '0', 'line_sequence' => ''] as $key => $value) {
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
    }

    private function register(): Register
    {
        return new Register($this->store, 1, new DateTimeImmutable('2026-11-07 10:00:00'));
    }

    /** One sale: two Ascof, a cotton balls, a pair of glasses (no VAT in the item mode), paid ₱500 cash; its sale id */
    private function sell(): int
    {
        $register = $this->register();
        $register->add('1');
        $register->add('1');
        $register->add('2');
        $register->add('3');
        $register->add_payment('Cash', '500.00');
        $register->complete();
        $sales = $this->store->rows('sales');

        return (int) end($sales)['sale_id'];
    }

    /** What a receipt prints that tax can change: its money, its VAT lines and each line's T */
    private function printed(array $page): array
    {
        $text = static fn ($v) => is_object($v) && method_exists($v, 'text') ? $v->text() : (string) $v;
        $out = [];
        foreach (['subtotal', 'total', 'cash_total', 'non_cash_total', 'amount_due', 'amount_change', 'payments_total'] as $key) {
            if (array_key_exists($key, $page)) {
                $out[$key] = $text($page[$key]);
            }
        }
        foreach ($page['taxes'] ?? [] as $tax) {
            $out['tax ' . $tax['name']] = $text($tax['tax_rate']) . '% ' . ($tax['tax_type'] ? 'on top' : 'in price') . ' ' . $text($tax['sale_tax_amount']);
        }
        foreach ($page['lines'] ?? [] as $i => $line) {
            $out['line ' . $i] = ($line['name'] ?? '') . ' ' . ($line['taxed_flag'] ?? '');
        }

        return $out;
    }

    private function reprint(int $sale_id): array
    {
        return $this->printed($this->register()->receipt($sale_id));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function setups(): iterable
    {
        yield 'by jurisdiction, VAT in the price' => [true, true];
        yield 'by jurisdiction, VAT on top' => [true, false];
        yield 'by item, VAT in the price' => [false, true];
        yield 'by item, VAT on top' => [false, false];
    }

    /** @dataProvider setups */
    #[\PHPUnit\Framework\Attributes\DataProvider('setups')]
    public function test_a_reprint_is_the_sale_as_saved_whatever_the_rates_are_now(bool $destination, bool $included): void
    {
        $this->shop($destination, $included);
        $sale_id = $this->sell();
        $saved = $this->reprint($sale_id);
        $this->assertNotSame([], array_filter(array_keys($saved), fn (string $k) => str_starts_with($k, 'tax ')), 'the sale has a VAT line');
        $this->assertStringContainsString(' T', implode('|', $saved), 'a taxed line is marked T');

        // 12% becomes 13%
        $this->store->update('tax_rates', ['tax_rate_id' => 1], ['tax_rate' => '13']);
        $this->store->update('items_taxes', ['item_id' => 1], ['percent' => '13']);
        $this->store->update('items_taxes', ['item_id' => 2], ['percent' => '13']);
        $this->assertSame($saved, $this->reprint($sale_id), 'after 12% became 13%');

        // the jurisdiction and the shop switched between in the price and on top
        $this->store->update('tax_jurisdictions', ['jurisdiction_id' => 1], ['tax_type' => $included ? 1 : 0]);
        $this->store->update('app_config', ['key' => 'tax_included'], ['value' => $included ? '0' : '1']);
        $this->assertSame($saved, $this->reprint($sale_id), 'after in the price / on top was switched');

        // the VAT rate deleted
        $this->store->delete('tax_rates', ['tax_rate_id' => 1]);
        $this->store->delete('items_taxes', ['item_id' => 1]);
        $this->store->delete('items_taxes', ['item_id' => 2]);
        $this->assertSame($saved, $this->reprint($sale_id), 'after the VAT rate was deleted');
    }

    public function test_the_reprint_matches_the_receipt_printed_when_the_sale_was_completed(): void
    {
        $this->shop(true, true);
        $register = $this->register();
        $register->add('1');
        $register->add('2');
        $register->add_payment('Cash', '200.00');
        $fresh = $this->printed($register->complete());
        $sales = $this->store->rows('sales');
        $reprint = $this->reprint((int) end($sales)['sale_id']);
        foreach (['subtotal', 'total', 'amount_change'] as $key) {
            if (isset($fresh[$key])) {
                $this->assertSame($fresh[$key], $reprint[$key], $key);
            }
        }
        $this->assertSame(array_filter($fresh, fn (string $k) => str_starts_with($k, 'tax '), ARRAY_FILTER_USE_KEY), array_filter($reprint, fn (string $k) => str_starts_with($k, 'tax '), ARRAY_FILTER_USE_KEY));
    }
}

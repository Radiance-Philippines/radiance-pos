<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Num;
use Radiance\Pos\Register;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Tax;
use Radiance\Pos\Shop;

/**
 * The register end to end on an in-memory shop with the shops' own tax setup (destination tax, a 12% VAT
 * jurisdiction included in the price): totals, payments, the rows a completed sale writes (as the shop's file
 * stores them: centavos, thousandths, ten-thousandths) and the money fixes of fb1918e.
 */
final class RegisterEngineTest extends TestCase
{
    private MemoryStore $store;

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        $config = [
            'tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2',
            'cash_rounding_code' => '1', 'currency_symbol' => '₱', 'thousands_separator' => '1', 'sales_invoice_format' => '{CO}',
            'default_sales_discount' => '0', 'default_sales_discount_type' => '0', 'customer_reward_enable' => '1',
            'sc_pwd_vat_exempt' => '0', 'line_sequence' => '',
        ];
        foreach ($config as $key => $value) {
            $this->store->seed('app_config', ['key' => $key, 'value' => $value]);
        }
        $this->store->seed('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->store->seed('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $this->store->seed('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $this->store->seed('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => '12', 'tax_rounding_code' => 1]);
        $this->store->seed('customers_packages', ['package_id' => 2, 'package_name' => 'Bronze', 'points_percent' => 10, 'deleted' => 0]);
        $this->item(1, '112.00');
        $this->item(2, '300.00');
        $this->customer(101, '20', 'SC', null);
        $this->customer(102, '0', null, 2);
        $this->store->seed('giftcards', ['record_time' => '2026-01-01 00:00:00', 'giftcard_id' => 1, 'giftcard_number' => '1001', 'value' => '500.00', 'deleted' => 0, 'person_id' => null]);
    }

    private function item(int $id, string $price): void
    {
        $this->store->seed('items', ['name' => "Item $id", 'category' => 'Test', 'description' => '', 'cost_price' => '60.00', 'unit_price' => $price,
            'item_id' => $id, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0,
            'tax_category_id' => 1, 'hsn_code' => '']);
        $this->store->seed('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => '100']);
    }

    private function customer(int $id, string $discount, ?string $code, ?int $package): void
    {
        $this->store->seed('people', ['first_name' => 'Customer', 'last_name' => (string) $id, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => $id]);
        $this->store->seed('customers', ['person_id' => $id, 'taxable' => 1, 'tax_id' => '', 'discount' => $discount, 'discount_type' => 0,
            'discount_code' => $code, 'package_id' => $package, 'points' => $package === null ? null : 0, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
    }

    private function register(): Register
    {
        return new Register($this->store, 1, new DateTimeImmutable('2026-10-21 10:00:00'));
    }

    public function test_a_vat_inclusive_cash_sale_with_change(): void
    {
        $register = $this->register();
        $page = $register->add('1');
        $this->assertSame('112', $page['total']->text());
        $this->assertSame('100', $page['subtotal']->text());     // 112.00 less the 12.00 VAT inside it
        $this->assertSame('12% VAT ₱12.00', $page['display']['taxes'][0]);
        $this->assertFalse($page['ui']['complete_offered']);

        $page = $register->add_payment('Cash', '200');
        $this->assertTrue($page['ui']['complete_offered']);
        $this->assertSame('₱88.00', $page['display']['amount_change']);

        $receipt = $register->complete();
        $this->assertSame('POS 1', $receipt['sale_id']);
        $payments = $this->store->rows('sales_payments');
        $this->assertSame(20000, $payments[0]['payment_amount']);   // centavos
        $this->assertSame(8800, $payments[0]['cash_refund']);
        $this->assertSame(120000, $this->store->rows('sales_taxes')[0]['sale_tax_amount']);   // ten-thousandths
        $this->assertSame(99000, $this->store->rows('item_quantities', ['item_id' => 1])[0]['quantity']);   // thousandths
        $this->assertSame(-1000, $this->store->rows('inventory')[0]['trans_inventory']);
        $takings = $register->takings(1);
        $this->assertSame('112', $takings['amount_due']->text());
        $this->assertSame('Cash 111.98', 'Cash ' . Num::bc_sub(200, 88.02, 2)->text(2));
        $this->assertSame('Cash 112.00', $takings['payment_type']);
    }

    public function test_a_gift_card_is_charged_the_real_total_not_total_plus_vat(): void
    {
        // fb1918e fix 1: the 12% VAT inside 300.00 is not added again (never 332.14)
        $register = $this->register();
        $register->add('2');
        $page = $register->add_payment('Gift Card', '1001');
        $this->assertSame('300', $page['payments'][0]['payment_amount']->text());
        $register->complete();
        $this->assertSame(20000, $this->store->rows('giftcards')[0]['value']);
    }

    public function test_sc_pwd_is_a_plain_discount_unless_the_shop_exempts_it(): void
    {
        $register = $this->register();
        $register->select_customer('101');
        $page = $register->add('1');
        $this->assertSame('89.6', $page['total']->text());         // 20% off 112.00, VAT still inside
        $this->assertCount(1, $page['taxes']);

        $this->store->update('app_config', ['key' => 'sc_pwd_vat_exempt'], ['value' => '1']);
        $register = $this->register();
        $register->select_customer('101');
        $page = $register->add('1');
        $this->assertSame('80', $page['total']->text());           // 112.00 -> 100.00 without VAT -> 80.00
        $this->assertSame([], $page['taxes']);
        $register->add_payment('Cash', '80');
        $register->set_buyer(['id_number' => 'OSCA-1']);
        $register->complete();
        $this->assertSame([], $this->store->rows('sales_taxes'));
        $this->assertSame(10000, $this->store->rows('sales_items')[0]['item_unit_price']);
    }

    /** Aikido (owner, 2026-12-11; golden README #2, #3): only cash is paid above what is due, nothing below zero */
    public function test_only_cash_is_paid_above_what_is_due_and_no_payment_is_below_zero(): void
    {
        $register = $this->register();
        $register->add('1');
        foreach (['112.01', '-5'] as $typed) {
            $page = $register->add_payment('GCash', $typed);
            $this->assertSame('rpos_sales_tender_over', $page['error']['key'], $typed);
            $this->assertSame([], $page['payments'], $typed);
        }
        $page = $register->add_payment('Cash', '-1');
        $this->assertSame('rpos_sales_tender_over', $page['error']['key']);
        $page = $register->add_payment('GCash', '100');
        $this->assertArrayNotHasKey('error', $page);
        $page = $register->add_payment('GCash', '12.01');
        $this->assertSame('rpos_sales_tender_over', $page['error']['key'], 'GCash never carries change');
        $page = $register->add_payment('Cash', '50');
        $this->assertTrue($page['ui']['complete_offered']);
        $this->assertSame('₱38.00', $page['display']['amount_change'], 'cash does');
    }

    /** Aikido: a payment is never finer than the shop's money */
    public function test_a_payment_has_no_more_decimals_than_the_shops_money(): void
    {
        $register = $this->register();
        $register->add('1');
        $page = $register->add_payment('GCash', '111.995');
        $this->assertSame(['key' => 'rpos_sales_tender_decimals', 'args' => ['2']], $page['error']);
        $this->assertSame([], $page['payments']);
        $page = $register->add_payment('GCash', '112.00');
        $this->assertArrayNotHasKey('error', $page);
        $this->assertTrue($page['ui']['complete_offered']);
    }

    /** Aikido (owner, 2026-12-11): a refund is typed below zero and is never more than the goods coming back */
    public function test_a_refund_is_never_more_than_the_goods_coming_back(): void
    {
        $register = $this->register();
        $register->change_mode('return');
        $register->add('1');
        foreach ([['Cash', '-112.01'], ['GCash', '-112.01'], ['Cash', '10']] as [$type, $typed]) {
            $page = $register->add_payment($type, $typed);
            $this->assertSame('rpos_sales_refund_over', $page['error']['key'], "$type $typed");
        }
        $page = $register->add_payment('Cash', '-112');
        $this->assertArrayNotHasKey('error', $page);
        $this->assertTrue($page['ui']['complete_offered']);
    }

    /** Aikido (owner, 2026-12-11; golden README #21): no discount makes a line worth less than nothing */
    public function test_a_line_discount_is_never_more_than_the_line(): void
    {
        $register = $this->register();
        $page = $register->add('1');
        $line = (int) $page['lines'][array_key_first($page['lines'])]['line'];
        $edit = static fn (string $discount, string $type): array => ['price' => '112.00', 'quantity' => '1', 'discount' => $discount, 'discount_type' => $type,
            'description' => '', 'serialnumber' => '', 'location' => '1'];
        $page = $register->edit_item($line, $edit('200', '1'));
        $this->assertSame('0', $page['total']->text(), 'a fixed 200.00 off 112.00 counts as 112.00');
        $this->assertSame('112', $page['discount']->text());
        foreach ([['-5', '1'], ['150', '0']] as [$discount, $type]) {
            $page = $register->edit_item($line, $edit($discount, $type));
            $this->assertSame('0', $page['total']->text(), "refused: $discount (type $type), the line as it was");
        }
        $page = $register->edit_item($line, $edit('10', '0'));
        $this->assertSame('100.8', $page['total']->text());
    }

    /** Aikido: a gift card or points never take the excess of a cash overpayment (it would add to the card or the points) */
    public function test_a_gift_card_or_points_never_take_a_cash_overpayment_back(): void
    {
        $this->store->update('customers', ['person_id' => 102], ['points' => 500]);
        $register = $this->register();
        $register->select_customer('102');
        $register->add('1');
        $register->add_payment('Cash', '200');
        foreach (['Gift Card' => '1001', 'Reward Points' => '112'] as $type => $typed) {
            $page = $register->add_payment($type, $typed);
            $this->assertSame('rpos_sales_tender_over', $page['error']['key'], $type);
            $this->assertSame(['Cash'], array_column($page['payments'], 'payment_type'), $type);
        }
        $register->complete();
        $this->assertSame(50000, $this->store->rows('giftcards')[0]['value']);
        $this->assertSame(511, $this->store->rows('customers', ['person_id' => 102])[0]['points'], '500 and the 10% earned on 112.00, nothing more');
    }

    /** Aikido: what a gift card pays is checked again as the sale is saved: spent elsewhere since, the sale is not saved */
    public function test_a_gift_card_spent_elsewhere_before_the_sale_is_saved_refuses_the_sale(): void
    {
        $register = $this->register();
        $register->add('2');
        $register->add_payment('Gift Card', '1001');
        $this->store->update('giftcards', ['giftcard_number' => '1001'], ['value' => Num::of('100.00')]);
        $this->assertNull($register->complete());
        $this->assertSame(10000, $this->store->rows('giftcards')[0]['value']);
        $this->assertSame([], $this->store->rows('sales'));
        $this->assertSame([], $this->store->rows('sales_payments'));
    }

    /** Aikido: a customer's gift card and points pay only that customer's sale, on the register and as it is saved */
    public function test_a_customers_gift_card_and_points_go_when_the_customer_changes(): void
    {
        $this->store->update('giftcards', ['giftcard_number' => '1001'], ['person_id' => 102]);
        $this->store->update('customers', ['person_id' => 102], ['points' => 100]);
        $register = $this->register();
        $register->select_customer('102');
        $register->add('2');
        $register->add_payment('Reward Points', '100');
        $page = $register->add_payment('Gift Card', '1001');
        $this->assertCount(2, $page['payments']);
        $page = $register->select_customer('101');
        $this->assertSame([], $page['payments'], 'not the new customer\'s card, not its points');

        $register->select_customer('102');
        $register->add_payment('Gift Card', '1001');
        $page = $register->remove_customer();
        $this->assertSame([], $page['payments']);

        $register->select_customer('102');
        $register->add_payment('Gift Card', '1001');
        $this->store->update('giftcards', ['giftcard_number' => '1001'], ['person_id' => 101]);
        $this->assertNull($register->complete(), 'the card given to another customer since');
        $this->assertSame([], $this->store->rows('sales'));
        $this->assertSame(50000, $this->store->rows('giftcards')[0]['value']);
    }

    /** Aikido: a deleted customer is not chosen, so its discount and its points are not used */
    public function test_a_deleted_customer_is_not_chosen(): void
    {
        $this->store->update('customers', ['person_id' => 101], ['deleted' => 1]);
        $register = $this->register();
        $register->add('1');
        $page = $register->select_customer('101');
        $this->assertSame('112', $page['total']->text(), 'no 20% discount');
        $register->select_customer('102');
        $this->store->update('customers', ['person_id' => 102], ['points' => 500, 'deleted' => 1]);
        $page = $register->add_payment('Reward Points', '112');
        $this->assertSame([], $page['payments'], 'no points from a customer deleted since');
    }

    /** Aikido: a voided sale gives back what it took from the gift card and the points, and the points it earned */
    public function test_a_voided_sale_gives_its_gift_card_and_points_back(): void
    {
        $this->store->update('customers', ['person_id' => 102], ['points' => 100]);
        $register = $this->register();
        $register->select_customer('102');
        $register->add('2');
        $register->add_payment('Reward Points', '100');
        $register->add_payment('Gift Card', '1001');
        $this->assertSame('POS 1', $register->complete()['sale_id']);
        $this->assertSame(30000, $this->store->rows('giftcards')[0]['value']);
        $this->assertSame(20, $this->store->rows('customers', ['person_id' => 102])[0]['points'], 'the 100 spent, 10% of the 200.00 paid earned');

        $register->delete_sale(1);
        $register->delete_sale(1);
        $this->assertSame(50000, $this->store->rows('giftcards')[0]['value'], 'given back once');
        $this->assertSame(100, $this->store->rows('customers', ['person_id' => 102])[0]['points']);
    }

    public function test_a_buyer_withholds_part_of_the_amount_due_and_never_more(): void
    {
        // #84: a 1% creditable withholding tax on 300.00 (RR 6-2026 "Less: Withholding Tax"), the rest in cash
        $register = $this->register();
        $register->select_customer('102');
        $register->add('2');
        $page = $register->add_payment('Withholding Tax', '300.01');
        $this->assertSame('rpos_sales_withholding_over', $page['error']['key']);
        $this->assertSame([], $page['payments']);
        $page = $register->add_payment('Withholding Tax', '0');
        $this->assertSame('rpos_sales_withholding_over', $page['error']['key']);
        $page = $register->add_payment('Withholding Tax', '3');
        $this->assertArrayNotHasKey('error', $page);
        $this->assertFalse($page['ui']['complete_offered']);          // 297.00 still to pay
        $page = $register->add_payment('Withholding Tax', '297.01');
        $this->assertSame('rpos_sales_withholding_over', $page['error']['key']);   // more than what is left
        $page = $register->add_payment('Cash', '297');
        $this->assertTrue($page['ui']['complete_offered']);
        $this->assertSame('₱0.00', $page['display']['amount_change']);
        $register->complete();
        $rows = array_column($this->store->rows('sales_payments'), 'payment_amount', 'payment_type');
        $this->assertSame(['Withholding Tax' => 300, 'Cash' => 29700], $rows);   // centavos; the sale's total is still 300.00
        $this->assertSame(321400, $this->store->rows('sales_taxes')[0]['sale_tax_amount']);           // the VAT inside 300.00, unchanged
    }

    public function test_points_are_earned_on_what_was_paid_less_change(): void
    {
        // fix 5: 400 tendered for 300.00 earns 10% of 300.00, not of 400
        $register = $this->register();
        $register->select_customer('102');
        $register->add('2');
        $register->add_payment('Cash', '400');
        $register->complete();
        $this->assertSame(30, $this->store->rows('customers', ['person_id' => 102])[0]['points']);
        $this->assertEqualsWithDelta(30.0, $this->store->rows('sales_reward_points')[0]['earned'], 1e-9);
    }

    public function test_a_suspended_sale_charges_its_gift_card_once(): void
    {
        // fix 4: resuming and completing gives back what the suspended copy took first
        $register = $this->register();
        $register->add('1');
        $register->add_payment('Gift Card', '1001');
        $register->suspend();
        $this->assertSame(38800, $this->store->rows('giftcards')[0]['value']);
        $register->unsuspend(1);
        $register->complete();
        $this->assertSame(38800, $this->store->rows('giftcards')[0]['value']);
    }

    /** Aikido: a suspended sale saved again and refused keeps what it held (its old detail goes in the same transaction) */
    public function test_a_suspended_sale_saved_again_and_refused_keeps_its_detail(): void
    {
        $register = $this->register();
        $register->add('1');
        $register->add_payment('Gift Card', '1001');
        $register->suspend();
        $register->unsuspend(1);
        $this->store->delete('giftcards', ['giftcard_number' => '1001']);
        $this->assertNull($register->complete(), 'the card is gone: the sale is not saved');
        $this->assertCount(1, $this->store->rows('sales_items', ['sale_id' => 1]));
        $this->assertCount(1, $this->store->rows('sales_payments', ['sale_id' => 1]));
        $this->assertSame(SaveRows::SUSPENDED, (int) $this->store->rows('sales', ['sale_id' => 1])[0]['sale_status']);
    }

    /** Aikido: a gift card paid, or a quote begun, before the admin switched the feature off is not completed after */
    public function test_a_feature_switched_off_after_the_cart_took_it_is_not_completed(): void
    {
        try {
            $register = $this->register();
            $register->add('1');
            $register->add_payment('Gift Card', '1001');
            \Radiance\Features::given(['giftcards']);
            $page = $register->complete();
            $this->assertSame('rpos_sales_feature_off', $page['error']['key']);
            $this->assertSame([], $page['payments']);
            $this->assertSame([], $this->store->rows('sales'));
            $this->assertSame(50000, $this->store->rows('giftcards')[0]['value']);

            \Radiance\Features::given(null);
            $register->change_mode('sale_quote');
            \Radiance\Features::given(['invoices']);
            $page = $register->complete();
            $this->assertSame('rpos_sales_feature_off', $page['error']['key']);
            $this->assertSame('sale', $page['mode']);
            $this->assertSame([], $this->store->rows('sales'), 'no quote saved');
        } finally {
            \Radiance\Features::given(null);
        }
    }

    /** Aikido: a sale completes only with lines from the branches the employee sells from */
    public function test_a_line_from_a_branch_the_employee_does_not_sell_from_is_not_completed(): void
    {
        $register = $this->register();
        $register->location = 2;
        $register->add('1');
        $register->location = 1;
        $register->sell_from = [1];
        $register->add_payment('Cash', '112');
        $page = $register->complete();
        $this->assertSame('rpos_sales_line_branch', $page['error']['key']);
        $this->assertSame([], $this->store->rows('sales'));

        $register->sell_from = [1, 2];
        $this->assertSame('POS 1', $register->complete()['sale_id']);
    }

    /** Aikido: the register's Cancel never voids a sale completed since it was resumed (that is the sales list's void) */
    public function test_cancel_leaves_a_sale_completed_since_it_was_resumed(): void
    {
        $register = $this->register();
        $register->add('1');
        $register->add_payment('Gift Card', '1001');
        $register->suspend();
        $register->unsuspend(1);
        $this->store->update('sales', ['sale_id' => 1], ['sale_status' => SaveRows::COMPLETED]);
        $register->cancel();
        $this->assertSame(SaveRows::COMPLETED, (int) $this->store->rows('sales', ['sale_id' => 1])[0]['sale_status']);
        $this->assertSame(38800, $this->store->rows('giftcards')[0]['value'], 'nothing given back');
        $this->assertSame([], $this->store->rows('rpos_voids'));

        $register->add('1');
        $register->suspend();
        $register->unsuspend(2);
        $register->cancel();
        $this->assertSame(SaveRows::CANCELED, (int) $this->store->rows('sales', ['sale_id' => 2])[0]['sale_status'], 'still suspended: canceled');
    }

    /** Aikido: a return against a receipt is refunded at most at what it charged, and only by a serial it sold */
    public function test_a_return_is_bound_to_its_receipts_price_and_serial(): void
    {
        $sale = $this->register();
        $page = $sale->add('2');
        $line = (int) $page['lines'][array_key_first($page['lines'])]['line'];
        $sale->edit_item($line, ['price' => '300.00', 'quantity' => '1', 'discount' => '10', 'discount_type' => '0', 'description' => '', 'serialnumber' => 'SN1', 'location' => '1']);
        $sale->add_payment('Cash', '270');
        $this->assertSame('POS 1', $sale->complete()['sale_id']);

        $return = $this->register();
        $return->return_rules = true;
        $return->change_mode('return');
        $page = $return->add('2');
        $line = (int) $page['lines'][array_key_first($page['lines'])]['line'];
        $return->set_return('POS 1', 'defective', '');
        $edit = static fn (string $price, string $serial): array => ['price' => $price, 'quantity' => '-1', 'discount' => '0', 'discount_type' => '0',
            'description' => '', 'serialnumber' => $serial, 'location' => '1'];
        $return->edit_item($line, $edit('300.00', 'SN1'));
        $this->assertSame(['key' => 'rpos_return_price_over', 'args' => ['Item 2', '270.00', 'POS 1']], $return->check_return()['error'], 'the receipt took 10% off');
        $return->edit_item($line, $edit('270.00', 'SN2'));
        $this->assertSame(['key' => 'rpos_return_serial_not_on_receipt', 'args' => ['Item 2', 'SN2', 'POS 1']], $return->check_return()['error']);
        $return->edit_item($line, $edit('270.00', ''));
        $this->assertSame('rpos_return_serial_not_on_receipt', $return->check_return()['error']['key'], 'a serial the receipt sold is named');
        $return->edit_item($line, $edit('270.00', 'SN1'));
        $page = $return->check_return();
        $this->assertArrayNotHasKey('error', $page);
        $this->assertSame('rpos_return_ok', $page['success']['key']);
    }

    public function test_tax_group_keys(): void
    {
        $this->assertSame('X12-VAT', Tax::group_key(Num::of('12.0000'), 'VAT'));
        $this->assertSame('X825-Sales', Tax::group_key(Num::of('8.250'), 'Sales'));
        $shop = new Shop(['currency_decimals' => '2', 'tax_decimals' => '4']);
        $this->assertSame(6, $shop->scale);
    }
}

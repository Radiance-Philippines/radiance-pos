<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Pos\DiscountBuyer;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Payment;
use Radiance\Pos\Register;
use Radiance\Pos\RegisterState;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

require_once __DIR__ . '/SqliteStoreTest.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_rules.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/../modules/sales/Sales_receipt.php';
require_once __DIR__ . '/../modules/sales/lang.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/ReportsPageTest.php: whichever loads first sets it
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

/*
 * The special-discount buyers (#85; core/Pos/DiscountBuyer, migrations/0009): NAAC (20%, VAT kept) and Solo Parent
 * (10%, VAT-exempt) beside SC and PWD on the customer form and at the register; a sale or invoice to such a customer is
 * refused without the buyer's ID number and keeps the buyer (code, ID, name, TIN) in its own transaction, the ID
 * remembered for the customer's next sale; quotes, work orders and suspended sales keep none until completed; a return
 * by receipt carries the sale's buyer; the Update dialog corrects a typo but never removes the record; every receipt
 * prints the ID, the BIR receipt fills its blanks. The register runs on an in-memory shop with the shops' tax setup
 * (12% VAT inside the prices) and, for the transaction and the printouts, on a real shop file.
 */
final class DiscountBuyersTest extends TestCase
{
    private MemoryStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'customers', 'employees', 'giftcards'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        $this->store = new MemoryStore();
        foreach (['tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1', 'currency_decimals' => '2',
            'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2', 'cash_rounding_code' => '1', 'currency_symbol' => '₱', 'thousands_separator' => '1',
            'sales_invoice_format' => '{CO}', 'invoice_enable' => '1', 'sales_quote_format' => 'Q-{QCO}', 'work_order_format' => 'W{WSEQ:000000}', 'work_order_enable' => '1',
            'default_sales_discount' => '0', 'default_sales_discount_type' => '0', 'sc_pwd_vat_exempt' => '0', 'line_sequence' => ''] as $key => $value) {
            $this->store->seed('app_config', ['key' => $key, 'value' => $value]);
        }
        $this->store->seed('tax_codes', ['tax_code_id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->store->seed('tax_categories', ['tax_category_id' => 1, 'tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $this->store->seed('tax_jurisdictions', ['jurisdiction_id' => 1, 'jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $this->store->seed('tax_rates', ['tax_rate_id' => 1, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => '12', 'tax_rounding_code' => 1]);
        $this->store->seed('items', ['name' => 'Ascof', 'category' => 'Medicine', 'description' => '', 'cost_price' => '60.00', 'unit_price' => '112.00',
            'item_id' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'tax_category_id' => 1, 'hsn_code' => '']);
        $this->store->seed('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => '100']);
        foreach ([101 => ['Lola', 'Santos', 'SC', '20', '111-222-333'], 102 => ['Lydia', 'De Vega', 'NAAC', '20', ''], 103 => ['Maria', 'Clara', 'SP', '10', ''], 104 => ['Ana', 'Cruz', '', '0', '']] as $id => [$first, $last, $code, $discount, $tin]) {
            $this->store->seed('people', ['first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
                'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => $id]);
            $this->store->seed('customers', ['person_id' => $id, 'taxable' => 1, 'tax_id' => $tin, 'discount' => $discount, 'discount_type' => 0,
                'discount_code' => $code, 'package_id' => null, 'points' => null, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
        }
    }

    private function register(): Register
    {
        return new Register($this->store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
    }

    /** A register with one Ascof for $customer, paid in exact cash */
    private function rung(string $customer, ?string $mode = null): Register
    {
        $register = $this->register();
        if ($mode !== null) {
            $register->change_mode($mode);
        }
        $register->select_customer($customer);
        $page = $register->add('1');
        $register->add_payment('Cash', $page['total']->text());

        return $register;
    }

    private function config(string $key, string $value): void
    {
        $this->store->update('app_config', ['key' => $key], ['value' => $value]);
    }

    // ------------------------------------------------------------------------------------------------ the codes

    public function test_naac_and_solo_parent_are_customer_codes_with_their_own_discount(): void
    {
        $post = ['consent' => '1', 'first_name' => 'Lydia', 'last_name' => 'De Vega', 'discount_type' => '1', 'taxable' => '1'];
        $context = ['existing' => null, 'person_id' => 1, 'now' => '2026-10-25 09:00:00', 'rewards' => false, 'package_ids' => [], 'destination_tax' => false,
            'tax_codes' => [], 'email_taken' => static fn (): bool => false, 'account_taken' => static fn (): bool => false];
        // NAAC 20.00, Solo Parent 10.00, both a PERCENT discount even when Fixed is posted (DECISIONS Q10)
        foreach (['NAAC' => ['20.00', 2000], 'SP' => ['10.00', 1000], 'SC' => ['20.00', 2000], 'PWD' => ['20.00', 2000]] as $code => [$typed, $stored]) {
            $parsed = Customer_rules::parse($post + ['discount_code' => $code, 'discount' => $typed], $context);
            $this->assertSame([], $parsed['errors'], $code);
            $this->assertSame([$stored, Customer_rules::PERCENT, $code], [$parsed['customer']['discount'], $parsed['customer']['discount_type'], $parsed['customer']['discount_code']], $code);
        }
        // a Solo Parent's discount is 10.00, not the 20.00 of the others
        $this->assertSame(['rpos_people_discount_follows_code', []], Customer_rules::parse($post + ['discount_code' => 'SP', 'discount' => '20.00'], $context)['errors']['discount']);
        $this->assertSame(['' => '', 'PWD' => '(PWD) - Person with Disabilities', 'SC' => '(SC) - Senior Citizen', 'NAAC' => '(NAAC) - National Athletes and Coaches', 'SP' => '(SP) - Solo Parent'], Customer_rules::DISCOUNT_CODES);
        // the form's options carry what each code puts in the read-only box (public/js/rpos-people.js)
        $form = (string) file_get_contents(dirname(__DIR__) . '/modules/customers/views/form.php');
        $this->assertStringContainsString('data-rpos-discount="<?= rpos_e(\Radiance\Money::to_decimal(Customer_rules::implied($code), 2)) ?>"', $form);
        // what the engine and the books know: the codes, the VAT-exempt ones, BIR's names for the IDs
        $this->assertSame(['SC', 'PWD', 'SP'], DiscountBuyer::VAT_EXEMPT);
        $this->assertSame(['SC ID No.', 'PWD ID No.', 'PNSTM ID No.', 'Solo Parent ID No.'], array_map([DiscountBuyer::class, 'id_label'], ['sc', 'PWD', ' NAAC ', 'SP']));
        $this->assertSame('', DiscountBuyer::code('BNPC'));
    }

    public function test_naac_keeps_its_vat_and_solo_parent_loses_it_with_its_ten_percent(): void
    {
        // the exemption off: every code is a plain percent discount with the VAT still inside the price
        $this->assertSame('89.6', $this->rung('102')->index()['total']->text());
        $this->assertSame('100.8', $this->rung('103')->index()['total']->text());
        // the exemption on (Settings > Tax): SC and Solo Parent lose the VAT first; NAAC keeps it (RR 13-2020)
        $this->config('sc_pwd_vat_exempt', '1');
        $page = $this->rung('101')->index();
        $this->assertSame(['80', true, []], [$page['total']->text(), $page['vat_exempt'], $page['taxes']]);
        $page = $this->rung('103')->index();
        $this->assertSame(['90', true, []], [$page['total']->text(), $page['vat_exempt'], $page['taxes']]);   // 112.00 -> 100.00 -> less 10%
        $page = $this->rung('102')->index();
        $this->assertSame(['89.6', false], [$page['total']->text(), $page['vat_exempt']]);
        $this->assertSame('9.6', $page['taxes'][0]['sale_tax_amount']->round(2)->text());
    }

    // ------------------------------------------------------------------------------------------------ the register

    public function test_a_sale_without_the_buyers_id_is_refused(): void
    {
        $register = $this->rung('101');
        $buyer = $register->index()['buyer'];
        // the panel: BIR's name for the ID, the customer's name and Tax Id prefilled, nothing remembered yet
        $this->assertSame(['SC', 'SC ID No.', '', 'Lola Santos', '111-222-333', true], [$buyer['code'], $buyer['id_label'], $buyer['id_number'], $buyer['name'], $buyer['tin'], $buyer['required']]);
        $page = $register->complete();
        $this->assertSame('sales/register', $page['view']);
        $this->assertSame(['key' => 'rpos_sales_buyer_id_required', 'args' => ['SC ID No.']], $page['error']);
        $this->assertSame([], $this->store->rows('sales'), 'nothing saved');
        $this->assertCount(1, $page['lines'], 'the sale stays on the register');
        $this->assertSame('Type the buyer\'s SC ID No. first: the discount is given only on seeing the ID.', Lang::line('rpos_sales_buyer_id_required', 'SC ID No.'));
        // spaces only are no ID either; an invoice is refused the same way
        $register->set_buyer(['id_number' => '   ']);
        $this->assertSame('sales/register', $register->complete()['view']);
        $invoice = $this->rung('102', 'sale_invoice');
        $this->assertSame(['key' => 'rpos_sales_buyer_id_required', 'args' => ['PNSTM ID No.']], $invoice->complete()['error']);
        // a customer without a code has no buyer fields and is never refused
        $this->assertNull($this->rung('104')->index()['buyer']);
        $this->assertSame('POS 1', $this->rung('104')->complete()['sale_id']);
    }

    public function test_the_completed_sale_keeps_its_buyer_and_the_id_is_remembered(): void
    {
        $register = $this->rung('101');
        $register->set_buyer(['id_number' => ' OSCA-1001 ', 'name' => 'Lola M.  Santos', 'tin' => '111-222-333-000']);
        $receipt = $register->complete();
        $this->assertSame('POS 1', $receipt['sale_id']);
        $record = $this->store->discount_buyer(1);
        $this->assertSame(['SC', 'OSCA-1001', 'Lola M. Santos', '111-222-333-000', '2026-10-25 10:00:00'], [$record['code'], $record['id_number'], $record['name'], $record['tin'], $record['recorded_at']]);
        $this->assertSame(['code' => 'SC', 'id_number' => 'OSCA-1001'], $this->store->remembered_buyer_id(101));
        // the next sale starts with the remembered ID; the name and TIN are the customer's again
        $buyer = $this->rung('101')->index()['buyer'];
        $this->assertSame(['OSCA-1001', 'Lola Santos', '111-222-333'], [$buyer['id_number'], $buyer['name'], $buyer['tin']]);
        // what was typed belongs to that customer: choosing another forgets it
        $register = $this->rung('103');
        $register->set_buyer(['id_number' => 'SPIC-9', 'child_name' => 'Baby Clara', 'child_birth_date' => '2024-01-15']);
        $this->assertSame(['SPIC-9', 'Baby Clara', '2024-01-15'], array_map(fn ($k) => $register->index()['buyer'][$k], ['id_number', 'child_name', 'child_birth_date']));
        $register->select_customer('102');
        $this->assertSame(['NAAC', '', ''], array_map(fn ($k) => $register->index()['buyer'][$k], ['code', 'id_number', 'child_name']));
        // a value longer than its field, or a birth date that is not one, is not taken
        $register->set_buyer(['id_number' => str_repeat('9', DiscountBuyer::ID_MAX + 1), 'child_birth_date' => '2024-02-30']);
        $this->assertSame('', $register->index()['buyer']['id_number']);
    }

    public function test_quotes_work_orders_and_suspended_sales_keep_no_buyer_until_completed(): void
    {
        foreach (['sale_quote', 'sale_work_order'] as $mode) {
            $register = $this->rung('101', $mode);
            $this->assertFalse($register->index()['buyer']['required'], $mode);
            $register->set_buyer(['id_number' => 'OSCA-1']);
            $page = $register->complete();
            $this->assertNotSame('sales/register', $page['view'], $mode . ' printed without asking');
        }
        $register = $this->rung('101');
        $register->set_buyer(['id_number' => 'OSCA-2']);
        $register->suspend();
        $this->assertCount(3, $this->store->rows('sales', ['sale_status' => SaveRows::SUSPENDED]));
        $this->assertSame([], array_filter(array_map(fn (array $s) => $this->store->discount_buyer((int) $s['sale_id']), $this->store->rows('sales'))), 'no record for any of them');
        // resumed and completed: the record comes with the completion, with the ID typed then
        $register = $this->register();
        $sale_id = (int) $this->store->rows('sales', ['sale_status' => SaveRows::SUSPENDED])[2]['sale_id'];
        $register->unsuspend($sale_id);
        $this->assertSame('', $register->index()['buyer']['id_number'], 'nothing remembered: no sale was completed');
        $this->assertSame('sales/register', $register->complete()['view']);
        $register->set_buyer(['id_number' => 'OSCA-3']);
        $this->assertSame('POS ' . $sale_id, $register->complete()['sale_id']);
        $this->assertSame('OSCA-3', $this->store->discount_buyer($sale_id)['id_number']);
    }

    public function test_a_return_by_receipt_carries_the_sales_buyer_and_is_never_refused(): void
    {
        $register = $this->rung('101');
        $register->set_buyer(['id_number' => 'OSCA-1001', 'name' => 'Lola M. Santos']);
        $register->complete();
        // the customer's code changes; the return still names the buyer the sale was given to
        $this->store->update('customers', ['person_id' => 101], ['discount_code' => 'PWD']);
        $return = $this->register();
        $return->change_mode('return');
        $page = $return->add('POS 1');
        $this->assertSame(['SC', 'OSCA-1001', 'Lola M. Santos', false], [$page['buyer']['code'], $page['buyer']['id_number'], $page['buyer']['name'], $page['buyer']['required']]);
        $return->add_payment('Cash', $page['total']->text());
        $this->assertSame('POS 2', $return->complete()['sale_id']);
        $this->assertSame(['SC', 'OSCA-1001', 'Lola M. Santos'], array_map(fn ($k) => $this->store->discount_buyer(2)[$k], ['code', 'id_number', 'name']));
        // a return without a receipt and without an ID: done, and no record
        $return = $this->rung('103', 'return');
        $this->assertSame('POS 3', $return->complete()['sale_id']);
        $this->assertNull($this->store->discount_buyer(3));
    }

    public function test_the_typed_buyer_survives_between_requests(): void
    {
        $register = $this->rung('103');
        $register->set_buyer(['id_number' => 'SPIC-9', 'child_name' => 'Baby Clara']);
        $saved = RegisterState::save($register);
        $again = $this->register();
        $this->assertTrue(RegisterState::load($again, $saved));
        $this->assertSame(['SPIC-9', 'Baby Clara'], [$again->index()['buyer']['id_number'], $again->index()['buyer']['child_name']]);
        // a sale saved in the session before these fields existed still loads (they start empty)
        $old = unserialize($saved, ['allowed_classes' => true]);
        foreach (['buyer_code', 'buyer_id', 'buyer_name', 'buyer_tin', 'buyer_child', 'buyer_child_birth'] as $field) {
            unset($old[$field]);
        }
        $before = $this->register();
        $this->assertTrue(RegisterState::load($before, serialize($old)));
        $this->assertSame('', $before->index()['buyer']['id_number']);
        $this->assertFalse(RegisterState::load($this->register(), str_replace('s:6:"SPIC-9"', 'i:9', $saved)), 'a damaged value starts a fresh sale');
    }

    // ------------------------------------------------------------------------------------------------ the shop file

    public function test_the_buyer_is_written_in_the_sales_own_transaction(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'buyers');
        try {
            SqliteGoldenReplay::seed_basic($db);
            $db->exec("UPDATE {customers} SET discount_code = 'PWD', discount = 2000 WHERE person_id = 101");
            $store = new SqliteStore($db);
            $now = new DateTimeImmutable('2026-10-25 10:00:00');
            $register = new Register($store, 1, $now);
            $register->select_customer('101');
            $page = $register->add('1');
            $register->add_payment('Cash', $page['total']->text());
            $register->set_buyer(['id_number' => 'PWD-0042']);
            $this->assertSame('POS 1', $store->transaction(fn () => $register->complete())['sale_id']);
            $this->assertSame(['sale_id' => 1, 'code' => 'PWD', 'id_number' => 'PWD-0042', 'name' => 'Customer 101', 'tin' => ''],
                array_intersect_key($db->row('SELECT * FROM {rpos_discount_buyers}'), array_flip(['sale_id', 'code', 'id_number', 'name', 'tin'])));
            $this->assertSame('PWD-0042', $db->value('SELECT id_number FROM {rpos_discount_buyer_ids} WHERE person_id = 101'));

            // a buyer the file refuses (no ID number: its CHECK) undoes the whole sale: the sale row written before it too
            $saver = new SaveRows(new Shop($store->config()), $store, '2026-10-25 11:00:00');
            $saver->buyer = ['code' => 'PWD', 'id_number' => '', 'name' => 'Customer 101', 'tin' => '', 'child_name' => '', 'child_birth_date' => ''];
            $cart = new Register($store, 1, $now);
            $cart->add('1');
            $cash = ['Cash' => new Payment('Cash', \Radiance\Pos\Num::of('89.6'), \Radiance\Pos\Num::zero())];
            $stock = $db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1');
            $log = ini_set('error_log', '/dev/null');
            try {
                $this->assertSame(-1, $store->transaction(fn () => $saver->save(-1, SaveRows::COMPLETED, $cart->cart->lines, 101, 1, '', null, null, null, SaveRows::SALE_TYPE_POS, $cash, [[], []])));
                // and a line the file refuses after the buyer was written (a price beyond its column) takes the buyer back
                $saver->buyer['id_number'] = 'PWD-0042';
                foreach ($cart->cart->lines as $line) {
                    $line->price = \Radiance\Pos\Num::of('10000000000000');
                }
                $this->assertSame(-1, $store->transaction(fn () => $saver->save(-1, SaveRows::COMPLETED, $cart->cart->lines, 101, 1, '', null, null, null, SaveRows::SALE_TYPE_POS, $cash, [[], []])));
            } finally {
                ini_set('error_log', (string) $log);
            }
            $this->assertSame([1, 1, 1], [(int) $db->value('SELECT COUNT(*) FROM {sales}'), (int) $db->value('SELECT COUNT(*) FROM {sales_items}'), (int) $db->value('SELECT COUNT(*) FROM {rpos_discount_buyers}')]);
            $this->assertSame($stock, $db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1'));
            // a quote's save writes none (only a completed sale keeps its buyer)
            $saver->buyer = ['code' => 'PWD', 'id_number' => 'PWD-1', 'name' => 'x', 'tin' => '', 'child_name' => '', 'child_birth_date' => ''];
            $id = $store->transaction(fn () => $saver->save(-1, SaveRows::SUSPENDED, $cart->cart->lines, 101, 1, '', null, null, 'Q-1', SaveRows::SALE_TYPE_QUOTE, [], [[], []]));
            $this->assertNull($store->discount_buyer($id));
        } finally {
            SqliteGoldenReplay::remove($file);
        }
    }

    public function test_the_update_dialog_corrects_the_buyer_but_never_removes_it(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'buyer_edit');
        try {
            SqliteGoldenReplay::seed_basic($db);
            $db->exec("UPDATE {customers} SET discount_code = 'SC', discount = 2000 WHERE person_id = 101");
            $store = new SqliteStore($db);
            $register = new Register($store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
            $register->select_customer('101');
            $page = $register->add('1');
            $register->add_payment('Cash', $page['total']->text());
            $register->set_buyer(['id_number' => 'OSCA-1O01']);
            $store->transaction(fn () => $register->complete());
            $editor = new Sales_edit($db, $store, new Shop($store->config()));
            $form = $editor->form(1);
            $this->assertSame(['SC', 'SC ID No.', 'OSCA-1O01'], [$form['buyer']['code'], $form['buyer']['id_label'], $form['buyer']['id_number']]);
            $post = ['date' => '10/25/2026 10:00:00 AM', 'customer_id' => '101', 'employee_id' => '1', 'comment' => '', 'number_of_payments' => '0'];
            $plan = static fn (array $over) => $editor->plan(1, $over + $post, ['Cash' => 'Cash'], static fn (string $t) => null, 'm/d/Y h:i:s A', false);
            // emptied: refused (the record is never removed)
            $this->assertSame([['rpos_sales_buyer_id_empty', 'SC ID No.']], $plan(['buyer_id_number' => ' ', 'buyer_name' => 'Customer 101', 'buyer_tin' => ''])['errors']);
            $this->assertSame([['rpos_sales_buyer_name_empty']], $plan(['buyer_id_number' => 'OSCA-1001', 'buyer_name' => '', 'buyer_tin' => ''])['errors']);
            $this->assertSame([['rpos_sales_buyer_too_long']], $plan(['buyer_id_number' => str_repeat('1', 41), 'buyer_name' => 'x', 'buyer_tin' => ''])['errors']);
            // a typo corrected: stamped with who and when, and the customer's remembered ID follows
            $good = $plan(['buyer_id_number' => 'OSCA-1001', 'buyer_name' => 'Customer 101', 'buyer_tin' => '123-456-789']);
            $this->assertSame([], $good['errors']);
            $editor->apply(1, $good, 3, '2026-10-26 09:00:00');
            $record = $store->discount_buyer(1);
            $this->assertSame(['OSCA-1001', '123-456-789', '2026-10-26 09:00:00', 3], [$record['id_number'], $record['tin'], $record['corrected_at'], (int) $record['corrected_by']]);
            $this->assertSame('OSCA-1001', $store->remembered_buyer_id(101)['id_number']);
            // nothing changed, or a sale without a record (one from before): nothing written
            $this->assertNull($plan(['buyer_id_number' => 'OSCA-1001', 'buyer_name' => 'Customer 101', 'buyer_tin' => '123-456-789'])['buyer']);
            $this->assertSame([null, []], [$editor->plan(1, $post, [], static fn (string $t) => null, 'm/d/Y h:i:s A', false)['buyer'], []]);
            $dialog = (string) file_get_contents(dirname(__DIR__) . '/modules/sales/views/form.php');
            $this->assertStringContainsString("name=\"buyer_<?php echo \$field; ?>\"", $dialog);
        } finally {
            SqliteGoldenReplay::remove($file);
        }
    }

    // ------------------------------------------------------------------------------------------------ the printouts

    public function test_every_receipt_prints_the_id_and_the_bir_receipt_fills_its_blanks(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'buyer_print');
        try {
            SqliteGoldenReplay::seed_basic($db);
            $db->exec("UPDATE {customers} SET discount_code = 'NAAC', discount = 2000, tax_id = '444-555-666' WHERE person_id = 101");
            $store = new SqliteStore($db);
            $register = new Register($store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
            $register->select_customer('101');
            $page = $register->add('1');
            $register->add_payment('Cash', $page['total']->text());
            $register->set_buyer(['id_number' => 'PNSTM-555', 'name' => 'Lydia De Vega']);
            $store->transaction(fn () => $register->complete());
            $plain = new Register($store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
            $plain->add('1');
            $plain->add_payment('Cash', '112');
            $store->transaction(fn () => $plain->complete());

            $config = $store->config();
            $print = function (int $sale_id, string $template, string $view = '') use ($db, $store, $config): string {
                AppConfig::set_all(['receipt_template' => $template, 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A'] + $config);
                $register = new Register($store, 1, new DateTimeImmutable('2026-10-25 12:00:00'));
                $sale = $store->rows('sales', ['sale_id' => $sale_id])[0];
                $r = (new Sales_receipt($db, $store, $register, 1))->data($register->receipt($sale_id), $sale, (string) $sale['sale_time'], 1);
                $r['kind'] = 'invoice';
                ob_start();
                try {
                    require dirname(__DIR__) . '/modules/sales/views/' . ($view === 'invoice' ? 'document_page' : $template) . '.php';
                } finally {
                    $html = (string) ob_get_clean();
                }

                return $html;
            };
            foreach (['receipt_default', 'receipt_short', 'receipt_tablet_long', 'receipt_tablet_short'] as $template) {
                $html = (string) preg_replace('/\s+/', ' ', strip_tags($print(1, $template)));
                $this->assertStringContainsString('PNSTM ID No.: PNSTM-555', str_replace(': ', ': ', str_replace(' :', ':', $html)), $template);
                $this->assertStringNotContainsString('PNSTM ID No.', strip_tags($print(2, $template)), $template . ': no record, no line');
            }
            $this->assertStringContainsString('PNSTM ID No.: PNSTM-555', strip_tags($print(1, 'receipt_default', 'invoice')), 'the A4 invoice');
            // the BIR receipt: the buyer's name, TIN and ID in the blanks, the ID named for its code; Address and Signature blank
            $bir = $print(1, 'receipt_bir');
            preg_match('#<table style="width:100%;" class="rpos-bir-blanks">(.*?)</table>#s', $bir, $m);
            $blanks = array_map(static fn (string $row): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($row))), preg_split('#</tr>#', $m[1]));
            $this->assertSame(['Customer: Lydia De Vega', 'Address:', 'TIN: 444-555-666', 'PNSTM ID No: PNSTM-555', 'Signature:', ''], $blanks);
            preg_match('#<table style="width:100%;" class="rpos-bir-blanks">(.*?)</table>#s', $print(2, 'receipt_bir'), $m);
            $this->assertStringContainsString('SC ID No', $m[1], 'a sale without a buyer keeps the old blanks');
        } finally {
            SqliteGoldenReplay::remove($file);
        }
    }
}

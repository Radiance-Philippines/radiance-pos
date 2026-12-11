<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

require_once __DIR__ . '/SqliteStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/sales/Code128.php';
require_once __DIR__ . '/../modules/sales/Sales_list.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/../modules/sales/Sales_print.php';
require_once __DIR__ . '/../modules/sales/Sales_mail.php';

/**
 * Daily Sales (modules/sales Sales_list, Sales_edit, Sales_print, Sales_mail) on a real shop file: the list's
 * figures as the SQL works them out, its filters, search and payments summary; a completed sale never changed (#97)
 * and the Update dialog's rules and integrity fixes on a suspended sale; Void with a reason and the stock; the BIR
 * receipt's VAT block from the sale's own tax rows; the mail (a capture transport: no mail is ever sent).
 */
final class SalesManageTest extends TestCase
{
    private string $file;
    private Db $db;
    private SqliteStore $store;

    protected function setUp(): void
    {
        $this->file = SqliteGoldenReplay::fresh_file();
        $this->db = SqliteGoldenReplay::connect($this->file, 'sales_manage');
        SqliteGoldenReplay::seed_basic($this->db);
        $this->store = new SqliteStore($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        SqliteGoldenReplay::remove($this->file);
    }

    private function shop(): Shop
    {
        return new Shop($this->store->config());
    }

    /** A sale rung up at the register (the engine), saved as the web register saves it */
    private function ring(array $items, array $payments, ?string $customer = null, string $when = '2026-10-22 09:00:00'): int
    {
        $register = new Register($this->store, 1, new DateTimeImmutable($when));
        if ($customer !== null) {
            $register->select_customer($customer);
        }
        foreach ($items as $item) {
            $register->add($item);
        }
        foreach ($payments as [$type, $amount]) {
            $register->add_payment($type, $amount);
        }
        $page = $this->store->transaction(fn () => $register->complete());

        return (int) $page['sale_id_num'];
    }

    /**
     * A GCash sale of 300.00 paid with 400.00, as older sales hold it: a Cash row of 0.00 refunding the 100.00 change.
     * The register takes no such payment any more (only cash is paid above what is due, owner 2026-12-11); the lists
     * still show the sales saved before.
     */
    private function gcash_with_change(): int
    {
        return $this->sale_rows([[2, 1000, 30000, 0, 0]], [['Cash', 0, 10000, 0], ['GCash', 40000, 0, 0]], [], '2026-10-22 09:00:00');
    }

    /** A sale written row by row (for exact rounding cases) */
    private function sale_rows(array $lines, array $payments, array $taxes = [], string $when = '2026-10-22 10:00:00', int $status = 0): int
    {
        $id = $this->db->insert('sales', ['sale_time' => $when, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'invoice_number' => null, 'quote_number' => null, 'sale_status' => $status, 'dinner_table_id' => null, 'work_order_number' => null, 'sale_type' => 0]);
        foreach ($lines as $i => [$item, $qty, $price, $discount, $type]) {
            $this->db->insert('sales_items', ['sale_id' => $id, 'item_id' => $item, 'line' => $i + 1, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => $qty, 'item_cost_price' => 0, 'item_unit_price' => $price, 'discount' => $discount, 'discount_type' => $type, 'item_location' => 1, 'print_option' => 0]);
        }
        foreach ($taxes as [$line, $item, $amount, $type]) {
            $this->db->insert('sales_items_taxes', ['sale_id' => $id, 'item_id' => $item, 'line' => $line, 'name' => 'VAT', 'percent' => 120000, 'tax_type' => $type, 'rounding_code' => 1, 'cascade_sequence' => 0, 'item_tax_amount' => $amount]);
        }
        foreach ($payments as [$type, $amount, $refund, $adjustment]) {
            $this->db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund, 'cash_adjustment' => $adjustment, 'employee_id' => 1, 'payment_time' => $when, 'reference_code' => '']);
        }

        return $id;
    }

    /** The list rows for a request, keyed by sale id */
    private function rows(array $get = [], ?int $employee = null): array
    {
        $get += ['start_date' => '2026-10-22', 'end_date' => '2026-10-22', 'limit' => 100];
        $filters = Sales_list::filters($get, '2026-10-22', false, fn (int $id): bool => $this->store->rows('sales', ['sale_id' => $id]) !== [], fn (string $n): ?int => null, $employee);
        $query = new Table_query(Sales_list::spec($filters, 2));
        $state = Table_query::clamp($query->state($get, 25), 1000);
        [$sql, $params] = $query->rows_sql($state);
        $out = [];
        foreach ($this->db->select($sql, $params) as $row) {
            $out[(int) $row['sale_id']] = $row;
        }

        return $out;
    }

    private function summary(array $get = [], ?int $employee = null): array
    {
        $get += ['start_date' => '2026-10-22', 'end_date' => '2026-10-22'];
        $filters = Sales_list::filters($get, '2026-10-22', false, fn (int $id): bool => $this->store->rows('sales', ['sale_id' => $id]) !== [], fn (string $n): ?int => null, $employee);
        [$sql, $params] = Sales_list::summary_sql($filters);

        return Sales_list::summary($this->db->select($sql, $params));
    }

    // ------------------------------------------------------------------------------------------------ the list

    public function test_the_list_shows_what_the_register_saved(): void
    {
        $cash = $this->ring(['1'], [['Cash', '150']]);
        $gcash = $this->gcash_with_change();
        $rows = $this->rows();
        $this->assertSame([1120000, 15000, 380000, 'Cash 112.00'], [$rows[$cash]['amount_due_e4'], $rows[$cash]['paid'], $rows[$cash]['change_due_e4'], $rows[$cash]['payment_type']]);
        // the change of a GCash payment is a Cash row of 0.00 refunding 100.00, listed first (the payment_type index)
        $this->assertSame([3000000, 40000, 1000000, 'Cash -100.00, GCash 400.00'], [$rows[$gcash]['amount_due_e4'], $rows[$gcash]['paid'], $rows[$gcash]['change_due_e4'], $rows[$gcash]['payment_type']]);
        // the same amount due as Sale::get_info (Takings) for these sales (VAT inside the price)
        $takings = new Radiance\Pos\Takings($this->shop(), $this->store);
        foreach ([$cash, $gcash] as $id) {
            $this->assertTrue($takings->sale($id)['amount_due']->eq(Num::scaled((int) $rows[$id]['amount_due_e4'], 4)));
        }
    }

    public function test_the_amount_due_rounds_as_the_sql_does(): void
    {
        // 3 x 10.99 less 12.5% (4.12125 -> 4.12) + 2 x (5.00 - 0.75) = 28.85 + 8.50; added tax 2.0412 + 1.0200 (summed
        // unrounded); a 0.04 cash adjustment counted once per line (behaviour 16): 40.4112 + 0.08
        $id = $this->sale_rows(
            [[1, 3000, 1099, 1250, 0], [2, 2000, 500, 75, 1]],
            [['Cash', 4050, 0, 0], ['Cash Adjustment', 4, 0, 1]],
            [[1, 1, 20412, 1], [2, 2, 10200, 1]]
        );
        $row = $this->rows()[$id];
        $this->assertSame(404912, (int) $row['amount_due_e4']);
        $this->assertSame(4050, (int) $row['paid'], 'the cash adjustment is not paid');
        $this->assertSame(405000 - 404912, (int) $row['change_due_e4']);
        $this->assertSame('Cash 40.50, Cash Adjustment 0.04', $row['payment_type']);
        // a negative (return) line rounds away from zero: -1 x 9.99 less 15% = -9.99 + 1.50 (1.4985 -> 1.50)
        $return = $this->sale_rows([[1, -1000, 999, 1500, 0]], [['Cash', -849, 0, 0]], [], '2026-10-22 11:00:00');
        $this->assertSame(-84900, (int) $this->rows()[$return]['amount_due_e4']);
        $this->assertSame(['amount_due_e4' => 404912 - 84900, 'paid' => 4050 - 849, 'change_due_e4' => 88], Sales_list::page_totals([$row, $this->rows()[$return]]));
    }

    public function test_a_sale_without_payments_has_no_amount_tendered(): void
    {
        $id = $this->sale_rows([[1, 1000, 11200, 0, 0]], []);
        $row = $this->rows()[$id];
        $this->assertNull($row['paid']);
        $this->assertNull($row['change_due_e4']);
        $this->assertArrayHasKey($id, $this->rows(['filters' => ['only_cash']]), 'Cash also takes the sales with no payment');
    }

    public function test_filters_search_and_receipt_number(): void
    {
        $cash = $this->ring(['1'], [['Cash', '150']], '101');
        $gcash = $this->gcash_with_change();
        $due = $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Due', 11200, 0, 0]]);
        $old = $this->ring(['1'], [['Cash', '112']], null, '2026-10-20 09:00:00');
        $this->assertSame([$cash, $gcash, $due], array_keys($this->rows()), 'today, by sale id');
        $this->assertSame([$cash, $gcash, $due, $old], array_keys($this->rows(['start_date' => '2026-10-20'])));
        $this->assertSame([$cash, $gcash], array_keys($this->rows(['filters' => ['only_cash']])), 'Cash matches GCash too (LIKE %Cash%)');
        $this->assertSame([$due], array_keys($this->rows(['filters' => ['only_due']])));
        $this->assertSame([], array_keys($this->rows(['filters' => ['only_invoices']])));
        $this->assertSame([$cash], array_keys($this->rows(['search' => 'Customer 1'])), 'first last');
        $this->assertSame([$gcash], array_keys($this->rows(['search' => 'pos ' . $gcash])), 'a receipt number, any case');
        $this->assertSame([], array_keys($this->rows(['search' => 'POS 99999'])), 'no such sale: a name search');
        $by_amount = array_keys($this->rows(['sort' => 'amount_due', 'order' => 'desc']));
        $this->assertSame($gcash, $by_amount[0]);
        $this->assertSame([$cash, $due], array_slice($by_amount, 1), 'equal amounts in id order');
    }

    public function test_the_light_count_counts_the_rows_the_list_shows(): void
    {
        $this->ring(['1'], [['Cash', '150']], '101');
        $this->gcash_with_change();
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Due', 11200, 0, 0]]);
        $this->sale_rows([], [['Cash', 5000, 0, 0]]);                                   // no line: never listed
        $this->sale_rows([[2, 2000, 30000, 0, 0]], [], [], '2026-10-22 13:00:00');      // no payment
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Cash', 11200, 0, 0], ['Gift Card:A1', 100, 0, 0]], [], '2026-10-22 14:00:00');
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Cash', 11200, 0, 0]], [], '2026-10-22 15:00:00', 2);   // deleted
        $this->ring(['1'], [['Cash', '112']], '101', '2026-10-20 09:00:00');
        rpos_test_unlocked($this->db, fn () => $this->db->exec("UPDATE {sales} SET invoice_number = 'INV-7' WHERE sale_id = 2"));
        $requests = [[], ['start_date' => '2026-10-20'], ['start_date' => '2026-10-21', 'end_date' => '2026-10-21'], ['filters' => ['only_invoices']],
            ['filters' => ['only_deleted']], ['search' => 'Customer'], ['search' => 'customer 101'], ['search' => 'nobody'], ['search' => 'POS 2'],
            ['search' => 'pos 4'], ['filters' => ['only_cash']], ['filters' => ['only_due', 'only_invoices']], ['start_date' => '2026-10-20', 'search' => '101', 'filters' => ['only_invoices']]];
        foreach ($requests as $get) {
            $get += ['start_date' => '2026-10-22', 'end_date' => '2026-10-22'];
            $filters = Sales_list::filters($get, '2026-10-22', false, fn (int $id): bool => $this->store->rows('sales', ['sale_id' => $id]) !== [], fn (string $n): ?int => null);
            $spec = Sales_list::spec($filters, 2);
            $light = new Table_query($spec);
            $full = new Table_query(['count_from' => null] + $spec);
            $state = $light->state($get, 25);
            [$sql, $params] = $light->count_sql($state);
            [$full_sql, $full_params] = $full->count_sql($state);
            [$rows_sql, $rows_params] = $light->rows_sql($state, true);
            $label = json_encode($get);
            $this->assertSame(isset($spec['count_from']), !array_intersect($filters['flags'] ? array_keys(array_filter($filters['flags'])) : [], array_keys(Sales_list::PAYMENT_FILTERS)), "$label: light only without a payment filter");
            $this->assertSame((int) $this->db->value($full_sql, $full_params), (int) $this->db->value($sql, $params), "$label: the light count is the full one");
            $this->assertSame(count($this->db->select($rows_sql, $rows_params)), (int) $this->db->value($sql, $params), "$label: the count is the rows listed");
        }
    }

    public function test_a_page_found_by_its_ids_first_is_the_page_of_the_whole_list(): void
    {
        $this->db->insert('people', ['person_id' => 2, 'first_name' => 'Second', 'last_name' => 'Cashier', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'second', 'password' => 'x', 'person_id' => 2, 'deleted' => 0, 'hash_version' => 2]);
        $this->ring(['1'], [['Cash', '150']], '101');
        $this->gcash_with_change();
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Due', 11200, 0, 0]]);
        $this->sale_rows([], [['Cash', 5000, 0, 0]]);
        $this->sale_rows([[2, 2000, 30000, 0, 0]], [], [], '2026-10-22 13:00:00');
        $this->sale_rows([[1, 3000, 1099, 1250, 0], [2, 2000, 500, 75, 1]], [['Cash', 4050, 0, 0], ['Cash Adjustment', 4, 0, 1]], [[1, 1, 20412, 1], [2, 2, 10200, 1]], '2026-10-22 14:00:00');
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Cash', 11200, 0, 0]], [], '2026-10-22 15:00:00', 2);
        $this->ring(['1'], [['Cash', '112']], '101', '2026-10-20 09:00:00');
        $this->ring(['2'], [['Cash', '300']], null, '2026-10-21 09:00:00');
        rpos_test_unlocked($this->db, function (): void {
            $this->db->exec("UPDATE {sales} SET invoice_number = 'INV-7' WHERE sale_id = 2");
            $this->db->exec('UPDATE {sales} SET employee_id = 2 WHERE sale_id = 3');
        });
        $requests = [[], ['start_date' => '2026-10-20'], ['filters' => ['only_invoices']], ['filters' => ['only_deleted']], ['search' => 'customer'],
            ['search' => 'POS 2'], ['filters' => ['only_cash']], ['start_date' => '2026-10-20', 'search' => '101']];
        $sorts = [[], ['sort' => 'sale_id', 'order' => 'desc'], ['sort' => 'sale_time', 'order' => 'desc'], ['sort' => 'customer_name', 'order' => 'asc'],
            ['sort' => 'invoice_number', 'order' => 'desc'], ['sort' => 'amount_due', 'order' => 'desc']];
        $paged = 0;
        foreach ($requests as $get) {
            foreach ($sorts as $sort) {
                foreach ([[2, 0], [2, 2], [2, 4], [10, 0]] as [$limit, $offset]) {
                    foreach ([null, 1, 2] as $employee) {
                        $request = $get + $sort + ['start_date' => '2026-10-22', 'end_date' => '2026-10-22', 'limit' => $limit, 'offset' => $offset];
                        $filters = Sales_list::filters($request, '2026-10-22', false, fn (int $id): bool => $this->store->rows('sales', ['sale_id' => $id]) !== [], fn (string $n): ?int => null, $employee);
                        $spec = Sales_list::spec($filters, 2);
                        $two = new Table_query($spec);
                        $one = new Table_query(['paged' => null] + $spec);
                        $state = Table_query::clamp($two->state($request, 25), 1000);
                        [$sql, $params] = $two->rows_sql($state);
                        [$one_sql, $one_params] = $one->rows_sql($state);
                        $label = json_encode($request) . ($employee === null ? '' : " employee $employee's own sales");
                        $paged += (int) str_starts_with($sql, 'WITH ' . Table_query::PAGE);
                        $this->assertSame($this->db->select($one_sql, $one_params), $this->db->select($sql, $params), "$label: the same rows, same order, same figures");
                        [$all_sql, $all_params] = $two->rows_sql($state, true);
                        $this->assertStringNotContainsString(Table_query::PAGE, $all_sql, 'the export reads every row in one step');
                    }
                }
            }
        }
        $this->assertGreaterThan(300, $paged, 'most of these pages were found in two steps');
    }

    public function test_the_payments_summary(): void
    {
        $this->ring(['1'], [['Cash', '150']]);
        $this->gcash_with_change();
        $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Gift Card:A1', 5000, 0, 0], ['Gift Card:B2', 6200, 0, 0]]);
        $summary = $this->summary();
        $this->assertSame([['Cash', 11200 - 10000], ['GCash', 40000], ['Gift Card', 11200]], $summary['rows'], 'gift cards as one, last');
        $this->assertSame(1200 + 40000 + 11200, $summary['total']);
        $this->assertSame([['Cash', 1200], ['GCash', 40000]], $this->summary(['filters' => ['only_cash']])['rows']);
    }

    public function test_who_sees_only_their_own_sales_lists_and_adds_up_only_theirs(): void
    {
        // #96: two cashiers' sales today; employee 2 rang the GCash one
        $this->db->insert('people', ['person_id' => 2, 'first_name' => 'Second', 'last_name' => 'Cashier', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'second', 'password' => 'x', 'person_id' => 2, 'deleted' => 0, 'hash_version' => 2]);
        $cash = $this->ring(['1'], [['Cash', '150']]);
        $gcash = $this->gcash_with_change();
        $due = $this->sale_rows([[1, 1000, 11200, 0, 0]], [['Due', 11200, 0, 0]]);
        rpos_test_unlocked($this->db, fn () => $this->db->exec('UPDATE {sales} SET employee_id = 2 WHERE sale_id = :id', ['id' => $gcash]));
        $everyone = $this->rows();
        $this->assertSame([$cash, $gcash, $due], array_keys($everyone));
        // employee 1: their two sales, each row exactly as everyone's list has it, and the payments summary of theirs
        $mine = $this->rows([], 1);
        $this->assertSame([$cash, $due], array_keys($mine));
        foreach ($mine as $id => $row) {
            $this->assertSame($everyone[$id], $row, 'the same figures');
        }
        // (the GCash sale's change is a Cash row refunding 100.00: it is employee 2's)
        $this->assertSame([['Cash', 11200], ['Due', 11200]], $this->summary([], 1)['rows']);
        $this->assertSame([['Cash', 11200 - 10000], ['Due', 11200], ['GCash', 40000]], $this->summary()['rows'], 'everyone\'s, as before');
        // employee 2: theirs; the other's receipt number finds nothing, whatever is typed or filtered
        $this->assertSame([$gcash], array_keys($this->rows([], 2)));
        $this->assertSame([], array_keys($this->rows(['search' => 'POS ' . $cash], 2)));
        $this->assertSame([], $this->summary(['search' => 'POS ' . $cash], 2)['rows']);
        $this->assertSame([], array_keys($this->rows(['filters' => ['only_due']], 2)));
        $this->assertSame([], array_keys($this->rows([], 77)), 'someone with no sales: nothing');
        // the request cannot choose the employee: the list's filters never read one from it
        $this->assertNull(Sales_list::filters(['employee' => '1', 'employee_id' => '1'], '2026-10-22', false, fn (int $id): bool => false, fn (string $n): ?int => null)['employee']);
    }

    public function test_the_deleted_filter_lists_deleted_sales(): void
    {
        $kept = $this->ring(['1'], [['Cash', '150']]);
        $gone = $this->ring(['2'], [['Cash', '300']]);
        $this->assertSame([], (new Sales_edit($this->db, $this->store, $this->shop()))->void($gone, 1, '2026-10-22 12:00:00', 'duplicate', '')['errors']);
        $this->assertSame([$kept], array_keys($this->rows()));
        $this->assertSame([$gone], array_keys($this->rows(['filters' => ['only_deleted']])));
        $this->assertSame([['Cash', 30000]], $this->summary(['filters' => ['only_deleted']])['rows']);
    }

    // ------------------------------------------------------------------------------------------------ Update

    private function edit(): Sales_edit
    {
        return new Sales_edit($this->db, $this->store, $this->shop());
    }

    /**
     * A SUSPENDED sale (not an invoice yet: the only kind the Update dialog still changes, #97), written row by row, for
     * $customer
     */
    private function suspended(array $lines, array $payments, ?int $customer = null): int
    {
        $id = $this->sale_rows($lines, $payments, [], '2026-10-22 10:00:00', 1);
        if ($customer !== null) {
            $this->db->exec('UPDATE {sales} SET customer_id = :c WHERE sale_id = :id', ['c' => $customer, 'id' => $id]);
        }

        return $id;
    }

    private function post(int $sale_id, array $changes = []): array
    {
        $form = $this->edit()->form($sale_id);
        $post = ['date' => date('m/d/Y h:i:s A', strtotime($form['sale']['sale_time'])), 'customer_id' => (string) ($form['sale']['customer_id'] ?? ''), 'employee_id' => '1', 'comment' => '', 'number_of_payments' => (string) count($form['payments'])];
        foreach ($form['payments'] as $i => $p) {
            $post['payment_id_' . $i] = (string) $p['payment_id'];
            $post['payment_type_' . $i] = $p['payment_type'];
            $post['refund_type_' . $i] = 'Cash';
        }

        return $changes + $post;
    }

    private function plan(int $sale_id, array $post, bool $invoice_field = false): array
    {
        $options = ['Cash' => 'Cash', 'GCash' => 'GCash'];

        return $this->edit()->plan($sale_id, $post, $options, static fn (string $t): ?Num => preg_match('/^-?[\d,]+(\.\d+)?$/', $t) ? Num::of(str_replace(',', '', $t)) : null, 'm/d/Y h:i:s A', $invoice_field);
    }

    public function test_a_completed_sale_is_never_changed(): void
    {
        // #97 (owner, 2026-10-25: "Void with reason" = no edits after completion): every edit path refuses it
        $id = $this->ring(['2'], [['Cash', '400']], '101');
        $form = $this->edit()->form($id);
        $this->assertTrue($form['locked']);
        $this->assertSame([['rpos_void_locked']], $this->plan($id, $this->post($id, ['comment' => 'checked', 'date' => '10/21/2026 08:30:00 AM']))['errors']);
        try {
            $this->edit()->apply($id, ['sale' => ['sale_time' => '2026-10-21 08:30:00', 'customer_id' => null, 'employee_id' => 1, 'comment' => 'x', 'invoice_number' => 'INV9'], 'payments' => []], 1, '2026-10-22 12:00:00');
            $this->fail('apply changed a completed sale');
        } catch (Sales_locked) {
        }
        // and the shop file itself refuses a change of the sale, its lines, payments or taxes, whatever writes it
        foreach ([
            "UPDATE {sales} SET sale_time = '2026-10-21 08:30:00' WHERE sale_id = $id", "UPDATE {sales} SET customer_id = NULL WHERE sale_id = $id",
            "UPDATE {sales} SET employee_id = 2 WHERE sale_id = $id", "UPDATE {sales} SET invoice_number = 'INV9' WHERE sale_id = $id",
            "UPDATE {sales} SET comment = 'x' WHERE sale_id = $id", "UPDATE {sales} SET sale_status = 1 WHERE sale_id = $id",
            "UPDATE {sales_payments} SET payment_type = 'Cash' WHERE sale_id = $id", "DELETE FROM {sales_payments} WHERE sale_id = $id",
            "UPDATE {sales_items} SET item_unit_price = 1 WHERE sale_id = $id", "DELETE FROM {sales_items} WHERE sale_id = $id",
            "UPDATE {sales_taxes} SET sale_tax_amount = 0 WHERE sale_id = $id", "DELETE FROM {sales} WHERE sale_id = $id",
        ] as $sql) {
            try {
                $this->db->exec($sql);
                $this->fail($sql . ' was allowed');
            } catch (PDOException $e) {
                $this->assertStringContainsString('radiance-pos: a completed sale is never', $e->getMessage(), $sql);
            }
        }
        $sale = $this->store->rows('sales', ['sale_id' => $id])[0];
        $this->assertSame(['2026-10-22 09:00:00', 101, '', 0], [$sale['sale_time'], (int) $sale['customer_id'], (string) $sale['comment'], (int) $sale['sale_status']]);
        $this->assertSame(1000000, (int) $this->rows()[$id]['change_due_e4'], 'its figures as they were');
        // a note is kept beside it (the activity log), never in it
        $this->assertSame([['rpos_void_note_empty']], $this->edit()->note($id, '  ', 1));
        $this->assertSame([['rpos_void_note_too_long', '500']], $this->edit()->note($id, str_repeat('x', 501), 1));
        $this->assertSame([], $this->edit()->note($id, 'Customer came back for the receipt.', 1));
        $this->assertSame(['Customer came back for the receipt.'], array_column($this->edit()->form($id)['notes'], 'summary'));
        $this->assertSame('', (string) $this->store->rows('sales', ['sale_id' => $id])[0]['comment']);
    }

    public function test_saving_a_comment_keeps_the_change_row(): void
    {
        // a suspended sale paid by GCash with its change row (Cash 0.00 refunding 100.00)
        $id = $this->suspended([[2, 1000, 30000, 0, 0]], [['Cash', 0, 10000, 0], ['GCash', 40000, 0, 0]]);
        $this->assertFalse($this->edit()->form($id)['locked']);
        $plan = $this->plan($id, $this->post($id, ['comment' => 'checked']));
        $this->assertSame([], $plan['errors']);
        $this->assertSame([], $plan['payments'], 'nothing to change in the payments');
        $this->edit()->apply($id, $plan, 1, '2026-10-22 12:00:00');
        $this->assertSame([[0, 10000], [40000, 0]], array_map(static fn (array $p): array => [(int) $p['payment_amount'], (int) $p['cash_refund']], $this->edit()->payments($id)), 'never deleted: the Cash 0.00 / refund 100.00 row');
        $this->assertSame('checked', $this->store->rows('sales', ['sale_id' => $id])[0]['comment']);
        $this->assertSame(['sale.edited'], array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE what_table = 'sales' AND what_id = :id", ['id' => (string) $id]), 'action'), 'logged');
    }

    public function test_payment_types_change_only_on_this_sale_and_only_to_offered_types(): void
    {
        $id = $this->suspended([[1, 1000, 11200, 0, 0]], [['Cash', 15000, 3800, 0]]);
        $other = $this->ring(['2'], [['Cash', '300']]);
        $other_payment = (int) $this->store->rows('sales_payments', ['sale_id' => $other])[0]['payment_id'];
        $post = $this->post($id);
        $post['payment_type_0'] = 'GCash';
        $post['number_of_payments'] = '2';
        $post['payment_id_1'] = (string) $other_payment; // a crafted post naming another sale's payment
        $post['payment_type_1'] = 'GCash';
        $plan = $this->plan($id, $post);
        $this->assertCount(1, $plan['payments']);
        $this->edit()->apply($id, $plan, 1, '2026-10-22 12:00:00');
        $this->assertSame('GCash', $this->store->rows('sales_payments', ['sale_id' => $id])[0]['payment_type']);
        $this->assertSame('Cash', $this->store->rows('sales_payments', ['payment_id' => $other_payment])[0]['payment_type'], 'another sale is never touched');
        $post = $this->post($id);
        $post['payment_type_0'] = 'Gift Card:XYZ';
        $this->assertSame([], $this->plan($id, $post)['payments'], 'a type the form did not offer is not taken');
    }

    public function test_a_type_the_form_no_longer_offers_is_kept(): void
    {
        $id = $this->suspended([[1, 1000, 11200, 0, 0]], [['Due', 11200, 0, 0]]);
        $post = $this->post($id); // the form shows "Due" selected (it adds the payment's own type)
        $this->assertSame([], $this->plan($id, $post)['payments']);
        $post['payment_type_0'] = 'Cash';
        $this->assertSame('Cash', $this->plan($id, $post)['payments'][0][2]['payment_type'], 'still changeable to an offered type');
    }

    public function test_a_refund_given_another_way_becomes_that_payment(): void
    {
        $id = $this->suspended([[2, 1000, 30000, 0, 0]], [['Cash', 0, 10000, 0], ['GCash', 40000, 0, 0]]);
        $form = $this->edit()->form($id);
        $post = $this->post($id);
        $change_row = array_search('Cash', array_column($form['payments'], 'payment_type'), true);
        $post['refund_type_' . $change_row] = 'Credit Card';
        $options = ['Cash' => 'Cash', 'GCash' => 'GCash', 'Credit Card' => 'Credit Card'];
        $parse = static fn (string $t): ?Num => Num::of($t);
        $plan = $this->edit()->plan($id, $post, $options, $parse, 'm/d/Y h:i:s A', false);
        $this->assertSame('Credit Card', $plan['payments'][0][2]['payment_type']);
        $this->assertSame('-100.00', $plan['payments'][0][2]['payment_amount']->text(2));
        $this->assertTrue($plan['payments'][0][2]['cash_refund']->is_zero());
        // a refund type with "Cash" in its name counts as cash (strstr), so GCash changes nothing
        $post['refund_type_' . $change_row] = 'GCash';
        $this->assertSame([], $this->edit()->plan($id, $post, $options, $parse, 'm/d/Y h:i:s A', false)['payments']);
    }

    public function test_a_balance_due_takes_a_new_payment_with_its_change(): void
    {
        $id = $this->suspended([[1, 1000, 11200, 0, 0]], [['Cash', 5000, 0, 0]]);
        $this->assertTrue($this->edit()->form($id)['balance_due']->eq('62'));
        $plan = $this->plan($id, $this->post($id, ['payment_type_new' => 'GCash', 'payment_amount_new' => '1,000.00']));
        $this->assertSame([], $plan['errors']);
        [$what, , $row] = $plan['payments'][0];
        $this->assertSame('insert', $what);
        $this->assertSame('GCash', $row['payment_type']);
        $this->assertTrue($row['payment_amount']->eq('1000'));
        $this->assertTrue($row['cash_refund']->eq('938'), 'tendered 1,050.00 over 112.00');
        $this->assertSame(['sales_must_enter_numeric'], $this->plan($id, $this->post($id, ['payment_type_new' => 'GCash', 'payment_amount_new' => 'abc']))['errors'][0]);
        $this->assertSame([], $this->plan($id, $this->post($id, ['payment_type_new' => Sales_edit::UNASSIGNED, 'payment_amount_new' => '62']))['payments']);
    }

    public function test_the_dialogs_checks(): void
    {
        $id = $this->suspended([[1, 1000, 11200, 0, 0]], [['Cash', 15000, 3800, 0]]);
        $this->assertSame([['sales_date_required']], $this->plan($id, $this->post($id, ['date' => '13/45/2026 99:00:00 XM']))['errors']);
        $this->assertSame([['rpos_sales_customer_unknown']], $this->plan($id, $this->post($id, ['customer_id' => '999']))['errors']);
        $this->assertSame([['rpos_sales_employee_unknown']], $this->plan($id, $this->post($id, ['employee_id' => '']))['errors']);
        $other = $this->suspended([[1, 1000, 11200, 0, 0]], [['Cash', 15000, 3800, 0]]);
        $this->db->exec("UPDATE {sales} SET invoice_number = 'INV7' WHERE sale_id = :id", ['id' => $other]);
        $this->assertSame([['sales_invoice_number_duplicate', 'INV7']], $this->plan($id, $this->post($id, ['invoice_number' => 'INV7']), true)['errors']);
        // invoices off: the form has no invoice box, the stored number stays (never NULL)
        $plan = $this->plan($other, $this->post($other));
        $this->assertSame('INV7', $plan['sale']['invoice_number']);
    }

    public function test_a_new_date_and_a_new_customer_take_the_points(): void
    {
        $id = $this->suspended([[1, 1000, 11200, 0, 0]], [['Cash', 15000, 3800, 0]], 101);
        $this->db->insert('people', ['first_name' => 'Other', 'last_name' => 'Buyer', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'person_id' => 102]);
        $this->db->insert('customers', ['person_id' => 102, 'taxable' => 1, 'tax_id' => '', 'discount' => 0, 'discount_type' => 0, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1, 'points' => 5]);
        $this->db->exec('UPDATE {customers} SET points = 30 WHERE person_id = 101');
        $this->db->insert('sales_reward_points', ['sale_id' => $id, 'earned' => 12, 'used' => 2]);
        $plan = $this->plan($id, $this->post($id, ['date' => '10/21/2026 08:30:00 AM', 'customer_id' => '102']));
        $this->assertSame([], $plan['errors']);
        $this->edit()->apply($id, $plan, 1, '2026-10-22 12:00:00');
        $this->assertSame('2026-10-21 08:30:00', $this->store->rows('sales', ['sale_id' => $id])[0]['sale_time']);
        $this->assertSame(20, (int) $this->store->customer(101)['points']);
        $this->assertSame(15, (int) $this->store->customer(102)['points']);
    }

    // ------------------------------------------------------------------------------------------------ Void (#97)

    public function test_a_void_alerts_the_reports_people_on_their_phones_never_the_one_who_voided(): void
    {
        // #175 (owner, 2026-10-31: "Voided sale + short/over cash"): Olivia has Reports and a phone for alerts; the
        // voider (person 1) has a phone too
        foreach (['0027_phones.sql', '0029_push.sql'] as $m) {
            $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $m)));
        }
        $this->db->exec("INSERT INTO {people} (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (902, 'Olivia', 'Owner', '', '', '', '', '', '', '', '', '')");
        $this->db->exec("INSERT INTO {employees} (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('olivia', 'x', 902, 0, 2, '', 'en-US')");
        $this->db->exec("INSERT OR IGNORE INTO {modules} (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports')");
        $this->db->exec("INSERT OR IGNORE INTO {permissions} (permission_id, module_id) VALUES ('reports', 'reports')");
        $this->db->exec("INSERT INTO {grants} (permission_id, person_id, menu_group) VALUES ('reports', 902, 'home'), ('reports', 1, 'home')");
        foreach ([902, 1] as $person) {
            $this->db->exec("INSERT INTO {rpos_phones} (person_id, public_key, linked_at, push_token) VALUES ($person, 'k', '2026-10-22 08:00:00', 'fcm-$person:" . str_repeat('A', 40) . "')");
        }
        \Radiance\Support::forget();
        $id = $this->ring(['1', '1'], [['Cash', '300']]);
        $this->assertSame([], $this->edit()->void($id, 1, '2026-10-22 12:00:00', 'wrong_price', '')['errors']);
        $rows = $this->db->select('SELECT person_id, kind, title, body, path, tag FROM {rpos_push_queue}');
        $this->assertCount(1, $rows);
        $this->assertSame([902, 'sale_voided', 'sales/receipt/' . $id, 'sale_voided-' . $id], [(int) $rows[0]['person_id'], $rows[0]['kind'], $rows[0]['path'], $rows[0]['tag']]);
        $this->assertStringStartsWith('POS ' . $id . ', by', $rows[0]['body']);
        $this->assertStringEndsWith(' · Wrong price', $rows[0]['body']);
        $this->assertMatchesRegularExpression('/^Sale voided · \D*\d/', $rows[0]['title']);
        \Radiance\Support::forget();
    }

    public function test_a_void_needs_a_reason_gives_the_stock_back_once_and_is_final(): void
    {
        $id = $this->ring(['1', '1'], [['Cash', '300']]);
        $stock = fn (): int => (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1 AND location_id = 1');
        $this->assertSame(98000, $stock());
        $edit = $this->edit();
        foreach ([['', '', 'rpos_void_reason_required'], ['wrong', '', 'rpos_void_reason_required'], ['other', ' ', 'rpos_void_reason_text_required'], ['wrong_price', str_repeat('x', 256), 'rpos_void_reason_too_long']] as [$code, $text, $error]) {
            $this->assertSame([[$error, '255']], $edit->void($id, 1, '2026-10-22 12:00:00', $code, $text)['errors'], $code);
        }
        $this->assertSame([98000, 0, 0], [$stock(), (int) $this->store->rows('sales', ['sale_id' => $id])[0]['sale_status'], (int) $this->db->value('SELECT COUNT(*) FROM {rpos_voids}')], 'nothing voided without a reason');
        $done = $edit->void($id, 1, '2026-10-22 12:00:00', 'other', '  Rang the wrong   branch ');
        $this->assertSame([], $done['errors']);
        $this->assertSame(['other', 'Rang the wrong branch', null, 1], [$done['void']['reason_code'], $done['void']['reason_text'], $done['void']['number'], $done['void']['voided_by']]);
        $this->assertSame(100000, $stock());
        $this->assertSame(2, (int) $this->store->rows('sales', ['sale_id' => $id])[0]['sale_status']);
        $this->assertSame(['Deleting sale ' . $id], array_unique(array_column($this->db->select("SELECT trans_comment FROM {inventory} WHERE trans_comment LIKE 'Deleting%'"), 'trans_comment')));
        $this->assertSame([['rpos_void_already']], $edit->void($id, 1, '2026-10-22 12:00:00', 'duplicate', '')['errors'], 'a voided sale is not voided again');
        $this->assertSame(100000, $stock());
        // final: no restore, the engine never completes it again
        $this->assertFalse(method_exists($edit, 'restore'));
        $register = new Register($this->store, 1, new DateTimeImmutable('2026-10-22 13:00:00'));
        $register->unsuspend($id);
        $this->assertNull($this->store->transaction(fn () => $register->complete()));
        $this->assertSame([100000, 2], [$stock(), (int) $this->store->rows('sales', ['sale_id' => $id])[0]['sale_status']]);
        // a suspended sale is canceled at the register, not voided here
        $suspended = $this->suspended([[1, 1000, 11200, 0, 0]], []);
        $this->assertSame([['rpos_void_not_completed']], $edit->void($suspended, 1, '2026-10-22 12:00:00', 'duplicate', '')['errors']);
        // logged once, with the reason
        $this->assertSame([['sale.voided', 'POS ' . $id . ' · other: Rang the wrong branch']], array_map(static fn (array $r): array => [$r['action'], $r['summary']],
            $this->db->select("SELECT action, summary FROM {rpos_activity} WHERE action = 'sale.voided'")));
    }

    /** Aikido (2026-12-11): a voided sale gives its gift card payment back (it used to keep it, as CI3 did), once */
    public function test_a_void_gives_the_gift_card_payment_back(): void
    {
        $this->db->insert('giftcards', ['record_time' => '2026-10-01 00:00:00', 'giftcard_number' => 'GC1', 'value' => 50000, 'deleted' => 0, 'person_id' => null]);
        $id = $this->ring(['1'], [['Gift Card', 'GC1']]);
        $value = fn (): int => (int) $this->db->value("SELECT value FROM {giftcards} WHERE giftcard_number = 'GC1'");
        $this->assertSame(50000 - 11200, $value());
        $this->edit()->void($id, 1, '2026-10-22 12:00:00', 'customer_cancelled', '');
        $this->assertSame(50000, $value(), 'a voided sale gives its gift card payment back');
        $this->edit()->void($id, 1, '2026-10-22 12:00:00', 'customer_cancelled', '');
        $this->assertSame(50000, $value(), 'once');
    }

    // ------------------------------------------------------------------------------------------------ BIR

    public function test_the_bir_vat_block_comes_from_the_sales_tax_rows(): void
    {
        $id = $this->ring(['1', '2'], [['Cash', '500']]);
        $register = new Register($this->store, 1, new DateTimeImmutable('2026-10-22 12:00:00'));
        $page = $register->receipt($id);
        $bir = Sales_print::bir($this->store, $this->shop(), $id, $page, false);
        // 112.00 + 300.00 with 12% VAT inside: VAT 44.14 (4.71 + 32.14 + ... as the engine groups it), VATable = basis - VAT
        $vat = Num::zero();
        $basis = Num::zero();
        foreach ($this->store->rows('sales_taxes', ['sale_id' => $id]) as $row) {
            $vat = $vat->add(Num::scaled((int) $row['sale_tax_amount'], 4));
            $basis = $basis->add(Num::scaled((int) $row['sale_tax_basis'], 4));
        }
        $this->assertSame($vat->text(4), $bir['vat']->text(4));
        $this->assertSame($basis->sub($vat)->text(4), $bir['vat_sales']->text(4));
        $this->assertSame('0.0000', $bir['non_vat']->text(4));
        $this->assertSame($basis->sub($vat)->text(4), $bir['total_sales']->text(4));
        $this->assertSame('412.00', $bir['total']->text(2));
        $this->assertSame('0.00', $bir['vat_exemption']->text(2));
    }

    public function test_untaxed_lines_are_non_vat_and_an_exempt_sale_shows_its_exemption(): void
    {
        $id = $this->sale_rows([[1, 1000, 10000, 2000, 0], [2, 1000, 5000, 0, 0]], [['Cash', 13000, 0, 0]]);
        $page = (new Register($this->store, 1, new DateTimeImmutable('2026-10-22 12:00:00')))->receipt($id);
        $bir = Sales_print::bir($this->store, $this->shop(), $id, $page, false);
        $this->assertTrue($bir['non_vat']->eq('130'), '80.00 + 50.00, no tax rows');
        $this->assertTrue($bir['vat_sales']->is_zero());
        // SC/PWD exempt (the lines' prices are already VAT-free): the VAT they would carry, 12% of 100.00 + 50.00
        $exempt = Sales_print::bir($this->store, $this->shop(), $id, $page, true);
        $this->assertTrue($exempt['non_vat']->eq('130'));
        $this->assertTrue($exempt['vat_exemption']->eq('18'));
        $this->assertSame('2', Sales_print::units($page['lines']));
        $this->db->exec("INSERT INTO {app_config} (`key`, `value`) VALUES ('sc_pwd_vat_exempt', '1')");
        $this->assertTrue(Sales_print::was_vat_exempt($this->store, $this->shop(), $id, ['discount_code' => 'SC']));
        $this->assertFalse(Sales_print::was_vat_exempt($this->store, $this->shop(), $id, ['discount_code' => '']));
    }

    // ------------------------------------------------------------------------------------------------ mail

    public function test_mail_is_offered_only_when_the_shop_has_it_set_up_and_goes_to_the_capture(): void
    {
        $settings = ['email' => 'shop@example.com', 'company' => "PGT\r\nBcc: x@y.z", 'protocol' => 'smtp', 'smtp_host' => '', 'smtp_port' => '465', 'mailpath' => '/nonexistent/sendmail'];
        $this->assertFalse((new Sales_mail($settings))->configured(), 'smtp without a host');
        $this->assertTrue((new Sales_mail(['smtp_host' => 'smtp.example.com'] + $settings))->configured());
        $this->assertFalse((new Sales_mail(['protocol' => 'sendmail'] + $settings))->configured(), 'no sendmail there');
        $this->assertFalse((new Sales_mail(['email' => ''] + $settings, static fn (): bool => true))->configured(), 'no sender address');
        $sent = [];
        $mail = new Sales_mail($settings, static function (array $m) use (&$sent): bool {
            $sent[] = $m;

            return true;
        });
        $this->assertTrue($mail->configured());
        $this->assertFalse($mail->send('not an address', 'Receipt', '<p>x</p>'));
        $this->assertFalse($mail->send("buyer@example.com\r\nBcc: evil@example.com", 'Receipt', '<p>x</p>'), 'an address with a line break is not an address');
        $this->assertTrue($mail->send('buyer@example.com', "Receipt\nBcc: evil@example.com", '<p>₱112.00</p>'));
        $this->assertCount(1, $sent);
        $this->assertStringNotContainsString("\nBcc:", $sent[0]['headers'], 'no header can be added');
        $this->assertStringContainsString('Content-Type: text/html; charset=UTF-8', $sent[0]['headers']);
        $this->assertSame('<p>₱112.00</p>', base64_decode(str_replace("\r\n", '', $sent[0]['body'])));
        $this->assertSame('Dear Juan, In attachment the receipt for sale INV7 (POS 12)', Sales_mail::invoice_text('Dear {CU}, In attachment the receipt for sale {ISEQ} ({CO}){XX}', 'INV7', 12, 'Juan'));
    }

    public function test_the_barcode_png_for_mail(): void
    {
        $png = Code128::png('POS 12');
        $this->assertNotNull($png);
        $this->assertSame("\x89PNG", substr($png, 0, 4));
        [, $width] = Code128::bars('POS 12');
        $this->assertSame($width * 2, getimagesizefromstring($png)[0]);
    }

    public function test_the_email_footer_and_message(): void
    {
        // #79: the paper receipt's divider rows are not in the email; the shop's words are
        $pgt = "========================\nTHIS RECEIPT SERVES AS A SALES INVOICE.\n--------------------------------------\nBULONG NGA BARATO KAG SIGURADO! SALAMAT KAAYO!\n========================";
        $this->assertSame("THIS RECEIPT SERVES AS A SALES INVOICE.\nBULONG NGA BARATO KAG SIGURADO! SALAMAT KAAYO!", Sales_mail::footer_text($pgt));
        $this->assertSame("Katuwang Sa'yong Kalusugan", Sales_mail::footer_text("Katuwang Sa'yong Kalusugan"));
        $this->assertSame('', Sales_mail::footer_text('-'));
        // the default message (it speaks of an attachment) is replaced; the shop's own is kept
        $this->assertTrue(Sales_mail::is_default_message('Dear {CU}, In attachment the receipt for sale {ISEQ}'));
        $this->assertTrue(Sales_mail::is_default_message(''));
        $this->assertFalse(Sales_mail::is_default_message('Salamat po, {CU}! Narito ang invoice.'));
    }

    public function test_the_email_preview_sends_nothing(): void
    {
        // #79: Preview email beside Send, on the receipt and on the invoice / quote / work order, in a new tab
        $root = dirname(__DIR__);
        $receipt = (string) file_get_contents($root . '/modules/sales/views/receipt.php');
        $document = (string) file_get_contents($root . '/modules/sales/views/document.php');
        $this->assertStringContainsString("rpos_url('sales/email_preview/' . (int) \$r['sale_id'] . '/receipt')", $receipt);
        $this->assertStringContainsString("rpos_url('sales/email_preview/' . (int) \$r['sale_id'] . '/' . \$send_type)", $document);
        foreach ([$receipt, $document] as $view) {
            $this->assertMatchesRegularExpression('#id="show_email_button".*?<\?php endif; \?>\s*<\?php /\*[^*]*\*/ \?>\s*<a href=[^\n]*target="_blank" rel="noopener"[^\n]*id="show_email_preview"#s', $view, 'right after Send');
        }
        // the same email as Send makes, and no mail program is touched
        $sales = (string) file_get_contents($root . '/modules/sales/Sales.php');
        preg_match('#public function email_preview\(\): void\s*\{(.*?)\n    \}#s', $sales, $m);
        $this->assertNotEmpty($m);
        $this->assertStringContainsString('$this->compose_mail(', $m[1]);
        $this->assertStringNotContainsString('Sales_mail', $m[1]);
        $this->assertStringNotContainsString('->send(', $m[1]);
        $this->assertStringContainsString("header('Cache-Control: no-store')", $m[1]);
        preg_match('#private function send_mail\(string \$type\): void\s*\{(.*?)\n    \}#s', $sales, $m);
        $this->assertStringContainsString('$this->compose_mail($type)', $m[1]);
    }
}

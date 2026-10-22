<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/customers/lib/Customer_store.php on a real SQLite shop file (tests/PeopleShopTest.php's): saving a customer
 * and its person together, never touching a person who is not a customer, the soft and the privacy delete, the list's
 * Total Spent and the Stats tab (Customer::get_stats) as MySQL computed them.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_rules.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_store.php';

final class CustomersStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Customer_store $store;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('customers_store');
        $this->store = new Customer_store($this->db);
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    private function person(string $first, string $last, string $email = ''): array
    {
        return People_rules::parse(['first_name' => $first, 'last_name' => $last, 'email' => $email], false)['person'];
    }

    private function customer(array $over = []): array
    {
        return $over + ['consent' => 1, 'account_number' => null, 'tax_id' => '', 'company_name' => null, 'discount' => 0, 'discount_type' => 0, 'discount_code' => '', 'taxable' => 1, 'date' => '2026-10-22 09:00:00', 'employee_id' => 3];
    }

    public function testAddsACustomerWithItsPerson(): void
    {
        $id = $this->store->save(null, $this->person('juan', 'dela cruz', 'juan@example.com'), $this->customer(['discount' => 2000, 'discount_code' => 'PWD', 'account_number' => 'ACC-9']));
        $row = $this->store->customer($id);
        $this->assertSame(['Juan', 'Dela Cruz', 'juan@example.com', 2000, 'PWD', 'ACC-9', 0, 3], [$row['first_name'], $row['last_name'], $row['email'], $row['discount'], $row['discount_code'], $row['account_number'], $row['deleted'], $row['employee_id']]);
        $this->assertTrue($this->store->email_taken('juan@example.com', null));
        $this->assertFalse($this->store->email_taken('juan@example.com', $id));
        $this->assertTrue($this->store->account_taken('ACC-9', null));
        $this->assertFalse($this->store->email_taken('', null));
    }

    public function testUpdatesOnlyTheCustomersColumnsItIsGiven(): void
    {
        $this->db->update('customers', ['points' => 40, 'package_id' => 2, 'sales_tax_code_id' => 1], 'person_id = 7', []);
        $this->store->save(7, $this->person('Rosemarie', 'Saba'), $this->customer(['discount' => 2000, 'discount_code' => 'SC', 'date' => '2025-01-28 15:20:40', 'employee_id' => 1]));
        $row = $this->store->customer(7);
        $this->assertSame([40, 2, 1, 0, '2025-01-28 15:20:40'], [$row['points'], $row['package_id'], $row['sales_tax_code_id'], $row['discount_type'], $row['date']]);
    }

    public function testAnIdThatIsNotACustomerAddsANewOneAndLeavesThatPersonAlone(): void
    {
        $before = $this->db->row('SELECT * FROM {people} WHERE person_id = 1');
        $id = $this->store->save(1, $this->person('Mallory', 'Evil'), $this->customer());
        $this->assertNotSame(1, $id);
        $this->assertSame($before, $this->db->row('SELECT * FROM {people} WHERE person_id = 1'));
        $this->assertNull($this->store->customer(1));
        $this->assertSame('Mallory', $this->store->customer($id)['first_name']);
    }

    public function testAFailedSaveLeavesNothing(): void
    {
        $people = (int) $this->db->value('SELECT COUNT(*) FROM {people}');
        try {
            // the account number is a unique key: the customer row fails, so the person is not kept either
            $this->store->save(null, $this->person('Dup', 'Account'), $this->customer(['account_number' => 'ACC-7']));
            $this->fail('the unique key should refuse it');
        } catch (PDOException $e) {
            $this->assertSame($people, (int) $this->db->value('SELECT COUNT(*) FROM {people}'));
        }
    }

    public function testDeleteIsSoft(): void
    {
        $done = $this->store->delete([7, 8, 99], false);
        $this->assertSame([['person_id' => 7, 'email' => ''], ['person_id' => 8, 'email' => 'sc@example.com']], $done);
        $this->assertSame([1, 1], array_map('intval', array_column($this->db->select('SELECT deleted FROM {customers} ORDER BY person_id'), 'deleted')));
        $this->assertSame('Reference', $this->db->value('SELECT last_name FROM {people} WHERE person_id = 8'));
        // a deleted customer's email is free again
        $this->assertFalse($this->store->email_taken('sc@example.com', null));
    }

    public function testDeleteWithPrivacyWipesThePerson(): void
    {
        $this->store->delete([8], true);
        $person = $this->db->row('SELECT * FROM {people} WHERE person_id = 8');
        $customer = $this->db->row('SELECT * FROM {customers} WHERE person_id = 8');
        $this->assertSame(['8', '8', '', null], [$person['first_name'], $person['last_name'], $person['email'], $person['gender']]);
        $this->assertSame([0, null, 1, 0], [$customer['consent'], $customer['account_number'], $customer['deleted'], $customer['discount']]);
    }

    /** Sales for customer 7: completed with 2 payments, completed with 1, suspended, completed without lines */
    private function sales(): void
    {
        $sale = function (int $status, array $lines, array $payments): void {
            $id = $this->db->insert('sales', ['sale_time' => '2026-10-21 10:00:00', 'customer_id' => 7, 'employee_id' => 1, 'sale_status' => $status]);
            foreach ($lines as $n => [$quantity, $discount]) {
                $this->db->insert('sales_items', ['sale_id' => $id, 'item_id' => 1, 'line' => $n + 1, 'quantity_purchased' => $quantity, 'item_cost_price' => 100, 'item_unit_price' => 2700, 'discount' => $discount, 'discount_type' => 0, 'item_location' => 1]);
            }
            foreach ($payments as [$amount, $refund]) {
                $this->db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => 'Cash', 'payment_amount' => $amount, 'cash_refund' => $refund, 'payment_time' => '2026-10-21 10:00:00']);
            }
        };
        $this->db->insert('items', ['item_id' => 1, 'name' => 'Biogesic', 'category' => 'MEDS', 'description' => '', 'cost_price' => 100, 'unit_price' => 2700, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0]);
        $sale(0, [[10000, 2000], [5000, 0]], [[3000, 300], [2000, 0]]); // lines avg discount 10.00, qty 15
        $sale(0, [[2000, 1000]], [[1000, 0]]);                           // avg 10.00, qty 2
        $sale(1, [[9000, 0]], [[9999, 0]]);                               // suspended: left out
        $sale(0, [], [[7777, 0]]);                                        // no lines: left out
    }

    public function testTotalSpentAndStatsAsMysqlComputedThem(): void
    {
        $this->sales();
        // 27.00 + 20.00 + 10.00
        $this->assertSame([7 => 5700], $this->store->totals([7, 8, 0]));
        $stats = $this->store->stats(7, 2, 0);
        $this->assertSame(5700, $stats['total']);
        $this->assertSame(1000, $stats['min']);
        $this->assertSame(2700, $stats['max']);
        $this->assertSame(19000000, $stats['average_micro']); // 57.00 / 3 = 19.000000
        $this->assertSame('10.00', $stats['avg_discount']);
        // the first sale's 15 counts once per payment row (2), as the MySQL join did: 15 + 15 + 2
        $this->assertSame('32', $stats['quantity']);
        $this->assertSame('32.000', $this->store->stats(7, 2, 3)['quantity']);
        $this->assertNull($this->store->stats(8, 2, 0));
    }

    public function testAveragesRoundAsMysql(): void
    {
        // AVG of 10.00, 10.00, 10.01 = 10.003333 (6 decimals, half up); avg discount of 1.00 and 0.01 over 2 lines: 0.505000 -> 0.51
        $rows = [
            ['amount' => 1000, 'discount_sum' => 101, 'line_count' => 2, 'quantity' => 1000],
            ['amount' => 1000, 'discount_sum' => 101, 'line_count' => 2, 'quantity' => 1500],
            ['amount' => 1001, 'discount_sum' => 101, 'line_count' => 2, 'quantity' => 500],
        ];
        $stats = Customer_store::summarize($rows, 2, 0);
        $this->assertSame(10003333, $stats['average_micro']);
        $this->assertSame('0.51', $stats['avg_discount']);
        $this->assertSame('3', $stats['quantity']);
        $this->assertNull(Customer_store::summarize([], 2, 0));
    }

    public function testImportWritesInBatches(): void
    {
        $rows = [];
        for ($i = 0; $i < 450; $i++) {
            $rows[] = ['person' => $this->person('Bulk', 'Customer ' . $i), 'customer' => $this->customer(['account_number' => 'B-' . $i])];
        }
        $this->assertSame(450, $this->store->import($rows));
        $this->assertSame(452, (int) $this->db->value('SELECT COUNT(*) FROM {customers}'));
        $this->assertSame([], $this->db->select('PRAGMA foreign_key_check'));
    }
}

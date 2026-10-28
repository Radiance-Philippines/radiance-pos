<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The cash count per branch (#165; found seeding the demo, #164; owner's dialog 2026-10-29: "One count per branch"):
 * in a shop with two branches each branch's drawer has its own shifts, numbered on their own, open at the same time;
 * a drawer expects only its branch's cash sales and the cash expenses its own cashier recorded; a count from before
 * (no branch) still blocks every branch as it did; a one-branch shop is exactly as before.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';

final class CashBranchesTest extends TestCase
{
    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office', 'rpos_cashups'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('cashbranches');
        rpos_test_live_tables($this->db);
        // two more cashiers (person 1 is the shop's own)
        foreach ([2 => 'Ana', 3 => 'Rose'] as $id => $name) {
            $this->db->insert('people', ['person_id' => $id, 'first_name' => $name, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $this->db->insert('employees', ['username' => strtolower($name), 'password' => 'x', 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2]);
        }
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function second_branch(): int
    {
        return $this->db->insert('stock_locations', ['location_name' => 'Branch 2', 'deleted' => 0]);
    }

    /** A completed sale at $location with one line, paid as given */
    private function sale(string $time, int $location, int $person, array $payments): void
    {
        $this->db->transaction(function (Db $db) use ($time, $location, $person, $payments): void {
            $id = $db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => $person, 'comment' => '', 'sale_status' => 0, 'sale_type' => 0]);
            $item = (int) $db->value('SELECT MIN(item_id) FROM {items}');
            $db->insert('sales_items', ['sale_id' => $id, 'item_id' => $item, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 1000,
                'item_cost_price' => 0, 'item_unit_price' => 0, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'print_option' => 0]);
            foreach ($payments as [$type, $amount]) {
                $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => $person, 'payment_time' => $time]);
            }
        });
    }

    private function expense(string $time, int $person, int $amount, string $type = 'Cash'): void
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM {expense_categories}') === 0) {
            $this->db->insert('expense_categories', ['category_name' => 'Supplies', 'category_description' => '', 'deleted' => 0]);
        }
        $this->db->insert('expenses', ['date' => $time, 'amount' => $amount, 'payment_type' => $type, 'expense_category_id' => 1, 'description' => '', 'employee_id' => $person, 'deleted' => 0]);
    }

    public function test_each_branch_opens_its_own_shift_and_expects_only_its_own_cash(): void
    {
        $two = $this->second_branch();
        $store = new Cashup_store($this->db);
        $this->assertTrue($store->per_branch());
        $a = $store->open_for(1, 100000, '2026-10-29 08:00:00', 1);
        $b = $store->open_for(2, 50000, '2026-10-29 08:05:00', $two);
        $this->assertNotSame($a, $b, 'the second branch opens its own drawer while the first is open');
        $this->assertSame($a, $store->open_for(1, 1, '2026-10-29 08:10:00', 1), 'one open at a time at a branch');
        $this->assertSame([$a, $b], [(int) $store->open_count(null, 1)['cashup_id'], (int) $store->open_count(null, $two)['cashup_id']]);
        $this->assertSame([1, 1], [$store->shift_number($store->cashup($a)), $store->shift_number($store->cashup($b))], 'each branch has its own Shift 1');

        $this->sale('2026-10-29 09:00:00', 1, 1, [['Cash', 30000]]);
        $this->sale('2026-10-29 09:30:00', $two, 2, [['Cash', 12000], ['GCash', 5000]]);
        $this->expense('2026-10-29 10:00:00', 2, 1500);           // Branch 2's cashier paid from their drawer
        $this->expense('2026-10-29 10:30:00', 3, 99900);          // someone else's: no drawer
        $at = '2026-10-29 12:00:00';
        $this->assertSame([130000, 0], [$store->closing($store->cashup($a), $at, false)['closed_amount_cash'], $store->closing($store->cashup($a), $at, false)['cash_expenses']]);
        $this->assertSame([60500, 1500], [$store->closing($store->cashup($b), $at, false)['closed_amount_cash'], $store->closing($store->cashup($b), $at, false)['cash_expenses']]);
        $this->assertSame(['GCash' => 5000], $store->reconcile($store->cashup($b), $at, false, null)['other']);

        $this->assertTrue($store->close_shift($a, 1, 130000, [], '', $at, false)['ok']);
        $next = $store->open_for(1, 100000, '2026-10-29 12:05:00', 1);
        $this->assertSame(2, $store->shift_number($store->cashup($next)), "Shift 2 at the first branch; the other branch's shift does not count");
        $this->assertSame([[1, $b]], array_map(static fn (array $r): array => [$r['shift'], (int) $r['cashup_id']], $store->day_shifts('2026-10-29', $two)));
    }

    public function test_a_count_from_before_belongs_to_every_branch_and_one_branch_is_as_before(): void
    {
        $store = new Cashup_store($this->db);
        $this->assertFalse($store->per_branch());
        $one = $store->open_for(1, 100000, '2026-10-29 08:00:00', 1);
        $this->sale('2026-10-29 09:00:00', 1, 1, [['Cash', 30000]]);
        $this->expense('2026-10-29 10:00:00', 3, 1000);           // one branch: every cash expense leaves the drawer, as before
        $this->assertSame(129000, $store->closing($store->cashup($one), '2026-10-29 12:00:00', false)['closed_amount_cash']);
        $store->close_shift($one, 1, 129000, [], '', '2026-10-29 12:00:00', false);

        // a count opened before the branch was kept (location 0) blocks a second branch's opening, as it always did
        $two = $this->second_branch();
        $store = new Cashup_store($this->db);
        $old = $store->open_for(1, 0, '2026-10-29 13:00:00');
        $this->assertSame($old, $store->open_for(2, 50000, '2026-10-29 13:05:00', $two));
        $this->assertSame(0, $store->branch($store->cashup($old)));
    }
}

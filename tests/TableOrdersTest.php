<?php
use PHPUnit\Framework\TestCase;
use Radiance\Features;
use Radiance\Pos\Register;
use Radiance\Pos\SqliteStore;

/*
 * A table's order (#392, tables and kitchen T5; migration 0075, docs/KITCHEN.md 3.3 and section 6 "M2") on a real shop file, through
 * the money engine (Register + SaveRows + SqliteStore), as the controller drives it:
 *   - an order is a HELD sale at a table (sales.dinner_table_id and one rpos_table_orders row, one transaction); saving it
 *     again keeps one order and one sale, and the server who opened it stays its server;
 *   - one active order per table: a second open of a busy table resumes that order (the floor shares it), refused while the
 *     cart holds another sale; a free table opened by two people takes one order only, the second save is refused and saves nothing;
 *   - nothing a held sale never had (payment, tax, stock, the BIR machine's number) is written until Complete; Complete
 *     closes the order and frees the table; Cancel ends it;
 *   - with the tables switch off nothing changes: no table opens, a plain hold writes no table and touches no order row.
 * The grant (tables_serve) and the addresses over HTTP: tests/TableOrdersHttpTest.php.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_page.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_device.php';

final class TableOrdersTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        Features::given(null);
        [$this->db, $this->file] = rpos_catalogue_test_shop('table_orders');
        rpos_test_live_tables($this->db);
        $this->store = new SqliteStore($this->db);
        $this->db->transaction(function (Db $db): void {
            $db->insert('people', ['person_id' => 2, 'first_name' => 'Ben', 'last_name' => 'Waiter', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => 'ben', 'password' => 'x', 'person_id' => 2, 'deleted' => 0, 'hash_version' => 2]);
            $db->insert('dinner_tables', ['dinner_table_id' => 1, 'name' => 'T1', 'status' => 0, 'deleted' => 0]);
            $db->insert('dinner_tables', ['dinner_table_id' => 2, 'name' => 'T2', 'status' => 0, 'deleted' => 0]);
            $db->insert('dinner_tables', ['dinner_table_id' => 3, 'name' => 'Old', 'status' => 0, 'deleted' => 1]);
        });
        $this->tables(true);
    }

    protected function tearDown(): void
    {
        Features::given(null);
        \Radiance\AppConfig::set_all([]);
        rpos_catalogue_test_remove($this->file);
    }

    /** The shop's own Table switch (Settings > Table) */
    private function tables(bool $on): void
    {
        $this->db->exec("INSERT OR REPLACE INTO {app_config} (`key`, `value`) VALUES ('dinner_table_enable', :v)", ['v' => $on ? '1' : '0']);
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }
        \Radiance\AppConfig::set_all($config);
    }

    private function register(int $person = 1, string $time = '2026-11-18 10:00:00'): Register
    {
        return new Register($this->store, $person, new DateTimeImmutable($time));
    }

    /** What the register's page shows: the item names on its cart */
    private function cart(Register $register): array
    {
        return array_values(array_map(static fn (array $l): string => (string) $l['name'], $register->index()['lines']));
    }

    /** A call that writes, in the store's transaction as the controller runs it */
    private function write(callable $work): mixed
    {
        return $this->store->transaction($work);
    }

    private function orders(string $where = '1'): array
    {
        return $this->db->select("SELECT * FROM {rpos_table_orders} WHERE $where ORDER BY order_id");
    }

    private function sale_count(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM {sales}');
    }

    public function test_saving_twice_keeps_one_order_and_its_server(): void
    {
        $a = $this->register(1);
        $this->assertArrayNotHasKey('error', $a->open_table(1), 'a free table opens');
        $a->add('1');
        $page = $this->write(fn () => $a->suspend());
        $this->assertArrayHasKey('success', $page);
        $this->assertSame(1, $this->sale_count());
        $order = $this->orders()[0];
        $this->assertSame([1, 1, 1, 1, 'table', 'open'], [(int) $order['sale_id'], (int) $order['dinner_table_id'], (int) $order['bill_no'], (int) $order['opened_by'], $order['channel'], $order['state']]);
        $sale = $this->db->row('SELECT * FROM {sales} WHERE sale_id = 1');
        $this->assertSame([1, 1, 1], [(int) $sale['dinner_table_id'], (int) $sale['sale_status'], (int) $sale['employee_id']], 'a held sale at table T1, opened by the cashier');

        // add to it later: the same order comes back, one more line, saved again: still one order, one sale
        $again = $this->register(1);
        $again->open_table(1);
        $this->assertSame(['Biogesic'], $this->cart($again));
        $again->add('2');
        $this->write(fn () => $again->suspend());
        $this->assertSame(1, $this->sale_count());
        $this->assertCount(1, $this->orders());
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {sales_items} WHERE sale_id = 1'));

        // another server adds to it: still the one order and its first server
        $ben = $this->register(2);
        $ben->open_table(1);
        $ben->add('4');
        $this->write(fn () => $ben->suspend());
        $this->assertSame(1, $this->sale_count());
        $this->assertCount(1, $this->orders());
        $this->assertSame([1, 3], [(int) $this->db->value('SELECT employee_id FROM {sales} WHERE sale_id = 1'), (int) $this->db->value('SELECT COUNT(*) FROM {sales_items} WHERE sale_id = 1')]);
        $this->assertSame(1, (int) $this->orders()[0]['opened_by']);
    }

    public function test_a_second_open_of_a_busy_table_resumes_the_one_order(): void
    {
        $a = $this->register(1);
        $a->open_table(1);
        $a->add('1');
        $this->write(fn () => $a->suspend());

        // an empty register opens the busy table: the order, not a second one
        $ben = $this->register(2);
        $page = $ben->open_table(1);
        $this->assertArrayNotHasKey('error', $page);
        $this->assertSame(['Biogesic'], $this->cart($ben));
        $this->assertSame(1, $ben->sale_id);
        $this->assertSame(1, $ben->table_id);
        $this->assertCount(1, $this->orders());

        // a register with another sale on it is refused, and keeps what it had
        $busy = $this->register(2);
        $busy->add('2');
        $page = $busy->open_table(1);
        $this->assertSame('rpos_sales_table_cart_busy', $page['error']['key']);
        $this->assertSame(['Neozep'], $this->cart($busy));
        $this->assertNull($busy->table_id);
        $this->assertSame(-1, $busy->sale_id);

        // a table that is not one of the shop's, or was archived
        foreach ([99, 3] as $id) {
            $this->assertSame('rpos_sales_table_unknown', $this->register(1)->open_table($id)['error']['key'], (string) $id);
        }
    }

    public function test_two_people_opening_a_free_table_make_one_order_the_second_save_is_refused(): void
    {
        $x = $this->register(1);
        $y = $this->register(2);
        $x->open_table(2);
        $y->open_table(2);
        $x->add('1');
        $y->add('2');
        $this->write(fn () => $y->suspend());
        $this->assertCount(1, $this->orders());
        $before = $this->sale_count();

        $page = $this->write(fn () => $x->suspend());
        $this->assertSame('rpos_sales_table_busy', $page['error']['key']);
        $this->assertSame(['T2'], $page['error']['args']);
        $this->assertSame($before, $this->sale_count(), 'nothing saved');
        $this->assertCount(1, $this->orders());
        $this->assertSame(['Biogesic'], $this->cart($x), 'her cart stays');
        $this->assertSame(2, $x->table_id);

        // the index says the same if a caller skips the check
        $this->expectException(\Radiance\Pos\StoreError::class);
        $this->store->save_table_order(999, 2, 1, '2026-11-18 10:00:00');
    }

    public function test_nothing_but_a_held_sale_is_written_until_complete_and_the_receipt_number_comes_then(): void
    {
        $machine = (new Bir_machines($this->db))->save(null, ['name' => 'Counter 1', 'location_id' => 1, 'min' => 'MIN-001', 'serial_no' => 'SN-1', 'ptu_no' => 'PTU-1', 'ptu_date' => '2026-01-15'], '2026-06-30 08:00:00');
        $a = $this->register(1);
        $a->machine = new Bir_counter($this->db, $machine);
        $a->open_table(1);
        $a->add('1');
        $this->write(fn () => $a->suspend());

        $stock = (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1');
        $this->assertSame([0, 0, 0, 0], [
            (int) $this->db->value('SELECT COUNT(*) FROM {rpos_machine_sales}'), (int) $this->db->value('SELECT COUNT(*) FROM {sales_payments}'),
            (int) $this->db->value('SELECT COUNT(*) FROM {sales_taxes}'), (int) $this->db->value('SELECT COUNT(*) FROM {inventory}'),
        ], 'a held order has no BIR number, payment, tax or stock movement');
        $this->assertNull($this->db->value('SELECT invoice_number FROM {sales} WHERE sale_id = 1'));
        $this->assertSame(0, (int) (new Bir_machines($this->db))->get($machine)['last_invoice']);

        // at the Register: resumed, paid, completed
        $r = $this->register(2);
        $r->machine = new Bir_counter($this->db, $machine);
        $r->open_table(1);
        $total = $r->index()['total'];
        $r->add_payment('Cash', $total->text());
        $done = $this->write(fn () => $r->complete());
        $this->assertNotNull($done);
        $this->assertSame(1, (int) $done['sale_id_num']);
        $this->assertSame(0, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = 1'), 'completed');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_machine_sales}'), 'the machine numbers it now');
        $this->assertSame(1, (int) (new Bir_machines($this->db))->get($machine)['last_invoice']);
        $this->assertSame($stock - 1000, (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1'));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {sales_payments}'));
        $this->assertSame(['closed'], array_column($this->orders(), 'state'));
        $this->assertNull($this->store->active_table_order(1), 'the table is free');
        $this->assertSame(1, (int) $this->db->value('SELECT dinner_table_id FROM {sales} WHERE sale_id = 1'), 'the sale keeps its table');
        $this->assertNull($r->table_id, 'and the register starts clean');

        // the table can take a new order
        $next = $this->register(1);
        $next->open_table(1);
        $next->add('2');
        $this->write(fn () => $next->suspend());
        $this->assertSame(['closed', 'open'], array_column($this->orders(), 'state'));
    }

    public function test_cancel_ends_the_order(): void
    {
        $a = $this->register(1);
        $a->open_table(1);
        $a->add('1');
        $this->write(fn () => $a->suspend());
        $b = $this->register(2);
        $b->open_table(1);
        $this->write(fn () => $b->cancel());
        $this->assertSame(['canceled'], array_column($this->orders(), 'state'));
        $this->assertSame(2, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = 1'));
        $this->assertNull($this->store->active_table_order(1));
        $this->assertArrayNotHasKey('error', $this->register(1)->open_table(1), 'free again');
    }

    public function test_the_register_state_keeps_the_table_between_requests(): void
    {
        $a = $this->register(1);
        $a->open_table(2);
        $a->add('1');
        $saved = \Radiance\Pos\RegisterState::save($a);
        $b = $this->register(1);
        $this->assertTrue(\Radiance\Pos\RegisterState::load($b, $saved));
        $this->assertSame(2, $b->table_id);
        // a state saved before tables existed has none
        $old = unserialize($saved);
        unset($old['table_id']);
        $c = $this->register(1);
        $this->assertTrue(\Radiance\Pos\RegisterState::load($c, serialize($old)));
        $this->assertNull($c->table_id);
    }

    public function test_with_tables_off_nothing_changes(): void
    {
        $this->tables(false);
        $a = $this->register(1);
        $page = $a->open_table(1);
        $this->assertSame('rpos_sales_table_off', $page['error']['key']);
        $this->assertNull($a->table_id);

        // a plain hold: no table, no order row, as before
        $a->add('1');
        $this->write(fn () => $a->suspend());
        $this->assertNull($this->db->value('SELECT dinner_table_id FROM {sales} WHERE sale_id = 1'));
        $this->assertSame([], $this->orders());

        // the admin has the feature off while the shop's own switch is on: the same
        $this->tables(true);
        Features::given(['tables']);
        $b = $this->register(1);
        $this->assertSame('rpos_sales_table_off', $b->open_table(2)['error']['key']);

        // a held sale that has a stray table id (an old file) comes back at no table when tables are off
        $this->db->exec('UPDATE {sales} SET dinner_table_id = 1 WHERE sale_id = 1');
        $c = $this->register(1);
        $c->unsuspend(1);
        $this->assertNull($c->table_id);
        $this->write(fn () => $c->suspend());
        $this->assertSame(1, (int) $this->db->value('SELECT dinner_table_id FROM {sales} WHERE sale_id = 1'), 'its stored table is kept as it was');
        $this->assertSame([], $this->orders(), 'and no order is made');
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;
use Radiance\Pos\SqliteStore;

/*
 * Orders to suppliers (modules/orders, #77) on a real SQLite shop file (migrations 0001 and 0007, the tests' ospos_
 * prefix): the Receivings screen's Order mode saves an order and nothing else (no stock, cost, SRP, inventory row,
 * receiving or notice); receiving it (the screen filled with what is still to come, then Finish as always) notes what
 * came on its lines and moves its status open / sent -> partly received -> received; deleting that receiving takes it
 * back; cancel and change only while they may; who may open the orders (the Receivings grant, not linked mode). The
 * other orders tests (OrdersSuggestTest, OrdersMailTest) build their shop with rpos_orders_test_shop() from here.
 */
require_once __DIR__ . '/../modules/receivings/Receivings_rules.php';
require_once __DIR__ . '/../modules/receivings/Receivings_state.php';
require_once __DIR__ . '/../modules/receivings/Receivings_store.php';
require_once __DIR__ . '/../modules/orders/lib/Order_rules.php';
require_once __DIR__ . '/../modules/orders/lib/Order_store.php';
require_once __DIR__ . '/../modules/table/Table_query.php';

if (!function_exists('rpos_orders_test_shop')) {
    /**
     * Two locations; the manager (1: Receivings at both, may see and type costs), a clerk (2: Receivings at the stock
     * location, no costs), a cashier (5: Sales only); suppliers UNILAB (3, with an email) and MERCURY (4, without);
     * BIOGESIC (cost 5.00, packs of 10, UNILAB, 3 in stock), ADVIL (cost 8.75, by the piece, UNILAB), NEOZEP (cost
     * 2.50, no supplier); the shop's settings
     * @return array{0: Db, 1: string}
     */
    function rpos_orders_test_shop(string $group): array
    {
        date_default_timezone_set('Asia/Manila');
        $file = sys_get_temp_dir() . '/rpos-orders-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($group, ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        rpos_test_live_tables($db);
        $person = static fn (string $first, string $email = ''): array => ['first_name' => $first, 'last_name' => 'Test', 'phone_number' => '', 'email' => $email, 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([['Manager', ''], ['Clerk', ''], ['Juan', 'orders@unilab.test'], ['Maria', ''], ['Cashier', '']] as [$first, $email]) {
            $db->insert('people', $person($first, $email));
        }
        $db->insert('employees', ['username' => 'manager', 'password' => 'x', 'person_id' => 1]);
        $db->insert('employees', ['username' => 'clerk', 'password' => 'x', 'person_id' => 2]);
        $db->insert('employees', ['username' => 'cashier', 'password' => 'x', 'person_id' => 5]);
        $db->insert('suppliers', ['person_id' => 3, 'company_name' => 'UNILAB INC', 'agency_name' => '', 'category' => 0]);
        $db->insert('suppliers', ['person_id' => 4, 'company_name' => 'MERCURY', 'agency_name' => '', 'category' => 0]);
        $db->insert('stock_locations', ['location_name' => 'stock', 'deleted' => 0]);
        $db->insert('stock_locations', ['location_name' => 'branch', 'deleted' => 0]);
        foreach (['items', 'sales', 'receivings'] as $sort => $module) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort + 1, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module . '_stock', 'module_id' => $module, 'location_id' => 1]);
            $db->insert('permissions', ['permission_id' => $module . '_branch', 'module_id' => $module, 'location_id' => 2]);
        }
        $db->insert('permissions', ['permission_id' => 'receivings_change_price', 'module_id' => 'receivings']);
        foreach ([[1, 'items'], [1, 'items_stock'], [1, 'items_branch'], [1, 'sales_stock'], [1, 'receivings'], [1, 'receivings_stock'], [1, 'receivings_branch'], [1, 'receivings_change_price'],
                  [2, 'sales'], [2, 'sales_stock'], [2, 'receivings'], [2, 'receivings_stock'], [5, 'sales'], [5, 'sales_stock']] as [$id, $permission]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => $id, 'menu_group' => 'home']);
        }
        $item = static fn (string $name, int $cost, int $srp, int $pack, ?int $supplier, int $reorder = 0): array => ['name' => $name, 'description' => '', 'category' => 'MEDICINE', 'item_type' => 0,
            'stock_type' => 0, 'supplier_id' => $supplier, 'item_number' => null, 'cost_price' => $cost, 'unit_price' => $srp, 'reorder_level' => $reorder, 'receiving_quantity' => $pack,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each', 'low_sell_item_id' => 0];
        $db->insert('items', $item('BIOGESIC', 500, 700, 10000, 3));
        $db->insert('items', $item('ADVIL', 875, 1100, 1000, 3));
        $db->insert('items', $item('NEOZEP', 250, 400, 1000, null));
        $db->insert('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 3000]);
        $settings = ['currency_symbol' => '₱', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1',
            'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'default_receivings_discount' => '0', 'default_receivings_discount_type' => '0',
            'company' => 'PGT Pharmacy', 'address' => "12 Rizal St\nBacolod", 'phone' => '034 123 4567', 'email' => 'shop@pgt.test', 'company_logo' => ''];
        foreach ($settings as $key => $value) {
            $db->insert('app_config', ['key' => $key, 'value' => $value]);
        }
        \Radiance\AppConfig::set_all($settings);

        return [$db, $file];
    }

    function rpos_orders_test_drop(string $file): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($file . $suffix);
        }
    }
}

final class OrdersStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;
    private Order_store $orders;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_orders_test_shop('orders_store');
        $this->store = new SqliteStore($this->db);
        $this->orders = new Order_store($this->db);
    }

    protected function tearDown(): void
    {
        rpos_orders_test_drop($this->file);
    }

    private function engine(int $person = 1): Receiving
    {
        $receiving = new Receiving($this->store, $person, new DateTimeImmutable('2026-10-25 09:00:00'));
        $receiving->index();

        return $receiving;
    }

    /** Everything an order must not touch */
    private function untouched(): array
    {
        return [
            $this->db->select('SELECT item_id, location_id, quantity FROM {item_quantities} ORDER BY item_id, location_id'),
            $this->db->select('SELECT item_id, cost_price, unit_price FROM {items} ORDER BY item_id'),
            (int) $this->db->value('SELECT COUNT(*) FROM {inventory}'),
            (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'),
            (int) $this->db->value('SELECT COUNT(*) FROM {receivings_items}'),
            (int) $this->db->value('SELECT COUNT(*) FROM {notices}'),
        ];
    }

    /** The Receivings screen's Order mode, then Save order (Receivings::save_order): BIOGESIC 2 packs of 10 at 4.80, ADVIL 5 */
    private function order_from_the_screen(): int
    {
        $r = $this->engine();
        $r->change_mode('order');
        $r->select_supplier('3');
        $r->add('1');
        $r->edit_item(1, ['cost' => '4.80', 'srp' => '7.00', 'quantity' => '2', 'receiving_quantity' => '10', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $r->add('2');
        $r->edit_item(2, ['cost' => '8.75', 'srp' => '11.00', 'quantity' => '5', 'receiving_quantity' => '1', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);

        return $this->orders->create(['supplier_id' => $r->supplier_id, 'location_id' => $r->location, 'employee_id' => 1, 'comment' => 'Deliver before Friday'], Order_rules::lines_from_cart($r->cart), '2026-10-25 09:00:00');
    }

    /** Receive mode filled as Receivings::from_order fills it, the quantities as delivered, then Finish as the controller does */
    private function receive(int $order_id, array $delivered, string $now): int
    {
        $r = $this->engine();
        $r->change_mode('receive');
        $order = $this->orders->order($order_id);
        $r->location = (int) $order['location_id'];
        $r->select_supplier((string) $order['supplier_id']);
        foreach ($this->orders->lines($order_id) as $line) {
            [$quantity, $pack] = Order_rules::remaining_cart(max(0, $line['ordered'] - $line['received']), (int) $line['receiving_quantity']);
            if (isset($delivered[$line['item_id']])) {
                [$quantity, $pack] = $delivered[$line['item_id']];
            }
            $this->assertTrue($r->add_item_id($line['item_id'], Num::scaled($quantity, 3), Num::scaled($pack, 3), Num::scaled((int) $line['cost_price'], 2)));
        }
        $data = new Receivings_store($this->db);

        return $this->store->transaction(function () use ($r, $order_id, $data, $now): int {
            $page = $r->complete('Cash', null);
            $id = (int) substr((string) $page['receiving_id'], 5);
            $notices = Receivings_rules::notices($r->saved, $id, 'http://shop/receivings/receipt/' . $id, static fn (Num $n): string => '₱' . $n->round(2)->text(2), $data->location_names());
            $data->after_save($id, $r->saved, $notices, $now);
            $this->assertTrue($this->orders->record_receipt($order_id, $id, $r->saved, $now));

            return $id;
        });
    }

    public function test_order_mode_saves_an_order_and_changes_no_stock_cost_srp_or_notice(): void
    {
        $before = $this->untouched();
        $id = $this->order_from_the_screen();
        $this->assertSame($before, $this->untouched(), 'an order writes only its own tables');
        $order = $this->orders->order($id);
        $this->assertSame(['open', 3, 1, 1, 'Deliver before Friday', 'register', null], [$order['status'], (int) $order['supplier_id'], (int) $order['location_id'], (int) $order['employee_id'], $order['comment'], $order['source'], $order['sent_at']]);
        $this->assertSame('UNILAB INC', $order['company_name']);
        $lines = $this->orders->lines($id);
        $this->assertSame([[1, 1, 2000, 10000, 480, 20000, 0], [2, 2, 5000, 1000, 875, 5000, 0]],
            array_map(static fn (array $l): array => [$l['line'], $l['item_id'], (int) $l['quantity'], (int) $l['receiving_quantity'], (int) $l['cost_price'], $l['ordered'], $l['received']], $lines));
        $this->assertSame(13975, Order_store::total($lines), '2 x 10 x 4.80 + 5 x 8.75 = 139.75 at cost');
        $this->assertSame([1 => 20000, 2 => 5000], $this->orders->on_order(1));
        $this->assertSame([], $this->orders->on_order(2), 'on order where it is to be received');
        $this->assertSame([], $this->orders->on_order(1, $id), 'an order being changed is not on order for itself');
        $this->assertSame('PO ' . $id, Order_rules::number($id));
    }

    public function test_order_mode_adds_a_line_as_receive_does(): void
    {
        $r = $this->engine();
        $r->change_mode('order');
        $r->add('2');
        $this->assertTrue($r->cart[1]['quantity']->eq(1), 'an order line starts at 1, never -1 (return)');
    }

    public function test_receiving_from_the_order_marks_what_came_and_the_status(): void
    {
        $id = $this->order_from_the_screen();
        $this->orders->mark_sent($id, 'orders@unilab.test', 1, '2026-10-25 09:30:00');
        $this->assertSame('sent', $this->orders->order($id)['status']);

        // the first delivery: 1 pack of BIOGESIC (of 2), all 5 ADVIL
        $first = $this->receive($id, [1 => [1000, 10000]], '2026-10-26 10:00:00');
        $order = $this->orders->order($id);
        $this->assertSame(['partial', null], [$order['status'], $order['received_at']]);
        $this->assertSame([10000, 5000], array_column($this->orders->lines($id), 'received'));
        $this->assertSame([1 => 10000], $this->orders->on_order(1), 'what is still to come stays on order');
        $this->assertSame(13000, (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 1 AND location_id = 1'), 'received exactly as any receiving: 3 + 10');
        $this->assertSame(480, (int) $this->db->value('SELECT cost_price FROM {items} WHERE item_id = 1'), 'and the cost received at is the item\'s now, as always');
        $this->assertSame([['receiving_id' => $first, 'receiving_time' => '2026-10-25 09:00:00']], $this->orders->receivings($id));

        // the rest: the screen fills only the pack still to come
        $this->assertSame([1000, 10000], Order_rules::remaining_cart(10000, 10000));
        $second = $this->receive($id, [], '2026-10-27 10:00:00');
        $order = $this->orders->order($id);
        $this->assertSame(['received', '2026-10-27 10:00:00'], [$order['status'], $order['received_at']]);
        $this->assertSame([20000, 5000], array_column($this->orders->lines($id), 'received'));
        $this->assertSame([], $this->orders->on_order(1));
        $this->assertSame(1000, (int) $this->db->value('SELECT quantity_purchased FROM {receivings_items} WHERE receiving_id = :id AND item_id = 1', ['id' => $second]));
        $this->assertFalse(Order_rules::is_live('received'));
        $this->assertFalse($this->orders->record_receipt($id, 99, [], '2026-10-28 10:00:00'), 'a received order takes no more');
    }

    public function test_deleting_the_receiving_takes_it_off_the_order(): void
    {
        $id = $this->order_from_the_screen();
        $receiving = $this->receive($id, [], '2026-10-26 10:00:00');
        $this->assertSame('received', $this->orders->order($id)['status']);
        $this->assertSame(1, (new Receivings_store($this->db))->delete([$receiving], 1, '2026-10-26 11:00:00'));
        $order = $this->orders->order($id);
        $this->assertSame(['open', null], [$order['status'], $order['received_at']], 'never emailed: open again');
        $this->assertSame([0, 0], array_column($this->orders->lines($id), 'received'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_order_received}'));
    }

    public function test_more_than_ordered_is_received_and_counted_on_the_last_line(): void
    {
        $lines = [['line' => 1, 'item_id' => 7, 'ordered' => 10000, 'received' => 4000], ['line' => 2, 'item_id' => 8, 'ordered' => 5000, 'received' => 0], ['line' => 3, 'item_id' => 7, 'ordered' => 2000, 'received' => 0]];
        $this->assertSame([1 => 6000, 3 => 3000], Order_rules::allocate($lines, 7, 9000));
        $this->assertSame([1 => 2000], Order_rules::allocate($lines, 7, 2000));
        $this->assertSame([], Order_rules::allocate($lines, 9, 2000), 'an item the order does not have');
        $this->assertSame([], Order_rules::allocate($lines, 7, -1000), 'a negative line is not a delivery');
        $this->assertSame('received', Order_rules::status_after([['ordered' => 1000, 'received' => 1500]], 'partial', true));
        $this->assertSame('sent', Order_rules::status_after([['ordered' => 1000, 'received' => 0]], 'partial', true));
        $this->assertSame('cancelled', Order_rules::status_after([['ordered' => 1000, 'received' => 1000]], 'cancelled', true));
        $this->assertSame([15000, 1000], Order_rules::remaining_cart(15000, 10000), '15 does not divide into packs of 10: by the piece');
        $this->assertSame(15000, Order_rules::ordered_units(1500, 10000), '1.5 packs of 10');
        $this->assertSame(1050, Order_store::total([['quantity' => 1500, 'receiving_quantity' => 3333, 'cost_price' => 210]]), '1.5 x 3.333 x 2.10 = 10.498950 -> 10.50, exact then rounded half up');
        $this->assertSame(['1,250', '1.5', '0.125', '-3'], [Order_rules::quantity_text(1250000), Order_rules::quantity_text(1500), Order_rules::quantity_text(125), Order_rules::quantity_text(-3000)]);
    }

    public function test_cancel_and_change_only_while_they_may(): void
    {
        $id = $this->order_from_the_screen();
        $this->assertTrue($this->orders->replace($id, ['supplier_id' => 4, 'location_id' => 2, 'comment' => 'x'], [['item_id' => 3, 'quantity' => 4000, 'receiving_quantity' => 1000, 'cost_price' => 250]], '2026-10-25 10:00:00'));
        $this->assertSame([[3, 4000]], array_map(static fn (array $l): array => [$l['item_id'], (int) $l['quantity']], $this->orders->lines($id)));
        $this->assertSame(['4', '2'], [(string) $this->orders->order($id)['supplier_id'], (string) $this->orders->order($id)['location_id']]);
        $this->orders->mark_sent($id, 'a@b.test', 1, '2026-10-25 11:00:00');
        $this->assertFalse($this->orders->replace($id, ['supplier_id' => 3, 'location_id' => 1, 'comment' => ''], [], '2026-10-25 12:00:00'), 'a sent order is not changed');
        $this->assertSame(1, count($this->orders->lines($id)), 'nothing written');
        $this->assertFalse(Order_rules::can_edit('sent'));
        $this->assertTrue($this->orders->cancel($id, 2, '2026-10-25 13:00:00'));
        $order = $this->orders->order($id);
        $this->assertSame(['cancelled', '2026-10-25 13:00:00', 2], [$order['status'], $order['cancelled_at'], (int) $order['cancelled_by']]);
        $this->assertFalse($this->orders->cancel($id, 2, '2026-10-25 14:00:00'), 'once');
        $this->assertSame([], $this->orders->on_order(2), 'a cancelled order is not on order');
    }

    public function test_the_list_filters_by_location_and_status_and_finds_items(): void
    {
        $first = $this->order_from_the_screen();
        $second = $this->orders->create(['supplier_id' => 4, 'location_id' => 2, 'employee_id' => 1, 'comment' => ''], [['item_id' => 3, 'quantity' => 1000, 'receiving_quantity' => 1000, 'cost_price' => 250]], '2026-10-25 10:00:00');
        $this->orders->cancel($second, 1, '2026-10-25 11:00:00');
        $rows = function (array $locations, array $statuses, string $search = ''): array {
            $query = new Table_query(Order_store::list_spec($locations, $statuses));
            $state = $query->state(['search' => $search], 25);
            [$sql, $params] = $query->rows_sql($state);

            return array_map('intval', array_column($this->db->select($sql, $params), 'order_id'));
        };
        $this->assertSame([$second, $first], $rows([1, 2], []), 'newest first');
        $this->assertSame([$first], $rows([1], []), 'only the person\'s locations');
        $this->assertSame([$second], $rows([1, 2], ['cancelled', 'bogus']));
        $this->assertSame([$first], $rows([1, 2], [], 'advil'), 'by an item\'s name');
        $this->assertSame([$second], $rows([1, 2], [], 'PO ' . $second));
        $this->assertSame([$second], $rows([1, 2], [], 'mercury'));
        $query = new Table_query(Order_store::list_spec([1, 2], []));
        [$sql, $params] = $query->rows_sql($query->state(['sort' => 'total', 'order' => 'desc'], 25));
        $this->assertSame([13975000000, 250000000], array_map('intval', array_column($this->db->select($sql, $params), 'total_raw')), 'sorted by the total at cost');
    }

    public function test_only_people_with_receivings_may_open_the_orders_and_never_in_linked_mode(): void
    {
        $this->assertNull(Order_rules::refusal($this->db, 1, false));
        $this->assertNull(Order_rules::refusal($this->db, 2, false), 'the clerk receives too');
        $this->assertSame('error_no_permission_module', Order_rules::refusal($this->db, 5, false), 'the cashier has no Receivings');
        $this->assertSame('error_no_permission_module', Order_rules::refusal($this->db, 0, false), 'nobody signed in');
        $this->assertSame('rpos_radiance_linked_receivings', Order_rules::refusal($this->db, 1, true), 'Radiance Store has them in linked mode');
        $this->assertSame([1 => 'stock'], (new Receivings_store($this->db))->locations(2), 'the clerk sees the stock location\'s orders only');
    }

    public function test_the_receiving_screen_in_progress_is_seen(): void
    {
        $r = $this->engine();
        $this->assertFalse(Receivings_state::has_lines(Receivings_state::save($r)));
        $r->add('1');
        $this->assertTrue(Receivings_state::has_lines(Receivings_state::save($r)));
        $this->assertFalse(Receivings_state::has_lines(null));
        $this->assertFalse(Receivings_state::has_lines('garbage'));
        $this->assertFalse($r->add_item_id(77, Num::int(1), Num::int(1)), 'no such item');
    }
}

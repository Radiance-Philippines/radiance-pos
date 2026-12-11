<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;
use Radiance\Pos\SqliteStore;

/*
 * modules/receivings with the money engine on a real SQLite shop file (migrations/0001_schema.sql, the tests'
 * shop_ prefix): Finish writes the receiving, its lines, the stock and the item prices (core/Pos Receiving), then the
 * attribute links and the notices in the same transaction (Receivings_store); a requisition moves the stock; the
 * reprint shows the saved prices; the Edit dialog's update and delete; who may receive where; the session state.
 */
require_once __DIR__ . '/../modules/receivings/Receivings_rules.php';
require_once __DIR__ . '/../modules/receivings/Receivings_state.php';
require_once __DIR__ . '/../modules/receivings/Receivings_store.php';

final class ReceivingsStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;
    private Receivings_store $data;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-recv-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('receivings_store', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $person = static fn (string $first, string $last = 'Test'): array => ['first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach (['Manager', 'Clerk', 'Unilab', 'Mercury', 'Former'] as $first) {
            $db->insert('people', $person($first));
        }
        $db->insert('employees', ['username' => 'manager', 'password' => 'x', 'person_id' => 1]);
        $db->insert('employees', ['username' => 'clerk', 'password' => 'x', 'person_id' => 2]);
        $db->insert('employees', ['username' => 'former', 'password' => 'x', 'person_id' => 5, 'deleted' => 1]);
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
                  [2, 'sales'], [2, 'sales_stock'], [2, 'receivings'], [2, 'receivings_stock']] as [$id, $permission]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => $id, 'menu_group' => 'home']);
        }
        $item = static fn (string $name, int $cost, int $srp, int $pack): array => ['name' => $name, 'description' => '', 'category' => 'MEDICINE', 'item_type' => 0, 'stock_type' => 0,
            'supplier_id' => 3, 'item_number' => null, 'cost_price' => $cost, 'unit_price' => $srp, 'reorder_level' => 0, 'receiving_quantity' => $pack,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each', 'low_sell_item_id' => 0];
        $db->insert('items', $item('BIOGESIC', 500, 700, 10000));   // cost 5.00, SRP 7.00, packs of 10
        $db->insert('items', $item('ADVIL', 875, 1100, 1000));
        $db->insert('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 3000]);
        $db->insert('attribute_definitions', ['definition_name' => 'Brand', 'definition_type' => 'TEXT', 'definition_flags' => 4, 'deleted' => 0]);
        $db->insert('attribute_values', ['attribute_value' => 'Unilab']);
        $db->insert('attribute_links', ['attribute_id' => 1, 'definition_id' => 1, 'item_id' => 1]);
        foreach (['currency_symbol' => '₱', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1',
                  'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'default_receivings_discount' => '0', 'default_receivings_discount_type' => '0',
                  'receiving_calculate_average_price' => '1'] as $key => $value) {
            $db->insert('app_config', ['key' => $key, 'value' => $value]);
        }
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1']);
        $this->db = $db;
        $this->store = new SqliteStore($db);
        $this->data = new Receivings_store($db);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function engine(int $person = 1): Receiving
    {
        $receiving = new Receiving($this->store, $person, new DateTimeImmutable('2026-10-22 10:00:00'));
        $receiving->index();

        return $receiving;
    }

    /** Finish as the controller does it: the engine's save, then the links and notices, in one transaction */
    private function finish(Receiving $receiving, bool $requisition = false, ?string $payment = 'Cash'): array
    {
        return $this->store->transaction(function () use ($receiving, $requisition, $payment): array {
            $page = $requisition ? $receiving->requisition_complete() : $receiving->complete($payment, null);
            $id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
            if (($page['view'] ?? '') === 'receivings/receipt' && $id > 0) {
                $notices = Receivings_rules::notices($receiving->saved, $id, 'http://shop/receivings/receipt/' . $id, static fn (Num $n): string => '₱' . $n->round(2)->text(2), $this->data->location_names());
                $this->data->after_save($id, $receiving->saved, $notices, '2026-10-22 10:00:00');
            }

            return $page;
        });
    }

    private function quantities(int $item_id): array
    {
        return array_map('intval', array_column($this->db->select('SELECT location_id, quantity FROM {item_quantities} WHERE item_id = :id ORDER BY location_id', ['id' => $item_id]), 'quantity', 'location_id'));
    }

    /** Aikido (Improper Input Validation): a cost or SRP below zero was written onto the item when the receiving saved */
    public function test_a_line_takes_no_negative_cost_srp_or_discount_nor_an_empty_pack(): void
    {
        $r = $this->engine();
        $r->select_supplier('3');
        $r->add('1');
        $line = ['cost' => '5.00', 'srp' => '8.00', 'quantity' => '2', 'receiving_quantity' => '10', 'description' => '', 'serialnumber' => '', 'exp_date' => ''];
        foreach ([['cost' => '-5.00'], ['srp' => '-0.01'], ['receiving_quantity' => '0'], ['discount' => '-1']] as $bad) {
            $page = $r->edit_item(1, $bad + $line);
            $this->assertSame('receivings_error_editing_item', $page['error']['key'] ?? null, json_encode($bad));
        }
        $page = $r->edit_item(1, $line);
        $this->assertArrayNotHasKey('error', $page);
        $this->assertSame('₱160.00', $page['display']['total'], 'the line as last typed right: 2 x 10 x 8');
    }

    public function test_finish_saves_the_lines_the_stock_the_new_srp_the_links_and_the_notices(): void
    {
        $r = $this->engine();
        $r->select_supplier('3');
        $r->add('1');
        $r->edit_item(1, ['cost' => '5.00', 'srp' => '8.00', 'quantity' => '2', 'receiving_quantity' => '10', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $r->add('2');
        $r->edit_item(2, ['cost' => '9.00', 'srp' => '11.00', 'quantity' => '1', 'receiving_quantity' => '1', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $page = $this->finish($r);
        $this->assertSame('RECV 1', $page['receiving_id']);
        $this->assertSame('₱171.00', $page['display']['total'], 'packs x pack size x SRP: 2 x 10 x 8 + 1 x 11');
        $lines = $this->db->select('SELECT item_id, line, quantity_purchased, receiving_quantity, item_cost_price, item_unit_price, discount, item_location FROM {receivings_items} ORDER BY line');
        $this->assertSame([[1, 1, 2000, 10000, 500, 800, 0, 1], [2, 2, 1000, 1000, 900, 1100, 0, 1]], array_map('array_values', $lines));
        $this->assertSame([1 => 23000], $this->quantities(1), '3 + 2 packs of 10');
        $this->assertSame([[500, 800], [900, 1100]], array_map('array_values', $this->db->select('SELECT cost_price, unit_price FROM {items} ORDER BY item_id')), 'no average cost: the typed cost (C-016)');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_links} WHERE receiving_id = 1 AND item_id = 1'), 'Attribute::copy_attribute_links');
        $notices = $this->db->select('SELECT n.stock_location, n.message, n.acknowledgeable, n.acknowledgement_type, n.author_id, (SELECT group_concat(person_id) FROM {notice_persons} p WHERE p.notice_id = n.notice_id) AS people FROM {notices} n ORDER BY n.notice_id');
        $this->assertSame([1, "1 | <b>BIOGESIC</b> | Updated SRP from ₱7.00 to ₱8.00 | Received quantity [20] on [stock]\n", 1, 'RECEIVING', null, '1,2'], array_values($notices[0]));
        $this->assertSame([-1, "1 | <b>BIOGESIC</b> | Updated SRP from ₱7.00 to ₱8.00\n", 0, 'NONE', null, '1,2'], array_values($notices[1]));
        $this->assertCount(2, $notices, 'ADVIL changed only its cost: in no notice');
        // both with their place (#207): this receiving, which the board's button opens
        $this->assertSame([['receivings/receipt', 1], ['receivings/receipt', 1]], array_map('array_values', $this->db->select('SELECT target_route, target_id FROM {notices} ORDER BY notice_id')));
        $this->assertSame([], $r->cart);
    }

    public function test_a_failed_save_writes_nothing(): void
    {
        $r = $this->engine();
        $r->add('1');
        $r->reference = str_repeat('x', 40);
        $r->cart[1]['srp'] = Num::of('10000000000000'); // beyond DECIMAL(15,2): the file refuses the line
        $page = $this->finish($r);
        $this->assertSame('RECV -1', $page['receiving_id']);
        foreach (['receivings', 'receivings_items', 'notices', 'inventory'] as $table) {
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {' . $table . '}'), $table);
        }
    }

    public function test_a_requisition_moves_the_stock_at_the_same_prices_and_keeps_the_pack(): void
    {
        $r = $this->engine();
        $r->change_mode('requisition');
        $r->destination = 2;
        $r->add('1');
        $r->edit_item(1, ['cost' => '1.00', 'srp' => '1.00', 'quantity' => '3', 'receiving_quantity' => '1', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $r->cart[1]['cost'] = Num::of('5'); // the controller keeps the line's prices in a requisition
        $r->cart[1]['srp'] = Num::of('7');
        $page = $this->finish($r, true);
        $this->assertSame('RECV 1', $page['receiving_id']);
        $this->assertSame([[1, 2, 3000, 1000, 500, 700], [2, 1, -3000, 1000, 500, 700]], array_map('array_values', $this->db->select('SELECT line, item_location, quantity_purchased, receiving_quantity, item_cost_price, item_unit_price FROM {receivings_items} ORDER BY line')),
            'the line became 1 (destination) and 2 (source), as Receivings::requisition_complete numbers them; the x1 pack kept (not the item pack of 10 again)');
        $this->assertSame([1 => 0, 2 => 3000], $this->quantities(1));
        $this->assertSame([500, 700], array_map('intval', array_values($this->db->row('SELECT cost_price, unit_price FROM {items} WHERE item_id = 1'))));
        $this->assertNull($this->db->value('SELECT payment_type FROM {receivings} WHERE receiving_id = 1'));
        $notices = $this->db->select('SELECT n.stock_location, n.message, (SELECT group_concat(person_id) FROM {notice_persons} p WHERE p.notice_id = n.notice_id) AS people FROM {notices} n ORDER BY n.notice_id');
        $this->assertSame([[2, "1 | <b>BIOGESIC</b> | Received quantity [3] on [branch]\n", '1'], [1, "1 | <b>BIOGESIC</b> | Received quantity [-3] on [stock]\n", '1,2']], array_map('array_values', $notices));
        $this->assertSame(0.0, (float) $this->db->value('SELECT SUM(trans_inventory) FROM {inventory}'), 'what leaves one location arrives at the other');
    }

    public function test_a_requisition_to_the_same_location_is_refused_and_keeps_the_cart(): void
    {
        $r = $this->engine();
        $r->change_mode('requisition');
        $r->add('2');
        $page = $this->finish($r, true);
        $this->assertSame('receivings/receiving', $page['view']);
        $this->assertSame(['key' => 'receivings_error_requisition'], $page['error']);
        $this->assertCount(1, $r->cart);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));
    }

    /** Aikido: a return of another location's receipt, or a requisition there, is not finished by someone who does not receive there */
    public function test_finish_moves_no_stock_at_a_location_the_person_does_not_receive_at(): void
    {
        $r = $this->engine();
        $r->location = 2;
        $r->add('1');
        $this->finish($r);
        $clerk = $this->engine(2);
        $clerk->receive_at = [1];
        $clerk->change_mode('return');
        $clerk->add('RECV 1');
        $this->assertSame(2, $clerk->cart[array_key_first($clerk->cart)]['item_location'], 'the receipt\'s own location');
        $page = $this->finish($clerk);
        $this->assertSame(['key' => 'rpos_receivings_line_branch'], $page['error']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));

        $clerk->cart = [];
        $clerk->change_mode('requisition');
        $clerk->location = 1;
        $clerk->destination = 2;
        $clerk->add('1');
        $page = $this->finish($clerk, true);
        $this->assertSame(['key' => 'rpos_receivings_line_branch'], $page['error']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));
    }

    public function test_the_reprint_shows_the_saved_prices_not_the_items_current_ones(): void
    {
        $r = $this->engine();
        $r->add('2');
        $r->edit_item(1, ['cost' => '8.75', 'srp' => '11.00', 'quantity' => '4', 'receiving_quantity' => '1', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $this->finish($r);
        $this->db->exec('UPDATE {items} SET unit_price = 1500 WHERE item_id = 2');
        $cart = $this->engine();
        $cart->add('1');
        $page = $cart->receipt(1);
        $this->assertSame('₱44.00', $page['display']['total'], 'C-022: never reprinted at the current ₱15.00');
        $this->assertSame('RECV 1', $page['receiving_id']);
        $this->assertCount(1, $cart->cart, 'the cart in progress is left alone');
        $this->assertNull($cart->receipt(99));
    }

    public function test_the_default_receivings_discount_is_saved_as_applied(): void
    {
        $this->db->exec("UPDATE {app_config} SET value = '10' WHERE key = 'default_receivings_discount'");
        $r = $this->engine();
        $r->add('2');
        $page = $this->finish($r);
        $this->assertSame('₱9.90', $page['display']['total']);
        $this->assertSame([1000, 0], array_map('intval', array_values($this->db->row('SELECT discount, discount_type FROM {receivings_items}'))), 'DECISIONS Q7: 10%, as the cart applied it (never 0)');
    }

    public function test_delete_puts_back_what_came_in_and_removes_the_receiving(): void
    {
        $r = $this->engine();
        $r->add('1');
        $r->edit_item(1, ['cost' => '5.00', 'srp' => '7.00', 'quantity' => '2', 'receiving_quantity' => '10', 'description' => '', 'serialnumber' => '', 'exp_date' => '']);
        $r->add('2');
        $this->finish($r);
        $this->db->exec('UPDATE {receivings_items} SET receiving_quantity = 0 WHERE item_id = 2'); // a stored row with no pack
        $this->assertSame([1 => 23000], $this->quantities(1));
        $this->assertSame([1 => 1000], $this->quantities(2));
        $this->assertSame(1, $this->data->delete([1, 77], 1, '2026-10-22 11:00:00'));
        $this->assertSame([1 => 3000], $this->quantities(1));
        $this->assertSame([1 => 0], $this->quantities(2), 'no pack: the quantity goes back (never multiplied by 0)');
        $this->assertSame([[1, -20000], [2, -1000]], array_map('array_values', $this->db->select("SELECT trans_items, trans_inventory FROM {inventory} WHERE trans_comment = 'Deleting receiving 1' ORDER BY trans_id")));
        foreach (['receivings', 'receivings_items'] as $table) {
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {' . $table . '}'), $table);
        }
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {attribute_links} WHERE receiving_id IS NOT NULL'), 'the links go with it');
        $this->assertSame([500, 700], array_map('intval', array_values($this->db->row('SELECT cost_price, unit_price FROM {items} WHERE item_id = 1'))), 'prices stay');
    }

    public function test_update_changes_the_receiving_never_the_time_its_stock_came_in_and_logs_the_dates(): void
    {
        $r = $this->engine();
        $r->add('2');
        $this->finish($r);
        $this->assertSame('2026-10-22 10:00:00', $this->data->made_at(1));
        $this->data->update(1, ['receiving_time' => '2026-10-01 08:00:00', 'supplier_id' => 4, 'employee_id' => 2, 'comment' => 'late', 'reference' => 'DR-1']);
        $this->assertSame(['2026-10-01 08:00:00', 4, 2, 'late', 'DR-1'], array_values($this->db->row('SELECT receiving_time, supplier_id, employee_id, comment, reference FROM {receivings}')));
        // #199: the stock keeps the time it came in (a new date backdated it, silently, until 2026-11-01)
        $this->assertSame('2026-10-22 10:00:00', $this->db->value("SELECT trans_date FROM {inventory} WHERE trans_comment = 'RECV 1'"));
        $this->assertSame('2026-10-22 10:00:00', $this->data->made_at(1), 'when it was made, whatever its date says now');
        // the activity log says the dates in so many words, before and after
        $log = $this->db->row("SELECT summary, before_json, after_json FROM {rpos_activity} WHERE action = 'receiving.changed'");
        $this->assertSame('RECV 1 · date 2026-10-22 10:00:00 → 2026-10-01 08:00:00', $log['summary']);
        $this->assertSame('2026-10-22 10:00:00', json_decode($log['before_json'], true)['receiving_time']);
        $this->assertSame('2026-10-01 08:00:00', json_decode($log['after_json'], true)['receiving_time']);
        // a save that leaves the date alone names no date
        $this->data->update(1, ['receiving_time' => '2026-10-01 08:00:00', 'supplier_id' => 4, 'employee_id' => 2, 'comment' => 'late, checked', 'reference' => 'DR-1']);
        $this->assertSame('RECV 1', $this->db->value("SELECT summary FROM {rpos_activity} WHERE action = 'receiving.changed' ORDER BY activity_id DESC LIMIT 1"));
        // a receiving with no stock movement: its own date
        $this->db->insert('receivings', ['receiving_id' => 9, 'receiving_time' => '2026-10-20 07:00:00', 'supplier_id' => null, 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => null]);
        $this->assertSame('2026-10-20 07:00:00', $this->data->made_at(9));
        $this->assertNull($this->data->made_at(77));
    }

    /** Aikido IDOR: a receiving made only at another location is not the person's */
    public function test_a_receiving_belongs_to_whoever_may_receive_at_one_of_its_locations(): void
    {
        $r = $this->engine();
        $r->add('1');
        $this->finish($r);
        $this->db->exec('UPDATE {receivings_items} SET item_location = 2 WHERE receiving_id = 1');
        $this->assertTrue($this->data->at_locations(1, $this->data->locations(1)), 'the manager receives at branch');
        $this->assertFalse($this->data->at_locations(1, $this->data->locations(2)), 'the clerk only at stock');
        $this->db->exec('DELETE FROM {receivings_items} WHERE receiving_id = 1');
        $this->assertTrue($this->data->at_locations(1, $this->data->locations(2)), 'no lines: no location to keep anyone out of');
    }

    public function test_who_may_receive_where_and_who_is_listed(): void
    {
        $this->assertSame([1 => 'stock', 2 => 'branch'], $this->data->locations(1));
        $this->assertSame([1 => 'stock'], $this->data->locations(2));
        $this->assertSame([], $this->data->locations(5));
        $this->assertSame([1, 2], $this->data->people_at(1));
        $this->assertSame([1], $this->data->people_at(2));
        $this->assertSame([1, 2], $this->data->people_at(-1));
        // a grant naming a person gone from people (an old orphan, LR Pharmacy, #56) is left out
        $this->db->pdo()->exec('PRAGMA foreign_keys = OFF');
        $this->db->insert('grants', ['permission_id' => 'items_stock', 'person_id' => 77, 'menu_group' => '--']);
        $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
        $this->assertSame([1, 2], $this->data->people_at(1));
        $this->assertSame([1 => 'Manager Test', 2 => 'Clerk Test'], $this->data->employees(1));
        $this->assertSame([5 => 'Former Test', 1 => 'Manager Test', 2 => 'Clerk Test'], $this->data->employees(5), 'a receiving by someone deleted since keeps its employee');
        $this->assertSame(['values' => 'Unilab', 'dates' => ''], $this->data->attribute_values(1, null, 'm/d/Y'));
    }

    public function test_the_session_state_round_trips_and_refuses_anything_else(): void
    {
        $r = $this->engine();
        $r->add('1');
        $r->supplier_id = 3;
        $r->comment = 'c';
        $r->reference = 'ref';
        $r->location = 2;
        $r->destination = 1;
        $r->change_mode('return');
        $saved = Receivings_state::save($r);
        $back = $this->engine();
        $this->assertTrue(Receivings_state::load($back, $saved));
        $this->assertEquals($r->cart, $back->cart);
        $this->assertSame(['return', 3, 'c', null, 2, 1], [$back->mode, $back->supplier_id, $back->comment, $back->reference, $back->location, $back->destination], 'changing the mode cleared the reference');
        $this->assertFalse(Receivings_state::load($this->engine(), 'garbage'));
        $this->assertFalse(Receivings_state::load($this->engine(), serialize(['v' => 1, 'cart' => [1 => ['line' => 1]], 'mode' => null, 'supplier_id' => -1, 'comment' => '', 'reference' => null, 'location' => 1, 'destination' => 1])));
        $this->assertFalse(Receivings_state::load($this->engine(), str_replace('Radiance\\Pos\\Num', 'Radiance\\Pos\\Nux', $saved)));
    }
}

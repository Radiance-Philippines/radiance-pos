<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\Register;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Voids;

/*
 * The BIR machines (#86; modules/reports/bir/Bir_machines, Bir_device, core/Pos/Voids) on a real shop file: the
 * catalogue test shop (VAT 12% inside the prices) with sales rung through the money engine, as the web register saves
 * them. Checked: a shop without a machine sells, numbers and reads exactly as before; each completed sale on a machine
 * takes the next number and adds its gross to the grand total inside the sale's own transaction (two cashiers at once
 * never share one); suspended sales and quotes take none; an edit or a re-save keeps the number; a return has its own
 * series and names the invoice; every cancel records its void (a numbered one gets a void number; a completed sale's
 * with its reason, #97), and the forms count it on the day it was voided; a sale whose Z is closed is not voided (it is
 * returned) and a completed sale is never saved again; closing a Z stores it as printed, later voids and settings do not change it, the next Z starts after
 * it; the machine's E-1 and X-Reading read its counters; the receipts print the machine's number, MIN and PTU; the
 * device cookie cannot be made, changed or moved; the machine form's rules and the grand total's reset.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_page.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_device.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/../modules/sales/Sales_receipt.php';
require_once __DIR__ . '/../modules/sales/lang.php';
require_once __DIR__ . '/golden/GoldenReplay.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/ReportsPageTest.php: whichever loads first sets it
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class BirMachinesTest extends TestCase
{
    private Db $db;
    private string $file;
    private SqliteStore $store;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'reports', 'rpos_reports', 'rpos_config', 'rpos_bir', 'customers', 'employees'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        [$this->db, $this->file] = rpos_catalogue_test_shop('machines');
        rpos_test_live_tables($this->db);
        $this->store = new SqliteStore($this->db);
        $this->db->transaction(function (Db $db): void {
            $db->insert('tax_categories', ['tax_category_id' => 2, 'tax_category' => 'EXEMPT', 'tax_group_sequence' => 10, 'deleted' => 0]);
            $db->insert('tax_categories', ['tax_category_id' => 3, 'tax_category' => 'ZERO', 'tax_group_sequence' => 10, 'deleted' => 0]);
            $db->insert('tax_rates', ['tax_rate_id' => 3, 'rate_tax_code_id' => 1, 'rate_tax_category_id' => 3, 'rate_jurisdiction_id' => 1, 'tax_rate' => 0, 'tax_rounding_code' => 1]);
            foreach ([10 => ['Insulin', 112, 2, 8000], 11 => ['Export pack', 50, 3, 3000], 12 => ['Ascof', 112, 1, 8960]] as $id => [$name, $price, $category, $cost]) {
                $db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MEDICINE', 'item_number' => 'BC' . $id, 'description' => '', 'cost_price' => $cost, 'unit_price' => $price * 100,
                    'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'tax_category_id' => $category, 'hsn_code' => '', 'pack_name' => 'Each']);
                $db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 500000]);
            }
            $db->insert('people', ['person_id' => 30, 'first_name' => 'Lola', 'last_name' => 'Santos', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('customers', ['person_id' => 30, 'discount' => 2000, 'discount_type' => 0, 'discount_code' => 'SC', 'taxable' => 1, 'consent' => 1, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'tax_id' => '']);
        });
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function config(): array
    {
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }

        return $config;
    }

    private function machines(): Bir_machines
    {
        return new Bir_machines($this->db);
    }

    private function add_machine(string $name = 'Counter 1', string $min = 'MIN-001'): int
    {
        return $this->machines()->save(null, ['name' => $name, 'location_id' => 1, 'min' => $min, 'serial_no' => 'SN-' . $name, 'ptu_no' => 'PTU-' . $min, 'ptu_date' => '2026-01-15'], '2026-06-30 08:00:00');
    }

    /**
     * Ring a sale at $time through the money engine, on $machine (null: a device without one): each [item, quantity,
     * line discount %], for $customer, paid in exact cash; $return: in return mode (items, or $receipt "POS n")
     * @return int the sale id, -1 when it was not saved
     */
    private function ring(string $time, array $lines, ?int $machine = null, ?string $customer = null, bool $return = false, ?string $receipt = null): int
    {
        $register = $this->register($time, $machine);
        if ($return) {
            $register->change_mode('return');
        }
        if ($customer !== null) {
            $register->select_customer($customer);
        }
        if ($receipt !== null) {
            $register->add($receipt);
        }
        foreach ($lines as $line) {
            $register->add($line[0]);
            if ($line[1] !== '1' || isset($line[2])) {
                $page = $register->index();
                $row = end($page['lines']);
                $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => ($return ? '-' : '') . $line[1],
                    'discount' => $line[2] ?? $row['discount']->text(), 'discount_type' => '0', 'description' => '', 'serialnumber' => '']);
            }
        }
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        // an SC customer's sale is completed only with the ID the cashier saw (#85)
        GoldenReplay::type_buyer_id($register);
        $done = $this->store->transaction(fn () => $register->complete());

        return $done === null ? -1 : (int) $done['sale_id_num'];
    }

    private function register(string $time, ?int $machine): Register
    {
        $register = new Register($this->store, 1, new DateTimeImmutable($time));
        $register->machine = $machine !== null ? new Bir_counter($this->db, $machine) : null;

        return $register;
    }

    /** @return list<array<string, mixed>> the machine's numbers, in the order they were taken */
    private function entries(): array
    {
        return $this->db->select('SELECT * FROM {rpos_machine_sales} ORDER BY entry_id');
    }

    /** Daily Sales' Void of a completed sale, with a reason (#97): Sales_edit::void()'s answer */
    private function void(int $sale_id, string $when, string $code = 'wrong_item', string $text = '', ?Db $db = null, ?SqliteStore $store = null): array
    {
        $store ??= $this->store;

        return (new Sales_edit($db ?? $this->db, $store, new Shop($store->config())))->void($sale_id, 1, $when, $code, $text);
    }

    private function page(string $page, array $context = []): Bir_page
    {
        return new Bir_page($page, $this->db, $this->config(), $context + ['now' => '2026-07-01 22:00:00', 'user' => 'super', 'software' => 'Radiance POS 3.0.0',
            'receivings' => true, 'settings' => true, 'locations' => [1 => 'stock'], 'machines' => $this->machines()->all(true), 'device' => null, 'can_close' => true]);
    }

    private static function flat(string $html): string
    {
        return (string) preg_replace('/\s+/', '', html_entity_decode(strip_tags($html)));
    }

    // =========================================================================================================

    public function test_a_shop_without_machines_sells_and_reads_as_before(): void
    {
        $id = $this->ring('2026-07-01 10:00:00', [['12', '1']]);
        $this->assertGreaterThan(0, $id);
        $this->assertSame([], $this->entries(), 'no machine, no number');
        $this->assertNull($this->machines()->receipt($id));
        $this->assertSame(0, $this->machines()->count());
        // the readings have no machine to choose: the whole shop, worked out from the sales, as before
        $page = $this->page('z_reading', ['machines' => []]);
        $in = $page->inputs(['day' => '2026-07-01']);
        $this->assertNull($in['machine']);
        $html = $page->html($in);
        $this->assertStringNotContainsString('rpos-bir-machine', $html);
        $this->assertStringContainsString('ZCounterNo.:1', self::flat($html));
        // a void is recorded even so, with its reason: no machine, no void number
        $this->assertSame([], $this->void($id, '2026-07-01 11:00:00', 'wrong_price', 'P112 not P120')['errors']);
        $void = $this->db->row('SELECT * FROM {rpos_voids}');
        $this->assertSame([$id, 0, '2026-07-01 11:00:00', 1, null, null, null, 'wrong_price', 'P112 not P120'], [(int) $void['sale_id'], (int) $void['was_status'], $void['voided_at'], (int) $void['voided_by'], $void['machine_id'], $void['entry_id'], $void['number'], $void['reason_code'], $void['reason_text']]);

        // a shop file without migration 0010 (the minutes of a release before tools/migrate.php): it sells and voids as before
        [$old, $old_file] = rpos_catalogue_test_shop('machines_old');
        // every migration before 0010 (0009's buyers included): since #93 the shops are migrated before the code moves
        $old->pdo()->exec(str_replace(['"rpos_', 'REFERENCES "sales"'], ['"shop_rpos_', 'REFERENCES "shop_sales"'], (string) file_get_contents(__DIR__ . '/../migrations/0009_discount_buyers.sql')));
        $log = ini_set('error_log', $old_file . '.log'); // the void says it was not recorded there
        try {
            $this->assertFalse(Voids::ready($old));
            $store = new SqliteStore($old);
            $register = new Register($store, 1, new DateTimeImmutable('2026-07-01 10:00:00'));
            $register->add('1');
            $page = $register->index();
            $register->add_payment('Cash', $page['total']->text());
            $sale = $store->transaction(fn () => $register->complete());
            $this->assertNotNull($sale);
            $this->assertSame([], $this->void((int) $sale['sale_id_num'], '2026-07-01 11:00:00', 'duplicate', '', $old, $store)['errors']);
            $this->assertSame(2, (int) $old->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => (int) $sale['sale_id_num']]));
            $this->assertSame([], (new Bir_machines($old))->all(true));
            $this->assertCount(1, (new Bir_sales($old, $store->config()))->sales('2026-07-01', '2026-07-01'));
            $this->assertStringContainsString('is not recorded: this shop file has no rpos_voids yet', (string) file_get_contents($old_file . '.log'));
        } finally {
            ini_set('error_log', (string) $log);
            @unlink($old_file . '.log');
            rpos_catalogue_test_remove($old_file);
        }
    }

    public function test_each_completed_sale_takes_the_next_number_inside_its_own_transaction(): void
    {
        $m = $this->add_machine();
        $ids = [
            $this->ring('2026-07-01 10:00:00', [['12', '1']], $m),
            $this->ring('2026-07-01 11:00:00', [['12', '1', '10'], ['10', '1'], ['11', '1']], $m),
            $this->ring('2026-07-01 12:00:00', [['12', '1']], $m, '30'),
        ];
        $entries = $this->entries();
        $this->assertSame([1, 2, 3], array_map(static fn (array $e): int => (int) $e['number'], $entries));
        $this->assertSame($ids, array_map(static fn (array $e): int => (int) $e['sale_id'], $entries));
        $this->assertSame(['sale', 'sale', 'sale'], array_column($entries, 'kind'));
        // the gross of each, as the E-1 works it out (BirFormsTest: 112.00, 274.00, 112.00), added once to the grand total
        $figures = (new Bir_sales($this->db, $this->config()))->by_ids($ids);
        $this->assertSame([11200, 27400, 11200], array_map(static fn (array $e): int => (int) $e['added'], $entries));
        foreach ($entries as $e) {
            foreach (['gross', 'vat', 'disc_vat', 'exempt_vat', 'disc_ex', 'vatable', 'exempt', 'zero', 'amount', 'net'] as $key) {
                $this->assertSame($figures[(int) $e['sale_id']][$key], (int) $e[$key], $key . ' of POS ' . $e['sale_id']);
            }
        }
        $this->assertSame([11200, 38600, 49800], array_map(static fn (array $e): int => (int) $e['grand_total'], $entries));
        $this->assertSame('SC', $entries[2]['code']);
        $machine = $this->machines()->get($m);
        $this->assertSame([3, 0, 49800, 0], [$machine['last_invoice'], $machine['last_return'], $machine['grand_total'], $machine['reset_count']]);
        $this->assertSame('Invoice No. 000000002', $this->machines()->receipt($ids[1])['text']);

        // the number is part of the sale: a number the file refuses undoes the whole sale, and the counter stays
        $this->db->insert('rpos_machine_sales', ['machine_id' => $m, 'sale_id' => 999, 'kind' => 'sale', 'number' => 4, 'employee_id' => 1, 'numbered_at' => '2026-07-01 12:30:00',
            'added' => 0, 'grand_total' => 49800, 'reset_count' => 0, 'gross' => 0, 'vat' => 0, 'disc_vat' => 0, 'exempt_vat' => 0, 'disc_ex' => 0, 'vatable' => 0, 'exempt' => 0, 'zero' => 0, 'amount' => 0, 'net' => 0]);
        $sales = (int) $this->db->value('SELECT COUNT(*) FROM {sales}');
        $this->assertSame(-1, $this->ring('2026-07-01 13:00:00', [['12', '1']], $m));
        $this->assertSame($sales, (int) $this->db->value('SELECT COUNT(*) FROM {sales}'), 'the sale was not saved');
        $machine = $this->machines()->get($m);
        $this->assertSame([3, 49800], [$machine['last_invoice'], $machine['grand_total']]);
    }

    public function test_two_cashiers_at_once_never_share_a_number(): void
    {
        $m = $this->add_machine();
        $this->db->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $each = 40;
        $children = [];
        foreach ([1, 2] as $n) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/machine_ring.php', $this->file, (string) $m, (string) $each], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $children[] = [$process, $pipes];
        }
        foreach ($children as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), 'a cashier failed: ' . $out . $err);
        }
        $numbers = array_map(static fn (array $e): int => (int) $e['number'], $this->entries());
        sort($numbers);
        $this->assertSame(range(1, 2 * $each), $numbers, 'every number once, none skipped');
        $this->assertSame(2 * $each, count(array_unique(array_column($this->entries(), 'sale_id'))));
        $machine = $this->machines()->get($m);
        $this->assertSame([2 * $each, 2 * $each * 11200], [$machine['last_invoice'], $machine['grand_total']]);
        $comments = array_column($this->db->select('SELECT s.comment FROM {rpos_machine_sales} e JOIN {sales} s ON s.sale_id = e.sale_id ORDER BY e.number'), 'comment');
        // they did ring at the same time: the numbers go back and forth between the two (39 times of 79 when written)
        $this->assertGreaterThan(0, count(array_filter(array_keys($comments), static fn (int $i): bool => $i > 0 && $comments[$i] !== $comments[$i - 1])));
        // the running grand total follows the numbers exactly
        $by_number = array_column($this->entries(), 'grand_total', 'number');
        ksort($by_number);
        $this->assertSame(array_map(static fn (int $n): int => $n * 11200, range(1, 2 * $each)), array_map('intval', array_values($by_number)));
    }

    public function test_suspended_sales_and_quotes_take_no_number_and_an_edit_or_a_resave_keeps_it(): void
    {
        $m = $this->add_machine();
        $register = $this->register('2026-07-01 10:00:00', $m);
        $register->add('12');
        $register->suspend();
        $suspended = (int) $this->db->value('SELECT MAX(sale_id) FROM {sales}');
        $this->assertSame([], $this->entries(), 'a suspended sale has no number');
        $register = $this->register('2026-07-01 10:30:00', $m);
        $register->select_customer('30');
        $register->change_mode('sale_quote');
        $register->add('12');
        $this->assertNotNull($this->store->transaction(fn () => $register->complete()));
        $this->assertSame([], $this->entries(), 'nor a quote');

        // the suspended sale, resumed and completed: its number now
        $register = $this->register('2026-07-01 11:00:00', $m);
        $register->unsuspend($suspended);
        $page = $register->index();
        $register->add_payment('Cash', $page['total']->text());
        $this->assertNotNull($this->store->transaction(fn () => $register->complete()));
        $this->assertSame([[$suspended, 1]], array_map(static fn (array $e): array => [(int) $e['sale_id'], (int) $e['number']], $this->entries()));
        $before = $this->machines()->get($m);

        // a completed sale is never changed (#97): the Update dialog refuses it, so does the shop file
        try {
            (new Sales_edit($this->db, $this->store, new Shop($this->store->config())))->apply($suspended, ['sale' => ['sale_time' => '2026-07-02 09:00:00', 'customer_id' => null, 'employee_id' => 1,
                'comment' => 'edited', 'invoice_number' => null], 'payments' => []], 1, '2026-07-02 09:00:00');
            $this->fail('a completed sale was edited');
        } catch (Sales_locked) {
        }
        try {
            $this->db->exec("UPDATE {sales} SET comment = 'edited' WHERE sale_id = :id", ['id' => $suspended]);
            $this->fail('the file let a completed sale change');
        } catch (PDOException $e) {
            $this->assertStringContainsString('a completed sale is never changed', $e->getMessage());
        }
        // nor saved again by the engine (the sale back in the cart, completed): refused, the number kept, not added again
        $register = $this->register('2026-07-02 10:00:00', $m);
        $register->unsuspend($suspended);
        $this->assertNull($this->store->transaction(fn () => $register->complete()));
        $this->assertCount(1, $this->entries());
        $after = $this->machines()->get($m);
        $this->assertSame([$before['last_invoice'], $before['grand_total']], [$after['last_invoice'], $after['grand_total']]);
        $this->assertSame('2026-07-01 11:00:00', $this->entries()[0]['numbered_at']);
    }

    public function test_a_return_takes_its_own_series_and_names_the_invoice(): void
    {
        $m = $this->add_machine();
        $sale = $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $return = $this->ring('2026-07-01 11:00:00', [], $m, null, true, 'POS ' . $sale);
        $this->assertGreaterThan(0, $return);
        $entries = $this->entries();
        $this->assertSame([['sale', 1, null, 11200], ['return', 1, $sale, 0]], array_map(static fn (array $e): array => [$e['kind'], (int) $e['number'], $e['ref_sale_id'] !== null ? (int) $e['ref_sale_id'] : null, (int) $e['added']], $entries));
        $this->assertSame([-11200, -1200], [(int) $entries[1]['amount'], (int) $entries[1]['vat']]);
        $machine = $this->machines()->get($m);
        $this->assertSame([1, 1, 11200], [$machine['last_invoice'], $machine['last_return'], $machine['grand_total']], 'a return adds nothing to the grand total');
        $this->assertSame('Return No. 000000001 · Invoice No. 000000001', $this->machines()->receipt($return)['text']);
        // a return rung item by item names no invoice
        $loose = $this->ring('2026-07-01 12:00:00', [['12', '1']], $m, null, true);
        $this->assertSame('Return No. 000000002', $this->machines()->receipt($loose)['text']);
    }

    public function test_every_cancel_records_its_void_and_a_voided_sale_is_final(): void
    {
        $m = $this->add_machine();
        $sale = $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $this->assertSame([['rpos_void_reason_required', '255']], $this->void($sale, '2026-07-01 15:00:00', '')['errors'], 'a void needs a reason');
        $this->assertSame([['rpos_void_reason_text_required', '255']], $this->void($sale, '2026-07-01 15:00:00', 'other', '  ')['errors'], 'Other needs its text');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_voids}'), 'nothing voided without a reason');
        $done = $this->void($sale, '2026-07-01 15:00:00', 'customer_cancelled');
        $this->assertSame([], $done['errors']);
        $void = $this->db->row('SELECT * FROM {rpos_voids}');
        $entry = $this->entries()[0];
        $this->assertSame([$sale, 0, '2026-07-01 15:00:00', 1, $m, (int) $entry['entry_id'], 1, 'customer_cancelled'], [(int) $void['sale_id'], (int) $void['was_status'], $void['voided_at'], (int) $void['voided_by'], (int) $void['machine_id'], (int) $void['entry_id'], (int) $void['number'], $void['reason_code']]);
        $this->assertSame([1, 'customer_cancelled', 'Counter 1', 1], [$done['void']['number'], $done['void']['reason_code'], $done['void']['machine_name'], $done['void']['entry_number']], 'the VOID document: its number, why, the machine, the invoice it voids');
        $this->assertSame([1, 11200], [$this->machines()->get($m)['last_void'], $this->machines()->get($m)['grand_total']], 'a void takes nothing off the grand total');
        $this->assertSame([['rpos_void_already']], $this->void($sale, '2026-07-01 16:00:00')['errors']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_voids}'), 'a voided sale is not voided twice');

        // final (#97): no restore, the engine never completes it again, and the file refuses to change or remove the void
        $this->assertFalse(method_exists(Sales_edit::class, 'restore'));
        $register = $this->register('2026-07-02 09:00:00', $m);
        $register->unsuspend($sale);
        $this->assertNull($this->store->transaction(fn () => $register->complete()));
        $this->assertSame([[$sale, 1]], array_map(static fn (array $e): array => [(int) $e['sale_id'], (int) $e['number']], $this->entries()));
        $this->assertSame(2, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $sale]));
        foreach (["UPDATE {sales} SET sale_status = 1 WHERE sale_id = $sale", "UPDATE {rpos_voids} SET reason_code = 'duplicate'", 'DELETE FROM {rpos_voids}', 'DELETE FROM {rpos_machine_sales}', "DELETE FROM {sales_items} WHERE sale_id = $sale"] as $sql) {
            try {
                $this->db->exec($sql);
                $this->fail($sql . ' was allowed');
            } catch (PDOException $e) {
                $this->assertStringContainsString('radiance-pos:', $e->getMessage(), $sql);
            }
        }

        // a suspended sale canceled at the register: recorded, by the cashier, with no machine and no void number
        $register = $this->register('2026-07-02 10:00:00', $m);
        $register->add('12');
        $register->suspend();
        $suspended = (int) $this->db->value('SELECT MAX(sale_id) FROM {sales}');
        $register = new Register($this->store, 7, new DateTimeImmutable('2026-07-02 10:05:00'));
        $register->unsuspend($suspended);
        $this->store->transaction(fn () => $register->cancel());
        $void = $this->db->row('SELECT * FROM {rpos_voids} WHERE sale_id = :id', ['id' => $suspended]);
        $this->assertSame([1, 7, null, null], [(int) $void['was_status'], (int) $void['voided_by'], $void['machine_id'], $void['number']]);
        $this->assertSame(1, $this->machines()->get($m)['last_void']);
    }

    public function test_a_recorded_void_counts_on_the_day_it_was_voided(): void
    {
        // no machine: the forms worked out from the sales history
        $sale = $this->ring('2026-07-01 10:00:00', [['12', '1']]);
        $kept = $this->ring('2026-07-01 11:00:00', [['12', '1']]);
        $this->assertSame([], $this->void($sale, '2026-07-02 09:00:00')['errors']);
        $engine = new Bir_sales($this->db, $this->config());
        [$day1, $day2] = $engine->days('2026-07-01', '2026-07-02');
        // day 1: both were sales when the day was rung
        $this->assertSame(['2026-07-01', 22400, 2, 0, 0, 2400, 20000, 'POS ' . $sale, 'POS ' . $kept], [$day1['day'], $day1['gross'], $day1['sales'], $day1['voids'], $day1['void_count'], $day1['vat_payable'], $day1['vatable'], $day1['beg_si'], $day1['end_si']]);
        // day 2: the void takes back what the sale added: its net in Voids [15], its VAT in [21], its VATable sales
        $this->assertSame(['2026-07-02', 0, 10000, 1200, -1200, -10000, -10000, 0, 1, 'POS ' . $sale], [$day2['day'], $day2['gross'], $day2['voids'], $day2['others_vat'], $day2['vat_payable'], $day2['net'], $day2['vatable'], $day2['residual'], $day2['void_count'], $day2['beg_void']]);
        $this->assertSame([22400, 22400, 2], [$day2['acc_beg'], $day2['acc_end'], $day2['z']]);
        $this->assertSame([22400, 2], $engine->accumulated('2026-07-03'), 'the void day is a day with transactions');
        // the voided sale's money is not in the payments of either day; the void is the X-Reading of who voided it
        $this->assertSame(['Cash' => 11200], $engine->payments($engine->sales('2026-07-01', '2026-07-01')));
        $x = self::flat($this->page('x_reading', ['machines' => []])->html($this->page('x_reading', ['machines' => []])->inputs(['day' => '2026-07-02'])));
        $this->assertStringContainsString('VOID112.00', $x);
        // after BIR's lines, the void with its sale and why (#97)
        $this->assertStringContainsString('VOIDDETAILSVOID·POS' . $sale . '112.00Reason:Wrongitem', $x);
        // a canceled sale without a record (before #86) stays a void of the day it was rung, as before
        $old = $this->ring('2026-07-03 10:00:00', [['12', '1']]);
        $this->db->exec('UPDATE {sales} SET sale_status = 2 WHERE sale_id = :id', ['id' => $old]);
        [$day3] = $engine->days('2026-07-03', '2026-07-03');
        $this->assertSame([11200, 11200 - 1200, 1, 0], [$day3['gross'], $day3['voids'], $day3['void_count'], $day3['net']]);
        // the 2551Q: what the customers owed, the voided sale taken back on its void's day (112.00 + 112.00 - 112.00)
        $percentage = $this->page('percentage_tax', ['machines' => []]);
        [, $csv] = $percentage->csv($percentage->inputs(['quarter' => '2026-07']));
        $this->assertStringContainsString('"Schedule 1 - 1","PT010 3%",112.00,3.36', $csv);
    }

    public function test_closing_the_day_stores_the_z_and_the_next_one_starts_after_it(): void
    {
        $m = $this->add_machine();
        $one = $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $two = $this->ring('2026-07-01 11:00:00', [['12', '1', '10'], ['10', '1'], ['11', '1']], $m);
        $this->assertSame([], $this->void($one, '2026-07-01 12:00:00', 'wrong_customer')['errors']);
        $this->ring('2026-07-01 13:00:00', [], $m, null, true, 'POS ' . $two);

        $page = $this->page('z_reading');
        $in = $page->inputs([]);
        $this->assertSame($m, $in['machine'], 'a shop with machines reads its first machine');
        $open = self::flat($page->html($in));
        foreach (['NOTCLOSEDYET', 'ZCounterNo.:1', 'Beg.SI#:000000001', 'End.SI#:000000002', 'Beg.VOID#:000000001', 'Beg.RETURN#:000000001',
            'PresentAccumulatedSales:386.00', 'PreviousAccumulatedSales:0.00', 'SalesfortheDay:386.00', 'MIN:MIN-001', 'S/N:SN-Counter1', 'Closetheday'] as $line) {
            $this->assertStringContainsString($line, $open, $line);
        }
        // without the cash-up grant there is no Close button
        $this->assertStringContainsString('Closing the day needs the Cash count permission', $this->page('z_reading', ['can_close' => false])->html($in));
        $this->assertStringNotContainsString('data-rpos-bir-close', $this->page('z_reading', ['can_close' => false])->html($in));

        $z1 = $page->close_z($m, 1, 1);
        $stored = $this->machines()->z($z1);
        $this->assertSame([1, 1, 2, 1, 1, 1, 1, 0, 38600], [(int) $stored['z_counter'], (int) $stored['beg_invoice'], (int) $stored['end_invoice'], (int) $stored['beg_void'], (int) $stored['end_void'],
            (int) $stored['beg_return'], (int) $stored['end_return'], (int) $stored['beg_total'], (int) $stored['end_total']]);
        $this->assertSame(['2026-07-01 10:00:00', '2026-07-01 22:00:00'], [$stored['from_time'], $stored['to_time']]);
        $this->assertSame(1, $this->machines()->get($m)['z_count']);
        $figures = $this->db->value('SELECT figures FROM {rpos_z_readings} WHERE z_id = :id', ['id' => $z1]);
        $this->assertContains(['Z Counter No. :', '1'], $stored['figures']['lines']);
        // after BIR's own lines, each void with its number, the invoice it voids, the amount and why (#97)
        $this->assertContains(['VOID # 000000001 / SI # 000000001', '112.00'], $stored['figures']['lines']);
        $this->assertContains(['  Reason:', 'Wrong customer'], $stored['figures']['lines']);
        $this->assertSame(['VOID DETAILS', null], array_slice(array_values(array_filter($stored['figures']['lines'], 'is_array')), -3, 1)[0]);
        $this->assertSame('MIN-001', $stored['figures']['head']['min']);
        // a second click (or another manager first) closes nothing
        try {
            $page->close_z($m, 1, 1);
            $this->fail('Z 1 closed twice');
        } catch (Bir_refusal $e) {
            $this->assertSame(409, $e->status);
        }

        // later: the kept invoice cannot be edited, nor voided after its Z (RMO 24-2023 IV(5)(f): it is returned instead,
        // #97); the machine renamed, a new sale; the closed Z stays as it printed
        try {
            (new Sales_edit($this->db, $this->store, new Shop($this->store->config())))->apply($two, ['sale' => ['sale_time' => '2026-06-01 09:00:00', 'customer_id' => 30, 'employee_id' => 1,
                'comment' => 'moved', 'invoice_number' => null], 'payments' => []], 1, '2026-07-02 08:00:00');
            $this->fail('a completed sale was edited');
        } catch (Sales_locked) {
        }
        $this->assertSame([['rpos_void_after_z', '000000002', '1', 'POS ' . $two]], $this->void($two, '2026-07-02 08:30:00')['errors']);
        $this->assertSame(0, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $two]), 'still a sale');
        // Aikido: the Z closed between the void's first check and its write lock (the first look finds it still open)
        $racing = new class ($this->db) {
            private bool $first = true;

            public function __construct(private Db $db)
            {
            }

            public function row(string $sql, array $params = []): ?array
            {
                if ($this->first && str_contains($sql, 'rpos_z_readings')) {
                    $this->first = false;

                    return null;
                }

                return $this->db->row($sql, $params);
            }

            public function __call(string $name, array $args): mixed
            {
                return $this->db->{$name}(...$args);
            }
        };
        $this->assertSame([['rpos_void_after_z', '000000002', '1', 'POS ' . $two]], (new Sales_edit($racing, $this->store, new Shop($this->store->config())))->void($two, 1, '2026-07-02 08:31:00', 'wrong_item', '')['errors']);
        $this->assertSame(0, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $two]), 'still a sale, no void recorded');
        $this->machines()->save($m, ['name' => 'Front', 'location_id' => 1, 'min' => 'MIN-001', 'serial_no' => 'SN-Counter 1', 'ptu_no' => 'PTU-MIN-001', 'ptu_date' => '2026-01-15'], '2026-07-02 08:40:00');
        $three = $this->ring('2026-07-02 09:00:00', [['12', '1']], $m);
        $this->assertSame($figures, $this->db->value('SELECT figures FROM {rpos_z_readings} WHERE z_id = :id', ['id' => $z1]));
        $reprint = self::flat($this->page('z_reading')->html($this->page('z_reading')->inputs(['machine' => (string) $m, 'z' => (string) $z1])));
        $this->assertStringContainsString('SalesfortheDay:386.00', $reprint);
        $this->assertStringNotContainsString('NOTCLOSEDYET', $reprint);

        // the next Z: after the first, from its close; only the new sale is in it (no void came)
        $page = $this->page('z_reading', ['now' => '2026-07-02 22:00:00']);
        $next = $this->machines()->open($m, '2026-07-02 22:00:00');
        $this->assertSame([2, 3, 3, null, 1, '2026-07-01 22:00:00', 38600, 49800], [$next['z'], $next['beg_invoice'], $next['end_invoice'], $next['beg_void'], $next['end_void'], $next['from'], $next['beg_total'], $next['end_total']]);
        $this->assertSame([$three], array_column($next['events'], 'id'));
        $z2 = $page->close_z($m, 2, 1);
        $second = $this->machines()->z($z2);
        $this->assertSame([2, 3, 3, 38600, 49800], [(int) $second['z_counter'], (int) $second['beg_invoice'], (int) $second['end_invoice'], (int) $second['beg_total'], (int) $second['end_total']]);
        $this->assertContains(['Less Void:', Bir_format::amount(0)], $second['figures']['lines']);
        $this->assertNotContains(['VOID DETAILS', null], $second['figures']['lines']);
        $this->assertSame('Front', $second['figures']['head']['terminal']);
        // the list of closed Zs, the latest first
        $this->assertSame([2, 1], array_map(static fn (array $z): int => (int) $z['z_counter'], $this->machines()->zs($m)));
        $this->assertSame(11200, $this->machines()->zs($m)[0]['sales']);

        // printed: the first print is the Z's own, every later one says REPRINT; the Z-counter never moves for it
        $print = fn (): string => $this->page('z_reading', ['now' => '2026-07-03 08:00:00'])->print_html($this->page('z_reading')->inputs(['machine' => (string) $m, 'z' => (string) $z1]));
        // a link from another site (CSRF, Aikido) neither is nor uses up the first print: it shows REPRINT, records nothing
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
        try {
            $this->assertStringContainsString('REPRINT', $print());
        } finally {
            unset($_SERVER['HTTP_SEC_FETCH_SITE']);
        }
        $this->assertNull($this->machines()->z($z1)['printed_at']);
        $this->assertStringNotContainsString('REPRINT', $print());
        $this->assertStringContainsString('REPRINT 07/03/2026 08:00 AM', $print());
        $this->assertSame(2, $this->machines()->get($m)['z_count']);
    }

    /** Aikido: a machine numbers only its own branch's sales; one from another branch is not saved on it */
    public function test_a_machine_numbers_only_its_own_branchs_sales(): void
    {
        $m = $this->add_machine();
        $register = $this->register('2026-07-01 10:00:00', $m);
        $register->location = 2;
        $register->add('12');
        $register->add_payment('Cash', $register->index()['total']->text());
        $this->assertNull($this->store->transaction(fn () => $register->complete()), 'branch 2\'s sale on branch 1\'s machine');
        $this->assertSame([], $this->entries());
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {sales}'));
        $this->assertSame(0, (int) $this->db->value('SELECT last_invoice FROM {rpos_machines} WHERE machine_id = :m', ['m' => $m]));
        $this->assertGreaterThan(0, $this->ring('2026-07-01 10:05:00', [['12', '1']], $m), 'its own branch\'s');
    }

    public function test_the_machine_e1_and_x_reading_read_the_stored_counters(): void
    {
        // a day before the shop had a machine, then the machine's days
        $before = $this->ring('2026-06-30 10:00:00', [['12', '1']]);
        $m = $this->add_machine();
        $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $this->ring('2026-07-01 11:00:00', [['12', '1', '10'], ['10', '1'], ['11', '1']], $m);
        $this->page('z_reading', ['now' => '2026-07-01 23:00:00'])->close_z($m, 1, 1);
        $this->ring('2026-07-02 09:00:00', [['12', '1']], $m);
        // a sale on a device without a machine is in the whole shop's figures only
        $this->ring('2026-07-02 10:00:00', [['12', '1']]);

        $page = $this->page('sales_summary');
        $rows = (fn (array $in): array => $this->summary_rows($in))->call($page, $page->inputs(['machine' => (string) $m, 'from' => '2026-06-30', 'to' => '2026-07-02']));
        $this->assertSame(['2026-06-30', '2026-07-01', '2026-07-02'], array_column($rows, 'day'));
        $this->assertTrue($rows[0]['worked_out']);
        $this->assertSame(['POS ' . $before, 0, 11200], [$rows[0]['beg_si'], $rows[0]['acc_beg'], $rows[0]['acc_end']]);
        $this->assertSame(['000000001', '000000002', 0, 38600, 38600, 1, 0], [$rows[1]['beg_si'], $rows[1]['end_si'], $rows[1]['acc_beg'], $rows[1]['acc_end'], $rows[1]['gross'], $rows[1]['z'], $rows[1]['reset']]);
        $this->assertSame(['000000003', '000000003', 38600, 49800, 11200, 2], [$rows[2]['beg_si'], $rows[2]['end_si'], $rows[2]['acc_beg'], $rows[2]['acc_end'], $rows[2]['gross'], $rows[2]['z']]);
        // the whole shop, worked out, still has every sale (the one on no machine too)
        $whole = (fn (array $in): array => $this->summary_rows($in))->call($page, $page->inputs(['machine' => 'shop', 'from' => '2026-07-02', 'to' => '2026-07-02']));
        $this->assertSame(22400, $whole[0]['gross']);
        // the print's header lines are the machine's
        $print = $page->print_html($page->inputs(['machine' => (string) $m, 'from' => '2026-07-01', 'to' => '2026-07-02']));
        foreach (['Serial No.: SN-Counter 1', 'Machine Identification Number: MIN-001', 'POS Terminal No.: Counter 1'] as $line) {
            $this->assertStringContainsString($line, html_entity_decode(strip_tags($print)), $line);
        }
        // the X-Reading per cashier, of the machine: its own numbers
        $x = $this->page('x_reading');
        $flat = self::flat($x->html($x->inputs(['machine' => (string) $m, 'day' => '2026-07-01'])));
        // paid: 112.00 + 262.80 (the second sale's 10% line discount)
        foreach (['X-READINGREPORT', 'Cashier:TestCashier', 'Beg.SI#:000000001', 'End.SI#:000000002', 'TotalPayments:374.80', 'MIN:MIN-001'] as $line) {
            $this->assertStringContainsString($line, $flat, $line);
        }
        // a machine that is not the shop's is refused
        $this->expectException(Bir_refusal::class);
        $page->inputs(['machine' => '99']);
    }

    public function test_the_receipts_print_the_machines_number_min_and_ptu(): void
    {
        $m = $this->add_machine();
        $this->setting('receipt_template', 'receipt_bir');
        $this->setting('business_min', 'SHOP-MIN');
        $this->setting('provider_ptu_no', 'SHOP-PTU');
        \Radiance\AppConfig::load($this->db);
        $on = $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $off = $this->ring('2026-07-01 11:00:00', [['12', '1']]);
        $html = fn (int $id): string => $this->receipt_html($id, 'receipt_bir');
        $receipt = $html($on);
        $this->assertStringContainsString('<div id="machine_invoice">Invoice No. 000000001</div>', $receipt);
        $this->assertStringContainsString('MIN: MIN-001', $receipt);
        $this->assertStringContainsString('SN: SN-Counter 1', $receipt);
        $this->assertStringContainsString('PTU No. PTU-MIN-001', $receipt);
        $this->assertStringNotContainsString('SHOP-MIN', $receipt);
        // a sale on no machine: the shop's settings, no machine line
        $plain = $html($off);
        $this->assertStringNotContainsString('machine_invoice', $plain);
        $this->assertStringContainsString('MIN: SHOP-MIN', $plain);
        $this->assertStringContainsString('PTU No. SHOP-PTU', $plain);
        // a reprint says so, with when
        $this->assertStringContainsString('<div id="machine_reprint">REPRINT 07/01/2026 10:30:00 AM</div>', $this->receipt_html($on, 'receipt_bir', '07/01/2026 10:30:00 AM'));
        // every other receipt and the A4 invoice: one line with the machine's number
        foreach (['receipt_default', 'receipt_short', 'receipt_tablet_long', 'receipt_tablet_short'] as $template) {
            $this->setting('receipt_template', $template);
            \Radiance\AppConfig::load($this->db);
            $this->assertMatchesRegularExpression('#id="machine_invoice">(Invoice No\. )?000000001<#', $this->receipt_html($on, $template), $template);
            $this->assertStringNotContainsString('machine_invoice', $this->receipt_html($off, $template), $template);
        }
        $this->assertStringContainsString('id="machine_invoice">000000001<', $this->receipt_html($on, 'document_page', null, 'invoice'));
        $this->db->exec("DELETE FROM {app_config} WHERE `key` IN ('receipt_template', 'business_min', 'provider_ptu_no')");
        \Radiance\AppConfig::load($this->db);
    }

    private function setting(string $key, string $value): void
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM {app_config} WHERE `key` = :k', ['k' => $key]) === 0) {
            $this->db->insert('app_config', ['key' => $key, 'value' => $value]);
        } else {
            $this->db->update('app_config', ['value' => $value], '`key` = :k', ['k' => $key]);
        }
    }

    /** A saved sale's printout ($view: a receipt template or document_page), as the receipt page draws it */
    private function receipt_html(int $sale_id, string $view, ?string $reprint = null, ?string $kind = null): string
    {
        $register = new Register($this->store, 1, new DateTimeImmutable('2026-07-01 12:00:00'));
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0];
        $r = (new Sales_receipt($this->db, $this->store, $register, 1))->data($register->receipt($sale_id), $sale, (string) $sale['sale_time'], 1);
        if ($reprint !== null && $r['machine'] !== null) {
            $r['machine']['reprint'] = $reprint;
        }
        $r['kind'] = $kind;
        ob_start();
        require __DIR__ . '/../modules/sales/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    public function test_the_device_cookie_cannot_be_made_changed_or_moved(): void
    {
        $m = $this->add_machine();
        $other = $this->add_machine('Counter 2', 'MIN-002');
        $key = Bir_device::key('the shop ENCRYPTION_KEY');
        $this->assertSame(32, strlen($key));
        $this->assertNotSame(Bir_device::key('another shop key'), $key);
        $this->assertSame('', Bir_device::key(''), 'no ENCRYPTION_KEY: nothing is signed');
        $token = (string) $this->machines()->pair($m, 1, '2026-07-01 08:00:00');
        $value = Bir_device::value($m, $token, $key, 'pgt');
        $this->assertSame([$m, $token], Bir_device::read($value, $key, 'pgt'));
        $this->assertSame($m, $this->machines()->by_token($m, $token)['machine_id']);

        [, , $mac] = explode('.', $value);
        $flip = $mac[0] === 'A' ? 'B' : 'A';
        foreach ([
            'another machine id' => $other . '.' . $token . '.' . $mac,
            'a changed signature' => $m . '.' . $token . '.' . $flip . substr($mac, 1),
            'a token of its own' => $m . '.' . str_repeat('0', 32) . '.' . $mac,
            'no signature' => $m . '.' . $token,
            'garbage' => 'x',
        ] as $what => $forged) {
            $this->assertNull(Bir_device::read($forged, $key, 'pgt'), $what);
        }
        $this->assertNull(Bir_device::read($value, Bir_device::key('another shop key'), 'pgt'), 'another key');
        $this->assertNull(Bir_device::read($value, $key, 'chat'), 'another shop');
        $this->assertNull(Bir_device::read($value, '', 'pgt'), 'no key');
        // a cookie signed right but for a token the machine does not have (made up, or another device's) is no machine
        $this->assertNull($this->machines()->by_token($other, $token));
        // setting the machine on another device ends this one's
        $second = (string) $this->machines()->pair($m, 1, '2026-07-01 09:00:00');
        $this->assertNotSame($token, $second);
        $this->assertNull($this->machines()->by_token($m, $token));
        $this->assertNotNull($this->machines()->by_token($m, $second));
        // Stop using, and a removed machine: no device
        $this->machines()->unpair($m, '2026-07-01 10:00:00');
        $this->assertNull($this->machines()->by_token($m, $second));
        $third = (string) $this->machines()->pair($m, 1, '2026-07-01 11:00:00');
        $this->machines()->remove($m, 1, '2026-07-01 12:00:00');
        $this->assertNull($this->machines()->by_token($m, $third));
        $this->assertNull($this->machines()->pair($m, 1, '2026-07-01 13:00:00'), 'a removed machine cannot be set');
        // the cookie as the request sends it, with the shop's own key
        $GLOBALS['rpos_env']['ENCRYPTION_KEY'] = 'the shop ENCRYPTION_KEY';
        try {
            $token = (string) $this->machines()->pair($other, 1, '2026-07-01 14:00:00');
            $_COOKIE[Bir_device::cookie_name()] = Bir_device::value($other, $token, Bir_device::key(), '');
            $this->assertSame($other, Bir_device::machine($this->db)['machine_id']);
            $_COOKIE[Bir_device::cookie_name()] = Bir_device::value($other, $token, Bir_device::key('a guess'), '');
            $this->assertNull(Bir_device::machine($this->db));
        } finally {
            unset($GLOBALS['rpos_env']['ENCRYPTION_KEY'], $_COOKIE[Bir_device::cookie_name()]);
        }
    }

    public function test_the_machine_form_and_the_grand_totals_reset(): void
    {
        $taken = static fn (string $field, string $value): bool => $field === 'name' && $value === 'Counter 1';
        $ok = Bir_machines::parse(['name' => ' Counter 2 ', 'location_id' => '1', 'min' => 'MIN-2', 'serial_no' => '', 'ptu_no' => 'PTU-2', 'ptu_date' => '2026-01-31'], [1 => 'stock'], null, $taken);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['Counter 2', 1, 'MIN-2', '', 'PTU-2', '2026-01-31'], [$ok['values']['name'], $ok['values']['location_id'], $ok['values']['min'], $ok['values']['serial_no'], $ok['values']['ptu_no'], $ok['values']['ptu_date']]);
        $bad = Bir_machines::parse(['name' => 'Counter 1', 'location_id' => '7', 'min' => str_repeat('9', 41), 'ptu_date' => '2026-02-30'], [1 => 'stock'], null, $taken);
        $this->assertSame(['min', 'name', 'location_id', 'ptu_date'], array_keys($bad['errors']));
        $this->assertSame(['rpos_bir_machine_name_required', []], Bir_machines::parse([], [1 => 'stock'], null, $taken)['errors']['name']);
        // the MIN another machine has is refused; a machine that has issued numbers keeps its MIN and serial once set
        $m = $this->add_machine();
        $this->assertTrue($this->machines()->taken('min', 'min-001', null));
        $this->assertFalse($this->machines()->taken('min', 'MIN-001', $m));
        $this->ring('2026-07-01 10:00:00', [['12', '1']], $m);
        $issued = $this->machines()->get($m);
        $this->assertSame(['rpos_bir_machine_fixed', []], Bir_machines::parse(['name' => 'Counter 1', 'location_id' => '1', 'min' => 'MIN-XXX', 'serial_no' => 'SN-Counter 1'], [1 => 'stock'], $issued, static fn (): bool => false)['errors']['min']);
        $this->db->exec("UPDATE {rpos_machines} SET serial_no = '' WHERE machine_id = :m", ['m' => $m]);
        $this->assertSame([], Bir_machines::parse(['name' => 'Counter 1', 'location_id' => '1', 'min' => 'MIN-001', 'serial_no' => 'filled later'], [1 => 'stock'], $this->machines()->get($m), static fn (): bool => false)['errors']);

        // 9,999,999,999.99 then 0 again, and the reset counter steps (RMO 24-2023)
        $this->assertSame([10, 1], Bir_machines::add_to_total(Bir_sales::GRAND_TOTAL_LIMIT - 10, 0, 20));
        $this->assertSame([Bir_sales::GRAND_TOTAL_LIMIT - 1, 0], Bir_machines::add_to_total(Bir_sales::GRAND_TOTAL_LIMIT - 2, 0, 1));
        $this->db->exec('UPDATE {rpos_machines} SET grand_total = :t WHERE machine_id = :m', ['t' => Bir_sales::GRAND_TOTAL_LIMIT - 100, 'm' => $m]);
        $this->ring('2026-07-01 11:00:00', [['12', '1']], $m);
        $machine = $this->machines()->get($m);
        $this->assertSame([11100, 1], [$machine['grand_total'], $machine['reset_count']]);
        $entries = $this->entries();
        $last = end($entries);
        $this->assertSame([11100, 1], [(int) $last['grand_total'], (int) $last['reset_count']]);
        $this->assertSame('000000123', Bir_machines::number(123));
        // removed: kept with its numbers, no longer in the list, its readings still there
        $this->machines()->remove($m, 1, '2026-07-02 08:00:00');
        $this->assertSame([], $this->machines()->all());
        $this->assertSame(1, $this->machines()->all(true)[$m]['deleted']);
        $this->assertSame(2, $this->machines()->get($m)['last_invoice']);
        // a device still naming it sells on, without a number (as a device without a machine)
        $sale = $this->ring('2026-07-02 09:00:00', [['12', '1']], $m);
        $this->assertGreaterThan(0, $sale);
        $this->assertNull($this->machines()->receipt($sale));
    }
}

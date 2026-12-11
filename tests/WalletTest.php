<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * GCash and the other e-wallets under Cash count (#212; owner's dialog 2026-11-02): the switch (off by default, no
 * value off), the fee table, a cash-in / cash-out recorded with its fee rung as an invoiced sale in the same
 * transaction (the amount never a sale), the reference no. used once per wallet, the void (the fee's invoice voided
 * too), the wallet's arithmetic (sales, fees, cash-ins, cash-outs, expenses paid from it, the owner's moves), the
 * drawer's net cash-in / cash-out line, the X / Z-Reading's "not declared" Cash In Drawer (its SHORT/OVER the count's,
 * Less Withdrawal unchanged), counts closed before never moving, Settings' wallet form, the counts and their alert.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Wallet_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Wallet_rules.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_sales.php';
require_once __DIR__ . '/../modules/sales/Sales_edit.php';
require_once __DIR__ . '/../modules/sales/Sales_tiles.php';

final class WalletTest extends TestCase
{
    private Db $db;
    private string $file;
    private Cashup_store $counts;
    private Wallet_store $wallets;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'cashups', 'rpos_office', 'rpos_cashups', 'rpos_ewallet', 'rpos_void'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('wallet');
        rpos_test_live_tables($this->db);
        date_default_timezone_set('Asia/Manila');
        $this->db->insert('expense_categories', ['category_name' => 'Utilities', 'category_description' => '', 'deleted' => 0]);
        $this->counts = new Cashup_store($this->db);
        $this->wallets = $this->counts->wallets();
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    /** A sale rung at location 1 with its payments as stored (the drawer's and the wallet's sales) */
    private function sale(string $time, int $type, array $payments): int
    {
        return (int) $this->db->transaction(function (Db $db) use ($time, $type, $payments): int {
            $id = $db->insert('sales', ['sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => 0, 'sale_type' => $type]);
            $db->insert('sales_items', ['sale_id' => $id, 'item_id' => 1, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => $type === 4 ? -1000 : 1000,
                'item_cost_price' => 475, 'item_unit_price' => 650, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'print_option' => 0]);
            foreach ($payments as [$kind, $amount]) {
                $db->insert('sales_payments', ['sale_id' => $id, 'payment_type' => $kind, 'payment_amount' => $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 1, 'payment_time' => $time]);
            }

            return $id;
        });
    }

    private function expense(string $date, int $amount, string $type, ?int $wallet = null): void
    {
        $this->db->insert('expenses', ['date' => $date, 'amount' => $amount, 'payment_type' => $type, 'expense_category_id' => 1, 'description' => '', 'employee_id' => 1, 'deleted' => 0, 'wallet_id' => $wallet]);
    }

    /** The demo's own kind of wallet: Lacson GCash, takes the branch's GCash sales, GCash's suggested fees */
    private function wallet(int $start = 1500000, string $at = '2026-11-02 07:00:00'): array
    {
        $id = $this->wallets->save_wallet(null, ['name' => 'Lacson GCash', 'provider' => 'gcash', 'payment_type' => 'GCash', 'takes_sales' => 1, 'location_id' => 1, 'number_last4' => '4821',
            'partner_outlet' => 0, 'services' => Wallet_store::default_services(), 'fee_editable' => 1, 'service_slip' => 1], $start, 1, $at);

        return (array) $this->wallets->wallet($id);
    }

    private function ctx(int $cashup, string $now): array
    {
        return ['store' => new \Radiance\Pos\SqliteStore($this->db), 'machine' => null, 'location' => 1, 'person' => 1, 'now' => $now, 'cashup_id' => $cashup];
    }

    private function record(array $wallet, int $cashup, string $now, string $kind, int $amount, string $reference, string $paid = Wallet_store::FEE_CASH, ?int $fee = null): array
    {
        $table = Wallet_store::fee($wallet['services'][$kind], $amount);

        return $this->wallets->record($wallet, ['kind' => $kind, 'amount' => $amount, 'fee' => $fee ?? $table, 'fee_paid' => $paid, 'reference' => $reference, 'customer_last4' => '3381', 'table_fee' => $table],
            $this->ctx($cashup, $now));
    }

    public function test_the_switch_is_off_until_the_owner_turns_it_on_and_each_change_is_logged(): void
    {
        $this->assertFalse(\Radiance\Wallets::on($this->db), 'no value: off');
        $this->assertTrue(\Radiance\Wallets::turn($this->db, true, 1));
        $this->assertTrue(\Radiance\Wallets::on($this->db));
        $this->assertFalse(\Radiance\Wallets::turn($this->db, true, 1), 'already on: nothing written');
        $this->assertTrue(\Radiance\Wallets::turn($this->db, false, 1));
        $this->assertFalse(\Radiance\Wallets::on($this->db));
        $this->assertSame(['wallet.turned_on', 'wallet.turned_off'], array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE action LIKE 'wallet.turned%' ORDER BY activity_id"), 'action'));
    }

    public function test_the_fee_table_percent_with_a_minimum_or_a_fee_per_step_whole_pesos_rounded_up(): void
    {
        $in = Wallet_store::default_services()['cash_in'];
        $out = Wallet_store::default_services()['cash_out'];
        // GCash's suggestion: 1% cash-in, 2% cash-out, at least ₱10
        $this->assertSame([1000, 2500, 1000, 1100, 0], [Wallet_store::fee($in, 100000), Wallet_store::fee($in, 250000), Wallet_store::fee($in, 30000), Wallet_store::fee($in, 100050), Wallet_store::fee($in, 0)]);
        $this->assertSame([2000, 1000], [Wallet_store::fee($out, 100000), Wallet_store::fee($out, 30000)]);
        // ₱10 per ₱500 or part of it
        $step = ['mode' => 'step', 'step_fee' => 1000, 'step_per' => 50000] + $in;
        $this->assertSame([2000, 3000, 1000], [Wallet_store::fee($step, 100000), Wallet_store::fee($step, 120000), Wallet_store::fee($step, 100)]);
        $this->assertSame($in + ['on' => true], Wallet_store::services((string) json_encode(Wallet_store::default_services()))['cash_in']);
    }

    public function test_a_cash_in_moves_the_drawer_and_the_wallet_and_its_fee_is_an_invoiced_sale_in_the_same_transaction(): void
    {
        $wallet = $this->wallet();
        $this->assertSame(['E-wallet cash-in service fee', 'E-wallet cash-out service fee'], array_column($this->db->select("SELECT name FROM {items} WHERE category = 'E-wallet services' ORDER BY item_id"), 'name'));
        $this->assertSame([1, 1], array_map('intval', array_column($this->db->select("SELECT stock_type FROM {items} WHERE category = 'E-wallet services'"), 'stock_type')), 'no stock');
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $sales = (int) $this->db->value('SELECT COUNT(*) FROM {sales}');
        $done = $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, '7012 345 678 901');
        $this->assertSame($sales + 1, (int) $this->db->value('SELECT COUNT(*) FROM {sales}'), 'one sale: the fee');
        $sale = $this->db->row('SELECT * FROM {sales} WHERE sale_id = :id', ['id' => $done['sale_id']]);
        $this->assertSame([0, 0], [(int) $sale['sale_status'], (int) $sale['sale_type']], 'a completed POS sale');
        $this->assertSame(1000, $done['fee'], '₱10.00, the total the customer pays');
        $this->assertSame([['Cash', 1000]], array_map(static fn (array $p): array => [(string) $p['payment_type'], (int) $p['payment_amount'] - (int) $p['cash_refund']],
            $this->db->select('SELECT * FROM {sales_payments} WHERE sale_id = :id', ['id' => $done['sale_id']])));
        $this->assertSame(['E-wallet cash-in service fee'], array_column($this->db->select('SELECT i.name FROM {sales_items} si JOIN {items} i ON i.item_id = si.item_id WHERE si.sale_id = :id', ['id' => $done['sale_id']]), 'name'), 'the amount is never a line');
        $entry = $this->wallets->entry($done['entry_id']);
        $this->assertSame(['cash_in', 100000, 1000, 'cash', -100000, 100000, '7012345678901', '3381', $shift], [$entry['kind'], (int) $entry['amount'], (int) $entry['fee'], $entry['fee_paid'],
            (int) $entry['wallet_delta'], (int) $entry['drawer_delta'], $entry['reference'], $entry['customer_last4'], (int) $entry['cashup_id']]);
        // the drawer: the cash-in money (net cash line) and the fee, a cash sale
        $figures = $this->counts->reconcile((array) $this->counts->cashup($shift), '2026-11-02 09:00:00', false, 301000);
        $this->assertSame([1000, 100000, true, 301000, 0], [$figures['cash_sales'], $figures['wallet_cash'], $figures['wallet_line'], $figures['expected'], $figures['short_over']]);
        // the wallet: 15,000.00 - 1,000.00 sent
        $this->assertSame(1400000, $this->wallets->expected($wallet, '2026-11-02 09:00:00'));
        $this->assertSame(['wallet.entry'], array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE action LIKE 'wallet.entry%'"), 'action'));
    }

    public function test_a_reference_is_used_once_per_wallet_and_a_refused_entry_leaves_no_sale(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, '7012345678901');
        $this->assertTrue($this->wallets->reference_used((int) $wallet['wallet_id'], '7012345678901'));
        $sales = (int) $this->db->value('SELECT COUNT(*) FROM {sales}');
        try {
            $this->record($wallet, $shift, '2026-11-02 08:50:00', 'cash_in', 50000, '7012 3456 78901');
            $this->fail('the same reference twice');
        } catch (Wallet_refusal $e) {
            $this->assertSame('rpos_ewallet_reference_used', $e->getMessage());
        }
        $this->assertSame($sales, (int) $this->db->value('SELECT COUNT(*) FROM {sales}'), 'no fee sale kept');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_wallet_entries}'));
        // the file refuses it too (a unique index among the entries not voided)
        $this->expectException(PDOException::class);
        $this->db->insert('rpos_wallet_entries', ['wallet_id' => (int) $wallet['wallet_id'], 'kind' => 'cash_in', 'amount' => 1, 'reference' => '7012345678901', 'employee_id' => 1, 'created_at' => '2026-11-02 09:00:00']);
    }

    public function test_a_void_keeps_the_entry_voids_the_fees_invoice_and_frees_its_reference(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $done = $this->record($wallet, $shift, '2026-11-02 12:05:00', 'cash_in', 30000, '6690017');
        $store = new \Radiance\Pos\SqliteStore($this->db);
        $editor = new Sales_edit($this->db, $store, new \Radiance\Pos\Shop($store->config()));
        $this->wallets->void($done['entry_id'], 'wrong number', 1, '2026-11-02 12:10:00', function (int $sale_id, string $why) use ($editor): void {
            $result = $editor->void($sale_id, 1, '2026-11-02 12:10:00', \Radiance\Pos\Voids::OTHER, 'E-wallet Cash-in voided: ' . $why);
            $this->assertSame([], $result['errors']);
        });
        $entry = $this->wallets->entry($done['entry_id']);
        $this->assertSame(['2026-11-02 12:10:00', 'wrong number'], [$entry['voided_at'], $entry['void_reason']]);
        $this->assertSame(2, (int) $this->db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $done['sale_id']]), 'the fee\'s invoice voided');
        $this->assertSame('other', $this->db->value('SELECT reason_code FROM {rpos_voids} WHERE sale_id = :id', ['id' => $done['sale_id']]));
        $this->assertSame(0, $this->counts->closing((array) $this->counts->cashup($shift), '2026-11-02 13:00:00', false)['wallet_cash'], 'out of the drawer');
        $this->assertSame(1500000, $this->wallets->expected($wallet, '2026-11-02 13:00:00'), 'and of the wallet');
        $this->assertFalse($this->wallets->reference_used((int) $wallet['wallet_id'], '6690017'), 'the reference may be recorded right');
        try {
            $this->wallets->void($done['entry_id'], 'again', 1, '2026-11-02 12:11:00', static fn () => null);
            $this->fail('voided twice');
        } catch (Wallet_refusal $e) {
            $this->assertSame('rpos_ewallet_void_already', $e->getMessage());
        }
        // never deleted, never changed but its void
        foreach (['DELETE FROM {rpos_wallet_entries}', 'UPDATE {rpos_wallet_entries} SET amount = 1', "UPDATE {rpos_wallet_entries} SET void_reason = 'x'"] as $sql) {
            try {
                $this->db->exec($sql);
                $this->fail($sql);
            } catch (PDOException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Aikido (Business Logic): the shift is read again under the write lock, so a closing in between wins */
    public function test_nothing_is_recorded_or_voided_once_its_shift_is_closed(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $done = $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, 'K0000001');
        $this->counts->close_shift($shift, 1, 301000, [], '', '2026-11-02 18:00:00', false);
        $refused = function (callable $act, string $key): void {
            try {
                $act();
                $this->fail('not refused: ' . $key);
            } catch (Wallet_refusal $e) {
                $this->assertSame($key, $e->getMessage());
            }
        };
        $sales = (int) $this->db->value('SELECT COUNT(*) FROM {sales}');
        $refused(fn () => $this->record($wallet, $shift, '2026-11-02 18:01:00', 'cash_in', 50000, 'K0000002'), 'rpos_ewallet_open_first');
        $this->assertSame($sales, (int) $this->db->value('SELECT COUNT(*) FROM {sales}'), 'no fee rung for it');
        $refused(fn () => $this->wallets->void($done['entry_id'], 'late', 1, '2026-11-02 18:02:00', fn () => $this->fail('the fee voided')), 'rpos_ewallet_void_closed');
        $this->assertNull($this->wallets->entry($done['entry_id'])['voided_at']);
    }

    /** Aikido: the Void permission voids a cash-in or cash-out, never the owner's move of money */
    public function test_a_move_of_money_is_never_voided_as_a_service(): void
    {
        $wallet = $this->wallet(100000);
        $shift = $this->counts->open_for(1, 500000, '2026-11-02 08:00:00', 1);
        $move = $this->wallets->move($wallet, ['kind' => 'top_up_drawer', 'amount' => 199000, 'cash' => 200000, 'reference' => 'TOPUP1', 'reason' => ''], $shift, 1, '2026-11-02 09:00:00');
        try {
            $this->wallets->void($move, 'undo', 2, '2026-11-02 09:05:00', fn () => $this->fail('no sale to void'));
            $this->fail('a move voided');
        } catch (Wallet_refusal $e) {
            $this->assertSame('rpos_ewallet_void_service_only', $e->getMessage());
        }
        $this->assertNull($this->wallets->entry($move)['voided_at']);
    }

    public function test_the_wallets_arithmetic_from_its_last_count(): void
    {
        $wallet = $this->wallet(1500000, '2026-11-02 07:58:00');
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 07:59:00', 1);
        $this->sale('2026-11-02 09:00:00', 0, [['GCash', 629500]]);                       // GCash sales
        $this->sale('2026-11-02 09:30:00', 0, [['Cash', 50000]]);
        $this->sale('2026-11-02 10:00:00', 4, [['GCash', -5000]]);                        // a refund by GCash
        $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, 'A1000001');
        $this->record($wallet, $shift, '2026-11-02 09:15:00', 'cash_out', 100000, 'A1000002', Wallet_store::FEE_WALLET); // the ₱20 fee sent with it
        $this->record($wallet, $shift, '2026-11-02 10:02:00', 'cash_in', 50000, 'A1000003');
        $this->record($wallet, $shift, '2026-11-02 11:30:00', 'cash_in', 200000, 'A1000004');
        $this->record($wallet, $shift, '2026-11-02 13:48:00', 'cash_out', 100000, 'A1000005', Wallet_store::FEE_CASH);
        $this->expense('2026-11-02 11:00:00', 125000, 'GCash', (int) $wallet['wallet_id']); // the internet bill, paid from the wallet
        $this->expense('2026-11-02 11:10:00', 99900, 'GCash');                               // the owner's own GCash: no wallet
        $this->wallets->move($wallet, ['kind' => 'transfer_out', 'amount' => 100000, 'cash' => 0, 'reference' => '', 'reason' => 'to the bank'], null, 1, '2026-11-02 14:00:00');
        $lines = $this->wallets->lines($wallet, '2026-11-02 14:30:00');
        $this->assertSame([1500000, 629500, -5000, 2000, 1, 350000, 3, 200000, 2, 125000, 1, -100000], [$lines['opening'], $lines['sales'], $lines['refunds'], $lines['fees'], $lines['fees_n'],
            $lines['cash_in'], $lines['cash_in_n'], $lines['cash_out'], $lines['cash_out_n'], $lines['expenses'], $lines['expenses_n'], $lines['moved']], 'the fee\'s own GCash sale is a fee, not a sale');
        // 15,000 + 6,295 - 50 + 20 + 2,000 - 3,500 - 1,250 - 1,000
        $this->assertSame(1751500, $lines['expected']);
        // the drawer: +3,500 cash-ins - 2,000 cash-outs; the fees paid in cash are in its cash sales
        $closing = $this->counts->closing((array) $this->counts->cashup($shift), '2026-11-02 14:30:00', false);
        $this->assertSame(150000, $closing['wallet_cash']);
        $this->assertSame(50000 + 1000 + 1000 + 2000 + 2000, $closing['cash_sales'], 'the cash sale and the fees paid in cash (not the one sent by GCash)');
        // a count taken: the next lines start from it
        $this->wallets->add_count($wallet, $shift, Wallet_store::CLOSING, 1751500, 1751500, 1, '2026-11-02 14:30:00');
        $after = $this->wallets->lines($wallet, '2026-11-02 15:00:00');
        $this->assertSame([1751500, 0, 0, 1751500], [$after['opening'], $after['sales'], $after['cash_in'], $after['expected']]);
    }

    public function test_the_z_reading_does_not_declare_the_cash_in_money_and_its_short_over_is_the_counts(): void
    {
        $wallet = $this->wallet();
        $bir = new Bir_sales($this->db, ['date_or_time_format' => '', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'cash_decimals' => '2']);
        // a day before #212's entries: its reading
        $before = $this->counts->open_for(1, 200000, '2026-11-01 08:00:00', 1);
        $this->sale('2026-11-01 09:00:00', 0, [['Cash', 50000]]);
        $this->counts->close_shift($before, 1, 250000, [], '', '2026-11-01 18:00:00', false);
        $day_before = Bir_sales::drawer($bir->cashups('2026-11-01'));
        // a cash-in day: ₱1,000.00 + ₱10.00 fee, ₱500.00 + ₱10.00, a cash-out ₱300.00 (fee ₱10.00 in cash)
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->sale('2026-11-02 09:00:00', 0, [['Cash', 50000]]);
        $this->expense('2026-11-02 10:00:00', 25000, 'Cash');
        $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, 'Z0000001');
        $this->record($wallet, $shift, '2026-11-02 10:02:00', 'cash_in', 50000, 'Z0000002');
        $this->record($wallet, $shift, '2026-11-02 11:00:00', 'cash_out', 30000, 'Z0000003', Wallet_store::FEE_CASH);
        // counted exactly: opening 2,000 + 500 sale + 30 fees - 250 expense + 1,500 - 300 net cash-in/out
        $expected = 200000 + 50000 + 3000 - 25000 + 120000;
        $this->assertSame($expected, $this->counts->closing((array) $this->counts->cashup($shift), '2026-11-02 18:00:00', false)['closed_amount_cash']);
        $this->counts->close_shift($shift, 1, $expected, [], '', '2026-11-02 18:00:00', false);
        $z = Bir_sales::drawer($bir->cashups('2026-11-02'));
        $this->assertSame(0, $z['short_over'], 'SHORT/OVER stays true: the cash count is even');
        $this->assertSame($expected - 120000, $z['cash'], 'Cash In Drawer leaves the cash-in / cash-out money out');
        $this->assertSame(25000, $z['withdrawal'], 'Less Withdrawal: the cash expenses only, as before');
        $this->assertSame(50000 + 3000, $z['payments'], 'Payments Received: the sale and the fees (sales), never the amounts');
        // a count short by ₱20.00: the reading says the same
        $this->assertSame($day_before, Bir_sales::drawer($bir->cashups('2026-11-01')), 'a day without entries reads as it did');
        $payments = $bir->payments($bir->sales('2026-11-02', '2026-11-02'));
        $this->assertSame(['Cash' => 53000], $payments, 'the fees are cash payments of sales; the amounts are no payment');
    }

    public function test_a_count_closed_before_never_changes_and_one_closed_with_entries_keeps_them(): void
    {
        $wallet = $this->wallet();
        $old = $this->counts->open_for(1, 100000, '2026-10-31 08:00:00', 1);
        $this->sale('2026-10-31 09:00:00', 0, [['Cash', 40000]]);
        $this->counts->close_shift($old, 1, 140000, [], '', '2026-10-31 18:00:00', false);
        $shown = static fn (Cashup_store $s, int $id): array => $s->reconcile((array) $s->cashup($id), '2026-10-31 18:00:00', false, 140000);
        $before = $shown($this->counts, $old);
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->record($wallet, $shift, '2026-11-02 08:41:00', 'cash_in', 100000, 'C0000001');
        $this->counts->close_shift($shift, 1, 301000, [], '', '2026-11-02 18:00:00', false);
        $this->assertSame($before, $shown(new Cashup_store($this->db), $old), 'a count from before: the same figures, no new line');
        $this->assertFalse($before['wallet_line']);
        $closed = (new Cashup_store($this->db))->reconcile((array) $this->counts->cashup($shift), '2026-11-02 18:00:00', false, 301000);
        $this->assertSame([100000, 0], [$closed['wallet_cash'], $closed['short_over']], 'its entries stay its own (even with the switch off)');
    }

    public function test_an_expense_paid_from_a_wallet_comes_off_the_wallet_never_the_drawer(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->expense('2026-11-02 10:00:00', 125000, 'GCash', (int) $wallet['wallet_id']);
        $this->assertSame(1500000 - 125000, $this->wallets->expected($wallet, '2026-11-02 12:00:00'));
        $this->assertSame(200000, $this->counts->closing((array) $this->counts->cashup($shift), '2026-11-02 12:00:00', false)['closed_amount_cash']);
    }

    public function test_the_owners_moves_and_the_fund_in_fee(): void
    {
        $wallet = $this->wallet(100000);
        $shift = $this->counts->open_for(1, 500000, '2026-11-02 08:00:00', 1);
        // ₱2,000.00 taken from the drawer, ₱1,990.00 reached the wallet (₱10.00 fund-in fee)
        $this->wallets->move($wallet, ['kind' => 'top_up_drawer', 'amount' => 199000, 'cash' => 200000, 'reference' => 'TOPUP1', 'reason' => ''], $shift, 1, '2026-11-02 09:00:00');
        $this->wallets->move($wallet, ['kind' => 'adjust', 'amount' => -1500, 'cash' => 0, 'reference' => '', 'reason' => 'GCash withholding (RR 16-2023)'], null, 1, '2026-11-02 09:30:00');
        $this->assertSame(100000 + 199000 - 1500, $this->wallets->expected($wallet, '2026-11-02 10:00:00'));
        $this->assertSame(-200000, $this->counts->closing((array) $this->counts->cashup($shift), '2026-11-02 10:00:00', false)['wallet_cash']);
        $day = $this->wallets->days([(int) $wallet['wallet_id']], '2026-11-02', '2026-11-02')[0];
        $this->assertSame([1000, 197500], [$day['fund_in'], $day['moved']]);
    }

    public function test_counts_keep_their_expected_figure_and_an_off_closing_is_said(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->wallets->add_count($wallet, $shift, Wallet_store::OPENING, 1500000, 1500000, 1, '2026-11-02 08:00:00');
        $this->wallets->add_count($wallet, $shift, Wallet_store::CLOSING, 1498000, 1500000, 1, '2026-11-02 18:00:00', 'customer sent short');
        $this->assertSame(-2000, $this->wallets->closing_off($shift));
        $this->assertNull($this->wallets->closing_off($shift + 99));
        $kept = $this->wallets->counts_of($shift);
        $this->assertSame(['opening', 'closing'], array_keys($kept[(int) $wallet['wallet_id']]));
        $this->assertSame('customer sent short', $kept[(int) $wallet['wallet_id']]['closing']['remark']);
        $day = $this->wallets->days([(int) $wallet['wallet_id']], '2026-11-02', '2026-11-02')[0];
        $this->assertSame([1500000, 1498000, -2000, 1, 1], [$day['opening'], $day['closing'], $day['off'], $day['counts'], $day['counts_off']]);
    }

    public function test_settings_wallet_form_in_three_steps(): void
    {
        $locations = [1 => 'Lacson', 2 => 'Mandalagan'];
        $none = static fn (): bool => false;
        $values = Wallet_rules::values(null, $locations);
        $this->assertSame(['gcash', '1', '1', '2', '10'], [$values['provider'], $values['location_id'], $values['cash_in_percent'], $values['cash_out_percent'], $values['cash_in_minimum']]);
        $post = ['provider' => 'maya', 'location_id' => '2', 'name' => '', 'number_last4' => '5502', 'takes_sales' => '1', 'partner_outlet' => '1', 'fee_editable' => '0', 'service_slip' => '1',
            'cash_in_on' => '1', 'cash_in_mode' => 'step', 'cash_in_step_fee' => '10', 'cash_in_step_per' => '500', 'cash_in_percent' => '1', 'cash_in_minimum' => '10',
            'cash_out_on' => '0', 'cash_out_mode' => 'percent', 'cash_out_percent' => '2', 'cash_out_minimum' => '10', 'cash_out_fee_paid' => 'wallet', 'start' => '4,200.00'];
        $parsed = Wallet_rules::parse($post, $locations, null, 'start', $none);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['Mandalagan Maya', 'Maya', 2, '5502', 1, 0, 420000], [$parsed['wallet']['name'], $parsed['wallet']['payment_type'], $parsed['wallet']['location_id'],
            $parsed['wallet']['number_last4'], $parsed['wallet']['takes_sales'], $parsed['wallet']['fee_editable'], $parsed['start']]);
        $this->assertSame(['step', 1000, 50000, false], [$parsed['wallet']['services']['cash_in']['mode'], $parsed['wallet']['services']['cash_in']['step_fee'], $parsed['wallet']['services']['cash_in']['step_per'],
            $parsed['wallet']['services']['cash_out']['on']]);
        // what each step refuses
        $bad = Wallet_rules::parse(['number_last4' => '12', 'location_id' => '9'] + $post, $locations, null, 'wallet', $none);
        $this->assertSame(['location_id', 'number_last4'], array_keys($bad['errors']));
        $taken = Wallet_rules::parse($post, $locations, null, 'wallet', static fn (int $l, string $t): bool => $l === 2 && $t === 'Maya');
        $this->assertSame(['takes_sales' => ['rpos_ewallet_set_takes_taken', ['Maya']]], $taken['errors']);
        $fees = Wallet_rules::parse(['cash_in_step_per' => '0', 'cash_out_on' => '1', 'cash_out_percent' => 'two'] + $post, $locations, null, 'services', $none);
        $this->assertSame(['cash_in_step_per', 'cash_out_percent'], array_keys($fees['errors']));
        $this->assertSame('services', Wallet_rules::step_of('cash_out_percent'));
        $this->assertArrayHasKey('start', Wallet_rules::parse(['start' => ''] + $post, $locations, null, 'start', $none)['errors']);
        $this->assertArrayNotHasKey('start', Wallet_rules::parse(['start' => ''] + $post, $locations, ['wallet_id' => 3, 'services' => Wallet_store::default_services()], 'start', $none)['errors'], 'an edit has no start');
    }

    public function test_the_fee_items_are_kept_out_of_the_registers_tiles(): void
    {
        $this->wallet();
        $ids = Wallet_store::item_ids($this->db);
        $this->assertCount(2, $ids);
        $tiles = new Sales_tiles($this->db, 1);
        $this->assertNotContains('E-wallet services', $tiles->categories());
        $shown = array_column($tiles->page('all', '', '', 1)['tiles'], 'item_id');
        $this->assertSame([], array_values(array_intersect($ids, $shown)));
        $this->assertSame([], array_column($tiles->page('', '', 'E-wallet', 1)['tiles'], 'item_id'), 'the search finds none');
    }

    public function test_the_activity_of_a_wallet_its_entries_moves_counts_and_a_fee_changed_for_one_customer(): void
    {
        $wallet = $this->wallet();
        $shift = $this->counts->open_for(1, 200000, '2026-11-02 08:00:00', 1);
        $this->record($wallet, $shift, '2026-11-02 09:00:00', 'cash_in', 100000, 'L0000001', Wallet_store::FEE_CASH, 500);
        $this->wallets->archive((int) $wallet['wallet_id'], true, 1);
        $this->wallets->archive((int) $wallet['wallet_id'], false, 1);
        $this->assertSame(['wallet.created', 'item.created', 'item.created', 'wallet.entry', 'wallet.fee_changed', 'wallet.archived', 'wallet.restored'],
            array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE action LIKE 'wallet.%' OR (action = 'item.created') ORDER BY activity_id"), 'action'));
        $this->assertSame(500, (int) $this->db->value("SELECT fee FROM {rpos_wallet_entries} WHERE reference = 'L0000001'"), 'the cashier\'s fee, logged');
    }
}

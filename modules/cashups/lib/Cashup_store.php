<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';
require_once __DIR__ . '/Cashup_rules.php';
require_once __DIR__ . '/Wallet_store.php';
require_once __DIR__ . '/Cash_moves.php';

/**
 * The cash-up reads and writes and the figures filled in when a cash-up is closed
 * (Cashups::view), on the shop's file. Every write is one Db::transaction(); deleting marks the cash-up deleted.
 *
 * Closing (Cashups::view, an open cash-up: all four closed amounts 0): the close date becomes now, and
 *   Closed Cash = Open Cash + In/Out Cash
 *               + the Cash payments of the completed sales, returns and invoices since the open date
 *                 (reports/Summary_payments: SUM(payment_amount - cash_refund) of the payment type exactly "Cash";
 *                 GCash, Cash Adjustment and gift cards are not Cash there)
 *               - every expense not deleted paid in cash: the payment type exactly "Cash" (#211; owner, 2026-11-02:
 *                 "only real cash expenses come off the drawer"; Payment::CASH, the register's and the expense form's
 *                 stored type, never a translated label; the column ignores case), over the same days. A count CLOSED
 *                 before #211 keeps the rule it was closed with: every type CONTAINING "Cash" (Expense::
 *                 get_payments_summary with only_cash, a LIKE, so GCash came off too): see cash_rule()
 *   Dues   = the Due payments;   Cards = the Debit Card and Credit Card payments;   Checks = the Check payments
 *   Total  = Closed Cash - Open Cash - In/Out Cash + Dues + Cards + Checks (Cashups::_calculate_total)
 * With the shop's date_or_time_format off (the usual), "since the open date" is whole days: DATE(sale_time) and
 * DATE(expense date) from the open DAY to today; with it on, sale_time / date between the open moment and now.
 * The sales' payments are summed as stored (centavos), so the figures equal the golden figures for the same day. (core/Pos
 * Takings works one sale at a time and the Daily Sales summary takes every completed sale; the cash-up takes only
 * the POS, invoice and return sales, as reports/Summary_payments does, so it has its own sum.)
 *
 * The opening cash before selling and the close's reconcile (#94): open_count() / open_for() (the register's card and
 * Cash count's "I-verify ang opening cash"), reconcile() (closing()'s arithmetic told line by line, SHORT / OVER, the
 * other payments), and the count by denomination (count(), save_counted(): rpos_cash_counts, migrations/0013).
 *
 * Shifts (#110; owner, 2026-10-25: "isang button para sa pag verify ng opening cash - shift 1 ... closing cash - shift
 * 1. ganun den para sa shift 2."): the shop's drawer has one shift open at a time. A cash count opened as a shift
 * (open_for) has a row in rpos_cash_shifts (migrations/0018); its number is its place among the day's cash counts
 * (day_shifts: the first opened is Shift 1, the next Shift 2; no clock rules), and close_shift() verifies its closing
 * cash. A shift's drawer is worked out between its own opening and closing moments, whatever the shop's date setting,
 * so Shift 2 never counts Shift 1's sales (closing() / reconcile(), and so the BIR readings too); a cash count without
 * a shift row (one saved before shifts existed) keeps its whole-day arithmetic exactly.
 *
 * Branches (#165; found seeding the demo, #164; owner's dialog 2026-10-29: "One count per branch"): in a shop with two
 * branches or more (archived ones not counted) each branch's drawer has its own shifts. A shift keeps the branch it
 * was opened at (rpos_cash_shifts.location_id, migrations/0024); open_count(), open_for() and day_shifts() take the
 * branch, so the second branch's cashier opens their own Shift 1 while the first branch's is open, and a shift's
 * drawer counts only its branch's sales (a sale is at the branch of its lines). Expenses have a branch since #211, but
 * it says whose cost the expense is (the reports' Net profit), not which drawer paid it: until the drawer / wallet
 * study is decided (#168, "Paid from"), a branch's drawer still pays the cash expenses its own cashier records (the one
 * who opened it), whatever their branch. A count from before (no branch, 0) belongs to every branch, as it did. A
 * one-branch shop works exactly as before.
 *
 * Which expenses a count takes off (#211; owner's dialog 2026-11-02: past, closed counts must not change): only the
 * real cash ones (CASH_ONLY) for a count still open, a new one, or one closed from #211 on (its rpos_cash_rules row,
 * migrations/0038, written in the same transaction as its closing); a count closed before keeps every type containing
 * "Cash" (ANY_CASH). The rule is read from the count as it is stored, never from the figures a form sends.
 *
 * Cash-in and cash-out (#212; owner's dialog 2026-11-02): a shift's e-wallet entries move its drawer (wallet_cash: the
 * cash-ins' amounts in, the cash-outs' out, the cash of the owner's top-ups and wallet-to-drawer moves; voided ones left
 * out; Wallet_store::drawer_cash), so a cash-in no longer makes the drawer look OVER. Their fees are sales, already in
 * the Cash sales. A count with no entry (every count before #212, every count of a shop that never turned e-wallets on)
 * has 0 there: its figures are exactly as they were. The X / Z-Reading leaves this money out of its Cash In Drawer
 * (Bir_sales::drawer: "not declared"), so its SHORT/OVER is the count's.
 */
final class Cashup_store
{
    /** reports/Summary_payments with sale_type 'complete': POS, invoice and return sales, completed */
    private const SALE_TYPES = [0, 1, 4];
    /** the payment type GCash is saved as (the register's payment options, cashgcash) */
    public const GCASH = 'GCash';

    /** #211: the expenses paid in cash, the payment type exactly Cash (a count open now, or closed from #211 on) */
    public const CASH_ONLY = 'cash';
    /** before #211: every expense whose payment type contains "Cash" (GCash too): the counts closed before keep it */
    public const ANY_CASH = 'any_cash';

    /** @var array<int, string> each cash count's rule read so far (cash_rule) */
    private array $rules = [];

    /** @var array<int, ?array> the shift rows read so far, by cash count */
    private array $shifts = [];

    /** how many branches the shop has (not archived), read once */
    private ?int $branches = null;

    private ?Wallet_store $wallet_store = null;
    private ?Cash_moves $moves_store = null;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Cashup::get_info(): the cash-up (deleted or not) with the two employees' names, or null */
    public function cashup(int $cashup_id): ?array
    {
        return $this->db->row(
            'SELECT c.*, o.first_name AS open_first_name, o.last_name AS open_last_name, x.first_name AS close_first_name, x.last_name AS close_last_name
             FROM {cash_up} c
             LEFT JOIN {people} o ON o.person_id = c.open_employee_id
             LEFT JOIN {people} x ON x.person_id = c.close_employee_id
             WHERE c.cashup_id = :id',
            ['id' => $cashup_id]
        );
    }

    /** Cashups::view: a saved cash-up whose four closed amounts are all 0 is being closed */
    public static function is_open(array $cashup): bool
    {
        return (int) $cashup['closed_amount_cash'] === 0 && (int) $cashup['closed_amount_due'] === 0
            && (int) $cashup['closed_amount_card'] === 0 && (int) $cashup['closed_amount_check'] === 0;
    }

    /**
     * The figures the close form starts with (see the class comment)
     * @param string $now 'Y-m-d H:i:s', the shop's time
     * @param bool $date_and_time the shop's date_or_time_format
     * @return array{close_date: string, closed_amount_cash: int, closed_amount_due: int, closed_amount_card: int, closed_amount_check: int, closed_amount_total: int, cash_sales: int, cash_expenses: int, wallet_cash: int}
     */
    public function closing(array $cashup, string $now, bool $date_and_time): array
    {
        $date_and_time = $this->moments($cashup, $date_and_time);
        $open = (int) $cashup['open_amount_cash'];
        $transfer = (int) $cashup['transfer_amount_cash'];
        $from = (string) $cashup['open_date'];
        $branch = $this->branch($cashup);
        [$after, $until] = $this->sale_bounds($cashup, $date_and_time);
        $payments = $this->payments($from, $now, $date_and_time, null, $branch, $after, $until);
        $cash_sales = $payments[\Radiance\Pos\Payment::CASH] ?? 0;
        $cash_expenses = $this->cash_expenses($from, $now, $date_and_time, $branch > 0 ? (int) $cashup['open_employee_id'] : null, $this->cash_rule($cashup));
        // #212: the shift's cash-ins and cash-outs (0 for a count without any)
        $wallet_cash = $this->wallets()->drawer_cash((int) ($cashup['cashup_id'] ?? 0));
        // #249: the drawer's own cash put in or taken out during the shift, move by move from the register
        $moves = $this->moves()->total((int) ($cashup['cashup_id'] ?? 0));
        $cash = $open + $transfer + $moves + $cash_sales - $cash_expenses + $wallet_cash;
        $due = $payments[\Radiance\Pos\Payment::DUE] ?? 0;
        $card = ($payments['Debit Card'] ?? 0) + ($payments['Credit Card'] ?? 0);
        $check = $payments['Check'] ?? 0;

        return [
            'close_date' => $now,
            'closed_amount_cash' => $cash,
            'closed_amount_due' => $due,
            'closed_amount_card' => $card,
            'closed_amount_check' => $check,
            'closed_amount_total' => Cashup_rules::total($open, $transfer, $cash, $due, $card, $check),
            'cash_sales' => $cash_sales,
            'cash_expenses' => $cash_expenses,
            'wallet_cash' => $wallet_cash,
            'cash_moves' => $moves,
        ];
    }

    /** The drawer's own cash moves on the same file (#249) */
    public function moves(): Cash_moves
    {
        return $this->moves_store ??= new Cash_moves($this->db);
    }

    /**
     * The sales a shift's window takes, by id, at its two ends (#248): a sale rung in the second a shift closed and the
     * next one opened belongs to the one it was rung in. The previous shift (an earlier one: the PM's review of 2026-11-08) at
     * the same drawer that closed in the second
     * this one opened kept its last sale (close_shift): this one takes only those after it; a closed shift takes those up
     * to its own last sale. [0, 0]: no bound (whole days, a shift closed before migrations/0042, or a file without it)
     * @return array{0: int, 1: int} after, until
     */
    private function sale_bounds(array $cashup, bool $date_and_time): array
    {
        $id = (int) ($cashup['cashup_id'] ?? 0);
        $shift = $id > 0 && $date_and_time ? $this->shift($id) : null;
        if ($shift === null || !array_key_exists('last_sale_id', $shift)) {
            return [0, 0];
        }
        $before = $this->db->value('SELECT last_sale_id FROM {rpos_cash_shifts} WHERE closed_at = :opened AND location_id = :loc AND cashup_id < :id ORDER BY cashup_id DESC LIMIT 1',
            ['opened' => (string) $shift['opened_at'], 'loc' => (int) ($shift['location_id'] ?? 0), 'id' => $id]);

        return [(int) ($before ?? 0), (string) $shift['closed_at'] !== '' ? (int) $shift['last_sale_id'] : 0];
    }

    /** The e-wallets' store on the same file (#212) */
    public function wallets(): Wallet_store
    {
        return $this->wallet_store ??= new Wallet_store($this->db);
    }

    /**
     * What the drawer should hold, worked out with closing()'s own arithmetic and told line by line (#94: the close
     * screen, the slip, the list's SHORT / OVER), from the cash count's open date to $to:
     *   expected = Open Cash + cash sales - cash refunds + In/Out Cash - cash expenses (+/- cash-in and cash-out, #212)
     *              (= closing()'s Closed Cash)
     * cash sales are the Cash payments of the POS sales and invoices, cash refunds the Cash given back on returns (so
     * sales - refunds is closing()'s cash_sales); the other payments are every other type as recorded (cards, GCash,
     * gift cards as one line, Withholding Tax, Due, ...), never in the drawer. $counted: the cash counted (Closed
     * Cash), null while not counted; short_over = counted - expected (below 0 short, above 0 over), null then too.
     * GCash (#166): the shift's GCash payments (gcash_expected, refunds taken off) against what the cashier read from
     * the GCash app ($gcash: null while not typed; gcash_short_over the same way)
     * @param array{open_date: string, open_amount_cash: int|string, transfer_amount_cash: int|string} $cashup
     * wallet_cash (#212): the shift's cash-in and cash-out (net cash); wallet_line: whether the drawer shows that line (a
     * shift with an entry, voided or not)
     * @return array{opening: int, transfer: int, cash_sales: int, cash_refunds: int, cash_expenses: int, wallet_cash: int, wallet_line: bool, expected: int, counted: ?int, short_over: ?int, other: array<string, int>, gcash_expected: int, gcash_counted: ?int, gcash_short_over: ?int}
     */
    public function reconcile(array $cashup, string $to, bool $date_and_time, ?int $counted, ?int $gcash = null): array
    {
        $closing = $this->closing($cashup, $to, $date_and_time);
        $date_and_time = $this->moments($cashup, $date_and_time);
        $from = (string) $cashup['open_date'];
        $branch = $this->branch($cashup);
        [$after, $until] = $this->sale_bounds($cashup, $date_and_time);
        $returns = $this->payments($from, $to, $date_and_time, [4], $branch, $after, $until)[\Radiance\Pos\Payment::CASH] ?? 0;
        $other = [];
        foreach ($this->payments($from, $to, $date_and_time, null, $branch, $after, $until) as $type => $amount) {
            if ($type === \Radiance\Pos\Payment::CASH) {
                continue;
            }
            // a gift card payment is saved as "Gift Card:<number>": one line for all gift cards (Bir_sales::payments)
            $type = str_starts_with($type, \Radiance\Pos\Payment::GIFT_CARD) ? \Radiance\Pos\Payment::GIFT_CARD : $type;
            $other[$type] = ($other[$type] ?? 0) + $amount;
        }

        return [
            'opening' => (int) $cashup['open_amount_cash'],
            'transfer' => (int) $cashup['transfer_amount_cash'],
            'cash_sales' => $closing['cash_sales'] - $returns,
            'cash_refunds' => -$returns,
            'cash_expenses' => $closing['cash_expenses'],
            'wallet_cash' => $closing['wallet_cash'],
            'wallet_line' => $closing['wallet_cash'] !== 0 || $this->wallets()->has_entries((int) ($cashup['cashup_id'] ?? 0)),
            // #249: the drawer's own cash in / out, a line once the shift has a move (voided or not)
            'cash_moves' => $closing['cash_moves'],
            'moves' => $this->moves()->list((int) ($cashup['cashup_id'] ?? 0)),
            'expected' => $closing['closed_amount_cash'],
            'counted' => $counted,
            'short_over' => $counted === null ? null : $counted - $closing['closed_amount_cash'],
            'other' => $other,
            'gcash_expected' => $other[self::GCASH] ?? 0,
            'gcash_counted' => $gcash,
            'gcash_short_over' => $gcash === null ? null : $gcash - ($other[self::GCASH] ?? 0),
        ];
    }

    /** The GCash a closed shift's cashier read from the app (#166), null when it was not asked */
    public function gcash_counted(int $cashup_id): ?int
    {
        $value = $this->shift($cashup_id)['gcash_counted'] ?? null;

        return $value === null ? null : (int) $value;
    }

    /**
     * The cash count open now (not deleted, not closed: still_open()), the latest; the shop's when $person_id is null
     * (the shift in progress, #110: one at a time), else only one $person_id opened; at $location's drawer only (#165,
     * a shop with two branches or more; null: any). The register asks for the opening cash while its branch has none
     * open (#94, #110).
     */
    public function open_count(?int $person_id = null, ?int $location = null): ?array
    {
        $params = $person_id !== null ? ['person' => $person_id] : [];
        $rows = $this->db->select(
            'SELECT c.*, o.first_name AS open_first_name, o.last_name AS open_last_name FROM {cash_up} c LEFT JOIN {people} o ON o.person_id = c.open_employee_id
             WHERE c.deleted = 0' . ($person_id !== null ? ' AND c.open_employee_id = :person' : '') . ' AND c.closed_amount_cash = 0 AND c.closed_amount_due = 0
             AND c.closed_amount_card = 0 AND c.closed_amount_check = 0' . $this->at_branch('c', $location, $params) . ' ORDER BY c.open_date DESC, c.cashup_id DESC LIMIT 50',
            $params
        );
        foreach ($rows as $row) {
            if ($this->still_open($row)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The shift's opening (#94 the register's card, #110 Cash count's "I-verify ang opening cash"): a cash count opened
     * now by $person_id with $amount as its Open Cash, the row the Cash count screen saves for a new one (opened and
     * "closed" now by them, every other amount 0.00, Total = - Open Cash, no notes, no description), and its shift row.
     * In one transaction that looks first: while the drawer has a cash count open (a second tap, another tab, another
     * cashier) that one is kept and nothing is added. $location: the branch whose drawer it is (#165: the register's
     * branch; kept with the shift, 0 when not known); with two branches or more each has its own.
     * @param string $now 'Y-m-d H:i:s', the shop's time
     * @return int the cash count's id
     */
    public function open_for(int $person_id, int $amount, string $now, ?int $location = null): int
    {
        return $this->db->transaction(function (object $db) use ($person_id, $amount, $now, $location): int {
            $open = $this->open_count(null, $location);
            if ($open !== null) {
                return (int) $open['cashup_id'];
            }
            $id = $db->insert('cash_up', self::opening_row($person_id, $amount, $now));
            $db->insert('rpos_cash_shifts', ['cashup_id' => $id, 'opened_at' => $now, 'closed_at' => '', 'closed_by' => 0, 'location_id' => max(0, (int) $location)]);
            unset($this->shifts[$id]);
            \Radiance\Activity::log($db, 'cashup.opened', 'cash_up', $id, \Radiance\Money::format($amount), null, ['open_amount_cash' => $amount], $person_id);

            return $id;
        });
    }

    /**
     * Verify a shift's closing cash (#110): the cash counted (the total, or its count by denomination, kept in
     * rpos_cash_counts), the close now by $person_id, Dues / Cards / Checks as recorded (closing(), the shift's own
     * window), Total worked out, the remark (when given) as Description with Notes ticked, the shift closed. In one
     * transaction, only while the count is still open.
     * @param array<int, int> $pieces denomination in centavos => how many ([] when the total was typed)
     * @param int|null $gcash the GCash received as read from the GCash app (#166), null when it was not asked
     * @return array{ok: bool, error: ?string, shift: int}
     */
    public function close_shift(int $cashup_id, int $person_id, int $counted, array $pieces, string $remark, string $now, bool $date_and_time, ?int $gcash = null): array
    {
        return $this->db->transaction(function (object $db) use ($cashup_id, $person_id, $counted, $pieces, $remark, $now, $date_and_time, $gcash): array {
            $cashup = $this->cashup($cashup_id);
            if ($cashup === null || (int) $cashup['deleted'] !== 0) {
                return ['ok' => false, 'error' => 'cashups_no_cashups_to_display', 'shift' => 0];
            }
            $shift = $this->shift_number($cashup);
            if (!$this->still_open($cashup)) {
                return ['ok' => false, 'error' => 'rpos_cashups_already_closed', 'shift' => $shift];
            }
            $closing = $this->closing($cashup, $now, $date_and_time);
            $open = (int) $cashup['open_amount_cash'];
            $transfer = (int) $cashup['transfer_amount_cash'];
            $remark = trim($remark);
            $row = [
                'close_date' => $now,
                'close_employee_id' => $person_id,
                'closed_amount_cash' => $counted,
                'closed_amount_due' => $closing['closed_amount_due'],
                'closed_amount_card' => $closing['closed_amount_card'],
                'closed_amount_check' => $closing['closed_amount_check'],
                'closed_amount_total' => Cashup_rules::total($open, $transfer, $counted, $closing['closed_amount_due'], $closing['closed_amount_card'], $closing['closed_amount_check']),
                'description' => $remark !== '' ? $remark : (string) $cashup['description'],
                'note' => $remark !== '' ? 1 : (int) $cashup['note'],
            ];
            $db->update('cash_up', $row, 'cashup_id = :id', ['id' => $cashup_id]);
            // the activity log (#97): the shift's closing cash verified
            [$was, $now_is] = \Radiance\Activity::changed($cashup, $row, array_keys($row));
            \Radiance\Activity::log($db, 'cashup.closed', 'cash_up', $cashup_id, 'Shift ' . $shift . ' · ' . \Radiance\Money::format($counted), $was, $now_is, $person_id);
            $this->short_over_alert($cashup_id, $shift, $counted - (int) $closing['closed_amount_cash'], $person_id, $remark, $now);
            if ($this->shift($cashup_id) !== null) {
                $db->exec('UPDATE {rpos_cash_shifts} SET closed_at = :at, closed_by = :by, gcash_counted = :gcash WHERE cashup_id = :id', ['at' => $now, 'by' => $person_id, 'gcash' => $gcash, 'id' => $cashup_id]);
                // #248: the last sale this shift took in, so one opened in the same second takes only those after it
                if (array_key_exists('last_sale_id', (array) $this->shift($cashup_id))) {
                    $db->exec('UPDATE {rpos_cash_shifts} SET last_sale_id = (SELECT COALESCE(MAX(sale_id), 0) FROM {sales} WHERE sale_time <= :at) WHERE cashup_id = :id', ['at' => $now, 'id' => $cashup_id]);
                }
                unset($this->shifts[$cashup_id]);
            }
            $db->exec('DELETE FROM {rpos_cash_counts} WHERE cashup_id = :id', ['id' => $cashup_id]);
            if ($pieces !== []) {
                $db->insert('rpos_cash_counts', [
                    'cashup_id' => $cashup_id,
                    'denominations' => (string) json_encode(array_map('intval', $pieces), JSON_FORCE_OBJECT),
                    'counted' => Cashup_rules::denominations_total($pieces),
                    'employee_id' => $person_id,
                    'counted_at' => $now,
                ]);
            }
            // #211: closed with the cash expenses only, kept with the count so its figures read the same later
            $this->keep_rule($cashup_id, $now);

            return ['ok' => true, 'error' => null, 'shift' => $shift];
        });
    }

    /**
     * The phone alert of a drawer closed short or over (#175, core/Push): "Lacson closing: short ₱120.00", "Shift 2,
     * counted by Rose · remark", to the people with Reports, not the one who counted; in the close's own transaction
     */
    private function short_over_alert(int $cashup_id, int $shift, int $difference, int $person_id, string $remark, string $now): void
    {
        if ($difference === 0) {
            return;
        }
        $to = \Radiance\Push::with_grant($this->db, 'reports', [$person_id]);
        if ($to === []) {
            return;
        }
        $location = (int) ($this->shift($cashup_id)['location_id'] ?? 0);
        // a shift from before cash counts had branches (#165): the shop's name
        $branch = (string) ($this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l', ['l' => $location]) ?? '') ?: \Radiance\AppConfig::get('company', '');
        $who = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $person_id]);
        $name = trim((string) ($who['first_name'] ?? '') . ' ' . (string) ($who['last_name'] ?? ''));
        $kind = $difference < 0 ? 'cash_short' : 'cash_over';
        \Radiance\Push::add($this->db, $to, $kind, static fn (string $l): array => [
            \Radiance\Lang::in($l, 'rpos_push', $difference < 0 ? 'rpos_push_short_title' : 'rpos_push_over_title', $branch, \Radiance\Money::format(abs($difference))),
            $remark !== '' ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_cash_body_remark', (string) $shift, $name, $remark) : \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_cash_body', (string) $shift, $name),
        ], 'cashups', $kind . '-' . $cashup_id, $now);
    }

    /**
     * The day's cash counts (not deleted), in the order they were opened, each with its shift number (the first is
     * Shift 1, #110), whether it is still open, and who opened and closed it
     * @param string $day 'Y-m-d'
     * @return list<array<string, mixed>>
     */
    public function day_shifts(string $day, ?int $location = null): array
    {
        $params = ['from' => $day . ' 00:00:00', 'to' => (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
        $rows = $this->db->select(
            'SELECT c.*, o.first_name AS open_first_name, o.last_name AS open_last_name, x.first_name AS close_first_name, x.last_name AS close_last_name
             FROM {cash_up} c
             LEFT JOIN {people} o ON o.person_id = c.open_employee_id
             LEFT JOIN {people} x ON x.person_id = c.close_employee_id
             WHERE c.deleted = 0 AND c.open_date >= :from AND c.open_date < :to' . $this->at_branch('c', $location, $params) . ' ORDER BY c.open_date, c.cashup_id',
            $params
        );
        foreach ($rows as $i => &$row) {
            $row['shift'] = $i + 1;
            $row['open'] = $this->still_open($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * A cash count's shift number: its place among its day's cash counts (not deleted), by when they were opened; with
     * two branches or more, among its own branch's (#165)
     */
    public function shift_number(array $cashup): int
    {
        $branch = $this->branch($cashup);
        foreach ($this->day_shifts(substr((string) $cashup['open_date'], 0, 10), $branch > 0 ? $branch : null) as $row) {
            if ((int) $row['cashup_id'] === (int) $cashup['cashup_id']) {
                return (int) $row['shift'];
            }
        }

        return 0;
    }

    /**
     * Whether a saved cash count is still open: its four closed amounts all 0, and for a shift its
     * closing cash not verified yet (so a drawer closed at 0.00 is closed)
     */
    public function still_open(array $cashup): bool
    {
        $shift = isset($cashup['cashup_id']) ? $this->shift((int) $cashup['cashup_id']) : null;

        return self::is_open($cashup) && ($shift === null || (string) $shift['closed_at'] === '');
    }

    /** The shift row of a cash count (rpos_cash_shifts, migrations/0018), null for a cash count from before */
    public function shift(int $cashup_id): ?array
    {
        if (!array_key_exists($cashup_id, $this->shifts)) {
            try {
                $this->shifts[$cashup_id] = $this->db->row('SELECT * FROM {rpos_cash_shifts} WHERE cashup_id = :id', ['id' => $cashup_id]);
            } catch (\PDOException $e) {
                // a shop file the release's migrations have not reached yet: it has no shifts
                $this->shifts[$cashup_id] = null;
            }
        }

        return $this->shifts[$cashup_id];
    }

    /** Whether each branch has its own drawer (#165): the shop has two branches or more, archived ones not counted */
    public function per_branch(): bool
    {
        return ($this->branches ??= (int) $this->db->value('SELECT COUNT(*) FROM {stock_locations} WHERE deleted = 0')) > 1;
    }

    /** The branch whose drawer a cash count is (#165): its shift's, 0 for the shop's (one branch, or a count from before) */
    public function branch(array $cashup): int
    {
        if (!$this->per_branch() || !isset($cashup['cashup_id'])) {
            return 0;
        }

        return (int) ($this->shift((int) $cashup['cashup_id'])['location_id'] ?? 0);
    }

    /** SQL: only the cash counts of $location's drawer (#165): its own and the shop's (0); '' for any */
    private function at_branch(string $alias, ?int $location, array &$params): string
    {
        if ($location === null || $location <= 0 || !$this->per_branch()) {
            return '';
        }
        $params['branch'] = $location;

        return " AND COALESCE((SELECT s.location_id FROM {rpos_cash_shifts} s WHERE s.cashup_id = $alias.cashup_id), 0) IN (0, :branch)";
    }

    /** closing()'s range: a shift's own moments (#110), else the shop's setting (whole days unless date and time) */
    private function moments(array $cashup, bool $date_and_time): bool
    {
        return $date_and_time || (isset($cashup['cashup_id']) && (int) $cashup['cashup_id'] > 0 && $this->shift((int) $cashup['cashup_id']) !== null);
    }

    /** The row of a new cash count as the Cash count screen saves it (Cashup_rules::parse of its new form) */
    public static function opening_row(int $person_id, int $amount, string $now): array
    {
        return [
            'open_date' => $now, 'close_date' => $now, 'open_amount_cash' => $amount, 'transfer_amount_cash' => 0,
            'closed_amount_cash' => 0, 'closed_amount_due' => 0, 'closed_amount_card' => 0, 'closed_amount_check' => 0,
            'closed_amount_total' => Cashup_rules::total($amount, 0, 0, 0, 0, 0),
            'open_employee_id' => $person_id, 'close_employee_id' => $person_id, 'note' => 0, 'description' => '', 'deleted' => 0,
        ];
    }

    /**
     * The count by denomination saved with a cash count (rpos_cash_counts, migrations/0013), or null
     * @return array{denominations: array<int, int>, counted: int, employee_id: int, counted_at: string}|null
     */
    public function count(int $cashup_id): ?array
    {
        $row = $this->db->row('SELECT * FROM {rpos_cash_counts} WHERE cashup_id = :id', ['id' => $cashup_id]);
        if ($row === null) {
            return null;
        }
        $denominations = [];
        foreach ((array) json_decode((string) $row['denominations'], true) as $value => $pieces) {
            if (is_numeric($value) && is_int($pieces)) {
                $denominations[(int) $value] = $pieces;
            }
        }

        return ['denominations' => $denominations, 'counted' => (int) $row['counted'], 'employee_id' => (int) $row['employee_id'], 'counted_at' => (string) $row['counted_at']];
    }

    /**
     * Cashup::save() with the count by denomination (#94), in one transaction: $denominations null leaves the stored
     * count as it is, [] removes it (the count was cleared), else it is written (denomination in centavos => how many)
     * @return int the cash count's id
     */
    public function save_counted(?int $cashup_id, array $cashup, ?array $denominations, int $employee_id, string $now): int
    {
        return $this->db->transaction(function (object $db) use ($cashup_id, $cashup, $denominations, $employee_id, $now): int {
            $before = $cashup_id !== null ? $this->cashup($cashup_id) : null;
            $was_open = $before === null || $this->still_open($before);
            $id = $this->save($cashup_id, $cashup);
            // a shift closed through the full form is closed as a shift too (#110)
            $shift = $this->shift($id);
            if ($shift !== null && (string) $shift['closed_at'] === '' && !self::is_open($cashup)) {
                $db->exec('UPDATE {rpos_cash_shifts} SET closed_at = :at, closed_by = :by WHERE cashup_id = :id', ['at' => $now, 'by' => $employee_id, 'id' => $id]);
                unset($this->shifts[$id]);
            }
            // #211: a count closed now (or saved closed) took off the cash expenses only; a count closed before keeps its rule
            $saved = $this->cashup($id);
            if ($was_open && $saved !== null && !$this->still_open($saved)) {
                $this->keep_rule($id, $now);
            }
            if ($denominations !== null) {
                $db->exec('DELETE FROM {rpos_cash_counts} WHERE cashup_id = :id', ['id' => $id]);
                if ($denominations !== []) {
                    $db->insert('rpos_cash_counts', [
                        'cashup_id' => $id,
                        'denominations' => (string) json_encode(array_map('intval', $denominations), JSON_FORCE_OBJECT),
                        'counted' => Cashup_rules::denominations_total($denominations),
                        'employee_id' => $employee_id,
                        'counted_at' => $now,
                    ]);
                }
            }

            return $id;
        });
    }

    /**
     * reports/Summary_payments' "Payments" rows: per payment type (grouped without regard to case, as MySQL did; the
     * type compared exactly afterwards, as Cashups::view's ==), SUM(payment_amount - cash_refund) of the completed
     * POS, invoice and return sales in the range ($sale_types: only those, e.g. [4] the returns)
     * @param list<int>|null $sale_types
     * @return array<string, int> payment type => centavos
     */
    public function payments(string $from, string $to, bool $date_and_time, ?array $sale_types = null, int $branch = 0, int $after_sale = 0, int $until_sale = 0): array
    {
        [$range, $params] = self::range('s.sale_time', $from, $to, $date_and_time);
        // a shift's two ends by sale id (#248, sale_bounds())
        if ($after_sale > 0) {
            $range .= ' AND s.sale_id > :after_sale';
            $params['after_sale'] = $after_sale;
        }
        if ($until_sale > 0) {
            $range .= ' AND s.sale_id <= :until_sale';
            $params['until_sale'] = $until_sale;
        }
        // a branch's drawer (#165): the sales rung at that branch (the location of their lines)
        if ($branch > 0) {
            $range .= ' AND EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id AND si.item_location = :branch)';
            $params['branch'] = $branch;
        }
        $types = array_map('intval', $sale_types !== null ? array_values(array_intersect($sale_types, self::SALE_TYPES)) : self::SALE_TYPES);
        if ($types === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT p.payment_type, SUM(p.payment_amount - p.cash_refund) AS trans_amount
             FROM {sales} s LEFT JOIN {sales_payments} p ON p.sale_id = s.sale_id
             WHERE s.sale_status = 0 AND s.sale_type IN (' . implode(', ', $types) . ') AND ' . $range . '
             GROUP BY p.payment_type',
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            if ($row['payment_type'] !== null) {
                $out[(string) $row['payment_type']] = (int) $row['trans_amount'];
            }
        }

        return $out;
    }

    /**
     * The amounts of the expenses not deleted that a drawer pays, in the range: CASH_ONLY (#211) those paid in cash, the
     * payment type exactly "Cash" (Payment::CASH, the stored type; the column ignores case, as MySQL did), so GCash and
     * other e-wallets never come off; ANY_CASH (a count closed before #211) every type containing "Cash"
     * (Expense::get_payments_summary(only_cash): a LIKE, GCash too)
     */
    public function cash_expenses(string $from, string $to, bool $date_and_time, ?int $employee_id = null, string $rule = self::CASH_ONLY): int
    {
        [$range, $params] = self::range('e.date', $from, $to, $date_and_time);
        // a branch's drawer (#165): only the cash expenses its own cashier recorded (an expense's branch is whose cost it
        // is, not which drawer paid it: #168)
        if ($employee_id !== null) {
            $range .= ' AND e.employee_id = :employee';
            $params['employee'] = $employee_id;
        }
        $type = $rule === self::ANY_CASH ? "e.payment_type LIKE :cash ESCAPE '!'" : 'e.payment_type = :cash';

        return (int) $this->db->value(
            'SELECT COALESCE(SUM(e.amount), 0) FROM {expenses} e WHERE e.deleted = 0 AND ' . $type . ' AND ' . $range,
            $params + ['cash' => $rule === self::ANY_CASH ? Office_rules::like(\Radiance\Pos\Payment::CASH) : \Radiance\Pos\Payment::CASH]
        );
    }

    /**
     * Which expenses a cash count takes off (#211): CASH_ONLY for a count not saved yet, still open as stored, or
     * closed from #211 on (its rpos_cash_rules row); ANY_CASH for a count closed before (no row), so its figures never
     * change. Read from the count as stored (the figures a form sends are never asked), once per count.
     */
    public function cash_rule(array $cashup): string
    {
        $id = (int) ($cashup['cashup_id'] ?? 0);
        if ($id <= 0) {
            return self::CASH_ONLY;
        }
        if (!isset($this->rules[$id])) {
            $kept = null;
            try {
                $kept = $this->db->value('SELECT expense_rule FROM {rpos_cash_rules} WHERE cashup_id = :id', ['id' => $id]);
            } catch (\PDOException $e) {
                // a shop file the release's migrations have not reached yet: no count has a rule kept
            }
            if ($kept !== null) {
                $this->rules[$id] = (string) $kept;
            } else {
                $stored = $this->cashup($id);
                $this->rules[$id] = $stored === null || $this->still_open($stored) ? self::CASH_ONLY : self::ANY_CASH;
            }
        }

        return $this->rules[$id];
    }

    /**
     * #211: a count closed now keeps CASH_ONLY (rpos_cash_rules), inside the closing's own transaction; once. A shop file
     * the release's migrations have not reached never stops a closing for it (said in the error log)
     */
    private function keep_rule(int $cashup_id, string $now): void
    {
        try {
            $this->db->exec('INSERT INTO {rpos_cash_rules} (cashup_id, expense_rule, set_at) VALUES (:id, :rule, :at) ON CONFLICT (cashup_id) DO NOTHING',
                ['id' => $cashup_id, 'rule' => self::CASH_ONLY, 'at' => $now]);
        } catch (\PDOException $e) {
            error_log('radiance-pos cashups: the cash rule of count ' . $cashup_id . ' was not kept (migrations/0038 not applied?): ' . $e->getMessage());
        }
        unset($this->rules[$cashup_id]);
    }

    /**
     * The range condition: whole days (DATE(column) BETWEEN the two days) or the two moments (column BETWEEN them)
     * @return array{0: string, 1: array<string, string>}
     */
    public static function range(string $column, string $from, string $to, bool $date_and_time): array
    {
        if ($date_and_time) {
            return ["$column BETWEEN :range_from AND :range_to", ['range_from' => $from, 'range_to' => $to]];
        }
        $next = (new DateTimeImmutable(substr($to, 0, 10)))->modify('+1 day')->format('Y-m-d');

        return ["$column >= :range_from AND $column < :range_to", ['range_from' => substr($from, 0, 10), 'range_to' => $next]];
    }

    /**
     * Cashup::save(): a new cash-up ($cashup_id null, or not a cash-up) or the changed one
     * @return int the cash-up's id
     */
    public function save(?int $cashup_id, array $cashup): int
    {
        return $this->db->transaction(function (object $db) use ($cashup_id, $cashup): int {
            $before = $cashup_id !== null ? $this->cashup($cashup_id) : null;
            if ($before !== null) {
                $was_open = $this->still_open($before);
                $db->update('cash_up', $cashup, 'cashup_id = :id', ['id' => $cashup_id]);
                // the activity log (#97): a count closed (its amounts no longer all 0.00), or changed
                \Radiance\Activity::log($db, self::is_open($before) && !self::is_open($cashup + $before) ? 'cashup.closed' : 'cashup.changed', 'cash_up', $cashup_id,
                    \Radiance\Money::format((int) ($cashup['closed_amount_cash'] ?? $before['closed_amount_cash'])), ...\Radiance\Activity::changed($before, $cashup, array_keys($cashup)));
                // #211: closed now, so with the cash expenses only (a count closed before keeps its rule)
                if ($was_open && !self::is_open($cashup + $before)) {
                    $this->keep_rule($cashup_id, (string) ($cashup['close_date'] ?? $before['close_date']));
                }

                return $cashup_id;
            }
            $id = $db->insert('cash_up', $cashup);
            \Radiance\Activity::log($db, 'cashup.opened', 'cash_up', $id, \Radiance\Money::format((int) ($cashup['open_amount_cash'] ?? 0)), null, $cashup);
            if (!self::is_open($cashup)) {
                $this->keep_rule($id, (string) ($cashup['close_date'] ?? ''));
            }

            return $id;
        });
    }

    /** Cashup::delete_list(): the ticked cash-ups marked deleted, in one transaction */
    public function delete(array $cashup_ids): int
    {
        if ($cashup_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($cashup_ids): int {
            $done = 0;
            foreach ($cashup_ids as $id) {
                $done += $changed = $db->exec('UPDATE {cash_up} SET deleted = 1 WHERE cashup_id = :id', ['id' => (int) $id]);
                if ($changed > 0) {
                    \Radiance\Activity::log($db, 'cashup.deleted', 'cash_up', (int) $id, '#' . (int) $id, null, ['deleted' => 1]);
                }
            }

            return $done;
        });
    }

    /** The ticked archived cash counts back to Active (the list's Restore), in one transaction: how many */
    public function restore(array $cashup_ids): int
    {
        if ($cashup_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($cashup_ids): int {
            $done = 0;
            foreach ($cashup_ids as $id) {
                $done += $changed = $db->exec('UPDATE {cash_up} SET deleted = 0 WHERE cashup_id = :id AND deleted = 1', ['id' => (int) $id]);
                if ($changed > 0) {
                    \Radiance\Activity::log($db, 'cashup.restored', 'cash_up', (int) $id, '#' . (int) $id, null, ['deleted' => 0]);
                }
            }

            return $done;
        });
    }
}

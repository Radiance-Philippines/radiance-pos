<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The shop's e-wallets under Cash count (#212; owner, 2026-11-02, his dialog: optional, off by default, the fee an
 * invoiced service sale, cash-in and cash-out "not declared" on the X / Z-Reading; the rest as docs/study-212
 * recommends). Tables of migrations/0039: rpos_wallets, rpos_wallet_entries (append-only), rpos_wallet_counts and
 * expenses.wallet_id. Only read or written while the shop's switch (core/Wallets) is on, except drawer_cash(), which a
 * closed count always reads (an entry recorded while it was on keeps moving that count's drawer when it is off).
 *
 * A wallet is like a second drawer. Between two counts (the balance typed from the wallet's app: at its start, at
 * every shift's opening and closing) it should hold (lines()):
 *   the last count
 *   + its payment type's sales at its branch (takes_sales only; refunds taken off; the fees' own invoices left out)
 *   + the fees paid into it (a cash-out's fee sent with the amount: its invoice is paid with the wallet's type)
 *   - each cash-in's amount sent        + each cash-out's amount received
 *   - the expenses paid from it ("Paid from wallet")
 *   +/- the owner's moves (top-up from the drawer or from outside, transfer out, wallet to drawer, an adjustment)
 * The drawer gains one line (Cashup_store::closing, drawer_cash()): the shift's cash-ins' amounts - its cash-outs' -
 * the cash taken for a top-up + the cash put in from a wallet. The fee never moves a balance itself: it is a sale
 * (record(): rung through core/Pos/Register on a register state of its own, in the entry's own transaction), so a
 * fee paid in cash is in the drawer's Cash sales and one paid by GCash is that sale's GCash payment.
 * Amounts are whole centavos; fees whole pesos, rounded up (fee()).
 */
final class Wallet_store
{
    public const PROVIDERS = ['gcash', 'maya', 'other'];
    /** the sales payment type each provider holds (the register's stored types, English in every language) */
    public const PAYMENT_TYPES = ['gcash' => 'GCash', 'maya' => 'Maya', 'other' => 'GCash'];
    public const SERVICES = ['cash_in', 'cash_out'];
    /** the owner's or an admin's moves (Move money): kind => [wallet sign, drawer sign] of the amount */
    public const MOVES = ['top_up_drawer', 'top_up_outside', 'transfer_out', 'to_drawer', 'adjust'];
    /** how a fee is paid: in cash (the drawer), or into the wallet with the amount */
    public const FEE_CASH = 'cash';
    public const FEE_WALLET = 'wallet';
    /** app_config: the fee items made with the first wallet, {"cash_in": item id, "cash_out": item id} */
    public const ITEMS = 'rpos_wallet_fee_items';
    /** the fee items' category and names (stored English: they print on the invoice, as every item does) */
    public const CATEGORY = 'E-wallet services';
    public const ITEM_NAMES = ['cash_in' => 'E-wallet cash-in service fee', 'cash_out' => 'E-wallet cash-out service fee'];
    /** a count's moments */
    public const START = 'start';
    public const OPENING = 'opening';
    public const CLOSING = 'closing';
    /** the longest text kept (a reason, a remark) */
    public const TEXT_MAX = 255;
    /** completed POS, invoice and return sales: the sales a wallet takes, as the drawer counts them (Cashup_store) */
    private const SALE_TYPES = [0, 1, 4];

    /** whether the shop file has 0039 (null: not asked yet) */
    private ?bool $ready = null;
    /** whether an entry was seen recorded (drawer_cash() asks for its shift's only once there is one) */
    private bool $any = false;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Whether the shop file has the wallets' tables (migrations/0039); asked once a request (#330: Db::memo()) */
    public function ready(): bool
    {
        return $this->ready ??= Db::kept($this->db, 'wallets.ready', static function (object $db): bool {
            try {
                $db->value('SELECT 1 FROM {rpos_wallets} LIMIT 1');

                return true;
            } catch (\PDOException $e) {
                return false;
            }
        });
    }

    // ------------------------------------------------------------------ the wallets

    /**
     * The wallets (not archived unless $archived), oldest first; at $location's drawer only when given (its own and the
     * whole shop's, location 0); with services decoded
     * @return list<array<string, mixed>>
     */
    public function wallets(?int $location = null, bool $archived = false): array
    {
        if (!$this->ready()) {
            return [];
        }
        $where = $archived ? '1 = 1' : 'w.archived = 0';
        $params = [];
        if ($location !== null && $location > 0) {
            $where .= ' AND w.location_id IN (0, :loc)';
            $params['loc'] = $location;
        }

        // read once a request for each place and archive choice (#330: Db::memo(), until anything is written, so a wallet
        // added, changed or archived in the same request is seen)
        return Db::kept($this->db, 'wallets:' . ($params['loc'] ?? 0) . ':' . (int) $archived, static fn (object $db): array => array_map([self::class, 'decoded'], $db->select(
            'SELECT w.*, l.location_name FROM {rpos_wallets} w LEFT JOIN {stock_locations} l ON l.location_id = w.location_id WHERE ' . $where . ' ORDER BY w.archived, w.wallet_id',
            $params
        )));
    }

    public function wallet(int $wallet_id): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $row = $this->db->row('SELECT w.*, l.location_name FROM {rpos_wallets} w LEFT JOIN {stock_locations} l ON l.location_id = w.location_id WHERE w.wallet_id = :id', ['id' => $wallet_id]);

        return $row === null ? null : self::decoded($row);
    }

    /** A wallet row with its services as an array (normalised) and its numbers as ints */
    public static function decoded(array $row): array
    {
        $row['services'] = self::services(is_string($row['services'] ?? null) ? (string) $row['services'] : '{}');
        foreach (['wallet_id', 'takes_sales', 'location_id', 'partner_outlet', 'fee_editable', 'service_slip', 'archived', 'created_by'] as $field) {
            $row[$field] = (int) ($row[$field] ?? 0);
        }

        return $row;
    }

    /**
     * GCash's own suggestion for its partner outlets (help.gcash.com, docs/study-212): 1% for a cash-in, 2% for a
     * cash-out, at least ₱10 each (the owner's dialog: the defaults, the shop may change them); a cash-out's fee paid
     * in GCash with the amount, GCash's own way
     * @return array<string, array{on: bool, mode: string, percent: int, minimum: int, step_fee: int, step_per: int, fee_paid: string}>
     */
    public static function default_services(): array
    {
        return [
            'cash_in' => ['on' => true, 'mode' => 'percent', 'percent' => 100, 'minimum' => 1000, 'step_fee' => 1000, 'step_per' => 50000, 'fee_paid' => self::FEE_CASH],
            'cash_out' => ['on' => true, 'mode' => 'percent', 'percent' => 200, 'minimum' => 1000, 'step_fee' => 2000, 'step_per' => 100000, 'fee_paid' => self::FEE_WALLET],
        ];
    }

    /**
     * Services as stored (JSON) made whole: each service on or off; "percent" (hundredths of a percent: 100 = 1%) with
     * a minimum, or "step" (step_fee for each step_per of the amount or part of it); centavos
     */
    public static function services(string $json): array
    {
        $given = json_decode($json, true);
        $given = is_array($given) ? $given : [];
        $out = [];
        foreach (self::default_services() as $service => $default) {
            $one = is_array($given[$service] ?? null) ? $given[$service] : [];
            $out[$service] = [
                'on' => array_key_exists('on', $one) ? (bool) $one['on'] : ($given === [] ? $default['on'] : false),
                'mode' => ($one['mode'] ?? '') === 'step' ? 'step' : 'percent',
                'percent' => max(0, min(10000, (int) ($one['percent'] ?? $default['percent']))),
                'minimum' => max(0, (int) ($one['minimum'] ?? $default['minimum'])),
                'step_fee' => max(0, (int) ($one['step_fee'] ?? $default['step_fee'])),
                'step_per' => max(100, (int) ($one['step_per'] ?? $default['step_per'])),
                'fee_paid' => ($one['fee_paid'] ?? $default['fee_paid']) === self::FEE_WALLET ? self::FEE_WALLET : self::FEE_CASH,
            ];
        }

        return $out;
    }

    /**
     * The fee of a service for an amount (centavos), from the wallet's table: a percent (rounded up to the peso) and
     * at least the minimum, or the step fee for each step or part of it. 1% at least ₱10: ₱1,000 → ₱10, ₱2,500 → ₱25,
     * ₱300 → ₱10. ₱10 per ₱500: ₱1,000 → ₱20, ₱1,200 → ₱30.
     */
    public static function fee(array $service, int $amount): int
    {
        if ($amount <= 0) {
            return 0;
        }
        if (($service['mode'] ?? 'percent') === 'step') {
            $per = max(100, (int) $service['step_per']);

            return intdiv($amount + $per - 1, $per) * max(0, (int) $service['step_fee']);
        }
        $pesos = intdiv($amount * max(0, (int) $service['percent']) + 999999, 1000000);

        return max($pesos * 100, max(0, (int) $service['minimum']));
    }

    /** Whether a wallet offers a service (cash_in / cash_out) */
    public static function offers(array $wallet, string $service): bool
    {
        return in_array($service, self::SERVICES, true) && !empty($wallet['services'][$service]['on']);
    }

    /**
     * A wallet saved (Settings > E-wallets, the owner or an admin): a new one ($wallet_id null) starts from the balance
     * its app shows ($start, its first count) and makes the fee items if the shop has none yet; the activity log
     * (wallet.created / wallet.changed). One transaction.
     * @param array{name: string, provider: string, payment_type: string, takes_sales: int, location_id: int, number_last4: string, partner_outlet: int, services: array, fee_editable: int, service_slip: int} $wallet
     * @return int the wallet's id
     */
    public function save_wallet(?int $wallet_id, array $wallet, ?int $start, int $by, string $now): int
    {
        return $this->db->transaction(function (object $db) use ($wallet_id, $wallet, $start, $by, $now): int {
            $row = [
                'name' => (string) $wallet['name'],
                'provider' => (string) $wallet['provider'],
                'payment_type' => (string) $wallet['payment_type'],
                'takes_sales' => (int) $wallet['takes_sales'],
                'location_id' => (int) $wallet['location_id'],
                'number_last4' => (string) $wallet['number_last4'],
                'partner_outlet' => (int) $wallet['partner_outlet'],
                'services' => (string) json_encode($wallet['services'], JSON_UNESCAPED_UNICODE),
                'fee_editable' => (int) $wallet['fee_editable'],
                'service_slip' => (int) $wallet['service_slip'],
            ];
            $before = $wallet_id !== null ? $db->row('SELECT * FROM {rpos_wallets} WHERE wallet_id = :id', ['id' => $wallet_id]) : null;
            if ($before !== null) {
                $db->update('rpos_wallets', $row, 'wallet_id = :id', ['id' => $wallet_id]);
                [$was, $is] = \Radiance\Activity::changed($before, $row, array_keys($row));
                \Radiance\Activity::log($db, 'wallet.changed', 'rpos_wallets', $wallet_id, $row['name'], $was, $is, $by);

                return (int) $wallet_id;
            }
            $id = $db->insert('rpos_wallets', $row + ['archived' => 0, 'created_at' => $now, 'created_by' => $by]);
            \Radiance\Activity::log($db, 'wallet.created', 'rpos_wallets', $id, $row['name'] . ' · ' . \Radiance\Money::format((int) $start), null, $row + ['start' => (int) $start], $by);
            $db->insert('rpos_wallet_counts', ['wallet_id' => $id, 'cashup_id' => null, 'moment' => self::START, 'counted' => (int) $start, 'expected' => (int) $start,
                'employee_id' => $by, 'counted_at' => $now, 'remark' => ''] + $this->last_ids());
            $this->fee_items($by, $now);

            return $id;
        });
    }

    /** A wallet archived or restored (never deleted): it leaves every screen but its history; the activity log */
    public function archive(int $wallet_id, bool $archived, int $by): bool
    {
        return (bool) $this->db->transaction(function (object $db) use ($wallet_id, $archived, $by): bool {
            $wallet = $db->row('SELECT * FROM {rpos_wallets} WHERE wallet_id = :id', ['id' => $wallet_id]);
            if ($wallet === null || (int) $wallet['archived'] === ($archived ? 1 : 0)) {
                return false;
            }
            $db->update('rpos_wallets', ['archived' => $archived ? 1 : 0], 'wallet_id = :id', ['id' => $wallet_id]);
            \Radiance\Activity::log($db, $archived ? 'wallet.archived' : 'wallet.restored', 'rpos_wallets', $wallet_id, (string) $wallet['name'], ['archived' => (int) $wallet['archived']], ['archived' => $archived ? 1 : 0], $by);

            return true;
        });
    }

    /**
     * The fee items (made with the first wallet): one per service, category "E-wallet services", no stock, the shop's
     * default taxes as a new item gets them (12% VAT inside the fee for a VAT-registered shop; none for a non-VAT one),
     * kept out of the register's search (Sales::item_suggestions). Made again if one was deleted outright.
     * @return array<string, int> service => item id
     */
    public function fee_items(int $by, string $now): array
    {
        $kept = json_decode((string) ($this->db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::ITEMS]) ?? ''), true);
        $kept = is_array($kept) ? $kept : [];
        $out = [];
        $changed = false;
        foreach (self::ITEM_NAMES as $service => $name) {
            $id = (int) ($kept[$service] ?? 0);
            if ($id > 0 && $this->db->value('SELECT item_id FROM {items} WHERE item_id = :id', ['id' => $id]) !== null) {
                $out[$service] = $id;
                continue;
            }
            $out[$service] = $this->make_item($name, $by);
            $changed = true;
        }
        if ($changed) {
            $value = (string) json_encode($out);
            if ($kept === [] && $this->db->value('SELECT `key` FROM {app_config} WHERE `key` = :k', ['k' => self::ITEMS]) === null) {
                $this->db->insert('app_config', ['key' => self::ITEMS, 'value' => $value]);
            } else {
                $this->db->update('app_config', ['value' => $value], '`key` = :k', ['k' => self::ITEMS]);
            }
        }

        return $out;
    }

    /** The fee items' ids as made (no item made here): the register leaves them out of its search */
    public static function item_ids(object $db): array
    {
        try {
            $kept = json_decode((string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::ITEMS]) ?? ''), true);
        } catch (\PDOException $e) {
            return [];
        }

        return is_array($kept) ? array_values(array_filter(array_map('intval', $kept))) : [];
    }

    private function make_item(string $name, int $by): int
    {
        $destination = \Radiance\AppConfig::get('use_destination_based_tax') === '1';
        $category = trim(\Radiance\AppConfig::get('default_tax_category'));
        $item = [
            'name' => $name, 'category' => self::CATEGORY, 'supplier_id' => null, 'item_number' => null, 'description' => '',
            'cost_price' => 0, 'unit_price' => 0, 'reorder_level' => 0, 'receiving_quantity' => 1000, 'pic_filename' => null,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 1, 'item_type' => 0, 'deleted' => 0,
            'tax_category_id' => $destination && ctype_digit($category) ? (int) $category : null, 'qty_per_pack' => 1000, 'pack_name' => 'Each',
            'low_sell_item_id' => 0, 'hsn_code' => '',
        ];
        $id = $this->db->insert('items', $item);
        $this->db->update('items', ['low_sell_item_id' => $id], 'item_id = :id', ['id' => $id]);
        if (!$destination) {
            $seen = [];
            foreach ([1, 2] as $n) {
                $rate = trim(\Radiance\AppConfig::get('default_tax_' . $n . '_rate'));
                $tax_name = trim(\Radiance\AppConfig::get('default_tax_' . $n . '_name'));
                if ($rate === '' || !is_numeric($rate) || (float) $rate == 0.0) {
                    continue;
                }
                $percent = \Radiance\Money::parse($rate, 3);
                if (isset($seen[$tax_name . '|' . $percent])) {
                    continue;
                }
                $seen[$tax_name . '|' . $percent] = true;
                $this->db->insert('items_taxes', ['item_id' => $id, 'name' => $tax_name, 'percent' => $percent]);
            }
        }
        \Radiance\Activity::log($this->db, 'item.created', 'items', $id, $name, null, ['name' => $name, 'item_number' => null, 'unit_price' => 0, 'cost_price' => 0], $by);

        return $id;
    }

    // ------------------------------------------------------------------ the counts and what a wallet should hold

    /** The latest count of a wallet at or before $at ('Y-m-d H:i:s'), or null */
    public function last_count(int $wallet_id, ?string $at = null): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $params = ['w' => $wallet_id];
        $when = '';
        if ($at !== null) {
            $when = ' AND counted_at <= :at';
            $params['at'] = $at;
        }

        return $this->db->row('SELECT * FROM {rpos_wallet_counts} WHERE wallet_id = :w' . $when . ' ORDER BY counted_at DESC, count_id DESC LIMIT 1', $params);
    }

    /** The count before another one (the one its expected figure started from), or null */
    public function count_before(array $count): ?array
    {
        return $this->db->row(
            'SELECT * FROM {rpos_wallet_counts} WHERE wallet_id = :w AND (counted_at < :at OR (counted_at = :at2 AND count_id < :id)) ORDER BY counted_at DESC, count_id DESC LIMIT 1',
            ['w' => (int) $count['wallet_id'], 'at' => (string) $count['counted_at'], 'at2' => (string) $count['counted_at'], 'id' => (int) $count['count_id']]
        );
    }

    /**
     * What a wallet should hold at $to, line by line, from its last count at or before $to ($since: that count, when
     * already known): see the class comment
     * @return array{count: ?array, from: string, opening: int, sales: int, refunds: int, fees: int, fees_n: int, cash_in: int, cash_in_n: int, cash_out: int, cash_out_n: int, expenses: int, expenses_n: int, moved: int, moved_n: int, expected: int}
     */
    public function lines(array $wallet, string $to, ?array $since = null): array
    {
        $count = $since ?? $this->last_count((int) $wallet['wallet_id'], $to);
        $from = (string) ($count['counted_at'] ?? '0000-00-00 00:00:00');
        // what the count took in: in its own second, only what came after it is the next window's
        $after_entry = (int) ($count['last_entry_id'] ?? 0);
        $after_sale = (int) ($count['last_sale_id'] ?? 0);
        $out = ['count' => $count, 'from' => $from, 'opening' => (int) ($count['counted'] ?? 0), 'sales' => 0, 'refunds' => 0, 'fees' => 0, 'fees_n' => 0,
            'cash_in' => 0, 'cash_in_n' => 0, 'cash_out' => 0, 'cash_out_n' => 0, 'expenses' => 0, 'expenses_n' => 0, 'moved' => 0, 'moved_n' => 0];
        $id = (int) $wallet['wallet_id'];
        if ((int) $wallet['takes_sales'] === 1) {
            $params = ['type' => (string) $wallet['payment_type'], 'from' => $from, 'from2' => $from, 'after' => $after_sale, 'to' => $to];
            $branch = '';
            if ((int) $wallet['location_id'] > 0) {
                $branch = ' AND EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id AND si.item_location = :loc)';
                $params['loc'] = (int) $wallet['location_id'];
            }
            $row = $this->db->row(
                'SELECT COALESCE(SUM(CASE WHEN s.sale_type = 4 THEN 0 ELSE p.payment_amount - p.cash_refund END), 0) AS sales,
                        COALESCE(SUM(CASE WHEN s.sale_type = 4 THEN p.payment_amount - p.cash_refund ELSE 0 END), 0) AS refunds
                 FROM {sales} s JOIN {sales_payments} p ON p.sale_id = s.sale_id
                 WHERE s.sale_status = 0 AND s.sale_type IN (' . implode(', ', self::SALE_TYPES) . ') AND p.payment_type = :type
                   AND (s.sale_time > :from OR (s.sale_time = :from2 AND s.sale_id > :after)) AND s.sale_time <= :to' . $branch . '
                   AND NOT EXISTS (SELECT 1 FROM {rpos_wallet_entries} e WHERE e.sale_id = s.sale_id)',
                $params
            );
            $out['sales'] = (int) ($row['sales'] ?? 0);
            $out['refunds'] = (int) ($row['refunds'] ?? 0);
        }
        foreach ($this->db->select(
            "SELECT kind, fee_paid, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount, COALESCE(SUM(fee), 0) AS fee, COALESCE(SUM(wallet_delta), 0) AS delta
             FROM {rpos_wallet_entries} WHERE wallet_id = :w AND voided_at IS NULL AND (created_at > :from OR (created_at = :from2 AND entry_id > :after)) AND created_at <= :to
             GROUP BY kind, fee_paid",
            ['w' => $id, 'from' => $from, 'from2' => $from, 'after' => $after_entry, 'to' => $to]
        ) as $r) {
            $kind = (string) $r['kind'];
            if ($kind === 'cash_in' || $kind === 'cash_out') {
                $out[$kind] += abs((int) $r['delta']);
                $out[$kind . '_n'] += (int) $r['n'];
                if ((string) $r['fee_paid'] === self::FEE_WALLET) {
                    $out['fees'] += (int) $r['fee'];
                    $out['fees_n'] += (int) $r['n'];
                }
            } else {
                $out['moved'] += (int) $r['delta'];
                $out['moved_n'] += (int) $r['n'];
            }
        }
        $row = $this->db->row('SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount FROM {expenses} WHERE deleted = 0 AND wallet_id = :w AND date > :from AND date <= :to',
            ['w' => $id, 'from' => $from, 'to' => $to]);
        $out['expenses'] = (int) ($row['amount'] ?? 0);
        $out['expenses_n'] = (int) ($row['n'] ?? 0);
        $out['expected'] = $out['opening'] + $out['sales'] + $out['refunds'] + $out['fees'] + $out['cash_out'] - $out['cash_in'] - $out['expenses'] + $out['moved'];

        return $out;
    }

    /** What a wallet should hold at $to */
    public function expected(array $wallet, string $to): int
    {
        return $this->lines($wallet, $to)['expected'];
    }

    /**
     * A wallet's balance read from its app (the opening or closing of shift $cashup_id), against what it should hold
     * ($expected, kept so it never moves); the activity log (wallet.counted); off at a closing: the phone alert to the
     * people with Reports, as a drawer's (#175). In the caller's transaction (or its own).
     */
    public function add_count(array $wallet, ?int $cashup_id, string $moment, int $counted, int $expected, int $by, string $at, string $remark = ''): int
    {
        return (int) $this->db->transaction(function (object $db) use ($wallet, $cashup_id, $moment, $counted, $expected, $by, $at, $remark): int {
            $id = $db->insert('rpos_wallet_counts', ['wallet_id' => (int) $wallet['wallet_id'], 'cashup_id' => $cashup_id, 'moment' => $moment, 'counted' => $counted,
                'expected' => $expected, 'employee_id' => $by, 'counted_at' => $at, 'remark' => mb_substr(trim($remark), 0, self::TEXT_MAX)] + $this->last_ids());
            $off = $counted - $expected;
            \Radiance\Activity::log($db, 'wallet.counted', 'rpos_wallets', (int) $wallet['wallet_id'], (string) $wallet['name'] . ' · ' . $moment . ' · ' . \Radiance\Money::format($counted)
                . ($off !== 0 ? ' (' . ($off < 0 ? 'short ' : 'over ') . \Radiance\Money::format(abs($off)) . ')' : ''), null,
                ['moment' => $moment, 'cashup_id' => $cashup_id, 'counted' => $counted, 'expected' => $expected, 'difference' => $off, 'remark' => trim($remark)], $by);
            if ($moment === self::CLOSING && $off !== 0) {
                $this->alert($wallet, $id, $off, $by, $remark, $at);
            }

            return $id;
        });
    }

    /** The last entry and sale recorded so far: what a count taken now has taken in */
    private function last_ids(): array
    {
        return ['last_entry_id' => (int) ($this->db->value('SELECT MAX(entry_id) FROM {rpos_wallet_entries}') ?? 0),
            'last_sale_id' => (int) ($this->db->value('SELECT MAX(sale_id) FROM {sales}') ?? 0)];
    }

    /** The phone alert of a wallet short or over at a closing: "Lacson GCash closing: short ₱20.00", "Counted by Ana · remark" */
    private function alert(array $wallet, int $count_id, int $difference, int $by, string $remark, string $now): void
    {
        $to = \Radiance\Push::with_grant($this->db, 'reports', [$by]);
        if ($to === []) {
            return;
        }
        $who = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $by]);
        $name = trim((string) ($who['first_name'] ?? '') . ' ' . (string) ($who['last_name'] ?? ''));
        $wallet_name = (string) $wallet['name'];
        $kind = $difference < 0 ? 'cash_short' : 'cash_over';
        $remark = trim($remark);
        \Radiance\Push::add($this->db, $to, $kind, static fn (string $l): array => [
            \Radiance\Lang::in($l, 'rpos_push', $difference < 0 ? 'rpos_push_wallet_short_title' : 'rpos_push_wallet_over_title', $wallet_name, \Radiance\Money::format(abs($difference))),
            $remark !== '' ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_wallet_body_remark', $name, $remark) : \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_wallet_body', $name),
        ], 'cashups', 'wallet-' . $kind . '-' . $count_id, $now);
    }

    /**
     * The wallets' balances typed at an opening or a closing (wallet_counted[<id>], the shop's number format), each
     * against what it should hold at $now: the text, counted (null: not typed or not a number), its lines, expected,
     * off, and the error to show (null while not typed: the caller asks for it)
     * @return array<int, array{wallet: array, text: string, counted: ?int, lines: array, expected: int, off: ?int, error: ?array, missing: bool}>
     */
    public function typed_counts(array $wallets, array $post, string $now): array
    {
        $typed = is_array($post['wallet_counted'] ?? null) ? $post['wallet_counted'] : [];
        $out = [];
        foreach ($wallets as $wallet) {
            $id = (int) $wallet['wallet_id'];
            $text = is_string($typed[$id] ?? null) ? trim($typed[$id]) : '';
            $lines = $this->lines($wallet, $now);
            $amount = Office_rules::amount($text, true);
            $error = Office_rules::amount_error($amount, 'rpos_ewallet_counted', 'rpos_ewallet_counted_required', 'cashups_amount_number');
            if ($error === null && $amount < 0) {
                $error = ['rpos_ewallet_counted_negative', []];
            }
            $counted = $error === null ? (int) $amount : null;
            $out[$id] = ['wallet' => $wallet, 'text' => $text, 'counted' => $counted, 'lines' => $lines, 'expected' => $lines['expected'],
                'off' => $counted === null ? null : $counted - $lines['expected'], 'error' => $text === '' ? null : $error, 'missing' => $error !== null];
        }

        return $out;
    }

    /** Whether a wallet typed is off what it should hold (a remark is asked) */
    public static function any_off(array $counts): bool
    {
        foreach ($counts as $c) {
            if ($c['off'] !== null && $c['off'] !== 0) {
                return true;
            }
        }

        return false;
    }

    /** What is wrong with the balances typed at an opening: each typed, a remark when one differs from its last count */
    public static function opening_errors(array $counts, string $remark): array
    {
        $errors = [];
        foreach ($counts as $id => $c) {
            if ($c['counted'] === null) {
                $errors['wallet_' . $id] = $c['error'] ?? ['rpos_ewallet_counted_required', []];
            }
        }
        if ($errors === [] && self::any_off($counts) && trim($remark) === '') {
            $errors['wallet_remark'] = ['rpos_ewallet_remark_opening', []];
        }
        if (mb_strlen(trim($remark)) > self::TEXT_MAX) {
            $errors['wallet_remark'] = ['rpos_office_too_long', [\Radiance\Lang::line('rpos_ewallet_remark_label'), (string) self::TEXT_MAX]];
        }

        return $errors;
    }

    /** The balances typed kept with a shift (in the opening's or closing's own transaction); the remark with those off */
    public function keep_counts(array $counts, int $cashup_id, string $moment, string $remark, int $by, string $now): void
    {
        foreach ($counts as $c) {
            $this->add_count($c['wallet'], $cashup_id, $moment, (int) $c['counted'], (int) $c['expected'], $by, $now, $c['off'] !== 0 ? $remark : '');
        }
    }

    /** The counts kept with a shift (its opening and closing), by wallet: wallet id => moment => count */
    public function counts_of(int $cashup_id): array
    {
        if (!$this->ready()) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT * FROM {rpos_wallet_counts} WHERE cashup_id = :c ORDER BY count_id', ['c' => $cashup_id]) as $row) {
            $out[(int) $row['wallet_id']][(string) $row['moment']] = $row;
        }

        return $out;
    }

    /** SHORT / OVER of the wallets counted at a shift's closing (0: even; null: none counted) */
    public function closing_off(int $cashup_id): ?int
    {
        if (!$this->ready()) {
            return null;
        }
        $row = $this->db->row("SELECT COUNT(*) AS n, COALESCE(SUM(counted - expected), 0) AS off FROM {rpos_wallet_counts} WHERE cashup_id = :c AND moment = 'closing'", ['c' => $cashup_id]);

        return (int) ($row['n'] ?? 0) === 0 ? null : (int) $row['off'];
    }

    // ------------------------------------------------------------------ the entries

    /** The drawer's line for a shift (Cashup_store::closing): its entries' cash, voided ones left out; 0 without any */
    public function drawer_cash(int $cashup_id): int
    {
        if ($cashup_id <= 0 || !$this->ready()) {
            return 0;
        }
        if (!$this->any()) {
            return 0;
        }

        return (int) $this->db->value('SELECT COALESCE(SUM(drawer_delta), 0) FROM {rpos_wallet_entries} WHERE cashup_id = :c AND voided_at IS NULL', ['c' => $cashup_id]);
    }

    /** Whether a shift has any entry (voided or not): its drawer shows the cash-in / cash-out line */
    public function has_entries(int $cashup_id): bool
    {
        if ($cashup_id <= 0 || !$this->ready()) {
            return false;
        }
        return $this->any() && $this->db->value('SELECT 1 FROM {rpos_wallet_entries} WHERE cashup_id = :c LIMIT 1', ['c' => $cashup_id]) !== null;
    }

    /** Whether the shop has any entry at all (a shop that never recorded one reads nothing more) */
    private function any(): bool
    {
        return $this->any = $this->any || $this->db->value('SELECT 1 FROM {rpos_wallet_entries} LIMIT 1') !== null;
    }

    /** One entry with its wallet's name, who recorded it and the fee's invoice (the machine's number, when it has one) */
    public function entry(int $entry_id): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $rows = $this->with_names('e.entry_id = :id', ['id' => $entry_id]);

        return $rows[0] ?? null;
    }

    /**
     * Entries (voided too), newest first: of one shift, or of the given wallets between two moments
     * @param list<int> $wallets
     * @return list<array<string, mixed>>
     */
    public function entries(array $wallets, string $from, string $to): array
    {
        if ($wallets === [] || !$this->ready()) {
            return [];
        }

        return $this->with_names('e.wallet_id IN (' . implode(', ', array_map('intval', $wallets)) . ') AND e.created_at >= :from AND e.created_at < :to', ['from' => $from, 'to' => $to]);
    }

    private function with_names(string $where, array $params): array
    {
        $machine = \Radiance\Pos\Voids::ready($this->db);

        return $this->db->select(
            'SELECT e.*, w.name AS wallet_name, w.payment_type, w.provider, p.first_name, p.last_name'
            . ($machine ? ', (SELECT m.number FROM {rpos_machine_sales} m WHERE m.sale_id = e.sale_id AND m.kind = \'sale\' ORDER BY m.entry_id DESC LIMIT 1) AS invoice_no' : ', NULL AS invoice_no') . '
             FROM {rpos_wallet_entries} e JOIN {rpos_wallets} w ON w.wallet_id = e.wallet_id LEFT JOIN {people} p ON p.person_id = e.employee_id
             WHERE ' . $where . ' ORDER BY e.created_at DESC, e.entry_id DESC',
            $params
        );
    }

    /** Whether a reference no. is already used on a wallet (an entry not voided) */
    public function reference_used(int $wallet_id, string $reference): bool
    {
        return $reference !== '' && $this->db->value('SELECT 1 FROM {rpos_wallet_entries} WHERE wallet_id = :w AND reference = :r AND voided_at IS NULL LIMIT 1', ['w' => $wallet_id, 'r' => $reference]) !== null;
    }

    /** A reference no. as kept: spaces and dashes taken out, at most 40 characters */
    public static function reference(string $typed): string
    {
        return mb_substr((string) preg_replace('/[\s\-]+/u', '', trim($typed)), 0, 40);
    }

    /**
     * A cash-in or cash-out recorded, in one transaction (BEGIN IMMEDIATE, the register's own): the fee's sale rung
     * through core/Pos/Register on a register state of its own (the cashier's open cart is never touched; the device's
     * BIR machine numbers it), then the entry with that invoice, and the activity log (wallet.entry, and
     * wallet.fee_changed when the fee typed is not the wallet's table's). A ₱0.00 fee makes no sale.
     * $e: kind, amount, fee, fee_paid, reference, customer_last4, table_fee. $ctx: store (SqliteStore), machine
     * (MachineCounter or null), location, person, now ('Y-m-d H:i:s'), cashup_id.
     * @return array{entry_id: int, sale_id: ?int, page: ?array, fee: int}
     * @throws Wallet_refusal when the reference is used already (someone else just recorded it)
     */
    public function record(array $wallet, array $e, array $ctx): array
    {
        $store = $ctx['store'];

        return $store->transaction(function () use ($wallet, $e, $ctx, $store): array {
            if ((int) $ctx['cashup_id'] > 0 && !self::shift_open($this->db, (int) $ctx['cashup_id'])) {
                // closed while the dialog was open: the entry would move a drawer already counted
                throw new Wallet_refusal('rpos_ewallet_open_first');
            }
            $kind = (string) $e['kind'];
            $amount = (int) $e['amount'];
            $reference = self::reference((string) $e['reference']);
            if ($this->reference_used((int) $wallet['wallet_id'], $reference)) {
                throw new Wallet_refusal('rpos_ewallet_reference_used');
            }
            $fee = max(0, (int) $e['fee']);
            $fee_paid = $kind === 'cash_out' && ($e['fee_paid'] ?? '') === self::FEE_WALLET ? self::FEE_WALLET : self::FEE_CASH;
            $sale_id = null;
            $page = null;
            if ($fee > 0) {
                [$sale_id, $page, $fee] = $this->ring_fee($wallet, $kind, $fee, $fee_paid, $ctx);
            }
            $row = [
                'wallet_id' => (int) $wallet['wallet_id'], 'kind' => $kind, 'amount' => $amount, 'fee' => $fee, 'fee_paid' => $fee > 0 ? $fee_paid : '',
                'wallet_delta' => $kind === 'cash_in' ? -$amount : $amount, 'drawer_delta' => $kind === 'cash_in' ? $amount : -$amount,
                'cashup_id' => (int) $ctx['cashup_id'] > 0 ? (int) $ctx['cashup_id'] : null, 'sale_id' => $sale_id, 'reference' => $reference,
                'customer_last4' => (string) ($e['customer_last4'] ?? ''), 'reason' => '', 'employee_id' => (int) $ctx['person'], 'created_at' => (string) $ctx['now'],
            ];
            $id = $this->db->insert('rpos_wallet_entries', $row);
            $this->any = true;
            $summary = (string) $wallet['name'] . ' · ' . ($kind === 'cash_in' ? 'Cash-in ' : 'Cash-out ') . \Radiance\Money::format($amount) . ' · fee ' . \Radiance\Money::format($fee)
                . ' · ref ' . $reference . ($sale_id !== null ? ' · POS ' . $sale_id : '');
            \Radiance\Activity::log($this->db, 'wallet.entry', 'rpos_wallet_entries', $id, $summary, null, $row, (int) $ctx['person']);
            $table = (int) ($e['table_fee'] ?? $fee);
            if ($fee !== $table) {
                \Radiance\Activity::log($this->db, 'wallet.fee_changed', 'rpos_wallet_entries', $id, (string) $wallet['name'] . ' · ' . \Radiance\Money::format($table) . ' → ' . \Radiance\Money::format($fee),
                    ['fee' => $table], ['fee' => $fee], (int) $ctx['person']);
            }

            return ['entry_id' => $id, 'sale_id' => $sale_id, 'page' => $page, 'fee' => $fee];
        });
    }

    /**
     * The fee rung as the register rings a sale: its service's item at the price that makes the sale's total the fee
     * (a shop whose prices leave the tax out gets the price before tax), paid in cash or with the wallet's payment type,
     * completed (the machine's next invoice number, the grand total, the activity log). The total the customer pays is
     * the fee kept with the entry.
     * @return array{0: int, 1: array, 2: int} the sale's id, its receipt page, the fee as invoiced
     */
    private function ring_fee(array $wallet, string $kind, int $fee, string $fee_paid, array $ctx): array
    {
        $item = $this->fee_items((int) $ctx['person'], (string) $ctx['now'])[$kind] ?? 0;
        $now = new DateTimeImmutable((string) $ctx['now']);
        $price = $fee;
        for ($try = 0; $try < 3; $try++) {
            $register = new \Radiance\Pos\Register($ctx['store'], (int) $ctx['person'], $now);
            $register->location = (int) $ctx['location'];
            $register->employee = (int) $ctx['person'];
            $register->machine = $ctx['machine'] ?? null;
            $zero = \Radiance\Pos\Num::zero();
            if (!$register->cart->add_item((string) $item, \Radiance\Pos\Num::int(1), (int) $ctx['location'], $zero, \Radiance\Pos\Line::PERCENT,
                \Radiance\Pos\Cart::PRICE_MODE_STANDARD, null, null, \Radiance\Pos\Num::scaled($price, 2), null, null, true)) {
                throw new RuntimeException('radiance-pos e-wallet: the fee item ' . $item . ' is not there');
            }
            $total = $register->index()['total']->to_scaled(2);
            if ($total === $fee || $total <= 0 || $try === 2) {
                break;
            }
            // the shop adds the tax on top of its prices: the price that makes the total the fee
            $price = max(1, (int) round($price * $fee / $total));
        }
        $type = $fee_paid === self::FEE_WALLET ? (string) $wallet['payment_type'] : \Radiance\Pos\Payment::CASH;
        $page = $register->index();
        $register->add_payment($type, $page['total']->text(2));
        $register->index();
        $done = $register->complete();
        if ($done === null || ($done['view'] ?? '') === 'sales/register' || (int) ($done['sale_id_num'] ?? 0) <= 0) {
            throw new RuntimeException('radiance-pos e-wallet: the fee was not saved' . (isset($done['error']) ? ' (' . json_encode($done['error']) . ')' : ''));
        }

        return [(int) $done['sale_id_num'], $done, $total];
    }

    /**
     * The owner's or an admin's move (Move money): a top-up from the drawer (the cash taken, the amount added; the
     * difference is the fund-in fee, in the E-wallet report only), a top-up from outside, a transfer out, wallet to
     * drawer, or an adjustment with its reason. A move of the drawer needs its open shift ($cashup_id). One transaction.
     * $m: kind, amount (what the wallet gains or loses, signed for an adjustment), cash (the drawer's cash, top_up_drawer /
     * to_drawer), reference, reason.
     * @return int the entry's id
     */
    public function move(array $wallet, array $m, ?int $cashup_id, int $by, string $now): int
    {
        return (int) $this->db->transaction(function (object $db) use ($wallet, $m, $cashup_id, $by, $now): int {
            $kind = (string) $m['kind'];
            $amount = (int) $m['amount'];
            $reference = self::reference((string) ($m['reference'] ?? ''));
            if ($this->reference_used((int) $wallet['wallet_id'], $reference)) {
                throw new Wallet_refusal('rpos_ewallet_reference_used');
            }
            [$wallet_delta, $drawer_delta, $fee] = match ($kind) {
                'top_up_drawer' => [$amount, -(int) $m['cash'], max(0, (int) $m['cash'] - $amount)],
                'top_up_outside' => [$amount, 0, 0],
                'transfer_out' => [-$amount, 0, 0],
                'to_drawer' => [-$amount, $amount, 0],
                'adjust' => [$amount, 0, 0],
                default => throw new InvalidArgumentException('radiance-pos e-wallet: no move ' . $kind),
            };
            $row = [
                'wallet_id' => (int) $wallet['wallet_id'], 'kind' => $kind, 'amount' => $kind === 'top_up_drawer' ? (int) $m['cash'] : abs($amount), 'fee' => $fee, 'fee_paid' => '',
                'wallet_delta' => $wallet_delta, 'drawer_delta' => $drawer_delta, 'cashup_id' => $drawer_delta !== 0 ? $cashup_id : null, 'sale_id' => null,
                'reference' => $reference, 'customer_last4' => '', 'reason' => mb_substr(trim((string) ($m['reason'] ?? '')), 0, self::TEXT_MAX), 'employee_id' => $by, 'created_at' => $now,
            ];
            $id = $db->insert('rpos_wallet_entries', $row);
            $this->any = true;
            \Radiance\Activity::log($db, 'wallet.moved', 'rpos_wallet_entries', $id, (string) $wallet['name'] . ' · ' . $kind . ' · ' . ($wallet_delta < 0 ? '-' : '+') . \Radiance\Money::format(abs($wallet_delta))
                . ($row['reason'] !== '' ? ' · ' . $row['reason'] : ''), null, $row, $by);

            return $id;
        });
    }

    /**
     * An entry voided with its reason (the Void permission; only while its shift is open, the caller checks): the
     * entry kept and marked, and the fee's invoice voided the same way a sale is (#97: a VOID number on a machine, the
     * reason "other" with the words), in one transaction. Refused for an entry voided already or one whose invoice a
     * closed Z-Reading holds.
     * @param callable(int $sale_id, string $text): void $void_sale voids the fee's sale (Sales_edit::void)
     */
    public function void(int $entry_id, string $reason, int $by, string $now, callable $void_sale): void
    {
        $this->db->transaction(function (object $db) use ($entry_id, $reason, $by, $now, $void_sale): void {
            $entry = $db->row('SELECT * FROM {rpos_wallet_entries} WHERE entry_id = :id', ['id' => $entry_id]);
            if ($entry === null || $entry['voided_at'] !== null) {
                throw new Wallet_refusal('rpos_ewallet_void_already');
            }
            if (!in_array((string) $entry['kind'], self::SERVICES, true)) {
                // Aikido: the Void permission voids a customer's cash-in or cash-out, never the owner's moves of money
                throw new Wallet_refusal('rpos_ewallet_void_service_only');
            }
            if ($entry['cashup_id'] === null || !self::shift_open($db, (int) $entry['cashup_id'])) {
                // read again under the write lock: a shift closed since the caller looked keeps its entries
                throw new Wallet_refusal('rpos_ewallet_void_closed');
            }
            $reason = mb_substr(trim($reason), 0, self::TEXT_MAX);
            if ($entry['sale_id'] !== null) {
                $void_sale((int) $entry['sale_id'], $reason);
            }
            $db->exec('UPDATE {rpos_wallet_entries} SET voided_at = :at, voided_by = :by, void_reason = :r WHERE entry_id = :id AND voided_at IS NULL',
                ['at' => $now, 'by' => $by, 'r' => $reason, 'id' => $entry_id]);
            $wallet = (string) ($db->value('SELECT name FROM {rpos_wallets} WHERE wallet_id = :w', ['w' => (int) $entry['wallet_id']]) ?? '');
            \Radiance\Activity::log($db, 'wallet.voided', 'rpos_wallet_entries', $entry_id, $wallet . ' · ' . (string) $entry['kind'] . ' ' . \Radiance\Money::format((int) $entry['amount']) . ' · ' . $reason,
                ['voided_at' => null], ['voided_at' => $now, 'void_reason' => $reason, 'sale_id' => $entry['sale_id'] !== null ? (int) $entry['sale_id'] : null], $by);
        });
    }

    /**
     * Whether a cash count is still open, read now inside the caller's transaction (BEGIN IMMEDIATE), never from a
     * cache: not deleted, no closing figures, its shift (migrations/0018) not closed
     */
    private static function shift_open(object $db, int $cashup_id): bool
    {
        $cashup = $db->row('SELECT * FROM {cash_up} WHERE cashup_id = :id', ['id' => $cashup_id]);
        if ($cashup === null || (int) $cashup['deleted'] !== 0 || !Cashup_store::is_open($cashup)) {
            return false;
        }
        try {
            $closed = $db->value('SELECT closed_at FROM {rpos_cash_shifts} WHERE cashup_id = :id', ['id' => $cashup_id]);
        } catch (\PDOException $e) {
            $closed = null; // a shop file the release's migrations have not reached yet: it has no shifts
        }

        return (string) ($closed ?? '') === '';
    }

    // ------------------------------------------------------------------ the E-wallet services report

    /**
     * Per day and wallet between two days (inclusive): cash-ins and cash-outs (how many, how much), fees invoiced,
     * fund-in fees, the first and last counts of the day, and the closing counts that were off
     * @param list<int> $wallets
     * @return list<array<string, mixed>> newest day first
     */
    public function days(array $wallets, string $from_day, string $to_day): array
    {
        if ($wallets === [] || !$this->ready()) {
            return [];
        }
        $in = implode(', ', array_map('intval', $wallets));
        $params = ['from' => $from_day . ' 00:00:00', 'to' => (new DateTimeImmutable($to_day))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
        $out = [];
        $key = static fn (string $day, int $wallet): string => $day . '|' . $wallet;
        $blank = static fn (string $day, int $wallet): array => ['day' => $day, 'wallet_id' => $wallet, 'cash_in' => 0, 'cash_in_n' => 0, 'cash_out' => 0, 'cash_out_n' => 0,
            'fees' => 0, 'fees_n' => 0, 'fund_in' => 0, 'moved' => 0, 'opening' => null, 'closing' => null, 'off' => 0, 'counts' => 0, 'counts_off' => 0];
        foreach ($this->db->select(
            "SELECT substr(created_at, 1, 10) AS day, wallet_id, kind, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount, COALESCE(SUM(fee), 0) AS fee, COALESCE(SUM(wallet_delta), 0) AS delta
             FROM {rpos_wallet_entries} WHERE wallet_id IN ($in) AND voided_at IS NULL AND created_at >= :from AND created_at < :to GROUP BY day, wallet_id, kind",
            $params
        ) as $r) {
            $k = $key((string) $r['day'], (int) $r['wallet_id']);
            $out[$k] ??= $blank((string) $r['day'], (int) $r['wallet_id']);
            $kind = (string) $r['kind'];
            if ($kind === 'cash_in' || $kind === 'cash_out') {
                $out[$k][$kind] += (int) $r['amount'];
                $out[$k][$kind . '_n'] += (int) $r['n'];
                $out[$k]['fees'] += (int) $r['fee'];
                $out[$k]['fees_n'] += (int) $r['fee'] > 0 ? (int) $r['n'] : 0;
            } else {
                $out[$k]['moved'] += (int) $r['delta'];
                if ($kind === 'top_up_drawer') {
                    $out[$k]['fund_in'] += (int) $r['fee'];
                }
            }
        }
        foreach ($this->db->select(
            "SELECT * FROM {rpos_wallet_counts} WHERE wallet_id IN ($in) AND counted_at >= :from AND counted_at < :to ORDER BY counted_at, count_id",
            $params
        ) as $c) {
            $k = $key(substr((string) $c['counted_at'], 0, 10), (int) $c['wallet_id']);
            $out[$k] ??= $blank(substr((string) $c['counted_at'], 0, 10), (int) $c['wallet_id']);
            $out[$k]['opening'] ??= (int) $c['counted'];
            $out[$k]['closing'] = (int) $c['counted'];
            if ((string) $c['moment'] === self::CLOSING) {
                $out[$k]['counts']++;
                $off = (int) $c['counted'] - (int) $c['expected'];
                $out[$k]['off'] += $off;
                $out[$k]['counts_off'] += $off !== 0 ? 1 : 0;
            }
        }
        $rows = array_values($out);
        usort($rows, static fn (array $a, array $b): int => [$b['day'], $a['wallet_id']] <=> [$a['day'], $b['wallet_id']]);

        return $rows;
    }
}

/** A cash-in, cash-out or void refused for a reason the person can fix (its language key) */
final class Wallet_refusal extends RuntimeException
{
}


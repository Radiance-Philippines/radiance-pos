<?php
namespace Radiance\Pos;

/**
 * Every return names its original receipt and its reason (#350; owner, 2026-11-15 dialog "Cashiers keep Return + alert";
 * migrations/0054, rpos_sale_returns; docs/RETURNS.md). Cashiers keep Return with no new permission and it is not tied
 * to Void. What changed: a return pays cash out of the drawer as a void does, so it is never anonymous any more.
 *
 * - What is a return: a sale rung in Return mode, or a minus line in a sale or an invoice (the owner's default: so the
 *   rule can't be dodged by a minus quantity in a normal sale). is_return().
 * - Two fields, checked on the server (check(), run by Register::complete inside the sale's write lock): the reason (one
 *   of REASONS; "other" needs its words) and the original receipt (its POS number, scanned from the receipt's barcode or
 *   typed; with invoices on, its invoice number too). That receipt must be a completed sale (not voided, not on hold, a
 *   quote or a work order, not a return itself), it must hold each returned item, and each item's quantity returned is
 *   at most what it sold less the returns made against it before (a return linked here, or a machine's return document
 *   naming it, #86; a return voided since gives its quantity back). Old imported receipts count: they are sales rows too.
 *   Without both fields, or with anything that doesn't match, nothing is saved: the cart stays and the register says
 *   plainly what to fix.
 * - Kept (record(), in the sale's own transaction): one row of rpos_sale_returns, the activity log's sale.returned
 *   naming the receipt and the reason (SaveRows), and the owner's phone alert (alert(): the void's, #175, to the people
 *   with Reports and not the one who rang it).
 * - The return's receipt says "Return for POS n" and the reason (mark(), modules/sales/views/return_mark.php).
 * - A paired device's return (core/Sync/Push): the apps don't send these fields yet, and a push is never refused for them
 *   (it would hold the device's entries). from_device() keeps it as it came, "no reason or receipt (from a device)",
 *   logged and alerted the same way.
 *
 * Only the shop's SQLite file has the table: the money engine's MemoryStore (the golden master) and a register without
 * Register::$return_rules (the engine's own tests, the seeds) ring returns as before.
 */
final class Returns
{
    /** Why an item comes back, in the order the register offers them */
    public const REASONS = ['wrong_item', 'defective', 'changed_mind', 'exchange', 'other'];
    /** the reason that needs its words */
    public const OTHER = 'other';
    /** the longest reason text kept (the void's, Voids::TEXT_MAX) */
    public const TEXT_MAX = 255;
    /** the longest receipt number read as typed */
    public const RECEIPT_MAX = 64;
    public const REGISTER = 'register';
    public const DEVICE = 'device';
    /**
     * The alert's kind: the void's. admin.radianceph.com sends only the kinds its PushSender::KINDS lists and has no
     * "sale_returned" yet; the title and the tag (sale_returned-<id>) say it is a return
     */
    public const PUSH_KIND = 'sale_voided';

    /** @var \WeakMap<\PDO, bool>|null per connection: the shop file has migration 0054 (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $ready = null;

    /** Whether this shop file keeps the returns' receipts and reasons (migration 0054) */
    public static function ready(object $db): bool
    {
        self::$ready ??= new \WeakMap();
        $key = $db->pdo();
        if (!isset(self::$ready[$key])) {
            self::$ready[$key] = $db->driver() === 'sqlite'
                && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_sale_returns'), '`')]) !== null;
        }

        return self::$ready[$key];
    }

    /**
     * Whether a cart is a return: Return mode, or a line below zero in a sale or an invoice (a quote or a work order is
     * no sale yet: it pays nothing out)
     * @param array<int, Line> $lines
     */
    public static function is_return(string $mode, array $lines): bool
    {
        if ($mode === 'return') {
            return true;
        }
        if ($mode !== 'sale' && $mode !== 'sale_invoice') {
            return false;
        }
        foreach ($lines as $line) {
            if ($line->quantity->sign() < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A reason as posted, checked: [code, text, error language key or null]. The code must be one of REASONS ('' none); the
     * text (one line, at most TEXT_MAX characters, never cut) is required for "other"
     * @return array{0: string, 1: string, 2: ?string}
     */
    public static function reason(mixed $code, mixed $text): array
    {
        $code = is_string($code) ? trim($code) : '';
        $text = self::line($text);
        if (!in_array($code, self::REASONS, true)) {
            return [$code, $text, 'rpos_return_reason_required'];
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            return [$code, $text, 'rpos_return_text_too_long'];
        }
        if ($code === self::OTHER && $text === '') {
            return [$code, $text, 'rpos_return_text_required'];
        }

        return [$code, $text, null];
    }

    /** Typed text as one line ('' for anything else) */
    public static function line(mixed $text): string
    {
        return is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
    }

    /**
     * The sale a typed receipt number names, or null: "POS 12" as the receipt's barcode reads (any case, the space
     * optional), else (invoices on) an invoice number, else the POS number alone ("12")
     */
    public static function receipt_sale(Store $store, string $typed, bool $invoices): ?int
    {
        $typed = trim($typed);
        if ($typed === '' || mb_strlen($typed) > self::RECEIPT_MAX) {
            return null;
        }
        if (preg_match('/^POS\s*(\d{1,15})$/i', $typed, $m) === 1) {
            return $store->rows('sales', ['sale_id' => (int) $m[1]]) !== [] ? (int) $m[1] : null;
        }
        if ($invoices) {
            $rows = $store->rows('sales', ['invoice_number' => $typed]);
            if ($rows !== []) {
                return (int) $rows[0]['sale_id'];
            }
        }
        if (preg_match('/^\d{1,15}$/', $typed) === 1) {
            return $store->rows('sales', ['sale_id' => (int) $typed]) !== [] ? (int) $typed : null;
        }

        return null;
    }

    /**
     * The return checked against its receipt. Returns ['error' => ['key' => language key, 'args' => [...], 'field' =>
     * 'receipt'|'reason'|'text'|'both'] or null, 'link' => ['of' => sale id, 'code' => ..., 'text' => ...] or null].
     * @param array<int, Line> $lines the cart (its lines below zero are what comes back)
     */
    public static function check(Store $store, string $receipt, string $code, string $text, array $lines, bool $invoices): array
    {
        $receipt = trim($receipt);
        [$code, $text, $reason_error] = self::reason($code, $text);
        $no_reason = $reason_error === 'rpos_return_reason_required';
        if ($receipt === '' && $no_reason) {
            return self::refused('rpos_return_both_required', [], 'both');
        }
        if ($receipt === '') {
            return self::refused('rpos_return_receipt_required', [], 'receipt');
        }
        if ($reason_error !== null) {
            return self::refused($reason_error, $reason_error === 'rpos_return_text_too_long' ? [(string) self::TEXT_MAX] : [], $no_reason ? 'reason' : 'text');
        }
        $sale_id = self::receipt_sale($store, $receipt, $invoices);
        if ($sale_id === null) {
            return self::refused('rpos_return_receipt_unknown', [mb_substr($receipt, 0, self::RECEIPT_MAX)], 'receipt');
        }
        $pos = 'POS ' . $sale_id;
        $sale = $store->rows('sales', ['sale_id' => $sale_id])[0];
        if ((int) $sale['sale_status'] === SaveRows::CANCELED) {
            return self::refused('rpos_return_receipt_voided', [$pos], 'receipt');
        }
        if ((int) $sale['sale_status'] !== SaveRows::COMPLETED) {
            return self::refused('rpos_return_receipt_open', [$pos], 'receipt');
        }
        if ((int) $sale['sale_type'] === SaveRows::SALE_TYPE_RETURN) {
            return self::refused('rpos_return_receipt_is_return', [$pos], 'receipt');
        }
        // what the receipt sold, item by item (its lines above zero), and what came back against it before; the most it
        // charged a piece, its line discount taken off, and the serials it sold (Aikido: a return is refunded and
        // identified as the receipt sold it, never at a price or with a serial typed at the register)
        $sold = [];
        $charged = [];
        $serials = [];
        foreach ($store->rows('sales_items', ['sale_id' => $sale_id]) as $row) {
            $quantity = Schema::num('sales_items', 'quantity_purchased', $row['quantity_purchased']);
            if ($quantity->sign() > 0) {
                $item_id = (int) $row['item_id'];
                $sold[$item_id] = ($sold[$item_id] ?? Num::zero())->add($quantity);
                $piece = self::piece($quantity, Schema::num('sales_items', 'item_unit_price', $row['item_unit_price']),
                    Schema::num('sales_items', 'discount', $row['discount']), (int) $row['discount_type']);
                $charged[$item_id] = isset($charged[$item_id]) && $charged[$item_id]->gt($piece) ? $charged[$item_id] : $piece;
                $serial = trim((string) ($row['serialnumber'] ?? ''));
                if ($serial !== '') {
                    $serials[$item_id][$serial] = true;
                }
            }
        }
        $back = [];
        $names = [];
        foreach ($lines as $line) {
            if ($line->quantity->sign() < 0) {
                $back[$line->item_id] = ($back[$line->item_id] ?? Num::zero())->add($line->quantity->neg());
                $names[$line->item_id] = $line->name;
            }
        }
        $before = self::returned_before($store, $sale_id);
        foreach ($back as $item_id => $quantity) {
            if (!isset($sold[$item_id])) {
                return self::refused('rpos_return_not_on_receipt', [$names[$item_id], $pos], 'receipt');
            }
            $earlier = $before[$item_id] ?? Num::zero();
            $left = $sold[$item_id]->sub($earlier);
            if ($quantity->gt($left)) {
                return self::refused('rpos_return_too_many', [$names[$item_id], self::quantity($left->sign() < 0 ? Num::zero() : $left), $pos, self::quantity($sold[$item_id]), self::quantity($earlier)], 'receipt');
            }
        }
        $refund = [];
        $serials_before = self::serials_returned_before($store, $sale_id);
        $serials_now = [];
        foreach ($lines as $line) {
            if ($line->quantity->sign() >= 0) {
                continue;
            }
            $refund[$line->item_id] = ($refund[$line->item_id] ?? Num::zero())->add($line->discounted_total->abs());
            $serial = trim($line->serialnumber);
            if ($serial !== '' || isset($serials[$line->item_id])) {
                if (!isset($serials[$line->item_id][$serial])) {
                    return self::refused('rpos_return_serial_not_on_receipt', [$line->name, $serial === '' ? '-' : $serial, $pos], 'receipt');
                }
                if (isset($serials_before[$line->item_id][$serial]) || isset($serials_now[$line->item_id][$serial])) {
                    return self::refused('rpos_return_serial_returned', [$line->name, $serial, $pos], 'receipt');
                }
                $serials_now[$line->item_id][$serial] = true;
            }
        }
        foreach ($refund as $item_id => $amount) {
            // a centavo over is rounding (a percent discount rounds per line); more is a price the receipt never charged
            $most = Num::bc_mul($back[$item_id], $charged[$item_id], 10)->round(2, Num::HALF_UP);
            if ($amount->gt(Num::bc_add($most, '0.01', 10))) {
                return self::refused('rpos_return_price_over', [$names[$item_id], $most->text(2), $pos], 'receipt');
            }
        }

        return ['error' => null, 'link' => ['of' => $sale_id, 'code' => $code, 'text' => $text]];
    }

    /** What a receipt's line charged a piece, its line discount taken off (as Cart::item_discount works it out) */
    private static function piece(Num $quantity, Num $price, Num $discount, int $discount_type): Num
    {
        $gross = Num::bc_mul($quantity, $price, 10);
        $off = $discount_type === Line::PERCENT ? Num::bc_mul($gross, Num::bc_div($discount, 100, 10), 10) : Num::bc_mul($quantity, $discount, 10);
        if ($off->sign() < 0) {
            $off = Num::zero();
        } elseif ($off->gt($gross)) {
            $off = $gross;
        }

        return Num::bc_div(Num::bc_sub($gross, $off, 10), $quantity, 10);
    }

    /** @return array{error: array{key: string, args: list<string>, field: string}, link: null} */
    private static function refused(string $key, array $args, string $field): array
    {
        return ['error' => ['key' => $key, 'args' => $args, 'field' => $field], 'link' => null];
    }

    /** A quantity as people say it: 2, 1.5 */
    public static function quantity(Num $quantity): string
    {
        $text = $quantity->text(3);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * What came back against a receipt before, item_id => quantity: the lines below zero of the completed returns that
     * name it (a row here, or a BIR machine's return document, #86); a return voided since counts nothing
     * @return array<int, Num>
     */
    public static function returned_before(Store $store, int $receipt): array
    {
        if (!$store instanceof SqliteStore) {
            return [];
        }
        $db = $store->db();
        $ids = [];
        if (self::ready($db)) {
            $ids[] = 'SELECT sale_id FROM {rpos_sale_returns} WHERE return_of = :r';
        }
        if (Voids::ready($db)) {
            $ids[] = "SELECT sale_id FROM {rpos_machine_sales} WHERE ref_sale_id = :r AND kind = 'return'";
        }
        if ($ids === []) {
            return [];
        }
        $rows = $db->select('SELECT i.item_id, SUM(-i.quantity_purchased) AS q FROM {sales_items} i JOIN {sales} s ON s.sale_id = i.sale_id
            WHERE i.quantity_purchased < 0 AND s.sale_status = :done AND s.sale_id <> :r AND s.sale_id IN (' . implode(' UNION ', $ids) . ')
            GROUP BY i.item_id', ['r' => $receipt, 'done' => SaveRows::COMPLETED]);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['item_id']] = Schema::num('sales_items', 'quantity_purchased', (int) $row['q']);
        }

        return $out;
    }

    /**
     * The serials that came back against a receipt before, item_id => serial => true (the same completed returns as
     * returned_before())
     * @return array<int, array<string, true>>
     */
    public static function serials_returned_before(Store $store, int $receipt): array
    {
        if (!$store instanceof SqliteStore) {
            return [];
        }
        $db = $store->db();
        $ids = [];
        if (self::ready($db)) {
            $ids[] = 'SELECT sale_id FROM {rpos_sale_returns} WHERE return_of = :r';
        }
        if (Voids::ready($db)) {
            $ids[] = "SELECT sale_id FROM {rpos_machine_sales} WHERE ref_sale_id = :r AND kind = 'return'";
        }
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($db->select("SELECT i.item_id, i.serialnumber FROM {sales_items} i JOIN {sales} s ON s.sale_id = i.sale_id
            WHERE i.quantity_purchased < 0 AND i.serialnumber <> '' AND s.sale_status = :done AND s.sale_id <> :r AND s.sale_id IN (" . implode(' UNION ', $ids) . ')',
            ['r' => $receipt, 'done' => SaveRows::COMPLETED]) as $row) {
            $out[(int) $row['item_id']][trim((string) $row['serialnumber'])] = true;
        }

        return $out;
    }

    /**
     * Keep a return's receipt and reason, inside its sale's own transaction (SaveRows::save). A file without migration
     * 0054 (the minutes of a release before tools/migrate.php runs) only logs it, so a return never fails for its record.
     */
    public static function record(Store $store, int $sale_id, ?int $of, ?string $code, string $text, string $source, ?int $device_id, int $by, string $now): void
    {
        if (!$store instanceof SqliteStore) {
            return;
        }
        $db = $store->db();
        if (!self::ready($db)) {
            error_log('radiance-pos: the receipt and reason of return ' . $sale_id . ' are not kept: this shop file has no rpos_sale_returns yet (tools/migrate.php)');

            return;
        }
        try {
            $db->insert('rpos_sale_returns', ['sale_id' => $sale_id, 'return_of' => $of, 'reason_code' => $code, 'reason_text' => mb_substr($text, 0, self::TEXT_MAX),
                'source' => $source, 'device_id' => $device_id, 'created_by' => $by, 'created_at' => $now]);
        } catch (\PDOException $e) {
            // the sale is new, so its row cannot exist: a refusal here undoes the whole return, never half of it
            throw new StoreError('radiance-pos: the receipt and reason of return ' . $sale_id . ' were not kept: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * A return's receipt and reason as kept (rpos_sale_returns): ['of' => ?int, 'code' => ?string, 'text' => string,
     * 'source' => string], or null (no row: a sale, or a return rung before #350)
     */
    public static function of_sale(object $db, int $sale_id): ?array
    {
        if (!self::ready($db)) {
            return null;
        }
        $row = $db->row('SELECT return_of, reason_code, reason_text, source FROM {rpos_sale_returns} WHERE sale_id = :id', ['id' => $sale_id]);
        if ($row === null) {
            return null;
        }

        return ['of' => $row['return_of'] !== null ? (int) $row['return_of'] : null, 'code' => $row['reason_code'] !== null ? (string) $row['reason_code'] : null,
            'text' => (string) $row['reason_text'], 'source' => (string) $row['source']];
    }

    /**
     * The reason in a language's words: the reason's name ("Wrong item"), its words after it; "other" its words alone;
     * none: "no reason or receipt (from a device)"
     */
    public static function reason_words(string $language, ?string $code, string $text): string
    {
        if ($code === null || !in_array($code, self::REASONS, true)) {
            return \Radiance\Lang::in($language, 'rpos_return', 'rpos_return_from_device');
        }
        if ($code === self::OTHER && $text !== '') {
            return $text;
        }

        return \Radiance\Lang::in($language, 'rpos_return', 'rpos_return_reason_' . $code) . ($text !== '' ? ': ' . $text : '');
    }

    /** What the activity log says of a return's receipt and reason: "return of POS 40658 · wrong_item: words" */
    public static function summary(?int $of, ?string $code, string $text, string $source): string
    {
        if ($of === null && $code === null) {
            return 'no reason or receipt (from a device)';
        }
        $parts = ['return of ' . ($of !== null ? 'POS ' . $of : 'no receipt')];
        $parts[] = $code !== null ? $code . ($text !== '' ? ': ' . $text : '') : 'no reason';
        if ($source === self::DEVICE) {
            $parts[] = 'from a device';
        }

        return implode(' · ', $parts);
    }

    /**
     * The phone alert of a return, as a void's (#175, core/Push; Sales_edit::void_alert): "Return · ₱35.00", "POS 40662
     * for POS 40658, by Jeana · Wrong item", to the people with Reports, not the one who rang it; in the return's own
     * transaction. Returns the alerts queued.
     */
    public static function alert(object $db, int $sale_id, ?int $of, ?string $code, string $text, int $by, string $now): int
    {
        if ($db instanceof Store) {
            if (!$db instanceof SqliteStore) {
                return 0;
            }
            $db = $db->db();
        }
        $to = \Radiance\Push::with_grant($db, 'reports', [$by]);
        if ($to === []) {
            return 0;
        }
        // what went back to the customer: the return's lines, as the void's alert works out a sale's amount
        $amount = (int) round(abs((float) $db->value('SELECT SUM(CASE WHEN discount_type = 0 THEN quantity_purchased * item_unit_price * (10000 - discount) / 10000000.0'
            . ' ELSE quantity_purchased * (item_unit_price - discount) / 1000.0 END) FROM {sales_items} WHERE sale_id = :id AND quantity_purchased < 0', ['id' => $sale_id])));
        $who = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $by]);
        $name = trim((string) ($who['first_name'] ?? '') . ' ' . (string) ($who['last_name'] ?? ''));

        return \Radiance\Push::add($db, $to, self::PUSH_KIND, static function (string $l) use ($sale_id, $of, $amount, $name, $code, $text): array {
            $title = \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_return_title', \Radiance\Money::format($amount));
            $body = $of !== null
                ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_return_body', (string) $sale_id, (string) $of, $name, self::reason_words($l, $code, $text))
                : \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_return_body_none', (string) $sale_id, $name, self::reason_words($l, $code, $text));

            return [$title, $body];
        }, 'sales/receipt/' . $sale_id, 'sale_returned-' . $sale_id, $now);
    }

    /**
     * A sale a paired device pushed (core/Sync/Push, after its batch was applied): when it is a completed return (a Return,
     * or a sale or invoice with a minus line) and has no row yet, it is kept as it came, with no receipt and no reason
     * (the apps don't send them yet, docs/RETURNS.md), logged (sale.returned, "no reason or receipt (from a device)") and
     * alerted. Never throws: a push is never refused or undone for it. Returns whether it was kept now.
     */
    public static function from_device(object $db, int $sale_id, int $device_id, string $now): bool
    {
        try {
            if (!self::ready($db)) {
                return false;
            }
            $sale = $db->row('SELECT sale_id, sale_status, sale_type, employee_id FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]);
            if ($sale === null || (int) $sale['sale_status'] !== SaveRows::COMPLETED) {
                return false;
            }
            $type = (int) $sale['sale_type'];
            $minus = $db->value('SELECT 1 FROM {sales_items} WHERE sale_id = :id AND quantity_purchased < 0 LIMIT 1', ['id' => $sale_id]) !== null;
            if (!($type === SaveRows::SALE_TYPE_RETURN || ($minus && in_array($type, [SaveRows::SALE_TYPE_POS, SaveRows::SALE_TYPE_INVOICE], true)))) {
                return false;
            }
            $by = (int) $sale['employee_id'];

            return (bool) $db->transaction(static function (object $db) use ($sale_id, $device_id, $now, $by): bool {
                if ($db->value('SELECT 1 FROM {rpos_sale_returns} WHERE sale_id = :id', ['id' => $sale_id]) !== null) {
                    return false;
                }
                $db->insert('rpos_sale_returns', ['sale_id' => $sale_id, 'return_of' => null, 'reason_code' => null, 'reason_text' => '',
                    'source' => self::DEVICE, 'device_id' => $device_id, 'created_by' => $by, 'created_at' => $now]);
                \Radiance\Activity::log($db, 'sale.returned', 'sales', $sale_id, 'POS ' . $sale_id . ' · ' . self::summary(null, null, '', self::DEVICE) . ' · device ' . $device_id,
                    null, ['return_of' => null, 'reason' => null, 'source' => self::DEVICE, 'device_id' => $device_id], $by);
                self::alert($db, $sale_id, null, null, '', $by, $now);

                return true;
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos: the return ' . $sale_id . ' from device ' . $device_id . ' was not noted: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * What a return's receipt prints (#350): "Return for POS 40658" and the reason in the page's words; null for a sale
     * that is no return with a row
     * @return array{for: ?string, reason: string}|null
     */
    public static function mark(object $db, int $sale_id): ?array
    {
        $link = self::of_sale($db, $sale_id);
        if ($link === null) {
            return null;
        }

        return [
            'for' => $link['of'] !== null ? 'POS ' . $link['of'] : null,
            'reason' => self::reason_words(\Radiance\Lang::code(), $link['code'], $link['text']),
        ];
    }
}

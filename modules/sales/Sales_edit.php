<?php

use Radiance\Pos\DiscountBuyer;
use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Schema;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Takings;
use Radiance\Pos\Voids;

/**
 * A saved sale from Daily Sales (edit, save, void): no framework, unit-tested on a shop file.
 *
 * A COMPLETED sale is never changed (#97; owner, 2026-10-25: "Void with reason" = no edits after completion; a mistake
 * is voided with a reason and its own void number, then rung again; every action logged. BIR: RMC 5-2021 Annex B 10(c)
 * "The transaction can be voided, but not modified once posted"; RMO 24-2023 IV(5)(b) "the sales data must not be
 * capable of being manipulated"; NIRC Sec. 264-B). That is a sale, an invoice, a return and a completed work order, and
 * a voided (canceled) sale too: plan() and apply() refuse them (locked()), and the shop file refuses any change of its
 * rows (migration 0014's triggers). What is left on such a sale:
 *   - void(): with a reason (Voids::REASONS; the text required for "other"), recorded with who and when, the machine's
 *     VOID number on a BIR machine (#86), the stock back once ("Deleting sale n"), final: there is
 *     no restore (a canceled sale never turns suspended, to be completed again under the same number). On a
 *     machine, a sale whose Z-Reading is closed is not voided (RMO 24-2023 IV(5)(f): no adjustment of a day after its
 *     Z): it is returned (Return mode, its receipt).
 *   - note(): a note added to the sale's record in the activity log, with who and when. It never changes the sale: not
 *     its comment, not its receipt, not a figure (DECISIONS.md, #97).
 * A SUSPENDED sale (a quote, an open work order) is not an invoice yet: its Update dialog edits it as before. Edit
 * changes the sale's date, customer, employee, comment and invoice number, the type of each payment (the amounts are
 * never edited: "In order to maintain tradition the only element that can change on prior payments is the payment
 * type"), a refund given another way than cash (the payment becomes that type, amount less refund), and adds one
 * payment when the sale still has a balance due. With these on purpose (DECISIONS.md, Fixed on purpose):
 *   - a payment is changed only if it belongs to this sale (never any posted payment_id);
 *   - an existing payment is never deleted, not one whose amount is 0 either: that is the change
 *     row of a sale paid with GCash (Cash 0.00, refund 95.00), so saving a comment never moves 95.00 in the day's totals;
 *   - a payment keeps its own type when the form did not offer it (Due, Check, Debit Card on old sales: the
 *     select has no such option and the browser sends the first one, so Due would become Cash); a gift card payment keeps
 *     its type; a posted type must be one the form offered;
 *   - the new payment's amount is read as an amount ("1,000.00"), not as text;
 *   - the invoice number is kept when the form does not show it (invoices off: never NULL), and must be
 *     unique on the server too, not only in the browser;
 *   - the date must parse (refused, never a PHP error); the customer must exist (or none); the employee must exist;
 *   - a sale whose customer changes takes its reward points with it (never left on the old customer, so a
 *     later re-save never takes them from the new one);
 *   - everything (sale, payments, stock dates, points) is written in one transaction.
 * The special-discount buyer a completed sale was given to (#85) is shown, never changed: #85's correction of a typo is
 * gone with the rest of the edits (a wrong buyer is a wrong sale: void it and ring it again).
 */
final class Sales_edit
{
    /** Sale::save's "no new payment" choice in the dialog */
    public const UNASSIGNED = '--';
    /** the longest note added to a sale */
    public const NOTE_MAX = 500;

    public function __construct(private object $db, private SqliteStore $store, private Shop $shop)
    {
    }

    /** The stored payments of a sale in its index's order ((sale_id, payment_type)) */
    public function payments(int $sale_id): array
    {
        $rows = $this->store->rows('sales_payments', ['sale_id' => $sale_id]);
        usort($rows, static fn ($a, $b) => strcasecmp((string) $a['payment_type'], (string) $b['payment_type']) ?: $a['payment_id'] <=> $b['payment_id']);

        return $rows;
    }

    /**
     * Sales::edit(): what the dialog shows. balance_due: round(amount_due - tendered + refund) (0 when
     * negative and the shop does not round cash), shown with a new payment row when it is not 0. locked: a completed
     * or voided sale (read-only, #97), with its void (Voids::latest), the closed Z that holds it (closed_z) and its
     * notes (Activity::notes).
     */
    public function form(int $sale_id): ?array
    {
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        if ($sale === null) {
            return null;
        }
        $info = (new Takings($this->shop, $this->store))->sale($sale_id);
        $balance = Num::zero();
        if ($info !== null) {
            $balance = $info['amount_due']->sub($info['amount_tendered'])->add($info['cash_refund'])->round($this->shop->currency_decimals);
            if (!$this->shop->cash_rounding() && $balance->sign() < 0) {
                $balance = Num::zero();
            }
        }
        $name = static fn (?array $p): string => $p === null ? '' : trim($p['first_name'] . ' ' . $p['last_name']);
        $customer = $sale['customer_id'] !== null ? $this->db->row('SELECT p.first_name, p.last_name, p.email FROM {people} p JOIN {customers} c ON c.person_id = p.person_id WHERE p.person_id = :id', ['id' => (int) $sale['customer_id']]) : null;
        $employee = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => (int) $sale['employee_id']]);

        $buyer = $this->store->discount_buyer($sale_id);
        if ($buyer !== null) {
            $buyer['id_label'] = DiscountBuyer::id_label((string) $buyer['code']);
        }

        return [
            'sale' => $sale,
            'info' => $info,
            'payments' => $this->payments($sale_id),
            'balance_due' => $balance,
            'customer_name' => $name($customer),
            'customer_email' => (string) ($customer['email'] ?? ''),
            'employee_name' => $name($employee),
            'buyer' => $buyer,
            'locked' => self::locked($sale),
            'void' => (int) $sale['sale_status'] === SaveRows::CANCELED ? Voids::latest($this->db, $sale_id) : null,
            'closed_z' => (int) $sale['sale_status'] === SaveRows::COMPLETED ? $this->closed_z($sale_id) : null,
            'notes' => \Radiance\Activity::notes($this->db, $sale_id),
            // #350: a return's original receipt and reason (Returns::mark), null for a sale
            'return' => \Radiance\Pos\Returns::mark($this->db, $sale_id),
        ];
    }

    /**
     * Sales::save(): the posted dialog checked against the stored sale. Returns ['errors' => list of language keys
     * (with arguments), 'sale' => columns to write, 'payments' => [['update'|'insert', payment_id|null, row]]].
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $options the payment types the dialog offered (value => label)
     * @param callable(string): ?Num $parse the shop's reading of a typed amount (Display::parse)
     * @param bool $invoice_field the dialog showed the invoice number (invoices on)
     */
    public function plan(int $sale_id, array $post, array $options, callable $parse, string $date_format, bool $invoice_field): array
    {
        $field = static fn (string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        if ($sale === null) {
            return ['errors' => [['sales_unsuccessfully_updated']], 'sale' => [], 'payments' => []];
        }
        if (self::locked($sale)) {
            return ['errors' => [['rpos_void_locked']], 'sale' => [], 'payments' => []];
        }
        $errors = [];

        $date = DateTimeImmutable::createFromFormat('!' . $date_format, trim($field('date')));
        $parse_errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($parse_errors !== false && ($parse_errors['warning_count'] > 0 || $parse_errors['error_count'] > 0))) {
            $errors[] = ['sales_date_required'];
        }

        $customer_id = trim($field('customer_id'));
        if ($customer_id !== '' && (!ctype_digit($customer_id) || $this->db->value('SELECT 1 FROM {customers} WHERE person_id = :id', ['id' => (int) $customer_id]) === null)) {
            $errors[] = ['rpos_sales_customer_unknown'];
            $customer_id = (string) $sale['customer_id'];
        }
        $employee_id = trim($field('employee_id'));
        if (!ctype_digit($employee_id) || $this->db->value('SELECT 1 FROM {employees} WHERE person_id = :id', ['id' => (int) $employee_id]) === null) {
            $errors[] = ['rpos_sales_employee_unknown'];
        }

        $invoice = $sale['invoice_number'];
        if ($invoice_field) {
            $invoice = trim($field('invoice_number')) === '' ? null : mb_substr(trim($field('invoice_number')), 0, 32);
            if ($invoice !== null && $this->db->value('SELECT 1 FROM {sales} WHERE invoice_number = :n AND sale_id <> :id', ['n' => $invoice, 'id' => $sale_id]) !== null) {
                $errors[] = ['sales_invoice_number_duplicate', $invoice];
            }
        }

        $info = (new Takings($this->shop, $this->store))->sale($sale_id);
        $amount_due = $info['amount_due'] ?? Num::zero();
        $posted = [];
        $count = max(0, min(100, (int) $field('number_of_payments')));
        for ($i = 0; $i < $count; $i++) {
            $posted[$field('payment_id_' . $i)] = ['type' => $field('payment_type_' . $i), 'refund_type' => $field('refund_type_' . $i)];
        }

        $payments = [];
        $tendered = Num::zero();
        foreach ($this->payments($sale_id) as $row) {
            $stored_type = (string) $row['payment_type'];
            $amount = Schema::num('sales_payments', 'payment_amount', $row['payment_amount']);
            $refund = Schema::num('sales_payments', 'cash_refund', $row['cash_refund']);
            $is_card = str_contains($stored_type, Payment::GIFT_CARD);
            $sent = $posted[(string) $row['payment_id']] ?? null;
            $type = $stored_type;
            if (!$is_card && $sent !== null && ($sent['type'] === $stored_type || isset($options[$sent['type']]))) {
                $type = $sent['type'];
            }
            $adjustment = $type === Payment::CASH_ADJUSTMENT ? 1 : 0;
            if (!$adjustment) {
                $tendered = $tendered->add($amount)->sub($refund);
            }
            $refund_type = $is_card || $sent === null || !isset($options[$sent['refund_type']]) ? Payment::CASH : $sent['refund_type'];
            // a refund not given in cash becomes a payment of that type (a "non-cash refund")
            if (!str_contains($refund_type, Payment::CASH) && $refund->sign() > 0) {
                $type = $refund_type;
                $amount = $amount->sub($refund);
                $refund = Num::zero();
            }
            $new = ['payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund, 'cash_adjustment' => $adjustment];
            $old = ['payment_type' => $stored_type, 'payment_amount' => Schema::num('sales_payments', 'payment_amount', $row['payment_amount']),
                'cash_refund' => Schema::num('sales_payments', 'cash_refund', $row['cash_refund']), 'cash_adjustment' => (int) $row['cash_adjustment']];
            if ($new['payment_type'] !== $old['payment_type'] || !$new['payment_amount']->eq($old['payment_amount']) || !$new['cash_refund']->eq($old['cash_refund']) || $new['cash_adjustment'] !== $old['cash_adjustment']) {
                $payments[] = ['update', (int) $row['payment_id'], $new];
            }
        }

        $new_type = $field('payment_type_new');
        if ($new_type !== '' && $new_type !== self::UNASSIGNED) {
            $amount = $parse($field('payment_amount_new'));
            if (!isset($options[$new_type]) || $amount === null) {
                $errors[] = ['sales_must_enter_numeric'];
            } elseif (!$amount->is_zero()) {
                $refund = Num::zero();
                $adjustment = $new_type === Payment::CASH_ADJUSTMENT ? 1 : 0;
                if (!$adjustment) {
                    $tendered = $tendered->add($amount);
                    if ($tendered->gt($amount_due)) {
                        $refund = $tendered->sub($amount_due);
                    }
                }
                $payments[] = ['insert', null, ['payment_type' => $new_type, 'payment_amount' => $amount->round(2), 'cash_refund' => $refund->round(2), 'cash_adjustment' => $adjustment]];
            }
        }

        return [
            'errors' => $errors,
            'sale' => [
                'sale_time' => $date === false ? (string) $sale['sale_time'] : $date->format('Y-m-d H:i:s'),
                'customer_id' => $customer_id === '' ? null : (int) $customer_id,
                'employee_id' => (int) $employee_id,
                'comment' => mb_substr($field('comment'), 0, 65535),
                'invoice_number' => $invoice,
            ],
            'payments' => $payments,
        ];
    }

    /** Writes a plan from plan() (no errors) in one transaction; a completed or voided sale is refused (Sales_locked) */
    public function apply(int $sale_id, array $plan, int $employee_id, string $now): void
    {
        $this->store->transaction(function () use ($sale_id, $plan, $employee_id, $now): void {
            $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
            if ($sale === null || self::locked($sale)) {
                throw new Sales_locked('radiance-pos: sale ' . $sale_id . ' is not a suspended sale: it is never changed (#97)');
            }
            $old_customer = $sale['customer_id'] !== null ? (int) $sale['customer_id'] : null;
            $new_customer = $plan['sale']['customer_id'];
            if ($old_customer !== $new_customer) {
                $this->move_points($sale_id, $old_customer, $new_customer);
            }
            $this->db->exec('UPDATE {inventory} SET trans_date = :d WHERE trans_comment = :c', ['d' => $plan['sale']['sale_time'], 'c' => 'POS ' . $sale_id]);
            $this->store->update('sales', ['sale_id' => $sale_id], $plan['sale']);
            foreach ($plan['payments'] as [$what, $payment_id, $row]) {
                if ($what === 'update') {
                    $this->store->update('sales_payments', ['payment_id' => $payment_id, 'sale_id' => $sale_id], $row);
                } else {
                    $this->store->insert('sales_payments', $row + ['sale_id' => $sale_id, 'employee_id' => $employee_id, 'payment_time' => $now, 'reference_code' => '']);
                }
            }
            \Radiance\Activity::log($this->db, 'sale.edited', 'sales', $sale_id, 'POS ' . $sale_id . ' (suspended)',
                ['sale_time' => $sale['sale_time'], 'customer_id' => $sale['customer_id'], 'employee_id' => $sale['employee_id'], 'comment' => $sale['comment'], 'invoice_number' => $sale['invoice_number']],
                $plan['sale'] + ['payments' => count($plan['payments'])], $employee_id);
        });
    }

    /** The points a sale earned and used go from its old customer to the new one (none: they are simply taken off) */
    private function move_points(int $sale_id, ?int $from, ?int $to): void
    {
        $net = 0.0;
        foreach ($this->store->rows('sales_reward_points', ['sale_id' => $sale_id]) as $row) {
            $net += (float) $row['earned'] - (float) $row['used'];
        }
        if ($net == 0.0) {
            return;
        }
        foreach ([[$from, -$net], [$to, $net]] as [$person, $change]) {
            if ($person === null || $this->store->customer($person) === null) {
                continue;
            }
            $points = (int) ($this->store->customer($person)['points'] ?? 0);
            $this->store->update('customers', ['person_id' => $person], ['points' => Num::of($points + $change)]);
        }
    }

    /** A completed or voided sale is never changed; only a suspended sale (a quote, an open work order) is */
    public static function locked(array $sale): bool
    {
        return (int) $sale['sale_status'] !== SaveRows::SUSPENDED;
    }

    /**
     * On a BIR machine: the closed Z-Reading that holds this sale's invoice (or return) number, [z_counter, closed_at,
     * number, kind], or null (no machine number, or its Z is still open). After its Z a sale is returned, not voided
     * (RMO 24-2023 IV(5)(f): "sales transactions or adjustments reflecting the same sales operation date after the
     * 'Z-Reading' was generated must not be allowed").
     */
    public function closed_z(int $sale_id): ?array
    {
        if (!Voids::ready($this->db)) {
            return null;
        }
        $row = $this->db->row(
            "SELECT z.z_counter, z.closed_at, e.number, e.kind FROM {rpos_machine_sales} e
             JOIN {rpos_z_readings} z ON z.machine_id = e.machine_id
                AND ((e.kind = 'sale' AND z.end_invoice >= e.number) OR (e.kind = 'return' AND z.end_return >= e.number))
             WHERE e.sale_id = :id AND NOT EXISTS (SELECT 1 FROM {rpos_voids} v WHERE v.entry_id = e.entry_id)
             ORDER BY e.entry_id DESC, z.z_counter ASC LIMIT 1",
            ['id' => $sale_id]
        );

        return $row === null ? null : ['z_counter' => (int) $row['z_counter'], 'closed_at' => (string) $row['closed_at'], 'number' => (int) $row['number'], 'kind' => (string) $row['kind']];
    }

    /**
     * Void a completed sale (sales_delete; the caller checks the grant): with its reason, recorded with who and when
     * and, on a BIR machine, the machine's next VOID number; its stock back, once; final. Returns ['errors' => list
     * of [language key, ...arguments], 'void' => the void recorded (Voids::latest) or null].
     */
    public function void(int $sale_id, int $by, string $now, mixed $code, mixed $text): array
    {
        [$code, $text, $error] = Voids::reason($code, $text);
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        if ($sale === null) {
            return ['errors' => [['rpos_sales_receipt_not_found']], 'void' => null];
        }
        if ((int) $sale['sale_status'] === SaveRows::CANCELED) {
            return ['errors' => [['rpos_void_already']], 'void' => null];
        }
        if ((int) $sale['sale_status'] !== SaveRows::COMPLETED) {
            return ['errors' => [['rpos_void_not_completed']], 'void' => null];
        }
        if ($error !== null) {
            return ['errors' => [[$error, (string) Voids::TEXT_MAX]], 'void' => null];
        }
        $after_z = fn (array $closed): array => ['errors' => [['rpos_void_after_z', str_pad((string) $closed['number'], 9, '0', STR_PAD_LEFT), (string) $closed['z_counter'], 'POS ' . $sale_id]], 'void' => null];
        $closed = $this->closed_z($sale_id);
        if ($closed !== null) {
            return $after_z($closed);
        }
        $this->store->transaction(function () use ($sale_id, $by, $now, $code, $text, &$closed): void {
            // read again inside the write lock: a second click, or someone else first, voids nothing twice
            $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
            if ($sale === null || (int) $sale['sale_status'] !== SaveRows::COMPLETED) {
                throw new Sales_locked('radiance-pos: sale ' . $sale_id . ' was voided meanwhile');
            }
            // and its Z (Aikido: a Z closed between the check above and this lock): after it, nothing is voided
            $closed = $this->closed_z($sale_id);
            if ($closed !== null) {
                return;
            }
            (new SaveRows($this->shop, $this->store, $now))->delete_sale($sale_id, $by, true, null, ['code' => $code, 'text' => $text]);
            $this->void_alert($sale_id, $by, $now, (string) $code, (string) $text);
        });
        if ($closed !== null) {
            return $after_z($closed);
        }

        return ['errors' => [], 'void' => Voids::latest($this->db, $sale_id)];
    }

    /**
     * The phone alert of a void (#175, core/Push): "Sale voided · ₱540.00", "POS 1234, by Mark · Wrong price", to the
     * people with Reports, not the one who voided it; in the void's own transaction
     */
    private function void_alert(int $sale_id, int $by, string $now, string $code, string $text): void
    {
        $to = \Radiance\Push::with_grant($this->db, 'reports', [$by]);
        if ($to === []) {
            return;
        }
        $amount = (int) round((float) $this->db->value('SELECT SUM(CASE WHEN discount_type = 0 THEN quantity_purchased * item_unit_price * (10000 - discount) / 10000000.0'
            . ' ELSE quantity_purchased * (item_unit_price - discount) / 1000.0 END) FROM {sales_items} WHERE sale_id = :id', ['id' => $sale_id]));
        $who = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $by]);
        $name = trim((string) ($who['first_name'] ?? '') . ' ' . (string) ($who['last_name'] ?? ''));
        \Radiance\Push::add($this->db, $to, 'sale_voided', static function (string $l) use ($sale_id, $amount, $name, $code, $text): array {
            $reason = $code === 'other' && $text !== '' ? $text : \Radiance\Lang::in($l, 'rpos_void', 'rpos_void_reason_' . $code) . ($text !== '' ? ': ' . $text : '');

            return [\Radiance\Lang::in($l, 'rpos_push', 'rpos_push_void_title', \Radiance\Money::format($amount)), \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_void_body', (string) $sale_id, $name, $reason)];
        }, 'sales/receipt/' . $sale_id, 'sale_voided-' . $sale_id, $now);
    }

    /**
     * A note added to a sale (any sale): kept in the activity log with who and when (sale.note), shown under the sale in
     * its dialog. It changes nothing of the sale. Returns the errors ([language key, ...arguments]).
     */
    public function note(int $sale_id, mixed $text, int $by): array
    {
        $text = is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
        if ($this->store->rows('sales', ['sale_id' => $sale_id]) === []) {
            return [['rpos_sales_receipt_not_found']];
        }
        if ($text === '') {
            return [['rpos_void_note_empty']];
        }
        if (mb_strlen($text) > self::NOTE_MAX) {
            return [['rpos_void_note_too_long', (string) self::NOTE_MAX]];
        }
        \Radiance\Activity::log($this->db, 'sale.note', 'sales', $sale_id, $text, null, null, $by);

        return [];
    }
}

/** A change of a completed or voided sale, refused (#97) */
final class Sales_locked extends \RuntimeException
{
}

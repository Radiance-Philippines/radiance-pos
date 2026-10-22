<?php

use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Schema;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Takings;

/**
 * Changing a saved sale from Daily Sales (RadOSPOS Sales::edit / save / delete / restore, Sale::update,
 * delete_list, restore_list): no framework, unit-tested on a shop file.
 *
 * Edit (the Update dialog) changes the sale's date, customer, employee, comment and invoice number, the type of
 * each payment (the amounts are never edited: "In order to maintain tradition the only element that can change on
 * prior payments is the payment type"), a refund given another way than cash (the payment becomes that type,
 * amount less refund), and adds one payment when the sale still has a balance due. The stock moves of the sale
 * ("POS n") follow the new date. As OSPOS, with these fixed (DECISIONS.md, Fixed on purpose):
 *   - a payment is changed only if it belongs to this sale (OSPOS updated any posted payment_id);
 *   - an existing payment is never deleted: OSPOS deleted every payment whose amount was 0, which is the change
 *     row of a sale paid with GCash (Cash 0.00, refund 95.00), so saving a comment moved 95.00 in the day's totals;
 *   - a payment keeps its own type when the form did not offer it (Due, Check, Debit Card on old sales: OSPOS's
 *     select had no such option, the browser sent the first one, so Due became Cash); a gift card payment keeps
 *     its type; a posted type must be one the form offered;
 *   - the new payment's amount is read as an amount ("1,000.00"), not as text;
 *   - the invoice number is kept when the form does not show it (invoices off: OSPOS saved NULL), and must be
 *     unique on the server too (OSPOS only checked it in the browser);
 *   - the date must parse (OSPOS failed with a PHP error); the customer must exist (or none); the employee must exist;
 *   - a sale whose customer changes takes its reward points with it (OSPOS left them on the old customer, and a
 *     later re-save took them from the new one);
 *   - everything (sale, payments, stock dates, points) is written in one transaction.
 * Delete (sales_delete): the sale becomes canceled; a completed sale gives its stock back ("Deleting sale n"), as
 * OSPOS (SaveRows::delete_sale). Gift card and reward point payments stay as OSPOS leaves them (charged): a
 * restored sale then completed again gives them back and takes them anew, once.
 * Restore (sales_delete): a canceled sale becomes suspended, to be resumed at the register, as OSPOS. Fixed: only a
 * canceled sale (OSPOS turned any sale into a suspended one: a completed sale then completed again took its stock
 * twice).
 */
final class Sales_edit
{
    /** Sale::save's "no new payment" choice in the dialog */
    public const UNASSIGNED = '--';

    public function __construct(private object $db, private SqliteStore $store, private Shop $shop)
    {
    }

    /** The stored payments of a sale in OSPOS's order (its (sale_id, payment_type) index) */
    public function payments(int $sale_id): array
    {
        $rows = $this->store->rows('sales_payments', ['sale_id' => $sale_id]);
        usort($rows, static fn ($a, $b) => strcasecmp((string) $a['payment_type'], (string) $b['payment_type']) ?: $a['payment_id'] <=> $b['payment_id']);

        return $rows;
    }

    /**
     * Sales::edit(): what the dialog shows. balance_due: OSPOS's round(amount_due - tendered + refund) (0 when
     * negative and the shop does not round cash), shown with a new payment row when it is not 0.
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

        return [
            'sale' => $sale,
            'info' => $info,
            'payments' => $this->payments($sale_id),
            'balance_due' => $balance,
            'customer_name' => $name($customer),
            'customer_email' => (string) ($customer['email'] ?? ''),
            'employee_name' => $name($employee),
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

    /** Writes a plan from plan() (no errors) in one transaction */
    public function apply(int $sale_id, array $plan, int $employee_id, string $now): void
    {
        $this->store->transaction(function () use ($sale_id, $plan, $employee_id, $now): void {
            $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0];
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

    /**
     * Sale::delete_list(): each sale not yet canceled becomes canceled; a completed one gives its stock back.
     * Returns how many were deleted.
     * @param list<int> $ids
     */
    public function delete(array $ids, int $employee_id, string $now): int
    {
        return (int) $this->store->transaction(function () use ($ids, $employee_id, $now): int {
            $done = 0;
            $saver = new SaveRows($this->shop, $this->store, $now);
            foreach (array_unique($ids) as $sale_id) {
                $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
                if ($sale === null || (int) $sale['sale_status'] === SaveRows::CANCELED) {
                    continue;
                }
                $saver->delete_sale($sale_id, $employee_id, true);
                $done++;
            }

            return $done;
        });
    }

    /**
     * Sale::restore_list(): a canceled sale becomes suspended (resumed and completed at the register, it takes its
     * stock again). Returns how many were restored.
     * @param list<int> $ids
     */
    public function restore(array $ids): int
    {
        return (int) $this->store->transaction(function () use ($ids): int {
            $done = 0;
            foreach (array_unique($ids) as $sale_id) {
                $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
                if ($sale === null || (int) $sale['sale_status'] !== SaveRows::CANCELED) {
                    continue;
                }
                $this->store->update('sales', ['sale_id' => $sale_id], ['sale_status' => SaveRows::SUSPENDED]);
                $done++;
            }

            return $done;
        });
    }
}

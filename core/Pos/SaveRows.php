<?php
namespace Radiance\Pos;

/**
 * What saving a sale writes, as rows of the shop's tables, all or nothing:
 * sales, sales_payments (gift cards and reward points charged, behaviour 18 fixed: a re-saved suspended sale first
 * gives back what it took), customers.points and sales_reward_points (points earned on what was paid: payments less
 * change, without the points spent; the INT column rounds 66.666 to 67), sales_items (a zero-price line without its
 * discount, behaviour 24; amounts rounded to their columns, behaviour 11), item_quantities and inventory for a
 * completed sale of stock items (stock may go negative, behaviour 28; a returned deleted item is undeleted),
 * sales_taxes and sales_items_taxes; and radiance-pos's record of a special-discount buyer (discount_buyer()) and, when
 * its code did not cover every line, how each item was rung (coverage, #99).
 *
 * Every row goes through Store::insert/update in one transaction: a value beyond its column (99,999,999,999,999.99)
 * undoes the whole sale, as MySQL strict mode did (zero_large-0009).
 *
 * On a BIR machine (#86, $machine: the register's device has one) the same transaction gives a completed sale the
 * machine's next number and adds it to the machine's grand total; a cancel records its void (Voids) with who and when.
 *
 * A completed sale is never saved again (#97: "no edits after completion"): save() refuses a sale id that is not a
 * suspended sale (-1), and a completed sale's only change left is its void, with a reason (delete_sale). Every save
 * and every void writes its row of the activity log (core/Activity) in the same transaction.
 *
 * A return checked by the register's rules (#350, $return: Returns::check) keeps its original receipt and reason
 * (rpos_sale_returns), logs sale.returned naming both, and queues the owner's alert, all in the same transaction.
 */
final class SaveRows
{
    public const COMPLETED = 0;
    public const SUSPENDED = 1;
    public const CANCELED = 2;

    public const SALE_TYPE_POS = 0;
    public const SALE_TYPE_INVOICE = 1;
    public const SALE_TYPE_WORK_ORDER = 2;
    public const SALE_TYPE_QUOTE = 3;
    public const SALE_TYPE_RETURN = 4;

    /** The device's BIR machine (MachineCounter), or null: no machine, no number (every shop until it adds one) */
    public ?MachineCounter $machine = null;
    /**
     * The special-discount buyer of the sale being saved (Register::buyer(): code, id_number, name, tin, child_name,
     * child_birth_date), or null; kept with the sale only when it is completed (discount_buyer())
     */
    public ?array $buyer = null;
    /**
     * How the sale's items were rung when its special discount does not cover every line (#99, Register: item_id =>
     * code, covered, vat_exempt; [] every line covered, as every sale before): kept with the sale in its transaction,
     * whatever its status, so a resumed sale, a return and the BIR books read the sale as it was rung
     */
    public array $coverage = [];
    /**
     * #350: a return's original receipt and reason, checked (Returns::check): ['of' => sale id, 'code' => ..., 'text' =>
     * ..., 'source' => Returns::REGISTER]; null: not a return, or rung without the rules (the engine's tests, the seeds).
     * Kept with the completed sale in its own transaction (rpos_sale_returns), named in its sale.returned log row, and
     * told to the owner's phone (Returns::alert)
     */
    public ?array $return = null;

    public function __construct(private Shop $shop, private Store $store, private string $now)
    {
    }

    /**
     * Saves the sale: returns the sale id, or -1 when nothing was saved (an empty cart, a refused value)
     *
     * @param array<int, Line> $lines
     * @param array<string, Payment> $payments
     * @param array{0: array, 1: array} $taxes [groups, line taxes]
     */
    public function save(int $sale_id, int $status, array $lines, int $customer_id, int $employee_id, string $comment, ?string $invoice_number, ?string $work_order_number, ?string $quote_number, int $sale_type, array $payments, array $taxes): int
    {
        if (count($lines) === 0) {
            return -1;
        }
        $customer = $this->store->customer($customer_id);
        $sale = [
            'sale_time' => $this->now,
            'customer_id' => $customer !== null ? $customer_id : null,
            'employee_id' => $employee_id,
            'comment' => $comment,
            'sale_status' => $status,
            'invoice_number' => $invoice_number,
            'quote_number' => $quote_number,
            'work_order_number' => $work_order_number,
            'dinner_table_id' => null,
            'sale_type' => $sale_type,
        ];
        try {
            return $this->store->transaction(function () use ($sale_id, $sale, $status, $lines, $customer_id, $employee_id, $payments, $taxes, $customer) {
                if ($sale_id !== -1) {
                    // only a suspended sale (a quote, an open work order) is saved again: a completed or voided one
                    // never (#97). Its old detail goes in this same transaction (Aikido): a save that fails keeps it
                    $stored = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
                    if ($stored === null || (int) $stored['sale_status'] !== self::SUSPENDED) {
                        return -1;
                    }
                    $this->clear_suspended_sale_detail($sale_id);
                }
                if ($sale_id === -1) {
                    $sale_id = $this->store->insert('sales', $sale);
                } else {
                    $this->store->update('sales', ['sale_id' => $sale_id], $sale);
                }
                $this->discount_buyer($sale_id, $status, $customer_id);
                // before the machine numbers it: Bir_sales reads the coverage for the figures it keeps (#99)
                $this->store->save_sale_coverage($sale_id, $this->coverage);

                $used = Num::zero();
                $refund = self::goods_total($lines, $this->shop->scale)->sign() < 0;
                foreach ($payments as $payment) {
                    if (str_contains($payment->payment_type, Payment::GIFT_CARD)) {
                        $number = explode(':', $payment->payment_type)[1] ?? '';
                        $card = $this->store->giftcard($number);
                        $value = $card === null ? Num::zero() : Schema::num('giftcards', 'value', $card['value']);
                        // Aikido: a card bound to a customer pays only that customer's sale, whoever the register chose since
                        if ($card === null || ($card['person_id'] !== null && (int) $card['person_id'] !== $customer_id)) {
                            throw new StoreError('radiance-pos: gift card ' . $number . ' is not the sale customer\'s');
                        }
                        self::check_stored_value($payment->payment_amount, $value, $refund, 'gift card ' . $number);
                        $this->store->update('giftcards', ['giftcard_number' => $number], ['value' => $value->sub($payment->payment_amount)]);
                    } elseif (str_contains($payment->payment_type, Payment::REWARDS)) {
                        // Aikido: points are the sale customer's own, a customer still on the books with a rewards package
                        $holder = $this->store->customer($customer_id);
                        if ($holder === null || (int) ($holder['deleted'] ?? 0) === 1 || empty($holder['package_id'])) {
                            throw new StoreError('radiance-pos: customer ' . $customer_id . ' has no points to pay with');
                        }
                        $points = $this->points($customer_id);
                        self::check_stored_value($payment->payment_amount, $points, $refund, 'points of customer ' . $customer_id);
                        $this->store->update('customers', ['person_id' => $customer_id], ['points' => $points->sub($payment->payment_amount)]);
                        $used = $used->add($payment->payment_amount);
                    }
                    $this->store->insert('sales_payments', [
                        'sale_id' => $sale_id,
                        'payment_type' => $payment->payment_type,
                        'payment_amount' => $payment->payment_amount,
                        'cash_refund' => $payment->cash_refund,
                        'cash_adjustment' => $payment->cash_adjustment,
                        'employee_id' => $employee_id,
                        'payment_time' => $this->now,
                        'reference_code' => '',
                    ]);
                }

                // points are earned on what the customer paid: every payment but the points spent, less the change
                $paid = Num::zero();
                foreach ($payments as $payment) {
                    if (!str_contains($payment->payment_type, Payment::REWARDS)) {
                        $paid = $paid->add($payment->payment_amount)->sub($payment->cash_refund);
                    }
                }
                $this->save_customer_rewards($customer_id, $sale_id, $paid, $used);

                foreach ($lines as $line) {
                    $current = $this->store->item($line->item_id);
                    $discount = $line->price->is_zero() ? Num::zero() : $line->discount;
                    $this->store->insert('sales_items', [
                        'sale_id' => $sale_id,
                        'item_id' => $line->item_id,
                        'line' => $line->line,
                        'description' => mb_substr($line->description, 0, 255),
                        'serialnumber' => mb_substr($line->serialnumber, 0, 30),
                        'quantity_purchased' => $line->quantity,
                        'discount' => $discount,
                        'discount_type' => $line->discount_type,
                        'item_cost_price' => $line->cost_price,
                        'item_unit_price' => $line->price,
                        'item_location' => $line->item_location,
                        'print_option' => $line->print_option,
                    ]);
                    if ($current !== null && (int) $current['stock_type'] === Cart::HAS_STOCK && $status === self::COMPLETED) {
                        $this->change_stock($line->item_id, $line->item_location, $this->store->stock($line->item_id, $line->item_location)->sub($line->quantity));
                        if ($line->quantity->sign() < 0) {
                            $this->store->update('items', ['item_id' => $line->item_id], ['deleted' => 0]);
                        }
                        $this->store->insert('inventory', [
                            'trans_date' => $this->now,
                            'trans_items' => $line->item_id,
                            'trans_user' => $employee_id,
                            'trans_location' => $line->item_location,
                            'trans_comment' => 'POS ' . $sale_id,
                            'trans_inventory' => $line->quantity->neg(),
                        ]);
                    }
                }

                if ($customer_id === -1 || ($customer !== null && (int) $customer['taxable'] !== 0)) {
                    foreach ($taxes[0] as $tax) {
                        $this->store->insert('sales_taxes', [
                            'sale_id' => $sale_id,
                            'jurisdiction_id' => $tax['jurisdiction_id'],
                            'tax_category_id' => $tax['tax_category_id'],
                            'tax_type' => $tax['tax_type'],
                            'tax_group' => $tax['tax_group'],
                            'sale_tax_basis' => $tax['sale_tax_basis'],
                            'sale_tax_amount' => $tax['sale_tax_amount'],
                            'print_sequence' => $tax['print_sequence'] ?? 0,
                            'name' => $tax['name'],
                            'tax_rate' => $tax['tax_rate'],
                            'sales_tax_code_id' => $tax['sales_tax_code_id'],
                            'rounding_code' => $tax['rounding_code'],
                        ]);
                    }
                    foreach ($taxes[1] as $item_tax) {
                        $this->store->insert('sales_items_taxes', [
                            'sale_id' => $sale_id,
                            'item_id' => $item_tax['item_id'],
                            'line' => $item_tax['line'],
                            'name' => $item_tax['name'],
                            'percent' => $item_tax['percent'],
                            'tax_type' => $item_tax['tax_type'],
                            'rounding_code' => $item_tax['rounding_code'],
                            'cascade_sequence' => $item_tax['cascade_sequence'],
                            'item_tax_amount' => $item_tax['item_tax_amount'],
                            'sales_tax_code_id' => $item_tax['sales_tax_code_id'],
                            'jurisdiction_id' => $item_tax['jurisdiction_id'],
                            'tax_category_id' => $item_tax['tax_category_id'],
                        ]);
                    }
                }
                $this->machine?->saved($sale_id, $status, $sale['sale_type'], $this->now);
                // #350: a return keeps its receipt and reason, its log row names them, the owner's phone is told
                $return = $status === self::COMPLETED ? $this->return : null;
                if ($return !== null) {
                    Returns::record($this->store, $sale_id, $return['of'], $return['code'], (string) $return['text'], (string) ($return['source'] ?? Returns::REGISTER), null, $employee_id, $this->now);
                }
                $summary = self::summary($sale_id, $lines, $payments) . ($return !== null ? ' · ' . Returns::summary($return['of'], $return['code'], (string) $return['text'], (string) ($return['source'] ?? Returns::REGISTER)) : '');
                $after = ['status' => $status, 'type' => (int) $sale['sale_type'], 'customer_id' => $sale['customer_id'], 'lines' => count($lines), 'payments' => self::paid($payments)];
                if ($return !== null) {
                    $after += ['return_of' => $return['of'], 'reason' => ['code' => $return['code'], 'text' => (string) $return['text']]];
                }
                \Radiance\Activity::log($this->store, $return !== null ? 'sale.returned' : self::action($status, (int) $sale['sale_type']), 'sales', $sale_id, $summary, null, $after, $employee_id);
                if ($return !== null) {
                    Returns::alert($this->store, $sale_id, $return['of'], $return['code'], (string) $return['text'], $employee_id, $this->now);
                }

                return $sale_id;
            });
        } catch (StoreError) {
            return -1;
        }
    }

    /** What the goods of a sale come to before any discount (below zero: goods coming back) */
    private static function goods_total(array $lines, int $scale): Num
    {
        $total = Num::zero();
        foreach ($lines as $line) {
            $total = Num::bc_add($total, Num::bc_mul($line->quantity, $line->price, $scale), $scale);
        }

        return $total;
    }

    /**
     * A gift card's or a customer's points payment as it is saved, read again inside the sale's transaction (Aikido:
     * stored-value double spending, negative stored-value payments): never more than the balance holds now (another
     * register may have spent it since the payment was added), and below zero only as the refund of goods coming back.
     * @throws StoreError nothing of the sale is saved
     */
    private static function check_stored_value(Num $amount, Num $balance, bool $refund, string $what): void
    {
        if ($amount->sign() < 0 && !$refund) {
            throw new StoreError('radiance-pos: a payment below zero on the ' . $what . ' without goods coming back');
        }
        if ($amount->sign() > 0 && $amount->gt($balance)) {
            throw new StoreError('radiance-pos: the ' . $what . ' holds less than the payment now');
        }
    }

    /**
     * A sale saved again starts clean. What its stored payments took from gift cards and what its points did to the
     * customer are given back first (behaviour 18).
     */
    public function clear_suspended_sale_detail(int $sale_id): void
    {
        $this->store->transaction(function () use ($sale_id) {
            $this->give_back_stored_value($sale_id);
            foreach (['sales_reward_points', 'sales_payments', 'sales_items_taxes', 'sales_items', 'sales_taxes'] as $table) {
                $this->store->delete($table, ['sale_id' => $sale_id]);
            }
        });
    }

    /**
     * What a sale's stored payments took from gift cards, and what its points did to the customer (spent, earned),
     * given back: a sale saved again (behaviour 18), and a sale canceled or voided (Aikido: a void gave none of it
     * back). The sale's own rows stay; the caller runs it once, inside its transaction.
     */
    private function give_back_stored_value(int $sale_id): void
    {
        foreach ($this->store->rows('sales_payments', ['sale_id' => $sale_id]) as $stored) {
            if (str_contains((string) $stored['payment_type'], Payment::GIFT_CARD)) {
                $card = explode(':', (string) $stored['payment_type']);
                if (isset($card[1])) {
                    $row = $this->store->giftcard($card[1]);
                    $value = $row === null ? Num::zero() : Schema::num('giftcards', 'value', $row['value']);
                    $this->store->update('giftcards', ['giftcard_number' => $card[1]], ['value' => $value->add(Schema::num('sales_payments', 'payment_amount', $stored['payment_amount']))]);
                }
            }
        }
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        $earned = Num::zero();
        $used = Num::zero();
        foreach ($this->store->rows('sales_reward_points', ['sale_id' => $sale_id]) as $row) {
            $earned = $earned->add($row['earned']);
            $used = $used->add($row['used']);
        }
        if ($sale !== null && !empty($sale['customer_id']) && (!$earned->is_zero() || !$used->is_zero())) {
            $points = $this->points((int) $sale['customer_id']);
            $this->store->update('customers', ['person_id' => (int) $sale['customer_id']], ['points' => $points->sub($earned)->add($used)]);
        }
    }

    /**
     * A sale is never removed, it becomes canceled; a completed one gives its stock back
     * ("Deleting sale N" in the inventory). The void is recorded (Voids) with $voided_by, who canceled it: the
     * register's cancel moves its stock as employee 0, but the void is the cashier's. $reason: why a
     * completed sale is voided (#97: ['code' => ..., 'text' => ...], Voids::reason()), null for a cancel of something
     * that was no invoice yet. A sale already canceled changes nothing.
     * @param array{code: string, text: string}|null $reason
     */
    public function delete_sale(int $sale_id, int $employee_id, bool $update_inventory = true, ?int $voided_by = null, ?array $reason = null): bool
    {
        $this->store->transaction(function () use ($sale_id, $employee_id, $update_inventory, $voided_by, $reason) {
            $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
            if ($sale === null || (int) $sale['sale_status'] === self::CANCELED) {
                return;
            }
            $void = Voids::record($this->store, $sale_id, $voided_by ?? $employee_id, $this->now, $reason);
            $this->give_back_stored_value($sale_id);
            if ($update_inventory && $sale !== null && (int) $sale['sale_status'] === self::COMPLETED) {
                foreach ($this->store->rows('sales_items', ['sale_id' => $sale_id]) as $row) {
                    $item = $this->store->item((int) $row['item_id']);
                    if ($item !== null && (int) $item['stock_type'] === Cart::HAS_STOCK) {
                        $quantity = Schema::num('sales_items', 'quantity_purchased', $row['quantity_purchased']);
                        $this->store->insert('inventory', [
                            'trans_date' => $this->now,
                            'trans_items' => (int) $row['item_id'],
                            'trans_user' => $employee_id,
                            'trans_comment' => 'Deleting sale ' . $sale_id,
                            'trans_location' => (int) $row['item_location'],
                            'trans_inventory' => $quantity,
                        ]);
                        $this->change_stock((int) $row['item_id'], (int) $row['item_location'], $this->store->stock((int) $row['item_id'], (int) $row['item_location'])->add($quantity));
                    }
                }
            }
            $this->store->update('sales', ['sale_id' => $sale_id], ['sale_status' => self::CANCELED]);
            \Radiance\Activity::log($this->store, (int) $sale['sale_status'] === self::COMPLETED ? 'sale.voided' : 'sale.canceled', 'sales', $sale_id, self::void_summary($sale_id, $void, $reason), ['status' => (int) $sale['sale_status']], ['status' => self::CANCELED, 'void_id' => $void['void_id'] ?? null, 'void_number' => $void['number'] ?? null, 'reason' => $reason], $voided_by ?? $employee_id);
        });

        return true;
    }

    /**
     * Who a completed sale's special discount was given to (SC, PWD, NAAC, Solo Parent: the ID the cashier saw, the
     * name, the TIN), kept with the sale in its own transaction, and the ID remembered on the customer for the next
     * sale (migrations/0009, #85). A suspended sale, a quote or a work order keeps none until it is completed.
     */
    private function discount_buyer(int $sale_id, int $status, int $customer_id): void
    {
        if ($this->buyer === null || $status !== self::COMPLETED) {
            return;
        }
        $this->store->save_discount_buyer($sale_id, $customer_id, $this->buyer, $this->now);
    }

    /**
     * The register's Cancel of the suspended sale it resumed (a work order keeps its row as canceled), read again inside
     * the transaction (Aikido: stale register state): a sale completed or canceled since is left as it is.
     * @return bool whether it was canceled
     */
    public function cancel_suspended(int $sale_id, int $by, bool $keep_row): bool
    {
        return $this->store->transaction(function () use ($sale_id, $by, $keep_row): bool {
            $status = $this->store->rows('sales', ['sale_id' => $sale_id])[0]['sale_status'] ?? null;
            if ($status === null || (int) $status !== self::SUSPENDED) {
                return false;
            }
            if ($keep_row) {
                $this->update_sale_status($sale_id, self::CANCELED, $by);
            } else {
                $this->delete_sale($sale_id, 0, true, $by);
            }

            return true;
        });
    }

    /** A work order or quote canceled is a void too (Voids), by $by */
    public function update_sale_status(int $sale_id, int $status, int $by = 0): void
    {
        $this->store->transaction(function () use ($sale_id, $status, $by) {
            $was = $this->store->rows('sales', ['sale_id' => $sale_id])[0]['sale_status'] ?? null;
            if ($status === self::CANCELED) {
                $void = Voids::record($this->store, $sale_id, $by, $this->now);
                if ($was !== null && (int) $was !== self::CANCELED) {
                    $this->give_back_stored_value($sale_id);
                }
            }
            $this->store->update('sales', ['sale_id' => $sale_id], ['sale_status' => $status]);
            \Radiance\Activity::log($this->store, $status === self::CANCELED ? 'sale.canceled' : 'sale.status', 'sales', $sale_id, 'POS ' . $sale_id, ['status' => $was !== null ? (int) $was : null], ['status' => $status, 'void_id' => $void['void_id'] ?? null], $by);
        });
    }

    /** The activity of a save (#97): a completed sale, invoice or return; a suspended sale, a quote, a work order */
    private static function action(int $status, int $sale_type): string
    {
        if ($status === self::COMPLETED) {
            return $sale_type === self::SALE_TYPE_RETURN ? 'sale.returned' : 'sale.completed';
        }

        return match ($sale_type) {
            self::SALE_TYPE_QUOTE => 'sale.quote',
            self::SALE_TYPE_WORK_ORDER => 'sale.work_order',
            default => 'sale.suspended',
        };
    }

    /**
     * What was paid, by type, less the change: "Cash" => "112.00"
     * @param array<string, Payment> $payments
     * @return array<string, string>
     */
    private static function paid(array $payments): array
    {
        $out = [];
        foreach ($payments as $payment) {
            $type = explode(':', $payment->payment_type)[0];
            $out[$type] = Num::of($out[$type] ?? '0')->add($payment->payment_amount)->sub($payment->cash_refund)->text(2);
        }

        return $out;
    }

    /** "POS 12 · 2 lines · Cash 112.00" */
    private static function summary(int $sale_id, array $lines, array $payments): string
    {
        $paid = [];
        foreach (self::paid($payments) as $type => $amount) {
            $paid[] = $type . ' ' . $amount;
        }

        return implode(' · ', array_filter(['POS ' . $sale_id, count($lines) . (count($lines) === 1 ? ' line' : ' lines'), implode(', ', $paid)], static fn (string $s): bool => $s !== ''));
    }

    /** "POS 12 · VOID 000000003 · wrong_price: typed text" */
    private static function void_summary(int $sale_id, ?array $void, ?array $reason): string
    {
        $parts = ['POS ' . $sale_id];
        if (($void['number'] ?? null) !== null) {
            $parts[] = 'VOID ' . str_pad((string) $void['number'], 9, '0', STR_PAD_LEFT);
        }
        if ($reason !== null) {
            $parts[] = $reason['code'] . (($reason['text'] ?? '') !== '' ? ': ' . $reason['text'] : '');
        }

        return implode(' · ', $parts);
    }

    /** The customer's reward points: only with rewards on and a customer in a package */
    private function save_customer_rewards(int $customer_id, int $sale_id, Num $paid, Num $used): void
    {
        if (!$this->shop->on('customer_reward_enable')) {
            return;
        }
        $customer = $this->store->customer($customer_id);
        if ($customer === null || empty($customer['package_id'])) {
            return;
        }
        $package = $this->store->package($customer['package_id']);
        $percent = Num::of($package === null ? 0 : (float) $package['points_percent']);
        $earned = $paid->mul($percent)->div(100);
        $this->store->update('customers', ['person_id' => $customer_id], ['points' => $this->points($customer_id)->add($earned)]);
        $this->store->insert('sales_reward_points', ['sale_id' => $sale_id, 'earned' => $earned, 'used' => $used]);
    }

    /** A customer's points as stored (NULL counts as 0) */
    private function points(int $customer_id): Num
    {
        $customer = $this->store->customer($customer_id);

        return $customer === null || $customer['points'] === null ? Num::zero() : Num::int((int) $customer['points']);
    }

    private function change_stock(int $item_id, int $location, Num $quantity): void
    {
        if ($this->store->rows('item_quantities', ['item_id' => $item_id, 'location_id' => $location]) === []) {
            $this->store->insert('item_quantities', ['item_id' => $item_id, 'location_id' => $location, 'quantity' => $quantity]);
        } else {
            $this->store->update('item_quantities', ['item_id' => $item_id, 'location_id' => $location], ['quantity' => $quantity]);
        }
    }
}

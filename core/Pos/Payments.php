<?php
namespace Radiance\Pos;

/**
 * The payments of the sale being rung up (OSPOS Sale_lib's "multiple payments"), keyed by payment type, with the
 * two cash rounding flags OSPOS keeps beside them:
 *   cash_rounding  the shop rounds cash at all (set again on every page, Sale_lib::reset_cash_rounding);
 *   cash_mode      this sale is rounded: it turns on whenever every payment so far is Cash (also with no payment
 *                  at all) and off as soon as another type is paid (behaviour 15).
 * The flags persist between the cashier's actions as OSPOS's session did, and their order of change matters (a
 * Cash payment reads the flag the previous page left).
 */
final class Payments
{
    /** @var array<string, Payment> */
    public array $list = [];
    public ?int $cash_rounding = null;
    public ?int $cash_mode = null;

    public function __construct(private Shop $shop)
    {
    }

    public function use_shop(Shop $shop): void
    {
        $this->shop = $shop;
    }

    /** Sale_lib::add_payment(): a second payment of the same type adds to the first */
    public function add(string $type, Num $amount, int $cash_adjustment = 0, bool $decimal_text = false): void
    {
        if (isset($this->list[$type])) {
            $this->list[$type]->payment_amount = Num::bc_add($this->list[$type]->payment_amount, $amount, $this->shop->scale);
            $this->list[$type]->decimal_text = true;
        } else {
            $this->list[$type] = new Payment($type, $amount, Num::zero(), $cash_adjustment);
            $this->list[$type]->decimal_text = $decimal_text;
        }
        if ($this->cash_mode && $this->cash_rounding && $type !== Payment::CASH && $type !== Payment::CASH_ADJUSTMENT) {
            $this->cash_mode = 0;
        }
    }

    /** Sale_lib::delete_payment(): with cash rounding, Cash and its Cash Adjustment go together */
    public function delete(string $type): void
    {
        unset($this->list[$type]);
        if ($this->reset_cash_rounding()) {
            if ($type === Payment::CASH) {
                unset($this->list[Payment::CASH_ADJUSTMENT]);
            }
            if ($type === Payment::CASH_ADJUSTMENT) {
                unset($this->list[Payment::CASH]);
            }
        }
    }

    /** Sale_lib::reset_cash_rounding(): whether the shop rounds cash; the sale's cash mode starts off again */
    public function reset_cash_rounding(): int
    {
        $this->cash_rounding = $this->shop->cash_rounding() ? 1 : 0;
        $this->cash_mode = 0;

        return $this->cash_rounding;
    }

    /** Sale_lib::get_payments_total(): what was paid, without cash adjustments; all-cash payments turn cash mode on */
    public function total(): Num
    {
        $total = Num::zero();
        $cash_only = true;
        foreach ($this->list as $payment) {
            if (!$payment->cash_adjustment) {
                $total = Num::bc_add($payment->payment_amount, $total, $this->shop->scale);
            }
            if (!$payment->is_cash()) {
                $cash_only = false;
            }
        }
        if ($cash_only && $this->cash_rounding) {
            $this->cash_mode = 1;
        }

        return $total;
    }

    public function get(string $type): ?Payment
    {
        return $this->list[$type] ?? null;
    }

    /** Sale_lib::empty_payments() */
    public function clear(): void
    {
        $this->list = [];
    }

    /** The payments as they are now (copies: a receipt may add the change to them) */
    public function copy(): array
    {
        $out = [];
        foreach ($this->list as $type => $payment) {
            $out[$type] = clone $payment;
        }

        return $out;
    }

    public function __clone()
    {
        $this->list = $this->copy();
    }
}

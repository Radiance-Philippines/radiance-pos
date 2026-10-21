<?php
namespace Radiance\Pos;

/**
 * A sale's totals (OSPOS Sale_lib::get_totals / get_total / get_amount_due), at the working scale:
 *   prediscount subtotal = the lines' quantity x price;  discount = the lines' rounded discounts
 *   subtotal = discounted lines less the taxes included in them;  total = discounted lines plus the taxes added
 *     on top, rounded half up to the currency (RadOSPOS fb1918e fix 3: 15.425 is 15.43, as the takings list it)
 *   cash total = the total rounded the shop's cash way (Rounding::round_number with the cash rounding code)
 *   amount due = total less payments, shown only once overpaid (behaviour 14); covered = within half a currency
 *     unit (in return mode: down to minus half a unit)
 * get_total() is what a gift card, reward points or the cash adjustment are charged on: only taxes added on top
 * (fb1918e fix 1: the VAT inside a price is not added again).
 */
final class Totals
{
    public function __construct(private Shop $shop)
    {
    }

    /** Sale_lib::round_to_currency(): half up to currency decimals */
    public function round_to_currency(Num $amount): Num
    {
        return $amount->round($this->shop->currency_decimals, Num::HALF_UP);
    }

    /** Sale_lib::check_for_cash_rounding() */
    public function cash_round(Num $total): Num
    {
        return Rounding::round_number($this->shop->cash_rounding_code, $total, $this->shop->cash_decimals);
    }

    /** Sale_lib::get_total(): lines plus added taxes, half up to the currency, cash-rounded in cash mode */
    public function sale_total(Cart $cart, array $taxes, ?int $cash_mode, bool $include_cash_rounding = true): Num
    {
        $total = $cart->subtotal(true);
        if (!$this->shop->tax_included) {
            foreach ($taxes as $tax) {
                if ($tax['tax_type'] === Tax::EXCLUDED) {
                    $total = Num::bc_add($total, $tax['sale_tax_amount'], $this->shop->scale);
                }
            }
        }
        $total = $this->round_to_currency($total);
        if ($include_cash_rounding && $cash_mode) {
            $total = $this->cash_round($total);
        }

        return $total;
    }

    /** Sale_lib::get_amount_due(): what is left to pay (exactly 0 once it rounds to 0 at currency decimals) */
    public function amount_due(Cart $cart, array $taxes, Payments $payments): Num
    {
        $paid = $payments->total();
        $total = $this->sale_total($cart, $taxes, $payments->cash_mode);
        $due = Num::bc_sub($total, $paid, $this->shop->scale);
        $rounded = $due->round($this->shop->currency_decimals, Num::HALF_UP)->float14();

        return Num::bc_comp($rounded, 0, $this->shop->currency_decimals) === 0 ? Num::zero() : $due;
    }

    /** Sale_lib::get_totals(): every total the register, the receipt and the save use */
    public function totals(Cart $cart, array $taxes, Payments $payments, string $mode): array
    {
        $w = $this->shop->scale;
        $prediscount = Num::zero();
        $subtotal = Num::zero();
        $total = Num::zero();
        $total_discount = Num::zero();
        $item_count = 0;
        $total_units = Num::zero();
        foreach ($cart->lines as $line) {
            if ($line->stock_type === Cart::HAS_STOCK) {
                $item_count++;
                $total_units = $total_units->add($line->quantity);
            }
            $discount_amount = Cart::item_discount($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type);
            $total_discount = Num::bc_add($total_discount, $discount_amount, $w);
            $prediscount = Num::bc_add($prediscount, Cart::extended_amount($this->shop, $line->quantity, $line->price, Num::zero()), $w);
            $discounted = Cart::extended_amount($this->shop, $line->quantity, $line->price, $discount_amount);
            $total = Num::bc_add($total, $discounted, $w);
            $subtotal = Num::bc_add($subtotal, $discounted, $w);
        }
        $sales_tax = Num::zero();
        foreach ($taxes as $tax) {
            if ($tax['tax_type'] === Tax::EXCLUDED) {
                $total = Num::bc_add($total, $tax['sale_tax_amount'], $w);
                $sales_tax = Num::bc_add($sales_tax, $tax['sale_tax_amount'], $w);
            } else {
                $subtotal = Num::bc_sub($subtotal, $tax['sale_tax_amount'], $w);
            }
        }
        $total = $this->round_to_currency($total);
        $payment_total = $payments->total();
        $cash_total = $payments->cash_rounding ? $this->cash_round($total) : $total;

        $amount_due = Num::bc_sub($total, $payment_total, $w);
        $cash_amount_due = Num::bc_sub($cash_total, $payment_total, $w);
        $current_due = $payments->cash_mode ? $cash_amount_due : $amount_due;
        $threshold = $this->shop->cover_threshold();
        $cover = $mode === 'return' ? $current_due->gt($threshold->neg()) : $current_due->lt($threshold);

        return [
            'prediscount_subtotal' => $prediscount,
            'total_discount' => $total_discount,
            'subtotal' => $subtotal,
            'total' => $total,
            'tax_total' => $sales_tax,
            'payment_total' => $payment_total,
            'cash_total' => $cash_total,
            'amount_due' => $payment_total->gt($total) ? $amount_due : Num::zero(),
            'cash_amount_due' => $total->lt($payment_total) ? $cash_amount_due : Num::zero(),
            'payments_cover_total' => $cover,
            'item_count' => $item_count,
            'total_units' => $total_units,
            'cash_adjustment_amount' => $cover ? $cash_total->sub($total)->round($this->shop->currency_decimals) : Num::zero(),
        ];
    }
}

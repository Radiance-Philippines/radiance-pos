<?php
namespace Radiance\Pos;

/**
 * The sales list ("takings", Sale::get_info) row of a saved sale and the customer's spending total
 * (Customer::get_stats), computed from the stored rows the way OSPOS's SQL computes them:
 *   amount_due = ROUND(SUM(line price less its rounded percent discount), currency) [+ the added taxes, each line
 *                tax rounded] + the cash adjustment once per sale LINE (the payments are joined to every line,
 *                behaviour 16: 1257.87 + 2 x 2.13 for a 1260.00 sale)
 *   amount_tendered = payments without cash adjustments; change_due = that less amount_due;
 *   payment_type = "Cash 112.00, Cash Adjustment -0.90" (each payment less its refund, by payment type).
 */
final class Takings
{
    public function __construct(private Shop $shop, private Store $store)
    {
    }

    /** @return array|null amounts as Num, payment_type as text; null when the sale has no lines */
    public function sale(int $sale_id): ?array
    {
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        $items = $this->store->rows('sales_items', ['sale_id' => $sale_id]);
        if ($sale === null || $items === []) {
            return null;
        }
        $d = $this->shop->currency_decimals;

        $payments = $this->store->rows('sales_payments', ['sale_id' => $sale_id]);
        usort($payments, fn ($a, $b) => strcasecmp((string) $a['payment_type'], (string) $b['payment_type']) ?: $a['payment_id'] <=> $b['payment_id']);
        $paid = null;
        $adjustment = null;
        $refund = null;
        $types = [];
        foreach ($payments as $p) {
            $amount = Schema::num('sales_payments', 'payment_amount', $p['payment_amount']);
            $p_refund = Schema::num('sales_payments', 'cash_refund', $p['cash_refund']);
            if ((int) $p['cash_adjustment'] === 0) {
                $paid = Num::bc_add($paid ?? Num::zero(), $amount, 2);
                $adjustment ??= Num::zero();
            } else {
                $adjustment = Num::bc_add($adjustment ?? Num::zero(), $amount, 2);
                $paid ??= Num::zero();
            }
            $refund = Num::bc_add($refund ?? Num::zero(), $p_refund, 2);
            $types[] = $p['payment_type'] . ' ' . Num::bc_sub($amount, $p_refund, 2)->text(2);
        }

        $price_sum = Num::zero();
        $sales_tax = Num::zero();
        foreach ($items as $item) {
            $qty = Schema::num('sales_items', 'quantity_purchased', $item['quantity_purchased']);
            $price = Schema::num('sales_items', 'item_unit_price', $item['item_unit_price']);
            $discount = Schema::num('sales_items', 'discount', $item['discount']);
            $extended = Num::bc_mul($qty, $price, 10);
            if ((int) $item['discount_type'] === Line::PERCENT) {
                $line = Num::bc_sub($extended, Num::bc_div(Num::bc_mul($extended, $discount, 12), 100, 14)->round($d), 14);
            } else {
                $line = Num::bc_mul($qty, Num::bc_sub($price, $discount, 2), 10);
            }
            $price_sum = Num::bc_add($price_sum, $line, 14);
            foreach ($this->store->rows('sales_items_taxes', ['sale_id' => $sale_id, 'line' => (int) $item['line'], 'item_id' => (int) $item['item_id']]) as $tax) {
                if ((int) $tax['tax_type'] === Tax::EXCLUDED) {
                    $sales_tax = Num::bc_add($sales_tax, Schema::num('sales_items_taxes', 'item_tax_amount', $tax['item_tax_amount'])->round($d), 14);
                }
            }
        }
        $total = $price_sum->round($d);
        if (!$this->shop->tax_included) {
            $total = Num::bc_add($total, $sales_tax, 14);
        }
        if ($adjustment !== null) {
            $total = Num::bc_add($total, Num::bc_mul($adjustment, count($items), 14), 14);
        }

        return [
            'sale_id' => $sale_id,
            'sale_status' => (int) $sale['sale_status'],
            'invoice_number' => $sale['invoice_number'],
            'quote_number' => $sale['quote_number'],
            'customer_id' => $sale['customer_id'],
            'cash_adjustment' => $adjustment ?? Num::zero(),
            'cash_refund' => $refund ?? Num::zero(),
            'amount_due' => $total,
            'amount_tendered' => $paid ?? Num::zero(),
            'change_due' => $paid === null ? null : Num::bc_sub($paid, $total, 14),
            'payment_type' => $types === [] ? null : implode(', ', $types),
        ];
    }

    /** Customer::get_stats()->total: what a customer paid over their completed sales (0 with none) */
    public function customer_total(int $customer_id): Num
    {
        $total = null;
        foreach ($this->store->rows('sales', ['customer_id' => $customer_id, 'sale_status' => SaveRows::COMPLETED]) as $sale) {
            if ($this->store->rows('sales_items', ['sale_id' => (int) $sale['sale_id']]) === []) {
                continue;
            }
            foreach ($this->store->rows('sales_payments', ['sale_id' => (int) $sale['sale_id']]) as $p) {
                $total = Num::bc_add($total ?? Num::zero(), Num::bc_sub(Schema::num('sales_payments', 'payment_amount', $p['payment_amount']), Schema::num('sales_payments', 'cash_refund', $p['cash_refund']), 2), 2);
            }
        }

        return $total ?? Num::zero();
    }
}

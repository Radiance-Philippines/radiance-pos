<?php

use Radiance\Pos\Cart;
use Radiance\Pos\Display;
use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\Schema;
use Radiance\Pos\Shop;
use Radiance\Pos\Store;
use Radiance\Pos\Tax;

/**
 * What the printouts work out beyond the engine's page (the BIR receipt, the tablet receipts, the
 * invoice): no framework, unit-tested.
 *
 * The BIR receipt's VAT block (C-011) follows the provisional answer to Q5 (DECISIONS.md): VAT from the sale's own
 * tax rows, never a fixed 12% of the subtotal:
 *   VAT Sales         each VAT tax group (rate above 0) of the sale: its basis less its VAT when the VAT is inside
 *                     the price, its basis when the VAT is added on top
 *   Non-VAT Sales     the lines with no tax at all (a customer not taxable, an item with no tax), and every line of
 *                     an SC/PWD/Solo Parent VAT-exempt sale (Settings > Buwis sc_pwd_vat_exempt): its price after
 *                     discount
 *   Zero-Rated Sales  the lines taxed at 0%
 *   Total Sales       VAT Sales + Non-VAT Sales + Zero-Rated Sales
 *   Total VAT         the VAT of those groups (the label keeps "(12%)", the legal wording)
 *   Total Amount      the sale's total; Total Discount its discount
 *   VAT Exemption     an SC/PWD VAT-exempt sale: the VAT its lines would have carried (price before discount x the
 *                     item's VAT rate, rounded to the centavo), else 0
 * A sale whose special discount did not cover every line (#99, rpos_sale_coverage) is read line by line: only the lines
 * it rang VAT-exempt are Non-VAT Sales with a VAT Exemption; the others by their own tax rows, as any sale's.
 */
final class Sales_print
{
    /**
     * @param array<string, mixed> $page the engine's receipt page (customer_id, total, discount)
     * @return array<string, Num>
     */
    public static function bir(Store $store, Shop $shop, int $sale_id, array $page, bool $vat_exempt): array
    {
        $rung = $store->sale_coverage($sale_id);
        $vat_sales = Num::zero();
        $vat = Num::zero();
        foreach ($store->rows('sales_taxes', ['sale_id' => $sale_id]) as $row) {
            $rate = Schema::num('sales_taxes', 'tax_rate', $row['tax_rate']);
            if (!$rate->gt(0)) {
                continue;
            }
            $basis = Schema::num('sales_taxes', 'sale_tax_basis', $row['sale_tax_basis']);
            $amount = Schema::num('sales_taxes', 'sale_tax_amount', $row['sale_tax_amount']);
            $vat_sales = $vat_sales->add((int) $row['tax_type'] === Tax::INCLUDED ? $basis->sub($amount) : $basis);
            $vat = $vat->add($amount);
        }
        $non_vat = Num::zero();
        $zero_rated = Num::zero();
        $exemption = Num::zero();
        $customer = isset($page['customer_id']) ? $store->customer($page['customer_id']) : null;
        // the sale's own lines as stored (the page's lines are numbered again when a sale is loaded for a reprint)
        foreach ($store->rows('sales_items', ['sale_id' => $sale_id]) as $row) {
            $quantity = Schema::num('sales_items', 'quantity_purchased', $row['quantity_purchased']);
            $price = Schema::num('sales_items', 'item_unit_price', $row['item_unit_price']);
            $amount = Cart::item_total($shop, $quantity, $price, Schema::num('sales_items', 'discount', $row['discount']), (int) $row['discount_type'], true);
            if ($rung === [] ? $vat_exempt : !empty($rung[(int) $row['item_id']]['vat_exempt'])) {
                $non_vat = $non_vat->add($amount);
                $exemption = $exemption->add(self::vat_on_top($store, $shop, (int) $row['item_id'], Cart::item_total($shop, $quantity, $price, Num::zero(), Line::PERCENT), $customer));
                continue;
            }
            $taxes = $store->rows('sales_items_taxes', ['sale_id' => $sale_id, 'item_id' => (int) $row['item_id'], 'line' => (int) $row['line']]);
            if ($taxes === []) {
                $non_vat = $non_vat->add($amount);
                continue;
            }
            $taxed = false;
            foreach ($taxes as $tax) {
                $taxed = $taxed || Schema::num('sales_items_taxes', 'percent', $tax['percent'])->gt(0);
            }
            if (!$taxed) {
                $zero_rated = $zero_rated->add($amount);
            }
        }

        return [
            'vat_sales' => $vat_sales,
            'non_vat' => $non_vat,
            'zero_rated' => $zero_rated,
            'total_sales' => $vat_sales->add($non_vat)->add($zero_rated),
            'vat' => $vat,
            'total' => $page['total'] instanceof Num ? $page['total'] : Num::zero(),
            'discount' => ($page['discount'] ?? null) instanceof Num ? $page['discount'] : Num::zero(),
            'vat_exemption' => $exemption,
        ];
    }

    /**
     * The default receipt's VAT breakdown (C1, owner 2026-11-18, #404): the BIR block's (bir()) VATable sales, VAT,
     * VAT-exempt and zero-rated sales, in BIR's words (English in both languages, DECISIONS Q21), and the VAT
     * exemption of a special discount when there is one. [label, amount as shown, element id] rows.
     *
     * @param array<string, Num> $b bir()
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function vat_breakdown(array $b, Display $display): array
    {
        $rows = [
            ['VATable Sales', $display->currency($b['vat_sales']), 'rpos-receipt-vat-sales'],
            ['VAT Amount (12%)', $display->currency($b['vat']), 'rpos-receipt-vat'],
            ['VAT-Exempt Sales', $display->currency($b['non_vat']), 'rpos-receipt-non-vat'],
            ['Zero-Rated Sales', $display->currency($b['zero_rated']), 'rpos-receipt-zero-rated'],
        ];
        if ($b['vat_exemption']->gt(0)) {
            $rows[] = ['VAT Exemption', $display->currency($b['vat_exemption']), 'rpos-receipt-vat-exemption'];
        }
        return $rows;
    }

    /** The VAT a VAT-free line would carry: its price before discount x the VAT rates inside the item's price */
    private static function vat_on_top(Store $store, Shop $shop, int $item_id, Num $total, ?array $customer): Num
    {
        $rate = Num::zero();
        $item = $store->item($item_id);
        if ($item === null) {
            return Num::zero();
        }
        if ($shop->destination_tax) {
            $tax = new Tax($shop, $store);
            $code = $tax->applicable_tax_code('sale', (string) ($customer['city'] ?? ''), (string) ($customer['state'] ?? ''), $customer['sales_tax_code_id'] ?? null);
            $category = $item['tax_category_id'] ?? $shop->get('default_tax_category');
            foreach ($store->tax_rates($code, (int) $category) as $row) {
                if ($row['tax_type'] === Tax::INCLUDED) {
                    $rate = $rate->add($row['tax_rate']);
                }
            }
        } elseif ($shop->tax_included) {
            foreach ($store->item_taxes($item_id) as $row) {
                $rate = $rate->add($row['percent']);
            }
        }

        return $total->mul($rate)->div(100)->round($shop->currency_decimals);
    }

    /**
     * A saved sale was VAT-exempt (Sale_lib::mark_loaded_vat_exempt): the shop exempts these sales, the buyer is SC,
     * PWD or Solo Parent (the code the sale keeps, #85; a sale from before that: the customer's code now), and the sale
     * has no tax rows. A sale that kept how its lines were rung (#99): some line was rung VAT-exempt.
     */
    public static function was_vat_exempt(Store $store, Shop $shop, int $sale_id, ?array $customer): bool
    {
        $rung = $store->sale_coverage($sale_id);
        if ($rung !== []) {
            return in_array(true, array_column($rung, 'vat_exempt'), true);
        }
        $recorded = $store->discount_buyer($sale_id);
        $code = $recorded !== null ? (string) $recorded['code'] : ($customer === null ? '' : (string) ($customer['discount_code'] ?? ''));

        return $shop->on('sc_pwd_vat_exempt') && \Radiance\Pos\DiscountBuyer::vat_exempt($code)
            && $store->rows('sales_taxes', ['sale_id' => $sale_id]) === [];
    }

    /**
     * A printed line's mark in a sale whose special discount did not cover every line (#99): " [SC]" after the name of
     * each line the code covered, '' otherwise (and on every line of any other sale, which prints as before)
     */
    public static function mark(array $r, array $line): string
    {
        return ($r['special'] ?? null) !== null && !empty($line['special']['covered']) ? ' [' . $r['special']['code'] . ']' : '';
    }

    /** The code a line's discount row names ("SC Discount"): none on a line the sale's code did not cover (#99) */
    public static function discount_code(array $r, array $line, string $code): string
    {
        return ($r['special'] ?? null) !== null && empty($line['special']['covered']) ? '' : $code;
    }

    /** "TOTAL: n Items" of the BIR and tablet receipts: the printed lines' quantities added up (12, or 1.5) */
    public static function units(array $lines): string
    {
        $sum = Num::zero();
        foreach ($lines as $line) {
            if ((int) ($line['print_option'] ?? Line::PRINT_YES) === Line::PRINT_YES && $line['quantity'] instanceof Num) {
                $sum = $sum->add($line['quantity']);
            }
        }
        $text = $sum->text(3);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * The invoice's line: the description when the item allows one (or is serialized) and one was typed, else the
     * name (views/sales/invoice.php); the unit price after discount when the sale has a customer discount column
     */
    public static function invoice_name(array $line): string
    {
        return ((int) ($line['is_serialized'] ?? 0) === 1 || (int) ($line['allow_alt_description'] ?? 0) === 1) && (string) ($line['description'] ?? '') !== ''
            ? (string) $line['description'] : trim((string) $line['name']);
    }

    /** discounted_total / quantity, as the invoice's "Customer Discount" column prints it (0 for a zero quantity) */
    public static function unit_after_discount(array $line): Num
    {
        return $line['quantity'] instanceof Num && !$line['quantity']->is_zero() && $line['discounted_total'] instanceof Num
            ? $line['discounted_total']->div($line['quantity']) : Num::zero();
    }
}

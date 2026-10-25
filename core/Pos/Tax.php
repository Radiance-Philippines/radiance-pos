<?php
namespace Radiance\Pos;

/**
 * The taxes of a cart (OSPOS Tax_lib), both systems:
 *   - base system (use_destination_based_tax off): each item's own taxes (items_taxes), all included in the price
 *     when tax_included is on, all added on top otherwise; always rounded half up (behaviour 7);
 *   - destination tax: the rates of the sale's tax code for the item's tax category, each jurisdiction included
 *     (type 0) or added (type 1), cascading (a later cascade sequence is taxed on price + the earlier added taxes).
 * Per line, an included tax is kept at the working scale (8.0358), an added tax is rounded to tax decimals with the
 * rate's rounding code; then each tax group's total is rounded (Rounding::round_group) to tax decimals when
 * tax_included is on, to currency decimals otherwise (behaviour 6). Group totals add up at 4 decimals.
 *
 * A tax group (sales_taxes row) is an array: tax_type, tax_group, sale_tax_basis (Num), sale_tax_amount (Num),
 * print_sequence, name, tax_rate (Num), sales_tax_code_id, jurisdiction_id, tax_category_id, rounding_code.
 */
final class Tax
{
    public const EXCLUDED = 1;
    public const INCLUDED = 0;

    public function __construct(private Shop $shop, private Store $store)
    {
    }

    /**
     * Tax_lib::get_taxes(): ['taxes' => groups keyed like OSPOS ("X12-VAT"), sorted by print sequence,
     * 'item_taxes' => per line rows (sales_items_taxes), 'flags' => line => "T" / " " (the receipt's taxed mark)].
     * Nothing is taxed for a customer marked not taxable or an SC/PWD VAT-exempt sale; in an exempt sale whose special
     * discount covers only some lines (#99, Coverage), $exempt_lines are those lines (cart keys): they go untaxed, the
     * others keep their VAT. null: every line is exempt (every exempt sale before #99).
     *
     * @param array<int, Line> $cart
     * @param array|null $customer Store::customer() row, null for a walk-in
     * @param int|null $sale_id a saved sale: base-system lines take the taxes stored with it
     * @param list<int>|null $exempt_lines
     */
    public function cart_taxes(array $cart, ?array $customer, string $mode, bool $vat_exempt, ?int $sale_id = null, ?array $exempt_lines = null): array
    {
        $taxes = [];
        $item_taxes = [];
        $flags = [];
        $taxable = $customer === null || (int) ($customer['taxable'] ?? 0) !== 0;
        if (!$taxable || ($vat_exempt && $exempt_lines === null)) {
            return ['taxes' => [], 'item_taxes' => [], 'flags' => []];
        }
        $exempt = $vat_exempt ? array_flip($exempt_lines) : [];
        foreach ($cart as $key => $line) {
            if (isset($exempt[$key])) {
                $flags[$key] = ' ';
                continue;
            }
            if (!$this->shop->destination_tax) {
                $taxed = $this->base_line($line, $sale_id, $taxes, $item_taxes);
            } else {
                $taxed = $this->destination_line($line, $customer, $mode, $taxes, $item_taxes);
            }
            $flags[$key] = $taxed ? 'T' : ' ';
        }
        $taxes = $this->round_taxes($taxes);

        return ['taxes' => $taxes, 'item_taxes' => $item_taxes, 'flags' => $flags];
    }

    /**
     * Tax_lib::get_included_tax_per_unit(): the VAT inside one unit of a line's price (quantity 1, no discount), as
     * the shop taxes it; 0 for taxes added on top. SC/PWD VAT exemption takes it off the price (112.00 -> 100.00).
     */
    public function included_tax_per_unit(Line $line, ?array $customer, string $mode): Num
    {
        $w = $this->shop->scale;
        $included = Num::zero();
        if (!$this->shop->destination_tax) {
            if (!$this->shop->tax_included) {
                return $included;
            }
            foreach ($this->store->item_taxes($line->item_id) as $tax) {
                $included = Num::bc_add($included, $this->included_tax(Num::int(1), $line->price, Num::zero(), Line::PERCENT, $tax['percent']), $w);
            }

            return $included;
        }
        $unit = clone $line;
        $unit->quantity = Num::int(1);
        $unit->discount = Num::zero();
        $unit->discount_type = Line::PERCENT;
        $taxes = [];
        $item_taxes = [];
        $this->destination_line($unit, $customer, $mode, $taxes, $item_taxes);
        foreach ($item_taxes as $item_tax) {
            if ($item_tax['tax_type'] === self::INCLUDED) {
                $included = Num::bc_add($included, $item_tax['item_tax_amount'], $w);
            }
        }

        return $included;
    }

    /** Tax_lib::get_included_tax(): the tax inside the discounted line total, at the working scale */
    public function included_tax(Num $quantity, Num $price, Num $discount, int $discount_type, Num $rate): Num
    {
        $w = $this->shop->scale;
        $item_total = Cart::item_total($this->shop, $quantity, $price, $discount, $discount_type, true);
        $fraction = Num::bc_div(Num::bc_add(100, $rate, $w), 100, $w);
        $excl = Num::bc_div($item_total, $fraction, $w);

        return Num::bc_sub($item_total, $excl, $w);
    }

    /** Tax_lib::get_tax_for_amount(): basis x rate%, rounded per line with the rounding code */
    public function tax_for_amount(Num $basis, Num $rate, int $rounding_code, int $decimals): Num
    {
        $w = $this->shop->scale;

        return Rounding::round_number($rounding_code, Num::bc_mul($basis, Num::bc_div($rate, 100, $w), $w), $decimals);
    }

    private function base_line(Line $line, ?int $sale_id, array &$taxes, array &$item_taxes): bool
    {
        $taxed = false;
        if ($sale_id === null) {
            $tax_info = $this->store->item_taxes($line->item_id);
        } else {
            $tax_info = [];
            foreach ($this->store->rows('sales_items_taxes', ['sale_id' => $sale_id, 'item_id' => $line->item_id]) as $row) {
                $tax_info[] = ['name' => (string) $row['name'], 'percent' => Schema::num('sales_items_taxes', 'percent', $row['percent'])];
            }
        }
        $sequence = 0;
        foreach ($tax_info as $tax) {
            $basis = Cart::item_total($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type, true);
            if ($this->shop->tax_included) {
                $type = self::INCLUDED;
                $amount = $this->included_tax($line->quantity, $line->price, $line->discount, $line->discount_type, $tax['percent']);
            } else {
                $type = self::EXCLUDED;
                $amount = $this->tax_for_amount($basis, $tax['percent'], Rounding::HALF_UP, $this->shop->tax_decimals);
            }
            if (!$amount->is_zero()) {
                $sequence++;
                $this->update_taxes($taxes, $type, $tax['name'], $tax['percent'], $basis, $amount, $sequence, Rounding::HALF_UP, $tax['name'], null, null, null);
                $sequence++;
                $taxed = true;
            }
            $item_taxes[] = [
                'item_id' => $line->item_id, 'line' => $line->line, 'name' => $tax['name'], 'percent' => $tax['percent'],
                'tax_type' => $type, 'rounding_code' => Rounding::HALF_UP, 'cascade_sequence' => 0, 'item_tax_amount' => $amount,
                'sales_tax_code_id' => null, 'jurisdiction_id' => null, 'tax_category_id' => null,
            ];
        }

        return $taxed;
    }

    /** Tax_lib::apply_destination_tax() */
    private function destination_line(Line $line, ?array $customer, string $mode, array &$taxes, array &$item_taxes): bool
    {
        $taxed = false;
        $category = $line->tax_category_id ?? (int) $this->shop->get('default_tax_category');
        $code = $this->applicable_tax_code($mode, (string) ($customer['city'] ?? ''), (string) ($customer['state'] ?? ''), $customer['sales_tax_code_id'] ?? null);
        if ($code === -1 || $line->price->is_zero()) {
            return false;
        }
        $basis = Cart::item_total($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type, true);
        $last_cascade = 0;
        $cascade_amount = Num::zero();
        foreach ($this->store->tax_rates($code, $category) as $tax) {
            $cascade = (int) $tax['cascade_sequence'];
            if ($cascade !== $last_cascade) {
                $last_cascade = $cascade;
                $basis = $basis->add($cascade_amount); // a float sum in OSPOS
            }
            $rate = $tax['tax_rate'];
            $rounding = (int) $tax['tax_rounding_code'];
            $type = (int) $tax['tax_type'];
            if ($type === self::INCLUDED) {
                $amount = $this->included_tax($line->quantity, $line->price, $line->discount, $line->discount_type, $rate);
            } else {
                $amount = $this->tax_for_amount($basis, $rate, $rounding, $this->shop->tax_decimals);
                $cascade_amount = $cascade_amount->add($amount);
            }
            if (!$amount->is_zero()) {
                $taxed = true;
                $this->update_taxes($taxes, $type, (string) $tax['tax_group'], $rate, $basis, $amount, $tax['tax_group_sequence'], $rounding, (string) $tax['tax_group'], $code, $tax['rate_jurisdiction_id'], $category);
            }
            $item_taxes[] = [
                'line' => $line->line, 'item_id' => $line->item_id, 'name' => (string) $tax['tax_group'], 'percent' => $rate,
                'tax_type' => $type, 'rounding_code' => $rounding, 'cascade_sequence' => $cascade, 'item_tax_amount' => $amount,
                'sales_tax_code_id' => $code, 'jurisdiction_id' => $tax['rate_jurisdiction_id'], 'tax_category_id' => $tax['rate_tax_category_id'],
                'tax_group_sequence' => $tax['tax_group_sequence'],
            ];
        }

        return $taxed;
    }

    /**
     * Tax_lib::get_applicable_tax_code(): a sale always uses the shop's default code; other modes use the
     * customer's own code, else the code for the customer's city and state, else the default
     */
    public function applicable_tax_code(string $mode, string $city, string $state, int|string|null $customer_code): int
    {
        if ($mode === 'sale') {
            return (int) $this->shop->get('default_tax_code');
        }
        if ($customer_code === null || $customer_code === '' || (int) $customer_code === 0) {
            $found = $this->store->tax_code_for($city, $state);

            return $found ?? (int) $this->shop->get('default_tax_code');
        }

        return (int) $customer_code;
    }

    /** Tax_lib::update_taxes(): add a line's tax to its group; the first line's amounts are kept as they are */
    private function update_taxes(array &$taxes, int $type, string $group, Num $rate, Num $basis, Num $amount, ?int $sequence, int $rounding, string $name, ?int $code, ?int $jurisdiction, ?int $category): void
    {
        $key = self::group_key($rate, $group);
        if (!array_key_exists($key, $taxes)) {
            $taxes[$key] = [
                'tax_type' => $type, 'tax_group' => $group, 'sale_tax_basis' => $basis, 'sale_tax_amount' => $amount,
                'print_sequence' => $sequence, 'name' => $name, 'tax_rate' => $rate, 'sales_tax_code_id' => $code,
                'jurisdiction_id' => $jurisdiction, 'tax_category_id' => $category, 'rounding_code' => $rounding,
            ];
        } else {
            $taxes[$key]['sale_tax_basis'] = Num::bc_add($taxes[$key]['sale_tax_basis'], $basis, 4);
            $taxes[$key]['sale_tax_amount'] = Num::bc_add($taxes[$key]['sale_tax_amount'], $amount, 4);
        }
    }

    /** "X12-VAT": 'X' . (float) rate . '% ' . group, spaces to hyphens, other symbols dropped (8.25% -> "X825-...") */
    public static function group_key(Num $rate, string $group): string
    {
        $text = 'X' . $rate->float14()->text() . '% ' . $group;
        $text = str_replace(' ', '-', $text);

        return (string) preg_replace('/[^A-Za-z0-9\-]/', '', $text);
    }

    /** Two tax group arrays compared as PHP 7.4 compares arrays (field by field, in OSPOS's field order) */
    private static function compare_groups(array $a, array $b): int
    {
        foreach (['tax_type', 'tax_group', 'sale_tax_basis', 'sale_tax_amount', 'print_sequence', 'name', 'tax_rate', 'sales_tax_code_id', 'jurisdiction_id', 'tax_category_id', 'rounding_code'] as $field) {
            $c = self::php_compare($a[$field], $b[$field]);
            if ($c !== 0) {
                return $c;
            }
        }

        return 0;
    }

    /** PHP 7.4 loose comparison of two scalars (numbers and numeric text by value, other text byte by byte) */
    public static function php_compare(mixed $a, mixed $b): int
    {
        if ($a === null || $b === null) {
            if ($a === null && $b === null) {
                return 0;
            }
            $other = $a ?? $b;
            $truthy = $other instanceof Num ? !$other->is_zero() : ($other !== '' && $other !== '0' && $other !== 0 && $other !== false);

            return ($a === null ? -1 : 1) * ($truthy ? 1 : 0);
        }
        $numeric_a = $a instanceof Num || is_int($a) || (is_string($a) && is_numeric($a));
        $numeric_b = $b instanceof Num || is_int($b) || (is_string($b) && is_numeric($b));
        if ($numeric_a && $numeric_b) {
            return Num::of($a)->cmp($b);
        }

        return strcmp((string) $a, (string) $b) <=> 0;
    }

    /** Tax_lib::round_taxes(): groups in print sequence order, each total rounded with its code */
    private function round_taxes(array $taxes): array
    {
        $decimals = $this->shop->tax_included ? $this->shop->tax_decimals : $this->shop->currency_decimals;
        // array_multisort($sequences, SORT_ASC, $taxes): groups with the same print sequence are ordered by the
        // group arrays themselves, compared the PHP way field by field (tax type, then the group's name: "Sales"
        // before "Tax", base_excl-0006)
        $keys = array_keys($taxes);
        $order = array_keys($keys);
        usort($order, fn ($a, $b) => ((int) $taxes[$keys[$a]]['print_sequence'] <=> (int) $taxes[$keys[$b]]['print_sequence']) ?: self::compare_groups($taxes[$keys[$a]], $taxes[$keys[$b]]) ?: $a <=> $b);
        $sorted = [];
        foreach ($order as $i) {
            $tax = $taxes[$keys[$i]];
            $tax['sale_tax_amount'] = Rounding::round_group($tax['rounding_code'], $tax['sale_tax_amount'], $decimals);
            $sorted[$keys[$i]] = $tax;
        }

        return $sorted;
    }
}

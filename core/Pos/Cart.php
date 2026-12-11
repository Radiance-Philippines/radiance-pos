<?php
namespace Radiance\Pos;

/**
 * The cashier's cart: its lines keyed by line number, and the line arithmetic every total is built
 * from, at the shop's working scale (bcmath truncation, Num::bc_*):
 *   total            = quantity x price
 *   discount amount  = percent: total x (discount / 100), fixed: quantity x discount; rounded half up to currency
 *   discounted total = total - discount amount
 * Quirks kept (tests/golden/README.md): a fixed discount above the price makes the line negative (21); scanning an
 * item again recomputes its totals with the discount of the scan but keeps the line's own discount; kits cap each
 * component's fixed discount at its price and move the rest on (21); "kit item only" pricing sells the rest at 0.
 */
final class Cart
{
    public const PRICE_MODE_STANDARD = 0;
    public const PRICE_MODE_KIT = 1;

    public const PRICE_OPTION_ALL = 0;
    public const PRICE_OPTION_KIT = 1;
    public const PRICE_OPTION_KIT_STOCK = 2;

    public const PRINT_ALL = 0;
    public const PRINT_PRICED = 1;
    public const PRINT_KIT = 2;

    public const ITEM_KIT = 1;
    public const ITEM_AMOUNT_ENTRY = 2;
    public const ITEM_TEMP = 3;
    public const HAS_STOCK = 0;

    /** @var array<int, Line> line number => line, in the order they were added */
    public array $lines = [];

    public function __construct(private Shop $shop, private Store $store)
    {
    }

    // ---- line arithmetic ----

    /** A line's total: quantity x price, less its discount when $include_discount */
    public static function item_total(Shop $shop, Num $quantity, Num $price, Num $discount, int $discount_type, bool $include_discount = false): Num
    {
        $total = Num::bc_mul($quantity, $price, $shop->scale);
        if ($include_discount) {
            return Num::bc_sub($total, self::item_discount($shop, $quantity, $price, $discount, $discount_type), $shop->scale);
        }

        return $total;
    }

    /**
     * A line's discount amount: rounded half up to currency decimals (as a float rounds it), never more than the line
     * itself nor turned into a mark-up (Aikido, discount bounds; the owner's decision of 2026-12-11 over
     * tests/golden/README #21): between 0 and the line's total, whatever discount the shop, the customer or the
     * cashier gave it, as a kit's components already were
     */
    public static function item_discount(Shop $shop, Num $quantity, Num $price, Num $discount, int $discount_type): Num
    {
        $w = $shop->scale;
        $total = Num::bc_mul($quantity, $price, $w);
        if ($discount_type === Line::PERCENT) {
            $amount = Num::bc_mul($total, Num::bc_div($discount, 100, $w), $w);
        } else {
            $amount = Num::bc_mul($quantity, $discount, $w);
        }
        if ($amount->sign() !== 0 && $amount->sign() !== $total->sign()) {
            $amount = Num::zero();
        } elseif ($amount->abs()->gt($total->abs())) {
            $amount = $total;
        }

        return $amount->round($shop->currency_decimals, Num::HALF_UP)->float14();
    }

    /** A line's total less a discount amount already worked out */
    public static function extended_amount(Shop $shop, Num $quantity, Num $price, Num $discount_amount): Num
    {
        return Num::bc_sub(Num::bc_mul($quantity, $price, $shop->scale), $discount_amount, $shop->scale);
    }

    /** The base-system tax of a line (included or added, per tax_included) */
    public function item_tax(Line $line, Num $percent): Num
    {
        $w = $this->shop->scale;
        $item_total = self::item_total($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type, true);
        if ($this->shop->tax_included) {
            $fraction = Num::bc_div(Num::bc_add(100, $percent, $w), 100, $w);

            return Num::bc_sub($item_total, Num::bc_div($item_total, $fraction, $w), $w);
        }

        return Num::bc_mul($item_total, Num::bc_div($percent, 100, $w), $w);
    }

    /** Recompute a line's own totals (done whenever a line is edited) */
    public function retotal(Line $line, ?Num $discount = null, ?int $discount_type = null): void
    {
        $discount ??= $line->discount;
        $discount_type ??= $line->discount_type;
        $line->total = self::item_total($this->shop, $line->quantity, $line->price, $discount, $discount_type);
        $line->discounted_total = self::item_total($this->shop, $line->quantity, $line->price, $discount, $discount_type, true);
    }

    /** The cart's subtotal: with or without the discounts, with or without the included taxes */
    public function subtotal(bool $include_discount = false, bool $exclude_tax = false): Num
    {
        $w = $this->shop->scale;
        $subtotal = Num::zero();
        foreach ($this->lines as $line) {
            $item_total = self::item_total($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type, $include_discount);
            if ($exclude_tax && $this->shop->tax_included) {
                // get_item_total_tax_exclusive(): the item's own (base-system) taxes, whatever the tax system
                foreach ($this->store->item_taxes($line->item_id) as $tax) {
                    $item_total = Num::bc_sub($item_total, $this->item_tax($line, $tax['percent']), $w);
                }
            }
            $subtotal = Num::bc_add($subtotal, $item_total, $w);
        }

        return $subtotal;
    }

    /** The sum of the line discounts (lines with a discount above 0) */
    public function discount(): Num
    {
        $sum = Num::zero();
        foreach ($this->lines as $line) {
            if ($line->discount->gt(0)) {
                $sum = Num::bc_add($sum, self::item_discount($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type), $this->shop->scale);
            }
        }

        return $sum;
    }

    // ---- cart operations ----

    /**
     * Adds an item or a kit's items. $discount is passed by reference: a kit's fixed discount is used up
     * component by component. Returns false when no item matches (deleted items only with $include_deleted).
     */
    public function add_item(string $item_key, Num $quantity, int $location, Num &$discount, int $discount_type = Line::PERCENT, int $price_mode = self::PRICE_MODE_STANDARD, ?int $kit_price_option = null, ?int $kit_print_option = null, ?Num $price_override = null, ?string $description = null, ?string $serialnumber = null, bool $include_deleted = false, ?int $print_option = null): bool
    {
        $item = $this->store->find_item($item_key, $include_deleted);
        if ($item === null) {
            return false;
        }
        $applied = $discount;
        $item_id = (int) $item['item_id'];
        $item_type = (int) $item['item_type'];
        $stock_type = (int) $item['stock_type'];
        $price = Schema::num('items', 'unit_price', $item['unit_price']);
        $cost = Schema::num('items', 'cost_price', $item['cost_price']);
        if ($price_override !== null) {
            $price = $price_override;
        }

        if ($price_mode === self::PRICE_MODE_KIT) {
            if (!($kit_price_option === self::PRICE_OPTION_ALL
                || ($kit_price_option === self::PRICE_OPTION_KIT && $item_type === self::ITEM_KIT)
                || ($kit_price_option === self::PRICE_OPTION_KIT_STOCK && $stock_type === self::HAS_STOCK))) {
                $price = Num::zero();
                $applied = Num::zero();
            }
            if ($price->is_zero()) {
                $applied = Num::zero();
            }
            if ($discount_type === Line::FIXED) {
                if ($applied->gt($price)) {
                    $applied = $price;
                    $discount = $discount->sub($applied);
                } else {
                    $discount = Num::zero();
                }
            }
        }

        $maxkey = 0;
        $existing = null;
        foreach ($this->lines as $line) {
            if ($maxkey <= $line->line) {
                $maxkey = $line->line;
            }
            if ($line->item_id === $item_id && $line->item_location === $location) {
                $existing = $line->line;
                if (!(int) $item['is_serialized']) {
                    $quantity = Num::bc_add($quantity, $this->lines[$existing]->quantity, $this->shop->scale);
                }
            }
        }
        $insertkey = $maxkey + 1;

        if ($price_mode === self::PRICE_MODE_KIT) {
            if ($kit_print_option === self::PRINT_ALL
                || ($kit_print_option === self::PRINT_KIT && $item_type === self::ITEM_KIT)
                || ($kit_print_option === self::PRINT_PRICED && $price->gt(0))) {
                $selected_print = Line::PRINT_YES;
            } else {
                $selected_print = Line::PRINT_NO;
            }
        } else {
            $selected_print = $print_option ?? Line::PRINT_YES;
        }

        $total = self::item_total($this->shop, $quantity, $price, $applied, $discount_type);
        $discounted_total = self::item_total($this->shop, $quantity, $price, $applied, $discount_type, true);

        if ($existing === null || (int) $item['is_serialized']) {
            $line = new Line();
            $line->item_id = $item_id;
            $line->item_location = $location;
            $line->line = $insertkey;
            $line->name = (string) $item['name'];
            $line->item_number = $item['item_number'];
            $line->description = $description ?? (string) $item['description'];
            $line->serialnumber = $serialnumber ?? '';
            $line->allow_alt_description = (int) $item['allow_alt_description'];
            $line->is_serialized = (int) $item['is_serialized'];
            $line->quantity = $quantity;
            $line->discount = $applied;
            $line->discount_type = $discount_type;
            $line->in_stock = $this->store->stock($item_id, $location);
            $line->price = $price;
            $line->cost_price = $cost;
            $line->total = $total;
            $line->discounted_total = $discounted_total;
            $line->print_option = $selected_print;
            $line->stock_type = $stock_type;
            $line->item_type = $item_type;
            $line->tax_category_id = $item['tax_category_id'] === null ? null : (int) $item['tax_category_id'];
            $this->lines[$insertkey] = $line;
        } else {
            $line = $this->lines[$existing];
            $line->quantity = $quantity;
            $line->total = $total;
            $line->discounted_total = $discounted_total;
        }

        return true;
    }

    /**
     * A line edited: the line form posts every field as the page shows it. A typed discounted total (amount
     * entry items) sets the quantity: total / price at quantity decimals.
     */
    public function edit_item(int $key, string $description, string $serialnumber, Num $quantity, Num $discount, ?int $discount_type, Num $price, ?Num $discounted_total = null): void
    {
        if (!isset($this->lines[$key])) {
            return;
        }
        $line = $this->lines[$key];
        if ($discounted_total !== null && !$discounted_total->eq($line->discounted_total)) {
            $quantity = Num::bc_div($discounted_total, $price, $this->shop->quantity_decimals);
        }
        $line->description = $description;
        $line->serialnumber = $serialnumber;
        $line->quantity = $quantity;
        $line->discount = $discount;
        if ($discount_type !== null) {
            $line->discount_type = $discount_type;
        }
        $line->price = $price;
        $this->retotal($line);
    }

    public function delete_item(int $key): void
    {
        unset($this->lines[$key]);
    }

    /**
     * The customer's discount: lines without a discount take the customer's; their totals use the customer's discount
     * type but the line keeps its own type (behaviour 22). $applies: only the lines it accepts (a special-discount
     * customer's discount goes only on the lines its code covers, #99); null: every line.
     */
    public function apply_customer_discount(Num $discount, int $discount_type, ?callable $applies = null): void
    {
        foreach ($this->lines as $line) {
            if ($line->discount->is_zero() && ($applies === null || $applies($line))) {
                $line->discount = $discount;
                $line->total = self::item_total($this->shop, $line->quantity, $line->price, $discount, $discount_type);
                $line->discounted_total = self::item_total($this->shop, $line->quantity, $line->price, $discount, $discount_type, true);
            }
        }
    }

    /** How many of an item the cart already holds at a location (summed as floats sum it) */
    public function quantity_added(int $item_id, int $location): Num
    {
        $sum = Num::zero();
        foreach ($this->lines as $line) {
            if ($line->item_id === $item_id && $line->item_location === $location) {
                $sum = $sum->add($line->quantity);
            }
        }

        return $sum;
    }

    /**
     * The lines a receipt prints (print option "yes"), a zero-price line without its
     * discount (behaviour 24), in line order, except receipt order "group by category" (stock type, description,
     * name). "Group by type" never sorts: its array_multisort call is broken (behaviour 26).
     *
     * @return list<Line> copies
     */
    public function printable(): array
    {
        $out = [];
        foreach ($this->lines as $line) {
            if ($line->print_option === Line::PRINT_YES) {
                $copy = clone $line;
                if ($copy->price->is_zero()) {
                    $copy->discount = Num::zero();
                }
                $out[] = $copy;
            }
        }
        $sequence = $this->shop->get('line_sequence');
        if ($sequence === '1') {
            return $out;
        }
        if ($sequence === '2') {
            $index = array_keys($out);
            usort($index, fn ($a, $b) => ($out[$b]->stock_type <=> $out[$a]->stock_type) ?: strcmp($out[$a]->description, $out[$b]->description) ?: strcmp($out[$a]->name, $out[$b]->name) ?: $a <=> $b);

            return array_map(fn ($i) => $out[$i], $index);
        }
        usort($out, fn ($a, $b) => $a->line <=> $b->line);

        return $out;
    }

    public function count(): int
    {
        return count($this->lines);
    }

    public function __clone()
    {
        foreach ($this->lines as $k => $line) {
            $this->lines[$k] = clone $line;
        }
    }
}

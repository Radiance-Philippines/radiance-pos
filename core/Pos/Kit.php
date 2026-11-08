<?php
namespace Radiance\Pos;

/**
 * A kit's price (Kits v2, #256; the owner's ruling of 2026-11-08: option A of radiance-pos-apps docs/KITS-REDESIGN.md,
 * "a bundle of items, one price"). A kit is its items and one price rule, rung as its items' own lines, so VAT,
 * VAT-exempt, SC/PWD coverage, stock and returns stay per item. This is the one function the kits list, the barcode
 * labels, the register's tiles, the kit form's preview and the register itself use: they can no longer disagree.
 *
 * The rule:
 *   - pricing "items": the items' own prices, with nothing off, a percent off (on every line as the line's percent,
 *     exactly as a percent kit rings today, so today's percent kits keep their money to the centavo) or an amount off
 *     the whole kit (once per kit: the list's and the label's meaning, the owner's ₱-off ruling);
 *   - pricing "own": its own price; the difference D from its items' prices is the kit's discount (a price above the
 *     items' is refused).
 * An amount off or an own price is shared across the lines (§4.3), in whole centavos, never through floats:
 *   1. each line's per-unit discount is D x its price / the kit's items' total, rounded down to the centavo;
 *   2. the centavos left go to the lines one per unit, highest price first, while what is left covers the line's
 *      units (a line of 1 takes all that is left), pass after pass;
 *   3. what still cannot be placed whole goes as one more centavo per unit to the line with the fewest units: the kit
 *      then charges those few centavos LESS than its price, never more.
 * The per-unit discounts are worked out once, for one kit, so n kits cost exactly n x one kit (whole quantities; a
 * component kept with decimals rounds its own line, as any line does). Each line's money is the engine's own line
 * arithmetic (Cart::item_total, Cart::item_discount), so what this says is what the register charges.
 *
 * can_make(): per branch, how many kits its stock makes (the lowest of each stocked item's stock / its kit quantity).
 * Pure: no database, no session. Ported line for line to the apps' core (core/src/kit.rs), proven by
 * tools/kit-vectors.php.
 */
final class Kit
{
    public const ITEMS = 'items';
    public const OWN = 'own';
    public const OFF_NONE = 'none';
    public const OFF_PERCENT = 'percent';
    public const OFF_AMOUNT = 'amount';

    /**
     * @param array{pricing: string, off_kind?: string, off_value?: Num, own_price?: ?Num} $rule off_value: the percent
     *        (5.00 = 5%) or the amount off one kit; own_price: one kit's price
     * @param list<array{item_id: int, quantity: Num, price: Num}> $items in the kit's order; quantity: per kit
     * @return array{error: ?string, lines: list<array{item_id: int, quantity: Num, price: Num, discount: Num, discount_type: int, total: Num, discount_amount: Num, amount: Num}>, list: Num, target: Num, amount: Num, discount: Num, under: Num}
     *         lines: as the register rings them for $kits kits; list: the items at their prices; target: what the rule
     *         asks; amount: what it charges (the lines' sum); discount: list - amount; under: target - amount (0, or the
     *         few centavos it charges less)
     */
    public static function price(Shop $shop, array $rule, array $items, int $kits = 1): array
    {
        $w = $shop->scale;
        $cd = $shop->currency_decimals;
        $pricing = $rule['pricing'] ?? '';
        $off_kind = $pricing === self::ITEMS ? ($rule['off_kind'] ?? self::OFF_NONE) : self::OFF_AMOUNT;
        $error = static fn (string $key): array => ['error' => $key, 'lines' => [], 'list' => Num::zero(), 'target' => Num::zero(), 'amount' => Num::zero(), 'discount' => Num::zero(), 'under' => Num::zero()];
        if (!in_array($pricing, [self::ITEMS, self::OWN], true) || !in_array($off_kind, [self::OFF_NONE, self::OFF_PERCENT, self::OFF_AMOUNT], true)) {
            return $error('rpos_kits_rule_unknown');
        }
        if ($items === []) {
            return $error('rpos_kits_no_items');
        }
        if ($kits < 1) {
            return $error('rpos_kits_whole_kits');
        }
        foreach ($items as $item) {
            if ($item['quantity']->sign() <= 0 || $item['price']->sign() < 0) {
                return $error('rpos_kits_item_quantity');
            }
        }

        // one kit's items at their prices
        $sum = Num::zero();
        foreach ($items as $item) {
            $sum = Num::bc_add($sum, Num::bc_mul($item['quantity'], $item['price'], $w), $w);
        }

        $discounts = [];
        $type = Line::PERCENT;
        $off = Num::zero(); // D, one kit's discount, for an amount off or an own price
        if ($off_kind === self::OFF_PERCENT) {
            $percent = $rule['off_value'] ?? Num::zero();
            if ($percent->sign() < 0 || $percent->gt(100)) {
                return $error('rpos_kits_percent_range');
            }
            $discounts = array_fill(0, count($items), $percent);
        } elseif ($off_kind === self::OFF_NONE) {
            $discounts = array_fill(0, count($items), Num::zero());
        } else {
            $type = Line::FIXED;
            if ($pricing === self::OWN) {
                $own = $rule['own_price'] ?? null;
                if ($own === null || $own->sign() <= 0) {
                    return $error('rpos_kits_price_needed');
                }
                $off = Num::bc_sub($sum->round($cd, Num::HALF_UP), $own->round($cd, Num::HALF_UP), $w);
                if ($off->sign() < 0) {
                    return $error('rpos_kits_price_above_items');
                }
            } else {
                $off = ($rule['off_value'] ?? Num::zero())->round($cd, Num::HALF_UP);
                if ($off->sign() < 0 || $off->gt($sum)) {
                    return $error('rpos_kits_off_above_items');
                }
            }
            $discounts = self::share($shop, $items, $sum, $off);
        }

        $lines = [];
        $list = Num::zero();
        $amount = Num::zero();
        $taken = Num::zero();
        foreach ($items as $i => $item) {
            $quantity = Num::bc_mul($item['quantity'], $kits, $w);
            $total = Cart::item_total($shop, $quantity, $item['price'], $discounts[$i], $type);
            $discount_amount = Cart::item_discount($shop, $quantity, $item['price'], $discounts[$i], $type);
            $line_amount = Num::bc_sub($total, $discount_amount, $w);
            $lines[] = ['item_id' => (int) $item['item_id'], 'quantity' => $quantity, 'price' => $item['price'], 'discount' => $discounts[$i], 'discount_type' => $type,
                'total' => $total, 'discount_amount' => $discount_amount, 'amount' => $line_amount];
            $list = Num::bc_add($list, $total, $w);
            $amount = Num::bc_add($amount, $line_amount, $w);
            $taken = Num::bc_add($taken, $discount_amount, $w);
        }
        $target = $type === Line::FIXED ? Num::bc_sub($list, Num::bc_mul($off, $kits, $w), $w) : $amount;

        return ['error' => null, 'lines' => $lines, 'list' => $list, 'target' => $target, 'amount' => $amount, 'discount' => $taken, 'under' => Num::bc_sub($target, $amount, $w)];
    }

    /**
     * One kit's discount $off shared as per-unit discounts (the class comment's steps 1-3)
     * @param list<array{item_id: int, quantity: Num, price: Num}> $items
     * @return list<Num> each line's discount per unit
     */
    private static function share(Shop $shop, array $items, Num $sum, Num $off): array
    {
        $w = $shop->scale;
        $cd = $shop->currency_decimals;
        $cent = Num::scaled(1, $cd);
        if ($off->is_zero() || $sum->is_zero()) {
            return array_fill(0, count($items), Num::zero());
        }
        // 1. D x price / the items' total, rounded down to the centavo (all positive: truncation is rounding down)
        $per = [];
        foreach ($items as $i => $item) {
            $per[$i] = Num::bc_div(Num::bc_mul($off, $item['price'], $w + $cd), $sum, $cd);
        }
        $left = static function () use ($shop, $items, &$per, $off, $w): Num {
            $given = Num::zero();
            foreach ($items as $i => $item) {
                $given = Num::bc_add($given, Cart::item_discount($shop, $item['quantity'], $item['price'], $per[$i], Line::FIXED), $w);
            }

            return Num::bc_sub($off, $given, $w);
        };
        $whole = static fn (Num $q): bool => $q->scale === 0;
        // a line can take one more centavo per unit while its per-unit discount stays within its price
        $room = static function (int $i) use (&$per, $items, $cent, $cd): bool {
            return !Num::bc_add($per[$i], $cent, $cd)->gt($items[$i]['price']);
        };
        // highest price first, then the kit's order
        $order = array_keys($items);
        usort($order, static fn (int $a, int $b): int => $items[$b]['price']->cmp($items[$a]['price']) ?: $a <=> $b);

        // 2. one more centavo per unit while what is left covers the line's units; a line of 1 takes all that is left
        $rest = $left();
        do {
            $moved = false;
            foreach ($order as $i) {
                if ($rest->sign() <= 0) {
                    break 2;
                }
                $q = $items[$i]['quantity'];
                if (!$whole($q) || !$room($i)) {
                    continue;
                }
                if ($q->eq(1)) {
                    $cap = Num::bc_sub($items[$i]['price'], $per[$i], $cd);
                    $per[$i] = Num::bc_add($per[$i], $cap->lt($rest) ? $cap : $rest, $cd);
                    $rest = $left();
                    $moved = true;
                } elseif (!Num::bc_mul($q, $cent, $cd)->gt($rest)) {
                    $per[$i] = Num::bc_add($per[$i], $cent, $cd);
                    $rest = $left();
                    $moved = true;
                }
            }
        } while ($moved && $rest->sign() > 0);

        // 3. what cannot be placed whole: one more centavo per unit on the line with the fewest units (the kit charges
        //    those centavos less, never more)
        while ($rest->sign() > 0) {
            $pick = null;
            foreach ($order as $i) {
                if ($room($i) && ($pick === null || $items[$i]['quantity']->lt($items[$pick]['quantity']))) {
                    $pick = $i;
                }
            }
            if ($pick === null) {
                break; // every line at its full price off: nothing more to give
            }
            $per[$pick] = Num::bc_add($per[$pick], $cent, $cd);
            $rest = $left();
        }

        return array_values($per);
    }

    /**
     * How many kits each branch's stock makes: the lowest, over the items that keep stock, of their stock divided by
     * their kit quantity (rounded down; none on hand or less is 0). A kit with nothing that keeps stock: null (no
     * limit). Ringing more than this only warns (behaviour 28).
     * @param list<array{item_id: int, quantity: Num, stocked: bool}> $items
     * @param array<int, array<int, Num>> $stock location => item_id => quantity on hand
     * @return array<int, ?int> location => kits
     */
    public static function can_make(array $items, array $stock): array
    {
        $out = [];
        foreach ($stock as $location => $on_hand) {
            $make = null;
            foreach ($items as $item) {
                if (!$item['stocked'] || $item['quantity']->sign() <= 0) {
                    continue;
                }
                $have = $on_hand[(int) $item['item_id']] ?? Num::zero();
                $kits = $have->sign() <= 0 ? 0 : (int) Num::bc_div($have, $item['quantity'], 0)->text(0);
                $make = $make === null ? $kits : min($make, $kits);
            }
            $out[$location] = $make;
        }

        return $out;
    }
}

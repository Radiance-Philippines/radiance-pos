<?php
namespace Radiance\Pos;

/**
 * A kit of before Kits v2 read as a Kits v2 kit (#256; radiance-pos-apps docs/KITS-REDESIGN.md §5, with the owner's
 * answers of 2026-11-08: an amount off is the list's and the label's price, once a kit; a kit the register rings at
 * ₱0.00 gets its items' prices less its discount, with "Check this price"; an old kit item stays an ordinary item).
 * The one mapping: the conversion report (modules/item_kits/lib/Kit_report) shows it, and a kit without an rpos_kits
 * row is read through it. Pure: the kit's rows in, the rule out (Kit::price's), with the reasons in words' keys.
 *
 *   Price option "Kit and components" (0)  its items' prices with the kit's percent (the same money to the centavo) or
 *                                          its amount off once a kit (the list's meaning)
 *   Price option "Kit only" (1)            with a kit item at a price: its own price, what the register charges for the
 *                                          kit item (its price less its discount); without one, or with it deleted or
 *                                          at ₱0 (the register rang the kit at ₱0.00): its items' prices less its
 *                                          discount, check_price
 *   Price option "Kit and stock" (2)       its own price: the list's figure (the kit item's price, the stocked items,
 *                                          less the discount once), within its items' prices
 *   A kit item at a price, not deleted     one more item of the kit (1, first, as the register rang it), its stock and
 *                                          its tax as today; at ₱0 it is left out (it only printed a ₱0 line)
 *   Print "Priced only" / "Kit only"       gone: the receipt prints the kit, then its items (said in the reasons)
 */
final class KitMap
{
    /** item_kits' old options (modules/item_kits/Item_kit_rules) */
    public const PRICE_ALL = 0;
    public const PRICE_KIT_ONLY = 1;
    public const PRICE_KIT_STOCK = 2;
    public const PERCENT = 0;
    public const HAS_STOCK = 0;

    /**
     * @param array{item_kit_id: int|string, item_id: int|string, kit_discount: int|string, kit_discount_type: int|string, price_option: int|string, print_option: int|string} $kit
     *        the item_kits row (kit_discount as stored: x100)
     * @param array{item_id: int|string, name?: string, unit_price: int|string, stock_type?: int|string, deleted: int|string}|null $kit_item
     *        its kit item's items row (unit_price as stored: x100), null when it has none or the row is gone
     * @param list<array{item_id: int|string, quantity: int|string, unit_price: int|string, stock_type: int|string, deleted: int|string}> $components
     *        its items in the kit's order (quantity x1000, unit_price x100)
     * @return array{rule: array{pricing: string, off_kind: string, off_value: Num, own_price: ?Num}, items: list<array{item_id: int, quantity: Num, price: Num}>,
     *         row: array{pricing: string, off_kind: string, off_value: int, own_price: ?int, check_price: int}, reasons: list<string>, deleted: list<int>}
     *         rule and items: Kit::price's; row: the rpos_kits columns; reasons: rpos_kits_why_* keys; deleted: the ids of
     *         its deleted items (a kit with one is not rung until it is fixed)
     */
    public static function map(Shop $shop, array $kit, ?array $kit_item, array $components): array
    {
        $cd = $shop->currency_decimals;
        $w = $shop->scale;
        $off = Num::scaled((int) $kit['kit_discount'], 2);
        $percent = (int) $kit['kit_discount_type'] === self::PERCENT;
        $option = (int) $kit['price_option'];
        $reasons = [];

        $items = [];
        $deleted = [];
        foreach ($components as $c) {
            $items[] = ['item_id' => (int) $c['item_id'], 'quantity' => Num::scaled((int) $c['quantity'], 3), 'price' => Num::scaled((int) $c['unit_price'], 2)];
            if ((int) $c['deleted'] !== 0) {
                $deleted[] = (int) $c['item_id'];
            }
        }
        $kit_price = $kit_item !== null ? Num::scaled((int) $kit_item['unit_price'], 2) : Num::zero();
        $usable = $kit_item !== null && (int) $kit['item_id'] > 0 && (int) $kit_item['deleted'] === 0;
        if ($kit_item !== null && (int) $kit['item_id'] > 0 && !$usable) {
            $reasons[] = 'rpos_kits_why_kit_item_deleted';
        }
        if ($usable && $kit_price->sign() > 0) {
            array_unshift($items, ['item_id' => (int) $kit_item['item_id'], 'quantity' => Num::int(1), 'price' => $kit_price]);
            $reasons[] = 'rpos_kits_why_kit_item_kept';
        } elseif ($usable) {
            $reasons[] = 'rpos_kits_why_kit_item_free';
        }
        $sum = Num::zero();
        foreach ($items as $item) {
            $sum = Num::bc_add($sum, Num::bc_mul($item['quantity'], $item['price'], $w), $w);
        }
        $sum = $sum->round($cd, Num::HALF_UP);

        // its items' prices with the kit's own discount (percent: on every line, as today; amount: once a kit)
        $items_rule = static function () use ($off, $percent): array {
            if ($off->is_zero()) {
                return ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_NONE, 'off_value' => Num::zero(), 'own_price' => null];
            }

            return ['pricing' => Kit::ITEMS, 'off_kind' => $percent ? Kit::OFF_PERCENT : Kit::OFF_AMOUNT, 'off_value' => $off, 'own_price' => null];
        };
        $own_rule = static fn (Num $own): array => ['pricing' => Kit::OWN, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::zero(), 'own_price' => $own];
        $check = 0;

        if ($option === self::PRICE_KIT_ONLY) {
            // the register charged the kit item's line alone, at its price less the kit's discount
            $charged = Num::zero();
            if ($usable && $kit_price->sign() > 0) {
                $type = $percent ? Line::PERCENT : Line::FIXED;
                $charged = Num::bc_sub(Cart::item_total($shop, Num::int(1), $kit_price, $off, $type), Cart::item_discount($shop, Num::int(1), $kit_price, $off, $type), $w)->round($cd, Num::HALF_UP);
            }
            if ($charged->sign() > 0) {
                $rule = $own_rule($charged);
                $reasons[] = 'rpos_kits_why_own_from_kit_item';
            } else {
                $rule = $items_rule();
                $check = 1;
                $reasons[] = 'rpos_kits_why_was_free';
            }
        } elseif ($option === self::PRICE_KIT_STOCK) {
            // the list's figure: the kit item's price, the stocked items, less the discount once (Item_kit_rules::totals)
            $list = $kit_item !== null ? $kit_price : Num::zero();
            foreach ($components as $c) {
                if ((int) $c['stock_type'] === self::HAS_STOCK) {
                    $list = Num::bc_add($list, Num::bc_mul(Num::scaled((int) $c['quantity'], 3), Num::scaled((int) $c['unit_price'], 2), $w), $w);
                }
            }
            $list_off = $percent ? Num::bc_mul($list, Num::bc_div($off, 100, $w), $w) : $off;
            $own = Num::bc_sub($list, $list_off->round($cd, Num::HALF_UP), $w)->round($cd, Num::HALF_UP);
            if ($own->gt($sum)) {
                $own = $sum;
                $reasons[] = 'rpos_kits_why_own_capped';
            }
            if ($own->sign() > 0) {
                $rule = $own_rule($own);
                $reasons[] = 'rpos_kits_why_own_from_list';
            } else {
                $rule = $items_rule();
                $check = 1;
                $reasons[] = 'rpos_kits_why_was_free';
            }
        } else {
            $rule = $items_rule();
            $reasons[] = $rule['off_kind'] === Kit::OFF_AMOUNT ? 'rpos_kits_why_amount_once' : 'rpos_kits_why_same';
        }
        if ((int) $kit['print_option'] !== 0) {
            $reasons[] = 'rpos_kits_why_print';
        }
        if ($deleted !== []) {
            $reasons[] = 'rpos_kits_why_deleted_item';
        }

        return [
            'rule' => $rule,
            'items' => $items,
            'row' => self::row($rule, $check),
            'reasons' => $reasons,
            'deleted' => $deleted,
        ];
    }

    /**
     * A rule as its rpos_kits columns: percent x100 (5.00% = 500), amounts in centavos
     * @return array{pricing: string, off_kind: string, off_value: int, own_price: ?int, check_price: int}
     */
    public static function row(array $rule, int $check_price = 0): array
    {
        return [
            'pricing' => (string) $rule['pricing'],
            'off_kind' => $rule['pricing'] === Kit::ITEMS ? (string) $rule['off_kind'] : Kit::OFF_NONE,
            'off_value' => $rule['pricing'] === Kit::ITEMS && $rule['off_kind'] !== Kit::OFF_NONE ? $rule['off_value']->to_scaled(2) : 0,
            'own_price' => $rule['own_price'] !== null ? $rule['own_price']->to_scaled(2) : null,
            'check_price' => $check_price,
        ];
    }

    /**
     * An rpos_kits row as Kit::price's rule (the reverse of row())
     * @param array{pricing: string, off_kind: string, off_value: int|string, own_price: int|string|null} $row
     * @return array{pricing: string, off_kind: string, off_value: Num, own_price: ?Num}
     */
    public static function rule(array $row): array
    {
        return [
            'pricing' => (string) $row['pricing'],
            'off_kind' => (string) $row['off_kind'],
            'off_value' => Num::scaled((int) $row['off_value'], 2),
            'own_price' => $row['own_price'] !== null ? Num::scaled((int) $row['own_price'], 2) : null,
        ];
    }
}

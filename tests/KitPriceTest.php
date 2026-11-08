<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Cart;
use Radiance\Pos\Kit;
use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;

/*
 * Kits v2's one price function (#256, core/Pos/Kit.php; option A of radiance-pos-apps docs/KITS-REDESIGN.md): the
 * design's worked examples to the centavo (A: today's percent kit unchanged; B: a mixed VAT / VAT-exempt kit at its own
 * price; D: ₱20 off the whole kit, the list's price, not the ₱97.40 the register charges today), the errors, can make,
 * and properties over a few thousand random kits: the lines foot to the kit, no line goes below 0, no per-unit share
 * above its price, the kit never charges more than its rule asks and at most a few centavos less, and n kits cost n x
 * one kit.
 */
final class KitPriceTest extends TestCase
{
    private static function shop(): Shop
    {
        return new Shop(['currency_decimals' => '2', 'tax_decimals' => '2']);
    }

    /** @param list<array{0: int, 1: string, 2: string}> $items id, quantity per kit, price */
    private static function items(array $items): array
    {
        return array_map(static fn (array $i): array => ['item_id' => $i[0], 'quantity' => Num::of($i[1]), 'price' => Num::of($i[2])], $items);
    }

    /** @return list<string> each line's amount, 2 decimals */
    private static function amounts(array $kit): array
    {
        return array_map(static fn (array $l): string => $l['amount']->round(2)->text(2), $kit['lines']);
    }

    public function test_a_a_percent_kit_rings_as_today(): void
    {
        $items = self::items([[1, '1', '110.00'], [2, '1', '65.00'], [3, '1', '75.00'], [4, '1', '85.00'], [5, '1', '48.00']]);
        $kit = Kit::price(self::shop(), ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::of('5')], $items);
        $this->assertNull($kit['error']);
        $this->assertSame(['5.50', '3.25', '3.75', '4.25', '2.40'], array_map(static fn (array $l): string => $l['discount_amount']->text(2), $kit['lines']));
        $this->assertSame('363.85', $kit['amount']->text(2));
        $this->assertSame('383.00', $kit['list']->text(2));
        // each line exactly what the register's own line arithmetic gives a 5% line today
        foreach ($kit['lines'] as $line) {
            $this->assertSame(Line::PERCENT, $line['discount_type']);
            $this->assertSame(Cart::item_discount(self::shop(), $line['quantity'], $line['price'], Num::of('5'), Line::PERCENT)->text(2), $line['discount_amount']->text(2));
        }
    }

    public function test_b_a_mixed_kit_at_its_own_price_shares_its_discount_per_unit(): void
    {
        $items = self::items([[10, '30', '5.00'], [4, '1', '85.00'], [5, '1', '48.00']]);
        $kit = Kit::price(self::shop(), ['pricing' => Kit::OWN, 'own_price' => Num::of('270.00')], $items);
        $this->assertNull($kit['error']);
        $this->assertSame(['0.22', '4.20', '2.20'], array_map(static fn (array $l): string => $l['discount']->text(2), $kit['lines']), 'Metformin 0.22 a unit; Alcohol takes the 0.30 left');
        $this->assertSame(['143.40', '80.80', '45.80'], self::amounts($kit));
        $this->assertSame('270.00', $kit['amount']->text(2));
        $this->assertSame('0.00', $kit['under']->text(2));
        $this->assertSame(Line::FIXED, $kit['lines'][0]['discount_type']);
    }

    public function test_d_an_amount_off_comes_off_the_whole_kit_once(): void
    {
        $items = self::items([[21, '10', '6.50'], [22, '10', '7.99'], [23, '10', '15.25']]);
        $kit = Kit::price(self::shop(), ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.00')], $items);
        $this->assertSame(['60.70', '74.50', '142.20'], self::amounts($kit));
        $this->assertSame('277.40', $kit['amount']->text(2), 'the list and label price, not ₱97.40');
        $this->assertSame(['0.43', '0.54', '1.03'], array_map(static fn (array $l): string => $l['discount']->text(2), $kit['lines']));
        // three kits: three times one kit
        $three = Kit::price(self::shop(), ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.00')], $items, 3);
        $this->assertSame('832.20', $three['amount']->text(2));
        $this->assertSame(['30', '30', '30'], array_map(static fn (array $l): string => $l['quantity']->text(0), $three['lines']));
    }

    public function test_centavos_no_line_can_take_whole_are_charged_less_never_more(): void
    {
        // 10 of each: ₱1.05 off cannot be placed one centavo a unit; the kit charges 5 centavos less, not 5 more
        $kit = Kit::price(self::shop(), ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('1.05')], self::items([[1, '10', '10.00'], [2, '10', '10.00']]));
        $this->assertSame('198.95', $kit['target']->text(2));
        $this->assertSame('198.90', $kit['amount']->text(2));
        $this->assertSame('0.05', $kit['under']->text(2));
    }

    public function test_what_it_refuses(): void
    {
        $items = self::items([[1, '1', '10.00'], [2, '2', '5.00']]);
        $shop = self::shop();
        $this->assertSame('rpos_kits_price_above_items', Kit::price($shop, ['pricing' => Kit::OWN, 'own_price' => Num::of('20.01')], $items)['error']);
        $this->assertSame('rpos_kits_price_needed', Kit::price($shop, ['pricing' => Kit::OWN, 'own_price' => Num::zero()], $items)['error']);
        $this->assertSame('rpos_kits_off_above_items', Kit::price($shop, ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.01')], $items)['error']);
        $this->assertSame('rpos_kits_percent_range', Kit::price($shop, ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::of('100.01')], $items)['error']);
        $this->assertSame('rpos_kits_no_items', Kit::price($shop, ['pricing' => Kit::ITEMS], [])['error']);
        $this->assertSame('rpos_kits_whole_kits', Kit::price($shop, ['pricing' => Kit::ITEMS], $items, 0)['error']);
        $this->assertSame('rpos_kits_rule_unknown', Kit::price($shop, ['pricing' => 'kit_only'], $items)['error']);
        // its own price equal to its items: no discount; nothing off: the items' prices
        $this->assertSame('20.00', Kit::price($shop, ['pricing' => Kit::OWN, 'own_price' => Num::of('20.00')], $items)['amount']->text(2));
        $this->assertSame('20.00', Kit::price($shop, ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_NONE], $items)['amount']->text(2));
    }

    public function test_can_make_is_the_lowest_stocked_item(): void
    {
        $items = [['item_id' => 1, 'quantity' => Num::of('2'), 'stocked' => true], ['item_id' => 2, 'quantity' => Num::of('1'), 'stocked' => true], ['item_id' => 3, 'quantity' => Num::of('1'), 'stocked' => false]];
        $this->assertSame([1 => 3, 2 => 0, 3 => 0], Kit::can_make($items, [
            1 => [1 => Num::of('7'), 2 => Num::of('12')],
            2 => [1 => Num::of('1'), 2 => Num::of('5')],
            3 => [1 => Num::of('-4'), 2 => Num::of('5')],
        ]));
        $this->assertSame([1 => null], Kit::can_make([['item_id' => 3, 'quantity' => Num::of('1'), 'stocked' => false]], [1 => []]), 'services only: no limit');
    }

    public function test_properties_over_random_kits(): void
    {
        mt_srand(256);
        $shop = self::shop();
        for ($case = 0; $case < 3000; $case++) {
            $items = [];
            $n = mt_rand(1, 6);
            for ($i = 0; $i < $n; $i++) {
                $items[] = ['item_id' => $i + 1, 'quantity' => Num::int(mt_rand(1, 4) === 1 ? mt_rand(2, 60) : mt_rand(1, 3)), 'price' => Num::scaled(mt_rand(0, 9) === 0 ? mt_rand(1, 99) : mt_rand(100, 250000), 2)];
            }
            $sum = Num::zero();
            foreach ($items as $item) {
                $sum = $sum->add(Num::bc_mul($item['quantity'], $item['price'], 4));
            }
            $kind = mt_rand(0, 2);
            $rule = match ($kind) {
                0 => ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::scaled(mt_rand(1, 5000), 2)],
                1 => ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::scaled(mt_rand(1, max(1, $sum->to_scaled(2))), 2)],
                default => ['pricing' => Kit::OWN, 'own_price' => Num::scaled(mt_rand(1, max(1, $sum->to_scaled(2))), 2)],
            };
            $one = Kit::price($shop, $rule, $items);
            $this->assertNull($one['error'], "case $case");
            $foot = Num::zero();
            foreach ($one['lines'] as $line) {
                $this->assertGreaterThanOrEqual(0, $line['amount']->sign(), "case $case: no line below 0");
                if ($line['discount_type'] === Line::FIXED) {
                    $this->assertFalse($line['discount']->gt($line['price']), "case $case: no share above its price");
                }
                $foot = $foot->add($line['amount']);
            }
            $this->assertSame($one['amount']->text(2), $foot->text(2), "case $case: the lines foot to the kit");
            $this->assertGreaterThanOrEqual(0, $one['under']->sign(), "case $case: never more than its rule asks");
            // less by at most a centavo a unit of one line (the fewest-unit line that can still take one; a line already
            // at its full price off can't)
            $most = max(array_map(static fn (array $i): int => (int) $i['quantity']->text(0), $items));
            $this->assertFalse($one['under']->gt(Num::scaled($most, 2)), "case $case: at most a centavo a unit of one line less");
            $kits = mt_rand(2, 5);
            $many = Kit::price($shop, $rule, $items, $kits);
            if ($kind === 0) {
                // a percent is the line's percent on all its units, as a percent kit rings today (rounded once per
                // line, so n kits may differ from n x one by under a centavo per line per kit)
                $diff = Num::bc_sub(Num::bc_mul($one['amount'], $kits, 2), $many['amount'], 2)->abs();
                $this->assertFalse($diff->gt(Num::scaled(count($items) * $kits, 2)), "case $case: percent, $kits kits");
            } else {
                // a shared discount is per unit, worked out once: n kits cost exactly n x one kit
                $this->assertSame(Num::bc_mul($one['amount'], $kits, 2)->text(2), $many['amount']->text(2), "case $case (kind $kind): $kits kits = $kits x one");
            }
        }
    }
}

#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/kit-vectors.php: Kits v2's price function (#256, core/Pos/Kit.php) as JSON vectors, for the apps' core port
 * (radiance-pos-apps core/src/kit.rs) to replay with 0 differences. The design's worked examples (A, B, D), the
 * "charged less" case, every refusal, can make, then random kits from a fixed seed (the same file every run).
 *
 *   php tools/kit-vectors.php [count] > kit-vectors.json      (count: random kits, default 2000)
 *
 * Every number is a decimal string as Num prints it; quantities per kit; discount_type 0 = percent, 1 = per unit.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';

use Radiance\Pos\Kit;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;

$count = isset($argv[1]) && ctype_digit($argv[1]) ? (int) $argv[1] : 2000;
$config = ['currency_decimals' => '2', 'tax_decimals' => '2'];
$shop = new Shop($config);
$text = static fn (Num $n): string => $n->text();
$items = static fn (array $rows): array => array_map(static fn (array $r): array => ['item_id' => $r[0], 'quantity' => Num::of($r[1]), 'price' => Num::of($r[2])], $rows);

$vector = static function (string $name, array $rule, array $kit_items, int $kits) use ($shop, $config, $text): array {
    $out = Kit::price($shop, $rule, $kit_items, $kits);

    return [
        'name' => $name,
        'shop' => $config,
        'rule' => array_map(static fn ($v) => $v instanceof Num ? $v->text() : $v, $rule),
        'items' => array_map(static fn (array $i): array => ['item_id' => $i['item_id'], 'quantity' => $text($i['quantity']), 'price' => $text($i['price'])], $kit_items),
        'kits' => $kits,
        'expect' => [
            'error' => $out['error'],
            'lines' => array_map(static fn (array $l): array => [
                'item_id' => $l['item_id'], 'quantity' => $text($l['quantity']), 'price' => $text($l['price']), 'discount' => $text($l['discount']),
                'discount_type' => $l['discount_type'], 'total' => $text($l['total']), 'discount_amount' => $text($l['discount_amount']), 'amount' => $text($l['amount']),
            ], $out['lines']),
            'list' => $text($out['list']), 'target' => $text($out['target']), 'amount' => $text($out['amount']), 'discount' => $text($out['discount']), 'under' => $text($out['under']),
        ],
    ];
};

$first_aid = $items([[1, '1', '110.00'], [2, '1', '65.00'], [3, '1', '75.00'], [4, '1', '85.00'], [5, '1', '48.00']]);
$small = $items([[1, '1', '10.00'], [2, '2', '5.00']]);
$price = [
    $vector('A: First Aid Kit, 5% off (as today)', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::of('5')], $first_aid, 1),
    $vector('A x3', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::of('5')], $first_aid, 3),
    $vector('B: mixed kit at its own price 270.00', ['pricing' => Kit::OWN, 'own_price' => Num::of('270.00')], $items([[10, '30', '5.00'], [4, '1', '85.00'], [5, '1', '48.00']]), 1),
    $vector('D: Flu care kit, 20.00 off the kit', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.00')], $items([[21, '10', '6.50'], [22, '10', '7.99'], [23, '10', '15.25']]), 1),
    $vector('D x3', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.00')], $items([[21, '10', '6.50'], [22, '10', '7.99'], [23, '10', '15.25']]), 3),
    $vector('charged 0.05 less: 1.05 off 10 + 10', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('1.05')], $items([[1, '10', '10.00'], [2, '10', '10.00']]), 1),
    $vector('a decimal quantity', ['pricing' => Kit::OWN, 'own_price' => Num::of('99.99')], $items([[1, '1.5', '40.00'], [2, '1', '45.00']]), 2),
    $vector('nothing off', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_NONE], $small, 1),
    $vector('own = items', ['pricing' => Kit::OWN, 'own_price' => Num::of('20.00')], $small, 1),
    $vector('refused: own above items', ['pricing' => Kit::OWN, 'own_price' => Num::of('20.01')], $small, 1),
    $vector('refused: own 0', ['pricing' => Kit::OWN, 'own_price' => Num::zero()], $small, 1),
    $vector('refused: off above items', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::of('20.01')], $small, 1),
    $vector('refused: percent above 100', ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::of('100.01')], $small, 1),
    $vector('refused: no items', ['pricing' => Kit::ITEMS], [], 1),
    $vector('refused: 0 kits', ['pricing' => Kit::ITEMS], $small, 0),
    $vector('refused: an unknown rule', ['pricing' => 'kit_only'], $small, 1),
];

mt_srand(256);
for ($case = 0; $case < $count; $case++) {
    $kit_items = [];
    $n = mt_rand(1, 6);
    for ($i = 0; $i < $n; $i++) {
        $kit_items[] = ['item_id' => $i + 1, 'quantity' => Num::int(mt_rand(1, 4) === 1 ? mt_rand(2, 60) : mt_rand(1, 3)), 'price' => Num::scaled(mt_rand(0, 9) === 0 ? mt_rand(1, 99) : mt_rand(100, 250000), 2)];
    }
    $sum = Num::zero();
    foreach ($kit_items as $item) {
        $sum = $sum->add(Num::bc_mul($item['quantity'], $item['price'], 4));
    }
    $rule = match (mt_rand(0, 2)) {
        0 => ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_PERCENT, 'off_value' => Num::scaled(mt_rand(1, 5000), 2)],
        1 => ['pricing' => Kit::ITEMS, 'off_kind' => Kit::OFF_AMOUNT, 'off_value' => Num::scaled(mt_rand(1, max(1, $sum->to_scaled(2))), 2)],
        default => ['pricing' => Kit::OWN, 'own_price' => Num::scaled(mt_rand(1, max(1, $sum->to_scaled(2))), 2)],
    };
    $price[] = $vector('random ' . $case, $rule, $kit_items, mt_rand(1, 5));
}

$stocked = [['item_id' => 1, 'quantity' => Num::of('2'), 'stocked' => true], ['item_id' => 2, 'quantity' => Num::of('1'), 'stocked' => true], ['item_id' => 3, 'quantity' => Num::of('1'), 'stocked' => false]];
$stock = [1 => [1 => Num::of('7'), 2 => Num::of('12')], 2 => [1 => Num::of('1'), 2 => Num::of('5')], 3 => [1 => Num::of('-4'), 2 => Num::of('5')]];
$can_make = [[
    'items' => array_map(static fn (array $i): array => ['item_id' => $i['item_id'], 'quantity' => $text($i['quantity']), 'stocked' => $i['stocked']], $stocked),
    'stock' => array_map(static fn (array $l): array => array_map($text, $l), $stock),
    'expect' => Kit::can_make($stocked, $stock),
]];

echo json_encode(['generated_by' => 'radiance-pos tools/kit-vectors.php', 'price' => $price, 'can_make' => $can_make], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";

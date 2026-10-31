<?php
/*
 * Golden master: writes the generated scenario families into tests/golden/scenarios/.
 *
 *   php tests/golden/harness/generate.php        (PHP 7.4 or later)
 *
 * Deterministic (its own xorshift generator, fixed seeds): running it again gives the same files. It replaces only
 * the files of the families it generates; the hand-written edge-*.json scenarios are never touched.
 * Scenario format: tests/golden/README.md.
 */

final class GmRng
{
    private $s;

    public function __construct($seed)
    {
        $this->s = ($seed & 0xffffffff) ?: 1;
    }

    public function next()
    {
        $x = $this->s;
        $x ^= ($x << 13) & 0xffffffff;
        $x ^= ($x >> 17);
        $x ^= ($x << 5) & 0xffffffff;
        $this->s = $x & 0xffffffff;
        return $this->s;
    }

    public function int($min, $max)
    {
        return $min + ($this->next() % ($max - $min + 1));
    }

    public function pick(array $list)
    {
        return $list[$this->int(0, count($list) - 1)];
    }

    public function chance($percent)
    {
        return $this->int(1, 100) <= $percent;
    }
}

const GM_PRICES = array('0.01', '0.05', '0.10', '0.25', '0.50', '0.99', '1.00', '1.05', '2.35', '4.75', '5.00', '7.77',
    '9.99', '10.00', '12.34', '12.50', '15.75', '19.99', '25.00', '33.33', '45.45', '49.99', '66.67', '75.50', '88.88',
    '99.95', '99.99', '100.00', '112.00', '123.45', '149.50', '199.99', '250.00', '333.33', '499.99', '560.00',
    '999.99', '1000.00', '1234.56', '2499.50', '9999.99', '12345.67');

$GLOBALS['gm_out'] = array();

function gm_add($family, $slug, $title, array $body)
{
    static $counters = array();
    $counters[$family] = isset($counters[$family]) ? $counters[$family] + 1 : 1;
    $id = sprintf('%s-%04d-%s', $family, $counters[$family], $slug);
    $GLOBALS['gm_out'][$id] = array('family' => $family, 'title' => $title) + $body;
}

function gm_letters($n)
{
    return array_slice(array('A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'), 0, $n);
}

/** Items A, B, ... with the given prices (and per-item extras). */
function gm_items(array $prices, array $extra = array())
{
    $items = array();
    foreach (array_values($prices) as $i => $price) {
        $key = gm_letters($i + 1)[$i];
        $item = array('key' => $key, 'unit_price' => $price, 'cost_price' => '1.00');
        if (isset($extra[$i])) {
            $item = array_merge($item, $extra[$i]);
        } elseif (isset($extra['*'])) {
            $item = array_merge($item, $extra['*']);
        }
        $items[] = $item;
    }
    return $items;
}

/** Steps adding every item once, then editing the quantities (> 1) and discounts as given. */
function gm_cart_steps(array $items, array $qty = array(), array $disc = array())
{
    $steps = array();
    foreach ($items as $item) {
        $steps[] = array('op' => 'add', 'item' => $item['key']);
    }
    foreach ($items as $i => $item) {
        $edit = array();
        if (isset($qty[$i]) && (string) $qty[$i] !== '1') {
            $edit['quantity'] = (string) $qty[$i];
        }
        if (isset($disc[$i]) && $disc[$i] !== null) {
            $edit['discount'] = $disc[$i][0];
            $edit['discount_type'] = $disc[$i][1];
        }
        if ($edit) {
            $steps[] = array('op' => 'edit', 'line' => $i + 1) + $edit;
        }
    }
    return $steps;
}

function gm_pay(array $payments)
{
    $steps = array();
    foreach ($payments as $p) {
        $steps[] = array('op' => 'pay', 'type' => $p[0], 'amount' => $p[1]);
    }
    $steps[] = array('op' => 'complete');
    return $steps;
}

/** A random cart: 1..$max lines, quantities, optional discounts. */
function gm_random_cart(GmRng $r, $max_lines, $discounts = false, array $price_pool = GM_PRICES)
{
    $n = $r->int(1, $max_lines);
    $prices = array();
    $qty = array();
    $disc = array();
    for ($i = 0; $i < $n; $i++) {
        $prices[] = $r->pick($price_pool);
        $qty[] = $r->chance(60) ? 1 : $r->int(2, 6);
        $disc[] = ($discounts && $r->chance(35)) ? ($r->chance(60) ? array($r->pick(array('5', '10', '12.5', '15', '20', '33.33')), 0) : array($r->pick(array('0.50', '1', '2.25', '5', '10')), 1)) : null;
    }
    return array($prices, $qty, $disc);
}

function gm_random_payment(GmRng $r)
{
    $k = $r->int(1, 100);
    if ($k <= 35) {
        return array(array('Cash', '@total'));
    } elseif ($k <= 60) {
        return array(array('Cash', '@roundup:100'));
    } elseif ($k <= 70) {
        return array(array('Cash', '@roundup:1000'));
    } elseif ($k <= 85) {
        return array(array('GCash', '@total'));
    }
    return array(array('GCash', '@half'), array('Cash', '@roundup:50'));
}

function gm_describe(array $prices, array $qty, array $disc, array $payments)
{
    $parts = array();
    foreach ($prices as $i => $p) {
        $s = $p . (isset($qty[$i]) && $qty[$i] != 1 ? ' x' . $qty[$i] : '');
        if (!empty($disc[$i])) {
            $s .= ' less ' . $disc[$i][0] . ($disc[$i][1] ? ' each' : '%');
        }
        $parts[] = $s;
    }
    $pay = array();
    foreach ($payments as $p) {
        $pay[] = $p[0] . ' ' . ltrim($p[1], '@');
    }
    return implode(', ', $parts) . '; paid ' . implode(' + ', $pay);
}

/** Destination tax tables: jurisdictions [id, name, group, type, sequence, cascade], rates [code, category, jurisdiction, rate, rounding]. */
function gm_dest(array $jurisdictions, array $rates, array $categories = array(array(1, 'VAT', 10)), array $codes = array(array(1, 'DEFAULT', '', '')))
{
    $t = array('codes' => array(), 'categories' => array(), 'jurisdictions' => array(), 'rates' => array());
    foreach ($codes as $c) {
        $t['codes'][] = array('id' => $c[0], 'code' => $c[1], 'name' => strtolower($c[1]), 'city' => $c[2], 'state' => $c[3]);
    }
    foreach ($categories as $c) {
        $t['categories'][] = array('id' => $c[0], 'name' => $c[1], 'sequence' => $c[2]);
    }
    foreach ($jurisdictions as $j) {
        $t['jurisdictions'][] = array('id' => $j[0], 'name' => $j[1], 'group' => $j[2], 'type' => $j[3], 'sequence' => $j[4], 'cascade' => $j[5]);
    }
    foreach ($rates as $i => $x) {
        $t['rates'][] = array('id' => $i + 1, 'code' => $x[0], 'category' => $x[1], 'jurisdiction' => $x[2], 'rate' => $x[3], 'rounding' => $x[4]);
    }
    return $t;
}

const GM_BASE_INCL = array('use_destination_based_tax' => '0', 'tax_included' => '1');
const GM_BASE_EXCL = array('use_destination_based_tax' => '0', 'tax_included' => '0');
const GM_ROUNDING = array(1 => 'half_up', 2 => 'half_down', 3 => 'half_even', 4 => 'half_odd', 5 => 'round_up', 6 => 'round_down', 7 => 'half_five');

/* ---------------------------------------------------------------- ph_vat: the shops' own setup */
function family_ph_vat()
{
    $r = new GmRng(1201);
    for ($i = 1; $i <= 40; $i++) {
        list($prices, $qty, $disc) = gm_random_cart($r, 4, $i > 20);
        $payments = gm_random_payment($r);
        $items = gm_items($prices);
        $steps = gm_cart_steps($items, $qty, $disc);
        if ($r->chance(20)) {
            // the same item scanned again: the register adds to its line (Sale_lib::add_item, bcadd)
            $steps[] = array('op' => 'add', 'item' => 'A');
        }
        gm_add('ph_vat', 'cart', '12% VAT jurisdiction (included), the shops\' setup: ' . gm_describe($prices, $qty, $disc, $payments), array(
            'items' => $items,
            'steps' => array_merge($steps, gm_pay($payments)),
        ));
    }
}

/* ---------------------------------------------------------------- base_incl / base_excl: item taxes (no destination tax) */
function family_base_taxes($family, $config, $tax_sets, $seed)
{
    $r = new GmRng($seed);
    $decimals = array('2', '2', '2', '2', '3', '4', '0', '1');
    for ($i = 1; $i <= 25; $i++) {
        list($prices, $qty, $disc) = gm_random_cart($r, 4, $i % 3 === 0);
        $extra = array();
        $names = array();
        foreach ($prices as $k => $p) {
            $set = $r->pick($tax_sets);
            $taxes = array();
            foreach ($set as $t) {
                $taxes[] = array('name' => $t[0], 'percent' => $t[1]);
            }
            $extra[$k] = array('taxes' => $taxes);
            $names[] = $set ? implode('+', array_map(function ($t) { return $t[0] . ' ' . $t[1] . '%'; }, $set)) : 'untaxed';
        }
        $tax_decimals = $r->pick($decimals);
        $payments = gm_random_payment($r);
        $items = gm_items($prices, $extra);
        gm_add($family, 'cart', ($config['tax_included'] === '1' ? 'Item taxes included in the price' : 'Item taxes added to the price') . " (tax decimals $tax_decimals; " . implode(', ', array_unique($names)) . '): ' . gm_describe($prices, $qty, $disc, $payments), array(
            'config' => $config + array('tax_decimals' => $tax_decimals),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, $qty, $disc), gm_pay($payments)),
        ));
    }
}

/* ---------------------------------------------------------------- dest_multi: destination tax with several taxes */
function family_dest_multi()
{
    $r = new GmRng(4401);
    $setups = array(
        'excluded' => array('12% VAT added to the price (jurisdiction type 1)', gm_dest(array(array(1, 'Philippines', 'VAT', 1, 10, 1)), array(array(1, 1, 1, '12.0000', 1)))),
        'cascade' => array('State 6% then City 1.5% on the price plus the state tax (cascade 1, 2; both added)', gm_dest(array(array(1, 'State', 'STATE', 1, 10, 1), array(2, 'City', 'CITY', 1, 20, 2)), array(array(1, 1, 1, '6.0000', 1), array(1, 1, 2, '1.5000', 1)))),
        'mixed' => array('12% VAT included plus a 5% excise added (cascade 1, 2)', gm_dest(array(array(1, 'Philippines', 'VAT', 0, 10, 1), array(2, 'Excise', 'EXCISE', 1, 20, 2)), array(array(1, 1, 1, '12.0000', 1), array(1, 1, 2, '5.0000', 1)))),
        'categories' => array('Tax categories: VAT 12% (category 1), zero-rated 0% (category 2), exempt (category 3, no rate); an item without a category takes the default', gm_dest(array(array(1, 'Philippines', 'VAT', 0, 10, 1)), array(array(1, 1, 1, '12.0000', 1), array(1, 2, 1, '0.0000', 1)), array(array(1, 'VAT', 10), array(2, 'ZERO', 10), array(3, 'EXEMPT', 10)))),
        'two_included' => array('Two taxes inside the price: VAT 12% and a 2.5% local tax, both type 0', gm_dest(array(array(1, 'Philippines', 'VAT', 0, 10, 1), array(2, 'Local', 'LOCAL', 0, 20, 1)), array(array(1, 1, 1, '12.0000', 1), array(1, 1, 2, '2.5000', 1)))),
    );
    foreach ($setups as $slug => $setup) {
        for ($i = 1; $i <= 4; $i++) {
            list($prices, $qty, $disc) = gm_random_cart($r, 4, $i >= 3);
            $extra = array();
            if ($slug === 'categories') {
                foreach ($prices as $k => $p) {
                    $extra[$k] = array('tax_category_id' => $r->pick(array(1, 2, 3, null)));
                }
            }
            $payments = gm_random_payment($r);
            $items = gm_items($prices, $extra);
            gm_add('dest_multi', $slug, $setup[0] . ': ' . gm_describe($prices, $qty, $disc, $payments), array(
                'tax_setup' => $setup[1],
                'items' => $items,
                'steps' => array_merge(gm_cart_steps($items, $qty, $disc), gm_pay($payments)),
            ));
        }
    }
    // a customer's own tax code: used outside "sale" mode only (Tax_lib::get_applicable_tax_code)
    $codes = gm_dest(
        array(array(1, 'Philippines', 'VAT', 0, 10, 1)),
        array(array(1, 1, 1, '12.0000', 1), array(2, 1, 1, '0.0000', 1), array(3, 1, 1, '5.0000', 1)),
        array(array(1, 'VAT', 10)),
        array(array(1, 'DEFAULT', '', ''), array(2, 'EXPORT', '', ''), array(3, 'MAKATI', 'Makati', 'NCR'))
    );
    $cases = array(
        array('sale', 'EXPORT customer (0%) in sale mode: the shop default code applies', array('sales_tax_code_id' => 2)),
        array('return', 'EXPORT customer (0%) returning: the customer code applies', array('sales_tax_code_id' => 2)),
        array('sale_quote', 'EXPORT customer (0%) on a quote: the customer code applies', array('sales_tax_code_id' => 2)),
        array('return', 'customer in Makati, NCR (no own code): the code found by city and state (5%) applies', array('city' => 'Makati', 'state' => 'NCR')),
        array('return', 'customer in Cebu (no own code, no code for the place): the shop default applies', array('city' => 'Cebu', 'state' => 'Visayas')),
    );
    foreach ($cases as $c) {
        $items = gm_items(array('112.00', '45.45'));
        $steps = array();
        if ($c[0] !== 'sale') {
            $steps[] = array('op' => 'mode', 'mode' => $c[0]);
        }
        $steps[] = array('op' => 'customer', 'customer' => 'C');
        // a return adds each item at -1; the second line is returned twice
        $steps = array_merge($steps, gm_cart_steps($items, $c[0] === 'return' ? array(1, '-2') : array(1, 2)));
        if ($c[0] === 'sale_quote') {
            $steps[] = array('op' => 'complete');
        } else {
            $steps = array_merge($steps, gm_pay(array(array('Cash', '@total'))));
        }
        gm_add('dest_multi', 'tax_code', 'Destination tax by customer tax code: ' . $c[1], array(
            'config' => $c[0] === 'sale_quote' ? array('invoice_enable' => '1') : array(),
            'tax_setup' => $codes,
            'items' => $items,
            'customers' => array(array('key' => 'C') + $c[2]),
            'steps' => $steps,
        ));
    }
}

/* ---------------------------------------------------------------- tax_rounding: every Rounding_mode on the tax */
function family_tax_rounding()
{
    // excluded tax: per-line amounts hit x.xx5 (10% of 10.25 = 1.025, of 0.15 = 0.015 ...)
    $carts = array(
        'one' => array(array('10.25'), array(1)),
        'three' => array(array('10.25', '0.15', '3.35'), array(1, 3, 1)),
    );
    foreach (GM_ROUNDING as $code => $name) {
        foreach (array(1 => 'added', 0 => 'included') as $type => $type_name) {
            foreach ($carts as $slug => $cart) {
                $setup = gm_dest(array(array(1, 'Tax', 'TAX', $type, 10, 1)), array(array(1, 1, 1, '10.0000', $code)));
                $items = gm_items($cart[0]);
                gm_add('tax_rounding', "$name-$type_name-$slug", "Tax rounding code $code ($name), 10% tax $type_name, tax decimals 2: " . gm_describe($cart[0], $cart[1], array(), array(array('Cash', '@total'))), array(
                    'tax_setup' => $setup,
                    'items' => $items,
                    'steps' => array_merge(gm_cart_steps($items, $cart[1]), gm_pay(array(array('Cash', '@total')))),
                ));
            }
        }
    }
    foreach (array(array('0', 1), array('1', 5), array('3', 6), array('4', 3)) as $v) {
        $setup = gm_dest(array(array(1, 'Tax', 'TAX', 1, 10, 1)), array(array(1, 1, 1, '7.2500', $v[1])));
        $items = gm_items(array('19.99', '0.37', '1234.56'));
        gm_add('tax_rounding', 'decimals-' . $v[0], 'Tax decimals ' . $v[0] . ', 7.25% tax added, rounding code ' . $v[1] . ' (' . GM_ROUNDING[$v[1]] . ')', array(
            'config' => array('tax_decimals' => $v[0]),
            'tax_setup' => $setup,
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, array(1, 7, 1)), gm_pay(array(array('Cash', '@roundup:100')))),
        ));
    }
    // round up / down are done in floating point (ceil(100 * amount)): an exact 0.07 or 0.29 is not left alone
    foreach (array(array(5, '0.70', 'an exact 0.07'), array(6, '2.90', 'an exact 0.29'), array(5, '5.60', 'an exact 0.56')) as $v) {
        $setup = gm_dest(array(array(1, 'Tax', 'TAX', 1, 10, 1)), array(array(1, 1, 1, '10.0000', $v[0])));
        $items = gm_items(array($v[1]));
        gm_add('tax_rounding', GM_ROUNDING[$v[0]] . '-exact', 'Tax rounding code ' . $v[0] . ' (' . GM_ROUNDING[$v[0]] . '), 10% tax added on ' . $v[1] . ': ' . $v[2] . ' of tax', array(
            'tax_setup' => $setup,
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
        ));
    }
}

/* ---------------------------------------------------------------- cash_rounding: every cash_rounding_code */
function family_cash_rounding()
{
    $base_incl = array('config' => GM_BASE_INCL, 'tax' => array(array('name' => 'VAT', 'percent' => '12')));
    $prices = array('112.45', '112.47', '112.53', '112.55', '99.99', '0.03', '112.25');
    $n = 0;
    foreach (GM_ROUNDING as $code => $name) {
        foreach (array('0', '1') as $cash_decimals) {
            $price = $prices[$n++ % count($prices)];
            $items = gm_items(array($price), array('*' => array('taxes' => $base_incl['tax'])));
            gm_add('cash_rounding', "$name-cash$cash_decimals", "Cash rounding code $code ($name), cash decimals $cash_decimals (currency 2), item VAT 12% included: one item at $price paid in cash, exactly", array(
                'config' => $base_incl['config'] + array('cash_rounding_code' => (string) $code, 'cash_decimals' => $cash_decimals),
                'items' => $items,
                'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
            ));
        }
    }
    foreach (array(1, 5, 6) as $code) {
        $items = gm_items(array('1234.56', '7.77'), array('*' => array('taxes' => $base_incl['tax'])));
        gm_add('cash_rounding', GM_ROUNDING[$code] . '-cash-minus1', 'Cash rounding code ' . $code . ' (' . GM_ROUNDING[$code] . '), cash decimals -1 (to tens): 1234.56 + 7.77 x3, paid 1,300 cash', array(
            'config' => $base_incl['config'] + array('cash_rounding_code' => (string) $code, 'cash_decimals' => '-1'),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, array(1, 3)), gm_pay(array(array('Cash', '1300')))),
        ));
    }
    foreach (array('112.47', '112.43', '0.02') as $price) {
        $items = gm_items(array($price), array('*' => array('taxes' => $base_incl['tax'])));
        gm_add('cash_rounding', 'half_five-cash2', "Cash rounding code 7 (half_five) with cash decimals 2 = currency decimals: rounds to 0.05; one item at $price paid in cash, rounded up to 10", array(
            'config' => $base_incl['config'] + array('cash_rounding_code' => '7', 'cash_decimals' => '2'),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '@roundup:10')))),
        ));
    }
    // the shops' tax setup (VAT jurisdiction included, tax_included off) with cash rounding switched on
    foreach (array(array(1, '0'), array(5, '0'), array(7, '2'), array(2, '1')) as $v) {
        $items = gm_items(array('112.45', '19.99'));
        gm_add('cash_rounding', GM_ROUNDING[$v[0]] . '-ph-vat', 'Cash rounding code ' . $v[0] . ' (' . GM_ROUNDING[$v[0]] . '), cash decimals ' . $v[1] . ', on the shops\' VAT jurisdiction setup: 112.45 + 19.99, paid in cash, exactly', array(
            'config' => array('cash_rounding_code' => (string) $v[0], 'cash_decimals' => $v[1]),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
        ));
    }
    $items = gm_items(array('112.45'), array('*' => array('taxes' => $base_incl['tax'])));
    foreach (array(1, 7) as $code) {
        gm_add('cash_rounding', GM_ROUNDING[$code] . '-mixed', 'Cash rounding code ' . $code . ', cash decimals 0: 112.45 paid 50 GCash then cash for the rest (a non-cash payment ends cash mode)', array(
            'config' => $base_incl['config'] + array('cash_rounding_code' => (string) $code, 'cash_decimals' => '0'),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('GCash', '50'), array('Cash', '@remaining')))),
        ));
        gm_add('cash_rounding', GM_ROUNDING[$code] . '-cash-then-gcash', 'Cash rounding code ' . $code . ', cash decimals 0: 112.45 paid 100 cash then GCash for the rest', array(
            'config' => $base_incl['config'] + array('cash_rounding_code' => (string) $code, 'cash_decimals' => '0'),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '100'), array('GCash', '@remaining')))),
        ));
    }
    gm_add('cash_rounding', 'half_up-two-cash', 'Cash rounding code 1, cash decimals 0: 112.45 paid in two cash payments (100, then the rest)', array(
        'config' => $base_incl['config'] + array('cash_rounding_code' => '1', 'cash_decimals' => '0'),
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '100'), array('Cash', '@remaining')))),
    ));
    gm_add('cash_rounding', 'half_up-return', 'Cash rounding code 1, cash decimals 0: returning an item at 112.45 (refund in cash)', array(
        'config' => $base_incl['config'] + array('cash_rounding_code' => '1', 'cash_decimals' => '0'),
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
    ));
    // round up / down are done in floating point; with cash decimals 1 a total already on the step stays put
    foreach (array(array(5, '11.10'), array(6, '2.90')) as $v) {
        $items = gm_items(array($v[1]), array('*' => array('taxes' => $base_incl['tax'])));
        gm_add('cash_rounding', GM_ROUNDING[$v[0]] . '-exact', 'Cash rounding code ' . $v[0] . ' (' . GM_ROUNDING[$v[0]] . '), cash decimals 1: a total of ' . $v[1] . ', already a multiple of 0.10, paid in cash exactly', array(
            'config' => $base_incl['config'] + array('cash_rounding_code' => (string) $v[0], 'cash_decimals' => '1'),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
        ));
    }
}

/* ---------------------------------------------------------------- decimals: currency / tax / quantity decimals */
function family_decimals()
{
    $r = new GmRng(7101);
    foreach (array('0', '1', '2') as $cur) {
        foreach (array('0', '1', '2', '3', '4') as $tax) {
            list($prices, $qty) = gm_random_cart($r, 3);
            $items = gm_items($prices, array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))));
            gm_add('decimals', "cur$cur-tax$tax", "Currency decimals $cur, tax decimals $tax (bcscale " . max(2, $cur + $tax) . "), item VAT 12% included: " . gm_describe($prices, $qty, array(), array(array('Cash', '@roundup:100'))), array(
                'config' => GM_BASE_INCL + array('currency_decimals' => $cur, 'tax_decimals' => $tax, 'cash_decimals' => $cur),
                'items' => $items,
                'steps' => array_merge(gm_cart_steps($items, $qty), gm_pay(array(array('Cash', '@roundup:100')))),
            ));
        }
    }
    $fractions = array(array('0.5', '1.25'), array('0.333', '2.5'), array('1.125', '0.001'), array('2.75', '0.6667'), array('10.5', '0.25'));
    foreach (array('0', '1', '2', '3') as $qd) {
        foreach (array_slice($fractions, 0, $qd === '3' ? 3 : 2) as $j => $q) {
            $items = gm_items(array('99.95', '12.34'));
            gm_add('decimals', "qty$qd", "Quantity decimals $qd, the shops' VAT setup: quantities " . implode(' and ', $q) . ' typed in', array(
                'config' => array('quantity_decimals' => $qd),
                'items' => $items,
                'steps' => array_merge(gm_cart_steps($items, $q), gm_pay(array(array('Cash', '@roundup:100')))),
            ));
        }
    }
}

/* ---------------------------------------------------------------- discounts */
function family_discounts()
{
    $cases = array(
        array('Percent 5% on 99.95', array('99.95'), array(1), array(array('5', 0))),
        array('Percent 10% on 112.00 x3', array('112.00'), array(3), array(array('10', 0))),
        array('Percent 12.5% on 0.99 x7', array('0.99'), array(7), array(array('12.5', 0))),
        array('Percent 33.33% on 100.00', array('100.00'), array(1), array(array('33.33', 0))),
        array('Percent 50% on 0.05 (the discount rounds to the centavo)', array('0.05'), array(1), array(array('50', 0))),
        array('Percent 99.99% on 1234.56', array('1234.56'), array(1), array(array('99.99', 0))),
        array('Percent 100% on 250.00', array('250.00'), array(1), array(array('100', 0))),
        array('Percent 15% on two lines, 20% on a third', array('45.45', '19.99', '333.33'), array(2, 1, 3), array(array('15', 0), array('15', 0), array('20', 0))),
        array('Fixed 0.01 per unit on 9.99 x3', array('9.99'), array(3), array(array('0.01', 1))),
        array('Fixed 5.55 per unit on 12.34 x2', array('12.34'), array(2), array(array('5.55', 1))),
        array('Fixed discount equal to the price (line total 0)', array('75.50'), array(1), array(array('75.50', 1))),
        array('Fixed discount above the price (line total below 0)', array('10.00'), array(2), array(array('15', 1))),
        array('Fixed 100 on 1000.00 and 10% on 560.00', array('1000.00', '560.00'), array(1, 1), array(array('100', 1), array('10', 0))),
        array('Fixed 1,000.00 typed with a thousands separator on 2499.50', array('2499.50'), array(1), array(array('1,000.00', 1))),
        array('Percent 10.555 (more decimals than shown)', array('88.88'), array(1), array(array('10.555', 0))),
    );
    foreach ($cases as $c) {
        $items = gm_items($c[1]);
        gm_add('discounts', 'line', 'Line discount: ' . $c[0] . ', the shops\' VAT setup, paid cash exactly', array(
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, $c[2], $c[3]), gm_pay(array(array('Cash', '@total')))),
        ));
    }
    // the default discount (config) is given to every item as it is added
    foreach (array(array('10', '0'), array('5', '1'), array('2.5', '0')) as $d) {
        $items = gm_items(array('112.00', '0.99', '45.45'));
        gm_add('discounts', 'default', 'Default sales discount ' . $d[0] . ($d[1] === '1' ? ' fixed' : '%') . ' from the settings, three items, one at quantity 4', array(
            'config' => array('default_sales_discount' => $d[0], 'default_sales_discount_type' => $d[1]),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, array(1, 4, 1)), gm_pay(array(array('Cash', '@roundup:100')))),
        ));
    }
    // a customer's own discount
    foreach (array(array('7.5', 0, 'before'), array('20', 1, 'before'), array('10', 0, 'after'), array('3', 1, 'after')) as $d) {
        $items = gm_items(array('99.99', '45.00'));
        $steps = array();
        if ($d[2] === 'before') {
            $steps[] = array('op' => 'customer', 'customer' => 'C');
            $steps = array_merge($steps, gm_cart_steps($items, array(2, 1)));
        } else {
            $steps = array_merge($steps, gm_cart_steps($items, array(2, 1), array(array('5', 0), null)));
            $steps[] = array('op' => 'customer', 'customer' => 'C');
        }
        gm_add('discounts', 'customer', 'Customer discount ' . $d[0] . ($d[1] ? ' fixed' : '%') . ' (customer chosen ' . $d[2] . ' the items' . ($d[2] === 'after' ? '; the first line already has 5%' : '') . ')', array(
            'items' => $items,
            'customers' => array(array('key' => 'C', 'discount' => $d[0], 'discount_type' => $d[1])),
            'steps' => array_merge($steps, gm_pay(array(array('Cash', '@total')))),
        ));
    }
    // changing the discount type and the quantity after the discount
    $items = gm_items(array('49.99'));
    gm_add('discounts', 'toggle', 'Discount 10 as percent, then switched to fixed (10 per unit), then quantity 3', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(1), array(array('10', 0))), array(
            array('op' => 'edit', 'line' => 1, 'discount_type' => 1),
            array('op' => 'edit', 'line' => 1, 'quantity' => '3'),
        ), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('0.00', '25.00'));
    gm_add('discounts', 'zero-price', 'Discount on a zero-price line (the receipt drops it) and on a priced one', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(1, 1), array(array('10', 0), array('10', 0))), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('19.99'));
    gm_add('discounts', 'base-excl', 'Percent 15% discount with a 12% item tax added to the price (no destination tax)', array(
        'config' => GM_BASE_EXCL,
        'items' => gm_items(array('19.99'), array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12'))))),
        'steps' => array_merge(gm_cart_steps($items, array(3), array(array('15', 0))), gm_pay(array(array('Cash', '@total')))),
    ));
}

/* ---------------------------------------------------------------- quantity */
function family_quantity()
{
    $cases = array(
        array('Half a unit (0.5) with quantity decimals 0', array(), array('0.5')),
        array('Quantity 1.25 with quantity decimals 3', array('quantity_decimals' => '3'), array('1.25')),
        array('Quantity 0.001 with quantity decimals 3', array('quantity_decimals' => '3'), array('0.001')),
        array('Quantity 2.3333 with quantity decimals 3', array('quantity_decimals' => '3'), array('2.3333')),
        array('Quantity 1000', array(), array('1000')),
        array('Quantity 1,000 typed with a thousands separator', array(), array('1,000')),
        array('Quantity -2 in sale mode (a line that refunds)', array(), array('-2')),
        array('Quantity 0', array(), array('0')),
    );
    foreach ($cases as $c) {
        $items = gm_items(array('12.34'));
        gm_add('quantity', 'typed', $c[0] . ', the shops\' VAT setup', array(
            'config' => $c[1],
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, $c[2]), gm_pay(array(array('Cash', '@total')))),
        ));
    }
    // a fraction typed, then the line edited again for something else: the form re-posts the displayed quantity
    foreach (array(array('0', '1.5'), array('0', '2.5'), array('3', '1.2345')) as $c) {
        $items = gm_items(array('99.95'));
        gm_add('quantity', 'refreshed', 'Quantity ' . $c[1] . ' typed (quantity decimals ' . $c[0] . '), then the price edited on the same line', array(
            'config' => array('quantity_decimals' => $c[0]),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, array($c[1])), array(array('op' => 'edit', 'line' => 1, 'price' => '95.00')), gm_pay(array(array('Cash', '@total')))),
        ));
    }
    $items = gm_items(array('5.00', '7.25'));
    gm_add('quantity', 'scans', 'The same items scanned repeatedly (A five times, B twice): quantities add up on one line', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'add', 'item' => 'A', 'times' => 5), array('op' => 'add', 'item' => 'B', 'times' => 2)), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('1500.00'), array('*' => array('is_serialized' => 1)));
    gm_add('quantity', 'serialized', 'A serialized item scanned three times: one line per unit', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'add', 'item' => 'A', 'times' => 3)), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('50.00', '20.00'), array(1 => array('stock_type' => 1)));
    gm_add('quantity', 'no-stock', 'A stock item and a service item (no stock): item count and stock movements', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(2, 3)), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('1.00'), array('*' => array('item_type' => 2)));
    gm_add('quantity', 'amount-entry', 'An amount-entry item: the cashier types the line total (257.50) and the quantity is derived from it', array(
        'config' => array('quantity_decimals' => '2'),
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'add', 'item' => 'A'), array('op' => 'edit', 'line' => 1, 'discounted_total' => '257.50')), gm_pay(array(array('Cash', '@total')))),
    ));
}

/* ---------------------------------------------------------------- kits */
function family_kits()
{
    $price_options = array(0 => 'every item priced', 1 => 'only the kit item priced', 2 => 'the kit item and stock items priced');
    $print_options = array(0 => 'print all', 1 => 'print priced', 2 => 'print the kit only');
    foreach ($price_options as $po => $po_name) {
        foreach ($print_options as $pr => $pr_name) {
            foreach (array('fixed', 'percent') as $variant) {
                $with_kit_item = $variant === 'fixed';
                $items = gm_items(array('499.00', '120.00', '80.50', '15.00'), array(0 => array('item_type' => 1, 'stock_type' => 1), 3 => array('stock_type' => 1)));
                $kit = array('key' => 'K', 'price_option' => $po, 'print_option' => $pr,
                    'discount' => $with_kit_item ? '150' : '10', 'discount_type' => $with_kit_item ? 1 : 0,
                    'components' => array(array('item' => 'B', 'quantity' => '2'), array('item' => 'C', 'quantity' => '1'), array('item' => 'D', 'quantity' => '1')));
                if ($with_kit_item) {
                    $kit['item'] = 'A';
                }
                gm_add('kits', "price$po-print$pr-$variant", "Kit: $po_name, $pr_name; " . ($with_kit_item ? 'with its kit item (499.00), kit discount 150 fixed' : 'no kit item, kit discount 10%') . '; components 120.00 x2, 80.50, service 15.00', array(
                    'items' => $items,
                    'kits' => array($kit),
                    'steps' => array_merge(array(array('op' => 'add', 'kit' => 'K')), gm_pay(array(array('Cash', '@roundup:100')))),
                ));
            }
        }
    }
}

/* ---------------------------------------------------------------- returns */
function family_returns()
{
    $sale = function ($items, $qty, $disc, $payments) {
        return array_merge(gm_cart_steps($items, $qty, $disc), gm_pay($payments));
    };
    $items = gm_items(array('112.00'));
    gm_add('returns', 'single', 'Return mode, one item at 112.00, refunded in cash', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('45.45', '19.99', '1234.56'));
    gm_add('returns', 'multi', 'Return mode, three items (one x2), refunded in cash', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items, array('-2', '-1', '-1')), gm_pay(array(array('Cash', '@total')))),
    ));
    foreach (array(array('none', array(), array(array('Cash', '@total'))), array('10% and 5 fixed', array(array('10', 0), array('5', 1)), array(array('Cash', '@roundup:100'))), array('12.5%', array(array('12.5', 0), null), array(array('GCash', '@total')))) as $v) {
        $items = gm_items(array('99.95', '33.33'));
        gm_add('returns', 'receipt', 'A sale (discounts: ' . $v[0] . ') returned whole by its receipt number (POS 1), refunded in cash', array(
            'items' => $items,
            'steps' => array_merge($sale($items, array(2, 3), $v[1], $v[2]), array(array('op' => 'mode', 'mode' => 'return'), array('op' => 'add', 'receipt' => 'POS 1')), gm_pay(array(array('Cash', '@total')))),
        ));
    }
    $items = gm_items(array('250.00'));
    gm_add('returns', 'receipt-sc', 'A senior citizen sale (20%) returned by receipt: the customer and the discount come back', array(
        'items' => $items,
        'customers' => array(array('key' => 'C', 'discount' => '20', 'discount_type' => 0, 'discount_code' => 'SC')),
        'steps' => array_merge(array(array('op' => 'customer', 'customer' => 'C')), $sale($items, array(1), array(), array(array('Cash', '@total'))), array(array('op' => 'mode', 'mode' => 'return'), array('op' => 'add', 'receipt' => 'POS 1')), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('88.88'));
    gm_add('returns', 'gcash-refund', 'Return refunded by GCash', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items, array('-3')), gm_pay(array(array('GCash', '@total')))),
    ));
    $items = gm_items(array('150.00', '49.99'));
    gm_add('returns', 'exchange', 'An exchange in sale mode: one item sold, one returned (quantity -1) on the same sale', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(1, '-1')), gm_pay(array(array('Cash', '@roundup:100')))),
    ));
    $items = gm_items(array('150.00', '49.99'));
    gm_add('returns', 'net-refund', 'Sale mode with a returned line worth more than the sold one (net refund)', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array('-1', 1)), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('19.99'), array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))));
    gm_add('returns', 'base-excl', 'Return with a 12% item tax added to the price (no destination tax)', array(
        'config' => GM_BASE_EXCL,
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items, array('-2')), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('19.99'), array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))));
    gm_add('returns', 'base-incl', 'Return with a 12% item tax included in the price (no destination tax)', array(
        'config' => GM_BASE_INCL,
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items, array('-2')), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('500.00'), array('*' => array('deleted' => 1)));
    gm_add('returns', 'deleted-item', 'Return of an item that was deleted from the catalogue (the item is undeleted)', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return'), array('op' => 'add', 'item' => 'A')), gm_pay(array(array('Cash', '@total')))),
    ));
    $items = gm_items(array('112.00'));
    gm_add('returns', 'underpaid', 'Return where the refund paid out is short of the return total: Complete is offered only once covered', array(
        'items' => $items,
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '-100'), array('op' => 'complete'), array('op' => 'pay', 'type' => 'Cash', 'amount' => '-12'), array('op' => 'complete'))),
    ));
    $items = gm_items(array('60.00', '40.00'));
    gm_add('returns', 'partial-receipt', 'A two-item sale returned by receipt, then one line deleted from the return', array(
        'items' => $items,
        'steps' => array_merge($sale($items, array(1, 2), array(), array(array('Cash', '@total'))), array(array('op' => 'mode', 'mode' => 'return'), array('op' => 'add', 'receipt' => 'POS 1'), array('op' => 'delete_item', 'line' => 1)), gm_pay(array(array('Cash', '@total')))),
    ));
}

/* ---------------------------------------------------------------- payments */
function family_payments()
{
    $items = gm_items(array('112.00', '45.45'));
    $cases = array(
        array('exact-cash', 'Exact cash', array(array('Cash', '@total'))),
        array('cash-change', 'Cash 500 for 157.45: change', array(array('Cash', '500'))),
        array('cash-1000-sep', 'Cash typed as "1,000.00" (thousands separator)', array(array('Cash', '1,000.00'))),
        array('gcash-exact', 'GCash exactly', array(array('GCash', '@total'))),
        array('gcash-over', 'GCash more than the total (no cash payment to carry the change)', array(array('GCash', '200'))),
        array('gcash-cash', 'GCash 100 then cash 100 (change from the cash)', array(array('GCash', '100'), array('Cash', '100'))),
        array('cash-gcash', 'Cash 100 then GCash for the rest', array(array('Cash', '100'), array('GCash', '@remaining'))),
        array('two-cash', 'Two cash payments (100 and 100): added into one Cash payment', array(array('Cash', '100'), array('Cash', '100'))),
        array('three-way', 'GCash 50, cash 50, GCash for the rest', array(array('GCash', '50'), array('Cash', '50'), array('GCash', '@remaining'))),
        array('cash-decimals', 'Cash 157.449 (more decimals than the currency)', array(array('Cash', '157.449'))),
        array('debit-credit', 'Debit card 100 and credit card for the rest (payment options cash, debit, credit)', array(array('Debit Card', '100'), array('Credit Card', '@remaining')), array('payment_options_order' => 'cashdebitcredit')),
    );
    foreach ($cases as $c) {
        gm_add('payments', $c[0], 'Payments: ' . $c[1] . '; sale of 112.00 + 45.45 on the shops\' VAT setup', array(
            'config' => isset($c[3]) ? $c[3] : array(),
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items), gm_pay($c[2])),
        ));
    }
    gm_add('payments', 'delete-payment', 'Payments: cash 50 taken, deleted, then GCash exactly', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '50'), array('op' => 'delete_payment', 'type' => 'Cash')), gm_pay(array(array('GCash', '@total')))),
    ));
    gm_add('payments', 'underpaid', 'Payments: 100 of 157.45 paid; Complete is not offered, then the rest is paid', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '100'), array('op' => 'complete')), gm_pay(array(array('Cash', '@remaining')))),
    ));
    gm_add('payments', 'edit-after-pay', 'Payments: paid exactly, then a quantity changed (the payments are dropped), then paid again', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '@total'), array('op' => 'edit', 'line' => 2, 'quantity' => '2')), gm_pay(array(array('Cash', '@total')))),
    ));
    gm_add('payments', 'forced-underpaid', 'Payments: completing with 100 of 157.45 paid, posted directly (the register would not offer it)', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '100'), array('op' => 'complete', 'force' => true))),
    ));
    gm_add('payments', 'cash-zero-gcash-over', 'Payments: cash pressed with the field\'s default 0.00, then GCash 200 for 157.45 (the change comes out of the empty cash payment)', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items), gm_pay(array(array('Cash', '0.00'), array('GCash', '200')))),
    ));
}

/* ---------------------------------------------------------------- gift cards */
function family_giftcards()
{
    $cases = array(
        array('covers', 'card of 500.00 covers a sale of 300.00', '500.00', null, array('300.00'), array(), GM_BASE_INCL),
        array('partial', 'card of 250.00 on a sale of 300.00, rest in cash', '250.00', null, array('300.00'), array(array('Cash', '@roundup:100')), GM_BASE_INCL),
        array('exact', 'card of 300.00 on a sale of 300.00', '300.00', null, array('300.00'), array(), GM_BASE_INCL),
        array('ph-vat-covers', 'card of 500.00 covers 300.00 on the shops\' VAT setup (VAT jurisdiction included, tax_included off)', '500.00', null, array('300.00'), array(), array()),
        array('ph-vat-partial', 'card of 100.00 on 300.00 on the shops\' VAT setup, rest in cash', '100.00', null, array('300.00'), array(array('Cash', '@remaining')), array()),
        array('excluded-tax', 'card of 1000.00 on 300.00 + 12% item tax added', '1000.00', null, array('300.00'), array(), GM_BASE_EXCL),
        array('empty', 'card with 0.00 left: refused, paid in cash', '0.00', null, array('75.00'), array(array('Cash', '@total')), GM_BASE_INCL),
        array('other-customer', 'card belonging to another customer: refused, paid in cash', '500.00', 'D', array('75.00'), array(array('Cash', '@total')), GM_BASE_INCL),
        array('own-customer', 'card belonging to the customer of the sale', '500.00', 'C', array('75.00'), array(), GM_BASE_INCL),
        array('unknown', 'card number that does not exist: refused, paid in cash', null, null, array('75.00'), array(array('Cash', '@total')), GM_BASE_INCL),
        array('decimals', 'card of 33.33 on 99.99 (three items of 33.33), rest in GCash', '33.33', null, array('33.33', '33.33', '33.33'), array(array('GCash', '@remaining')), GM_BASE_INCL),
    );
    foreach ($cases as $c) {
        $tax = $c[6] ? array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))) : array();
        $items = gm_items($c[4], $tax);
        $body = array('config' => $c[6], 'items' => $items, 'giftcards' => array());
        $customers = array();
        $steps = array();
        if ($c[3] !== null) {
            $customers[] = array('key' => 'C');
            $customers[] = array('key' => 'D');
            $steps[] = array('op' => 'customer', 'customer' => 'C');
        }
        if ($c[2] !== null) {
            $card = array('number' => '1001', 'value' => $c[2]);
            if ($c[3] !== null) {
                $card['customer'] = $c[3];
            }
            $body['giftcards'][] = $card;
        }
        $body['customers'] = $customers;
        $steps = array_merge($steps, gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Gift Card', 'giftcard' => '1001')), gm_pay($c[5]));
        $body['steps'] = $steps;
        gm_add('giftcards', $c[0], 'Gift card: ' . $c[1], $body);
    }
    $items = gm_items(array('80.00'), array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))));
    gm_add('giftcards', 'return', 'Gift card used on a return (refund onto the card)', array(
        'config' => GM_BASE_INCL,
        'items' => $items,
        'giftcards' => array(array('number' => '1001', 'value' => '20.00')),
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'return')), gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Gift Card', 'giftcard' => '1001')), gm_pay(array(array('Cash', '@remaining')))),
    ));
}

/* ---------------------------------------------------------------- rewards */
function family_rewards()
{
    $cases = array(
        array('earn', 'Bronze (10%) customer pays 333.33 cash: earns points', 2, '0', array(array('Cash', '@roundup:100')), false),
        array('earn-change', 'Gold (30%) customer pays 1000 cash for 333.33: points on the tendered amount', 4, '0', array(array('Cash', '1000')), false),
        array('spend-partial', 'Silver (20%) customer with 50 points spends them, rest in cash', 3, '50', array(array('Cash', '@remaining')), true),
        array('spend-all', 'Premium (50%) customer with 1000 points pays all with points', 5, '1000', array(), true),
        array('spend-gcash', 'Bronze customer with 12 points spends them, rest by GCash', 2, '12', array(array('GCash', '@remaining')), true),
        array('default-package', 'Default package (0%) customer: no points earned', 1, '5', array(array('Cash', '@total')), false),
        array('no-points', 'Bronze customer with no points tries to pay with points: refused, cash', 2, null, array(array('Cash', '@total')), true),
        array('earn-fraction', 'Bronze (10%) customer pays 12.34: 1.234 points into an integer column', 2, '0', array(array('Cash', '@total')), false),
    );
    foreach ($cases as $c) {
        $prices = $c[0] === 'earn-fraction' ? array('12.34') : array('333.33');
        $items = gm_items($prices);
        $steps = array_merge(array(array('op' => 'customer', 'customer' => 'C')), gm_cart_steps($items));
        if ($c[5]) {
            $steps[] = array('op' => 'pay', 'type' => 'Reward Points', 'amount' => '@remaining');
        }
        gm_add('rewards', $c[0], 'Rewards: ' . $c[1], array(
            'config' => array('customer_reward_enable' => '1'),
            'items' => $items,
            'customers' => array(array('key' => 'C', 'package_id' => $c[2], 'points' => $c[3])),
            'steps' => array_merge($steps, gm_pay($c[4])),
        ));
    }
    $items = gm_items(array('100.00'));
    gm_add('rewards', 'two-sales', 'Rewards: two sales in a row for a Silver customer, the second partly paid with the points earned', array(
        'config' => array('customer_reward_enable' => '1'),
        'items' => $items,
        'customers' => array(array('key' => 'C', 'package_id' => 3, 'points' => '0')),
        'steps' => array_merge(array(array('op' => 'customer', 'customer' => 'C')), gm_cart_steps($items), gm_pay(array(array('Cash', '@total'))),
            array(array('op' => 'customer', 'customer' => 'C')), gm_cart_steps($items), array(array('op' => 'pay', 'type' => 'Reward Points', 'amount' => '@remaining')), gm_pay(array(array('Cash', '@remaining')))),
    ));
    gm_add('rewards', 'disabled', 'Rewards switched off: a customer with a package and points earns nothing', array(
        'items' => $items,
        'customers' => array(array('key' => 'C', 'package_id' => 3, 'points' => '40')),
        'steps' => array_merge(array(array('op' => 'customer', 'customer' => 'C')), gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
    ));
}

/* ---------------------------------------------------------------- sc_pwd: senior citizen / PWD (Radiance discount_code) */
function family_sc_pwd()
{
    $cases = array(
        array('sc-one', 'SC customer (20%), one item at 250.00', 'SC', '20', 0, array('250.00'), array(1), array(), array(array('Cash', '@total'))),
        array('pwd-one', 'PWD customer (20%), one item at 112.00', 'PWD', '20', 0, array('112.00'), array(1), array(), array(array('Cash', '@roundup:100'))),
        array('sc-multi', 'SC customer, three items (one x3)', 'SC', '20', 0, array('45.45', '19.99', '333.33'), array(1, 3, 1), array(), array(array('Cash', '@roundup:500'))),
        array('sc-gcash', 'SC customer paying by GCash', 'SC', '20', 0, array('1234.56'), array(1), array(), array(array('GCash', '@total'))),
        array('sc-line-discount', 'SC customer; one line already discounted 5% keeps its 5%', 'SC', '20', 0, array('99.95', '99.95'), array(1, 1), array('discount_first' => true), array(array('Cash', '@total'))),
        array('sc-after', 'Items added first, then the SC customer chosen', 'SC', '20', 0, array('88.88', '12.50'), array(2, 1), array('customer_after' => true), array(array('Cash', '@total'))),
        array('sc-untaxed', 'SC customer marked not taxable: no VAT computed', 'SC', '20', 0, array('250.00'), array(1), array('taxable' => 0), array(array('Cash', '@total'))),
        array('pwd-untaxed', 'PWD customer not taxable, two items', 'PWD', '20', 0, array('112.00', '56.00'), array(1, 2), array('taxable' => 0), array(array('Cash', '@total'))),
        array('sc-base-incl', 'SC customer, item VAT 12% included (no destination tax)', 'SC', '20', 0, array('112.00'), array(1), array('config' => GM_BASE_INCL), array(array('Cash', '@total'))),
        array('sc-fixed', 'Customer with a fixed 50.00 discount code SC', 'SC', '50', 1, array('250.00', '20.00'), array(1, 1), array(), array(array('Cash', '@total'))),
        array('sc-5pct', 'Customer with discount code BNPC (5%)', 'BNPC', '5', 0, array('99.99'), array(4), array(), array(array('Cash', '@total'))),
        array('sc-remove', 'SC customer chosen, then removed before paying', 'SC', '20', 0, array('250.00'), array(1), array('remove' => true), array(array('Cash', '@total'))),
    );
    foreach ($cases as $c) {
        $opt = $c[7];
        $tax = isset($opt['config']) ? array('*' => array('taxes' => array(array('name' => 'VAT', 'percent' => '12')))) : array();
        $items = gm_items($c[5], $tax);
        $customer = array('key' => 'C', 'first_name' => 'Lola', 'discount' => $c[3], 'discount_type' => $c[4], 'discount_code' => $c[2]);
        if (isset($opt['taxable'])) {
            $customer['taxable'] = $opt['taxable'];
        }
        $steps = array();
        $disc = !empty($opt['discount_first']) ? array(array('5', 0), null) : array();
        if (!empty($opt['discount_first'])) {
            // the 5% line is added and discounted before the customer is chosen
            $steps = array_merge($steps, array(array('op' => 'add', 'item' => 'A'), array('op' => 'edit', 'line' => 1, 'discount' => '5', 'discount_type' => 0), array('op' => 'customer', 'customer' => 'C'), array('op' => 'add', 'item' => 'B')));
        } elseif (!empty($opt['customer_after'])) {
            $steps = array_merge($steps, gm_cart_steps($items, $c[6]), array(array('op' => 'customer', 'customer' => 'C')));
        } else {
            $steps = array_merge($steps, array(array('op' => 'customer', 'customer' => 'C')), gm_cart_steps($items, $c[6]));
        }
        if (!empty($opt['remove'])) {
            $steps[] = array('op' => 'remove_customer');
        }
        gm_add('sc_pwd', $c[0], 'SC/PWD: ' . $c[1], array(
            'config' => isset($opt['config']) ? $opt['config'] : array(),
            'items' => $items,
            'customers' => array($customer),
            'steps' => array_merge($steps, gm_pay($c[8])),
        ));
    }
}

/* ---------------------------------------------------------------- zero_large */
function family_zero_large()
{
    $cases = array(
        array('zero-one', 'One zero-price item', array('0.00'), array(1), array(array('Cash', '0'))),
        array('zero-mixed', 'A zero-price item with a priced one', array('0.00', '12.50'), array(3, 1), array(array('Cash', '@total'))),
        array('zero-free-qty', 'Zero-price item at quantity 10, paid nothing', array('0.00'), array(10), array()),
        array('one-centavo', 'One item at 0.01', array('0.01'), array(1), array(array('Cash', '1'))),
        array('large-unit', 'One item at 99,999,999.99', array('99999999.99'), array(1), array(array('GCash', '@total'))),
        array('large-qty', 'An item at 12,345.67 at quantity 999', array('12345.67'), array(999), array(array('Cash', '@roundup:1000'))),
        array('large-cart', 'Eight lines of 9,999.99 at quantity 99', array_fill(0, 8, '9999.99'), array_fill(0, 8, 99), array(array('Cash', '@total'))),
        array('large-tender', 'Small sale paid with 1,000,000 cash', array('15.75'), array(1), array(array('Cash', '1000000'))),
        array('max-price', 'An item at 9,999,999,999,999.99 (the column\'s limit)', array('9999999999999.99'), array(1), array(array('GCash', '@total'))),
        array('many-lines', 'Eight different cheap lines (0.05 .. 0.99)', array('0.05', '0.10', '0.25', '0.33', '0.50', '0.67', '0.75', '0.99'), array(1, 2, 3, 1, 1, 3, 1, 7), array(array('Cash', '@roundup:10'))),
    );
    foreach ($cases as $c) {
        $items = gm_items($c[2]);
        gm_add('zero_large', $c[0], $c[1] . ', the shops\' VAT setup', array(
            'items' => $items,
            'steps' => array_merge(gm_cart_steps($items, $c[3]), gm_pay($c[4])),
        ));
    }
}

/* ---------------------------------------------------------------- documents: quotes, work orders, invoices, their numbers */
function family_documents()
{
    $docs = array('invoice_enable' => '1', 'work_order_enable' => '1');
    $items = gm_items(array('112.00', '45.45'));
    $sale = function ($mode, $pay) use ($items) {
        $steps = array(array('op' => 'mode', 'mode' => $mode), array('op' => 'customer', 'customer' => 'C'));
        $steps = array_merge($steps, gm_cart_steps($items, array(1, 2)));
        return array_merge($steps, $pay ? gm_pay(array(array('Cash', '@total'))) : array(array('op' => 'complete')));
    };
    $cases = array(
        array('quote', 'A quote (format Q{QSEQ:6})', array(), array(array('sale_quote', false))),
        array('quote-shop-format', 'Two quotes with the shops\' format Q%y{QSEQ:6} (two-digit year)', array('sales_quote_format' => 'Q%y{QSEQ:6}'), array(array('sale_quote', false), array('sale_quote', false))),
        array('work-order', 'A work order (format W{WSEQ:6})', array(), array(array('sale_work_order', false))),
        array('work-order-shop-format', 'A work order with the shops\' format W%y{WSEQ:6}', array('work_order_format' => 'W%y{WSEQ:6}'), array(array('sale_work_order', false))),
        array('invoice-co', 'Two invoices with format {CO} (count of invoiced sales)', array(), array(array('sale_invoice', true), array('sale_invoice', true))),
        array('invoice-iseq', 'Invoices with format INV{ISEQ:5} after last number 41', array('sales_invoice_format' => 'INV{ISEQ:5}', 'last_used_invoice_number' => '41'), array(array('sale_invoice', true), array('sale_invoice', true))),
        array('invoice-yco', 'Invoice format {YCO}-%Y (count this year, the year)', array('sales_invoice_format' => '{YCO}-%Y'), array(array('sale_invoice', true))),
        array('invoice-tax', 'Tax invoice view (invoice type tax_invoice)', array('invoice_type' => 'tax_invoice'), array(array('sale_invoice', true))),
        array('mixed', 'A receipt sale, a quote, an invoice and a work order in a row', array(), array(array('sale', true), array('sale_quote', false), array('sale_invoice', true), array('sale_work_order', false))),
    );
    foreach ($cases as $c) {
        $steps = array();
        foreach ($c[3] as $d) {
            $steps = array_merge($steps, $sale($d[0], $d[1]));
        }
        gm_add('documents', $c[0], 'Documents: ' . $c[1], array(
            'config' => $docs + $c[2],
            'items' => $items,
            'customers' => array(array('key' => 'C')),
            'steps' => $steps,
        ));
    }
    gm_add('documents', 'invoice-typed', 'Invoice with the number typed by the cashier (2026-0007)', array(
        'config' => $docs,
        'items' => $items,
        'customers' => array(array('key' => 'C')),
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'sale_invoice'), array('op' => 'customer', 'customer' => 'C'), array('op' => 'invoice_number', 'value' => '2026-0007')), gm_cart_steps($items), gm_pay(array(array('Cash', '@total')))),
    ));
    gm_add('documents', 'work-order-priced', 'Work order with prices shown, then completed later as a sale (unsuspended)', array(
        'config' => $docs,
        'items' => $items,
        'customers' => array(array('key' => 'C')),
        'steps' => array_merge(array(array('op' => 'mode', 'mode' => 'sale_work_order'), array('op' => 'customer', 'customer' => 'C'), array('op' => 'price_work_orders', 'value' => 'true')), gm_cart_steps($items, array(1, 2)), array(array('op' => 'complete'), array('op' => 'unsuspend', 'sale' => 1), array('op' => 'mode', 'mode' => 'sale')), gm_pay(array(array('Cash', '@total')))),
    ));
    gm_add('documents', 'quote-to-sale', 'Quote unsuspended and completed as a sale', array(
        'config' => $docs,
        'items' => $items,
        'customers' => array(array('key' => 'C')),
        'steps' => array_merge($sale('sale_quote', false), array(array('op' => 'unsuspend', 'sale' => 1), array('op' => 'mode', 'mode' => 'sale')), gm_pay(array(array('Cash', '@total')))),
    ));
    gm_add('documents', 'suspend-resume', 'A sale suspended with a cash payment taken, resumed and completed', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(1, 2)), array(array('op' => 'pay', 'type' => 'Cash', 'amount' => '100'), array('op' => 'suspend'), array('op' => 'unsuspend', 'sale' => 1)), gm_pay(array(array('Cash', '@remaining')))),
    ));
    gm_add('documents', 'delete-sale', 'A completed sale deleted from the takings (stock comes back, status canceled)', array(
        'items' => $items,
        'steps' => array_merge(gm_cart_steps($items, array(1, 2)), gm_pay(array(array('Cash', '@total'))), array(array('op' => 'delete_sale', 'sale' => 1))),
    ));
}

/* ---------------------------------------------------------------- receivings */
function family_receivings()
{
    $cases = array(
        array('basic', 'Receive 10 at the item\'s own cost and price', array('cost_price' => '12.00', 'unit_price' => '20.00'), array('quantity' => '10'), 'Cash', ''),
        array('price-change', 'Receive 5, cost 12.50 and price 21.00 typed in: the item is updated', array('cost_price' => '12.00', 'unit_price' => '20.00'), array('quantity' => '5', 'cost' => '12.50', 'srp' => '21.00'), 'Cash', '100'),
        array('pack', 'Receive 3 packs of 12 (receiving quantity 12)', array('cost_price' => '8.75', 'unit_price' => '11.00', 'receiving_quantity' => '12'), array('quantity' => '3'), 'Cash', ''),
        array('pack-single', 'An item bought by the pack of 24, received as single units (x1)', array('cost_price' => '8.75', 'unit_price' => '11.00', 'receiving_quantity' => '24'), array('quantity' => '7', 'receiving_quantity' => '1'), 'Cash', ''),
        array('fraction', 'Receive 2.5 units (quantity decimals 3)', array('cost_price' => '100.00', 'unit_price' => '149.50'), array('quantity' => '2.5'), 'Cash', '', array('quantity_decimals' => '3')),
        array('decimals', 'Cost 0.333 and price 0.499 typed (more decimals than the currency)', array('cost_price' => '0.30', 'unit_price' => '0.50'), array('quantity' => '100', 'cost' => '0.333', 'srp' => '0.499'), 'Cash', ''),
        array('large', 'Receive 1,000 units at 1,234.56', array('cost_price' => '1000.00', 'unit_price' => '1234.56'), array('quantity' => '1,000'), 'Cash', ''),
        array('zero-cost', 'Free goods: cost 0.00', array('cost_price' => '5.00', 'unit_price' => '9.00'), array('quantity' => '6', 'cost' => '0.00'), 'Cash', ''),
    );
    foreach ($cases as $c) {
        $items = array(array('key' => 'A') + $c[2]);
        gm_add('receivings', $c[0], 'Receivings: ' . $c[1], array(
            'config' => isset($c[6]) ? $c[6] : array(),
            'items' => $items,
            'suppliers' => array(array('key' => 'S', 'company_name' => 'Golden Supplier')),
            'steps' => array(
                array('op' => 'recv_supplier', 'supplier' => 'S'),
                array('op' => 'recv_add', 'item' => 'A'),
                array('op' => 'recv_edit', 'line' => 1) + $c[3],
                array('op' => 'recv_complete', 'payment_type' => $c[4], 'amount_tendered' => $c[5]),
            ),
        ));
    }
    $items = array(array('key' => 'A', 'cost_price' => '12.00', 'unit_price' => '20.00', 'stock' => '50'), array('key' => 'B', 'cost_price' => '3.00', 'unit_price' => '4.50', 'stock' => '50'));
    gm_add('receivings', 'return', 'Receivings return mode: 4 of A sent back to the supplier', array(
        'items' => $items,
        'suppliers' => array(array('key' => 'S')),
        'steps' => array(array('op' => 'recv_mode', 'mode' => 'return'), array('op' => 'recv_supplier', 'supplier' => 'S'), array('op' => 'recv_add', 'item' => 'A'), array('op' => 'recv_edit', 'line' => 1, 'quantity' => '-4'), array('op' => 'recv_complete', 'payment_type' => 'Cash', 'amount_tendered' => '')),
    ));
    gm_add('receivings', 'two-lines', 'Receive two items, then sell one of them at its new price', array(
        'items' => $items,
        'suppliers' => array(array('key' => 'S')),
        'steps' => array_merge(array(array('op' => 'recv_supplier', 'supplier' => 'S'), array('op' => 'recv_add', 'item' => 'A'), array('op' => 'recv_add', 'item' => 'B'), array('op' => 'recv_edit', 'line' => 1, 'quantity' => '24', 'srp' => '22.00'), array('op' => 'recv_edit', 'line' => 2, 'quantity' => '10', 'cost' => '3.25'), array('op' => 'recv_complete', 'payment_type' => 'Cash', 'amount_tendered' => '1000')), array(array('op' => 'add', 'item' => 'A')), gm_pay(array(array('Cash', '@total')))),
    ));
    $kit_items = array(array('key' => 'A', 'cost_price' => '2.00', 'unit_price' => '3.00'), array('key' => 'B', 'cost_price' => '4.00', 'unit_price' => '6.50'));
    gm_add('receivings', 'kit', 'Receive a kit: its components are added (2 x A, 1 x B)', array(
        'items' => $kit_items,
        'kits' => array(array('key' => 'K', 'components' => array(array('item' => 'A', 'quantity' => '2'), array('item' => 'B', 'quantity' => '1')))),
        'steps' => array(array('op' => 'recv_add', 'kit' => 'K'), array('op' => 'recv_complete', 'payment_type' => 'Cash', 'amount_tendered' => '')),
    ));
    gm_add('receivings', 'same-item-twice', 'The same item scanned twice into a receiving', array(
        'items' => array(array('key' => 'A', 'cost_price' => '7.00', 'unit_price' => '9.99', 'receiving_quantity' => '6')),
        'steps' => array(array('op' => 'recv_add', 'item' => 'A'), array('op' => 'recv_add', 'item' => 'A'), array('op' => 'recv_complete', 'payment_type' => 'Cash', 'amount_tendered' => '')),
    ));
}

family_ph_vat();
family_base_taxes('base_incl', GM_BASE_INCL, array(
    array(array('VAT', '12')), array(array('VAT', '12')), array(array('VAT', '12'), array('LOCAL', '2.5')),
    array(array('VAT', '5')), array(array('VAT', '7.5')), array(array('VAT', '12.5')), array()), 2301);
family_base_taxes('base_excl', GM_BASE_EXCL, array(
    array(array('Sales', '8.25')), array(array('GST', '12')), array(array('State', '6'), array('City', '1.5')),
    array(array('VAT', '12'), array('Excise', '5')), array(array('Tax', '0.5')), array()), 3301);
family_dest_multi();
family_tax_rounding();
family_cash_rounding();
family_decimals();
family_discounts();
family_quantity();
family_kits();
family_returns();
family_payments();
family_giftcards();
family_rewards();
family_sc_pwd();
family_zero_large();
family_documents();
family_receivings();

$dir = dirname(__DIR__) . '/scenarios';
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
$families = array();
foreach ($GLOBALS['gm_out'] as $id => $s) {
    $families[$s['family']] = true;
}
foreach (glob("$dir/*.json") as $file) {
    $family = explode('-', basename($file))[0];
    if (isset($families[$family])) {
        unlink($file);
    }
}
$counts = array();
foreach ($GLOBALS['gm_out'] as $id => $s) {
    foreach (array('config', 'customers', 'giftcards', 'kits', 'suppliers') as $k) {
        if (array_key_exists($k, $s) && $s[$k] === array()) {
            unset($s[$k]);
        }
    }
    $json = json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $json = preg_replace_callback('/^( +)/m', function ($m) {
        return str_repeat(' ', intdiv(strlen($m[1]), 2));
    }, $json);
    file_put_contents("$dir/$id.json", $json . "\n");
    $counts[$s['family']] = isset($counts[$s['family']]) ? $counts[$s['family']] + 1 : 1;
}
foreach ($counts as $f => $n) {
    printf("%-14s %3d\n", $f, $n);
}
printf("%-14s %3d\n", 'generated', array_sum($counts));

<?php
namespace Radiance\Sync;

use Radiance\Pos\Cart;
use Radiance\Pos\DiscountBuyer;
use Radiance\Pos\Line;
use Radiance\Pos\MemoryStore;
use Radiance\Pos\Num;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Schema;
use Radiance\Pos\Shop;
use Radiance\Pos\Tax;
use Radiance\Pos\Totals;

/**
 * Every completed sale a device sends is worked out again by the server's own engine (radiance-pos-apps docs/SYNC.md
 * section 9; DESIGN.md section 7: "the server re-checks every sale with the PHP engine"). Its stored lines (item,
 * quantity, price, discount and its kind) go through core/Pos's Tax::cart_taxes() and Totals, by the taxes stored with
 * the sale (#231: the sale as stored, never today's rates: each stored line tax gives its rate, its rounding, whether
 * it is inside the price, its code, category and jurisdiction; a line stored without one is taxed by the rates of now,
 * so a VAT the device left out shows), with its customer, whether the customer is taxable, and its special discount
 * (SC/PWD's VAT exemption, the lines its code covers as stored: rpos_sale_coverage). Compared, figure by figure, with what
 * the device saved: each line's taxes (sales_items_taxes), the VAT groups (sales_taxes: basis and amount) and what was
 * paid against the total (cash rounding allowed for). **The sale stays exactly as issued** (it was printed and handed
 * over; BIR needs it as issued): the result is kept in rpos_sync_sale_checks, a difference also in the activity log
 * ("sale.register_mismatch"), and Office > Devices shows it.
 */
final class Recheck
{
    /**
     * The sale checked and its result kept (null: not a completed sale, nothing to check)
     */
    public static function record(object $db, int $sale_id, int $device_id, int $now): ?string
    {
        $sale = $db->row('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]);
        if ($sale === null || (int) $sale['sale_status'] !== SaveRows::COMPLETED) {
            return null;
        }
        try {
            $result = self::sale($db, $sale_id);
        } catch (\Throwable $e) {
            $result = ['status' => 'error', 'detail' => [['what' => 'error', 'message' => mb_substr($e->getMessage(), 0, 300)]]];
        }
        $db->transaction(static function (object $db) use ($sale_id, $device_id, $now, $result): void {
            $db->exec('INSERT OR REPLACE INTO {rpos_sync_sale_checks} (sale_id, device_id, checked_at, status, detail) VALUES (:s, :d, :at, :st, :detail)', [
                's' => $sale_id, 'd' => $device_id, 'at' => date('Y-m-d H:i:s', $now), 'st' => $result['status'],
                'detail' => $result['detail'] === [] ? '' : (string) json_encode($result['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if ($result['status'] !== 'ok') {
                \Radiance\Activity::log($db, 'sale.register_mismatch', 'sales', (string) $sale_id,
                    'POS ' . $sale_id . ' · device ' . $device_id . ' · ' . ($result['status'] === 'error' ? 'could not be checked' : count($result['detail']) . ' figure(s) differ from the server\'s engine') . ' · the sale stays as issued',
                    null, ['differences' => $result['detail']], 0);
            }
        });

        return $result['status'];
    }

    /** @return array{status: string, detail: list<array<string, mixed>>} */
    public static function sale(object $db, int $sale_id): array
    {
        $rows = [
            'sale' => $db->row('SELECT * FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]),
            'items' => $db->select('SELECT * FROM {sales_items} WHERE sale_id = :id ORDER BY line', ['id' => $sale_id]),
            'item_taxes' => $db->select('SELECT * FROM {sales_items_taxes} WHERE sale_id = :id', ['id' => $sale_id]),
            'taxes' => $db->select('SELECT * FROM {sales_taxes} WHERE sale_id = :id', ['id' => $sale_id]),
            'payments' => $db->select('SELECT * FROM {sales_payments} WHERE sale_id = :id', ['id' => $sale_id]),
            'buyer' => $db->row('SELECT * FROM {rpos_discount_buyers} WHERE sale_id = :id', ['id' => $sale_id]),
            'coverage' => $db->select('SELECT * FROM {rpos_sale_coverage} WHERE sale_id = :id', ['id' => $sale_id]),
        ];
        if ($rows['sale'] === null) {
            throw new \RuntimeException('no sale ' . $sale_id);
        }
        $customer_id = $rows['sale']['customer_id'];
        $customer = $customer_id === null ? null
            : ($db->row('SELECT c.*, p.* FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.person_id = :id', ['id' => (int) $customer_id]) ?? ['taxable' => 0]);
        $config = [];
        foreach ($db->select('SELECT `key`, `value` FROM {app_config}') as $r) {
            $config[(string) $r['key']] = (string) $r['value'];
        }
        $item_ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['item_id'], $rows['items'])));
        $now = ['items' => [], 'items_taxes' => [], 'rates' => []];
        if ($item_ids !== []) {
            $in = implode(', ', $item_ids);
            $now['items'] = $db->select('SELECT item_id, tax_category_id, stock_type FROM {items} WHERE item_id IN (' . $in . ')');
            $now['items_taxes'] = $db->select('SELECT item_id, name, percent FROM {items_taxes} WHERE item_id IN (' . $in . ')');
        }
        $now['rates'] = $db->select('SELECT r.rate_tax_code_id, r.rate_tax_category_id, r.rate_jurisdiction_id, r.tax_rate, r.tax_rounding_code,
                j.tax_group, j.tax_type, j.cascade_sequence, j.tax_group_sequence AS j_sequence, c.tax_group_sequence AS c_sequence
            FROM {tax_rates} r JOIN {tax_jurisdictions} j ON j.jurisdiction_id = r.rate_jurisdiction_id
            LEFT JOIN {tax_categories} c ON c.tax_category_id = r.rate_tax_category_id');

        return self::compare($config, $rows, $customer, $now);
    }

    /**
     * The check itself, on rows as the shop file stores them (scaled integers)
     * @param array<string, string> $config the shop's app_config
     * @param array{sale: array, items: list<array>, item_taxes: list<array>, taxes: list<array>, payments: list<array>, buyer: ?array, coverage: list<array>} $rows
     * @param array{items: list<array>, items_taxes: list<array>, rates: list<array>} $now the items' and the rates' rows of now
     * @return array{status: string, detail: list<array<string, mixed>>}
     */
    public static function compare(array $config, array $rows, ?array $customer, array $now): array
    {
        $by_line = [];
        foreach ($rows['item_taxes'] as $t) {
            $by_line[(int) $t['line'] . ':' . (int) $t['item_id']][] = $t;
        }
        $code = null;
        foreach ($rows['item_taxes'] as $t) {
            if ($t['sales_tax_code_id'] !== null) {
                $code = (int) $t['sales_tax_code_id'];
                break;
            }
        }
        if ($code !== null) {
            // the sale's own tax code, whatever the shop's default is now
            $config['default_tax_code'] = (string) $code;
        }
        $shop = new Shop($config);
        $store = new MemoryStore();
        $current = [];
        foreach ($now['items'] as $item) {
            $current[(int) $item['item_id']] = $item;
        }

        // the cart, from the stored lines
        $cart = new Cart($shop, $store);
        foreach ($rows['items'] as $r) {
            $line = new Line();
            $line->line = (int) $r['line'];
            $line->item_id = (int) $r['item_id'];
            $line->item_location = (int) $r['item_location'];
            $line->quantity = Schema::num('sales_items', 'quantity_purchased', $r['quantity_purchased']);
            $line->price = Schema::num('sales_items', 'item_unit_price', $r['item_unit_price']);
            $line->cost_price = Schema::num('sales_items', 'item_cost_price', $r['item_cost_price']);
            $line->discount = Schema::num('sales_items', 'discount', $r['discount']);
            $line->discount_type = (int) $r['discount_type'];
            $line->print_option = (int) $r['print_option'];
            $line->stock_type = (int) ($current[$line->item_id]['stock_type'] ?? 0);
            $stored = $by_line[$line->line . ':' . $line->item_id] ?? [];
            $category = $stored !== [] && $stored[0]['tax_category_id'] !== null ? (int) $stored[0]['tax_category_id']
                : (isset($current[$line->item_id]['tax_category_id']) && $current[$line->item_id]['tax_category_id'] !== null ? (int) $current[$line->item_id]['tax_category_id'] : null);
            $line->tax_category_id = $category;
            $cart->retotal($line);
            $cart->lines[$line->line] = $line;
        }

        // the taxes the engine works them out by: the sale's own, then today's for a line stored without one
        if ($shop->destination_tax) {
            self::seed_destination($store, $shop, $rows, $cart, $now['rates']);
        } else {
            self::seed_base($store, $rows, $cart, $now['items_taxes']);
        }

        // the special discount: VAT-exempt by the code the sale was rung with, on the lines it covered
        $code_text = DiscountBuyer::code($rows['buyer']['code'] ?? ($customer['discount_code'] ?? null));
        $exempt = $customer !== null && $shop->on('sc_pwd_vat_exempt') && DiscountBuyer::vat_exempt($code_text);
        $exempt_lines = null;
        if ($exempt && $rows['coverage'] !== []) {
            $covered = [];
            foreach ($rows['coverage'] as $c) {
                $covered[(int) $c['item_id']] = (int) $c['covered'] === 1;
            }
            $keys = [];
            $all = true;
            foreach ($cart->lines as $key => $line) {
                if ($covered[$line->item_id] ?? true) {
                    $keys[] = $key;
                } else {
                    $all = false;
                }
            }
            $exempt_lines = $all ? null : $keys;
        }
        $result = (new Tax($shop, $store))->cart_taxes($cart->lines, $customer, 'sale', $exempt, null, $exempt_lines);

        $detail = [];
        // each line's taxes
        $mine = [];
        foreach ($result['item_taxes'] as $t) {
            $key = (int) $t['item_id'] . '|' . (int) $t['line'] . '|' . $t['name'] . '|' . Schema::store('sales_items_taxes', 'percent', $t['percent']);
            $mine[$key] = (int) Schema::store('sales_items_taxes', 'item_tax_amount', $t['item_tax_amount']);
        }
        $theirs = [];
        foreach ($rows['item_taxes'] as $t) {
            $theirs[(int) $t['item_id'] . '|' . (int) $t['line'] . '|' . $t['name'] . '|' . (int) $t['percent']] = (int) $t['item_tax_amount'];
        }
        foreach (array_unique(array_merge(array_keys($mine), array_keys($theirs))) as $key) {
            if (($mine[$key] ?? null) !== ($theirs[$key] ?? null)) {
                [$item, $line, $name, $percent] = explode('|', (string) $key);
                $detail[] = [
                    'what' => 'line_tax', 'item_id' => (int) $item, 'line' => (int) $line, 'name' => $name,
                    'percent' => Schema::num('sales_items_taxes', 'percent', (int) $percent)->text(),
                    'device' => isset($theirs[$key]) ? Schema::num('sales_items_taxes', 'item_tax_amount', $theirs[$key])->text() : null,
                    'server' => isset($mine[$key]) ? Schema::num('sales_items_taxes', 'item_tax_amount', $mine[$key])->text() : null,
                ];
            }
        }
        // the VAT groups
        $mine = [];
        foreach ($result['taxes'] as $g) {
            $mine[$g['tax_group'] . '|' . Schema::store('sales_taxes', 'tax_rate', $g['tax_rate'])] = [
                (int) Schema::store('sales_taxes', 'sale_tax_basis', $g['sale_tax_basis']), (int) Schema::store('sales_taxes', 'sale_tax_amount', $g['sale_tax_amount']),
            ];
        }
        $theirs = [];
        foreach ($rows['taxes'] as $g) {
            $theirs[$g['tax_group'] . '|' . (int) $g['tax_rate']] = [(int) $g['sale_tax_basis'], (int) $g['sale_tax_amount']];
        }
        foreach (array_unique(array_merge(array_keys($mine), array_keys($theirs))) as $key) {
            if (($mine[$key] ?? null) !== ($theirs[$key] ?? null)) {
                [$group, $rate] = explode('|', (string) $key);
                $show = static fn (?array $v): ?array => $v === null ? null : [
                    'basis' => Schema::num('sales_taxes', 'sale_tax_basis', $v[0])->text(), 'amount' => Schema::num('sales_taxes', 'sale_tax_amount', $v[1])->text(),
                ];
                $detail[] = ['what' => 'vat_group', 'group' => $group, 'rate' => Schema::num('sales_taxes', 'tax_rate', (int) $rate)->text(), 'device' => $show($theirs[$key] ?? null), 'server' => $show($mine[$key] ?? null)];
            }
        }
        // what was paid against the total
        $totals = new Totals($shop);
        $total = $totals->sale_total($cart, $result['taxes'], null);
        $cash_total = $totals->cash_round($total);
        $paid = 0;
        $adjusted = 0;
        foreach ($rows['payments'] as $p) {
            if ((int) $p['cash_adjustment'] !== 0) {
                $adjusted += (int) $p['payment_amount'];
            } else {
                $paid += (int) $p['payment_amount'] - (int) $p['cash_refund'];
            }
        }
        $cents = static fn (Num $n): int => (int) Schema::store('sales_payments', 'payment_amount', $n);
        if ($rows['items'] !== [] && !in_array($paid, [$cents($total), $cents($cash_total)], true) && $paid + $adjusted !== $cents($total)) {
            $detail[] = [
                'what' => 'total', 'device' => Schema::num('sales_payments', 'payment_amount', $paid)->text(),
                'server' => $total->round($shop->currency_decimals)->text(), 'server_cash' => $cash_total->text(),
            ];
        }

        return ['status' => $detail === [] ? 'ok' : 'mismatch', 'detail' => $detail];
    }

    /** By jurisdiction: the stored line taxes as the rates, then today's rates for the lines stored without any */
    private static function seed_destination(MemoryStore $store, Shop $shop, array $rows, Cart $cart, array $rates): void
    {
        $sequence = [];
        foreach ($rows['taxes'] as $g) {
            $sequence[(int) $g['jurisdiction_id'] . '|' . $g['tax_group']] = (int) $g['print_sequence'];
        }
        $seeded = ['codes' => [], 'categories' => [], 'jurisdictions' => [], 'rates' => []];
        $seed = static function (int $code, int $category, int $jurisdiction, string $group, int $type, int $cascade, int $group_sequence, Num $rate, int $rounding) use ($store, &$seeded): void {
            if (!isset($seeded['codes'][$code])) {
                $seeded['codes'][$code] = true;
                $store->seed('tax_codes', ['tax_code_id' => $code, 'tax_code' => 'C' . $code, 'tax_code_name' => '', 'city' => '', 'state' => '', 'deleted' => 0]);
            }
            if (!isset($seeded['categories'][$category])) {
                $seeded['categories'][$category] = true;
                $store->seed('tax_categories', ['tax_category_id' => $category, 'tax_category' => 'C' . $category, 'tax_group_sequence' => 0, 'deleted' => 0]);
            }
            if (!isset($seeded['jurisdictions'][$jurisdiction])) {
                $seeded['jurisdictions'][$jurisdiction] = true;
                $store->seed('tax_jurisdictions', ['jurisdiction_id' => $jurisdiction, 'jurisdiction_name' => $group, 'tax_group' => $group, 'tax_type' => $type,
                    'reporting_authority' => '', 'tax_group_sequence' => $group_sequence, 'cascade_sequence' => $cascade, 'deleted' => 0]);
            }
            $key = $code . '|' . $category . '|' . $jurisdiction;
            if (!isset($seeded['rates'][$key])) {
                $seeded['rates'][$key] = true;
                $store->seed('tax_rates', ['rate_tax_code_id' => $code, 'rate_tax_category_id' => $category, 'rate_jurisdiction_id' => $jurisdiction, 'tax_rate' => $rate, 'tax_rounding_code' => $rounding]);
            }
        };
        $taxed = [];
        foreach ($rows['item_taxes'] as $t) {
            if ($t['sales_tax_code_id'] === null || $t['tax_category_id'] === null || $t['jurisdiction_id'] === null) {
                continue;
            }
            $taxed[(int) $t['line'] . ':' . (int) $t['item_id']] = true;
            $seed((int) $t['sales_tax_code_id'], (int) $t['tax_category_id'], (int) $t['jurisdiction_id'], (string) $t['name'], (int) $t['tax_type'],
                (int) $t['cascade_sequence'], $sequence[(int) $t['jurisdiction_id'] . '|' . $t['name']] ?? 0,
                Schema::num('sales_items_taxes', 'percent', $t['percent']), (int) $t['rounding_code']);
        }
        $code = (int) $shop->get('default_tax_code');
        foreach ($cart->lines as $line) {
            if (isset($taxed[$line->line . ':' . $line->item_id])) {
                continue;
            }
            $category = $line->tax_category_id ?? (int) $shop->get('default_tax_category');
            foreach ($rates as $r) {
                if ((int) $r['rate_tax_code_id'] === $code && (int) $r['rate_tax_category_id'] === $category) {
                    $seed($code, $category, (int) $r['rate_jurisdiction_id'], (string) $r['tax_group'], (int) $r['tax_type'], (int) $r['cascade_sequence'],
                        (int) $r['j_sequence'] + (int) ($r['c_sequence'] ?? 0), Schema::num('tax_rates', 'tax_rate', $r['tax_rate']), (int) $r['tax_rounding_code']);
                }
            }
        }
    }

    /** By item: the stored line taxes as each item's taxes, then today's for an item stored without any */
    private static function seed_base(MemoryStore $store, array $rows, Cart $cart, array $items_taxes): void
    {
        $seeded = [];
        foreach ($rows['item_taxes'] as $t) {
            $key = (int) $t['item_id'] . '|' . $t['name'] . '|' . (int) $t['percent'];
            if (!isset($seeded[$key])) {
                $seeded[$key] = (int) $t['item_id'];
                $store->seed('items_taxes', ['item_id' => (int) $t['item_id'], 'name' => (string) $t['name'], 'percent' => Schema::num('sales_items_taxes', 'percent', $t['percent'])]);
            }
        }
        $has = array_flip(array_values($seeded));
        foreach ($items_taxes as $t) {
            if (!isset($has[(int) $t['item_id']])) {
                $store->seed('items_taxes', ['item_id' => (int) $t['item_id'], 'name' => (string) $t['name'], 'percent' => Schema::num('items_taxes', 'percent', $t['percent'])]);
            }
        }
    }
}

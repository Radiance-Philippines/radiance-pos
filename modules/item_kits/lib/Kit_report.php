<?php
require_once dirname(__DIR__) . '/Item_kit_rules.php';

use Radiance\Pos\Kit;
use Radiance\Pos\KitMap;
use Radiance\Pos\Num;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/**
 * A shop's Kits v2 conversion report (#256 W2; radiance-pos-apps docs/KITS-REDESIGN.md §5): for every kit, what it is
 * today (its price and print options, its kit item, its discount), what the kits list and the labels say it costs
 * (Item_kit_rules::totals), what the register charges today for one kit (rung through the engine itself on a fresh
 * cart: nothing is saved), what it costs once the shop's kits_v2 is on (core/Pos/KitMap's rule, core/Pos/Kit::price),
 * and why. The owner reads it before the switch is turned on for the shop (a dialog, shop by shop). Read-only: nothing
 * of the shop is written. The page (item_kits/report) and tools/kits-report.php (run/kits-report.json) both use it.
 */
final class Kit_report
{
    /**
     * @return array{made_at: string, company: string, switch: bool, currency_decimals: int, kits: list<array<string, mixed>>, kit_items: list<array<string, mixed>>,
     *         counts: array{kits: int, same: int, changed: int, check_price: int, not_rung: int}}
     */
    public static function build(object $db, int $person_id, \DateTimeImmutable $now): array
    {
        $store = new SqliteStore($db);
        $shop = new Shop($store->config());
        $cd = $shop->currency_decimals;
        $money = static fn (?Num $n): ?string => $n === null ? null : $n->round($cd, Num::HALF_UP)->text($cd);
        $stored = self::stored($db);

        $kits = [];
        $counts = ['kits' => 0, 'same' => 0, 'changed' => 0, 'check_price' => 0, 'not_rung' => 0];
        foreach ($db->select('SELECT item_kit_id, item_kit_number, name, item_id, kit_discount, kit_discount_type, price_option, print_option FROM {item_kits} ORDER BY item_kit_id') as $kit) {
            $id = (int) $kit['item_kit_id'];
            $kit_item = (int) $kit['item_id'] > 0
                ? $db->row('SELECT item_id, name, unit_price, cost_price, stock_type, deleted FROM {items} WHERE item_id = :id', ['id' => (int) $kit['item_id']])
                : null;
            $components = $db->select(
                'SELECT k.item_id, k.quantity, i.name, i.unit_price, i.cost_price, i.stock_type, i.deleted FROM {item_kit_items} k JOIN {items} i ON i.item_id = k.item_id
                 WHERE k.item_kit_id = :id ORDER BY k.kit_sequence, k.rowid',
                ['id' => $id]
            );

            // today: the list's figure, and what the register charges for one kit on an empty cart
            $list = Item_kit_rules::totals($kit_item, $components, $kit, $cd, $shop->scale)['unit'];
            $register = new Register($store, $person_id, $now);
            $page = $register->add('KIT ' . $id);
            $charged = $register->cart->subtotal(true);
            $register_error = isset($page['error']['key']) ? (string) $page['error']['key'] : null;

            // then: the stored rule, or the mapping's
            $map = KitMap::map($shop, $kit, $kit_item, $components);
            $row = $stored[$id] ?? null;
            $rule = $row !== null ? KitMap::rule($row) : $map['rule'];
            $check = $row !== null ? (int) $row['check_price'] : $map['row']['check_price'];
            $price = Kit::price($shop, $rule, $map['items']);
            $new = $price['error'] === null ? $price['amount'] : null;
            $not_rung = $map['deleted'] !== [] || $price['error'] !== null;

            $change = $new !== null ? Num::bc_sub($new, $charged, $shop->scale)->round($cd, Num::HALF_UP) : null;
            $counts['kits']++;
            if ($not_rung) {
                $counts['not_rung']++;
            } elseif ($change !== null && $change->is_zero()) {
                $counts['same']++;
            } else {
                $counts['changed']++;
            }
            $counts['check_price'] += $check;

            $kits[] = [
                'item_kit_id' => $id,
                'number' => (string) ($kit['item_kit_number'] ?? ''),
                'name' => (string) $kit['name'],
                'old' => [
                    'price_option' => (int) $kit['price_option'],
                    'print_option' => (int) $kit['print_option'],
                    'discount' => Num::scaled((int) $kit['kit_discount'], 2)->text(2),
                    'discount_type' => (int) $kit['kit_discount_type'] === KitMap::PERCENT ? 'percent' : 'amount',
                    'kit_item' => $kit_item !== null ? ['item_id' => (int) $kit_item['item_id'], 'name' => (string) $kit_item['name'], 'price' => $money(Num::scaled((int) $kit_item['unit_price'], 2)), 'deleted' => (int) $kit_item['deleted'] !== 0] : null,
                    'list' => $money($list),
                    'register' => $money($charged),
                    'register_error' => $register_error,
                ],
                'items' => array_map(static fn (array $c): array => ['item_id' => (int) $c['item_id'], 'name' => (string) $c['name'], 'quantity' => Num::scaled((int) $c['quantity'], 3)->text(), 'price' => $money(Num::scaled((int) $c['unit_price'], 2)),
                    'stock' => (int) $c['stock_type'] === KitMap::HAS_STOCK, 'deleted' => (int) $c['deleted'] !== 0], $components),
                'new' => [
                    'stored' => $row !== null,
                    'pricing' => $rule['pricing'],
                    'off_kind' => $rule['pricing'] === Kit::ITEMS ? $rule['off_kind'] : Kit::OFF_NONE,
                    'off_value' => $rule['pricing'] === Kit::ITEMS && $rule['off_kind'] !== Kit::OFF_NONE ? $rule['off_value']->text(2) : null,
                    'own_price' => $money($rule['own_price']),
                    'check_price' => $check === 1,
                    'items_total' => $money($price['list'] ?? null),
                    'price' => $money($new),
                    'under' => $price['error'] === null && !$price['under']->is_zero() ? $money($price['under']) : null,
                    'error' => $price['error'],
                ],
                'change' => $money($change),
                'not_rung' => $not_rung,
                'reasons' => $map['reasons'],
            ];
        }

        // the old kit items (item type Kit): left as ordinary items, listed so the owner may archive them (question 4)
        $kit_items = [];
        foreach ($db->select('SELECT i.item_id, i.name, i.deleted, (SELECT COUNT(*) FROM {item_kits} k WHERE k.item_id = i.item_id) AS kits FROM {items} i WHERE i.item_type = 1 ORDER BY i.name') as $r) {
            $kit_items[] = ['item_id' => (int) $r['item_id'], 'name' => (string) $r['name'], 'deleted' => (int) $r['deleted'] !== 0, 'kits' => (int) $r['kits']];
        }

        return [
            'made_at' => $now->format('Y-m-d H:i:s'),
            'company' => (string) ($store->config()['company'] ?? ''),
            'switch' => (string) ($store->config()['kits_v2'] ?? '0') === '1',
            'currency_decimals' => $cd,
            'kits' => $kits,
            'kit_items' => $kit_items,
            'counts' => $counts,
        ];
    }

    /** @return array<int, array<string, mixed>> the kits' stored rules (rpos_kits, migrations/0045), none on a shop file before it */
    private static function stored(object $db): array
    {
        if ($db->value("SELECT name FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_kits'), '`')]) === null) {
            return [];
        }
        $out = [];
        foreach ($db->select('SELECT * FROM {rpos_kits}') as $r) {
            $out[(int) $r['item_kit_id']] = $r;
        }

        return $out;
    }
}

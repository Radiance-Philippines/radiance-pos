<?php
require_once __DIR__ . '/Order_rules.php';
require_once __DIR__ . '/Order_store.php';

/**
 * Start from Low stock: how much of each item to order, from the shop's own sales (owner, 2026-10-25: "just like store.
 * pls use historical data in-order to help our clients generate smart order no overstock no understock."; #78).
 *
 * The rule is Radiance Store's "hybrid" ordering (store-react / store app/Support/Inventory/InventoryOrderingService:
 * the moving average of sales over the lead time, with the reorder level as a floor, less what is on hand, rounded up
 * to the pack), with the owner's two settings in place of Store's safety-stock percent, and what is already on order
 * taken off (store-loco's replenishment says it does, and does not):
 *   a day's sales  = units sold at the location in the last W days (30, 60 or 90; completed sales less returns) / W
 *   needed         = a day's sales x (lead time + days of cover)
 *   target         = the larger of needed and the item's reorder level
 *   to order       = target - in stock - on order (open, sent and partly received orders, what is still to come),
 *                    never below 0, rounded UP to whole packs of the item's pack size (Receiving Quantity), as Store
 * Stock below 0 counts as 0 (nothing can be on the shelf below empty; ordering more would only hide a count to fix).
 * Every line says why in plain words, e.g. "sold 42 in 30 days, 29.4 needed for 7 + 14 days, 9 in stock, 0 on order
 * → order 21". Quantities are in thousandths, as the shop file keeps them. The figures behind a line are kept with
 * the order line (rpos_order_items.basis), so its reason reads the same later, in either language.
 */
final class Order_suggest
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * The math for one item (all quantities x 1000; $pack the pack size x 1000)
     * @return array{sold: int, window: int, lead: int, cover: int, needed: int, reorder: int, target: int, stock: int, on_order: int, short: int, pack: int, packs: int, order: int}
     */
    public static function line(int $sold, int $window, int $lead, int $cover, int $stock, int $on_order, int $reorder, int $pack): array
    {
        $sold = max(0, $sold);
        $window = max(1, $window);
        $days = max(0, $lead) + max(0, $cover);
        // a day's sales x the days, rounded half up to a thousandth
        $needed = intdiv(2 * $sold * $days + $window, 2 * $window);
        $target = max($needed, max(0, $reorder));
        $short = max(0, $target - max(0, $stock) - max(0, $on_order));
        $pack = $pack > 0 ? $pack : 1000;
        $packs = $short === 0 ? 0 : intdiv($short + $pack - 1, $pack);

        return ['sold' => $sold, 'window' => $window, 'lead' => max(0, $lead), 'cover' => max(0, $cover), 'needed' => $needed,
            'reorder' => max(0, $reorder), 'target' => $target, 'stock' => $stock, 'on_order' => max(0, $on_order), 'short' => $short,
            'pack' => $pack, 'packs' => $packs, 'order' => $packs * $pack];
    }

    /**
     * The line's reason in the person's language (rpos_orders_lang), from line()'s figures:
     * "sold 42 in 30 days, 29.4 needed for 7 + 14 days, 9 in stock, 0 on order → order 21"
     */
    public static function reason(array $b): string
    {
        $L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
        $parts = [];
        if ($b['sold'] > 0) {
            $parts[] = $L('rpos_orders_why_sold', self::qty($b['sold']), (string) $b['window']);
            $parts[] = $L('rpos_orders_why_needed', self::qty($b['needed']), (string) $b['lead'], (string) $b['cover']);
        } else {
            $parts[] = $L('rpos_orders_why_no_sales', (string) $b['window']);
        }
        if ($b['reorder'] > 0 && $b['reorder'] >= $b['needed']) {
            $parts[] = $L('rpos_orders_why_reorder', self::qty($b['reorder']));
        }
        $parts[] = $L($b['stock'] < 0 ? 'rpos_orders_why_have_below' : 'rpos_orders_why_have', self::qty($b['stock']), self::qty($b['on_order']));
        if ($b['packs'] === 0) {
            $then = $L('rpos_orders_why_nothing');
        } elseif ($b['pack'] === 1000) {
            $then = $L('rpos_orders_why_order', self::qty($b['order']));
        } else {
            $then = $L('rpos_orders_why_order_packs', (string) $b['packs'], self::qty($b['pack']), self::qty($b['order']));
        }

        return implode(', ', $parts) . ' → ' . $then;
    }

    /** A quantity in a reason: up to 2 decimals, none when whole ("29.4", "42", "1,250") */
    public static function qty(int $thousandths): string
    {
        $text = number_format(round($thousandths / 1000, 2), 2, '.', ',');

        return rtrim(rtrim($text, '0'), '.');
    }

    /**
     * Every stocked item of the location with something to order, its supplier, and the figures: the item's own
     * supplier, else the one it was last received from (most items of an OSPOS shop have no supplier set; Radiance
     * Store's Ordering page also finds an item's suppliers in its receivings), else none. By supplier, then name.
     * @return list<array{item_id: int, name: string, item_number: string, supplier_id: int, cost_price: int, basis: array}>
     */
    public function rows(int $location_id, int $window, int $lead, int $cover, DateTimeImmutable $now): array
    {
        $sold = $this->sold($location_id, $window, $now);
        $on_order = (new Order_store($this->db))->on_order($location_id);
        $last = $this->last_suppliers();
        $live = $this->live_suppliers();
        $rows = [];
        foreach ($this->db->select(
            'SELECT i.item_id, i.name, i.item_number, i.supplier_id, i.cost_price, i.reorder_level, i.receiving_quantity, COALESCE(q.quantity, 0) AS quantity'
            . ' FROM {items} i LEFT JOIN {item_quantities} q ON q.item_id = i.item_id AND q.location_id = :location'
            . ' WHERE i.deleted = 0 AND i.stock_type = 0 AND i.item_type IN (0, 2)',
            ['location' => $location_id]
        ) as $item) {
            $id = (int) $item['item_id'];
            $basis = self::line($sold[$id] ?? 0, $window, $lead, $cover, (int) $item['quantity'], $on_order[$id] ?? 0, (int) $item['reorder_level'], (int) $item['receiving_quantity']);
            if ($basis['packs'] === 0) {
                continue;
            }
            $own = (int) ($item['supplier_id'] ?? 0);
            $supplier = isset($live[$own]) ? $own : (isset($live[$last[$id] ?? 0]) ? (int) $last[$id] : 0);
            $rows[] = ['item_id' => $id, 'name' => (string) $item['name'], 'item_number' => (string) ($item['item_number'] ?? ''),
                'supplier_id' => $supplier, 'supplier_name' => $live[$supplier] ?? '', 'cost_price' => (int) $item['cost_price'], 'basis' => $basis];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['supplier_id'] === 0, mb_strtolower($a['supplier_name']), mb_strtolower($a['name']), $a['item_id']]
            <=> [$b['supplier_id'] === 0, mb_strtolower($b['supplier_name']), mb_strtolower($b['name']), $b['item_id']]);

        return $rows;
    }

    /**
     * One page of the Low stock lines (#119): the lines in their order (group after group, each group's own order),
     * $limit of them from $offset, each under its group (supplier_id, name); a group the page cuts keeps only the page's
     * lines, and its total (cost_raw added up) is theirs
     * @param list<array{supplier_id: int, name: string, lines: list<array{cost_raw: int}>}> $groups
     * @return list<array{supplier_id: int, name: string, lines: list<array>, total: int}>
     */
    public static function page(array $groups, int $offset, int $limit): array
    {
        $page = [];
        $n = 0;
        foreach ($groups as $g => $group) {
            foreach ($group['lines'] as $line) {
                if ($n >= $offset && $n < $offset + $limit) {
                    $page[$g] ??= ['supplier_id' => $group['supplier_id'], 'name' => $group['name'], 'lines' => [], 'total' => 0];
                    $page[$g]['lines'][] = $line;
                    $page[$g]['total'] += (int) $line['cost_raw'];
                }
                $n++;
            }
        }

        return array_values($page);
    }

    /**
     * Units sold at the location in the last $window days (from now, as Store's now()->subDays(30)), x 1000: completed
     * sales (sale_status 0) less their returns (negative lines); never below 0
     * @return array<int, int>
     */
    public function sold(int $location_id, int $window, DateTimeImmutable $now): array
    {
        $out = [];
        // the window's sales by sales__sale_time, then their lines; "+si.item_location": the location only filters
        // (by sales_items__item_location SQLite read a third of every line ever sold: 27 ms, now 0.6 ms at 133,000 sales)
        foreach ($this->db->select(
            'SELECT si.item_id, SUM(si.quantity_purchased) AS sold FROM {sales_items} si JOIN {sales} s ON s.sale_id = si.sale_id'
            . ' WHERE s.sale_status = 0 AND s.sale_time >= :since AND s.sale_time <= :now AND +si.item_location = :location GROUP BY si.item_id',
            ['since' => $now->modify('-' . $window . ' days')->format('Y-m-d H:i:s'), 'now' => $now->format('Y-m-d H:i:s'), 'location' => $location_id]
        ) as $row) {
            $out[(int) $row['item_id']] = max(0, (int) $row['sold']);
        }

        return $out;
    }

    /**
     * The supplier each item was last received from (a receiving with a supplier, not a return): SQLite gives the bare
     * column of the row holding MAX(), so supplier_id is the newest receiving's
     * @return array<int, int> item_id => supplier person_id
     */
    private function last_suppliers(): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT ri.item_id, r.supplier_id, MAX(r.receiving_id) AS newest FROM {receivings_items} ri JOIN {receivings} r ON r.receiving_id = ri.receiving_id'
            . ' WHERE r.supplier_id IS NOT NULL AND ri.quantity_purchased > 0 GROUP BY ri.item_id'
        ) as $row) {
            $out[(int) $row['item_id']] = (int) $row['supplier_id'];
        }

        return $out;
    }

    /** @return array<int, string> the suppliers not deleted: person_id => company name */
    public function live_suppliers(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT s.person_id, s.company_name, p.first_name, p.last_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 ORDER BY s.company_name COLLATE NOCASE, s.person_id') as $row) {
            $name = trim((string) $row['company_name']);
            $out[(int) $row['person_id']] = $name !== '' ? $name : trim($row['first_name'] . ' ' . $row['last_name']);
        }

        return $out;
    }
}

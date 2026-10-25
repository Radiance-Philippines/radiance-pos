<?php
require_once __DIR__ . '/Bir_period.php';

use Radiance\Money;

/**
 * The annual inventory list (RR V-1 Sec. 13 as RMC 57-2015 quotes it; the soft copy's columns are RMC 8-2023 Annex A
 * "For Retail / Manufacturing Industry"; #74): every stock item at every stock location, as of a day.
 *
 * The quantity as of the day is today's stock less every stock movement after it (the {inventory} ledger: sales,
 * receivings, Update Inventory), so a list made in January still shows December 31. Unit cost is the item's cost
 * price now (the shop keeps no cost per day: INTERPRETATION, DECISIONS.md); TOTAL COST = UNIT PRICE x QUANTITY, as the
 * annex's columns say. Every location is "O" (owned): radiance-pos records no consignment. Items that are not stock
 * (kits, services, "no stock" items) and quantities of 0 are left out; a negative stock is listed as it is and
 * counted on the page. An archived branch's stock still recorded is listed too, marked so (owner, 2026-10-26, #123:
 * "mark archive"), and in the totals: the list covers every unit the shop holds.
 */
final class Bir_inventory
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * @return list<array{item_id: int, code: string, name: string, location_id: int, location: string, archived: bool, quantity: int, unit: string, cost: int, total: int}>
     *   quantity in thousandths, cost and total in centavos; archived: the location is archived (#123)
     */
    public function rows(string $as_of, ?int $location = null): array
    {
        $params = [];
        // every location, an archived one too (#123): the stock it still holds is the shop's
        $where = 'it.deleted = 0 AND it.stock_type = 0 AND it.item_type NOT IN (1, 3)';
        if ($location !== null) {
            $where .= ' AND q.location_id = :location';
            $params['location'] = $location;
        }
        // the movements after the day, once per item and location (one pass over the ledger's date index)
        $later = [];
        foreach ($this->db->select(
            'SELECT trans_items, trans_location, SUM(trans_inventory) AS moved FROM {inventory} WHERE trans_date >= :after GROUP BY trans_items, trans_location',
            ['after' => Bir_period::next_day($as_of) . ' 00:00:00']
        ) as $m) {
            $later[(int) $m['trans_items'] . ':' . (int) $m['trans_location']] = (int) $m['moved'];
        }
        $rows = $this->db->select(
            'SELECT it.item_id, it.item_number, it.name, it.cost_price, it.pack_name, q.location_id, l.location_name, l.deleted AS archived, q.quantity
             FROM {item_quantities} q
             JOIN {items} it ON it.item_id = q.item_id
             JOIN {stock_locations} l ON l.location_id = q.location_id
             WHERE ' . $where . '
             ORDER BY it.name, it.item_id, q.location_id',
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $quantity = (int) $r['quantity'] - ($later[(int) $r['item_id'] . ':' . (int) $r['location_id']] ?? 0);
            if ($quantity === 0) {
                continue;
            }
            $cost = (int) $r['cost_price'];
            $out[] = [
                'item_id' => (int) $r['item_id'],
                'code' => trim((string) ($r['item_number'] ?? '')) !== '' ? trim((string) $r['item_number']) : (string) (int) $r['item_id'],
                'name' => (string) $r['name'],
                'location_id' => (int) $r['location_id'],
                'location' => (string) $r['location_name'],
                'archived' => (int) $r['archived'] !== 0,
                'quantity' => $quantity,
                'unit' => trim((string) ($r['pack_name'] ?? '')),
                'cost' => $cost,
                // thousandths x centavos, back to centavos
                'total' => Money::round_div($quantity * $cost, 1000),
            ];
        }

        return $out;
    }
}

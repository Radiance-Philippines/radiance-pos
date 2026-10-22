<?php
namespace RposBarcodes;

require_once __DIR__ . '/Sheet.php';
require_once __DIR__ . '/../../items/Item_store.php';
require_once __DIR__ . '/../../item_kits/Item_kit_rules.php';
require_once __DIR__ . '/../../item_kits/Item_kit_store.php';

use Radiance\Pos\Num;
use Radiance\Pos\Shop;

/**
 * The barcode sheet's reads and its one write (RadOSPOS Item::get_multiple_info, Item::save of item_number,
 * Item_kit::get_info + Item_kits::_add_totals_to_item_kit) on the shop's file.
 */
final class Store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db, private int $person_id)
    {
    }

    /**
     * Item::get_multiple_info($ids, $location): the items with a stock row at that location, in id order
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function items(array $ids, int $location): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || $location <= 0) {
            return [];
        }

        return $this->db->select(
            'SELECT items.* FROM {items} items JOIN {item_quantities} q ON q.item_id = items.item_id AND q.location_id = :location
             WHERE items.item_id IN (' . implode(',', $ids) . ') ORDER BY items.item_id',
            ['location' => $location]
        );
    }

    /**
     * Items::generate_barcodes, generate-if-empty: each item without an item number (null, '' or '0', PHP's empty())
     * gets the number its barcode carries (Sheet::generated_number). Written in batches (Db::in_batches: one
     * transaction per 200, then a pause), each one only if the item still has none and no other item has that number
     * (Item_store::barcode_taken, deleted items too, unless the shop allows duplicate barcodes). $rows get the number
     * either way, as RadOSPOS's sheet shows it.
     * @param list<array<string, mixed>> $rows
     * @return list<array{0: string, 1: string}> [name, number] of the items whose number was not saved (taken)
     */
    public function give_numbers(array &$rows, array $config): array
    {
        $wanted = [];
        foreach ($rows as $i => $row) {
            $number = Sheet::generated_number(['item_id' => (string) $row['item_id'], 'item_number' => $row['item_number']], $config);
            if ($number !== null) {
                $wanted[] = ['index' => $i, 'item_id' => (int) $row['item_id'], 'number' => $number];
            }
        }
        if ($wanted === []) {
            return [];
        }
        $not_saved = [];
        $items = new \Item_store($this->db, $this->person_id);
        $this->db->in_batches($wanted, function (object $db, array $want) use (&$rows, &$not_saved, $items): void {
            $current = $db->value('SELECT item_number FROM {items} WHERE item_id = :id', ['id' => $want['item_id']]);
            if (!Sheet::blank($current)) {
                $rows[$want['index']]['item_number'] = (string) $current; // given one meanwhile: that one stays

                return;
            }
            $rows[$want['index']]['item_number'] = $want['number'];
            if ($items->barcode_taken($want['number'], $want['item_id'])) {
                $not_saved[] = [(string) $rows[$want['index']]['name'], $want['number']];

                return;
            }
            $db->exec('UPDATE {items} SET item_number = :number WHERE item_id = :id', ['number' => $want['number'], 'id' => $want['item_id']]);
        });

        return $not_saved;
    }

    /**
     * Item_kits::generate_barcodes: each kit as a label row ("KIT <id>", its name, its total cost and price as the kits
     * list shows them), in the order asked; unknown ids left out
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function kits(array $ids, Shop $shop): array
    {
        $kits = new \Item_kit_store($this->db);
        $rows = [];
        foreach ($ids as $id) {
            $kit = $kits->kit((int) $id);
            if ($kit === null) {
                continue;
            }
            $kit = $kits->with_totals([$kit], $shop->currency_decimals, $shop->scale)[0];
            $rows[] = [
                'item_id' => 'KIT ' . (int) $id,
                'item_number' => 'KIT ' . (int) $id,
                'name' => (string) $kit['name'],
                'cost_price' => $kit['total_cost_price'],
                'unit_price' => $kit['total_unit_price'],
            ];
        }

        return $rows;
    }

    /** An item row as a label row: prices as amounts (centavos to Num) */
    public static function item_label_row(array $row): array
    {
        return [
            'item_id' => (string) $row['item_id'],
            'item_number' => $row['item_number'] === null ? null : (string) $row['item_number'],
            'name' => (string) $row['name'],
            'category' => (string) $row['category'],
            'cost_price' => Num::scaled((int) $row['cost_price'], 2),
            'unit_price' => Num::scaled((int) $row['unit_price'], 2),
        ];
    }
}

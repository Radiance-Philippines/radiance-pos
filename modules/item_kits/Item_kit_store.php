<?php
/**
 * The Item Kits screen's reads and writes (RadOSPOS models/Item_kit.php, Item_kit_items.php) on the shop's file.
 * Saving a kit and its items is one Db::transaction() (OSPOS saved the kit, then its items in a second transaction,
 * so a failed item list left the kit saved). Deleting deletes the kits; their item rows go with them (the foreign
 * key's ON DELETE CASCADE), the Kit Item (an item) stays, as in OSPOS.
 *
 * The form reads only the kit's own items (Item_kit_items::get_info also took the items of any kit whose kit number
 * was this kit's id, so saving such a kit copied them into it).
 */
final class Item_kit_store
{
    public function __construct(private object $db)
    {
    }

    /** Item_kit::get_info(): the kit with its Kit Item's name (item_name) */
    public function kit(int $item_kit_id): ?array
    {
        return $this->db->row(
            'SELECT k.*, i.name AS item_name FROM {item_kits} k LEFT JOIN {items} i ON i.item_id = k.item_id WHERE k.item_kit_id = :id',
            ['id' => $item_kit_id]
        );
    }

    /** The kit's items in kit_sequence order (as they were saved for equal sequences), with each item's name */
    public function items(int $item_kit_id): array
    {
        return $this->db->select(
            'SELECT k.item_id, k.quantity, k.kit_sequence, i.name, i.cost_price, i.unit_price, i.stock_type, i.item_type
             FROM {item_kit_items} k JOIN {items} i ON i.item_id = k.item_id
             WHERE k.item_kit_id = :id ORDER BY k.kit_sequence ASC, k.rowid ASC',
            ['id' => $item_kit_id]
        );
    }

    /** Item::get_info() for the rules: the item, deleted or not */
    public function item(int $item_id): ?array
    {
        return $this->db->row('SELECT item_id, name, item_type, deleted, unit_price, cost_price, stock_type FROM {items} WHERE item_id = :id', ['id' => $item_id]);
    }

    /**
     * Item_kit::item_number_exists(): another kit already has this number (compared as the shop's MySQL did: letter
     * case and trailing spaces do not count)
     */
    public function number_taken(string $number, ?int $except_kit_id): bool
    {
        return $this->db->value(
            'SELECT 1 FROM {item_kits} WHERE RTRIM(item_kit_number) = RTRIM(:n) COLLATE NOCASE' . ($except_kit_id !== null ? ' AND item_kit_id != :id' : '') . ' LIMIT 1',
            ['n' => $number] + ($except_kit_id !== null ? ['id' => $except_kit_id] : [])
        ) !== null;
    }

    /**
     * Item_kit::save + Item_kit_items::save: the kit (new when $item_kit_id is null), then its items replaced by the
     * posted ones, in their order
     * @param array<string, mixed> $kit
     * @param list<array{item_id: int, quantity: int, kit_sequence: int}> $items
     */
    public function save(?int $item_kit_id, array $kit, array $items): int
    {
        return $this->db->transaction(function ($db) use ($item_kit_id, $kit, $items): int {
            if ($item_kit_id !== null && $db->value('SELECT 1 FROM {item_kits} WHERE item_kit_id = :id', ['id' => $item_kit_id]) !== null) {
                $db->update('item_kits', $kit, 'item_kit_id = :id', ['id' => $item_kit_id]);
            } else {
                $item_kit_id = $db->insert('item_kits', $kit);
            }
            $db->exec('DELETE FROM {item_kit_items} WHERE item_kit_id = :id', ['id' => $item_kit_id]);
            foreach ($items as $item) {
                $db->insert('item_kit_items', ['item_kit_id' => $item_kit_id, 'item_id' => $item['item_id'], 'quantity' => $item['quantity'], 'kit_sequence' => $item['kit_sequence']]);
            }

            return $item_kit_id;
        });
    }

    /** Item_kit::delete_list: the kits (and, by the foreign key, their item rows) */
    public function delete(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return 0;
        }

        return $this->db->transaction(fn ($db): int => $db->exec('DELETE FROM {item_kits} WHERE item_kit_id IN (' . implode(',', $ids) . ')'));
    }

    /**
     * The list's totals for a page of kits (Item_kits::search → _add_totals_to_item_kit): one query for the items of
     * every kit on the page, one for their Kit Items
     * @param list<array<string, mixed>> $kits
     * @return list<array<string, mixed>> the rows with total_cost_price and total_unit_price (Num)
     */
    public function with_totals(array $kits, int $currency_decimals, int $scale): array
    {
        if ($kits === []) {
            return [];
        }
        $kit_ids = implode(',', array_map(static fn (array $k): int => (int) $k['item_kit_id'], $kits));
        $components = [];
        foreach ($this->db->select(
            'SELECT k.item_kit_id, k.quantity, i.cost_price, i.unit_price, i.stock_type
             FROM {item_kit_items} k JOIN {items} i ON i.item_id = k.item_id
             WHERE k.item_kit_id IN (' . $kit_ids . ') ORDER BY k.item_kit_id, k.kit_sequence, k.rowid'
        ) as $row) {
            $components[(int) $row['item_kit_id']][] = $row;
        }
        $item_ids = array_values(array_unique(array_map(static fn (array $k): int => (int) $k['item_id'], $kits)));
        $kit_items = [];
        foreach ($this->db->select('SELECT item_id, unit_price FROM {items} WHERE item_id IN (' . implode(',', $item_ids) . ')') as $row) {
            $kit_items[(int) $row['item_id']] = $row;
        }
        foreach ($kits as &$kit) {
            $totals = Item_kit_rules::totals($kit_items[(int) $kit['item_id']] ?? null, $components[(int) $kit['item_kit_id']] ?? [], $kit, $currency_decimals, $scale);
            $kit['total_cost_price'] = $totals['cost'];
            $kit['total_unit_price'] = $totals['unit'];
        }

        return $kits;
    }

    /**
     * Item::get_search_suggestions($term, unique): standard and amount-entry items that are not deleted, by name, then
     * by item number; each labelled with the shop's suggestion columns (get_search_suggestion_label)
     * @param list<string> $columns suggestions_first/second/third_column (blank ones left out)
     * @return list<array{value: int, label: string}>
     */
    public function item_suggestions(string $term, array $columns, bool $multi_pack, callable $money): array
    {
        $allowed = \Radiance\Pos\Schema::table('items')['columns'];
        $columns = array_values(array_filter($columns, static fn (string $c): bool => $c !== '' && isset($allowed[$c])));
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
        $out = [];
        foreach (['name', 'item_number'] as $field) {
            foreach ($this->db->select("SELECT * FROM {items} WHERE deleted = 0 AND item_type IN (0, 2) AND `$field` LIKE :t ESCAPE '!' ORDER BY `$field` ASC, item_id ASC LIMIT 26", ['t' => $like]) as $row) {
                $out[] = ['value' => (int) $row['item_id'], 'label' => self::label($row, $columns, $multi_pack, $money)];
            }
        }

        return array_values(array_unique(array_slice($out, 0, 25), SORT_REGULAR));
    }

    /**
     * Item::get_kit_search_suggestions($term, unique): kit-type items that are not deleted, by name (labelled with the
     * name), then by item number (labelled with the number)
     * @return list<array{value: int, label: string}>
     */
    public function kit_item_suggestions(string $term): array
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
        $out = [];
        foreach (['name', 'item_number'] as $field) {
            foreach ($this->db->select("SELECT item_id, `$field` AS label FROM {items} WHERE deleted = 0 AND item_type = 1 AND `$field` LIKE :t ESCAPE '!' ORDER BY `$field` ASC, item_id ASC LIMIT 26", ['t' => $like]) as $row) {
                $out[] = ['value' => (int) $row['item_id'], 'label' => (string) $row['label']];
            }
        }

        return array_values(array_unique(array_slice($out, 0, 25), SORT_REGULAR));
    }

    /**
     * Item::get_search_suggestion_label(): the shop's columns joined with " | ", the price as money; with several
     * packs (multi_pack_enabled) the name is followed by its pack name and prices stay plain (append_label)
     */
    private static function label(array $row, array $columns, bool $multi_pack, callable $money): string
    {
        $parts = [];
        foreach ($columns as $i => $column) {
            if ($multi_pack) {
                $parts[] = $column === 'name' ? $row['name'] . ' | ' . $row['pack_name'] : self::plain($column, $row[$column]);
            } else {
                $parts[] = $i > 0 && $column === 'unit_price' ? $money((int) $row[$column]) : self::plain($column, $row[$column]);
            }
        }

        return implode(' | ', $parts);
    }

    /** A column as OSPOS printed the raw value (decimals as MySQL shows them) */
    private static function plain(string $column, mixed $value): string
    {
        return \Radiance\Pos\Schema::text('items', $column, $value) ?? '';
    }
}

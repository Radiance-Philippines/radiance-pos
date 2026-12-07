<?php
require_once __DIR__ . '/Stock_reasons.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_links.php';

/**
 * The item writes (the item, its stock, quantities, ledger, taxes, attributes and notices), each inside one Db::transaction() (the write lock first, all or nothing), and the
 * bulk delete through Db::in_batches(). Times are written explicitly in the shop's time zone (SQLite's
 * CURRENT_TIMESTAMP is UTC; the shops' records are in local time).
 */
final class Item_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db, private int $person_id)
    {
    }

    /** @return array<string, mixed>|null the item's row */
    public function item(int $item_id): ?array
    {
        return $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $item_id]);
    }

    /** @return array<int, int> location => quantity (thousandths) */
    public function quantities(int $item_id): array
    {
        $rows = $this->db->select('SELECT location_id, quantity FROM {item_quantities} WHERE item_id = :id', ['id' => $item_id]);

        return array_map('intval', array_column($rows, 'quantity', 'location_id'));
    }

    /** How many stock moves the item has at the location (the stock card's pages, #119) */
    public function moves_count(int $item_id, int $location_id): int
    {
        // '+': the item's index finds the moves, the location only filters (by inventory__trans_location SQLite would
        // count through a third of every move ever made)
        return (int) $this->db->value('SELECT COUNT(*) FROM {inventory} i WHERE i.trans_items = :id AND +i.trans_location = :loc', ['id' => $item_id, 'loc' => $location_id]);
    }

    /**
     * The stock card's moves of the item at the location, newest first (migrations/0011's index reads
     * them in it): $limit of them from $offset (a page, #119), every one with $limit 0
     * @return list<array{trans_date: string, trans_inventory: int, trans_comment: string, trans_user: int, first_name: ?string, last_name: ?string}>
     */
    public function moves(int $item_id, int $location_id, int $limit = 0, int $offset = 0): array
    {
        return $this->db->select(
            'SELECT i.trans_date, i.trans_inventory, i.trans_comment, i.trans_user, p.first_name, p.last_name
             FROM {inventory} i LEFT JOIN {people} p ON p.person_id = i.trans_user
             WHERE i.trans_items = :id AND +i.trans_location = :loc
             ORDER BY i.trans_date DESC, i.trans_id DESC' . ($limit > 0 ? ' LIMIT ' . $limit . ' OFFSET ' . max(0, $offset) : ''),
            ['id' => $item_id, 'loc' => $location_id]
        );
    }

    /** Item::item_number_exists: any other item (deleted ones too) with this barcode, unless the shop allows duplicates */
    public function barcode_taken(string $item_number, ?int $item_id): bool
    {
        if (\Radiance\AppConfig::enabled('allow_duplicate_barcodes')) {
            return false;
        }

        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {items} WHERE item_number = :number' . ($item_id !== null ? ' AND item_id != :id' : ''),
            ['number' => $item_number] + ($item_id !== null ? ['id' => $item_id] : [])
        ) > 0;
    }

    /**
     * Save the item form (Items::save). $parsed is Item_rules::parse_item()'s result without errors.
     * @param array{item: array<string, mixed>, quantities: array<int, int>, taxes: list<array{name: string, percent: int}>} $parsed
     * @param array<int, string> $locations the person's stock locations (id => name)
     * @param array<int, array{type: string, value: string, attribute_id: int|null}>|null $attributes definition => posted
     *   value; null: the item's attributes are left as they are (attributes hidden, #155)
     * @param array{destination_tax: bool, comment: string, picture: string|null, remove_picture: bool} $options
     * @return int the item id
     */
    public function save(?int $item_id, array $parsed, array $locations, ?array $attributes, array $options): int
    {
        return $this->db->transaction(function (object $db) use ($item_id, $parsed, $locations, $attributes, $options): int {
            $item = $parsed['item'];
            $existing = $item_id !== null ? $this->item($item_id) : null;
            $now = date('Y-m-d H:i:s');
            if ($options['picture'] !== null) {
                $item['pic_filename'] = $options['picture'];
            } elseif ($options['remove_picture']) {
                $item['pic_filename'] = null;
            }

            // C-025: a new retail price is announced to everyone with a stock location (before the save)
            if ($existing !== null && (int) $existing['unit_price'] !== (int) $item['unit_price']) {
                $notice = Item_rules::srp_notice($item_id, $item['name'], \Radiance\Money::format((int) $existing['unit_price']), \Radiance\Money::format((int) $item['unit_price']));
                $this->notice($item_id, $notice, -1, $now);
            }

            $new_item = $existing === null;
            if ($new_item) {
                \Radiance\Plan::check($db, 'items'); // the free plan's 300 items (core/Plan, owner 2026-12-07): a new one is refused
                $item += ['low_sell_item_id' => 0];
                $item_id = $db->insert('items', $item);
                if (!array_key_exists('low_sell_item_id', $parsed['item'])) {
                    // Item::save: a new item sells from its own stock (low_sell_item_id = -1 becomes its id)
                    $db->update('items', ['low_sell_item_id' => $item_id], 'item_id = :id', ['id' => $item_id]);
                }
            } else {
                if (!array_key_exists('low_sell_item_id', $item)) {
                    $item['low_sell_item_id'] = $item_id; // Items::save: no low sell item posted = the item itself
                }
                $db->update('items', $item, 'item_id = :id', ['id' => $item_id]);
            }

            if (!$options['destination_tax']) {
                // Item_taxes::save: the item's taxes are replaced by the posted ones
                $db->exec('DELETE FROM {items_taxes} WHERE item_id = :id', ['id' => $item_id]);
                $seen = [];
                foreach ($parsed['taxes'] as $tax) {
                    $key = $tax['name'] . '|' . $tax['percent'];
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $db->insert('items_taxes', ['item_id' => $item_id, 'name' => $tax['name'], 'percent' => $tax['percent']]);
                    }
                }
            }

            // the quantity at each location: changed ones (and all of a new item) get an inventory row
            $current = $new_item ? [] : $this->quantities($item_id);
            foreach (Item_rules::quantity_changes($current, $parsed['quantities'], $new_item) as $location_id => $change) {
                $this->set_quantity($item_id, $location_id, $change['new']);
                $db->insert('inventory', [
                    'trans_date' => $now,
                    'trans_items' => $item_id,
                    'trans_user' => $this->person_id,
                    'trans_location' => $location_id,
                    'trans_comment' => $options['comment'],
                    'trans_inventory' => $change['change'],
                ]);
                // C-026
                $notice = Item_rules::inventory_notice($item_id, $item['name'], $change['old'], $change['change'], $change['new'], $locations[$location_id] ?? (string) $location_id, $options['comment']);
                $this->notice($item_id, $notice, $location_id, $now);
            }

            if ($attributes !== null) {
                $this->save_attributes($item_id, $attributes);
            }
            // the activity log (#97): a new item, or a change of its price or cost
            [$was, $now_is] = \Radiance\Activity::changed($existing, $item, ['unit_price', 'cost_price']);
            if ($new_item || $was !== []) {
                \Radiance\Activity::log($db, $new_item ? 'item.created' : 'item.price', 'items', $item_id, (string) $item['name'] . ($was !== [] && !$new_item ? ' · ' . implode('; ', array_map(static fn (string $k): string => $k . ': ' . \Radiance\Money::format((int) $was[$k]) . ' → ' . \Radiance\Money::format((int) $now_is[$k]), array_keys($was))) : ''), $new_item ? null : $was, $new_item ? array_intersect_key($item, array_flip(['name', 'item_number', 'unit_price', 'cost_price'])) : $now_is, $this->person_id);
            }

            return $item_id;
        });
    }

    /**
     * The inventory dialog (Items::save_inventory) and the phone's count: a row in {inventory} for the change, the
     * location's quantity moved by it, and the notice to that location's people. Every change states its reason (#199,
     * Stock_reasons): a code a person picks (with its remarks, needed for Other; a cut reason on a cut, Over on an add)
     * or the phone count's COUNT; the move's comment is "<reason>: <remarks>". Null, and nothing written, for a change
     * that is not a number or a reason that does not fit.
     * @return array{old: int, change: int, total: int}|null
     */
    public function adjust(int $item_id, int $location_id, string $change_text, string $reason, string $note = ''): ?array
    {
        return $this->db->transaction(function (object $db) use ($item_id, $location_id, $change_text, $reason, $note): ?array {
            $item = $this->item($item_id);
            if ($item === null) {
                return null;
            }
            $old = (int) ($db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :id AND location_id = :loc', ['id' => $item_id, 'loc' => $location_id]) ?? 0);
            $adjust = Item_rules::adjust($old, $change_text);
            if ($adjust === null || $reason === Stock_reasons::IMPORT || $reason === Stock_reasons::NEW_ITEM
                || Stock_reasons::problem($reason, $note, $adjust['change'], true) !== null) {
                return null;
            }
            $comment = Stock_reasons::comment($reason, $note);
            $now = date('Y-m-d H:i:s');
            $db->insert('inventory', [
                'trans_date' => $now,
                'trans_items' => $item_id,
                'trans_user' => $this->person_id,
                'trans_location' => $location_id,
                'trans_comment' => $comment,
                'trans_inventory' => $adjust['change'],
            ]);
            $this->set_quantity($item_id, $location_id, $adjust['total']);
            $this->notice($item_id, Item_rules::inventory_notice($item_id, (string) $item['name'], $old, $adjust['change'], $adjust['total'], null, $comment), $location_id, $now);
            \Radiance\Activity::log($db, 'item.stock', 'items', $item_id, (string) $item['name'] . ' · ' . \Radiance\Money::format_quantity($old) . ' → ' . \Radiance\Money::format_quantity($adjust['total']) . ($comment !== '' ? ' · ' . $comment : ''), ['quantity' => $old, 'location_id' => $location_id], ['quantity' => $adjust['total'], 'change' => $adjust['change'], 'comment' => $comment], $this->person_id);

            return ['old' => $old, 'change' => $adjust['change'], 'total' => $adjust['total']];
        });
    }

    /**
     * Delete items (Item::delete_list): deleted = 1, every quantity 0, and each location's inventory put back to zero
     * with a row worded $comment. In batches (Db::in_batches): a long selection never holds a cashier's sale.
     * @param list<int> $item_ids
     * @return int items deleted
     */
    /**
     * The ticked archived items back to Active (the list's Restore): how many. Their stock stays as Delete left it (0 at
     * every location, with its inventory rows) until it is received or counted again
     */
    public function restore(array $item_ids): int
    {
        // the free plan's 300 items: archived ones come back only while they fit (core/Plan)
        if (\Radiance\Plan::free()) {
            $back = (int) $this->db->value('SELECT COUNT(*) FROM {items} WHERE deleted = 1 AND item_id IN (' . implode(',', array_map('intval', $item_ids)) . ')');
            \Radiance\Plan::check($this->db, 'items', $back);
        }
        \Radiance\Activity::log($this->db, 'item.restored', 'items', count($item_ids) === 1 ? (string) $item_ids[0] : '', (string) count($item_ids), null, ['item_ids' => array_values($item_ids)]);

        return $this->db->in_batches($item_ids, function (object $db, int $item_id): void {
            $db->exec('UPDATE {items} SET deleted = 0 WHERE item_id = :id AND deleted = 1', ['id' => $item_id]);
        });
    }

    public function delete(array $item_ids, string $comment): int
    {
        $now = date('Y-m-d H:i:s');

        \Radiance\Activity::log($this->db, 'item.deleted', 'items', count($item_ids) === 1 ? (string) $item_ids[0] : '', count($item_ids) . ' · ' . $comment, null, ['item_ids' => array_slice(array_values($item_ids), 0, 1000)], $this->person_id);

        return $this->db->in_batches($item_ids, function (object $db, int $item_id) use ($comment, $now): void {
            $db->exec('UPDATE {item_quantities} SET quantity = 0 WHERE item_id = :id', ['id' => $item_id]);
            $db->exec('UPDATE {items} SET deleted = 1 WHERE item_id = :id', ['id' => $item_id]);
            $sums = [];
            foreach ($db->select('SELECT trans_location, SUM(trans_inventory) AS total FROM {inventory} WHERE trans_items = :id GROUP BY trans_location', ['id' => $item_id]) as $row) {
                $sums[(int) $row['trans_location']] = (int) $row['total'];
            }
            foreach (Item_rules::delete_resets($sums) as $location_id => $reset) {
                $db->insert('inventory', [
                    'trans_date' => $now,
                    'trans_items' => $item_id,
                    'trans_user' => $this->person_id,
                    'trans_location' => $location_id,
                    'trans_comment' => $comment,
                    'trans_inventory' => $reset,
                ]);
            }
        });
    }

    /**
     * Bulk edit (Item::update_multiple + Item_taxes::save_multiple): the same changes on every item, in batches
     * (Db::in_batches). $taxes null leaves the taxes alone; a list replaces each item's taxes.
     * @param list<int> $item_ids
     * @param array<string, mixed> $changes columns checked by Item_rules::parse_bulk
     * @param list<array{name: string, percent: int}>|null $taxes
     * @return int items updated
     */
    public function bulk_update(array $item_ids, array $changes, ?array $taxes): int
    {
        \Radiance\Activity::log($this->db, 'item.bulk', 'items', '', count($item_ids) . ' · ' . implode(', ', array_keys($changes)) . ($taxes !== null ? ($changes !== [] ? ', ' : '') . 'taxes' : ''), null, ['item_ids' => array_slice(array_values($item_ids), 0, 1000), 'changes' => $changes, 'taxes' => $taxes], $this->person_id);

        return $this->db->in_batches($item_ids, function (object $db, int $item_id) use ($changes, $taxes): void {
            if ($changes !== []) {
                $db->update('items', $changes, 'item_id = :id', ['id' => $item_id]);
            }
            if ($taxes !== null) {
                $db->exec('DELETE FROM {items_taxes} WHERE item_id = :id', ['id' => $item_id]);
                $seen = [];
                foreach ($taxes as $tax) {
                    if (!isset($seen[$tax['name'] . '|' . $tax['percent']])) {
                        $seen[$tax['name'] . '|' . $tax['percent']] = true;
                        $db->insert('items_taxes', ['item_id' => $item_id, 'name' => $tax['name'], 'percent' => $tax['percent']]);
                    }
                }
            }
        });
    }

    /**
     * Write the rows Item_import::check() accepted (Items::import_csv_file's save, save_tax_data,
     * save_inventory_quantities, save_attribute_data), in batches (Db::in_batches). Each stock move's comment is the
     * reason Import with $comment as its remarks ("Import: Quantity Imported from CSV", #199)
     * @param list<array{item_id: int|null, item: array<string, mixed>, taxes: list<array{name: string, percent: int}>, quantities: array<int, int|null>, attributes: array<int, array{type: string, value: string|int, attribute_id: int|null}>}> $rows
     * @return int rows written
     */
    public function import(array $rows, string $comment): int
    {
        // the free plan's 300 items: an import that would pass them writes nothing at all (core/Plan)
        \Radiance\Plan::check($this->db, 'items', count(array_filter($rows, static fn (array $r): bool => $r['item_id'] === null)));
        $now = date('Y-m-d H:i:s');
        $comment = Stock_reasons::comment(Stock_reasons::IMPORT, $comment);
        \Radiance\Activity::log($this->db, 'item.import', 'items', '', count($rows) . ' · ' . $comment, null, ['new' => count(array_filter($rows, static fn (array $r): bool => $r['item_id'] === null)), 'updated' => count(array_filter($rows, static fn (array $r): bool => $r['item_id'] !== null))], $this->person_id);

        return $this->db->in_batches($rows, function (object $db, array $row) use ($comment, $now): void {
            $item_id = $row['item_id'];
            if ($item_id === null) {
                $item_id = $db->insert('items', $row['item']);
            } elseif ($row['item'] !== []) {
                $db->update('items', $row['item'], 'item_id = :id', ['id' => $item_id]);
            }
            // save_tax_data: the row's taxes replace the item's (none = none)
            $db->exec('DELETE FROM {items_taxes} WHERE item_id = :id', ['id' => $item_id]);
            $seen = [];
            foreach ($row['taxes'] as $tax) {
                if (!isset($seen[$tax['name'] . '|' . $tax['percent']])) {
                    $seen[$tax['name'] . '|' . $tax['percent']] = true;
                    $db->insert('items_taxes', ['item_id' => $item_id, 'name' => $tax['name'], 'percent' => $tax['percent']]);
                }
            }
            $current = $row['item_id'] === null ? [] : $this->quantities($item_id);
            foreach ($row['quantities'] as $location_id => $quantity) {
                if ($quantity === null) {
                    continue; // an update with that location left blank
                }
                $old = $current[$location_id] ?? 0;
                if ($row['item_id'] !== null && $old === $quantity) {
                    continue;
                }
                $this->set_quantity($item_id, $location_id, $quantity);
                $db->insert('inventory', [
                    'trans_date' => $now,
                    'trans_items' => $item_id,
                    'trans_user' => $this->person_id,
                    'trans_location' => $location_id,
                    'trans_comment' => $comment,
                    'trans_inventory' => $quantity - $old,
                ]);
            }
            foreach ($row['attributes'] as $definition_id => $attribute) {
                $db->exec('DELETE FROM {attribute_links} WHERE item_id = :id AND definition_id = :d AND sale_id IS NULL AND receiving_id IS NULL', ['id' => $item_id, 'd' => $definition_id]);
                $attribute_id = $attribute['attribute_id'];
                if ($attribute['type'] !== 'DROPDOWN') {
                    $column = match ($attribute['type']) {
                        'DATE' => 'attribute_date',
                        'DECIMAL' => 'attribute_decimal',
                        default => 'attribute_value',
                    };
                    $found = $db->value('SELECT attribute_id FROM {attribute_values} WHERE ' . $column . ' = :v ORDER BY attribute_id LIMIT 1', ['v' => $attribute['value']]);
                    $attribute_id = $found !== null ? (int) $found : $db->insert('attribute_values', [$column => $attribute['value']]);
                }
                $db->insert('attribute_links', ['attribute_id' => $attribute_id, 'item_id' => $item_id, 'definition_id' => $definition_id]);
            }
        });
    }

    /**
     * A new retail price announced to everyone with a stock location, as saving the form does (C-025): the VAT-exempt
     * button's lower price (#101, Vat_exempt_store). Inside the caller's transaction.
     */
    public function announce_price(int $item_id, string $name, int $old_price, int $new_price, string $now): void
    {
        $this->notice($item_id, Item_rules::srp_notice($item_id, $name, \Radiance\Money::format($old_price), \Radiance\Money::format($new_price)), -1, $now);
    }

    /** Item_quantity::save: insert or update one location's quantity */
    private function set_quantity(int $item_id, int $location_id, int $quantity): void
    {
        $changed = $this->db->exec('UPDATE {item_quantities} SET quantity = :q WHERE item_id = :id AND location_id = :loc', ['q' => $quantity, 'id' => $item_id, 'loc' => $location_id]);
        if ($changed === 0) {
            $this->db->insert('item_quantities', ['item_id' => $item_id, 'location_id' => $location_id, 'quantity' => $quantity]);
        }
    }

    /**
     * Notice::save + sync_persons_with_notice for the people with that location (Employee::get_employees_with_access_to_location:
     * a sales or items permission on it; -1 = any location). The notice carries its item (#207, Notice_links).
     * @param array{title: string, message: string} $notice
     */
    private function notice(int $item_id, array $notice, int $location_id, string $now): void
    {
        $notice_id = $this->db->insert('notices', [
            'category' => 'UPDATE',
            'title' => $notice['title'],
            'message' => $notice['message'],
            'author_id' => $this->person_id,
            'stock_location' => $location_id,
            'created_at' => $now,
            'updated_at' => $now,
        ] + Notice_links::target('items', $item_id));
        // only people who are there: a shop's grants can name a person gone from people (an orphan in old records), and a
        // notice for them broke the whole save (notice_persons -> people; LR Pharmacy, 2026-10-24: "cannot update quantity", #56)
        $people = $this->db->select(
            'SELECT g.person_id FROM {grants} g JOIN {permissions} perm ON g.permission_id = perm.permission_id'
            . ' JOIN {stock_locations} sl ON perm.location_id = sl.location_id'
            . ' JOIN {people} pp ON pp.person_id = g.person_id'
            // an archived location's people (#123: their grants are kept, for its reports) are not its staff any more
            . " WHERE perm.module_id IN ('sales', 'items') AND sl.deleted = 0" . ($location_id !== -1 ? ' AND sl.location_id = :loc' : '')
            . ' GROUP BY g.person_id',
            $location_id !== -1 ? ['loc' => $location_id] : []
        );
        foreach ($people as $person) {
            $this->db->insert('notice_persons', ['notice_id' => $notice_id, 'person_id' => (int) $person['person_id']]);
        }
        // live: the board and the Notice badge of these people update at once (core/Events, #31)
        \Radiance\Events::emit_with_badges($this->db, array_column($people, 'person_id'), 'notice', ['notice_id' => $notice_id, 'title' => \Radiance\Events::plain($notice['title']), 'new' => true], $now);
    }

    /**
     * Items::save's attributes: the item's own links are replaced by the posted ones; a typed value is found among the
     * stored values (Attribute::value_exists) or added, a dropdown links the chosen value
     * @param array<int, array{type: string, value: string, attribute_id: int|null}> $attributes
     */
    private function save_attributes(int $item_id, array $attributes): void
    {
        $this->db->exec('DELETE FROM {attribute_links} WHERE item_id = :id AND sale_id IS NULL AND receiving_id IS NULL', ['id' => $item_id]);
        foreach ($attributes as $definition_id => $attribute) {
            $attribute_id = $attribute['attribute_id'];
            if ($attribute['type'] !== 'DROPDOWN') {
                $column = match ($attribute['type']) {
                    'DATE' => 'attribute_date',
                    'DECIMAL' => 'attribute_decimal',
                    default => 'attribute_value',
                };
                $value = $attribute['type'] === 'DECIMAL' ? (int) $attribute['value'] : $attribute['value'];
                $found = $this->db->value('SELECT attribute_id FROM {attribute_values} WHERE ' . $column . ' = :v ORDER BY attribute_id LIMIT 1', ['v' => $value]);
                $attribute_id = $found !== null ? (int) $found : $this->db->insert('attribute_values', [$column => $value]);
            }
            if ($attribute_id === null) {
                continue;
            }
            $this->db->insert('attribute_links', ['attribute_id' => $attribute_id, 'item_id' => $item_id, 'definition_id' => $definition_id]);
        }
    }
}

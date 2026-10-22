<?php
/**
 * The Attributes screen's reads and writes (RadOSPOS models/Attribute.php) on the shop's file, in the shape the item
 * form (modules/items) reads: a definition in {attribute_definitions}; a dropdown's choices are {attribute_links}
 * rows with no item (item_id, sale_id and receiving_id NULL); an item's value is a link with its item_id; a value
 * itself is one {attribute_values} row (attribute_value / attribute_date / attribute_decimal), shared by every link
 * that has the same value. Each write is one Db::transaction().
 *
 * Fixed on purpose (data integrity, DECISIONS.md "fixed outright"):
 * - removing a dropdown choice removes that dropdown's choice and the items' links to it, and the value row only when
 *   nothing links to it any more. OSPOS deleted the value row itself (Attribute::delete_value), which (ON DELETE
 *   CASCADE) also wiped the same text from every other attribute of every item and from past sales and receivings;
 * - a type change converts the item values only when EVERY one of them converts (OSPOS looked only at the last value,
 *   and a text that was not a date in the shop's format stopped the page with an error), and only the items' current
 *   values (a sale's or receiving's own copy keeps what was sold); a value row is removed only when no link uses it
 *   (OSPOS's NOT IN missed them all as soon as one link had no value);
 * - the checkbox conversion's test is written with OR (C-027: the 2024 reformat wrote "||", which SQLite reads as
 *   joining two strings).
 */
final class Attribute_store
{
    /** RadOSPOS's answer to a change from DROPDOWN to TEXT: refused (Attribute::convert_definition_data returned false) */
    public const DROPDOWN_TO_TEXT_REFUSED = true;

    public function __construct(private object $db)
    {
    }

    /** Attribute::get_info(): the definition with its group's name (definition_group) */
    public function definition(int $definition_id): ?array
    {
        return $this->db->row(
            'SELECT d.*, p.definition_name AS definition_group FROM {attribute_definitions} d
             LEFT JOIN {attribute_definitions} p ON p.definition_id = d.definition_fk WHERE d.definition_id = :id',
            ['id' => $definition_id]
        );
    }

    /**
     * Attribute::get_definitions_by_type(GROUP, $definition_id): the groups a definition may join: not deleted, not in
     * a group themselves, not the definition itself (the category dropdown excludes none), in id order
     * @return array<int, string>
     */
    public function groups(int $definition_id): array
    {
        $rows = $this->db->select(
            "SELECT definition_id, definition_name FROM {attribute_definitions}
             WHERE definition_type = 'GROUP' AND deleted = 0 AND definition_fk IS NULL" . ($definition_id !== Attribute_rules::CATEGORY_DEFINITION_ID ? ' AND definition_id != :id' : '') . ' ORDER BY definition_id',
            $definition_id !== Attribute_rules::CATEGORY_DEFINITION_ID ? ['id' => $definition_id] : []
        );

        return array_map('strval', array_column($rows, 'definition_name', 'definition_id'));
    }

    /**
     * Attribute::get_definition_values(): a dropdown's choices (links with no item), by value
     * @return array<int, string> attribute_id => value
     */
    public function values(int $definition_id): array
    {
        $rows = $this->db->select(
            'SELECT v.attribute_id, v.attribute_value FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id
             WHERE l.item_id IS NULL AND l.sale_id IS NULL AND l.receiving_id IS NULL AND l.definition_id = :d ORDER BY v.attribute_value ASC, v.attribute_id ASC',
            ['d' => $definition_id]
        );

        return array_map('strval', array_column($rows, 'attribute_value', 'attribute_id'));
    }

    /**
     * Attribute::save_definition (+ save_value for a new dropdown's values): a new definition, or the changes to one,
     * with its item values converted when its type changes
     * @param array{definition_name: string, definition_type: string, definition_unit: string|null, definition_flags: int, definition_fk: int|null} $definition
     * @param list<string> $values
     * @return int|null the definition's id, or null when the item values cannot be converted to the new type (nothing saved)
     */
    public function save(?int $definition_id, array $definition, array $values, string $date_format): ?int
    {
        return $this->db->transaction(function ($db) use ($definition_id, $definition, $values, $date_format): ?int {
            if ($definition_id === null) {
                $id = $db->insert('attribute_definitions', $definition + ['deleted' => 0]);
                foreach ($values as $value) {
                    $this->link_value($id, $value);
                }

                return $id;
            }
            $from = strtoupper((string) $db->value('SELECT definition_type FROM {attribute_definitions} WHERE definition_id = :id', ['id' => $definition_id]));
            $db->update('attribute_definitions', $definition, 'definition_id = :id', ['id' => $definition_id]);
            if ($from !== $definition['definition_type'] && !$this->convert($definition_id, $from, $definition['definition_type'], $date_format)) {
                throw new Attribute_not_converted();
            }

            return $definition_id;
        });
    }

    /** Attribute::save_value for a dropdown (attributes/save_attribute_value): the value, linked once */
    public function add_value(int $definition_id, string $value): void
    {
        $this->db->transaction(function () use ($definition_id, $value): void {
            $this->link_value($definition_id, $value);
        });
    }

    /**
     * attributes/delete_attribute_value: the dropdown's choice of that value and the items' links to it (compared as
     * the shop's MySQL did: letter case does not count), the value row when nothing else links to it
     */
    public function remove_value(int $definition_id, string $value): void
    {
        $this->db->transaction(function ($db) use ($definition_id, $value): void {
            $ids = array_map('intval', array_column($db->select(
                'SELECT DISTINCT l.attribute_id FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id
                 WHERE l.definition_id = :d AND v.attribute_value = :v',
                ['d' => $definition_id, 'v' => $value]
            ), 'attribute_id'));
            if ($ids === []) {
                return;
            }
            $in = implode(',', $ids);
            $db->exec('DELETE FROM {attribute_links} WHERE definition_id = :d AND sale_id IS NULL AND receiving_id IS NULL AND attribute_id IN (' . $in . ')', ['d' => $definition_id]);
            $db->exec('DELETE FROM {attribute_values} WHERE attribute_id IN (' . $in . ') AND NOT EXISTS (SELECT 1 FROM {attribute_links} l WHERE l.attribute_id = {attribute_values}.attribute_id)');
        });
    }

    /** Attribute::delete_definition_list: marked deleted */
    public function delete(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id !== 0));
        if ($ids === []) {
            return 0;
        }

        return $this->db->transaction(fn ($db): int => $db->exec('UPDATE {attribute_definitions} SET deleted = 1 WHERE definition_id IN (' . implode(',', $ids) . ')'));
    }

    /**
     * Attribute::get_suggestions(): the values of a definition (not deleted) that hold the term, by value
     * @return list<array{value: int, label: string}>
     */
    public function suggestions(int $definition_id, string $term): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT v.attribute_value, v.attribute_id FROM {attribute_definitions} d
             JOIN {attribute_links} l ON l.definition_id = d.definition_id JOIN {attribute_values} v ON v.attribute_id = l.attribute_id
             WHERE v.attribute_value LIKE :t ESCAPE '!' AND d.deleted = 0 AND d.definition_id = :d ORDER BY v.attribute_value ASC",
            ['t' => '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%', 'd' => $definition_id]
        );

        return array_map(static fn (array $r): array => ['value' => (int) $r['attribute_id'], 'label' => (string) $r['attribute_value']], $rows);
    }

    /** Attribute::value_exists() + save_value(): the value's row (found, or added) linked to the dropdown once */
    private function link_value(int $definition_id, string $value): void
    {
        $attribute_id = $this->value_id('attribute_value', $value);
        $linked = $this->db->value(
            'SELECT 1 FROM {attribute_links} WHERE definition_id = :d AND attribute_id = :a AND item_id IS NULL AND sale_id IS NULL AND receiving_id IS NULL',
            ['d' => $definition_id, 'a' => $attribute_id]
        );
        if ($linked === null) {
            $this->db->insert('attribute_links', ['attribute_id' => $attribute_id, 'definition_id' => $definition_id]);
        }
    }

    /** Attribute::value_exists(): the first row holding the value in that column, or a new one */
    private function value_id(string $column, string|int $value): int
    {
        $found = $this->db->value('SELECT attribute_id FROM {attribute_values} WHERE ' . $column . ' = :v ORDER BY attribute_id LIMIT 1', ['v' => $value]);

        return $found !== null ? (int) $found : $this->db->insert('attribute_values', [$column => $value]);
    }

    /**
     * Attribute::convert_definition_data(): what a type change does to the stored values.
     * TEXT -> DATE / DECIMAL: every item's value is read as a date in the shop's format / a decimal, and linked to that
     * value; TEXT or DROPDOWN -> CHECKBOX: "FALSE", "0", "" or no text become the value "0", anything else "1";
     * TEXT -> DROPDOWN and changes from CHECKBOX keep the links; DROPDOWN -> TEXT is refused, as RadOSPOS refuses it.
     * A type other than DROPDOWN keeps no choices (links with no item); value rows nothing links to are removed.
     */
    private function convert(int $definition_id, string $from, string $to, string $date_format): bool
    {
        if ($from === 'TEXT' && ($to === 'DATE' || $to === 'DECIMAL')) {
            $links = $this->db->select(
                'SELECT l.rowid AS link, v.attribute_value FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id
                 WHERE l.definition_id = :d AND l.item_id IS NOT NULL AND l.sale_id IS NULL AND l.receiving_id IS NULL',
                ['d' => $definition_id]
            );
            $converted = [];
            foreach ($links as $link) {
                $value = $to === 'DATE' ? Attribute_rules::date_value((string) $link['attribute_value'], $date_format) : Attribute_rules::decimal_value((string) $link['attribute_value']);
                if ($value === null) {
                    return false;
                }
                $converted[(int) $link['link']] = $value;
            }
            foreach ($converted as $link => $value) {
                $id = $this->value_id($to === 'DATE' ? 'attribute_date' : 'attribute_decimal', $value);
                $this->db->exec('UPDATE {attribute_links} SET attribute_id = :a WHERE rowid = :r', ['a' => $id, 'r' => $link]);
            }
        } elseif (($from === 'TEXT' || $from === 'DROPDOWN') && $to === 'CHECKBOX') {
            $zero = $this->value_id('attribute_value', '0');
            $one = $this->value_id('attribute_value', '1');
            $links = $this->db->select(
                'SELECT l.rowid AS link, v.attribute_value FROM {attribute_links} l JOIN {attribute_values} v ON v.attribute_id = l.attribute_id WHERE l.definition_id = :d',
                ['d' => $definition_id]
            );
            foreach ($links as $link) {
                $text = $link['attribute_value'];
                $off = $text === null || in_array(strtoupper(rtrim((string) $text, ' ')), ['FALSE', '0', ''], true);
                $this->db->exec('UPDATE {attribute_links} SET attribute_id = :a WHERE rowid = :r', ['a' => $off ? $zero : $one, 'r' => (int) $link['link']]);
            }
        } elseif ($from === 'DROPDOWN' && $to === 'TEXT' && self::DROPDOWN_TO_TEXT_REFUSED) {
            return false;
        }
        if ($to !== 'DROPDOWN') {
            // Attribute::delete_orphaned_links: a type other than DROPDOWN keeps no choices
            $this->db->exec('DELETE FROM {attribute_links} WHERE definition_id = :d AND item_id IS NULL AND sale_id IS NULL AND receiving_id IS NULL', ['d' => $definition_id]);
        }
        // Attribute::delete_orphaned_values
        $this->db->exec('DELETE FROM {attribute_values} WHERE NOT EXISTS (SELECT 1 FROM {attribute_links} l WHERE l.attribute_id = {attribute_values}.attribute_id)');

        return true;
    }
}

/** A type change whose item values do not convert: the save is undone */
final class Attribute_not_converted extends RuntimeException
{
}

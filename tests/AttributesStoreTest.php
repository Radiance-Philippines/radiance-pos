<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/attributes Attribute_store on a real SQLite shop file (tests/TaxesStoreTest.php's shop), in the shape the
 * item form reads (a dropdown's choices are links with no item): saving a definition with its values, adding and
 * removing values (only that dropdown's), converting the item values when the type changes (all or nothing), deleting.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/attributes/Attribute_rules.php';
require_once __DIR__ . '/../modules/attributes/Attribute_store.php';

final class AttributesStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Attribute_store $store;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('attributes_store');
        $this->store = new Attribute_store($this->db);
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function definition(string $name, string $type, array $values = []): int
    {
        return (int) $this->store->save(null, ['definition_name' => $name, 'definition_type' => $type, 'definition_unit' => null, 'definition_flags' => 1, 'definition_fk' => null], $values, 'm/d/Y');
    }

    /** An item's value as the item form saves it (Item_store::save_attributes): the value's row found or added, one link */
    private function item_value(int $item_id, int $definition_id, string $column, string|int $value): int
    {
        $id = $this->db->value('SELECT attribute_id FROM {attribute_values} WHERE ' . $column . ' = :v', ['v' => $value]);
        $id = $id !== null ? (int) $id : $this->db->insert('attribute_values', [$column => $value]);
        $this->db->insert('attribute_links', ['attribute_id' => $id, 'item_id' => $item_id, 'definition_id' => $definition_id]);

        return $id;
    }

    private function links(int $definition_id): array
    {
        return array_map(static fn (array $r): array => [$r['item_id'] === null ? null : (int) $r['item_id'], $r['sale_id'] === null ? null : (int) $r['sale_id'], $r['attribute_value'] ?? $r['attribute_date'] ?? $r['attribute_decimal']],
            $this->db->select('SELECT l.item_id, l.sale_id, v.attribute_value, v.attribute_date, v.attribute_decimal FROM {attribute_links} l LEFT JOIN {attribute_values} v ON v.attribute_id = l.attribute_id WHERE l.definition_id = :d ORDER BY l.rowid', ['d' => $definition_id]));
    }

    public function test_a_new_dropdown_and_its_values_in_the_item_forms_shape(): void
    {
        $id = $this->definition('Dosage Form', 'DROPDOWN', ['Tablet', 'Syrup']);
        $this->assertSame([[null, null, 'Tablet'], [null, null, 'Syrup']], $this->links($id));
        // the values sorted, as the form and the item form list them
        $this->assertSame(['Syrup', 'Tablet'], array_values($this->store->values($id)));
        // the same value again, in another case: still one choice (one value row, as the unique key keeps it)
        $this->store->add_value($id, 'tablet');
        $this->assertSame(['Syrup', 'Tablet'], array_values($this->store->values($id)));
        $this->store->add_value($id, 'Capsule');
        $this->assertSame(['Capsule', 'Syrup', 'Tablet'], array_values($this->store->values($id)));
    }

    public function test_removing_a_choice_leaves_every_other_attribute_and_past_sales_alone(): void
    {
        $dropdown = $this->definition('Dosage Form', 'DROPDOWN', ['Tablet', 'Syrup']);
        $text = $this->definition('Note', 'TEXT');
        $tablet = (int) $this->db->value("SELECT attribute_id FROM {attribute_values} WHERE attribute_value = 'Tablet'");
        $this->db->insert('attribute_links', ['attribute_id' => $tablet, 'item_id' => 1, 'definition_id' => $dropdown]);
        $this->db->insert('attribute_links', ['attribute_id' => $tablet, 'item_id' => 2, 'definition_id' => $text]);
        $this->db->exec("INSERT INTO {sales} (sale_id, sale_time, customer_id, employee_id, comment, invoice_number, quote_number, sale_status, work_order_number, dinner_table_id, sale_type) VALUES (1, '2026-10-01 10:00:00', NULL, 1, '', NULL, NULL, 0, NULL, NULL, 0)");
        $this->db->insert('attribute_links', ['attribute_id' => $tablet, 'item_id' => 1, 'sale_id' => 1, 'definition_id' => $dropdown]);

        $this->store->remove_value($dropdown, 'TABLET');
        // the dropdown's choice and item 1's value go; item 2's note "Tablet" and sale 1's copy stay, so the value row stays
        $this->assertSame([[null, null, 'Syrup'], [1, 1, 'Tablet']], $this->links($dropdown));
        $this->assertSame([[2, null, 'Tablet']], $this->links($text));
        $this->store->remove_value($dropdown, 'Syrup');
        $this->assertNull($this->db->value("SELECT attribute_id FROM {attribute_values} WHERE attribute_value = 'Syrup'"), 'a value nothing links to is gone');
    }

    public function test_text_to_checkbox_reads_false_zero_and_blank_as_off(): void
    {
        $id = $this->definition('Rx only', 'TEXT');
        $this->item_value(1, $id, 'attribute_value', 'yes');
        $this->item_value(2, $id, 'attribute_value', 'false');
        $this->item_value(3, $id, 'attribute_value', '0');
        $this->assertSame($id, $this->store->save($id, ['definition_name' => 'Rx only', 'definition_type' => 'CHECKBOX', 'definition_unit' => null, 'definition_flags' => 1, 'definition_fk' => null], [], 'm/d/Y'));
        $this->assertSame([[1, null, '1'], [2, null, '0'], [3, null, '0']], $this->links($id));
        $this->assertNull($this->db->value("SELECT attribute_id FROM {attribute_values} WHERE attribute_value IN ('yes', 'false')"));
    }

    public function test_text_to_date_converts_every_value_or_none(): void
    {
        $id = $this->definition('Expiry', 'TEXT');
        $this->item_value(1, $id, 'attribute_value', '10/22/2026');
        $this->item_value(2, $id, 'attribute_value', '12/01/2027');
        $definition = ['definition_name' => 'Expiry', 'definition_type' => 'DATE', 'definition_unit' => null, 'definition_flags' => 1, 'definition_fk' => null];
        $this->assertSame($id, $this->store->save($id, $definition, [], 'm/d/Y'));
        $this->assertSame([[1, null, '2026-10-22'], [2, null, '2027-12-01']], $this->links($id));

        // one value that is no date in the shop's format: nothing changes (OSPOS looked only at the last value)
        $other = $this->definition('Batch date', 'TEXT');
        $this->item_value(1, $other, 'attribute_value', 'soon');
        $this->item_value(2, $other, 'attribute_value', '01/05/2027');
        try {
            $this->store->save($other, ['definition_name' => 'Batch date'] + $definition, [], 'm/d/Y');
            $this->fail('the conversion should be refused');
        } catch (Attribute_not_converted $e) {
        }
        $this->assertSame('TEXT', $this->db->value('SELECT definition_type FROM {attribute_definitions} WHERE definition_id = :id', ['id' => $other]));
        $this->assertSame([[1, null, 'soon'], [2, null, '01/05/2027']], $this->links($other));
    }

    public function test_text_to_decimal_and_dropdown_to_text_as_radospos(): void
    {
        $id = $this->definition('Strength', 'TEXT');
        $this->item_value(1, $id, 'attribute_value', '500');
        $this->item_value(2, $id, 'attribute_value', '12.5');
        $this->assertSame($id, $this->store->save($id, ['definition_name' => 'Strength', 'definition_type' => 'DECIMAL', 'definition_unit' => 'mg', 'definition_flags' => 1, 'definition_fk' => null], [], 'm/d/Y'));
        $this->assertSame([[1, null, 500000], [2, null, 12500]], $this->links($id));

        // RadOSPOS refuses DROPDOWN -> TEXT (convert_definition_data returned false): nothing is saved
        $dropdown = $this->definition('Type', 'DROPDOWN', ['Generic']);
        $this->expectException(Attribute_not_converted::class);
        $this->store->save($dropdown, ['definition_name' => 'Type', 'definition_type' => 'TEXT', 'definition_unit' => null, 'definition_flags' => 1, 'definition_fk' => null], [], 'm/d/Y');
    }

    public function test_deleting_marks_the_definitions_and_the_suggestions(): void
    {
        $id = $this->definition('Dosage Form', 'DROPDOWN', ['Tablet', 'Syrup']);
        $this->assertSame([['value' => 2, 'label' => 'Syrup']], $this->store->suggestions($id, 'syr'));
        $this->assertSame([], $this->store->groups($id));
        $group = $this->definition('Order Attributes', 'GROUP');
        $this->assertSame([$group => 'Order Attributes'], $this->store->groups($id));
        $this->assertSame([], $this->store->groups($group), 'not itself');
        $this->assertSame(2, $this->store->delete([$id, $group]));
        $this->assertSame(2, (int) $this->db->value('SELECT SUM(deleted) FROM {attribute_definitions}'));
        $this->assertSame([], $this->store->suggestions($id, 'syr'));
    }
}

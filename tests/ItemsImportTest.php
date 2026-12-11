<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/items/Item_import.php (Items::import_csv_file's checks) and Item_rules::parse_bulk (Items::bulk_update):
 * no database, the rules only.
 */
require_once __DIR__ . '/../modules/items/Item_rules.php';
require_once __DIR__ . '/../modules/items/Item_import.php';

final class ItemsImportTest extends TestCase
{
    private function context(array $extra = []): array
    {
        return $extra + [
            'item_exists' => static fn (int $id): bool => in_array($id, [10, 11], true),
            'barcode_owner' => static fn (string $number): ?int => ['4800' => 10, '4801' => 11][$number] ?? null,
            'allow_duplicates' => false,
            'supplier_ids' => [3],
            'locations' => [1 => 'stock', 2 => 'branch'],
            'definitions' => [
                'Brand' => ['id' => 5, 'type' => 'TEXT', 'values' => []],
                'Type' => ['id' => 6, 'type' => 'DROPDOWN', 'values' => [21 => 'Branded', 22 => 'Generic']],
                'Size' => ['id' => 7, 'type' => 'DECIMAL', 'values' => []],
                'Expiry' => ['id' => 8, 'type' => 'DATE', 'values' => []],
                'Rx' => ['id' => 9, 'type' => 'CHECKBOX', 'values' => []],
            ],
            'date_format' => 'm/d/Y',
        ];
    }

    private function row(array $cells): array
    {
        return $cells + array_fill_keys(Item_import::COLUMNS, '') + ['location_stock' => '', 'location_branch' => ''];
    }

    public function test_the_template_has_the_columns_then_locations_and_attributes(): void
    {
        $csv = Item_import::template(['stock', 'branch'], ['Brand']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame('Id,Barcode,"Item Name",Category,"Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN,location_stock,location_branch,attribute_Brand' . "\n", substr($csv, 3));
    }

    public function test_a_file_is_read_by_its_header_without_bom_or_empty_lines(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rpos-csv');
        file_put_contents($file, Item_import::template(['stock'], []) . ",4800,\"Biogesic, 500mg\",MEDICINE,,4.75,6.50\n\n,,Neozep,MEDICINE,,,7\n");
        $rows = Item_import::read($file);
        unlink($file);
        $this->assertSame([2, 4], array_keys($rows), 'keyed by the line number a person sees in Excel');
        $this->assertSame('Biogesic, 500mg', $rows[2]['Item Name']);
        $this->assertSame('', $rows[2]['location_stock'], 'a short line fills the missing columns');
        $this->assertNull(Item_import::read(__FILE__), 'not an items file');
    }

    public function test_a_new_item_row(): void
    {
        $r = Item_import::check([2 => $this->row(['Item Name' => 'Biogesic', 'Category' => 'MEDICINE', 'Unit Price' => '6.50', 'Cost Price' => '4.75', 'Barcode' => '9999', 'Supplier ID' => '3', 'Tax 1 Name' => 'VAT', 'Tax 1 Percent' => '12', 'location_stock' => '10', 'Item has Serial Number' => 'y', 'attribute_Brand' => 'UNILAB', 'attribute_Type' => 'Generic', 'attribute_Size' => '0.5', 'attribute_Expiry' => '12/31/2027', 'attribute_Rx' => 'FALSE'])], $this->context());
        $this->assertSame([], $r['failed']);
        $row = $r['rows'][0];
        $this->assertNull($row['item_id']);
        $this->assertSame(['name' => 'Biogesic', 'category' => 'MEDICINE', 'cost_price' => 475, 'unit_price' => 650, 'description' => '', 'supplier_id' => 3, 'allow_alt_description' => 0, 'is_serialized' => 1, 'item_number' => '9999'], $row['item']);
        $this->assertSame([['name' => 'VAT', 'percent' => 12000]], $row['taxes']);
        $this->assertSame([1 => 10000, 2 => 0], $row['quantities'], 'a new item gets every location (0 when blank)');
        $this->assertSame(['UNILAB', 22, 500, '2027-12-31', '0'], [$row['attributes'][5]['value'], $row['attributes'][6]['attribute_id'], $row['attributes'][7]['value'], $row['attributes'][8]['value'], $row['attributes'][9]['value']]);
    }

    public function test_an_update_row_changes_only_what_is_filled(): void
    {
        $r = Item_import::check([2 => $this->row(['Id' => '10', 'Barcode' => '4800', 'Unit Price' => '7', 'location_branch' => '3'])], $this->context());
        $this->assertSame([], $r['failed'], 'its own barcode is not a duplicate');
        $this->assertSame(['unit_price' => 700, 'item_number' => '4800'], $r['rows'][0]['item']);
        $this->assertSame([1 => null, 2 => 3000], $r['rows'][0]['quantities'], 'a blank location is left alone, the others still count');
    }

    public function test_rows_that_fail_and_their_line_numbers(): void
    {
        $rows = [
            2 => $this->row(['Item Name' => 'ok', 'Category' => 'C', 'Unit Price' => '1']),
            3 => $this->row(['Item Name' => 'no category', 'Unit Price' => '1']),
            4 => $this->row(['Item Name' => 'no price', 'Category' => 'C']),
            5 => $this->row(['Id' => '99', 'Unit Price' => '1']),
            6 => $this->row(['Item Name' => 'barcode of item 11', 'Category' => 'C', 'Unit Price' => '1', 'Barcode' => '4801']),
            7 => $this->row(['Item Name' => 'price text', 'Category' => 'C', 'Unit Price' => 'abc']),
            8 => $this->row(['Item Name' => 'three decimals', 'Category' => 'C', 'Unit Price' => '1.005']),
            9 => $this->row(['Item Name' => 'location text', 'Category' => 'C', 'Unit Price' => '1', 'location_stock' => 'ten']),
            10 => $this->row(['Item Name' => 'dropdown', 'Category' => 'C', 'Unit Price' => '1', 'attribute_Type' => 'Imported']),
            11 => $this->row(['Item Name' => 'date', 'Category' => 'C', 'Unit Price' => '1', 'attribute_Expiry' => '2027-12-31']),
            12 => $this->row(['Item Name' => 'pipe', 'Category' => 'C', 'Unit Price' => '1', 'attribute_Brand' => 'A|B']),
            13 => $this->row(['Item Name' => 'tax text', 'Category' => 'C', 'Unit Price' => '1', 'Tax 1 Percent' => 'twelve']),
            14 => $this->row(['Item Name' => 'same barcode twice', 'Category' => 'C', 'Unit Price' => '1', 'Barcode' => 'NEW1']),
            15 => $this->row(['Item Name' => 'same barcode twice', 'Category' => 'C', 'Unit Price' => '1', 'Barcode' => 'NEW1']),
            16 => $this->row(['Item Name' => 'supplier text', 'Category' => 'C', 'Unit Price' => '1', 'Supplier ID' => 'x']),
            17 => $this->row(['Item Name' => 'price below zero', 'Category' => 'C', 'Unit Price' => '-5']),
            18 => $this->row(['Item Name' => 'cost below zero', 'Category' => 'C', 'Unit Price' => '1', 'Cost Price' => '-1']),
        ];
        $r = Item_import::check($rows, $this->context());
        $this->assertSame([3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 15, 16, 17, 18], $r['failed']);
        $this->assertSame([2, 14], array_column($r['rows'], 'line'));
        $this->assertSame('There were 15 item import failure(s) on line(s): 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 15, 16, 17, 18. No rows were imported.', Item_import::failure_message('There were %1 item import failure(s) on line(s): %2. No rows were imported.', $r['failed']));
    }

    public function test_an_unknown_supplier_is_no_supplier_and_duplicates_may_be_allowed(): void
    {
        $r = Item_import::check([2 => $this->row(['Item Name' => 'x', 'Category' => 'C', 'Unit Price' => '1', 'Supplier ID' => '77', 'Barcode' => '4801'])], $this->context(['allow_duplicates' => true]));
        $this->assertSame([], $r['failed']);
        $this->assertNull($r['rows'][0]['item']['supplier_id']);
    }

    public function test_bulk_edit_changes_only_what_was_typed(): void
    {
        $context = ['supplier_ids' => [3, 4], 'destination_tax' => false];
        $r = Item_rules::parse_bulk(['name' => '', 'category' => ' PAIN ', 'supplier_id' => '', 'cost_price' => '', 'unit_price' => '1,250.50', 'reorder_level' => '2', 'description' => '', 'allow_alt_description' => '', 'is_serialized' => '0', 'tax_names' => ['', ''], 'tax_percents' => ['', '']], $context);
        $this->assertSame(['category' => 'PAIN', 'unit_price' => 125050, 'reorder_level' => 2000, 'is_serialized' => 0], $r['changes']);
        $this->assertNull($r['taxes'], 'no tax typed: the taxes are left alone');
        $this->assertSame([], $r['errors']);
    }

    public function test_bulk_edit_never_sets_a_column_it_does_not_show(): void
    {
        $r = Item_rules::parse_bulk(['deleted' => '1', 'pic_filename' => 'x.php', 'item_ids' => '1:2', 'unit_price' => '5', 'item_number' => 'X'], ['supplier_ids' => [], 'destination_tax' => true]);
        $this->assertSame(['unit_price' => 500], $r['changes']);
    }

    public function test_bulk_edit_taxes_are_read_by_position(): void
    {
        // never $tax_names[$tax_percent]: "12" would look up name number 12 and the change would be lost
        $r = Item_rules::parse_bulk(['tax_names' => ['VAT', 'Local'], 'tax_percents' => ['12', '1.5']], ['supplier_ids' => [], 'destination_tax' => false]);
        $this->assertSame([['name' => 'VAT', 'percent' => 12000], ['name' => 'Local', 'percent' => 1500]], $r['taxes']);
        $r = Item_rules::parse_bulk(['tax_names' => ['VAT'], 'tax_percents' => ['12']], ['supplier_ids' => [], 'destination_tax' => true]);
        $this->assertNull($r['taxes'], 'a shop on tax categories has no item taxes to change');
    }

    public function test_bulk_edit_refuses_bad_values(): void
    {
        $r = Item_rules::parse_bulk(['unit_price' => '1.234', 'cost_price' => 'x', 'reorder_level' => '1.0001', 'supplier_id' => '9', 'tax_names' => ['VAT'], 'tax_percents' => ['abc']], ['supplier_ids' => [3], 'destination_tax' => false]);
        $this->assertSame(['supplier_id', 'cost_price', 'unit_price', 'reorder_level', 'tax_percent_0'], array_keys($r['errors']));
    }
}

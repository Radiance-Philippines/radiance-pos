<?php
/**
 * Items from a CSV file: the shop's template and columns, every row checked, and still all or nothing: every row is checked before anything
 * is written ("No rows were imported" when one fails), then the rows are written in batches (Db::in_batches, so a
 * cashier's sale never waits behind an import). Plain PHP, unit-tested.
 *
 * Fixed on purpose (data integrity): a row updating an item with its own barcode is not refused as a duplicate; an
 * updated quantity writes the difference to {inventory} (never the new total as if it were a change); an empty
 * location column of an updated item no longer skips the item's other locations; text and checkbox attributes are
 * accepted; amounts are exact (more decimals than the column holds is refused).
 */
final class Item_import
{
    /** The template's columns, in the template's order, then location_<name> and attribute_<name> */
    public const COLUMNS = ['Id', 'Barcode', 'Item Name', 'Category', 'Supplier ID', 'Cost Price', 'Unit Price', 'Tax 1 Name', 'Tax 1 Percent', 'Tax 2 Name', 'Tax 2 Percent', 'Reorder Level', 'Description', 'Allow Alt Description', 'Item has Serial Number', 'Image', 'HSN'];

    /** The most rows one file may hold */
    public const MAX_ROWS = 20000;

    /**
     * The template (generate_import_items_csv): a UTF-8 BOM so Excel reads it right, then the header line
     * @param list<string> $location_names
     * @param list<string> $attribute_names
     */
    public static function template(array $location_names, array $attribute_names): string
    {
        $headers = self::COLUMNS;
        foreach ($location_names as $name) {
            $headers[] = 'location_' . $name;
        }
        foreach ($attribute_names as $name) {
            $headers[] = 'attribute_' . $name;
        }
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $headers, ',', '"', '');
        rewind($out);

        return "\xEF\xBB\xBF" . stream_get_contents($out);
    }

    /**
     * The file's rows by line number, each keyed by its header (get_csv_file): the BOM skipped, empty lines skipped
     * @return array<int, array<string, string>>|null null when there is no header line
     */
    public static function read(string $path): ?array
    {
        $file = @fopen($path, 'r');
        if ($file === false) {
            return null;
        }
        if (fread($file, 3) !== "\xEF\xBB\xBF") {
            rewind($file);
        }
        $headers = fgetcsv($file, null, ',', '"', '');
        if (!is_array($headers) || $headers === [null] || !in_array('Item Name', $headers, true)) {
            fclose($file);

            return null;
        }
        $headers = array_map(static fn ($h): string => trim((string) $h), $headers);
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($file, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            $row = [];
            foreach ($headers as $i => $header) {
                $row[$header] = isset($cells[$i]) ? (string) $cells[$i] : '';
            }
            $rows[$line] = $row;
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }
        fclose($file);

        return $rows;
    }

    /**
     * Every row checked (data_error_check) and turned into what to write
     * @param array<int, array<string, string>> $rows line => row
     * @param array{
     *   item_exists: callable(int): bool, barcode_owner: callable(string): ?int, allow_duplicates: bool,
     *   supplier_ids: list<int>, locations: array<int, string>, definitions: array<string, array{id: int, type: string, values: array<int, string>}>,
     *   date_format?: string
     * } $context locations = the person's (id => name); definitions by name, dropdown values attribute_id => value;
     *   date_format = the shop's (PHP date()) for date attributes
     * @return array{rows: list<array{line: int, item_id: int|null, item: array<string, mixed>, taxes: list<array{name: string, percent: int}>, quantities: array<int, int|null>, attributes: array<int, array{type: string, value: string|int, attribute_id: int|null}>}>, failed: list<int>}
     */
    public static function check(array $rows, array $context): array
    {
        $out = [];
        $failed = [];
        $barcodes = [];
        foreach ($rows as $line => $row) {
            $checked = self::check_row($row, $context, $barcodes);
            if ($checked === null) {
                $failed[] = (int) $line;
                continue;
            }
            if (($checked['item']['item_number'] ?? null) !== null) {
                $barcodes[$checked['item']['item_number']] = $checked['item_id'] ?? -$line;
            }
            $out[] = ['line' => (int) $line] + $checked;
        }

        return ['rows' => $out, 'failed' => $failed];
    }

    /** @param array<string, int> $barcodes barcodes earlier rows of the file use => their item id (negative: a new item) */
    private static function check_row(array $row, array $context, array $barcodes): ?array
    {
        $cell = static fn (string $column): string => trim((string) ($row[$column] ?? ''));
        $id_text = $cell('Id');
        $item_id = null;
        if ($id_text !== '') {
            if (!ctype_digit($id_text) || !($context['item_exists'])((int) $id_text)) {
                return null; // non-existent item_id
            }
            $item_id = (int) $id_text;
        }
        $update = $item_id !== null;

        $item = [];
        foreach (['Item Name' => 'name', 'Category' => 'category', 'Description' => 'description', 'Image' => 'pic_filename', 'HSN' => 'hsn_code'] as $column => $field) {
            $value = $column === 'Description' ? (string) ($row[$column] ?? '') : $cell($column);
            if ($value !== '') {
                if (mb_strlen($value) > Item_rules::TEXT_MAX) {
                    return null;
                }
                $item[$field] = $value;
            }
        }
        if (!$update && (!isset($item['name']) || !isset($item['category']) || $cell('Unit Price') === '')) {
            return null; // Empty required value
        }
        foreach (['Cost Price' => ['cost_price', 2], 'Unit Price' => ['unit_price', 2], 'Reorder Level' => ['reorder_level', 3]] as $column => [$field, $scale]) {
            if ($cell($column) === '') {
                continue;
            }
            // a price or reorder level is never below zero, as the item form's (Item_rules::measure; Aikido: Improper Input Validation)
            $value = Item_rules::measure($cell($column), $scale, true);
            if ($value === null) {
                return null; // non-numeric, or below zero
            }
            $item[$field] = $value;
        }
        if (!$update) {
            $item += ['cost_price' => 0, 'description' => ''];
        }

        $supplier = $cell('Supplier ID');
        if ($supplier !== '') {
            if (!ctype_digit($supplier)) {
                return null;
            }
            $item['supplier_id'] = in_array((int) $supplier, $context['supplier_ids'], true) ? (int) $supplier : null;
        }
        // "Allow Alt Description" is no longer read (the alternate description is gone): a new item has none
        if (!$update) {
            $item['allow_alt_description'] = 0;
        }
        foreach (['Item has Serial Number' => 'is_serialized'] as $column => $field) {
            // PHP's empty(): blank and "0" are "no" for a new item and "leave it" for an update
            if ($cell($column) !== '' && $cell($column) !== '0') {
                $item[$field] = 1;
            } elseif (!$update) {
                $item[$field] = 0;
            }
        }

        $barcode = $cell('Barcode');
        if ($barcode !== '') {
            $item['item_number'] = $barcode;
            if (!$context['allow_duplicates']) {
                $owner = ($context['barcode_owner'])($barcode);
                if ($owner !== null && $owner !== $item_id) {
                    return null; // the barcode of another item
                }
                if (isset($barcodes[$barcode]) && $barcodes[$barcode] !== $item_id) {
                    return null; // twice in this file
                }
            }
        }

        $taxes = [];
        foreach ([1, 2] as $n) {
            $percent = $cell("Tax $n Percent");
            if ($percent === '') {
                continue;
            }
            $value = Item_rules::amount($percent, 3, false);
            if ($value === null) {
                return null;
            }
            if ($cell("Tax $n Name") !== '') {
                $taxes[] = ['name' => $cell("Tax $n Name"), 'percent' => $value];
            }
        }

        $quantities = [];
        foreach ($context['locations'] as $location_id => $location_name) {
            $text = $cell('location_' . $location_name);
            if ($text === '') {
                $quantities[$location_id] = $update ? null : 0;
                continue;
            }
            $value = Item_rules::amount($text, 3, true);
            if ($value === null) {
                return null;
            }
            $quantities[$location_id] = $value;
        }

        $attributes = [];
        foreach ($context['definitions'] as $name => $definition) {
            $value = $cell('attribute_' . $name);
            if ($value === '') {
                continue;
            }
            $entry = ['type' => $definition['type'], 'value' => $value, 'attribute_id' => null];
            switch ($definition['type']) {
                case 'DROPDOWN':
                    $found = array_search($value, $definition['values'], true);
                    if ($found === false) {
                        return null; // not one of the dropdown's values
                    }
                    $entry['attribute_id'] = (int) $found;
                    break;
                case 'DECIMAL':
                    $decimal = Item_rules::amount($value, 3, true);
                    if ($decimal === null || abs($decimal) > 9999999) {
                        return null;
                    }
                    $entry['value'] = $decimal;
                    break;
                case 'DATE':
                    $date = DateTimeImmutable::createFromFormat('!' . ($context['date_format'] ?? 'm/d/Y'), $value);
                    if ($date === false || $date->format($context['date_format'] ?? 'm/d/Y') !== $value) {
                        return null; // not a date in the shop's format
                    }
                    $entry['value'] = $date->format('Y-m-d');
                    break;
                case 'CHECKBOX':
                    $entry['value'] = strcasecmp($value, 'FALSE') === 0 || $value === '0' ? '0' : '1';
                    break;
                case 'TEXT':
                    if (preg_match('/[_|]/', $value)) {
                        return null;
                    }
                    break;
                default:
                    return null;
            }
            $attributes[$definition['id']] = $entry;
        }

        return ['item_id' => $item_id, 'item' => $item, 'taxes' => $taxes, 'quantities' => $quantities, 'attributes' => $attributes];
    }

    /** "There were 2 item import failure(s) on line(s): 3, 7. No rows were imported." */
    public static function failure_message(string $pattern, array $lines): string
    {
        return str_replace(['%1', '%2'], [(string) count($lines), implode(', ', $lines)], $pattern);
    }
}

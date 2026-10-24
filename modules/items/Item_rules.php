<?php
/**
 * The item rules of RadOSPOS's Items::save / Items::save_inventory / Item::delete_list, as plain PHP (no framework,
 * no connection) so they are unit-tested: what a posted item form saves, the stock arithmetic, the notice wording.
 * Amounts are whole numbers: money in centavos, quantities and tax percents in thousandths (core/schema_map.php),
 * parsed exactly with Radiance\Money::parse (never floats).
 *
 * Fixed on purpose (data integrity, DECISIONS.md "fixed outright"):
 * - the barcode is checked for duplicates on the server too (OSPOS only asked from the browser);
 * - a kit edited by someone who may not choose the item type keeps its type (OSPOS saved it as Standard, because
 *   both radios were disabled and nothing was posted);
 * - a receiving quantity of 0 becomes 1, as Items::save means to (its `=== 0` never matched a posted string);
 * - more decimals than the column holds are refused, not rounded by the database.
 */
final class Item_rules
{
    public const HAS_STOCK = 0;
    public const HAS_NO_STOCK = 1;
    public const ITEM = 0;
    public const ITEM_KIT = 1;
    public const ITEM_AMOUNT_ENTRY = 2;
    public const ITEM_TEMP = 3;

    /** RadOSPOS constants.php */
    public const NAME_SEPARATOR = ' | ';

    /** The longest text the OSPOS columns hold (varchar(255)) */
    public const TEXT_MAX = 255;

    /**
     * The posted item form as the rows to save.
     *
     * @param array<string, mixed> $post $_POST
     * @param array{
     *   existing: array<string, mixed>|null, locations: array<int, string>, current_quantities: array<int, int>,
     *   destination_tax: bool, tax_category_ids: list<int>, supplier_ids: list<int>, item_types: list<int>,
     *   default_pack_name: string, multi_pack: bool, include_hsn: bool, barcode_taken: callable(string): bool
     * } $context existing = the item's current row (null for a new item); locations = the stock locations the
     *   person may change (id => name); item_types = the types this person may choose
     * @return array{item: array<string, mixed>, quantities: array<int, int>, taxes: list<array{name: string, percent: int}>, errors: array<string, string>}
     *   errors: field => language key
     */
    public static function parse_item(array $post, array $context): array
    {
        $errors = [];
        $existing = $context['existing'];
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';

        $name = trim($text('name'));
        if ($name === '') {
            $errors['name'] = 'items_name_required';
        }
        $category = trim($text('category'));
        if ($category === '') {
            $errors['category'] = 'items_category_required';
        }
        $item_number = trim($text('item_number'));
        $item_number = $item_number === '' ? null : $item_number;
        if ($item_number !== null && ($context['barcode_taken'])($item_number)) {
            $errors['item_number'] = 'items_item_number_duplicate';
        }
        $description = $text('description');
        foreach (['name' => $name, 'category' => $category, 'item_number' => (string) $item_number, 'description' => $description] as $field => $value) {
            if (mb_strlen($value) > self::TEXT_MAX && !isset($errors[$field])) {
                $errors[$field] = 'items_error_adding_updating';
            }
        }

        $cost_price = self::amount($text('cost_price'), 2, true);
        if ($cost_price === null) {
            $errors['cost_price'] = trim($text('cost_price')) === '' ? 'items_cost_price_required' : 'items_cost_price_number';
        }
        $unit_price = self::amount($text('unit_price'), 2, true);
        if ($unit_price === null) {
            $errors['unit_price'] = trim($text('unit_price')) === '' ? 'items_unit_price_required' : 'items_unit_price_number';
        }

        // item type: one this person may choose; nothing posted keeps the item's own type
        $posted_type = $post['item_type'] ?? null;
        if (is_string($posted_type) && ctype_digit($posted_type) && in_array((int) $posted_type, $context['item_types'], true)) {
            $item_type = (int) $posted_type;
        } else {
            $item_type = $existing !== null ? (int) $existing['item_type'] : self::ITEM;
        }
        $stock_type = ($post['stock_type'] ?? null) === '1' ? self::HAS_NO_STOCK : self::HAS_STOCK;

        $receiving_quantity = self::amount($text('receiving_quantity'), 3, true);
        if ($receiving_quantity === null) {
            $errors['receiving_quantity'] = trim($text('receiving_quantity')) === '' ? 'items_quantity_required' : 'items_quantity_number';
            $receiving_quantity = 0;
        }
        if ($receiving_quantity === 0 && $item_type !== self::ITEM_TEMP) {
            $receiving_quantity = 1000;
        }
        $reorder_level = self::amount($text('reorder_level'), 3, true);
        if ($reorder_level === null) {
            $errors['reorder_level'] = trim($text('reorder_level')) === '' ? 'items_reorder_level_required' : 'items_reorder_level_number';
            $reorder_level = 0;
        }

        $supplier_id = null;
        $posted_supplier = $text('supplier_id');
        if ($posted_supplier !== '') {
            if (ctype_digit($posted_supplier) && in_array((int) $posted_supplier, $context['supplier_ids'], true)) {
                $supplier_id = (int) $posted_supplier;
            } else {
                $errors['supplier_id'] = 'items_error_adding_updating';
            }
        }

        $item = [
            'name' => $name,
            'description' => $description,
            'category' => $category,
            'item_type' => $item_type,
            'stock_type' => $stock_type,
            'supplier_id' => $supplier_id,
            'item_number' => $item_number,
            'cost_price' => (int) $cost_price,
            'unit_price' => (int) $unit_price,
            'reorder_level' => $reorder_level,
            'receiving_quantity' => $receiving_quantity,
            'allow_alt_description' => isset($post['allow_alt_description']) ? 1 : 0,
            'is_serialized' => isset($post['is_serialized']) ? 1 : 0,
            'deleted' => isset($post['is_deleted']) ? 1 : 0,
            'hsn_code' => $context['include_hsn'] && is_string($post['hsn_code'] ?? null) ? $post['hsn_code'] : ($existing['hsn_code'] ?? ''),
        ];

        // multiple packs (multi_pack_enabled): otherwise one pack of one, named as the shop's language names it
        $qty_per_pack = 1000;
        $pack_name = $context['default_pack_name'];
        if ($context['multi_pack']) {
            $qty_per_pack = self::amount($text('qty_per_pack'), 3, true) ?? 1000;
            $pack_name = trim($text('pack_name')) !== '' ? mb_substr(trim($text('pack_name')), 0, 8) : $pack_name;
            $low_sell = $text('low_sell_item_id');
            if (ctype_digit($low_sell)) {
                $item['low_sell_item_id'] = (int) $low_sell;
            }
        }
        $item['qty_per_pack'] = $qty_per_pack;
        $item['pack_name'] = $pack_name;

        if ($item_type === self::ITEM_TEMP) {
            $item['stock_type'] = self::HAS_NO_STOCK;
            $item['receiving_quantity'] = 0;
            $item['reorder_level'] = 0;
        }

        $taxes = [];
        if ($context['destination_tax']) {
            $posted_category = $text('tax_category_id');
            if ($posted_category === '') {
                $item['tax_category_id'] = null;
            } elseif (ctype_digit($posted_category) && in_array((int) $posted_category, $context['tax_category_ids'], true)) {
                $item['tax_category_id'] = (int) $posted_category;
            } else {
                $errors['tax_category_id'] = 'items_error_adding_updating';
            }
        } else {
            $names = is_array($post['tax_names'] ?? null) ? array_values($post['tax_names']) : [];
            $percents = is_array($post['tax_percents'] ?? null) ? array_values($post['tax_percents']) : [];
            foreach ($percents as $i => $percent_text) {
                $percent_text = is_string($percent_text) ? trim($percent_text) : '';
                if ($percent_text === '') {
                    continue;
                }
                $percent = self::amount($percent_text, 3, false);
                if ($percent === null) {
                    $errors['tax_percent_' . $i] = 'items_tax_percent_number';
                    continue;
                }
                $taxes[] = ['name' => is_string($names[$i] ?? null) ? trim($names[$i]) : '', 'percent' => $percent];
            }
        }

        // the stock is not the item form's (owner, 2026-10-24: "pls remove quantity updates on edit items", "quantity can
        // only be updated on recieving or on the dedicated update stock modal"): what is posted is ignored, an item keeps
        // its quantities and a new one starts at 0 everywhere (its first inventory row puts it on the lists)
        $quantities = [];
        foreach ($context['locations'] as $location_id => $location_name) {
            $quantities[(int) $location_id] = $item_type === self::ITEM_TEMP ? 0 : (int) ($context['current_quantities'][$location_id] ?? 0);
        }

        return ['item' => $item, 'quantities' => $quantities, 'taxes' => $taxes, 'errors' => $errors];
    }

    /**
     * The bulk edit form (Items::bulk_update): only the fields typed or chosen change, on every selected item.
     * Fixed on purpose: OSPOS copied every posted field into the UPDATE (any column could be set, deleted included)
     * and read the taxes by the percent's value instead of its position, so a bulk tax change was lost.
     * @param array<string, mixed> $post
     * @param array{supplier_ids: list<int>, destination_tax: bool} $context
     * @return array{changes: array<string, mixed>, taxes: list<array{name: string, percent: int}>|null, errors: array<string, string>}
     *   taxes: null = leave each item's taxes alone
     */
    public static function parse_bulk(array $post, array $context): array
    {
        $errors = [];
        $changes = [];
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        foreach (['name', 'category', 'description'] as $field) {
            $value = $field === 'description' ? $text($field) : trim($text($field));
            if ($value !== '') {
                if (mb_strlen($value) > self::TEXT_MAX) {
                    $errors[$field] = 'items_error_adding_updating';
                }
                $changes[$field] = $value;
            }
        }
        $supplier = $text('supplier_id');
        if ($supplier !== '') {
            if (ctype_digit($supplier) && in_array((int) $supplier, $context['supplier_ids'], true)) {
                $changes['supplier_id'] = (int) $supplier;
            } else {
                $errors['supplier_id'] = 'items_error_adding_updating';
            }
        }
        foreach (['cost_price' => [2, 'items_cost_price_number'], 'unit_price' => [2, 'items_unit_price_number'], 'reorder_level' => [3, 'items_reorder_level_number']] as $field => [$scale, $message]) {
            if (trim($text($field)) === '') {
                continue;
            }
            $value = self::amount($text($field), $scale, true);
            if ($value === null) {
                $errors[$field] = $message;
            } else {
                $changes[$field] = $value;
            }
        }
        foreach (['allow_alt_description', 'is_serialized'] as $field) {
            if (in_array($text($field), ['0', '1'], true)) {
                $changes[$field] = (int) $text($field);
            }
        }
        $taxes = null;
        if (!$context['destination_tax']) {
            $names = is_array($post['tax_names'] ?? null) ? array_values($post['tax_names']) : [];
            $percents = is_array($post['tax_percents'] ?? null) ? array_values($post['tax_percents']) : [];
            foreach ($percents as $i => $percent_text) {
                $name = is_string($names[$i] ?? null) ? trim($names[$i]) : '';
                $percent_text = is_string($percent_text) ? trim($percent_text) : '';
                if ($name === '' || $percent_text === '') {
                    continue;
                }
                $percent = self::amount($percent_text, 3, false);
                if ($percent === null) {
                    $errors['tax_percent_' . $i] = 'items_tax_percent_number';
                    continue;
                }
                $taxes[] = ['name' => $name, 'percent' => $percent];
            }
        }

        return ['changes' => $changes, 'taxes' => $taxes, 'errors' => $errors];
    }

    /**
     * An amount typed by a person, exactly, at the column's scale: "1,234.50" -> 123450 (scale 2). Blank is null when
     * $required, else 0. More decimals than the scale, or not a number, is null.
     */
    public static function amount(string $text, int $scale, bool $required): ?int
    {
        $text = trim($text);
        if ($text === '') {
            return $required ? null : 0;
        }
        try {
            return \Radiance\Money::parse($text, $scale);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }

    /**
     * The inventory dialog (Items::save_inventory): the change typed (thousandths, may be negative) on top of the
     * quantity there now
     * @return array{change: int, total: int}|null null when the change is blank or not a number
     */
    public static function adjust(int $current, string $change_text): ?array
    {
        $change = self::amount($change_text, 3, true);
        if ($change === null) {
            return null;
        }

        return ['change' => $change, 'total' => $current + $change];
    }

    /**
     * The quantities the item form changes (Items::save): every location whose quantity differs, and every location of a
     * new item (its first inventory row, even at 0, is what puts it on the items list)
     * @param array<int, int> $current location => thousandths now (missing = 0)
     * @param array<int, int> $wanted location => thousandths posted
     * @return array<int, array{old: int, new: int, change: int}>
     */
    public static function quantity_changes(array $current, array $wanted, bool $new_item): array
    {
        $changes = [];
        foreach ($wanted as $location_id => $quantity) {
            $old = $current[$location_id] ?? 0;
            if ($new_item || $old !== $quantity) {
                $changes[$location_id] = ['old' => $old, 'new' => $quantity, 'change' => $quantity - $old];
            }
        }

        return $changes;
    }

    /**
     * Deleting an item puts each location's ledger back to zero (Inventory::reset_quantity): one row of minus the sum
     * for every location whose rows do not add up to zero. OSPOS stopped after the first location with a positive sum
     * and never reset a negative one, while it zeroed every quantity, so those ledgers no longer matched the stock
     * (data integrity, going forward; DECISIONS.md: Fixed on purpose).
     * @param array<int, int> $sums location => SUM(trans_inventory) in thousandths
     * @return array<int, int> location => the row to add
     */
    public static function delete_resets(array $sums): array
    {
        $resets = [];
        foreach ($sums as $location_id => $sum) {
            if ($sum !== 0) {
                $resets[$location_id] = -$sum;
            }
        }

        return $resets;
    }

    /** A quantity as PHP printed OSPOS's float arithmetic in a notice ("15", "-2", "1.5") */
    public static function plain_quantity(int $thousandths): string
    {
        $text = \Radiance\Money::to_decimal($thousandths, 3);
        $text = rtrim(rtrim($text, '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }

    /**
     * The notices Items::save / save_inventory post (CUSTOMIZATIONS C-025, C-026), worded as OSPOS words them. The item
     * name is escaped inside the <b> (OSPOS wrote it raw into HTML shown on the Notice board).
     * @return array{title: string, message: string}
     */
    public static function srp_notice(int $item_id, string $name, string $old_price, string $new_price): array
    {
        $upper = strtoupper($name);

        return [
            'title' => "ITEM {$upper} SRP UPDATE",
            'message' => "{$item_id} | <b>" . htmlspecialchars($upper, ENT_QUOTES, 'UTF-8') . "</b> | Updated SRP from {$old_price} to {$new_price}",
        ];
    }

    /**
     * @param string|null $location_name the item form names the location; the inventory dialog does not
     * @return array{title: string, message: string}
     */
    public static function inventory_notice(int $item_id, string $name, int $old, int $change, int $new, ?string $location_name, string $comment): array
    {
        $upper = strtoupper($name);
        $message = "{$item_id} | <b>" . htmlspecialchars($upper, ENT_QUOTES, 'UTF-8') . '</b> | Current quantity [' . \Radiance\Money::to_decimal($old, 3) . ']'
            . ' | Update quantity [' . self::plain_quantity($change) . '] | New total quantity [' . self::plain_quantity($new) . ']'
            . ($location_name !== null ? ' on [' . $location_name . ']' : '')
            . "\n\nComments: " . $comment;

        return ['title' => "ITEM {$upper} INVENTORY UPDATE", 'message' => $message];
    }

    /**
     * A tax percent as the list shows it (to_tax_decimals): thousandths at the shop's tax decimals, half up
     */
    public static function tax_percent(int $thousandths, int $tax_decimals): string
    {
        $tax_decimals = max(0, min(3, $tax_decimals));

        return \Radiance\Money::to_decimal(\Radiance\Money::rescale($thousandths, 3, $tax_decimals), $tax_decimals);
    }

    /**
     * A stored amount as the form shows it for editing (to_currency_no_money / to_quantity_decimals): the shop's
     * decimals and thousands separator, but never fewer decimals than the value has (OSPOS showed a stock of 1.5 as
     * "2" when quantity decimals were 0, and saving the form then changed the stock)
     */
    public static function input_amount(int $value, int $scale, int $decimals, bool $grouping): string
    {
        $decimals = max(0, min($scale, $decimals));
        while ($decimals < $scale && $value % (10 ** ($scale - $decimals)) !== 0) {
            $decimals++;
        }
        $text = \Radiance\Money::to_decimal(\Radiance\Money::rescale($value, $scale, $decimals), $decimals);
        if ($grouping) {
            $parts = explode('.', $text);
            $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = implode('.', $parts);
        }

        return $text;
    }

    /**
     * A file name for an uploaded item picture: its own name, kept to letters, digits, - _ . (OSPOS kept the original
     * name), made unique in the folder, with the extension the image really is
     */
    public static function picture_name(string $original, string $extension, callable $exists): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '_', $base);
        $base = trim((string) $base, '_');
        if ($base === '') {
            $base = 'item';
        }
        $base = substr($base, 0, 80);
        $name = $base . '.' . $extension;
        for ($i = 1; $exists($name); $i++) {
            $name = $base . $i . '.' . $extension;
        }

        return $name;
    }
}

<?php
require_once dirname(__DIR__) . '/table/Table_list.php';
/**
 * The items list query (the search, the found rows and Items::search's filters), for
 * modules/table. Plain PHP (no framework, no connection), unit-tested.
 *
 * The rows:
 * - an item is listed when it has an inventory row in the date range (EXISTS on {inventory}'s trans_date, so no
 *   GROUP BY is needed) and a quantity row at the chosen stock location;
 * - search: name, barcode, id, supplier company, category (LIKE '%text%'); with "Search Attributes" and attribute
 *   definitions shown on items: the item's attribute values instead, as "definition_value|..." text;
 * - filters: Empty Barcode (no barcode), Out Of Stock (quantity <= 0, as its label
 *   says), Serialized, No Description, Deleted, Temporary;
 * - not temporary unless that filter is on; not deleted unless "Deleted" is on;
 * - sortable: id, barcode, name, category, wholesale, retail, profit (retail - wholesale), quantity; the default
 *   is the item id, the order shown before a column is clicked.
 */
final class Items_list
{
    /** The "[Select]" filters, in the menu's order, with their language keys */
    public const FILTERS = [
        'empty_upc' => 'items_empty_upc_items',
        'low_inventory' => 'items_low_inventory_items',
        'is_serialized' => 'items_serialized_items',
        'no_description' => 'items_no_description_items',
        'search_custom' => 'items_search_attributes',
        'temporary' => 'items_temp',
    ];

    /**
     * radiance-pos's own filter, after the others (#101): the items that look VAT-exempt by law (Vat_exempt_store), offered
     * only where the shop gets those suggestions; its ids are worked out in PHP and passed to spec()
     */
    public const VAT_EXEMPT = 'vat_exempt';

    /** The list's sortable columns: request key (the column's field) => SQL */
    public const SORTABLE = [
        'items.item_id' => 'items.item_id',
        'item_number' => 'items.item_number',
        'name' => 'items.name',
        'category' => 'items.category',
        'cost_price' => 'items.cost_price',
        'unit_price' => 'items.unit_price',
        'profit' => '(items.unit_price - items.cost_price)',
        'quantity' => 'item_quantities.quantity',
    ];

    /** The columns the search box looks in (Item::search) */
    public const SEARCH = ['items.name', 'items.item_number', 'items.item_id', 'suppliers.company_name', 'items.category'];

    /**
     * The filters of a request (Items::search), checked: dates as YYYY-MM-DD (else 2010-01-01 to today, the
     * defaults), the location among the allowed ones (else the default), the known filter names only
     * @param array<string, mixed> $get
     * @param list<int> $allowed_locations
     * @return array{start_date: string, end_date: string, location_id: int, flags: array<string, bool>, vat_exempt: bool}
     */
    public static function filters(array $get, array $allowed_locations, int $default_location, string $today): array
    {
        $date = static function (mixed $value, string $default): string {
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $value;
            }

            return $default;
        };
        $location = is_scalar($get['stock_location'] ?? null) ? (int) $get['stock_location'] : $default_location;
        if (!in_array($location, $allowed_locations, true)) {
            $location = $default_location;
        }
        $flags = array_fill_keys(array_keys(self::FILTERS), false);
        $vat_exempt = false;
        foreach (is_array($get['filters'] ?? null) ? $get['filters'] : [] as $name) {
            if (is_string($name) && isset($flags[$name])) {
                $flags[$name] = true;
            }
            $vat_exempt = $vat_exempt || $name === self::VAT_EXEMPT;
        }

        return [
            'start_date' => $date($get['start_date'] ?? null, '2010-01-01'),
            'end_date' => $date($get['end_date'] ?? null, $today),
            'location_id' => $location,
            'flags' => $flags,
            'vat_exempt' => $vat_exempt,
            // Active / Archived / All (Table_list::status, the owner's table standard), in place of the "Deleted" filter
            'status' => Table_list::status($get),
        ];
    }

    /**
     * Table_query's spec for the filters
     * @param array{start_date: string, end_date: string, location_id: int, flags: array<string, bool>} $filters
     * @param list<int> $definition_ids attribute definitions shown on items (Attribute::SHOW_IN_ITEMS, not groups)
     * @param string $date_format SQLite strftime() format of the shop's date format (for searching dates)
     * @param list<int>|null $vat_exempt_ids the suggested VAT-exempt items (Vat_exempt_store::all), for that filter
     * @return array<string, mixed>
     */
    public static function spec(array $filters, array $definition_ids, string $date_format = '%m/%d/%Y', ?array $vat_exempt_ids = null): array
    {
        $flags = $filters['flags'];
        $end = (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d');
        $where = [
            // the day of trans_date BETWEEN start AND end, as a range the index reads
            'EXISTS (SELECT 1 FROM {inventory} inventory WHERE inventory.trans_items = items.item_id AND inventory.trans_date >= :start_date AND inventory.trans_date < :end_date)',
        ];
        $status = Table_list::status_where($filters['status'] ?? 'active', 'items.deleted');
        if ($status !== null) {
            $where[] = $status;
        }
        $params = [
            'location_id' => $filters['location_id'],
            'start_date' => $filters['start_date'],
            'end_date' => $end,
        ];
        if ($flags['empty_upc']) {
            $where[] = 'items.item_number IS NULL';
        }
        if ($flags['low_inventory']) {
            $where[] = 'item_quantities.quantity <= 0';
        }
        if ($flags['is_serialized']) {
            $where[] = 'items.is_serialized = 1';
        }
        if ($flags['no_description']) {
            $where[] = "items.description = ''";
        }
        $where[] = $flags['temporary'] ? 'items.item_type = 3' : 'items.item_type IN (0, 1, 2)';
        if (!empty($filters['vat_exempt']) && $vat_exempt_ids !== null) {
            $ids = array_values(array_filter(array_map('intval', $vat_exempt_ids), static fn (int $id): bool => $id > 0));
            $where[] = $ids === [] ? '0 = 1' : 'items.item_id IN (' . implode(', ', $ids) . ')';
        }

        $search = self::SEARCH;
        $definition_ids = array_values(array_map('intval', $definition_ids));
        if ($flags['search_custom'] && $definition_ids !== []) {
            // the attribute values LIKE '%text%': text, date and decimal values, each a
            // "definition_id_value" joined with |
            $links = '{attribute_links} al LEFT JOIN {attribute_values} av ON av.attribute_id = al.attribute_id'
                . ' WHERE al.item_id = items.item_id AND al.receiving_id IS NULL AND al.sale_id IS NULL AND al.definition_id IN (' . implode(', ', $definition_ids) . ')';
            $format = str_replace("'", "''", $date_format);
            $search = [
                "(SELECT group_concat(al.definition_id || COALESCE('_' || av.attribute_value, ''), '|') FROM $links)",
                "(SELECT group_concat(al.definition_id || COALESCE('_' || strftime('$format', av.attribute_date), ''), '|') FROM $links)",
                "(SELECT group_concat(al.definition_id || COALESCE('_' || printf('%.3f', av.attribute_decimal / 1000.0), ''), '|') FROM $links)",
            ];
        }

        return [
            'select' => 'items.item_id, items.item_number, items.name, items.category, items.description, items.cost_price, items.unit_price,'
                . ' (items.unit_price - items.cost_price) AS profit, item_quantities.quantity, items.reorder_level, items.pic_filename,'
                . ' items.tax_category_id, tax_categories.tax_category, items.pack_name, items.deleted, items.item_type, items.is_serialized,'
                . ' items.supplier_id, suppliers.company_name',
            'from' => '{items} items'
                . ' JOIN {item_quantities} item_quantities ON item_quantities.item_id = items.item_id AND item_quantities.location_id = :location_id'
                . ' LEFT JOIN {suppliers} suppliers ON suppliers.person_id = items.supplier_id'
                . ' LEFT JOIN {tax_categories} tax_categories ON tax_categories.tax_category_id = items.tax_category_id',
            'where' => $where,
            'params' => $params,
            'sortable' => self::SORTABLE,
            'search' => $search,
            'default_sort' => ['items.item_id', 'asc'],
            'tiebreak' => 'items.item_id',
        ];
    }

    /** PHP date() letters of the shop's date format -> SQLite strftime() */
    public static function strftime_format(string $php_format): string
    {
        return strtr($php_format, ['d' => '%d', 'j' => '%d', 'm' => '%m', 'n' => '%m', 'Y' => '%Y', 'y' => '%Y', 'H' => '%H', 'i' => '%M', 's' => '%S']);
    }

    /**
     * The date range menu (the ranges the shops know, same order and wording): label key =>
     * [from, to] as YYYY-MM-DD
     * @return array<string, array{0: string, 1: string}>
     */
    public static function date_ranges(DateTimeImmutable $today, int $financial_year_month): array
    {
        $d = static fn (DateTimeImmutable $x): string => $x->format('Y-m-d');
        $y = (int) $today->format('Y');
        $m = (int) $today->format('n');
        $day = (int) $today->format('j');
        $at = static fn (int $year, int $month, int $dom): DateTimeImmutable => (new DateTimeImmutable())->setDate($year, $month, $dom)->setTime(0, 0);
        $fy = max(1, min(12, $financial_year_month));
        // mktime(0,0,0, financial_year, 1, Y) .. end of this month next year (the menu's own, odd, end date)
        return [
            'datepicker_today' => [$d($today), $d($today)],
            'datepicker_today_last_year' => [$d($at($y - 1, $m, $day)), $d($at($y - 1, $m, $day))],
            'datepicker_yesterday' => [$d($today->modify('-1 day')), $d($today->modify('-1 day'))],
            'datepicker_last_7' => [$d($today->modify('-6 days')), $d($today)],
            'datepicker_last_30' => [$d($today->modify('-29 days')), $d($today)],
            'datepicker_this_month' => [$d($at($y, $m, 1)), $d($at($y, $m + 1, 1)->modify('-1 day'))],
            'datepicker_same_month_to_same_day_last_year' => [$d($at($y - 1, $m, 1)), $d($at($y - 1, $m, $day))],
            'datepicker_same_month_last_year' => [$d($at($y - 1, $m, 1)), $d($at($y - 1, $m + 1, 1)->modify('-1 day'))],
            'datepicker_last_month' => [$d($at($y, $m - 1, 1)), $d($at($y, $m, 1)->modify('-1 day'))],
            'datepicker_this_year' => [$d($at($y, 1, 1)), $d($at($y + 1, $m, 1)->modify('-1 day'))],
            'datepicker_last_year' => [$d($at($y - 1, 1, 1)), $d($at($y, 1, 1)->modify('-1 day'))],
            'datepicker_this_financial_year' => [$d($at($y, $fy, 1)), $d($at($y + 1, $m, 1)->modify('-1 day'))],
            'datepicker_last_financial_year' => [$d($at($y - 1, $fy, 1)), $d($at($y, $fy, 1)->modify('-1 day'))],
            'datepicker_all_time' => ['2010-01-01', $d($today)],
        ];
    }
}

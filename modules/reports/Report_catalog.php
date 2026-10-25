<?php
/**
 * Every report of RadOSPOS's Reports controller, as its page draws it: the grant it needs, its inputs (the filter
 * kind of helpers/report_helper.php), how it is drawn (views/reports/tabular.php, tabular_details.php, graphical.php)
 * and its columns as the report models' getDataColumns() list them (title, 'sorter' => date_sorter / number_sorter,
 * 'sortable' => false, 'visible' => false). The figures themselves come from the engine (bin/rpos-report,
 * reports/README.md); this file only says which of its columns a page shows, in which order, under which title.
 * Plain PHP (no framework, no connection), unit-tested.
 */
final class Report_catalog
{
    /** The money summaries' columns (Summary_report subclasses), after their own first ones */
    private const MONEY = [
        ['subtotal', 'reports_subtotal', 'number'],
        ['tax', 'reports_tax', 'number'],
        ['total', 'reports_total', 'number'],
        ['cost', 'reports_cost', 'number'],
        ['profit', 'reports_profit', 'number'],
    ];

    /** A detailed / specific sale's lines (Detailed_sales::getDataColumns()['details'] and the specific reports') */
    private const SALE_LINES = [
        ['name', 'reports_name'],
        ['category', 'reports_category'],
        ['item_number', 'reports_item_number'],
        ['description', 'reports_description'],
        ['quantity', 'reports_quantity'],
        ['subtotal', 'reports_subtotal'],
        ['tax', 'reports_tax'],
        ['total', 'reports_total'],
        ['cost', 'reports_cost'],
        ['profit', 'reports_profit'],
        ['discount', 'reports_discount'],
    ];

    /** The summary row as the summary reports' models give it (Summary_report::getSummaryData) */
    public const SUMMARY_LABELS = 'reports_';

    /**
     * One report: perm (the grant), kind (its inputs, report_filter_kind), view (tabular / details / graphical),
     * title (language key), columns (list of [key, title key, sorter?, options?]), details, chart
     * @return array<string, mixed>|null
     */
    public static function get(string $report): ?array
    {
        $all = self::all();

        return $all[$report] ?? null;
    }

    /** @return list<string> every report name, as the engine lists them (rpos-report --list) */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    /**
     * The grant a report needs (Reports::__construct's reports_<submodule>). RadOSPOS took the submodule from the
     * last word of the method name, so Sales Taxes and Expenses opened with reports_taxes and reports_categories while
     * the Reports page lists them by reports_sales_taxes and reports_expenses_categories: here a report needs the
     * grant its link is listed by.
     */
    public static function permission(string $report): ?string
    {
        if ($report === self::OPERATIONS_REPORT) {
            return self::OPERATIONS_PERMISSION;
        }

        return self::get($report)['perm'] ?? null;
    }

    /**
     * The operations heatmap (#112, Report_operations_page): a graphical report of radiance-pos's own, not the engine's
     * (it is not in names()), listed under Graphical Reports by its own grant (migrations/0019), of the shop's sales
     */
    public const OPERATIONS_REPORT = 'operations_heatmap';
    public const OPERATIONS_PERMISSION = 'reports_operations';

    /** "My sales": the one sales report of a person who sees only their own sales (#96), limited to them */
    public const OWN_SALES_REPORT = 'specific_employee';

    /**
     * What a report shows of the sales (#96; owner, 2026-10-25: "they should only be able to see their own sales at all
     * times"): 'shop' the shop's sales, so only for the people who may see them all (core/Grants::shop_sales): every
     * sales summary and chart (Transactions, categories, customers, suppliers, items, employees, taxes, sales taxes,
     * discounts, payments), My Dashboard, the operations heatmap (#112), the detailed Transactions and the specific customer / discount / supplier
     * reports. The engine adds these up over every cashier, so they are not offered at all rather than shown for one
     * person (a summary by customer or category of one cashier's sales is not the report the shop reads).
     * 'own': the specific employee report, which a person who may not see the shop's opens for themselves only.
     * 'none': not about sales: expenses, receivings, inventory (Item ratings counts units, the ordering's view).
     */
    public static function sales_scope(string $report): string
    {
        if ($report === self::OPERATIONS_REPORT) {
            return 'shop';
        }
        $def = self::get($report);
        if ($def === null || $report === 'summary_expenses_categories' || $report === 'graphical_summary_expenses_categories'
            || $report === 'detailed_receivings' || str_starts_with($report, 'inventory_')) {
            return 'none';
        }

        return $report === self::OWN_SALES_REPORT ? 'own' : 'shop';
    }

    /**
     * Whether a person with these grants opens a report: its own grant (Reports::__construct's reports_<submodule>), and
     * for a person who may not see the whole shop's sales (#96) never a report of the shop's sales, while "My sales"
     * (specific_employee, for themselves only) opens with Transactions' grant (reports_sales) as well as its own
     * @param list<string> $grants the person's permission ids
     */
    public static function may_open(string $report, array $grants, bool $shop_sales): bool
    {
        $permission = self::permission($report);
        if ($permission === null) {
            return false;
        }
        if ($shop_sales) {
            return in_array($permission, $grants, true);
        }

        return match (self::sales_scope($report)) {
            'shop' => false,
            'own' => in_array($permission, $grants, true) || in_array('reports_sales', $grants, true),
            default => in_array($permission, $grants, true),
        };
    }

    /** @return array<string, array<string, mixed>> */
    private static function all(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }
        $m = self::MONEY;
        $summary = [
            'sales' => ['reports_sales_summary_report', [['sale_date', 'reports_date', 'date'], ['sales', 'reports_sales', 'number'], ['quantity', 'reports_quantity', 'number'], ...$m],
                ['type' => 'line', 'labels_x' => 'reports_date', 'labels_y' => 'reports_revenue', 'currency' => true]],
            'categories' => ['reports_categories_summary_report', [['category', 'reports_category'], ['quantity', 'reports_quantity', 'number'], ...$m],
                ['type' => 'pie', 'currency' => true]],
            'expenses_categories' => ['reports_expenses_categories_summary_report', [['category_name', 'reports_expenses_category'], ['count', 'reports_count'],
                ['total_amount', 'reports_expenses_amount', 'number'], ['total_tax_amount', 'reports_expenses_tax_amount', 'number']],
                ['type' => 'pie', 'currency' => true]],
            'customers' => ['reports_customers_summary_report', [['customer_name', 'reports_customer'], ['sales', 'reports_sales', 'number'], ['quantity', 'reports_quantity', 'number'], ...$m],
                ['type' => 'hbar', 'labels_x' => 'reports_revenue', 'labels_y' => 'reports_customers', 'currency' => true]],
            'suppliers' => ['reports_suppliers_summary_report', [['supplier_name', 'reports_supplier'], ['quantity', 'reports_quantity'], ...$m],
                ['type' => 'pie', 'currency' => true]],
            'items' => ['reports_items_summary_report', [['item_name', 'reports_item'], ['category', 'reports_category'], ['unit_price', 'reports_unit_price', 'number'],
                ['quantity', 'reports_quantity', 'number'], ...$m],
                ['type' => 'hbar', 'labels_x' => 'reports_revenue', 'labels_y' => 'reports_items', 'currency' => true]],
            'employees' => ['reports_employees_summary_report', [['employee_name', 'reports_employee'], ['sales', 'reports_sales', 'number'], ['quantity', 'reports_quantity', 'number'], ...$m],
                ['type' => 'pie', 'currency' => true]],
            'taxes' => ['reports_taxes_summary_report', [['tax_name', 'reports_tax_name', null, ['sortable' => false]], ['tax_percent', 'reports_tax_percent', 'number'],
                ['report_count', 'reports_sales', 'number'], ['subtotal', 'reports_subtotal', 'number'], ['tax', 'reports_tax', 'number'], ['total', 'reports_total', 'number']],
                ['type' => 'pie', 'currency' => true]],
            'sales_taxes' => ['reports_sales_taxes_summary_report', [['reporting_authority', 'reports_authority'], ['jurisdiction_name', 'reports_jurisdiction'],
                ['tax_category', 'reports_tax_category'], ['tax_rate', 'reports_tax_rate', 'number'], ['tax', 'reports_tax', 'number']],
                ['type' => 'pie', 'currency' => true]],
            'discounts' => ['reports_discounts_summary_report', [['discount', 'reports_discount', 'number'], ['count', 'reports_count'], ['total', 'reports_total']],
                ['type' => 'bar', 'labels_x' => 'reports_discount', 'labels_y' => 'reports_count', 'currency' => false]],
            'payments' => ['reports_payments_summary_report', [['trans_group', 'reports_trans_group'], ['trans_type', 'reports_trans_type'], ['trans_sales', 'reports_sales'],
                ['trans_amount', 'reports_trans_amount'], ['trans_payments', 'reports_trans_payments'], ['trans_refunded', 'reports_trans_refunded'], ['trans_due', 'reports_trans_due']],
                ['type' => 'pie', 'currency' => true]],
        ];
        $all = [];
        foreach ($summary as $name => [$title, $columns, $chart]) {
            // report_filter_kind(): the payments CHART is not in its date-only list, so it has the sales inputs
            $kind = in_array($name, ['expenses_categories', 'payments'], true) ? 'date_only' : ($name === 'discounts' ? 'discounts' : 'sales');
            $all['summary_' . $name] = ['perm' => 'reports_' . $name, 'kind' => $kind, 'view' => 'tabular', 'title' => $title, 'columns' => self::columns($columns)];
            $all['graphical_summary_' . $name] = ['perm' => 'reports_' . $name, 'kind' => $name === 'payments' ? 'sales' : $kind, 'view' => 'graphical', 'title' => $title, 'chart' => $chart];
        }
        // My Dashboard (C-038): its link is in the Detailed list; RadOSPOS's filter kind for it is "sales" (its name
        // matches summary_*), the method reads the dates only
        $all['summary_dashboards'] = ['perm' => 'reports_dashboards', 'kind' => 'sales', 'view' => 'tabular', 'title' => 'reports_dashboards',
            'columns' => self::columns([['stock_location', 'reports_dashboards_branch'], ['base_price', 'reports_dashboards_base_price'],
                ['sale_price', 'reports_dashboards_sale_price'], ['profit', 'reports_profit']])];

        $sale_head = [['id', 'reports_sale_id'], ['type_code', 'reports_code_type'], ['sale_time', 'reports_date', 'date'], ['quantity', 'reports_quantity']];
        $sale_tail = [...$m, ['payment_type', 'reports_payment_type', null, ['sortable' => false]], ['comment', 'reports_comments', null, ['visible' => false]]];
        $all['detailed_sales'] = ['perm' => 'reports_sales', 'kind' => 'sales', 'view' => 'details', 'title' => 'reports_detailed_sales_report', 'edit' => 'sales',
            'columns' => self::columns([...$sale_head, ['employee_name', 'reports_sold_by'], ['customer_name', 'reports_sold_to'], ...$sale_tail]),
            'details' => self::SALE_LINES, 'attributes' => 2];
        $all['specific_customer'] = ['perm' => 'reports_customers', 'kind' => 'customer', 'view' => 'details', 'title' => null, 'entity' => 'customer', 'edit' => 'sales',
            'columns' => self::columns([...$sale_head, ['employee_name', 'reports_sold_by'], ...$sale_tail]), 'details' => self::SALE_LINES];
        $all['specific_employee'] = ['perm' => 'reports_employees', 'kind' => 'specific', 'view' => 'details', 'title' => null, 'entity' => 'employee', 'edit' => 'sales',
            'columns' => self::columns([...$sale_head, ['customer_name', 'reports_sold_to'], ...$sale_tail]), 'details' => self::SALE_LINES];
        $all['specific_discount'] = ['perm' => 'reports_discounts', 'kind' => 'specific_discount', 'view' => 'details', 'title' => null, 'entity' => 'discount', 'edit' => 'sales',
            'columns' => self::columns([...$sale_head, ['employee_name', 'reports_sold_by'], ['customer_name', 'reports_sold_to'], ...$sale_tail]), 'details' => self::SALE_LINES];
        $all['specific_supplier'] = ['perm' => 'reports_suppliers', 'kind' => 'specific', 'view' => 'tabular', 'title' => null, 'entity' => 'supplier',
            'columns' => self::columns([['id', 'reports_sale_id'], ['type_code', 'reports_code_type'], ['sale_time', 'reports_date', 'date'], ['name', 'reports_name'],
                ['category', 'reports_category'], ['item_number', 'reports_item_number'], ['quantity', 'reports_quantity'], ...$m, ['discount', 'reports_discount']])];
        $all['detailed_receivings'] = ['perm' => 'reports_receivings', 'kind' => 'receivings', 'view' => 'details', 'title' => 'reports_detailed_receivings_report', 'edit' => 'receivings',
            'columns' => self::columns([['id', 'reports_receiving_id'], ['receiving_time', 'reports_date', 'date'], ['quantity', 'reports_quantity'],
                ['employee_name', 'reports_received_by'], ['supplier_name', 'reports_supplied_by'], ['total', 'reports_total', 'number'],
                ['payment_type', 'reports_payment_type'], ['comment', 'reports_comments', null, ['visible' => false]], ['reference', 'receivings_reference']]),
            'details' => [['item_number', 'reports_item_number'], ['name', 'reports_name'], ['category', 'reports_category'], ['quantity', 'reports_quantity'],
                ['total', 'reports_total'], ['discount', 'reports_discount']], 'attributes' => 4];

        $all['inventory_low'] = ['perm' => 'reports_inventory', 'kind' => '', 'view' => 'tabular', 'title' => 'reports_inventory_low_report',
            'columns' => self::columns([['item_name', 'reports_item_name'], ['item_number', 'reports_item_number'], ['quantity', 'reports_quantity'],
                ['reorder_level', 'reports_reorder_level'], ['location_name', 'reports_stock_location']])];
        $all['inventory_summary'] = ['perm' => 'reports_inventory', 'kind' => 'inventory', 'view' => 'tabular', 'title' => 'reports_inventory_summary_report',
            'columns' => self::columns([['item_name', 'reports_item_name'], ['item_number', 'reports_item_number'], ['category', 'reports_category'],
                ['quantity', 'reports_quantity'], ['reorder_level', 'reports_reorder_level'], ['location_name', 'reports_stock_location'],
                ['cost_price', 'reports_cost_price', 'number'], ['unit_price', 'reports_unit_price', 'number'], ['subtotal', 'reports_sub_total_value', 'number']])];
        // Item ratings (C-040): one column per stock location between the name and the counts (Inventory_rating)
        $all['inventory_rating'] = ['perm' => 'reports_inventory', 'kind' => 'inventory', 'view' => 'tabular', 'title' => 'reports_inventory_rating_report',
            'columns' => self::columns([['item_name', 'reports_item_name'], ['last_week_purchased', 'reports_rating_last_7_days'],
                ['last_month_purchased', 'reports_rating_last_30_days'], ['item_rating_percentage', 'reports_rating']]), 'location_columns' => true];

        return $all;
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string|null, 3?: array<string, bool>}> $list
     * @return list<array{key: string, title: string, sorter: string|null, sortable: bool, visible: bool}>
     */
    private static function columns(array $list): array
    {
        $out = [];
        foreach ($list as $c) {
            $options = $c[3] ?? [];
            $out[] = ['key' => $c[0], 'title' => $c[1], 'sorter' => $c[2] ?? null, 'sortable' => $options['sortable'] ?? true, 'visible' => $options['visible'] ?? true];
        }

        return $out;
    }

    /**
     * The Reports page's three groups (views/reports/listing.php): Graphical and Summary list every reports_* grant
     * but inventory, receivings, dashboards and remittances, in the grants' order, named by the grant's language line
     * (show_report: a grant without a line is left out); Detailed lists My Dashboard, Transactions, Receivings and the
     * four specific reports by their own grants; Inventory needs reports_inventory. "My Employee Remittance" has no
     * report behind it (C-039) and is left out (DECISIONS Q12).
     * A person who may not see the whole shop's sales (#96, $shop_sales false) is listed only what may_open() lets them
     * open: no report of the shop's sales, and in Detailed one "My sales" (their own specific employee report) in place of
     * Transactions and Employees, with either grant.
     * @param list<string> $grants the person's permission ids, in the order the page lists them
     * @param callable(string): string $line the language line ('' when the key has none)
     * @return array{graphical: list<array{0: string, 1: string}>, summary: list<array{0: string, 1: string}>, detailed: list<array{0: string, 1: string}>, inventory: list<array{0: string, 1: string}>|null}
     */
    public static function listing(array $grants, callable $line, bool $shop_sales = true): array
    {
        if (!$shop_sales) {
            $all = self::listing($grants, $line);
            $open = static fn (array $links): array => array_values(array_filter($links, static fn (array $l): bool => self::may_open($l[0], $grants, false)));
            $detailed = [];
            foreach ($all['detailed'] as $link) {
                if (self::sales_scope($link[0]) === 'none') {
                    $detailed[] = $link;
                }
            }
            if (self::may_open(self::OWN_SALES_REPORT, $grants, false) && ($text = $line('rpos_reports_my_sales')) !== '') {
                array_unshift($detailed, [self::OWN_SALES_REPORT, $text]);
            }

            return ['graphical' => $open($all['graphical']), 'summary' => $open($all['summary']), 'detailed' => $detailed, 'inventory' => $all['inventory']];
        }
        $out = ['graphical' => [], 'summary' => [], 'detailed' => [], 'inventory' => null];
        $label = static function (string $key) use ($line): string {
            $text = $line($key);

            return ($text === '' || $text === $key . ' (TBD)') ? '' : $text;
        };
        foreach ($grants as $grant) {
            if (!preg_match('/reports_/', $grant) || preg_match('/(inventory|receivings|dashboards|remittances)/', $grant)) {
                continue;
            }
            $name = (string) preg_replace('/reports_(.*)/', '$1', $grant);
            $text = $label($grant);
            if ($text === '') {
                continue;
            }
            // the operations heatmap (#112): a graphical report only, in its grant's place
            if ($grant === self::OPERATIONS_PERMISSION) {
                $out['graphical'][] = [self::OPERATIONS_REPORT, $text];
                continue;
            }
            if (isset(self::all()['graphical_summary_' . $name])) {
                $out['graphical'][] = ['graphical_summary_' . $name, $text];
            }
            if (isset(self::all()['summary_' . $name])) {
                $out['summary'][] = ['summary_' . $name, $text];
            }
        }
        $has = static fn (string $permission): bool => in_array($permission, $grants, true);
        foreach ([['summary_dashboards', 'reports_dashboards'], ['detailed_sales', 'reports_sales'], ['detailed_receivings', 'reports_receivings'],
            ['specific_customer', 'reports_customers'], ['specific_discount', 'reports_discounts'], ['specific_employee', 'reports_employees'],
            ['specific_supplier', 'reports_suppliers']] as [$report, $permission]) {
            if ($has($permission) && ($text = $label($permission)) !== '') {
                $out['detailed'][] = [$report, $text];
            }
        }
        if ($has('reports_inventory')) {
            $out['inventory'] = [];
            foreach (['inventory_low' => 'reports_inventory_low', 'inventory_rating' => 'reports_inventory_rating', 'inventory_summary' => 'reports_inventory_summary'] as $report => $key) {
                if (($text = $label($key)) !== '') {
                    $out['inventory'][] = [$report, $text];
                }
            }
        }

        return $out;
    }
}

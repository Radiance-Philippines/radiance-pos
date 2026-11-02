<?php
/**
 * Every report, as its page draws it: the grant it needs, its inputs (the filter
 * kind), how it is drawn (tabular, tabular with details, graphical)
 * and its columns as the report models list them (title, 'sorter' => date_sorter / number_sorter,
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
     * The grant a report needs (reports_<submodule>): a report needs the grant its link is listed by, so
     * Sales Taxes and Expenses need reports_sales_taxes and reports_expenses_categories (never the last word of the
     * method name: reports_taxes and reports_categories).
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

    /** The ways a report is seen (#187), in the order the Reports page and a report's toggle show them */
    public const VIEWS = ['graph', 'table', 'detail'];

    /**
     * The reports with "After expenses" under their Profit (#211; owner, 2026-11-02: "kagaya ng tax na suggestive, gumawa
     * den ng parang suggestive minus yung expenses"): a guide as "After tax" is, on every report that shows the profit of
     * the shop's sales over its dates (or of one branch, its Stock location): Transactions (graph, table, detail), the
     * categories, items, suppliers, customers and employees (graph, table) and Branches (My Dashboard, each branch's row
     * its own too). Not the specific reports of one customer, employee, supplier or discount ("My sales" with them): the
     * shop's expenses are no one person's.
     */
    public const AFTER_EXPENSES_REPORTS = ['graphical_summary_sales', 'summary_sales', 'detailed_sales',
        'graphical_summary_categories', 'summary_categories', 'graphical_summary_items', 'summary_items',
        'graphical_summary_suppliers', 'summary_suppliers', 'graphical_summary_customers', 'summary_customers',
        'graphical_summary_employees', 'summary_employees', 'summary_dashboards'];

    /**
     * The kinds of sale it is shown for (#211): completed sales and returns, completed sales; never quotes, work orders,
     * cancelled sales or returns alone
     */
    public const AFTER_EXPENSES_TYPES = ['complete', 'sales'];

    /** The grant that shows the shop's expenses in Reports (the Expenses report's): "After expenses" only with it */
    public const EXPENSES_PERMISSION = 'reports_expenses_categories';

    /** Whether a report is one with "After expenses" (#211) */
    public static function shows_after_expenses(string $report): bool
    {
        return in_array($report, self::AFTER_EXPENSES_REPORTS, true);
    }

    /**
     * The Reports page by subject (#187; owner, 2026-10-31: "its hard to navigate the reports"; his choice in the dialog:
     * "By subject"): each report once, under what it is about, with the views it has: a graph (graphical_summary_*, the
     * operations heatmap), a table (summary_*, inventory_*, My Dashboard) and the detail (detailed_*, specific_*).
     * subject => icon (core/ModuleIcons, the menu's own), title, rows: row => label, hint (what it answers), aliases
     * (its older names, found by the search box), views: view => report. "My sales" (#96) takes its report from the
     * employees' row for a person who sees only their own sales (subjects()); every other report is in one row only.
     */
    public const SUBJECTS = [
        'sales' => ['icon' => 'sales', 'title' => 'rpos_reports_subject_sales', 'rows' => [
            'my_sales' => ['label' => 'rpos_reports_my_sales', 'hint' => 'rpos_reports_hint_my_sales', 'aliases' => [], 'views' => []],
            'transactions' => ['label' => 'reports_sales', 'hint' => 'rpos_reports_hint_transactions', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_sales', 'table' => 'summary_sales', 'detail' => 'detailed_sales']],
            'payments' => ['label' => 'reports_payments', 'hint' => 'rpos_reports_hint_payments', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_payments', 'table' => 'summary_payments']],
            'discounts' => ['label' => 'reports_discounts', 'hint' => 'rpos_reports_hint_discounts', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_discounts', 'table' => 'summary_discounts', 'detail' => 'specific_discount']],
            'busy_hours' => ['label' => 'rpos_reports_busy_hours', 'hint' => 'rpos_reports_hint_busy_hours', 'aliases' => ['reports_operations'],
                'views' => ['graph' => self::OPERATIONS_REPORT]],
            'branches' => ['label' => 'rpos_reports_branches', 'hint' => 'rpos_reports_hint_branches', 'aliases' => ['reports_dashboards'],
                'views' => ['table' => 'summary_dashboards']],
        ]],
        'stock' => ['icon' => 'items', 'title' => 'rpos_reports_subject_stock', 'rows' => [
            'items' => ['label' => 'reports_items', 'hint' => 'rpos_reports_hint_items', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_items', 'table' => 'summary_items']],
            'categories' => ['label' => 'reports_categories', 'hint' => 'rpos_reports_hint_categories', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_categories', 'table' => 'summary_categories']],
            'low_stock' => ['label' => 'reports_inventory_low', 'hint' => 'rpos_reports_hint_low_stock', 'aliases' => ['reports_inventory'],
                'views' => ['table' => 'inventory_low']],
            'stock_in_all' => ['label' => 'reports_inventory_summary', 'hint' => 'rpos_reports_hint_stock_in_all', 'aliases' => ['reports_inventory'],
                'views' => ['table' => 'inventory_summary']],
            'item_ratings' => ['label' => 'reports_inventory_rating', 'hint' => 'rpos_reports_hint_item_ratings', 'aliases' => ['reports_inventory'],
                'views' => ['table' => 'inventory_rating']],
        ]],
        'people' => ['icon' => 'customers', 'title' => 'rpos_reports_subject_people', 'rows' => [
            'customers' => ['label' => 'reports_customers', 'hint' => 'rpos_reports_hint_customers', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_customers', 'table' => 'summary_customers', 'detail' => 'specific_customer']],
            'employees' => ['label' => 'reports_employees', 'hint' => 'rpos_reports_hint_employees', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_employees', 'table' => 'summary_employees', 'detail' => 'specific_employee']],
            'suppliers' => ['label' => 'reports_suppliers', 'hint' => 'rpos_reports_hint_suppliers', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_suppliers', 'table' => 'summary_suppliers', 'detail' => 'specific_supplier']],
        ]],
        'money_out' => ['icon' => 'expenses', 'title' => 'rpos_reports_subject_money_out', 'rows' => [
            'expenses' => ['label' => 'reports_expenses_categories', 'hint' => 'rpos_reports_hint_expenses', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_expenses_categories', 'table' => 'summary_expenses_categories']],
            'receivings' => ['label' => 'reports_receivings', 'hint' => 'rpos_reports_hint_receivings', 'aliases' => [],
                'views' => ['detail' => 'detailed_receivings']],
        ]],
        'taxes' => ['icon' => 'taxes', 'title' => 'rpos_reports_subject_taxes', 'rows' => [
            'taxes' => ['label' => 'reports_taxes', 'hint' => 'rpos_reports_hint_taxes', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_taxes', 'table' => 'summary_taxes']],
            'sales_taxes' => ['label' => 'reports_sales_taxes', 'hint' => 'rpos_reports_hint_sales_taxes', 'aliases' => [],
                'views' => ['graph' => 'graphical_summary_sales_taxes', 'table' => 'summary_sales_taxes']],
        ]],
    ];

    /** The subject and row "My sales" is drawn in, for a person who sees only their own sales (#96) */
    private const OWN_SALES_ROW = ['sales', 'my_sales'];

    /**
     * Where a report is on the Reports page by subject (#187): [subject, row, view], or null for no such report
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function place(string $report): ?array
    {
        foreach (self::SUBJECTS as $subject => $def) {
            foreach ($def['rows'] as $row => $line) {
                foreach ($line['views'] as $view => $name) {
                    if ($name === $report) {
                        return [$subject, $row, $view];
                    }
                }
            }
        }

        return null;
    }

    /**
     * A report's other views this person opens (#187: the Graph / Table / Detail toggle at the top of a report): view =>
     * report, the report itself among them, in VIEWS order; only those may_open() lets them open. A person who sees only
     * their own sales has My sales alone (its graph and table are the whole shop's employees).
     * @param list<string> $grants
     * @return array<string, string>
     */
    public static function views(string $report, array $grants, bool $shop_sales): array
    {
        $place = self::place($report);
        if ($place === null) {
            return [];
        }
        $out = [];
        foreach (self::SUBJECTS[$place[0]]['rows'][$place[1]]['views'] as $view => $name) {
            if (self::may_open($name, $grants, $shop_sales)) {
                $out[$view] = $name;
            }
        }

        return $out;
    }

    /**
     * The Reports page by subject (#187), made from the links listing() gives this person (the grants exactly as
     * before): each linked report in its row, at its view; a row without a link left out, a subject without a row (and,
     * for Taxes & BIR, without a BIR form or the activity log) left out. A person who sees only their own sales (#96)
     * has the employee report as "My sales", first under Sales. A report listing() gives that no row holds (none today,
     * tests/ReportsSubjectsTest) is kept as a row of its own under Sales, so nothing reachable is ever lost.
     * @param array{graphical: list<array{0: string, 1: string}>, summary: list<array{0: string, 1: string}>, detailed: list<array{0: string, 1: string}>, inventory: list<array{0: string, 1: string}>|null} $groups listing()'s
     * @param list<array{0: string, 1: string}> $bir Bir_catalog::listing()'s [path, title key]
     * @param bool $records the activity log (#97) is this person's (the Settings grant or Radiance support)
     * @return list<array{subject: string, icon: string, title: string, rows: list<array{row: string, label: string, hint: string, aliases: list<string>, text: string, views: array<string, string>}>, slots: list<string>, bir: list<array{0: string, 1: string}>, records: bool}>
     */
    public static function subjects(array $groups, array $bir = [], bool $records = false, bool $shop_sales = true): array
    {
        $found = [];
        foreach ([$groups['graphical'], $groups['summary'], $groups['detailed'], $groups['inventory'] ?? []] as $links) {
            foreach ($links as [$report, $text]) {
                $place = !$shop_sales && $report === self::OWN_SALES_REPORT ? [...self::OWN_SALES_ROW, 'detail'] : self::place($report);
                $place ??= ['sales', $report, 'table'];
                $found[$place[0]][$place[1]]['views'][$place[2]] = $report;
                $found[$place[0]][$place[1]]['text'] ??= $text;
            }
        }
        $out = [];
        foreach (self::SUBJECTS as $subject => $def) {
            $rows = [];
            $slots = [];
            $known = $def['rows'];
            foreach ($found[$subject] ?? [] as $row => $_) {
                $known[$row] ??= ['label' => '', 'hint' => '', 'aliases' => [], 'views' => []];
            }
            foreach ($known as $row => $line) {
                if (!isset($found[$subject][$row])) {
                    continue;
                }
                $views = [];
                foreach (self::VIEWS as $view) {
                    if (isset($found[$subject][$row]['views'][$view])) {
                        $views[$view] = $found[$subject][$row]['views'][$view];
                        $slots[$view] = true;
                    }
                }
                $rows[] = ['row' => $row, 'label' => $line['label'], 'hint' => $line['hint'], 'aliases' => $line['aliases'],
                    'text' => (string) $found[$subject][$row]['text'], 'views' => $views];
            }
            $tile_bir = $subject === 'taxes' ? $bir : [];
            $tile_records = $subject === 'taxes' && $records;
            if ($rows === [] && $tile_bir === [] && !$tile_records) {
                continue;
            }
            $out[] = ['subject' => $subject, 'icon' => $def['icon'], 'title' => $def['title'], 'rows' => $rows,
                'slots' => array_values(array_filter(self::VIEWS, static fn (string $v): bool => isset($slots[$v]))), 'bir' => $tile_bir, 'records' => $tile_records];
        }

        return $out;
    }

    /**
     * Where each tile of subjects() sits (#187: a bento, no gaps, the whole width; public/css/rpos-reports.css 7.):
     * laptop three columns, tablet two, phone one. Taxes & BIR with three or more BIR forms runs across the whole width
     * under the others (its rows side by side), when the others fill a row; else it is one more tile. Laptop with four
     * tiles: the first two as tall as the third and fourth stacked beside them (Sales | Items & stock | People over
     * Money out). The last tile of a row left part empty takes the rest of it.
     * @param list<array{subject: string, bir: list<mixed>}> $subjects
     * @return array<string, list<string>> subject => its classes (is-wide-d / is-wide-t, is-tall-d, is-rest-d-2 / -3, is-rest-t)
     */
    public static function bento(array $subjects): array
    {
        $out = [];
        foreach ($subjects as $tile) {
            $out[$tile['subject']] = [];
        }
        $wide = null;
        foreach ($subjects as $tile) {
            if ($tile['subject'] === 'taxes' && count($tile['bir']) >= 3) {
                $wide = 'taxes';
            }
        }
        foreach (['d' => 3, 't' => 2] as $screen => $columns) {
            $plain = array_values(array_filter(array_keys($out), static fn (string $s): bool => $s !== $wide));
            if ($wide !== null && count($plain) >= $columns) {
                $out[$wide][] = 'is-wide-' . $screen;
            } elseif ($wide !== null) {
                $plain[] = $wide;
            }
            $n = count($plain);
            if ($screen === 'd' && $n === 4) {
                $out[$plain[0]][] = 'is-tall-d';
                $out[$plain[1]][] = 'is-tall-d';
                continue;
            }
            $rest = $columns - ($n - 1) % $columns;
            if ($n > 0 && $rest > 1) {
                $out[$plain[$n - 1]][] = $screen === 'd' ? 'is-rest-d-' . $rest : 'is-rest-t';
            }
        }

        return $out;
    }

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
        // My Dashboard (C-038): its link is in the Detailed list; its filter kind is "sales" (its name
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

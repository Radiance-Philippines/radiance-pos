<?php
/**
 * Daily Sales / Arawang benta (RadOSPOS Sales::manage + search, models/Sale.php search(), get_found_rows(),
 * get_payments_summary(), helpers/tabular_helper.php get_sale_data_row / _last_row / payments summary), for
 * modules/table. Plain PHP (no framework, no connection), unit-tested.
 *
 * The figures are OSPOS's SQL, in the shop file's whole numbers (prices in centavos, quantities in thousandths, tax
 * amounts in ten-thousandths), so they sort and add up exactly:
 *   amount_due      = ROUND(SUM(line price less its rounded percent discount), currency decimals)
 *                     + the added taxes (tax type 1, unrounded, as Sale::search sums them)
 *                     + the cash adjustment once per sale LINE (OSPOS joins the payments to every line, behaviour 16)
 *   amount_tendered = the payments without cash adjustments (empty when the sale has no payment)
 *   change_due      = amount_tendered - amount_due
 *   payment_type    = "Cash 112.00, Cash Adjustment -0.90": each payment less its refund, in the order of OSPOS's
 *                     (sale_id, payment_type) index
 * Rows: completed sales with at least one line, in the date range (DATE(sale_time), today by default). Search:
 * "POS 12" (or an invoice number, when invoices are on) finds that sale; anything else the customer's last name,
 * first name, "first last" or company. Filters (the "[Select]" list): Cash (also matches GCash and sales without
 * payments, as OSPOS's LIKE does), Due, Check, Credit Card, Invoices (a ticked filter applies even with invoices
 * off: Sales::search merges the ticked names over its own invoice_enable check). radiance-pos adds
 * "Deleted": the deleted sales instead of the completed ones, so a deleted sale can be restored (OSPOS had a
 * restore action but no way to reach it). A person who may not see the whole shop's sales (#96, core/Grants::shop_sales)
 * has every row, total and payment of the summary from their own sales only (filters' employee: sales.employee_id).
 * The default order is the sale id (OSPOS sent no ORDER BY; MariaDB's GROUP BY gave the id order).
 */
final class Sales_list
{
    /** The "[Select]" filters, in RadOSPOS's order (Sales::manage), with their language keys */
    public const FILTERS = [
        'only_cash' => 'sales_cash_filter',
        'only_due' => 'sales_due_filter',
        'only_check' => 'sales_check_filter',
        'only_creditcard' => 'sales_credit_filter',
        'only_invoices' => 'sales_invoice_filter',
        'only_deleted' => 'rpos_sales_deleted_filter',
    ];

    /** What each payment filter looks for in the payment types (OSPOS: like(payment_type, lang line), LOCKED English) */
    public const PAYMENT_FILTERS = [
        'only_cash' => 'Cash',
        'only_due' => 'Due',
        'only_check' => 'Check',
        'only_creditcard' => 'Credit Card',
    ];

    /** Request key (OSPOS's column field) => SQL; text in OSPOS's case-insensitive order */
    public const SORTABLE = [
        'sale_id' => 'sales_list.sale_id',
        'sale_time' => 'sales_list.sale_time',
        'customer_name' => 'sales_list.customer_name COLLATE NOCASE',
        'amount_due' => 'amount_due_e4',
        'amount_tendered' => 'sales_list.paid',
        'change_due' => 'change_due_e4',
        'payment_type' => 'sales_list.payment_type COLLATE NOCASE',
        'invoice_number' => 'sales_list.invoice_number COLLATE NOCASE',
    ];

    public const SEARCH = ['sales_list.last_name', 'sales_list.first_name', 'sales_list.customer_name', 'sales_list.company_name'];

    /**
     * The filters of a request, checked: dates as YYYY-MM-DD (else today), the known filter names only, the
     * receipt ("POS 12" of a sale that exists, or an invoice number with invoices on) the search names
     * @param array<string, mixed> $get
     * @param callable(int): bool $sale_exists
     * @param callable(string): ?int $sale_by_invoice
     * @param int|null $employee the only employee whose sales are listed (#96: a person who may not see the whole shop's
     *   sales sees the ones they rang up themselves, sales.employee_id); null: everyone's. Never read from the request.
     * @return array{start_date: string, end_date: string, flags: array<string, bool>, search: string, receipt: ?int, employee: ?int}
     */
    public static function filters(array $get, string $today, bool $invoice_enable, callable $sale_exists, callable $sale_by_invoice, ?int $employee = null): array
    {
        $date = static function (mixed $value) use ($today): string {
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $value;
            }

            return $today;
        };
        $flags = array_fill_keys(array_keys(self::FILTERS), false);
        foreach (is_array($get['filters'] ?? null) ? $get['filters'] : [] as $name) {
            if (is_string($name) && isset($flags[$name])) {
                $flags[$name] = true;
            }
        }
        // as typed (bootstrap-table's trimOnSearch is off), at most as long as the list's search box takes
        $search = is_string($get['search'] ?? null) ? mb_substr($get['search'], 0, Table_query::SEARCH_MAX) : '';

        return [
            'start_date' => $date($get['start_date'] ?? null),
            'end_date' => $date($get['end_date'] ?? null),
            'flags' => $flags,
            'search' => $search,
            'receipt' => self::receipt($search, $invoice_enable, $sale_exists, $sale_by_invoice),
            'employee' => $employee,
        ];
    }

    /** Sale::is_valid_receipt(): "POS 12" (any case, any text holding POS) of a sale that exists, or an invoice number */
    public static function receipt(string $search, bool $invoice_enable, callable $sale_exists, callable $sale_by_invoice): ?int
    {
        if ($search === '') {
            return null;
        }
        $pieces = explode(' ', $search);
        if (count($pieces) === 2 && preg_match('/(POS)/i', $pieces[0])) {
            return ctype_digit($pieces[1]) && $sale_exists((int) $pieces[1]) ? (int) $pieces[1] : null;
        }
        if ($invoice_enable) {
            return $sale_by_invoice($search);
        }

        return null;
    }

    /** Integer $n / $d rounded half away from zero, in SQLite (MySQL DECIMAL ROUND) */
    public static function round_div(string $n, int $d): string
    {
        $half = intdiv($d, 2);

        return "(CASE WHEN ($n) >= 0 THEN (($n) + $half) / $d ELSE -((-($n) + $half) / $d) END)";
    }

    /** One line's price less its discount, in 1/100000 of the currency (quantity thousandths x price centavos) */
    public static function line_e5(string $si): string
    {
        $extended = "$si.quantity_purchased * $si.item_unit_price";
        // ROUND(qty * price * discount / 100, decimals): thousandths x centavos x centavos = 1e-9, so 1e7 per centavo
        return "(CASE WHEN $si.discount_type = 0 THEN $extended - 1000 * " . self::round_div("$extended * $si.discount", 10000000)
            . " ELSE $si.quantity_purchased * ($si.item_unit_price - $si.discount) END)";
    }

    /**
     * Table_query's spec
     * @param array{start_date: string, end_date: string, flags: array<string, bool>, search: string, receipt: ?int} $filters
     * @param int $decimals the currency decimals (totals_decimals)
     * @return array<string, mixed>
     */
    public static function spec(array $filters, int $decimals): array
    {
        $flags = $filters['flags'];
        $range = 'WHERE s.sale_status = :status AND s.sale_time >= :start_date AND s.sale_time < :end_date';
        $params = [
            'status' => $flags['only_deleted'] ? 2 : 0,
            'start_date' => $filters['start_date'],
            'end_date' => (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d'),
        ];
        // one employee's sales only (#96): in the range itself, so every figure of a row (lines, taxes, payments) is theirs
        if (($filters['employee'] ?? null) !== null) {
            $range .= ' AND s.employee_id = :employee';
            $params['employee'] = (int) $filters['employee'];
        }
        // ROUND(SUM(...), currency decimals): from 1e-5 to the currency's last decimal, then to ten-thousandths
        $decimals = max(0, min(2, $decimals));
        $price_e4 = self::round_div('sales_list.price_e5', 10 ** (5 - $decimals)) . ' * ' . (10 ** (4 - $decimals));
        $due = "($price_e4 + COALESCE(sales_list.sales_tax_e4, 0) + COALESCE(sales_list.adjustment, 0) * sales_list.line_count * 100)";
        $amount = "(p.payment_amount - p.cash_refund)";
        $payment_text = "p.payment_type || ' ' || (CASE WHEN $amount < 0 THEN '-' ELSE '' END) || (abs($amount) / 100) || '.' || printf('%02d', abs($amount) % 100)";
        // the list's rows for the sales of a range: each sale's lines, added taxes and payments summed (li, tx, pay)
        $rows_from = static fn (string $range): string => '(SELECT s.sale_id, s.sale_time, s.invoice_number, s.quote_number, s.sale_status, s.customer_id, s.employee_id,'
            . " cp.first_name, cp.last_name, cp.first_name || ' ' || cp.last_name AS customer_name, c.company_name,"
            . ' li.line_count, li.items_purchased, li.price_e5, tx.sales_tax_e4, pay.paid, pay.adjustment, pay.payment_type'
            . ' FROM {sales} s'
            . ' JOIN (SELECT si.sale_id, COUNT(*) AS line_count, SUM(si.quantity_purchased) AS items_purchased, SUM(' . self::line_e5('si') . ') AS price_e5'
            . "   FROM {sales_items} si JOIN {sales} s ON s.sale_id = si.sale_id $range GROUP BY si.sale_id) li ON li.sale_id = s.sale_id"
            . ' LEFT JOIN (SELECT t.sale_id, SUM(t.item_tax_amount) AS sales_tax_e4 FROM {sales_items_taxes} t'
            . '   JOIN {sales_items} ti ON ti.sale_id = t.sale_id AND ti.item_id = t.item_id AND ti.line = t.line'
            . "   JOIN {sales} s ON s.sale_id = t.sale_id $range AND t.tax_type = 1 GROUP BY t.sale_id) tx ON tx.sale_id = s.sale_id"
            . ' LEFT JOIN (SELECT p.sale_id, SUM(CASE WHEN p.cash_adjustment = 0 THEN p.payment_amount ELSE 0 END) AS paid,'
            . '   SUM(CASE WHEN p.cash_adjustment = 1 THEN p.payment_amount ELSE 0 END) AS adjustment,'
            . "   group_concat($payment_text, ', ' ORDER BY p.payment_type COLLATE NOCASE, p.payment_id) AS payment_type"
            . "   FROM {sales_payments} p JOIN {sales} s ON s.sale_id = p.sale_id $range GROUP BY p.sale_id) pay ON pay.sale_id = s.sale_id"
            . ' LEFT JOIN {people} cp ON cp.person_id = s.customer_id'
            . ' LEFT JOIN {customers} c ON c.person_id = s.customer_id'
            . " $range) sales_list";
        $from = $rows_from($range);
        $where = [];
        $search = self::SEARCH;
        if ($filters['receipt'] !== null) {
            $where[] = 'sales_list.sale_id = :receipt';
            $params['receipt'] = $filters['receipt'];
            $search = [];
        }
        if ($flags['only_invoices']) {
            $where[] = 'sales_list.invoice_number IS NOT NULL';
        }
        $payment_filter = false;
        foreach (self::PAYMENT_FILTERS as $flag => $type) {
            if ($flags[$flag]) {
                $where[] = "(sales_list.payment_type LIKE :$flag ESCAPE '!'" . ($flag === 'only_cash' ? ' OR sales_list.payment_type IS NULL' : '') . ')';
                $params[$flag] = Table_query::like($type);
                $payment_filter = true;
            }
        }
        // The count needs only which sales are listed: the range's sales with a line (li's JOIN), one row each (tx, pay,
        // cp and c add at most one row per sale), with the columns the receipt, invoice and search conditions name. Not
        // with a payment filter: that one reads pay's payment_type.
        $count_from = $payment_filter ? null
            : "(SELECT s.sale_id, s.sale_time, s.invoice_number, cp.first_name, cp.last_name, cp.first_name || ' ' || cp.last_name AS customer_name, c.company_name"
            . ' FROM {sales} s LEFT JOIN {people} cp ON cp.person_id = s.customer_id LEFT JOIN {customers} c ON c.person_id = s.customer_id'
            . " $range AND EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id)) sales_list";
        // A page (#120): the same light rows give the page's sale ids, in the list's order, when the order is one of
        // their columns (a sort by an amount or the payments needs every sale's figures first); then the figures are
        // summed for those sales only (Table_query's 'paged'): a year's page in ~20 ms instead of summing a year's
        // lines, taxes and payments (0.3 s; 1.2 s for two years). Same rows in the same order: the page's ids are the
        // ones the full list would show there, and the rows of the second step are exactly those sales' rows.
        $paged = $count_from === null ? null : [
            'key' => 'sale_id',
            'page_from' => $count_from,
            'from' => $rows_from($range . ' AND s.sale_id IN (SELECT sale_id FROM ' . Table_query::PAGE . ')'),
            'sortable' => ['sale_id', 'sale_time', 'customer_name', 'invoice_number'],
        ];

        return [
            'count_from' => $count_from,
            'paged' => $paged,
            'select' => 'sales_list.*, ' . $due . ' AS amount_due_e4, CASE WHEN sales_list.paid IS NULL THEN NULL ELSE sales_list.paid * 100 - ' . $due . ' END AS change_due_e4',
            'from' => $from,
            'where' => $where,
            'params' => $params,
            'sortable' => self::SORTABLE,
            'search' => $search,
            'default_sort' => ['sale_id', 'asc'],
            'tiebreak' => 'sales_list.sale_id',
        ];
    }

    /**
     * Sale::get_payments_summary(): per payment type, what was paid less the refunds, for the sales of the filter
     * (not only those with lines, as OSPOS); every "Gift Card:<number>" counted as one "Gift Card", last
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function summary_sql(array $filters): array
    {
        $flags = $filters['flags'];
        $params = [
            'status' => $flags['only_deleted'] ? 2 : 0,
            'start_date' => $filters['start_date'],
            'end_date' => (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d'),
        ];
        $where = ['sales.sale_status = :status', 'sales.sale_time >= :start_date', 'sales.sale_time < :end_date'];
        if (($filters['employee'] ?? null) !== null) {
            $where[] = 'sales.employee_id = :employee';
            $params['employee'] = (int) $filters['employee'];
        }
        if ($filters['receipt'] !== null) {
            $where[] = 'sales.sale_id = :receipt';
            $params['receipt'] = $filters['receipt'];
        } elseif (($filters['search'] ?? '') !== '') {
            $like = [];
            foreach (['customer_p.last_name', 'customer_p.first_name', "customer_p.first_name || ' ' || customer_p.last_name", 'customer.company_name'] as $i => $column) {
                $like[] = "$column LIKE :search_$i ESCAPE '!'";
                $params["search_$i"] = Table_query::like((string) $filters['search']);
            }
            $where[] = '(' . implode(' OR ', $like) . ')';
        }
        if ($flags['only_invoices']) {
            $where[] = 'sales.invoice_number IS NOT NULL';
        }
        foreach (self::PAYMENT_FILTERS as $flag => $type) {
            if ($flags[$flag]) {
                $where[] = "payments.payment_type LIKE :$flag ESCAPE '!'";
                $params[$flag] = Table_query::like($type);
            }
        }

        return [
            'SELECT payments.payment_type, COUNT(payments.payment_amount) AS count, SUM(payments.payment_amount - payments.cash_refund) AS payment_amount'
            . ' FROM {sales} sales JOIN {sales_payments} payments ON payments.sale_id = sales.sale_id'
            . ' LEFT JOIN {people} customer_p ON customer_p.person_id = sales.customer_id'
            . ' LEFT JOIN {customers} customer ON customer.person_id = sales.customer_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' GROUP BY payments.payment_type COLLATE NOCASE ORDER BY payments.payment_type COLLATE NOCASE',
            $params,
        ];
    }

    /**
     * The summary rows, gift cards merged (tabular_helper's loop): list of [label, centavos], then the total
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array{0: string, 1: int}>, total: int}
     */
    public static function summary(array $rows, string $giftcard_label = 'Gift Card'): array
    {
        $out = [];
        $cards = 0;
        $card_amount = 0;
        foreach ($rows as $row) {
            if (str_contains((string) $row['payment_type'], $giftcard_label)) {
                $cards += (int) $row['count'];
                $card_amount += (int) $row['payment_amount'];
                continue;
            }
            $out[] = [(string) $row['payment_type'], (int) $row['payment_amount']];
        }
        if ($cards > 0) {
            $out[] = [$giftcard_label, $card_amount];
        }
        $total = 0;
        foreach ($out as [, $amount]) {
            $total += $amount;
        }

        return ['rows' => $out, 'total' => $total];
    }

    /**
     * get_sale_data_last_row(): the page's sums of amount due, tendered and change (ten-thousandths, centavos,
     * ten-thousandths)
     * @param list<array<string, mixed>> $rows
     * @return array{amount_due_e4: int, paid: int, change_due_e4: int}
     */
    public static function page_totals(array $rows): array
    {
        $sum = ['amount_due_e4' => 0, 'paid' => 0, 'change_due_e4' => 0];
        foreach ($rows as $row) {
            foreach ($sum as $key => $value) {
                $sum[$key] = $value + (int) ($row[$key] ?? 0);
            }
        }

        return $sum;
    }
}

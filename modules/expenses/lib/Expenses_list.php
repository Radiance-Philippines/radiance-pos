<?php
require_once dirname(__DIR__, 2) . '/table/Table_list.php';
require_once __DIR__ . '/Office_rules.php';

/**
 * The expenses list (the search, the found rows, the payments summary, the data rows and the Total row), for
 * modules/table. Plain PHP (no framework, no connection), unit-tested.
 * - Rows: the expenses dated in the date range (DATE(date) between the two days, today by default), not deleted; the
 *   "Deleted" filter lists the deleted ones instead.
 * - Search: the employee's first name, last name and "first last", the date, the payment type, the amount (as MySQL
 *   writes it, "150.00") and the category name.
 * - Filters (the "[Select]" list): Cash (also an expense without a payment type), Due, Check, Credit Card, Debit
 *   Card: the payment type CONTAINS that word, a LIKE (so Cash also finds GCash); ticked together they
 *   must all match. The words are the LOCKED English payment labels (pos-glossary §0).
 * - The payments summary under the list: per payment type, the sum of the amounts of the date range and the filters
 *   (not the search), with no "OR no payment type" for Cash.
 * - Branch (#211): the branch each expense is for (Shop-wide when it has none); with two branches or more the list
 *   filters by it: every branch (''), the shop-wide ones ('shop'), or one branch's (its id). The payments summary
 *   follows it.
 * - The Total row: the page's amounts and taxes.
 * The default order is the expense id. "Created By" sorts by the name (a column the query has, so the list never
 * fails).
 */
final class Expenses_list
{
    /** The "[Select]" filters, in their order, with their language keys */
    public const FILTERS = [
        'only_cash' => 'expenses_cash_filter',
        'only_due' => 'expenses_due_filter',
        'only_check' => 'expenses_check_filter',
        'only_credit' => 'expenses_credit_filter',
        'only_debit' => 'expenses_debit_filter',
    ];

    /** What each payment filter looks for (Expense::search: like(payment_type, lang line), LOCKED English) */
    public const PAYMENT_FILTERS = [
        'only_debit' => 'Debit Card',
        'only_credit' => 'Credit Card',
        'only_cash' => 'Cash',
        'only_due' => 'Due',
        'only_check' => 'Check',
    ];

    public const SORTABLE = [
        'expense_id' => 'expenses.expense_id',
        'date' => 'expenses.date',
        'supplier_name' => 'suppliers.company_name',
        'supplier_tax_code' => 'expenses.supplier_tax_code',
        'amount' => 'expenses.amount',
        'tax_amount' => 'expenses.tax_amount',
        'payment_type' => 'expenses.payment_type',
        'category_name' => 'expense_categories.category_name',
        'description' => 'expenses.description',
        'location_name' => 'branch.location_name',
        'created_by' => "(employees.first_name || ' ' || employees.last_name) COLLATE NOCASE",
    ];

    /**
     * Table_query's spec
     * @param array{start_date: string, end_date: string, flags: array<string, bool>, location?: string} $filters
     * @return array<string, mixed>
     */
    public static function spec(array $filters): array
    {
        [$where, $params] = self::where($filters, true);

        return [
            'select' => 'expenses.expense_id, expenses.date, suppliers.company_name AS supplier_name, expenses.supplier_tax_code, expenses.amount,'
                . ' expenses.tax_amount, expenses.payment_type, expenses.description, employees.first_name, employees.last_name,'
                . ' expense_categories.category_name, expenses.location_id, branch.location_name, branch.deleted AS location_deleted',
            'from' => '{expenses} expenses'
                . ' LEFT JOIN {people} employees ON employees.person_id = expenses.employee_id'
                . ' LEFT JOIN {expense_categories} expense_categories ON expense_categories.expense_category_id = expenses.expense_category_id'
                . ' LEFT JOIN {suppliers} suppliers ON suppliers.person_id = expenses.supplier_id'
                . ' LEFT JOIN {stock_locations} branch ON branch.location_id = expenses.location_id',
            'where' => $where,
            'params' => $params,
            'sortable' => self::SORTABLE,
            'search' => ['employees.first_name', 'expenses.date', 'employees.last_name', 'expenses.payment_type', Office_rules::decimal_sql('expenses.amount'),
                'expense_categories.category_name', "employees.first_name || ' ' || employees.last_name"],
            'default_sort' => ['expense_id', 'asc'],
            'tiebreak' => 'expenses.expense_id',
        ];
    }

    /**
     * The conditions of the date range and the ticks ($list: the list's own, where Cash also takes a missing type)
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    public static function where(array $filters, bool $list, string $table = 'expenses'): array
    {
        $flags = $filters['flags'];
        $where = ["$table.date >= :start_date", "$table.date < :end_date"];
        $status = Table_list::status_where($filters['status'] ?? 'active', "$table.deleted");
        if ($status !== null) {
            $where[] = $status;
        }
        $params = [
            'start_date' => $filters['start_date'],
            'end_date' => (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d'),
        ];
        foreach (self::PAYMENT_FILTERS as $flag => $type) {
            if (!empty($flags[$flag])) {
                $where[] = "($table.payment_type LIKE :$flag ESCAPE '!'" . ($list && $flag === 'only_cash' ? " OR $table.payment_type IS NULL" : '') . ')';
                $params[$flag] = Office_rules::like($type);
            }
        }
        // the branch (#211): the shop-wide expenses, or one branch's
        $location = (string) ($filters['location'] ?? '');
        if ($location === 'shop') {
            $where[] = "$table.location_id IS NULL";
        } elseif ($location !== '' && ctype_digit($location)) {
            $where[] = "$table.location_id = :location";
            $params['location'] = (int) $location;
        }

        return [$where, $params];
    }

    /**
     * Expense::get_payments_summary(): per payment type, the count and the sum of the amounts
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function summary_sql(array $filters): array
    {
        [$where, $params] = self::where($filters, false);

        return [
            'SELECT expenses.payment_type, COUNT(expenses.amount) AS count, SUM(expenses.amount) AS amount FROM {expenses} expenses'
            . ' WHERE ' . implode(' AND ', $where)
            . ' GROUP BY expenses.payment_type ORDER BY expenses.payment_type',
            $params,
        ];
    }

    /**
     * get_expenses_data_last_row(): the page's sums of the amounts and the taxes (centavos)
     * @param list<array<string, mixed>> $rows
     * @return array{amount: int, tax_amount: int}
     */
    public static function page_totals(array $rows): array
    {
        $sum = ['amount' => 0, 'tax_amount' => 0];
        foreach ($rows as $row) {
            $sum['amount'] += (int) ($row['amount'] ?? 0);
            $sum['tax_amount'] += (int) ($row['tax_amount'] ?? 0);
        }

        return $sum;
    }
}

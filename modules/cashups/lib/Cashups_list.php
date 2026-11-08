<?php
require_once dirname(__DIR__, 2) . '/table/Table_list.php';
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * The cash-ups list (the search, the found rows, the data rows), for modules/table. Plain PHP, unit-tested.
 * - Rows: the cash-ups opened in the date range (DATE(open_date) between the two days, today by default), not
 *   deleted; the "Deleted" filter lists the deleted ones instead.
 * - Search: the open date, the first / last / "first last" names of who opened and who closed it, and the total
 *   (as MySQL writes it, "1250.00").
 * - Sorting by Opened By / Closed By sorts by the employee's id (ORDER BY open_employee_id).
 * - The default order is the cash-up id.
 */
final class Cashups_list
{
    /** The "[Select]" filters: none left ("Deleted" became the Active / Archived / All control, Table_list::status) */
    public const FILTERS = [];

    public const SORTABLE = [
        'cashup_id' => 'cash_up.cashup_id',
        'open_date' => 'cash_up.open_date',
        'open_employee_id' => 'cash_up.open_employee_id',
        'open_amount_cash' => 'cash_up.open_amount_cash',
        'transfer_amount_cash' => 'cash_up.transfer_amount_cash',
        'close_date' => 'cash_up.close_date',
        'close_employee_id' => 'cash_up.close_employee_id',
        'closed_amount_cash' => 'cash_up.closed_amount_cash',
        'note' => 'cash_up.note',
        'closed_amount_due' => 'cash_up.closed_amount_due',
        'closed_amount_card' => 'cash_up.closed_amount_card',
        'closed_amount_check' => 'cash_up.closed_amount_check',
        'closed_amount_total' => 'cash_up.closed_amount_total',
    ];

    /**
     * @param array{start_date: string, end_date: string, flags: array<string, bool>} $filters
     * @return array<string, mixed> Table_query's spec
     */
    /** $only: a cashier's own counts only (#153), opened or closed by that person; null: the whole shop's */
    public static function spec(array $filters, ?int $only = null): array
    {
        $spec = [
            'select' => 'cash_up.*, open_employees.first_name AS open_first_name, open_employees.last_name AS open_last_name,'
                . ' close_employees.first_name AS close_first_name, close_employees.last_name AS close_last_name',
            'from' => '{cash_up} cash_up'
                . ' LEFT JOIN {people} open_employees ON open_employees.person_id = cash_up.open_employee_id'
                . ' LEFT JOIN {people} close_employees ON close_employees.person_id = cash_up.close_employee_id',
            'where' => array_values(array_filter([Table_list::status_where($filters['status'] ?? 'active', 'cash_up.deleted'), 'cash_up.open_date >= :start_date', 'cash_up.open_date < :end_date'])),
            'params' => [
                'start_date' => $filters['start_date'],
                'end_date' => (new DateTimeImmutable($filters['end_date']))->modify('+1 day')->format('Y-m-d'),
            ],
            'sortable' => self::SORTABLE,
            'search' => ['cash_up.open_date', 'open_employees.first_name', 'open_employees.last_name', 'close_employees.first_name', 'close_employees.last_name',
                Office_rules::decimal_sql('cash_up.closed_amount_total'), "open_employees.first_name || ' ' || open_employees.last_name",
                "close_employees.first_name || ' ' || close_employees.last_name"],
            'default_sort' => ['cashup_id', 'asc'],
            'tiebreak' => 'cash_up.cashup_id',
        ];
        if ($only !== null) {
            $spec['where'][] = '(cash_up.open_employee_id = :only_open OR cash_up.close_employee_id = :only_close)';
            $spec['params'] += ['only_open' => $only, 'only_close' => $only];
        }

        return $spec;
    }
}

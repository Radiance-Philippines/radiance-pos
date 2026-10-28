<?php
require_once __DIR__ . '/lib/Office_screen.php';
require_once __DIR__ . '/lib/Expenses_list.php';
require_once __DIR__ . '/lib/Expense_rules.php';
require_once __DIR__ . '/lib/Expense_store.php';

/**
 * Expenses (RadOSPOS controllers/Expenses.php, models/Expense.php, views/expenses/*, tabular_helper
 * get_expenses_manage_table_headers / _data_row / _data_last_row / _manage_payments_summary). Everything needs the
 * "expenses" grant; every write is a POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  expenses                    the list (modules/table) for a date range (today at first) and the "[Select]"
 *                                    filters, a Total row, the payments summary under it; Print, New Expense
 *   GET  expenses/search, /export    the rows (HTMX, the summary out of band), the CSV
 *   GET  expenses/view/{id}          the expense form (no id: a new expense), into the slide-over dialog
 *   POST expenses/save/{id}          save it
 *   POST expenses/delete             delete the ticked expenses (ids[])
 *   GET  expenses/suggest_supplier?term=   the Supplier box's suggestions (suppliers/suggest in RadOSPOS: with the
 *                                    suppliers grant too, as there)
 *
 * modules/expenses/lib also holds what the four office screens share (Office_screen, Office_rules).
 */
class Expenses extends Office_screen
{
    protected function module_id(): string
    {
        return 'expenses';
    }

    protected function language_files(): array
    {
        return ['sales', 'expenses_categories', 'expenses'];
    }

    /** expenses/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        echo $this->form($id !== null ? $this->store()->expense($id) : null, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->expense($id) : null;
        if ($existing === null) {
            $id = null; // Expense::save: an id that is not an expense is a new one
        }
        $parsed = Expense_rules::parse($_POST, [
            'existing' => $existing,
            'date_format' => $this->datetime_format(),
            'payment_options' => $this->payment_options(),
            'category' => fn (int $category_id): ?array => $store->category($category_id),
            'supplier' => fn (int $person_id): ?array => $store->supplier($person_id),
            'employee' => fn (int $person_id): ?array => $store->employee($person_id),
        ]);
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        try {
            $saved = $store->save($id, $parsed['expense']);
        } catch (Throwable $e) {
            error_log('radiance-pos expenses/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('expenses_error_adding_updating')]]);
            echo $this->form($existing, $_POST, ['_' => ['expenses_error_adding_updating', []]]);

            return;
        }
        $this->saved(\Radiance\Lang::line($id === null ? 'expenses_successful_adding' : 'expenses_successful_updating'), $saved);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('expenses_none_selected'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('expenses_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('expenses_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos expenses/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('expenses_cannot_be_deleted'));
        }
    }

    /**
     * The Supplier box's suggestions, as you type. Only for someone who may also open Suppliers: RadOSPOS asked
     * suppliers/suggest, which refused anyone without that grant (the box then suggests nothing, as it did there)
     */
    public function suggest_supplier(): void
    {
        $this->open();
        $term = is_string($_GET['term'] ?? null) ? mb_substr(trim($_GET['term']), 0, Table_query::SEARCH_MAX) : '';
        $allowed = \Radiance\Grants::has_module($this->db(), $this->person_id, 'suppliers');
        echo $this->render_office('suggestions', ['suggestions' => $term !== '' && $allowed ? $this->store()->supplier_suggestions($term) : [], 'for' => 'supplier_name']);
    }

    // ------------------------------------------------------------------ the list

    protected function page(Table_list $list, array $result): array
    {
        $filters = self::filters($_GET, array_keys(Expenses_list::FILTERS));

        return [
            'table_html' => $this->without_total_tick($list->render($this->render('toolbar', [
                'filters' => $filters,
                'ranges' => $this->date_ranges(),
                'date_format' => \Radiance\AppConfig::get('dateformat', 'm/d/Y'),
                'filter_labels' => array_map(static fn (string $key): string => \Radiance\Lang::line($key), Expenses_list::FILTERS),
            ]), $result)),
            'summary_html' => $this->summary($filters, false, $result['total'] > 0),
        ];
    }

    /** The rows again, with the payments summary under the table (out of band) */
    protected function rows(array $get): void
    {
        $list = $this->list($get);
        $result = $list->fetch($this->db(), $get);
        echo $this->without_total_tick($list->body($result, true));
        echo $this->summary(self::filters($get, array_keys(Expenses_list::FILTERS)), true, $result['total'] > 0);
    }

    protected function list(array $get): Table_list
    {
        $filters = self::filters($get, array_keys(Expenses_list::FILTERS));
        $format = $this->datetime_format();
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $total = static fn (array $r): bool => !empty($r['_total']);
        // a cell of the Total row that get_expenses_data_last_row leaves out: bootstrap-table's "-"
        $dash = static fn (callable $cell): callable => static fn (array $r): string => $total($r) ? '-' : $cell($r);
        $text = static fn (string $field): callable => $dash(static fn (array $r): string => rpos_e((string) ($r[$field] ?? '')));
        $money = fn (string $field): array => [
            'value' => fn (array $r): string => $total($r) ? '<b>' . rpos_e($this->currency((int) $r[$field])) . '</b>' : ($r[$field] === null ? '' : rpos_e($this->currency((int) $r[$field]))),
        ];

        return $this->table->define([
            'id' => 'expenses',
            'url' => rpos_url('expenses/search'),
            'export_name' => 'expenses',
            'query' => $this->table->query(Expenses_list::spec($filters)),
            'key' => 'expense_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('expenses_no_expenses_to_display'),
            // #156: other dates or a filter narrow it; none yet: New expense, the page's tutorial
            'filtered' => in_array(true, $filters['flags'], true) || $filters['start_date'] !== date('Y-m-d') || $filters['end_date'] !== date('Y-m-d'),
            'next' => Table_list::next([[rpos_url('expenses/view'), $L('expenses_new'), $L('expenses_new')]], $this->db(), $this->person_id, 'expenses'),
            // the page's Total row under the expenses (get_expenses_data_last_row); the export takes it too, as RadOSPOS's
            'prepare' => fn (array $rows): array => $rows === [] ? $rows : array_merge($rows, [['expense_id' => '-', '_total' => true] + Expenses_list::page_totals($rows)]),
            'columns' => [
                'expense_id' => ['title' => $L('expenses_expense_id'), 'value' => static fn (array $r): string => $total($r) ? '-' : (string) (int) $r['expense_id']],
                'date' => [
                    'title' => $L('expenses_date'),
                    'value' => static fn (array $r): string => $total($r) ? '<b>' . rpos_t('sales_total') . '</b>' : rpos_e(Office_rules::show_datetime($r['date'], $format)),
                ],
                'supplier_name' => ['title' => $L('expenses_supplier_name'), 'value' => $text('supplier_name')],
                'supplier_tax_code' => ['title' => $L('expenses_supplier_tax_code'), 'value' => $text('supplier_tax_code')],
                'amount' => ['title' => $L('expenses_amount')] + $money('amount'),
                'tax_amount' => ['title' => $L('expenses_tax_amount')] + $money('tax_amount'),
                'payment_type' => ['title' => $L('expenses_payment'), 'value' => $text('payment_type')],
                'category_name' => ['title' => $L('expenses_categories_name'), 'value' => $text('category_name')],
                'description' => ['title' => $L('expenses_description'), 'value' => $text('description')],
                'created_by' => [
                    'title' => $L('expenses_employee'),
                    'value' => $dash(static fn (array $r): string => rpos_e(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''))),
                ],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => $dash(static fn (array $r): string => Table_list::dialog_link(rpos_url('expenses/view/' . (int) $r['expense_id']), $L('expenses_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')])),
                ],
            ],
            'card_line' => fn (array $r): string => $total($r)
                ? rpos_e($this->currency((int) $r['amount']))
                : implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['amount']), (string) ($r['payment_type'] ?? ''), (string) ($r['category_name'] ?? ''), (string) ($r['supplier_name'] ?? '')], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    /** The Total row has no tick box (RadOSPOS emptied its first cell) */
    private function without_total_tick(string $html): string
    {
        return (string) preg_replace('#<label><input data-index="\d+" name="ids\[\]" value="-" type="checkbox" aria-label="-"><span></span></label>#', '', $html);
    }

    /**
     * The payments summary under the list (get_expenses_manage_payments_summary: "Cash: ₱100.00" per payment type),
     * shown while the list has rows (RadOSPOS filled it only then, and left the last figures standing under an empty
     * list: here it is emptied)
     */
    private function summary(array $filters, bool $oob, bool $rows): string
    {
        $summary = [];
        if ($rows) {
            [$sql, $params] = Expenses_list::summary_sql($filters);
            foreach ($this->db()->select($sql, $params) as $row) {
                $summary[] = [(string) $row['payment_type'], $this->currency((int) $row['amount'])];
            }
        }

        return $this->render('payment_summary', ['summary' => $summary, 'oob' => $oob]);
    }

    // ------------------------------------------------------------------ the form

    /** The payment types the form offers (Expense::get_payment_options) */
    private function payment_options(): array
    {
        return Expense_rules::payment_options(\Radiance\AppConfig::get('payment_options_order'), \Radiance\AppConfig::get('country_codes'));
    }

    /**
     * Expenses::view: the stored expense, or a new one (now, the person signed in); $posted what was sent back when
     * there is something to fix
     */
    private function form(?array $expense, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $format = $this->datetime_format();
        $now = date('Y-m-d H:i:s');
        $values = [
            'date' => Office_rules::show_datetime($expense['date'] ?? $now, $format),
            'supplier_id' => $expense !== null && $expense['supplier_id'] !== null ? (string) (int) $expense['supplier_id'] : '',
            'supplier_name' => $expense !== null && $expense['supplier_id'] !== null ? (string) ($expense['supplier_name'] ?? '') : '',
            'supplier_tax_code' => (string) ($expense['supplier_tax_code'] ?? ''),
            'amount' => $this->amount_text((int) ($expense['amount'] ?? 0)),
            'tax_amount' => $this->amount_text((int) ($expense['tax_amount'] ?? 0)),
            'payment_type' => (string) ($expense['payment_type'] ?? ''),
            'expense_category_id' => $expense !== null ? (string) (int) $expense['expense_category_id'] : '',
            'employee_id' => (string) ($expense !== null ? (int) $expense['employee_id'] : $this->person_id),
            'description' => (string) ($expense['description'] ?? ''),
            'deleted' => $expense !== null && (int) $expense['deleted'] === 1,
        ];
        $iso = date('Y-m-d\TH:i:s', strtotime((string) ($expense['date'] ?? $now)) ?: time());
        if ($posted !== null) {
            foreach (['date', 'supplier_id', 'supplier_name', 'supplier_tax_code', 'amount', 'tax_amount', 'payment_type', 'expense_category_id', 'employee_id', 'description'] as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
            $values['deleted'] = isset($posted['deleted']);
            $parsed_date = Office_rules::datetime($values['date'], $format);
            if ($parsed_date !== null) {
                $iso = str_replace(' ', 'T', $parsed_date);
            }
        }
        $payments = $this->payment_options();
        if ($expense !== null && !isset($payments[(string) $expense['payment_type']])) {
            // a type the form no longer offers stays this expense's type
            $payments = [(string) $expense['payment_type'] => (string) $expense['payment_type']] + $payments;
        }

        return $this->render('form', [
            'expense_id' => $expense !== null ? (int) $expense['expense_id'] : null,
            'values' => $values,
            'iso' => $iso,
            'errors' => $errors,
            'payment_options' => $payments,
            'categories' => $store->categories($expense !== null ? (int) $expense['expense_category_id'] : null),
            // a shop with no category yet is told where they come from (#150)
            'can_categories' => \Radiance\Grants::has_module($this->db(), $this->person_id, 'expenses_categories'),
            'employees' => $this->employees($expense !== null ? (int) $expense['employee_id'] : null),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'date_format' => $format,
        ]);
    }

    private function store(): Expense_store
    {
        return new Expense_store($this->db());
    }
}

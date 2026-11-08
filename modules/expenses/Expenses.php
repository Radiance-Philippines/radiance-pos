<?php
require_once __DIR__ . '/lib/Office_screen.php';
require_once __DIR__ . '/lib/Expenses_list.php';
require_once __DIR__ . '/lib/Expense_rules.php';
require_once __DIR__ . '/lib/Expense_store.php';
require_once __DIR__ . '/lib/Expense_schedules.php';
require_once dirname(__DIR__) . '/cashups/lib/Wallet_store.php';

/**
 * Expenses: the list, its Total row and payments summary, the form. Everything needs the
 * "expenses" grant; every write is a POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  expenses                    the list (modules/table) for a date range (today at first) and the "[Select]"
 *                                    filters, a Total row, the payments summary under it; Print, New Expense
 *   GET  expenses/search, /export    the rows (HTMX, the summary out of band), the CSV
 *   GET  expenses/view/{id}          the expense form (no id: a new expense), into the slide-over dialog
 *   POST expenses/save/{id}          save it
 *   POST expenses/delete             move the ticked expenses to Archived (ids[]; never deleted for good)
 *   POST expenses/restore            bring the ticked archived expenses back to Active (ids[])
 *   GET  expenses/suggest_supplier?term=   the Supplier box's suggestions (with the
 *                                    suppliers grant too)
 * Recurring expenses as due reminders (#167, lib/Expense_schedules):
 *   GET  expenses/due                the "Expenses due" card again (HTMX)
 *   GET  expenses/view?schedule=&due=   a new expense filled in from a due recurring expense; saved, the day is done
 *   POST expenses/skip_due           a due day let go (schedule_id, due_date)
 *   GET  expenses/recurring          the recurring expenses again (HTMX)
 *   GET  expenses/recurring_form/{id}, POST expenses/recurring_save/{id}, POST expenses/recurring_stop/{id}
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
        return ['sales', 'expenses_categories', 'expenses', 'rpos_ewallet'];
    }

    /** expenses/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $due = $id === null ? $this->due_from($_GET) : null;
        echo $this->form($id !== null ? $this->store()->expense($id) : null, null, [], $due);

        return null;
    }

    /** A due day of a recurring expense, from ?schedule=&due= (or the posted schedule_id, due_date): [schedule, day] or null */
    private function due_from(array $source): ?array
    {
        $id = (int) ($source['schedule'] ?? $source['schedule_id'] ?? 0);
        $day = is_string($source['due'] ?? $source['due_date'] ?? null) ? (string) ($source['due'] ?? $source['due_date']) : '';
        $schedules = $this->schedules();
        if ($id <= 0 || !$schedules->is_due($id, $day, date('Y-m-d'))) {
            return null;
        }

        return [$schedules->get($id), $day];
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
            'location' => fn (int $location_id): bool => $store->branch($location_id),
        ]);
        // #212: "Paid from wallet" while e-wallets are on (an expense from before, or one saved while off, keeps its own)
        $wallet = $this->wallet_choice($_POST, (string) ($parsed['expense']['payment_type'] ?? ''), $existing);
        if ($wallet['error'] !== null) {
            $parsed['errors']['wallet_id'] = $wallet['error'];
        } elseif ($wallet['on']) {
            $parsed['expense']['wallet_id'] = $wallet['id'];
        }
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors'], $id === null ? $this->due_from($_POST) : null);

            return;
        }
        // a due recurring expense being recorded (#167): the day is done once it is saved
        $due = $id === null ? $this->due_from($_POST) : null;
        try {
            $saved = (int) $this->db()->transaction(function () use ($store, $id, $parsed, $existing, $wallet): int {
                $saved = $store->save($id, $parsed['expense']);
                if ($wallet['on'] && ($wallet['id'] !== null || ($existing['wallet_id'] ?? null) !== null) && (int) ($existing['wallet_id'] ?? 0) !== (int) ($wallet['id'] ?? 0)) {
                    \Radiance\Activity::log($this->db(), 'wallet.expense', 'expenses', $saved, ($wallet['name'] ?? '—') . ' · ' . \Radiance\Money::format((int) $parsed['expense']['amount']),
                        ['wallet_id' => $existing['wallet_id'] ?? null], ['wallet_id' => $wallet['id']], $this->person_id);
                }

                return $saved;
            });
            if ($due !== null) {
                $this->schedules()->mark((int) $due[0]['schedule_id'], $due[1], $saved, $this->person_id, date('Y-m-d H:i:s'));
                $this->trigger(['rpos-expense-due' => true]);
            }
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
            \Radiance\Lang::load('rpos_table');
            $this->deleted(true, \Radiance\Lang::line('rpos_table_archived', (string) count($ids)));
        } catch (Throwable $e) {
            error_log('radiance-pos expenses/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('expenses_cannot_be_deleted'));
        }
    }

    /** POST expenses/restore: the ticked archived expenses back to Active (the list's Restore) */
    public function restore(): void
    {
        $this->open(true);
        \Radiance\Lang::load('rpos_table');
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('rpos_table_none_ticked'));

            return;
        }
        $this->deleted(true, \Radiance\Lang::line('rpos_table_restored', (string) $this->store()->restore($ids)));
    }

    /**
     * The Supplier box's suggestions, as you type. Only for someone who may also open Suppliers
     * (anyone without that grant: the box suggests nothing)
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
        $filters = $this->list_filters($_GET);

        return [
            'table_html' => $this->without_total_tick($list->render($this->render('toolbar', [
                'filters' => $filters,
                'ranges' => $this->date_ranges(),
                'date_format' => \Radiance\AppConfig::get('dateformat', 'm/d/Y'),
                'filter_labels' => array_map(static fn (string $key): string => \Radiance\Lang::line($key), Expenses_list::FILTERS),
                // #211: the branch filter, with two branches or more
                'branches' => $this->list_branches(),
            ]), $result)),
            'summary_html' => $this->summary($filters, false, $result['total'] > 0),
            'due_html' => $this->due_html(),
            'recurring_html' => $this->recurring_html(),
        ];
    }

    // ------------------------------------------------------------------ recurring expenses (#167)

    /** GET expenses/due: the "Expenses due" card again */
    public function due(): void
    {
        $this->open();
        echo $this->due_html();
    }

    /** POST expenses/skip_due: a due day let go (paid some other way, or not this time); nothing is recorded */
    public function skip_due(): void
    {
        $this->open(true);
        $due = $this->due_from($_POST);
        if ($due !== null) {
            $this->schedules()->mark((int) $due[0]['schedule_id'], $due[1], null, $this->person_id, date('Y-m-d H:i:s'));
            \Radiance\Activity::log($this->db(), 'expense.recurring_skipped', 'rpos_expense_schedules', (int) $due[0]['schedule_id'], (string) $due[0]['description'] . ' · ' . $due[1], null, ['due_date' => $due[1]]);
            $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_expenses_recurring_skipped', Expense_schedules::expense_description($due[0], $due[1]))]]);
        }
        echo $this->due_html();
    }

    /** GET expenses/recurring: the recurring expenses again */
    public function recurring(): void
    {
        $this->open();
        echo $this->recurring_html();
    }

    /** GET expenses/recurring_form/{id}: a recurring expense's form (no id: a new one), into the dialog */
    public function recurring_form(): void
    {
        $this->open();
        $id = $this->segment_id();
        echo $this->recurring_form_html($id !== null ? $this->schedules()->get($id) : null, null, []);
    }

    /** POST expenses/recurring_save/{id} */
    public function recurring_save(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $existing = $id !== null ? $this->schedules()->get($id) : null;
        $store = $this->store();
        $parsed = Expense_schedules::parse($_POST, ['category' => fn (int $category_id): ?array => $store->category($category_id), 'payment_options' => $this->payment_options(), 'today' => date('Y-m-d'),
            'location' => fn (int $location_id): bool => $store->branch($location_id)] + ($existing !== null ? ['kept_location' => isset($existing['location_id']) ? (int) $existing['location_id'] : null] : []));
        if ($parsed['errors'] !== []) {
            echo $this->recurring_form_html($existing, $_POST, $parsed['errors']);

            return;
        }
        $this->schedules()->save($existing !== null ? (int) $existing['schedule_id'] : null, $parsed['schedule'], $this->person_id, date('Y-m-d H:i:s'));
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_expenses_recurring_saved', $parsed['schedule']['description'])],
            'rpos-dialog-close' => true,
            'rpos-expense-due' => true,
            'rpos-expense-recurring' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** POST expenses/recurring_stop/{id}: stop reminding (the expenses it made stay) */
    public function recurring_stop(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $row = $id !== null ? $this->schedules()->get($id) : null;
        if ($row !== null && $this->schedules()->stop($id, $this->person_id)) {
            $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_expenses_recurring_stopped', (string) $row['description'])], 'rpos-expense-due' => true]);
        }
        echo $this->recurring_html();
    }

    private function schedules(): Expense_schedules
    {
        return new Expense_schedules($this->db());
    }

    /** The "Expenses due" card: each due day of a recurring expense, Record (the form filled in) and Skip; '' when none */
    private function due_html(): string
    {
        $due = $this->schedules()->due(date('Y-m-d'));

        return $this->render('due', [
            'due' => $due,
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'day' => static fn (string $ymd): string => Office_rules::show_datetime($ymd . ' 00:00:00', \Radiance\AppConfig::get('dateformat', 'm/d/Y')),
        ]);
    }

    /** The recurring expenses, with New, Edit and Stop */
    private function recurring_html(): string
    {
        return $this->render('recurring', [
            'schedules' => $this->schedules()->all(),
            'ready' => $this->schedules()->ready(),
            'money' => fn (int $centavos): string => $this->currency($centavos),
            'day' => static fn (string $ymd): string => Office_rules::show_datetime($ymd . ' 00:00:00', \Radiance\AppConfig::get('dateformat', 'm/d/Y')),
        ]);
    }

    private function recurring_form_html(?array $schedule, ?array $posted, array $errors): string
    {
        $days = $posted !== null ? (is_array($posted['day'] ?? null) ? array_values(array_filter($posted['day'], 'is_string')) : [])
            : ($schedule !== null ? explode(',', (string) $schedule['days']) : ['1']);
        $values = [
            'expense_category_id' => $posted !== null ? Office_rules::text($posted, 'expense_category_id') : (string) ($schedule['expense_category_id'] ?? ''),
            'description' => $posted !== null ? Office_rules::text($posted, 'description') : (string) ($schedule['description'] ?? ''),
            'amount' => $posted !== null ? Office_rules::text($posted, 'amount') : ((int) ($schedule['amount'] ?? 0) > 0 ? $this->amount_text((int) $schedule['amount']) : ''),
            'payment_type' => $posted !== null ? Office_rules::text($posted, 'payment_type') : (string) ($schedule['payment_type'] ?? ''),
            'starts' => $posted !== null ? Office_rules::text($posted, 'starts') : (string) ($schedule['starts'] ?? date('Y-m-d')),
            // #211: its branch (a new one starts at the branch the person works at), passed on to the expenses it makes
            'location_id' => $posted !== null ? Office_rules::text($posted, 'location_id') : $this->branch_text($schedule !== null ? (array_key_exists('location_id', $schedule) ? $schedule['location_id'] : null) : $this->working_branch()),
        ];
        $kept = $schedule !== null && isset($schedule['location_id']) ? (int) $schedule['location_id'] : null;

        return $this->render('recurring_form', [
            'schedule_id' => $schedule !== null ? (int) $schedule['schedule_id'] : null,
            'values' => $values,
            'days' => array_flip($days),
            'errors' => $errors,
            'branches' => $this->branch_options($kept),
            'categories' => $this->store()->categories($schedule !== null ? (int) $schedule['expense_category_id'] : null),
            'payment_options' => $this->payment_options(),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
        ]);
    }

    /** The rows again, with the payments summary under the table (out of band) */
    protected function rows(array $get): void
    {
        $list = $this->list($get);
        $result = $list->fetch($this->db(), $get);
        echo $this->without_total_tick($list->body($result, true));
        echo $this->summary($this->list_filters($get), true, $result['total'] > 0);
    }

    /**
     * The list's date range and ticks, and its branch (#211: '' every branch, 'shop' the shop-wide expenses, else a
     * branch's id; only one the filter offers)
     * @return array{start_date: string, end_date: string, flags: array<string, bool>, location: string}
     */
    private function list_filters(array $get): array
    {
        $location = is_string($get['location'] ?? null) ? $get['location'] : '';
        if ($location !== 'shop' && !isset($this->list_branches()[(int) $location])) {
            $location = '';
        }

        return self::filters($get, array_keys(Expenses_list::FILTERS)) + ['location' => $location];
    }

    /** The branches the list filters by (#211): the shop's branches when it has two or more, else none (no filter) */
    private function list_branches(): array
    {
        $branches = $this->store()->branches();

        return count($branches) > 1 ? $branches : [];
    }

    protected function list(array $get): Table_list
    {
        $filters = $this->list_filters($get);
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
            'filtered' => in_array(true, $filters['flags'], true) || $filters['location'] !== '' || $filters['start_date'] !== date('Y-m-d') || $filters['end_date'] !== date('Y-m-d'),
            'next' => Table_list::next([[rpos_url('expenses/view'), $L('expenses_new'), $L('expenses_new')]], $this->db(), $this->person_id, 'expenses'),
            // the page's Total row under the expenses (get_expenses_data_last_row); the export takes it too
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
                // #211: the branch it is for, or the whole shop's
                'location_name' => [
                    'title' => $L('rpos_expenses_branch'),
                    'value' => $dash(static fn (array $r): string => rpos_e($r['location_id'] === null ? $L('rpos_expenses_branch_shop')
                        : ((int) ($r['location_deleted'] ?? 0) !== 0 ? \Radiance\Lang::line('rpos_expenses_branch_archived', (string) ($r['location_name'] ?? '')) : (string) ($r['location_name'] ?? '')))),
                ],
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
                : implode(' · ', array_map('rpos_e', array_filter([$this->currency((int) $r['amount']), (string) ($r['payment_type'] ?? ''), (string) ($r['category_name'] ?? ''),
                    // #211: its branch, or the whole shop's
                    $r['location_id'] === null ? $L('rpos_expenses_branch_shop') : (string) ($r['location_name'] ?? ''), (string) ($r['supplier_name'] ?? '')], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    /** The Total row has no tick box (its first cell is empty) */
    private function without_total_tick(string $html): string
    {
        return (string) preg_replace('#<label><input data-index="\d+" name="ids\[\]" value="-" type="checkbox" aria-label="-"><span></span></label>#', '', $html);
    }

    /**
     * The payments summary under the list (get_expenses_manage_payments_summary: "Cash: ₱100.00" per payment type),
     * shown while the list has rows (under an empty list it is emptied, never left with the last figures)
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

    /** The payment types the form offers (Expense::get_payment_options); with e-wallets on (#212) the wallets' types too */
    private function payment_options(): array
    {
        $options = Expense_rules::payment_options(\Radiance\AppConfig::get('payment_options_order'), \Radiance\AppConfig::get('country_codes'));
        foreach ($this->wallets() as $wallet) {
            $options[(string) $wallet['payment_type']] ??= (string) $wallet['payment_type'];
        }

        return $options;
    }

    /** The shop's wallets while e-wallets are on (#212), [] while off */
    private function wallets(?int $keep = null): array
    {
        if (!\Radiance\Wallets::on($this->db())) {
            return [];
        }
        $store = new Wallet_store($this->db());
        $wallets = $store->wallets();
        if ($keep !== null && !in_array($keep, array_map(static fn (array $w): int => (int) $w['wallet_id'], $wallets), true) && ($own = $store->wallet($keep)) !== null) {
            $wallets[] = $own; // an archived wallet stays the expense's own
        }

        return $wallets;
    }

    /**
     * "Paid from wallet" as posted (#212): on (the switch, and the form had the field), the wallet's id (null: not a shop
     * wallet), its name, or the error: a wallet must be the shop's and paid with the expense's payment type
     * @return array{on: bool, id: ?int, name: ?string, error: ?array}
     */
    private function wallet_choice(array $post, string $payment_type, ?array $existing): array
    {
        if (!array_key_exists('wallet_id', $post) || !\Radiance\Wallets::on($this->db())) {
            return ['on' => false, 'id' => null, 'name' => null, 'error' => null];
        }
        $id = (int) Office_rules::text($post, 'wallet_id');
        if ($id <= 0) {
            return ['on' => true, 'id' => null, 'name' => null, 'error' => null];
        }
        foreach ($this->wallets(isset($existing['wallet_id']) ? (int) $existing['wallet_id'] : null) as $wallet) {
            if ((int) $wallet['wallet_id'] === $id) {
                return strcasecmp((string) $wallet['payment_type'], $payment_type) === 0
                    ? ['on' => true, 'id' => $id, 'name' => (string) $wallet['name'], 'error' => null]
                    : ['on' => true, 'id' => null, 'name' => null, 'error' => ['rpos_ewallet_expense_type', [(string) $wallet['name'], (string) $wallet['payment_type']]]];
            }
        }

        return ['on' => true, 'id' => null, 'name' => null, 'error' => ['rpos_ewallet_expense_missing', []]];
    }

    /**
     * Expenses::view: the stored expense, or a new one (now, the person signed in); $posted what was sent back when
     * there is something to fix
     */
    private function form(?array $expense, ?array $posted, array $errors, ?array $due = null): string
    {
        $store = $this->store();
        $format = $this->datetime_format();
        $now = date('Y-m-d H:i:s');
        // a due recurring expense (#167): the new expense filled in from it, dated its due day
        if ($expense === null && $due !== null) {
            [$schedule, $day] = $due;
            $expense = ['date' => $day < date('Y-m-d') ? $day . ' 09:00:00' : $now, 'supplier_id' => null, 'supplier_tax_code' => '', 'amount' => (int) $schedule['amount'], 'tax_amount' => 0,
                'payment_type' => (string) $schedule['payment_type'], 'expense_category_id' => (int) $schedule['expense_category_id'], 'employee_id' => $this->person_id,
                'description' => Expense_schedules::expense_description($schedule, $day), 'deleted' => 0, 'expense_id' => null,
                // #211: the recurring expense's branch passed on (shop-wide when it has none)
                'location_id' => isset($schedule['location_id']) ? (int) $schedule['location_id'] : null];
        }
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
            // #211: the expense's branch; a new one starts at the branch the person works at (shop-wide when none)
            'location_id' => $this->branch_text($expense !== null ? ($expense['location_id'] ?? null) : $this->working_branch()),
            // #212: the wallet it was paid from ('' not a shop wallet: every expense from before)
            'wallet_id' => $expense !== null && ($expense['wallet_id'] ?? null) !== null ? (string) (int) $expense['wallet_id'] : '',
        ];
        $iso = date('Y-m-d\TH:i:s', strtotime((string) ($expense['date'] ?? $now)) ?: time());
        if ($posted !== null) {
            foreach (['date', 'supplier_id', 'supplier_name', 'supplier_tax_code', 'amount', 'tax_amount', 'payment_type', 'expense_category_id', 'employee_id', 'description', 'location_id', 'wallet_id'] as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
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
            'expense_id' => $expense !== null && $expense['expense_id'] !== null ? (int) $expense['expense_id'] : null,
            'due' => $due !== null ? ['schedule_id' => (int) $due[0]['schedule_id'], 'due_date' => $due[1]] : null,
            'values' => $values,
            'iso' => $iso,
            'errors' => $errors,
            'payment_options' => $payments,
            'categories' => $store->categories($expense !== null ? (int) $expense['expense_category_id'] : null),
            // a shop with no category yet is told where they come from (#150)
            'can_categories' => \Radiance\Grants::has_module($this->db(), $this->person_id, 'expenses_categories'),
            'employees' => $this->employees($expense !== null ? (int) $expense['employee_id'] : null),
            'branches' => $this->branch_options($expense !== null && isset($expense['location_id']) && $expense['expense_id'] !== null ? (int) $expense['location_id'] : null),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'date_format' => $format,
            // #212: "Paid from wallet" while e-wallets are on and the shop has a wallet
            'wallets' => $this->wallets($expense !== null && ($expense['wallet_id'] ?? null) !== null ? (int) $expense['wallet_id'] : null),
        ]);
    }

    // ------------------------------------------------------------------ the branch (#211)

    /** The branch the signed-in person works at (Expense_store::working_branch), null when they sell from none */
    private function working_branch(): ?int
    {
        return $this->store()->working_branch($this->person_id, (int) ($_SESSION['rpos_sale_location'] ?? 0));
    }

    /** A branch as the form's dropdown holds it: '' for the whole shop, else its id */
    private function branch_text(mixed $location_id): string
    {
        return $location_id === null || $location_id === '' ? '' : (string) (int) $location_id;
    }

    /** The Branch dropdown: Shop-wide first, then the shop's branches ($keep, the record's own, kept even when archived) */
    private function branch_options(?int $keep): array
    {
        $options = ['' => \Radiance\Lang::line('rpos_expenses_branch_shop')];
        foreach ($this->store()->branches($keep) as $id => $name) {
            $options[(string) $id] = $name;
        }

        return $options;
    }

    private function store(): Expense_store
    {
        return new Expense_store($this->db());
    }
}

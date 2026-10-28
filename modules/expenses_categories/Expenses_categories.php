<?php
require_once dirname(__DIR__) . '/expenses/lib/Office_screen.php';
require_once __DIR__ . '/lib/Expense_category_store.php';

/**
 * Expense Categories (RadOSPOS controllers/Expenses_categories.php, models/Expense_category.php,
 * views/expenses_categories/*, tabular_helper get_expense_category_manage_table_headers / _data_row). Everything needs
 * the "expenses_categories" grant; every write is a POST (CSRF checked by modules/guard) and one transaction.
 *
 *   GET  expenses_categories                 the list (modules/table): Id, Category, Category Description
 *   GET  expenses_categories/search, /export the rows (HTMX), the CSV
 *   GET  expenses_categories/view/{id}       the category form (no id: a new category), into the slide-over dialog
 *   POST expenses_categories/save/{id}       save it
 *   POST expenses_categories/delete          delete the ticked categories (ids[])
 *
 * OSPOS loads expenses_lang.php after expenses_categories_lang.php, so "Category Name" reads "Category" there; the
 * same order here.
 */
class Expenses_categories extends Office_screen
{
    protected function module_id(): string
    {
        return 'expenses_categories';
    }

    protected function language_files(): array
    {
        return ['expenses_categories', 'expenses'];
    }

    /** expenses_categories/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        echo $this->form($id !== null ? $this->store()->category($id) : null, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->category($id) : null;
        if ($existing === null) {
            $id = null;
        }
        $parsed = Expense_category_store::parse($_POST, fn (string $name): bool => $store->name_taken($name, $id));
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        try {
            $saved = $store->save($id, $parsed['category']);
        } catch (Throwable $e) {
            error_log('radiance-pos expenses_categories/save: ' . $e->getMessage());
            $message = \Radiance\Lang::line('expenses_categories_error_adding_updating') . ' ' . $parsed['category']['category_name'];
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            echo $this->form($existing, $_POST, ['_' => ['expenses_categories_error_adding_updating', []]]);

            return;
        }
        $this->saved(\Radiance\Lang::line($id === null ? 'expenses_categories_successful_adding' : 'expenses_categories_successful_updating'), $saved);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('expenses_categories_none_selected'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('expenses_categories_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('expenses_categories_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos expenses_categories/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('expenses_categories_cannot_be_deleted'));
        }
    }

    // ------------------------------------------------------------------ the list

    protected function page(Table_list $list, array $result): array
    {
        return ['table_html' => $list->render($this->render('toolbar', []), $result)];
    }

    /** Expense_category::search + get_expense_category_data_row */
    protected function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'expense_category_id, category_name, category_description',
            'from' => '{expense_categories} expense_categories',
            'where' => ['deleted = 0'],
            'sortable' => [
                'expense_category_id' => 'expense_category_id',
                'category_name' => 'category_name',
                'category_description' => 'category_description',
            ],
            'search' => ['category_name', 'category_description'],
            // RadOSPOS sends no sort at first: the categories in id order
            'default_sort' => ['expense_category_id', 'asc'],
            'tiebreak' => 'expense_category_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);

        return $this->table->define([
            'id' => 'expenses_categories',
            'url' => rpos_url('expenses_categories/search'),
            'export_name' => 'expenses_categories',
            'query' => $query,
            'key' => 'expense_category_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('expenses_categories_no_expenses_categories_to_display'),
            // none yet (#156): New category
            'next' => Table_list::next([[rpos_url('expenses_categories/view'), $L('expenses_categories_new'), $L('expenses_categories_new')]], $this->db(), $this->person_id, 'expenses_categories'),
            'columns' => [
                'expense_category_id' => ['title' => $L('expenses_categories_category_id')],
                'category_name' => ['title' => $L('expenses_categories_name')],
                'category_description' => ['title' => $L('expenses_categories_description')],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('expenses_categories/view/' . (int) $r['expense_category_id']), $L('expenses_categories_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            'card_line' => static fn (array $r): string => implode(' · ', array_map('rpos_e', array_filter([(string) $r['category_description'], '#' . (int) $r['expense_category_id']], static fn (string $s): bool => trim($s) !== ''))),
        ]);
    }

    // ------------------------------------------------------------------ the form

    private function form(?array $category, ?array $posted, array $errors): string
    {
        $values = [
            'category_name' => (string) ($category['category_name'] ?? ''),
            'category_description' => (string) ($category['category_description'] ?? ''),
        ];
        if ($posted !== null) {
            foreach (array_keys($values) as $field) {
                $values[$field] = Office_rules::text($posted, $field);
            }
        }

        return $this->render('form', [
            'expense_category_id' => $category !== null ? (int) $category['expense_category_id'] : null,
            'values' => $values,
            'errors' => $errors,
        ]);
    }

    private function store(): Expense_category_store
    {
        return new Expense_category_store($this->db());
    }
}

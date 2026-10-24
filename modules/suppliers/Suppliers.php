<?php
require_once dirname(__DIR__) . '/people/Persons.php';
require_once __DIR__ . '/lib/Supplier_rules.php';
require_once __DIR__ . '/lib/Supplier_store.php';

/**
 * Suppliers (RadOSPOS controllers/Suppliers.php, models/Supplier.php, views/suppliers/form.php): the list, the supplier
 * form, deleting. Everything needs the "suppliers" grant; every write is a POST (CSRF checked by modules/guard).
 *
 *   GET  suppliers                the list (modules/table): ID, company, agency, category, names, email, phone
 *   GET  suppliers/search         its rows (HTMX);  GET suppliers/export: the rows as CSV
 *   GET  suppliers/view/{id}      the supplier form (no id: a new supplier), into the slide-over dialog
 *   POST suppliers/save/{id}      save it
 *   POST suppliers/delete         delete the ticked suppliers (ids[])
 *   GET  suppliers/suggest?term=  the look-up other screens use (Supplier::get_search_suggestions), JSON
 */
class Suppliers extends Persons
{
    protected function module_id(): string
    {
        return 'suppliers';
    }

    /** suppliers/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $supplier = $id !== null ? $this->store()->supplier($id) : null;
        echo $this->form($supplier, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $store = $this->store();
        $existing = $id !== null ? $store->supplier($id) : null;
        $id = $existing !== null ? $id : null;
        $parsed = Supplier_rules::parse($_POST, static fn (string $account): bool => $store->account_taken($account, $id));
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        $company = $parsed['supplier']['company_name'];
        try {
            $saved = $store->save($id, $parsed['person'], $parsed['supplier'], $parsed['bir']);
        } catch (Throwable $e) {
            error_log('radiance-pos suppliers/save: ' . $e->getMessage());
            $message = \Radiance\Lang::line('suppliers_error_adding_updating') . ' ' . $company;
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            echo $this->form($existing, $_POST, ['_' => ['suppliers_error_adding_updating', []]]);

            return;
        }
        $this->saved(\Radiance\Lang::line($id === null ? 'suppliers_successful_adding' : 'suppliers_successful_updating') . ' ' . $company, $saved);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = People_store::ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('suppliers_none_selected'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('suppliers_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('suppliers_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos suppliers/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('suppliers_cannot_be_deleted'));
        }
    }

    /** Supplier::get_search_suggestions(term, unique = true): companies, agencies, then names, at most 25 */
    public function suggest(): void
    {
        $this->open();
        $term = is_string($_GET['term'] ?? null) ? $_GET['term'] : '';
        $like = self::like($term);
        $rows = [];
        foreach ($this->db()->select("SELECT s.person_id, s.company_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.company_name LIKE :t ESCAPE '!' ORDER BY s.company_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => (string) $r['company_name']];
        }
        foreach ($this->db()->select("SELECT DISTINCT s.person_id, s.agency_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.agency_name LIKE :t ESCAPE '!' AND s.agency_name IS NOT NULL ORDER BY s.agency_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => (string) $r['agency_name']];
        }
        foreach ($this->db()->select("SELECT s.person_id, p.first_name, p.last_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!' OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!') ORDER BY p.last_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => $r['first_name'] . ' ' . $r['last_name']];
        }
        $this->json(array_slice($rows, 0, 25));
    }

    // ------------------------------------------------------------------ the list

    protected function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'people.person_id, suppliers.company_name, suppliers.agency_name, suppliers.category, people.last_name, people.first_name, people.email, people.phone_number',
            'from' => '{suppliers} suppliers JOIN {people} people ON suppliers.person_id = people.person_id',
            'where' => ['suppliers.deleted = 0'],
            'sortable' => [
                'people.person_id' => 'people.person_id',
                'company_name' => 'suppliers.company_name',
                'agency_name' => 'suppliers.agency_name',
                'category' => 'suppliers.category',
                'last_name' => 'people.last_name',
                'first_name' => 'people.first_name',
                'email' => 'people.email',
                'phone_number' => 'people.phone_number',
            ],
            // Supplier::search: names, company, agency, email, phone, account number, "first last"
            'search' => ['people.first_name', 'people.last_name', 'suppliers.company_name', 'suppliers.agency_name', 'people.email', 'people.phone_number', 'suppliers.account_number', "people.first_name || ' ' || people.last_name"],
            // OSPOS sends no sort at first, and MySQL returns the rows in key order
            'default_sort' => ['people.person_id', 'asc'],
            'tiebreak' => 'people.person_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $columns = $this->people_columns([
            'company_name' => ['title' => $L('suppliers_company_name')],
            'agency_name' => ['title' => $L('suppliers_agency_name')],
            'category' => ['title' => $L('suppliers_category'), 'value' => static fn (array $r): string => rpos_e(Supplier_rules::category_name((int) $r['category']))],
        ], []);

        return $this->define_list($query, $columns, static fn (array $r): string => self::card_parts([trim($r['first_name'] . ' ' . $r['last_name']), $r['phone_number']], (int) $r['person_id']));
    }

    // ------------------------------------------------------------------ the form

    private function form(?array $supplier, ?array $posted, array $errors): string
    {
        \Radiance\Lang::load('rpos_bir');
        $values = $supplier ?? [];
        $person = $values;
        if ($posted !== null) {
            foreach (['company_name', 'agency_name', 'category', 'account_number', 'tax_id', 'bir_payee_type', 'bir_vat_status', 'bir_atc', 'bir_registered_name', 'bir_registered_address', 'bir_zip'] as $field) {
                $values[$field] = People_rules::text($posted, $field);
            }
            $person = self::posted_person($posted);
        }

        return $this->render('form', [
            'person_id' => $supplier !== null ? (int) $supplier['person_id'] : null,
            'values' => $values,
            'errors' => $errors,
            'error_box' => $this->error_box($errors),
            'basic_info' => $this->basic_info($person, $errors),
        ]);
    }

    private function store(): Supplier_store
    {
        return new Supplier_store($this->db());
    }
}

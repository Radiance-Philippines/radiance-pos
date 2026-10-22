<?php
require_once dirname(__DIR__) . '/people/Persons.php';
require_once __DIR__ . '/lib/Customer_rules.php';
require_once __DIR__ . '/lib/Customer_store.php';
require_once __DIR__ . '/lib/Customer_import.php';
require_once __DIR__ . '/lib/Customer_mailchimp.php';

/**
 * Customers (RadOSPOS controllers/Customers.php, models/Customer.php, views/customers/*): the list with Total Spent,
 * the customer form with its Stats (and MailChimp) tab, the SC/PWD discount code (C-028), deleting, the CSV import.
 * Everything needs the "customers" grant; every write is a POST (CSRF checked by modules/guard) in one transaction.
 *
 *   GET  customers                  the list (modules/table): ID, last / first name, email, phone, Total Spent
 *   GET  customers/search           its rows (HTMX);  GET customers/export: the rows as CSV
 *   GET  customers/view/{id}        the customer form (no id: a new customer), into the slide-over dialog
 *   POST customers/save/{id}        save it (then MailChimp, when the shop has it)
 *   POST customers/delete           delete the ticked customers (ids[])
 *   GET  customers/csv_import       the import dialog;  GET customers/csv: the template
 *   POST customers/do_csv_import    import a file
 *   GET  customers/suggest?term=    the customer look-up (Customer::get_search_suggestions), JSON
 */
class Customers extends Persons
{
    protected function module_id(): string
    {
        return 'customers';
    }

    /** customers/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $customer = $id !== null ? $this->store()->customer($id) : null;
        echo $this->form($customer, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $store = $this->store();
        $existing = $id !== null ? $store->customer($id) : null;
        $id = $existing !== null ? $id : null;
        $parsed = Customer_rules::parse($_POST, $this->rules_context($existing, $id));
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        $person = $parsed['person'];
        $name = $person['first_name'] . ' ' . $person['last_name'];
        try {
            $saved = $store->save($id, $person, $parsed['customer']);
        } catch (Throwable $e) {
            error_log('radiance-pos customers/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('customers_error_adding_updating') . ' ' . $name]]);
            echo $this->form($existing, $_POST, ['_' => ['customers_error_adding_updating', []]]);

            return;
        }
        // save the customer to the shop's MailChimp list (after the database work is saved)
        Customer_mailchimp::from_settings()?->save_member($person['email'], $person['first_name'], $person['last_name'], $parsed['mailchimp']['status'], $parsed['mailchimp']['vip']);
        $this->saved(\Radiance\Lang::line($id === null ? 'customers_successful_adding' : 'customers_successful_updating') . ' ' . $name, $saved);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = People_store::ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('customers_none_selected'));

            return;
        }
        try {
            $done = $this->store()->delete($ids, \Radiance\AppConfig::enabled('enforce_privacy'));
        } catch (Throwable $e) {
            error_log('radiance-pos customers/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('customers_cannot_be_deleted'));

            return;
        }
        $mailchimp = Customer_mailchimp::from_settings();
        foreach ($done as $customer) {
            $mailchimp?->remove_member($customer['email']);
        }
        if (count($done) === count($ids)) {
            $this->deleted(true, \Radiance\Lang::line('customers_successful_deleted') . ' ' . count($done) . ' ' . \Radiance\Lang::line('customers_one_or_multiple'));
        } else {
            $this->deleted(false, \Radiance\Lang::line('customers_cannot_be_deleted'));
        }
    }

    /** GET customers/csv_import: the import dialog (views/customers/form_csv_import.php) */
    public function csv_import(): void
    {
        $this->open();
        echo $this->render('csv_import', ['errors' => []]);
    }

    /** GET customers/csv: import_customers.csv, as RadOSPOS ships it */
    public function csv(): void
    {
        $this->open();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="import_customers.csv"');
        header('Cache-Control: no-store');
        echo Customer_import::template();
    }

    /** POST customers/do_csv_import: every line checked first, then the good ones written in batches */
    public function do_csv_import(): void
    {
        $this->open(true);
        $file = $_FILES['file_path'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            echo $this->render('csv_import', ['errors' => ['file_path' => ['common_import_full_path', []]]]);

            return;
        }
        $close = function (bool $success, string $message): void {
            $this->trigger([
                'rpos-toast' => ['type' => $success ? 'success' : 'danger', 'message' => $message],
                'rpos-table-refresh' => ['table' => 'customers'],
                'rpos-dialog-close' => true,
            ]);
            header('HX-Reswap: none');
        };
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $close(false, \Radiance\Lang::line('customers_csv_import_failed'));

            return;
        }
        set_time_limit(240);
        $rows = Customer_import::read((string) $file['tmp_name']);
        if ($rows === null) {
            $close(false, \Radiance\Lang::line('customers_csv_import_nodata_wrongformat'));

            return;
        }
        $store = $this->store();
        $checked = Customer_import::check($rows, [
            'email_taken' => static fn (string $email): bool => $store->email_taken($email, null),
            'account_taken' => static fn (string $account): bool => $store->account_taken($account, null),
            'person_id' => $this->person_id,
            'now' => date('Y-m-d H:i:s'),
        ]);
        try {
            $store->import($checked['rows']);
        } catch (Throwable $e) {
            error_log('radiance-pos customers/do_csv_import: ' . $e->getMessage());
            $close(false, \Radiance\Lang::line('customers_csv_import_failed'));

            return;
        }
        $mailchimp = Customer_mailchimp::from_settings();
        foreach ($checked['rows'] as $row) {
            $mailchimp?->save_member($row['person']['email'], $row['person']['first_name'], $row['person']['last_name'], null, null);
        }
        if ($checked['failed'] !== []) {
            $close(false, Customer_import::failure_message(\Radiance\Lang::line('customers_csv_import_partially_failed'), $checked['failed']));
        } else {
            $close(true, \Radiance\Lang::line('customers_csv_import_success'));
        }
    }

    /** Customer::get_search_suggestions(term, unique = true): "First Last [Company] [Phone]", at most 25 */
    public function suggest(): void
    {
        $this->open();
        $term = is_string($_GET['term'] ?? null) ? $_GET['term'] : '';
        $rows = $this->db()->select(
            "SELECT c.person_id, p.first_name, p.last_name, c.company_name, p.phone_number
             FROM {customers} c JOIN {people} p ON p.person_id = c.person_id
             WHERE c.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!' OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!'
                OR p.email LIKE :t ESCAPE '!' OR p.phone_number LIKE :t ESCAPE '!' OR c.company_name LIKE :t ESCAPE '!')
             ORDER BY p.last_name, c.person_id LIMIT 25",
            ['t' => self::like($term)]
        );
        $this->json(array_map(static fn (array $r): array => [
            'value' => (int) $r['person_id'],
            'label' => $r['first_name'] . ' ' . $r['last_name'] . ((string) $r['company_name'] !== '' ? ' [' . $r['company_name'] . ']' : '') . ((string) $r['phone_number'] !== '' ? ' [' . $r['phone_number'] . ']' : ''),
        ], $rows));
    }

    // ------------------------------------------------------------------ the list

    protected function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'people.person_id, people.last_name, people.first_name, people.email, people.phone_number',
            'from' => '{customers} customers JOIN {people} people ON customers.person_id = people.person_id',
            'where' => ['customers.deleted = 0'],
            'sortable' => [
                'people.person_id' => 'people.person_id',
                'last_name' => 'people.last_name',
                'first_name' => 'people.first_name',
                'email' => 'people.email',
                'phone_number' => 'people.phone_number',
            ],
            // Customer::search: names, email, phone, account number, company, "first last"
            'search' => ['people.first_name', 'people.last_name', 'people.email', 'people.phone_number', 'customers.account_number', 'customers.company_name', "people.first_name || ' ' || people.last_name"],
            // OSPOS sends no sort at first, and MySQL returns the rows in key order
            'default_sort' => ['people.person_id', 'asc'],
            'tiebreak' => 'people.person_id',
        ]);
        $columns = $this->people_columns([], [
            'total' => [
                'title' => \Radiance\Lang::line('common_total_spent'),
                'sortable' => false,
                'value' => static fn (array $r): string => rpos_e(\Radiance\Money::format((int) ($r['total'] ?? 0))),
                'csv' => static fn (array $r): string => \Radiance\Money::to_decimal((int) ($r['total'] ?? 0), 2),
            ],
        ]);
        $store = $this->store();

        return $this->define_list(
            $query,
            $columns,
            static fn (array $r): string => self::card_parts([$r['first_name'], $r['phone_number'], \Radiance\Money::format((int) ($r['total'] ?? 0))], (int) $r['person_id']),
            static function (array $rows) use ($store): array {
                $totals = $store->totals(array_map(static fn (array $r): int => (int) $r['person_id'], $rows));
                foreach ($rows as &$row) {
                    $row['total'] = $totals[(int) $row['person_id']] ?? 0;
                }

                return $rows;
            }
        );
    }

    // ------------------------------------------------------------------ the form

    /** What Customer_rules::parse needs from the database and the settings */
    private function rules_context(?array $existing, ?int $id): array
    {
        $store = $this->store();

        return [
            'existing' => $existing,
            'person_id' => $this->person_id,
            'now' => date('Y-m-d H:i:s'),
            'rewards' => \Radiance\AppConfig::enabled('customer_reward_enable'),
            'package_ids' => array_map('intval', array_keys($this->packages())),
            'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'tax_codes' => $this->tax_codes(),
            'email_taken' => static fn (string $email): bool => $store->email_taken($email, $id),
            'account_taken' => static fn (string $account): bool => $store->account_taken($account, $id),
        ];
    }

    /**
     * The customer form (views/customers/form.php): $customer the stored one (null: new), $posted what was sent back
     * when there is something to fix
     */
    private function form(?array $customer, ?array $posted, array $errors): string
    {
        $values = $customer ?? [
            'consent' => \Radiance\AppConfig::enabled('enforce_privacy') ? 0 : 1, 'taxable' => 1, 'discount' => null, 'discount_type' => Customer_rules::PERCENT,
            'discount_code' => '', 'package_id' => null, 'points' => null, 'sales_tax_code_id' => null, 'date' => date('Y-m-d H:i:s'), 'employee_id' => $this->person_id,
        ];
        $person = $values;
        $tax_codes = $this->tax_codes();
        $tax_code_name = isset($values['sales_tax_code_id']) && isset($tax_codes[(int) $values['sales_tax_code_id']]) ? $tax_codes[(int) $values['sales_tax_code_id']] : '';
        $discount = $values['discount'] === null || $values['discount'] === '' ? '' : \Radiance\Money::to_decimal((int) $values['discount'], 2);
        $fields = [
            'consent' => !empty($values['consent']),
            'discount_type' => (string) (int) $values['discount_type'],
            'discount_code' => (string) ($values['discount_code'] ?? ''),
            'discount' => $discount,
            'company_name' => (string) ($values['company_name'] ?? ''),
            'account_number' => (string) ($values['account_number'] ?? ''),
            'tax_id' => (string) ($values['tax_id'] ?? ''),
            'package_id' => (string) ($values['package_id'] ?? ''),
            'taxable' => !empty($values['taxable']),
            'sales_tax_code_id' => (string) ($values['sales_tax_code_id'] ?? ''),
            'sales_tax_code_name' => $tax_code_name,
        ];
        if ($posted !== null) {
            foreach (['discount_type', 'discount_code', 'discount', 'company_name', 'account_number', 'tax_id', 'package_id', 'sales_tax_code_id', 'sales_tax_code_name'] as $field) {
                if (is_string($posted[$field] ?? null)) {
                    $fields[$field] = $posted[$field];
                }
            }
            $fields['consent'] = isset($posted['consent']);
            $fields['taxable'] = isset($posted['taxable']);
            $person = self::posted_person($posted);
        }
        $employee = $this->db()->row('SELECT p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :id', ['id' => (int) $values['employee_id']]);
        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $values['date']);
        $id = $customer !== null ? (int) $customer['person_id'] : null;

        $stats = $id !== null ? $this->store()->stats($id, (int) \Radiance\AppConfig::get('currency_decimals', '2'), (int) \Radiance\AppConfig::get('quantity_decimals', '0')) : null;
        $mailchimp = null;
        if ($id !== null && (string) $values['email'] !== '' && ($chimp = Customer_mailchimp::from_settings()) !== null && ($member = $chimp->member((string) $values['email'])) !== null) {
            $activity = $chimp->activity((string) $values['email']);
            $mailchimp = $activity !== null ? ['member' => $member, 'activity' => $activity] : null;
        }

        return $this->render('form', [
            'person_id' => $id,
            'fields' => $fields,
            'errors' => $errors,
            'error_box' => $this->error_box($errors),
            'basic_info' => $this->basic_info($person, $errors),
            'employee' => $employee !== null ? $employee['first_name'] . ' ' . $employee['last_name'] : '',
            'date_text' => $date ? $date->format(\Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A')) : (string) $values['date'],
            'rewards' => \Radiance\AppConfig::enabled('customer_reward_enable'),
            'packages' => ['' => \Radiance\Lang::line('items_none')] + $this->packages(),
            'points' => $values['points'] === null ? '' : (string) $values['points'],
            'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'tax_codes' => $tax_codes,
            'stats' => $stats,
            'mailchimp' => $mailchimp,
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => self::currency_after(),
            'amount' => static fn (int $centavos): string => self::amount_text($centavos, 2),
            'amount_micro' => static fn (int $micro): string => self::amount_text($micro, 6),
        ]);
    }

    /** to_currency_no_money: the shop's decimals and grouping, no symbol, rounded half to even (ICU, as OSPOS shows it) */
    private static function amount_text(int $value, int $scale): string
    {
        $decimals = max(0, min(2, (int) \Radiance\AppConfig::get('currency_decimals', '2')));
        $factor = 10 ** ($scale - $decimals);
        $q = intdiv($value, $factor);
        $r = abs($value % $factor) * 2;
        if ($r > $factor || ($r === $factor && $q % 2 !== 0)) {
            $q += $value < 0 ? -1 : 1;
        }
        $text = \Radiance\Money::to_decimal(abs($q), $decimals);
        $grouping = \Radiance\AppConfig::get('thousands_separator', '1');
        if ($grouping !== '0' && $grouping !== '') {
            $parts = explode('.', $text);
            $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = implode('.', $parts);
        }

        return ($q < 0 ? '-' : '') . $text;
    }

    /** OSPOS's currency_side(): the symbol after the amount for the shop's number locale */
    private static function currency_after(): bool
    {
        if (!class_exists('NumberFormatter')) {
            return false;
        }
        $fmt = new NumberFormatter(\Radiance\AppConfig::get('number_locale', 'en_US') ?: 'en_US', NumberFormatter::CURRENCY);
        $fmt->setSymbol(NumberFormatter::CURRENCY_SYMBOL, '¤');

        return !preg_match('/^¤/', (string) $fmt->getPattern());
    }

    /** Customer_rewards::get_all: the packages not deleted, id => name */
    private function packages(): array
    {
        return array_map('strval', array_column($this->db()->select('SELECT package_id, package_name FROM {customers_packages} WHERE deleted = 0 ORDER BY package_id'), 'package_name', 'package_id'));
    }

    /** The tax codes not deleted, id => "CODE name" (Tax_code::get_tax_codes_search_suggestions' labels) */
    private function tax_codes(): array
    {
        $codes = [];
        foreach ($this->db()->select('SELECT tax_code_id, tax_code, tax_code_name FROM {tax_codes} WHERE deleted = 0 ORDER BY tax_code_name, tax_code_id') as $row) {
            $codes[(int) $row['tax_code_id']] = $row['tax_code'] . ' ' . $row['tax_code_name'];
        }

        return $codes;
    }

    private function store(): Customer_store
    {
        return new Customer_store($this->db());
    }
}

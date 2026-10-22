<?php
require_once __DIR__ . '/lib/People_namecase.php';
require_once __DIR__ . '/lib/People_rules.php';
require_once __DIR__ . '/lib/People_store.php';

/**
 * What Customers, Suppliers and Employees share (RadOSPOS controllers/Persons.php over Secure_Controller.php, and
 * views/people/manage.php): the list page with its New / CSV Import buttons and its Delete / Email toolbar, the rows
 * (HTMX), the CSV export, the person fields of the forms, and the plumbing every handler runs first: the module's
 * grant (Employee::has_module_grant), POST for a write (modules/guard has already checked its CSRF token).
 * Not a module of its own: there is no modules/people/People.php, so /people is a 404.
 */
abstract class Persons extends Trongate
{
    protected ?Db $db = null;
    protected int $person_id = 0;

    /** customers | suppliers | employees (the URL, the grant, the language prefix) */
    abstract protected function module_id(): string;

    /** The list for a request (the shared table, modules/table) */
    abstract protected function list(array $get): Table_list;

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $module = $this->module_id();
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_' . $module),
            'view_module' => 'people',
            'view_file' => 'manage',
            'controller_name' => $module,
            'csv_import' => $module === 'customers',
            'table_html' => $list->render($this->render_people('toolbar', ['controller_name' => $module]), $list->fetch($this->db(), $_GET)),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** GET: the list's rows again (search, sort, page) */
    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    /** GET: every row of the current filter as CSV */
    public function export(): void
    {
        $this->open();
        $this->list($_GET)->csv($this->db(), $_GET);
    }

    // ------------------------------------------------------------------ the list's columns

    /**
     * get_person_data_row / get_customer_data_row / get_supplier_data_row: ID, the module's own columns, the names,
     * email (a mailto link), phone, $after, then the SMS link (with the messages grant) and the edit link
     * @param array<string, array<string, mixed>> $before columns between ID and the names (suppliers)
     * @param array<string, array<string, mixed>> $after columns after the phone number (customers' Total Spent)
     * @return array<string, array<string, mixed>>
     */
    protected function people_columns(array $before, array $after, string $headline = 'last_name'): array
    {
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $module = $this->module_id();
        $columns = ['people.person_id' => ['title' => $L('common_id'), 'field' => 'person_id']] + $before + [
            'last_name' => ['title' => $L('common_last_name')],
            'first_name' => ['title' => $L('common_first_name')],
            'email' => [
                'title' => $L('common_email'),
                'value' => static fn (array $r): string => (string) $r['email'] === '' ? '' : '<a href="' . rpos_e('mailto:' . $r['email']) . '">' . rpos_e((string) $r['email']) . '</a>',
                'csv' => static fn (array $r): string => (string) $r['email'],
            ],
            'phone_number' => ['title' => $L('common_phone_number')],
        ] + $after;
        $columns[$headline]['card'] = 'headline';
        if ($this->messages_available()) {
            $columns['messages'] = [
                'title' => '',
                'value' => static fn (array $r): string => (string) $r['phone_number'] === '' ? '' : Table_list::dialog_link(rpos_url('messages/view/' . (int) $r['person_id']), $L('messages_sms_send'), '<span class="glyphicon glyphicon-phone"></span>', ['submit' => $L('common_submit')]),
            ];
        }
        $columns['edit'] = [
            'title' => '',
            'card' => 'open',
            'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url($module . '/view/' . (int) $r['person_id']), $L($module . '_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
        ];

        return $columns;
    }

    /** The SMS column: the person holds "messages" (tabular_helper) and this install has the Messages module */
    protected function messages_available(): bool
    {
        return is_file(dirname(__DIR__) . '/messages/Messages.php') && \Radiance\Grants::has($this->db(), $this->person_id, 'messages');
    }

    /** The shared table definition around a module's query and columns */
    protected function define_list(Table_query $query, array $columns, callable $card_line, ?callable $prepare = null): Table_list
    {
        $module = $this->module_id();

        return $this->table->define([
            'id' => $module,
            'url' => rpos_url($module . '/search'),
            'export_url' => rpos_url($module . '/export'),
            'export_name' => $module,
            'query' => $query,
            'key' => 'person_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => \Radiance\Lang::line('common_no_persons_to_display'),
            'prepare' => $prepare,
            'columns' => $columns,
            'card_line' => $card_line,
        ]);
    }

    /** "Juan Dela Cruz · 0917 123 4567 · #12": a phone card's line */
    protected static function card_parts(array $parts, int $id): string
    {
        $parts = array_values(array_filter(array_map('strval', $parts), static fn (string $p): bool => trim($p) !== ''));
        $parts[] = '#' . $id;

        return implode(' · ', array_map('rpos_e', $parts));
    }

    // ------------------------------------------------------------------ forms

    /**
     * The person fields (views/people/form_basic_info.php)
     * @param array<string, mixed> $values the stored or posted person
     * @param array<string, array{0: string, 1: list<string>}> $errors
     */
    protected function basic_info(array $values, array $errors): string
    {
        return $this->render_people('basic_info', ['person' => $values, 'errors' => $errors]);
    }

    /** The posted person fields as they were typed, for showing the form again */
    protected static function posted_person(array $post): array
    {
        $person = [];
        foreach (array_keys(People_rules::FIELDS) as $field) {
            $person[$field] = People_rules::text($post, $field);
        }
        $gender = $post['gender'] ?? null;
        $person['gender'] = $gender === '1' || $gender === '0' ? $gender : null;

        return $person;
    }

    /** The error box of a form (jQuery validate's #error_message_box: one label per field) */
    protected function error_box(array $errors): string
    {
        return $this->render_people('errors', ['errors' => $errors]);
    }

    // ------------------------------------------------------------------ plumbing

    /**
     * Every request: the module's grant (Secure_Controller), a POST for a write. Loads the wording the screens use.
     */
    protected function open(bool $write = false): void
    {
        foreach (['customers', 'suppliers', 'employees', 'items', 'bootstrap_tables', 'datepicker', 'error', 'messages', 'rpos_table', 'rpos_people'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, $this->module_id())) {
            $this->refuse(\Radiance\Lang::line('error_no_permission_module') . ' ' . \Radiance\Lang::line('module_' . $this->module_id()));
        }
    }

    /** 403 with a reason: a toast for HTMX, plain text otherwise */
    protected function refuse(string $message, int $status = 403): never
    {
        http_response_code($status);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            header('HX-Reswap: none');
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit;
    }

    protected function db(): Db
    {
        return $this->db ??= new Db();
    }

    /** The id in <module>/<method>/{id} (Trongate keeps the query string on the last segment) */
    protected function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    /**
     * HTMX events for the page (HX-Trigger): a toast, a list refresh, closing the dialog. Plain ASCII JSON (a header is
     * read as Latin-1).
     */
    protected function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    /** A success: the toast, the list again with the row lit up, the dialog closed */
    protected function saved(string $message, int $id): void
    {
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => $message],
            'rpos-table-refresh' => ['table' => $this->module_id(), 'highlight' => (string) $id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** After a delete: the toast, and the list again with the filters the button sent (it is inside the list's form) */
    protected function deleted(bool $success, string $message): void
    {
        $this->trigger(['rpos-toast' => ['type' => $success ? 'success' : 'danger', 'message' => $message]]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    /** A view of the module (modules/<module>/views) */
    protected function render(string $view, array $data): string
    {
        return $this->include_view(dirname(__DIR__) . '/' . $this->module_id() . '/views/' . $view . '.php', $data);
    }

    /** A shared view (modules/people/views) */
    protected function render_people(string $view, array $data): string
    {
        return $this->include_view(__DIR__ . '/views/' . $view . '.php', $data);
    }

    private function include_view(string $file, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string) ob_get_clean();
    }

    /** JSON for the autocomplete look-ups (suggest) */
    protected function json(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /** CodeIgniter's like(): '%text%' with %, _ and ! taken literally (ESCAPE '!') */
    protected static function like(string $text): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
    }
}

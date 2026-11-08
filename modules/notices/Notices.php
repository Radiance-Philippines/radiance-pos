<?php
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/lib/Notice_html.php';
require_once __DIR__ . '/lib/Notice_store.php';
require_once __DIR__ . '/lib/Notice_rules.php';

/**
 * Notices (C-046; the Office menu): the list of every notice, the notice form (category, title, message, and who gets it: the
 * picked employees, everyone, or a location's people, C-036), deleting, and acknowledging a receiving notice from the
 * Notice board (C-049). Everything needs the "notices" grant (Employee::has_module_grant, the
 * acknowledgement included); every write is a POST (modules/guard checks its CSRF
 * token) in one Db::transaction(). A notice is written, changed or deleted by the system user alone (owner, 2026-11-09:
 * "only system users", core/Support::SYSTEM_ONLY): the rest see the list and the notices read-only, and still
 * acknowledge a receiving notice on the Notice board.
 *
 *   GET  notices                      the list (modules/table): ID, Category, Location, Title
 *   GET  notices/search, notices/export   its rows (HTMX), its CSV
 *   GET  notices/view/{id}            the notice form (no id: a new notice), into the slide-over dialog
 *   POST notices/save/{id}            save it and its recipients
 *   POST notices/delete               delete the ticked notices (ids[]), for good
 *   POST notices/acknowledged/{id}    acknowledge a receiving notice (the Notice board's Acknowledge button)
 *
 * Changed by the owner (2026-10-25, #107): EMPLOYEE (a notice to picked people) is no longer offered for a new notice,
 * the chat does it; one already sent as EMPLOYEE keeps its category and picker when edited, and the list and the board
 * still show it. UPDATE notices are kept for Settings > General's months (rpos_notice_update_months, 6 when not set),
 * then removed nightly by tools/live-prune.php (Notice_store::expire_updates); every other category is kept.
 *
 * Fixed on purpose (security / data integrity):
 * - the form's rules are checked on the server, not only in the browser: an unknown category, a person who is
 *   not an employee, a location the author does not hold, an over-long title or message are refused;
 * - an EMPLOYEE notice saved again without touching the picker keeps its employees (the hidden list is never emptied
 *   on opening the form, so the save still reaches them); the picker lists every employee not deleted (never just
 *   the first 5 by last name, deleted ones included);
 * - saving makes the recipients exactly the new ones, also when there are none (so
 *   a notice moved to a location with no staff leaves the old recipients' boards);
 * - acknowledging: only a receiving notice addressed to the person, once (never any notice id, and a second
 *   click never adds a second "Acknowledged by" to the notice and the receiving); the receiving is the one the notice's
 *   title links to, never one from the request;
 * - titles print as safe HTML in the list too (C-112, Notice_html);
 * - the Location column sorts (by a column its query has, so the list never comes back empty).
 * KEPT as the shops know it: the author becomes whoever saved the notice last; "All" means every employee for a notice
 * written here (an automatic notice's "All" means everyone with a location); acknowledging needs the "notices" grant,
 * so a cashier without it is refused (owner to decide).
 */
class Notices extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_notices'),
            'view_module' => 'notices',
            'view_file' => 'manage',
            'table_html' => $list->render($this->render('toolbar', ['system' => $this->system()]), $list->fetch($this->db(), $_GET)),
            'system' => $this->system(),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    /** notices/view/{id}: the notice form; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $notice = $id !== null ? $this->store()->notice($id) : null;
        echo $this->form($notice, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $this->system_only();
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->notice($id) : null;
        // EMPLOYEE only for a notice already sent as one (#107)
        $parsed = Notice_rules::parse($_POST, $store->allowed_locations($this->person_id), $store->employees(), $existing !== null ? (string) $existing['category'] : null);
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        $notice = $parsed['notice'];
        $title = Notice_html::text($notice['title']);
        try {
            $saved = $store->save(
                $existing !== null ? (int) $existing['notice_id'] : null,
                $notice,
                $store->recipients_for($notice['category'], $notice['stock_location'], $parsed['picked']),
                $this->person_id,
                date('Y-m-d H:i:s')
            );
        } catch (Throwable $e) {
            error_log('radiance-pos notices/save: ' . $e->getMessage());
            $message = \Radiance\Lang::line('rpos_home_notices_error_adding_updating') . ' ' . $title;
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            echo $this->form($existing, $_POST, ['_' => ['rpos_home_notices_error_adding_updating', []]]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($existing === null ? 'rpos_home_notices_successful_adding' : 'notices_successful_updating') . ' ' . $title],
            'rpos-table-refresh' => ['table' => 'notices', 'highlight' => (string) $saved],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    public function delete(): void
    {
        $this->open(true);
        $this->system_only();
        $ids = [];
        foreach (is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [] as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('rpos_home_notices_none_selected'));

            return;
        }
        try {
            $done = $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('notices_successful_deleted') . ' ' . $done . ' ' . \Radiance\Lang::line('notices_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos notices/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('rpos_home_notices_cannot_be_deleted'));
        }
    }

    /** POST notices/acknowledged/{id}: the Notice board's Acknowledge (a toast; the board closes on success, as there) */
    public function acknowledged(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        try {
            $result = $id !== null ? $this->store()->acknowledge($id, $this->person_id, date('Y-m-d H:i:s')) : 'not_possible';
        } catch (Throwable $e) {
            error_log('radiance-pos notices/acknowledged: ' . $e->getMessage());
            $result = 'failed';
        }
        $messages = ['ok' => 'rpos_home_notice_acknowledged', 'not_possible' => 'rpos_home_notice_acknowledge_not_possible', 'not_yours' => 'rpos_home_notice_not_yours', 'failed' => 'rpos_home_notice_acknowledge_failed'];
        $events = ['rpos-toast' => ['type' => $result === 'ok' ? 'success' : 'danger', 'message' => \Radiance\Lang::line($messages[$result])]];
        if ($result === 'ok') {
            $events['rpos-dialog-close'] = true;
        }
        $this->trigger($events);
        header('HX-Reswap: none');
    }

    // ------------------------------------------------------------------ the list

    private function list(array $get): Table_list
    {
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        // the shop's people open a notice to read it: no Submit, no New (core/Support::SYSTEM_ONLY)
        $system = $this->system();
        $buttons = $system ? ['submit' => $L('common_submit')] : [];
        $all = $L('rpos_home_notice_all');
        $target = $L('rpos_home_notice_target_employees');
        $location_label = static fn (array $r): string => (int) $r['stock_location'] === Notice_store::ALL ? $all : ((int) $r['stock_location'] === Notice_store::TARGET_EMPLOYEES ? $target : (string) $r['location_name']);
        $category_label = static function (array $r) use ($L): string {
            $key = 'radiance_notice_category_' . strtolower((string) $r['category']);
            $line = $L($key);

            return $line !== $key ? $line : (string) $r['category'];
        };

        // Notice::search: the category, the title, the location's name; a search containing "all" also finds the
        // notices to everyone (-1), one containing "target employee" those to picked employees (-2). The words shown
        // in the person's language count too (a Taglish list shows "Lahat"), and so does the category as shown.
        $search = ['notices.category', 'notices.title', 'sl.location_name'];
        $params = [];
        $term = is_string($get['search'] ?? null) ? mb_substr($get['search'], 0, Table_query::SEARCH_MAX) : '';
        if ($term !== '') {
            $lower = mb_strtolower($term);
            $has = static fn (array $words): bool => array_filter($words, static fn (string $w): bool => $w !== '' && str_contains($lower, $w)) !== [];
            if ($has(['all', mb_strtolower($all)])) {
                $search[] = 'CASE WHEN notices.stock_location = -1 THEN :rpos_notice_term END';
                $params['rpos_notice_term'] = $term;
            } elseif ($has(['target employee', mb_strtolower($target)])) {
                $search[] = 'CASE WHEN notices.stock_location = -2 THEN :rpos_notice_term END';
                $params['rpos_notice_term'] = $term;
            }
            $case = 'CASE notices.category';
            foreach (Notice_store::CATEGORIES as $i => $code) {
                $case .= " WHEN '" . $code . "' THEN :rpos_notice_category_$i";
                $params["rpos_notice_category_$i"] = $category_label(['category' => $code]);
            }
            $search[] = $case . ' END';
        }

        $query = $this->table->query([
            'select' => 'notices.notice_id, notices.category, notices.title, notices.stock_location, sl.location_name',
            'from' => '{notices} notices LEFT JOIN {stock_locations} sl ON sl.location_id = notices.stock_location',
            'params' => $params,
            'sortable' => [
                'notice_id' => 'notices.notice_id',
                'category' => 'notices.category',
                // by the name shown ("All", "Target Employees" in the person's language, quoted by PDO)
                'location' => 'CASE notices.stock_location WHEN -1 THEN ' . $this->db()->pdo()->quote($all) . ' WHEN -2 THEN ' . $this->db()->pdo()->quote($target) . ' ELSE sl.location_name END',
                'title' => 'notices.title',
            ],
            'search' => $search,
            // no sort asked at first: the grouped rows in key order
            'default_sort' => ['notice_id', 'asc'],
            'tiebreak' => 'notices.notice_id',
        ]);

        return $this->table->define([
            'id' => 'notices',
            'url' => rpos_url('notices/search'),
            'export_name' => 'notices',
            'query' => $query,
            'key' => 'notice_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('notices_no_notices_to_display'),
            // none yet (#156): New notice, the page's tutorial
            'next' => Table_list::next($system ? [[rpos_url('notices/view'), $L('notices_new'), $L('notices_new')]] : [], $this->db(), $this->person_id, 'notices'),
            'columns' => [
                'notice_id' => ['title' => $L('common_id')],
                'category' => ['title' => $L('notices_category'), 'value' => static fn (array $r): string => rpos_e($category_label($r))],
                'location' => ['title' => $L('notices_location'), 'value' => static fn (array $r): string => rpos_e($location_label($r))],
                'title' => [
                    'title' => $L('notices_title'),
                    'value' => static fn (array $r): string => Notice_html::html((string) $r['title']),
                ],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('notices/view/' . (int) $r['notice_id']), $L('notices_update'), '<span class="glyphicon glyphicon-edit"></span>', $buttons),
                ],
            ],
            'card_line' => static fn (array $r): string => rpos_e($category_label($r) . ' · ' . $location_label($r) . ' · #' . (int) $r['notice_id']),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * The notice form (views/notices/form.php): $notice the stored one (null: new), $posted what was sent back when
     * there is something to fix
     */
    private function form(?array $notice, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $author_id = $notice !== null && !empty($notice['author_id']) ? (int) $notice['author_id'] : $this->person_id;
        $author = $store->person($author_id) ?? ['first_name' => '', 'last_name' => ''];
        $values = [
            'category' => (string) ($notice['category'] ?? ''),
            'title' => (string) ($notice['title'] ?? ''),
            'message' => (string) ($notice['message'] ?? ''),
            'stock_location' => $notice !== null ? (string) $notice['stock_location'] : '',
        ];
        $picked = $notice !== null ? array_map('strval', $store->recipients((int) $notice['notice_id'])) : [];
        if ($posted !== null) {
            foreach (['category', 'title', 'message', 'stock_location'] as $field) {
                if (is_string($posted[$field] ?? null)) {
                    $values[$field] = $posted[$field];
                }
            }
            $values['category'] = strtoupper($values['category']);
            $picked = array_values(array_filter(is_array($posted['employee'] ?? null) ? $posted['employee'] : [], 'is_string'));
        }

        return $this->render('form', [
            'readonly' => !$this->system(),
            'notice_id' => $notice !== null ? (int) $notice['notice_id'] : null,
            // the categories offered: EMPLOYEE only for a notice already sent as one (#107)
            'categories' => Notice_store::offered($notice !== null ? (string) $notice['category'] : null),
            'author' => trim($author['first_name'] . ' ' . $author['last_name']),
            'values' => $values,
            'picked' => $picked,
            'employees' => $store->employees(),
            'locations' => $store->allowed_locations($this->person_id),
            'errors' => $errors,
        ]);
    }

    // ------------------------------------------------------------------ plumbing

    /** Every request: the wording, the "notices" grant, POST for a write */
    private function open(bool $write = false): void
    {
        // rpos_chat: the form's way to the chat (#107)
        foreach (['notices', 'bootstrap_tables', 'datepicker', 'error', 'rpos_table', 'rpos_home', 'rpos_chat', 'common'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, 'notices')) {
            $this->refuse(\Radiance\Refusal::no_permission(\Radiance\Lang::line('module_notices'), $this->db(), $this->person_id));
        }
    }

    /** Whether the person signed in writes the shop's notices: the system user alone (core/Support::SYSTEM_ONLY) */
    private function system(): bool
    {
        return \Radiance\Support::edits_modules($this->db(), $this->person_id);
    }

    /** A notice written, changed or deleted: the system user's alone (403 otherwise) */
    private function system_only(): void
    {
        if (!$this->system()) {
            $this->refuse(\Radiance\Lang::line('common_system_only'));
        }
    }

    /** 403 with a reason: a toast for HTMX, the no-access page otherwise */
    private function refuse(string $message): never
    {
        http_response_code(403);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            header('HX-Reswap: none');
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit;
    }

    /** After a delete: the toast, and the list again with the filters the button sent (it is inside the list's form) */
    private function deleted(bool $success, string $message): void
    {
        $this->trigger(['rpos-toast' => ['type' => $success ? 'success' : 'danger', 'message' => $message]]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    /** The id in notices/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    private function store(): Notice_store
    {
        return new Notice_store($this->db());
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON (a header is read as Latin-1) */
    private function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    private function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}

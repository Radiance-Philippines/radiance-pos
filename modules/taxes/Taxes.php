<?php
require_once __DIR__ . '/../config/lib/NumberLocale.php';
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/Tax_rules.php';
require_once __DIR__ . '/Tax_store.php';

/**
 * Taxes (RadOSPOS controllers/Taxes.php, models/Tax*.php, views/taxes/* and partial/tax_*.php): one page with the
 * Tax Codes, Tax Jurisdictions and Tax Categories tabs (repeating rows with + / −, saved per tab) and the Tax Rates
 * list with its form. Everything needs the "taxes" grant (Employee::has_module_grant); every write is a POST
 * (modules/guard checks its CSRF token) and one transaction.
 *
 *   GET  taxes                          the page (the tab in the address's #fragment is opened)
 *   GET  taxes/search, taxes/export     the tax rates list's rows (HTMX), its CSV
 *   GET  taxes/view/{id}                the tax rate form (no id: a new rate), into the slide-over dialog
 *   POST taxes/save/{id}                save it
 *   POST taxes/delete                   delete the ticked rates (ids[])
 *   POST taxes/save_tax_codes, taxes/save_tax_jurisdictions, taxes/save_tax_categories   one tab's rows
 *
 * The old separate screens (controllers Tax_codes, Tax_categories, Tax_jurisdictions, and Taxes::view_tax_codes /
 * view_tax_categories / view_tax_jurisdictions) are not ported: no module or menu reached them and their views no
 * longer exist in RadOSPOS.
 */
class Taxes extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    /** The tabs, in OSPOS's order: pane id => [name, title] */
    public const TABS = [
        'tax_codes_tab' => ['taxes_tax_codes', 'taxes_tax_codes_configuration'],
        'tax_jurisdictions_tab' => ['taxes_tax_jurisdictions', 'taxes_tax_jurisdictions_configuration'],
        'tax_categories_tab' => ['taxes_tax_categories', 'taxes_tax_categories_configuration'],
        'tax_rates_tab' => ['taxes_tax_rates', 'taxes_tax_rate_configuration'],
    ];

    public function index(): void
    {
        $this->open();
        $store = $this->store();
        $list = $this->list($_GET);
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_taxes'),
            'view_module' => 'taxes',
            'view_file' => 'manage',
            'codes_html' => $this->render('tax_code_rows', ['rows' => $this->stored_codes($store), 'errors' => [], 'oob' => false]),
            'jurisdictions_html' => $this->render('tax_jurisdiction_rows', ['rows' => $this->stored_jurisdictions($store), 'errors' => [], 'oob' => false, 'tax_types' => $this->tax_types()]),
            'categories_html' => $this->render('tax_category_rows', ['rows' => $this->stored_categories($store), 'errors' => [], 'oob' => false]),
            'table_html' => $list->render($this->render('toolbar', []), $list->fetch($this->db(), $_GET)),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    public function export(): void
    {
        $this->open();
        $this->list($_GET)->csv($this->db(), $_GET);
    }

    /**
     * taxes/view/{id}: the tax rate form (Taxes::view). Trongate's view() helper has this name; called with a view
     * name it still does what Trongate's does.
     */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $rate = $id !== null ? $this->store()->rate($id) : null;
        echo $this->rate_form($rate !== null ? $id : null, $rate, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->rate($id) : null;
        if ($existing === null) {
            $id = null; // Tax::save: an id that is not there is a new rate
        }
        $parsed = Tax_rules::rate($_POST, [
            'codes' => $this->code_options($store),
            'categories' => $this->category_options($store),
            'jurisdictions' => $this->jurisdiction_options($store),
            'locale' => \Radiance\AppConfig::get('number_locale', 'en_US'),
            'grouping' => $this->grouping(),
        ]);
        if ($parsed['errors'] !== []) {
            echo $this->rate_form($id, $existing, $_POST, $parsed['errors']);

            return;
        }
        try {
            $saved = $store->save_rate($id, $parsed['rate']);
        } catch (Throwable $e) {
            error_log('radiance-pos taxes/save: ' . $e->getMessage());
            $saved = false;
        }
        if ($saved === null || $saved === false) {
            $error = $saved === null ? ['key' => 'rpos_catalogue_tax_rate_duplicate', 'args' => []] : ['key' => 'taxes_tax_rate_error_adding_updating', 'args' => []];
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('taxes_tax_rate_error_adding_updating')]]);
            echo $this->rate_form($id, $existing, $_POST, ['_' => $error]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($id === null ? 'taxes_tax_rate_successfully_added' : 'taxes_tax_rate_successful_updated')],
            'rpos-table-refresh' => ['table' => 'tax_rates', 'highlight' => (string) $saved],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_catalogue_select_to_delete')]]);
            header('HX-Reswap: none');

            return;
        }
        try {
            $this->store()->delete_rates($ids);
            $toast = ['type' => 'success', 'message' => \Radiance\Lang::line('taxes_tax_code_successful_deleted')];
        } catch (Throwable $e) {
            error_log('radiance-pos taxes/delete: ' . $e->getMessage());
            $toast = ['type' => 'danger', 'message' => \Radiance\Lang::line('taxes_tax_code_cannot_be_deleted')];
        }
        $this->trigger(['rpos-toast' => $toast]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    public function save_tax_codes(): void
    {
        $this->open(true);
        $store = $this->store();
        $this->save_tab('tax_codes', Tax_rules::code_rows($_POST), [$store, 'save_codes'], fn (): array => $this->stored_codes($store), 'rpos_catalogue_tax_code_in_use', 'taxes_tax_codes_saved_', 'tax_code_rows', []);
    }

    public function save_tax_categories(): void
    {
        $this->open(true);
        $store = $this->store();
        $this->save_tab('tax_categories', Tax_rules::category_rows($_POST), [$store, 'save_categories'], fn (): array => $this->stored_categories($store), 'rpos_catalogue_tax_category_in_use', 'taxes_tax_categories_saved_', 'tax_category_rows', []);
    }

    public function save_tax_jurisdictions(): void
    {
        $this->open(true);
        $store = $this->store();
        $this->save_tab('tax_jurisdictions', Tax_rules::jurisdiction_rows($_POST, $store->tax_groups()), [$store, 'save_jurisdictions'], fn (): array => $this->stored_jurisdictions($store), 'rpos_catalogue_tax_jurisdiction_in_use', 'taxes_tax_jurisdictions_saved_', 'tax_jurisdiction_rows', ['tax_types' => $this->tax_types()]);
    }

    // ------------------------------------------------------------------ the tabs

    /**
     * One tab's save and its answer: a toast ("… changes saved" / "not saved", or "Please correct identified errors"
     * when a field is wrong, as OSPOS's invalidHandler), the tab's error list and its rows again (out of band): the
     * stored rows after a save; when it was refused, the posted rows with what to fix marked, plus the rows that are
     * in use and so were not removed (put back, so saving again keeps them)
     * @param array{rows: list<array<string, mixed>>, errors: list<array{row: int, field: string, key: string, args: list<string>}>} $parsed
     */
    private function save_tab(string $tab, array $parsed, callable $save, callable $stored, string $in_use_key, string $message_key, string $rows_view, array $extra): void
    {
        $errors = $parsed['errors'];
        $rows = $parsed['rows'];
        $saved = false;
        $failed = false;
        if ($errors === []) {
            try {
                $in_use = $save($rows);
                $saved = $in_use === [];
                if (!$saved) {
                    foreach ($stored() as $row) {
                        if ($row['id'] !== null && isset($in_use[$row['id']])) {
                            $errors[] = ['row' => count($rows), 'field' => '', 'key' => $in_use_key, 'args' => ['text:' . $in_use[$row['id']]]];
                            $rows[] = $row;
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('radiance-pos taxes/save_' . $tab . ': ' . $e->getMessage());
                $failed = true;
            }
        }
        if ($saved) {
            $message = \Radiance\Lang::line($message_key . 'successfully');
        } else {
            $message = $parsed['errors'] !== [] ? \Radiance\Lang::line('common_correct_errors') : \Radiance\Lang::line($message_key . 'unsuccessfully');
        }
        $this->trigger(['rpos-toast' => ['type' => $saved ? 'success' : 'danger', 'message' => $message]]);
        header('Content-Type: text/html; charset=utf-8');
        echo $this->render('errors', ['id' => $tab . '_error_message_box', 'errors' => $errors, 'oob' => true]),
            $this->render($rows_view, ['rows' => $saved || $failed ? $stored() : $rows, 'errors' => $saved || $failed ? [] : $errors, 'oob' => true] + $extra);
    }

    private function stored_codes(Tax_store $store): array
    {
        $rows = array_map(static fn (array $r): array => [
            'id' => (int) $r['tax_code_id'], 'tax_code' => (string) $r['tax_code'], 'tax_code_name' => (string) $r['tax_code_name'],
            'city' => (string) $r['city'], 'state' => (string) $r['state'],
        ], $store->codes());

        // Tax_code::get_empty_row(): with none, one empty row so + is there
        return $rows !== [] ? $rows : [['id' => null, 'tax_code' => '', 'tax_code_name' => '', 'city' => '', 'state' => '']];
    }

    private function stored_categories(Tax_store $store): array
    {
        $rows = array_map(static fn (array $r): array => [
            'id' => (int) $r['tax_category_id'], 'tax_category' => (string) $r['tax_category'], 'sequence_text' => (string) $r['tax_group_sequence'],
        ], $store->categories());

        return $rows !== [] ? $rows : [['id' => null, 'tax_category' => '', 'sequence_text' => '']];
    }

    private function stored_jurisdictions(Tax_store $store): array
    {
        $rows = array_map(static fn (array $r): array => [
            'id' => (int) $r['jurisdiction_id'], 'jurisdiction_name' => (string) $r['jurisdiction_name'], 'tax_group' => (string) $r['tax_group'],
            'type_text' => (string) $r['tax_type'], 'reporting_authority' => (string) $r['reporting_authority'],
            'sequence_text' => (string) $r['tax_group_sequence'], 'cascade_text' => (string) $r['cascade_sequence'],
        ], $store->jurisdictions());

        // Tax_jurisdiction::get_empty_row(): tax type 1 (excluded)
        return $rows !== [] ? $rows : [['id' => null, 'jurisdiction_name' => '', 'tax_group' => '', 'type_text' => (string) Tax_rules::TAX_TYPE_EXCLUDED, 'reporting_authority' => '', 'sequence_text' => '', 'cascade_text' => '']];
    }

    /** Tax_lib::get_tax_types(): 1 => Tax excluded, 0 => Tax included */
    private function tax_types(): array
    {
        return [
            (string) Tax_rules::TAX_TYPE_EXCLUDED => \Radiance\Lang::line('taxes_tax_excluded'),
            (string) Tax_rules::TAX_TYPE_INCLUDED => \Radiance\Lang::line('taxes_tax_included'),
        ];
    }

    // ------------------------------------------------------------------ tax rates

    /** The tax rates list (Tax::search, tax_helper get_tax_rates_manage_table_headers / get_tax_rates_data_row) */
    private function list(array $get): Table_list
    {
        // OSPOS searched rate_tax_code, a column that does not exist (the search failed); and sorted "Rounding Code" by
        // a column it had not selected (failed too): the code and its name are searched, the rounding code sorts
        $query = $this->table->query([
            'select' => 'r.tax_rate_id, c.tax_code, c.tax_code_name, j.jurisdiction_name, cat.tax_category, r.tax_rate, r.tax_rounding_code',
            'from' => '{tax_rates} r
                LEFT JOIN {tax_codes} c ON c.tax_code_id = r.rate_tax_code_id
                LEFT JOIN {tax_categories} cat ON cat.tax_category_id = r.rate_tax_category_id
                LEFT JOIN {tax_jurisdictions} j ON j.jurisdiction_id = r.rate_jurisdiction_id',
            'sortable' => [
                'tax_rate_id' => 'r.tax_rate_id',
                'tax_code' => 'c.tax_code',
                'tax_code_name' => 'c.tax_code_name',
                'jurisdiction_name' => 'j.jurisdiction_name',
                'tax_category' => 'cat.tax_category',
                'tax_rate' => 'r.tax_rate',
                'rounding_code_name' => 'r.tax_rounding_code',
            ],
            'search' => ['c.tax_code', 'c.tax_code_name'],
            'default_sort' => ['tax_rate_id', 'asc'], // OSPOS sent no sort: the rows in id order
            'tiebreak' => 'r.tax_rate_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);

        return $this->table->define([
            'id' => 'tax_rates',
            'url' => rpos_url('taxes/search'),
            'export_url' => rpos_url('taxes/export'),
            'export_name' => 'taxes',
            'query' => $query,
            'key' => 'tax_rate_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '10'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('taxes_no_taxes_to_display'),
            'columns' => [
                'tax_code' => ['title' => $L('taxes_tax_code')],
                // RadOSPOS's phone card takes the name column as its headline (table_cards.js)
                'tax_code_name' => ['title' => $L('taxes_tax_code_name'), 'card' => 'headline'],
                'jurisdiction_name' => ['title' => $L('taxes_jurisdiction_name')],
                'tax_category' => ['title' => $L('taxes_tax_category')],
                'tax_rate' => [
                    'title' => $L('taxes_tax_rate'),
                    'value' => static fn (array $r): string => rpos_e(Tax_rules::rate_text((int) $r['tax_rate'])),
                ],
                'rounding_code_name' => [
                    'title' => $L('taxes_rounding_code'),
                    'value' => static fn (array $r): string => rpos_e(Tax_rules::rounding_name((int) $r['tax_rounding_code'])),
                ],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('taxes/view/' . (int) $r['tax_rate_id']), $L('taxes_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            'card_line' => static fn (array $r): string => rpos_e(implode(' · ', array_filter([(string) ($r['tax_code'] ?? ''), (string) ($r['tax_category'] ?? ''), (string) ($r['jurisdiction_name'] ?? ''), Tax_rules::rate_text((int) $r['tax_rate']) . '%'], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    /**
     * The tax rate form (views/taxes/tax_rates_form.php): $rate the stored row (null = new: the shop's default code,
     * category and jurisdiction, Half Up, 0.0000), $posted what was sent back when there is something to fix
     */
    private function rate_form(?int $id, ?array $rate, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $values = $rate === null ? [
            'rate_tax_code_id' => \Radiance\AppConfig::get('default_tax_code'),
            'rate_tax_category_id' => \Radiance\AppConfig::get('default_tax_category'),
            'rate_jurisdiction_id' => \Radiance\AppConfig::get('default_tax_jurisdiction'),
            'tax_rate' => '0.0000',
            'tax_rounding_code' => (string) Tax_rules::HALF_UP,
        ] : [
            'rate_tax_code_id' => (string) $rate['rate_tax_code_id'],
            'rate_tax_category_id' => (string) $rate['rate_tax_category_id'],
            'rate_jurisdiction_id' => (string) $rate['rate_jurisdiction_id'],
            'tax_rate' => Tax_rules::rate_text((int) $rate['tax_rate']),
            'tax_rounding_code' => (string) $rate['tax_rounding_code'],
        ];
        if ($posted !== null) {
            foreach (array_keys($values) as $field) {
                if (is_string($posted[$field] ?? null)) {
                    $values[$field] = $posted[$field];
                }
            }
        }
        $rounding = [];
        foreach (Tax_rules::ROUNDING as $code => $key) {
            $rounding[(string) $code] = \Radiance\Lang::line($key);
        }

        return $this->render('tax_rate_form', [
            'id' => $id,
            'values' => $values,
            'errors' => $errors,
            // Tax_lib::get_tax_code_options() etc.: an empty first choice, then the ones not removed
            'code_options' => ['' => ''] + $this->code_options($store),
            'category_options' => ['0' => ''] + $this->category_options($store),
            'jurisdiction_options' => ['0' => ''] + $this->jurisdiction_options($store),
            'rounding_options' => $rounding,
        ]);
    }

    /** @return array<int, string> */
    private function code_options(Tax_store $store): array
    {
        return array_column($store->codes(), 'tax_code_name', 'tax_code_id');
    }

    /** @return array<int, string> */
    private function category_options(Tax_store $store): array
    {
        return array_column($store->categories(), 'tax_category', 'tax_category_id');
    }

    /** @return array<int, string> */
    private function jurisdiction_options(Tax_store $store): array
    {
        return array_column($store->jurisdictions(), 'jurisdiction_name', 'jurisdiction_id');
    }

    private function grouping(): bool
    {
        $separator = \Radiance\AppConfig::get('thousands_separator', '1');

        return $separator !== '' && $separator !== '0';
    }

    // ------------------------------------------------------------------ plumbing

    /** Every request: the "taxes" grant (Secure_Controller with module_id taxes), and a POST for a write */
    private function open(bool $write = false): void
    {
        foreach (['taxes', 'enum', 'bootstrap_tables', 'error', 'rpos_table', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, 'taxes')) {
            http_response_code(403);
            $message = \Radiance\Lang::line('error_no_permission_module') . ' ' . \Radiance\Lang::line('module_taxes');
            if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
                $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
                header('HX-Reswap: none');
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;
            }
            exit;
        }
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    private function store(): Tax_store
    {
        return new Tax_store($this->db());
    }

    /** ids[] (the ticked rows) */
    private function posted_ids(array $source): array
    {
        $ids = is_array($source['ids'] ?? null) ? $source['ids'] : [];

        return array_values(array_unique(array_filter(array_map(static fn ($v): int => is_scalar($v) ? (int) $v : 0, $ids), static fn (int $id): bool => $id > 0)));
    }

    /** The id in taxes/<method>/{id} (Trongate keeps the query string on the last segment); -1 = none */
    private function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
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

<?php
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/Item_kit_rules.php';
require_once __DIR__ . '/Item_kit_store.php';

/**
 * Item Kits: the list, the kit form, deleting. Everything needs the "item_kits" grant (Employee::has_module_grant); every write is a
 * POST (modules/guard checks its CSRF token) and one transaction. The register (modules/sales) reads kits through
 * core/Pos as it always has; this screen only writes the rows it reads.
 *
 *   GET  item_kits                         the list (modules/table)
 *   GET  item_kits/search, item_kits/export   its rows (HTMX), its CSV
 *   GET  item_kits/view/{id}               the kit form (no id: a new kit), into the slide-over dialog
 *   POST item_kits/save/{id}               save it
 *   POST item_kits/delete                  delete the ticked kits (ids[])
 *   GET  item_kits/suggest_items?item=     "Add Item" suggestions
 *   GET  item_kits/suggest_kit_items?item_name=   "Kit Item" suggestions (items/suggest_kits)
 *
 * Not ported: Generate Barcodes (barcode sheets come later, as for items).
 */
class Item_kits extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_item_kits'),
            'view_module' => 'item_kits',
            'view_file' => 'manage',
            'table_html' => $list->render($this->render('toolbar', []), $list->fetch($this->db(), $_GET)),
            'dialog_html' => $this->table->dialog(),
            // the Kits v2 report: Radiance support's, who turns the shop's kits_v2 on (core/Support::SYSTEM_ONLY)
            'system' => \Radiance\Support::edits_modules($this->db(), $this->person_id),
        ]);
    }

    /**
     * GET item_kits/report: the shop's Kits v2 conversion report (#256 W2, lib/Kit_report): every kit today, what the
     * list and the register charge for one, what it costs once kits_v2 is on, and why. Read-only. Radiance support's
     * alone (the switch is Radiance's, after the owner sees this report: core/Support::SYSTEM_ONLY); anyone else 404
     */
    public function report(): void
    {
        $this->open();
        if (!\Radiance\Support::edits_modules($this->db(), $this->person_id)) {
            http_response_code(404);
            exit;
        }
        require_once __DIR__ . '/lib/Kit_report.php';
        \Radiance\Lang::load('rpos_kits');
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('rpos_kits_report_title'),
            'view_module' => 'item_kits',
            'view_file' => 'report',
            'menu_module' => 'item_kits',
            'report' => Kit_report::build($this->db(), $this->person_id, new DateTimeImmutable('now')),
            'display' => $this->display(),
        ]);
    }

    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    /**
     * item_kits/view/{id}: the kit form (Item_kits::view). Trongate's view() helper has this name; called with a view
     * name it still does what Trongate's does.
     */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $kit = $id !== null ? $this->store()->kit($id) : null;
        echo $this->form($kit, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== null ? $store->kit($id) : null;
        if ($existing === null) {
            $id = null; // Item_kit::save: an id that is not there is a new kit
        }
        $held = [];
        foreach ($id !== null ? $store->items($id) : [] as $row) {
            $held[(int) $row['item_id']] = true;
        }
        $parsed = Item_kit_rules::parse($_POST, [
            'existing' => $existing,
            'existing_items' => $held,
            'item' => fn (int $item_id): ?array => $store->item($item_id),
            'number_taken' => fn (string $number): bool => $store->number_taken($number, $id),
            'allow_duplicates' => \Radiance\AppConfig::enabled('allow_duplicate_barcodes'),
        ]);
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        try {
            $saved_id = $store->save($id, $parsed['kit'], $parsed['items']);
        } catch (Throwable $e) {
            error_log('radiance-pos item_kits/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('item_kits_error_adding_updating') . ' ' . $parsed['kit']['name']]]);
            echo $this->form($existing, $_POST, ['_' => ['key' => 'item_kits_error_adding_updating', 'args' => []]]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($id === null ? 'item_kits_successful_adding' : 'item_kits_successful_updating') . ' ' . $parsed['kit']['name']],
            'rpos-table-refresh' => ['table' => 'item_kits', 'highlight' => (string) $saved_id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('item_kits_none_selected')]]);
            header('HX-Reswap: none');

            return;
        }
        try {
            $this->store()->delete($ids);
            $toast = ['type' => 'success', 'message' => \Radiance\Lang::line('item_kits_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('item_kits_one_or_multiple')];
        } catch (Throwable $e) {
            error_log('radiance-pos item_kits/delete: ' . $e->getMessage());
            $toast = ['type' => 'danger', 'message' => \Radiance\Lang::line('item_kits_cannot_be_deleted')];
        }
        $this->trigger(['rpos-toast' => $toast]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    /** "Add Item": standard and amount-entry items (Items::suggest, unique) */
    public function suggest_items(): void
    {
        $this->open();
        $term = $this->query_text('item');
        $suggestions = [];
        if ($term !== '') {
            $multi_pack = \Radiance\AppConfig::get('multi_pack_enabled') === '1';
            $columns = [\Radiance\AppConfig::get('suggestions_first_column', 'name'), \Radiance\AppConfig::get('suggestions_second_column'), \Radiance\AppConfig::get('suggestions_third_column')];
            $suggestions = $this->store()->item_suggestions($term, $columns, $multi_pack, static fn (int $centavos): string => \Radiance\Money::format($centavos));
        }
        echo $this->render('suggestions', ['suggestions' => $suggestions, 'for' => 'item']);
    }

    /** "Kit Item": items of the kit type (Items::suggest_kits, unique) */
    public function suggest_kit_items(): void
    {
        $this->open();
        $term = $this->query_text('item_name');
        echo $this->render('suggestions', ['suggestions' => $term !== '' ? $this->store()->kit_item_suggestions($term) : [], 'for' => 'item_name']);
    }

    // ------------------------------------------------------------------ the list

    /** The list (the kits' search, headers and rows) */
    private function list(array $get): Table_list
    {
        $where = [];
        $params = [];
        $search = is_string($get['search'] ?? null) ? mb_substr($get['search'], 0, Table_query::SEARCH_MAX) : '';
        if ($search !== '') {
            // name, description or kit number; "KIT 12" also by the kit's id (Item_kit::search)
            $condition = "(name LIKE :kit_search ESCAPE '!' OR description LIKE :kit_search ESCAPE '!' OR item_kit_number LIKE :kit_search ESCAPE '!'";
            $params['kit_search'] = Table_query::like($search);
            if (stripos($search, 'KIT ') !== false) {
                $condition .= " OR CAST(item_kit_id AS TEXT) LIKE :kit_id_search ESCAPE '!'";
                $params['kit_id_search'] = Table_query::like(str_ireplace('KIT ', '', $search));
            }
            $where[] = $condition . ')';
        }
        $query = $this->table->query([
            'select' => 'item_kit_id, item_kit_number, name, description, item_id, kit_discount, kit_discount_type, price_option',
            'from' => '{item_kits}',
            'where' => $where,
            'params' => $params,
            'sortable' => ['item_kit_id' => 'item_kit_id', 'item_kit_number' => 'item_kit_number', 'name' => 'name', 'description' => 'description'],
            'default_sort' => ['item_kit_id', 'asc'], // no sort asked: the kits in id order
            'tiebreak' => 'item_kit_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $display = $this->display();
        $shop = new \Radiance\Pos\Shop($this->money_config());
        $money = static fn (string $field): array => [
            'value' => static fn (array $r): string => rpos_e($display->currency($r[$field])),
        ];

        return $this->table->define([
            'id' => 'item_kits',
            'url' => rpos_url('item_kits/search'),
            'export_name' => 'item_kits',
            'query' => $query,
            'key' => 'item_kit_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '10'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('item_kits_no_item_kits_to_display'),
            // none yet (#156): New item kit
            'next' => Table_list::next([[rpos_url('item_kits/view'), $L('item_kits_new'), $L('item_kits_new')]], $this->db(), $this->person_id, 'item_kits'),
            'prepare' => fn (array $rows): array => $this->store()->with_totals($rows, $shop->currency_decimals, $shop->scale),
            'columns' => [
                'item_kit_id' => ['title' => $L('item_kits_kit')],
                'item_kit_number' => ['title' => $L('item_kits_item_kit_number')],
                'name' => ['title' => $L('item_kits_name')],
                'description' => ['title' => $L('item_kits_description')],
                'total_cost_price' => ['title' => $L('items_cost_price')] + $money('total_cost_price'),
                'total_unit_price' => ['title' => $L('items_unit_price')] + $money('total_unit_price'),
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('item_kits/view/' . (int) $r['item_kit_id']), $L('item_kits_update'), '<span class="glyphicon glyphicon-edit"></span>', ['submit' => $L('common_submit')]),
                ],
            ],
            // a phone shows each kit as a card: its name, then one line
            'card_line' => static fn (array $r): string => rpos_e($display->currency($r['total_unit_price']) . ' · KIT ' . (int) $r['item_kit_id'] . (($r['item_kit_number'] ?? '') !== '' ? ' · ' . $r['item_kit_number'] : '')),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * The kit form (views/item_kits/form.php): $kit the stored kit (null = new: percent discount, Kit and Components,
     * print All, no Kit Item), $posted what was sent back when there is something to fix
     */
    private function form(?array $kit, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $quantity_decimals = (int) \Radiance\AppConfig::get('quantity_decimals', '0');
        $values = [
            'item_kit_number' => (string) ($kit['item_kit_number'] ?? ''),
            'name' => (string) ($kit['name'] ?? ''),
            'item_name' => $kit !== null && (int) $kit['item_id'] > 0 ? (string) ($kit['item_name'] ?? '') : '',
            'kit_item_id' => (string) (int) ($kit['item_id'] ?? 0),
            'kit_discount_type' => (string) (int) ($kit['kit_discount_type'] ?? Item_kit_rules::PERCENT),
            // a new kit's discount starts blank, as Item_kit::get_info(-1) left it
            'kit_discount' => $kit !== null ? \Radiance\Money::to_decimal((int) $kit['kit_discount'], 2) : '',
            'price_option' => (string) (int) ($kit['price_option'] ?? Item_kit_rules::PRICE_ALL),
            'print_option' => (string) (int) ($kit['print_option'] ?? Item_kit_rules::PRINT_ALL),
            'description' => (string) ($kit['description'] ?? ''),
        ];
        $items = [];
        foreach ($kit !== null ? $store->items((int) $kit['item_kit_id']) : [] as $row) {
            $items[] = [
                'item_id' => (int) $row['item_id'],
                'name' => (string) $row['name'],
                'kit_sequence' => (string) (int) $row['kit_sequence'],
                'quantity' => Item_kit_rules::input_amount((int) $row['quantity'], 3, $quantity_decimals),
            ];
        }
        if ($posted !== null) {
            // what was sent, as it was typed, so nothing has to be typed twice
            foreach (array_keys($values) as $field) {
                if (is_string($posted[$field] ?? null)) {
                    $values[$field] = $posted[$field];
                }
            }
            $items = [];
            $quantities = is_array($posted['item_kit_qty'] ?? null) ? $posted['item_kit_qty'] : [];
            $sequences = is_array($posted['item_kit_seq'] ?? null) ? $posted['item_kit_seq'] : [];
            foreach ($quantities as $item_id => $quantity) {
                $row = ctype_digit((string) $item_id) ? $store->item((int) $item_id) : null;
                if ($row === null) {
                    continue;
                }
                $items[] = [
                    'item_id' => (int) $item_id,
                    'name' => (string) $row['name'],
                    'kit_sequence' => is_string($sequences[$item_id] ?? null) ? $sequences[$item_id] : '',
                    'quantity' => is_string($quantity) ? $quantity : '',
                ];
            }
        }

        return $this->render('form', [
            'item_kit_id' => $kit !== null ? (int) $kit['item_kit_id'] : null,
            'values' => $values,
            'items' => $items,
            'errors' => $errors,
        ]);
    }

    // ------------------------------------------------------------------ plumbing

    /** The money settings the totals and their display read ({app_config}) */
    private function money_config(): array
    {
        $config = [];
        foreach (['currency_decimals', 'tax_decimals', 'cash_decimals', 'quantity_decimals', 'currency_symbol', 'thousands_separator', 'tax_included'] as $key) {
            $config[$key] = \Radiance\AppConfig::get($key, $key === 'currency_symbol' ? '₱' : ($key === 'thousands_separator' ? '1' : ''));
        }

        return $config;
    }

    private function display(): \Radiance\Pos\Display
    {
        return new \Radiance\Pos\Display(new \Radiance\Pos\Shop($this->money_config()));
    }

    /** Every request: the "item_kits" grant (module_id item_kits), and a POST for a write */
    private function open(bool $write = false): void
    {
        foreach (['item_kits', 'items', 'bootstrap_tables', 'error', 'rpos_table', 'rpos_catalogue', 'rpos_kits'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, 'item_kits')) {
            http_response_code(403);
            $message = \Radiance\Refusal::no_permission(\Radiance\Lang::line('module_item_kits'), $this->db(), $this->person_id);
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

    private function store(): Item_kit_store
    {
        return new Item_kit_store($this->db());
    }

    /** ids[] (the ticked rows) */
    private function posted_ids(array $source): array
    {
        $ids = is_array($source['ids'] ?? null) ? $source['ids'] : [];

        return array_values(array_unique(array_filter(array_map(static fn ($v): int => is_scalar($v) ? (int) $v : 0, $ids), static fn (int $id): bool => $id > 0)));
    }

    /** A typed search term from the query string, at most 255 characters */
    private function query_text(string $name): string
    {
        $value = $_GET[$name] ?? '';

        return is_string($value) ? mb_substr(trim($value), 0, Table_query::SEARCH_MAX) : '';
    }

    /** The id in item_kits/<method>/{id} (Trongate keeps the query string on the last segment); -1 = none */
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

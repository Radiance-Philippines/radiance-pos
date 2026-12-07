<?php
require_once dirname(__DIR__) . '/home/lib/Home_checklist.php';
require_once dirname(__DIR__) . '/table/Table_query.php';
require_once dirname(__DIR__) . '/table/Table_list.php';
require_once __DIR__ . '/Item_timeline.php';
require_once __DIR__ . '/Item_rules.php';
require_once __DIR__ . '/Items_list.php';
require_once __DIR__ . '/Item_store.php';
require_once __DIR__ . '/Item_import.php';
require_once __DIR__ . '/Item_coverage.php';
require_once __DIR__ . '/Vat_exempt_store.php';
require_once __DIR__ . '/Item_scan_photos.php';

/**
 * Items: the list, the item form, deleting, the
 * inventory adjust dialog and the stock card. Everything needs the "items" grant (Employee::has_module_grant), every
 * write is a POST (modules/guard checks its CSRF token), stock changes only at the person's own stock locations.
 *
 *   GET  items                     the list (modules/table)
 *   GET  items/search              the list's rows (HTMX)
 *   GET  items/export              the rows of the current filter as CSV
 *   GET  items/view/{id}           the item form (no id: a new item), into the slide-over dialog
 *   POST items/save/{id}           save it
 *   POST items/attributes/{id}     the form's attribute fields after "Add Attribute"
 *   POST items/delete              move the ticked items to Archived (ids[]; their stock to 0; never deleted for good)
 *   POST items/restore             bring the ticked archived items back to Active (ids[])
 *   GET  items/bulk_edit, POST items/bulk_update   the same change on every ticked item
 *   GET  items/inventory/{id}      the inventory adjust dialog ("Update Inventory")
 *   POST items/save_inventory/{id} add / subtract stock
 *   GET  items/count_details/{id}  the stock card ("Inventory Count Details")
 *   GET  items/pic/{file}, items/pic_thumb/{file}   an item's picture, and its list thumbnail
 *   GET  items/categories          the categories and which special discounts cover them (#99, Item_coverage)
 *   POST items/save_category       one category's mark for a code, or for every code (HTMX: its row again)
 *   VAT-exempt by law (#101, Vat_exempt_store): GET items/vat_exempt/{id} the question, GET items/vat_exempt_notice/{id}
 *   the notice again, POST items/vat_exempt_save/{id} the change, POST items/vat_exempt_dismiss/{id} "Not this one",
 *   POST items/vat_exempt_restore/{id} the suggestion back, GET items/vat_exempt_bulk + POST items/vat_exempt_bulk_save
 *   the ticked items (or all suggestions)
 *   Photos for the scan by photo (#337, step A #338, Item_scan_photos): GET items/scan_photos/{id} the item form's section,
 *   POST items/scan_photo_add/{id} one photo of one side (kind, photo), POST items/scan_photo_remove/{photo_id},
 *   GET items/scan_photo/{photo_id} the photo
 */
class Items extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;
    private ?Vat_exempt_store $vat = null;
    /** @var array<string, string>|null */
    private ?array $shop_settings = null;

    /** Session key of the stock location the list shows (Item_lib::get_item_location) */
    private const LOCATION_KEY = 'rpos_item_location';

    public function index(): void
    {
        $this->open();
        $_SESSION['rpos_allow_temp_items'] = 0; // Items::index: no temporary items from this screen
        $list = $this->list($_GET);
        $result = $list->fetch($this->db(), $_GET);
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_items'),
            'view_module' => 'items',
            'view_file' => 'manage',
            'table_html' => $list->render($this->toolbar($_GET), $result),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    /**
     * items/view/{id}: the item form (its address the shops know). Trongate's view() helper has this name; called with a view
     * name it still does what Trongate's does.
     */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $item_id = $this->segment_id();
        $item = $item_id !== null ? $this->store()->item($item_id) : null;
        echo $this->form($item, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $item_id = $this->segment_id();
        $store = $this->store();
        $existing = $item_id !== null ? $store->item($item_id) : null;
        if ($existing === null) {
            $item_id = null; // Item::save: an unknown id is a new item
        }
        $locations = $this->locations();
        $parsed = Item_rules::parse_item($_POST, $this->form_context($existing, $locations, $item_id));
        // attributes hidden (#155): none asked for, and the item keeps the ones it has (null: leave them)
        [$attributes, $attribute_errors] = \Radiance\ItemAttributes::shown() ? $this->posted_attributes($_POST) : [null, []];
        $errors = $parsed['errors'] + $attribute_errors;
        [$picture, $picture_error] = $errors === [] ? $this->accept_picture() : [null, null];
        if ($picture_error !== null) {
            $errors['item_image'] = $picture_error;
        }
        if ($errors !== []) {
            http_response_code(200); // the dialog shows the form again with what to fix
            echo $this->form($existing, $_POST, $errors);

            return;
        }
        $cover = Item_coverage::parse($_POST);
        try {
            $saved_id = $this->db()->transaction(function () use ($store, $item_id, $parsed, $locations, $attributes, $picture, $cover): int {
                $saved_id = $store->save($item_id, $parsed, $locations, $attributes, [
                    'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
                    // a new item's first stock rows (0 at every location): their reason, no longer the old manual-edit text (#199)
                    'comment' => Stock_reasons::comment(Stock_reasons::NEW_ITEM),
                    'picture' => $picture,
                    'remove_picture' => isset($_POST['remove_image']),
                ]);
                // which special discounts cover it (#99): its own marks, or its category's
                if ($cover !== null && $this->coverage()->ready()) {
                    $this->coverage()->save_items([$saved_id], $cover['marks'], date('Y-m-d H:i:s'));
                }

                return $saved_id;
            });
        } catch (\Radiance\PlanLimit $e) {
            if ($picture !== null) {
                @unlink($this->picture_dir() . '/' . $picture);
            }
            // the free plan's 300 items (core/Plan): nothing was written; the form stays with the plain words
            $this->trigger(['rpos-toast' => ['type' => 'warning', 'message' => $e->text()]]);
            echo $this->form($existing, $_POST, ['_' => 'rpos_plan_limit_items']);

            return;
        } catch (Throwable $e) {
            if ($picture !== null) {
                @unlink($this->picture_dir() . '/' . $picture);
            }
            error_log('radiance-pos items/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('items_error_adding_updating') . ' ' . $parsed['item']['name']]]);
            echo $this->form($existing, $_POST, ['_' => 'items_error_adding_updating']);

            return;
        }
        $message = \Radiance\Lang::line($item_id === null ? 'items_successful_adding' : 'items_successful_updating') . ' ' . $parsed['item']['name'];
        $events = [
            'rpos-toast' => ['type' => 'success', 'message' => $message],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => (string) $saved_id],
        ];
        // a new item's next steps (#159): its stock in (a stocked item, for whoever receives), its label
        if ($item_id === null) {
            $next = [];
            if ((string) ($parsed['item']['stock_type'] ?? '0') === '0' && \Radiance\Grants::has_module($this->db(), $this->person_id, 'receivings')) {
                $next[] = ['label' => \Radiance\Lang::line('rpos_items_next_receive'), 'href' => rpos_url('receivings')];
            }
            $next[] = ['label' => \Radiance\Lang::line('rpos_items_next_label'), 'barcodes' => rpos_url('barcodes/items'), 'ids' => [$saved_id]];
            $events['rpos-toast']['next'] = $next;
        }
        if (($_POST['rpos_action'] ?? '') === 'new') {
            // "New": saved, and the form stays open for the next item, keeping the fields it keeps (its whitelist)
            $this->trigger($events);
            echo $this->form(null, array_intersect_key($_POST, array_flip(['name', 'category', 'cost_price', 'unit_price', 'receiving_quantity', 'reorder_level', 'tax_names', 'tax_percents', 'attribute_links'])) + $this->posted_quantities(), []);

            return;
        }
        $events['rpos-dialog-close'] = true;
        $this->trigger($events);
        header('HX-Reswap: none');
    }

    public function attributes(): void
    {
        $this->open(true);
        if (!\Radiance\ItemAttributes::shown()) {
            http_response_code(404);

            return;
        }
        $item_id = $this->segment_id();
        [$posted] = $this->posted_attributes($_POST, false);
        $chosen = is_scalar($_POST['definition_name'] ?? null) ? (int) $_POST['definition_name'] : -1;
        echo $this->attributes_block($item_id, $posted, $chosen, []);
    }

    /** POST items/restore: the ticked archived items back to Active (the list's Restore; their stock stays 0 until received or counted) */
    public function restore(): void
    {
        $this->open(true);
        \Radiance\Lang::load('rpos_table');
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_table_none_ticked')]]);
            header('HX-Reswap: none');

            return;
        }
        try {
            $restored = $this->store()->restore($ids);
        } catch (\Radiance\PlanLimit $e) {
            $this->trigger(['rpos-toast' => ['type' => 'warning', 'message' => $e->text()]]);
            header('HX-Reswap: none');

            return;
        }
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_table_restored', (string) $restored)]]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_items_select_to_delete')]]);
            header('HX-Reswap: none');

            return;
        }
        try {
            $done = $this->store()->delete($ids, \Radiance\Lang::line('items_is_deleted'));
            \Radiance\Lang::load('rpos_table');
            $toast = ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_table_archived', (string) $done)];
        } catch (Throwable $e) {
            error_log('radiance-pos items/delete: ' . $e->getMessage());
            $toast = ['type' => 'danger', 'message' => \Radiance\Lang::line('items_cannot_be_deleted')];
        }
        $this->trigger(['rpos-toast' => $toast]);
        // the list again, with the filters the button sent (it is inside the list's form)
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    /** GET items/bulk_edit?ids[]=…: the bulk edit form for the ticked items (views/items/form_bulk.php) */
    public function bulk_edit(): void
    {
        $this->open();
        echo $this->bulk_form($this->posted_ids($_GET), [], []);
    }

    /** POST items/bulk_update: the typed fields on every ticked item (Items::bulk_update) */
    public function bulk_update(): void
    {
        $this->open(true);
        $ids = $this->posted_ids($_POST);
        if ($ids === []) {
            echo $this->bulk_form([], $_POST, ['_' => 'items_none_selected']);

            return;
        }
        $parsed = Item_rules::parse_bulk($_POST, [
            'supplier_ids' => array_map('intval', array_column($this->db()->select('SELECT person_id FROM {suppliers}'), 'person_id')),
            'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
        ]);
        if ($parsed['errors'] !== []) {
            echo $this->bulk_form($ids, $_POST, $parsed['errors']);

            return;
        }
        $cover = Item_coverage::parse($_POST);
        try {
            $this->store()->bulk_update($ids, $parsed['changes'], $parsed['taxes']);
            if ($cover !== null && $this->coverage()->ready()) {
                $this->coverage()->save_items($ids, $cover['marks'], date('Y-m-d H:i:s'));
            }
        } catch (Throwable $e) {
            error_log('radiance-pos items/bulk_update: ' . $e->getMessage());
            echo $this->bulk_form($ids, $_POST, ['_' => 'items_error_updating_multiple']);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('items_successful_bulk_edit')],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => implode(':', $ids)],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** GET items/csv_import: the import dialog (views/items/form_csv_import.php) */
    public function csv_import(): void
    {
        $this->open();
        echo $this->render('csv_import', ['message' => null]);
    }

    /** GET items/generate_csv_file: the template, with the person's locations and the shop's attributes */
    public function generate_csv_file(): void
    {
        $this->open();
        $attributes = \Radiance\ItemAttributes::shown() ? array_column($this->db()->select("SELECT definition_name FROM {attribute_definitions} WHERE deleted = 0 AND definition_type != 'GROUP' ORDER BY definition_name"), 'definition_name') : [];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="import_items.csv"');
        header('Cache-Control: no-store');
        echo Item_import::template(array_values($this->locations()), $attributes);
    }

    /** POST items/import_csv_file: every row checked first, then all written (or none) */
    public function import_csv_file(): void
    {
        $this->open(true);
        $file = $_FILES['file_path'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            echo $this->render('csv_import', ['message' => \Radiance\Lang::line('items_csv_import_failed')]);

            return;
        }
        set_time_limit(240);
        $rows = Item_import::read((string) $file['tmp_name']);
        if ($rows === null || $rows === [] || count($rows) > Item_import::MAX_ROWS) {
            echo $this->render('csv_import', ['message' => \Radiance\Lang::line('items_csv_import_nodata_wrongformat')]);

            return;
        }
        $store = $this->store();
        // attributes hidden (#155): a file's attribute_ columns are left alone, as any column the import does not read
        $definitions = [];
        foreach (\Radiance\ItemAttributes::shown() ? $this->db()->select("SELECT definition_id, definition_name, definition_type FROM {attribute_definitions} WHERE deleted = 0 AND definition_type != 'GROUP'") : [] as $definition) {
            $values = [];
            if ($definition['definition_type'] === 'DROPDOWN') {
                foreach ($this->db()->select('SELECT av.attribute_id, av.attribute_value FROM {attribute_links} al JOIN {attribute_values} av ON av.attribute_id = al.attribute_id WHERE al.item_id IS NULL AND al.definition_id = :d', ['d' => (int) $definition['definition_id']]) as $value) {
                    $values[(int) $value['attribute_id']] = (string) $value['attribute_value'];
                }
            }
            $definitions[(string) $definition['definition_name']] = ['id' => (int) $definition['definition_id'], 'type' => (string) $definition['definition_type'], 'values' => $values];
        }
        $checked = Item_import::check($rows, [
            // Item::exists: a deleted item is not there for an import
            'item_exists' => fn (int $id): bool => (int) ($store->item($id)['deleted'] ?? 1) === 0,
            'barcode_owner' => function (string $number): ?int {
                $id = $this->db()->value('SELECT item_id FROM {items} WHERE item_number = :n ORDER BY item_id LIMIT 1', ['n' => $number]);

                return $id === null ? null : (int) $id;
            },
            'allow_duplicates' => \Radiance\AppConfig::enabled('allow_duplicate_barcodes'),
            'supplier_ids' => array_map('intval', array_column($this->db()->select('SELECT person_id FROM {suppliers}'), 'person_id')),
            'locations' => $this->locations(),
            'definitions' => $definitions,
            'date_format' => \Radiance\AppConfig::get('dateformat', 'm/d/Y'),
        ]);
        if ($checked['failed'] !== []) {
            echo $this->render('csv_import', ['message' => Item_import::failure_message(\Radiance\Lang::line('items_csv_import_partially_failed'), $checked['failed'])]);

            return;
        }
        try {
            $store->import($checked['rows'], \Radiance\Lang::line('items_inventory_CSV_import_quantity'));
        } catch (\Radiance\PlanLimit $e) {
            echo $this->render('csv_import', ['message' => $e->text()]);

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos items/import_csv_file: ' . $e->getMessage());
            echo $this->render('csv_import', ['message' => \Radiance\Lang::line('items_csv_import_failed')]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('items_csv_import_success')],
            'rpos-table-refresh' => ['table' => 'items'],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    public function inventory(): void
    {
        $this->open();
        $item = $this->found_item();
        echo $this->render('inventory', $this->stock_data($item) + ['errors' => [], 'posted' => []]);
    }

    public function save_inventory(): void
    {
        $this->open(true);
        $item = $this->found_item();
        $locations = $this->locations();
        $location_id = is_scalar($_POST['stock_location'] ?? null) ? (int) $_POST['stock_location'] : 0;
        $change = is_string($_POST['newquantity'] ?? null) ? $_POST['newquantity'] : '';
        $errors = [];
        if (!isset($locations[$location_id])) {
            $errors['stock_location'] = 'rpos_items_location_not_allowed';
        }
        $amount = Item_rules::adjust(0, $change);
        if ($amount === null) {
            $errors['newquantity'] = trim($change) === '' ? 'items_quantity_required' : 'items_quantity_number';
        }
        // its reason (#199, Stock_reasons): picked from the list; the remarks optional, needed for Other
        $reason = is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '';
        $note = is_string($_POST['trans_comment'] ?? null) ? $_POST['trans_comment'] : '';
        $problem = Stock_reasons::problem($reason, $note, $amount['change'] ?? 0);
        if ($problem !== null) {
            $errors[in_array($problem, ['rpos_items_reason_note_required', 'rpos_items_reason_note_too_long'], true) ? 'trans_comment' : 'reason'] = $problem;
        }
        $result = $errors === [] ? $this->store()->adjust((int) $item['item_id'], $location_id, $change, $reason, $note) : null;
        if ($result === null) {
            echo $this->render('inventory', $this->stock_data($item, $location_id) + ['errors' => $errors ?: ['newquantity' => 'items_quantity_number'], 'posted' => $_POST]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('items_successful_updating') . ' ' . $item['name']],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => (string) $item['item_id']],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    public function count_details(): void
    {
        $this->open();
        $item = $this->found_item();
        $data = $this->stock_data($item, is_scalar($_GET['stock_location'] ?? null) ? (int) $_GET['stock_location'] : null);
        // the moves a page at a time (owner, 2026-10-25: "sge", #119), newest first as before, the shop's lines per page or
        // the size picked: a busy item's card no longer draws every move it ever had
        $params = ['id' => (int) $item['item_id'], 'loc' => $data['location_id']];
        $total = $this->store()->moves_count($params['id'], $params['loc']);
        $state = Table_query::clamp([
            'limit' => Table_query::limit($_GET['limit'] ?? null, (int) \Radiance\AppConfig::get('lines_per_page', '25')),
            'offset' => max(0, (int) (is_scalar($_GET['offset'] ?? null) ? $_GET['offset'] : 0)),
            'page' => 1,
        ], $total);
        $data['rows'] = $this->store()->moves($params['id'], $params['loc'], (int) $state['limit'], (int) $state['offset']);
        $url = rpos_url('items/count_details/' . (int) $item['item_id']);
        $data['pager'] = Table_list::pager($state, $total, static fn (int $offset, string $limit = ''): string => ' href="#" hx-get="'
            . rpos_e($url . '?' . http_build_query(['stock_location' => $params['loc'], 'offset' => $offset, 'limit' => $limit !== '' ? $limit : (string) $state['limit']]))
            . '" hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="#rpos-dialog"');
        // a timeline by day, the sale or receiving a move came from linked with its preview (#72), for who may open it
        $data['days'] = Item_timeline::days($data['rows']);
        $data['can'] = ['sale' => \Radiance\Grants::has_module($this->db(), $this->person_id, 'sales'),
            'receiving' => \Radiance\Grants::has_module($this->db(), $this->person_id, 'receivings') && !Guard::linked()];
        $data['previews'] = Item_timeline::previews($this->db(), $data['days'], $data['can']);
        echo $this->render('count_details', $data);
    }

    /**
     * items/categories: every category of the items with the special discounts that cover it (#99), each code a
     * toggle that saves at once, Cover all / Cover none per category, what the law covers for each code
     */
    public function categories(): void
    {
        $this->open();
        $coverage = $this->coverage();
        $rows = $coverage->ready() ? $coverage->categories() : [];
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('rpos_items_cover_title'),
            'view_module' => 'items',
            'view_file' => 'categories',
            'menu_module' => 'items',
            'rows_html' => implode('', array_map(fn (array $row): string => $this->render('categories_row', ['row' => $row]), $rows)),
            'count' => count($rows),
            'ready' => $coverage->ready(),
            // the Home checklist's line (#158) until a category is marked or the owner says these are right
            'reviewed' => \Radiance\AppConfig::get(Home_checklist::COVER_REVIEWED),
        ]);
    }

    /** POST items/cover_reviewed: the owner says the categories' special discounts are right as they are (#158) */
    public function cover_reviewed(): void
    {
        $this->open(true);
        $now = date('Y-m-d H:i:s');
        $this->db()->exec('INSERT INTO {app_config} ("key", "value") VALUES (:k, :v) ON CONFLICT ("key") DO UPDATE SET "value" = excluded."value"', ['k' => Home_checklist::COVER_REVIEWED, 'v' => $now]);
        \Radiance\Activity::log($this->db(), 'item.cover_reviewed', 'items', '', '');
        echo '<span class="rpos-cover-reviewed" role="status">' . rpos_t('rpos_items_cover_reviewed_done', date(\Radiance\AppConfig::get('dateformat', 'm/d/Y'))) . '</span>';
    }

    /**
     * POST items/save_category: category, and code + covered ('1' / '0'), or all ('1' cover every code, '0' none). Answers
     * the category's row again, with a toast; an unknown category or code changes nothing.
     */
    public function save_category(): void
    {
        $this->open(true);
        $coverage = $this->coverage();
        $category = is_string($_POST['category'] ?? null) ? \Radiance\Pos\Coverage::category($_POST['category']) : null;
        $row = $category !== null && $coverage->ready() ? $coverage->category($category) : null;
        $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
        $all = $_POST['all'] ?? null;
        $marks = match (true) {
            $all === '1' || $all === '0' => array_fill_keys(\Radiance\Pos\Coverage::CODES, $all === '1'),
            \Radiance\Pos\Coverage::code($code) && in_array($_POST['covered'] ?? null, ['0', '1'], true) => [$code => $_POST['covered'] === '1'],
            default => [],
        };
        if ($row === null || $marks === []) {
            http_response_code(422);
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_items_cover_not_saved')]]);
            header('HX-Reswap: none');

            return;
        }
        $coverage->save_category($row['category'], $marks, date('Y-m-d H:i:s'));
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_items_cover_saved', $row['category'] !== '' ? $row['category'] : \Radiance\Lang::line('rpos_items_cover_no_category'))]]);
        echo $this->render('categories_row', ['row' => $coverage->category($row['category'])]);
    }

    public function pic(): void
    {
        $this->open();
        $this->send_picture(false);
    }

    public function pic_thumb(): void
    {
        $this->open();
        $this->send_picture(true);
    }

    // ------------------------------------------------------------------ photos for the scan (#337, step A #338)

    /** GET items/scan_photos/{id}: the item form's "Photos for the scan" section again */
    public function scan_photos(): void
    {
        $this->open();
        echo $this->scan_section($this->found_item());
    }

    /**
     * POST items/scan_photo_add/{id}: one photo of one side (kind, photo; the form shrinks it first). The section again,
     * with what went wrong in it (nothing kept), or with the photo and a toast
     */
    public function scan_photo_add(): void
    {
        $this->open(true);
        $item = $this->found_item();
        if (!Item_scan_photos::ready($this->db())) {
            http_response_code(409);
            exit;
        }
        $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
        $file = $_FILES['photo'] ?? null;
        $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $tmp = is_array($file) ? (string) ($file['tmp_name'] ?? '') : '';
        if ($error === UPLOAD_ERR_NO_FILE) {
            echo $this->scan_section($item, 'rpos_items_scan_no_photo');

            return;
        }
        if ($error === UPLOAD_ERR_OK && !is_uploaded_file($tmp)) {
            $error = UPLOAD_ERR_NO_TMP_DIR;
        }
        $kept = $this->scan_store()->add((int) $item['item_id'], $kind, $tmp, $error, date('Y-m-d H:i:s'));
        if (is_string($kept)) {
            echo $this->scan_section($item, $kept);

            return;
        }
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_items_scan_saved', \Radiance\Lang::line('rpos_items_scan_kind_' . $kept['kind']))]]);
        echo $this->scan_section($item);
    }

    /** POST items/scan_photo_remove/{photo_id}: remove it (kept, as the shop's rows are); the section again */
    public function scan_photo_remove(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $photo = $id !== null && Item_scan_photos::ready($this->db()) ? $this->scan_store()->photo($id) : null;
        $item = $photo !== null ? $this->store()->item((int) $photo['item_id']) : null;
        if ($photo === null || $item === null) {
            http_response_code(404);
            exit;
        }
        $this->scan_store()->remove((int) $photo['photo_id']);
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_items_scan_removed', \Radiance\Lang::line('rpos_items_scan_kind_' . $photo['kind']))]]);
        echo $this->scan_section($item);
    }

    /** GET items/scan_photo/{photo_id}: the photo (a new photo is a new id, so the browser keeps it) */
    public function scan_photo(): void
    {
        $this->open();
        $id = $this->segment_id();
        $photo = $id !== null && Item_scan_photos::ready($this->db()) ? $this->scan_store()->photo($id) : null;
        $path = $photo !== null ? $this->scan_store()->path($photo) : null;
        if ($path === null) {
            http_response_code(404);

            return;
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=2592000, immutable');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    // ------------------------------------------------------------------ VAT-exempt by law (#101)

    /** GET items/vat_exempt/{id}: the one question after "Make it VAT-exempt" (keep the price, or lower it) */
    public function vat_exempt(): void
    {
        $this->open_vat_exempt();
        echo $this->vat_exempt_section($this->found_item(), 'ask');
    }

    /** GET items/vat_exempt_notice/{id}: the notice again (the question's Cancel) */
    public function vat_exempt_notice(): void
    {
        $this->open_vat_exempt();
        echo $this->vat_exempt_section($this->found_item());
    }

    /**
     * POST items/vat_exempt_save/{id}: the change with the price chosen (Vat_exempt_store::apply); the item form comes
     * back read again, so its tax and price show what is stored now
     */
    public function vat_exempt_save(): void
    {
        $this->open_vat_exempt(true);
        $item = $this->found_item();
        $choice = is_string($_POST['vat_exempt_price'] ?? null) ? $_POST['vat_exempt_price'] : '';
        if (!in_array($choice, [Vat_exempt_store::KEEP, Vat_exempt_store::LOWER], true)) {
            header('HX-Retarget: #rpos_vat_exempt');
            echo $this->vat_exempt_section($item, 'ask', 'rpos_vat_exempt_choose');

            return;
        }
        try {
            $result = $this->vat()->apply([(int) $item['item_id']], $choice);
        } catch (Vat_exempt_refusal $e) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line($e->key, Vat_exempt_store::CATEGORY)]]);
            header('HX-Reswap: none');

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos items/vat_exempt_save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('items_error_adding_updating') . ' ' . $item['name']]]);
            header('HX-Reswap: none');

            return;
        }
        if ($result['done'] === []) {
            // no longer a suggestion (changed meanwhile): nothing was changed, the notice says what is true now
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_vat_exempt_not_suggestion')]]);
            header('HX-Retarget: #rpos_vat_exempt');
            echo $this->vat_exempt_section($this->store()->item((int) $item['item_id']) ?? $item) ?: '<section id="rpos_vat_exempt" hidden></section>';

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_vat_exempt_done', (string) $item['name'])],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => (string) $item['item_id']],
        ]);
        echo $this->form($this->store()->item((int) $item['item_id']), null, []);
    }

    /** POST items/vat_exempt_dismiss/{id}: "Not this one" (kept; the chip stops) */
    public function vat_exempt_dismiss(): void
    {
        $this->open_vat_exempt(true);
        $item = $this->found_item();
        $this->vat()->dismiss((int) $item['item_id']);
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_vat_exempt_dismissed_toast', (string) $item['name'])],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => (string) $item['item_id']],
        ]);
        echo $this->vat_exempt_section($item);
    }

    /** POST items/vat_exempt_restore/{id}: the suggestion back after "Not this one" */
    public function vat_exempt_restore(): void
    {
        $this->open_vat_exempt(true);
        $item = $this->found_item();
        $this->vat()->restore((int) $item['item_id']);
        $this->trigger(['rpos-table-refresh' => ['table' => 'items', 'highlight' => (string) $item['item_id']]]);
        echo $this->vat_exempt_section($item);
    }

    /** GET items/vat_exempt_bulk?ids[]=…: the ticked items that are suggestions, and the one question for them all */
    public function vat_exempt_bulk(): void
    {
        $this->open_vat_exempt();
        echo $this->vat_exempt_bulk_form($this->posted_ids($_GET), '', false, []);
    }

    /** POST items/vat_exempt_bulk_save: the change on the ticked suggestions (or every suggestion of the shop) */
    public function vat_exempt_bulk_save(): void
    {
        $this->open_vat_exempt(true);
        $ids = $this->posted_ids($_POST);
        $all = ($_POST['vat_exempt_all'] ?? '') === '1';
        $choice = is_string($_POST['vat_exempt_price'] ?? null) ? $_POST['vat_exempt_price'] : '';
        if (!in_array($choice, [Vat_exempt_store::KEEP, Vat_exempt_store::LOWER], true)) {
            echo $this->vat_exempt_bulk_form($ids, '', $all, ['rpos_vat_exempt_choose']);

            return;
        }
        $targets = $all ? array_keys($this->vat()->all()) : $ids;
        try {
            $result = $targets === [] ? ['done' => [], 'skipped' => []] : $this->vat()->apply($targets, $choice);
        } catch (Vat_exempt_refusal $e) {
            echo $this->vat_exempt_bulk_form($ids, $choice, $all, [$e->key]);

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos items/vat_exempt_bulk_save: ' . $e->getMessage());
            echo $this->vat_exempt_bulk_form($ids, $choice, $all, ['items_error_updating_multiple']);

            return;
        }
        if ($result['done'] === []) {
            echo $this->vat_exempt_bulk_form($ids, $choice, $all, ['rpos_vat_exempt_bulk_none']);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_vat_exempt_bulk_done', (string) count($result['done']))],
            'rpos-table-refresh' => ['table' => 'items', 'highlight' => implode(':', array_column($result['done'], 'item_id'))],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** open() for the VAT-exempt addresses, which exist only where the shop gets the suggestions (else 404) */
    private function open_vat_exempt(bool $write = false): void
    {
        $this->open($write);
        if (!Vat_exempt_store::enabled($this->shop_config())) {
            http_response_code(404);
            exit;
        }
    }

    /**
     * The item dialog's notice (views/vat_exempt_notice.php) for the stored $item: '' when the shop gets no suggestions
     * or the item is none of suggested / dismissed / made exempt; $mode 'ask' draws the question
     */
    private function vat_exempt_section(array $item, string $mode = '', string $error = ''): string
    {
        $vat = $this->vat();
        if (!Vat_exempt_store::enabled($this->shop_config())) {
            return '';
        }
        $id = (int) $item['item_id'];
        $state = $vat->states([$id])[$id] ?? null;
        $match = $vat->suggestion($item);
        if ($match !== null) {
            $mode = $mode === 'ask' ? 'ask' : 'suggest';
        } elseif (($match = $vat->dismissed_match($item)) !== null) {
            $mode = 'dismissed';
        } elseif ($state !== null && $state['state'] === Vat_exempt_store::EXEMPTED && !$vat->charged($item)) {
            $mode = 'exempted';
        } else {
            return '';
        }
        $who = '';
        if ($state !== null && (int) $state['person_id'] > 0) {
            $person = $this->db()->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => (int) $state['person_id']]);
            $who = $person !== null ? trim($person['first_name'] . ' ' . $person['last_name']) : '';
        }

        return $this->render('vat_exempt_notice', [
            'mode' => $mode,
            'item' => $item,
            'match' => $match,
            'prices' => $match !== null ? $vat->prices($item) : ['price' => (int) $item['unit_price'], 'inside' => 0, 'on_top' => 0, 'lower' => (int) $item['unit_price']],
            'state' => $state,
            'who' => $who !== '' ? $who : '-',
            'destination' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'category' => Vat_exempt_store::CATEGORY,
            'can_change' => !Guard::linked(),
            'error' => $error,
            'list' => Vat_exempt::list(),
        ]);
    }

    /** The bulk dialog (views/vat_exempt_bulk.php) for the ticked $ids */
    private function vat_exempt_bulk_form(array $ids, string $choice, bool $all, array $errors): string
    {
        $vat = $this->vat();
        $items = $ids === [] ? [] : $this->db()->select('SELECT item_id, name, description, tax_category_id, unit_price FROM {items} WHERE deleted = 0 AND item_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY name, item_id');
        $suggested = $vat->suggestions($items);
        $rows = [];
        foreach ($items as $item) {
            if (isset($suggested[(int) $item['item_id']])) {
                $rows[] = ['item' => $item, 'match' => $suggested[(int) $item['item_id']], 'prices' => $vat->prices($item)];
            }
        }

        return $this->render('vat_exempt_bulk', [
            'rows' => $rows,
            'ids' => $ids,
            'skipped' => count($ids) - count($rows),
            'all_count' => count($vat->all()),
            'choice' => $choice,
            'all' => $all,
            'errors' => $errors,
            'destination' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'category' => Vat_exempt_store::CATEGORY,
        ]);
    }

    /** The VAT-exempt suggestions of this shop (one per request) */
    private function vat(): Vat_exempt_store
    {
        return $this->vat ??= new Vat_exempt_store($this->db(), $this->shop_config(), $this->person_id);
    }

    /** Every setting of the shop, as the money engine reads them */
    private function shop_config(): array
    {
        return $this->shop_settings ??= (new \Radiance\Pos\SqliteStore($this->db()))->config();
    }

    // ------------------------------------------------------------------ the list

    /** The list for a request's filters (Items::search) */
    private function list(array $get): Table_list
    {
        $locations = $this->locations();
        $default = $this->current_location($locations);
        $filters = Items_list::filters($get, array_keys($locations), $default, date('Y-m-d'));
        if (isset($get['stock_location']) && $filters['location_id'] !== $default) {
            $_SESSION[self::LOCATION_KEY] = $filters['location_id']; // Item_lib::set_item_location
        }
        // "Suggested VAT-exempt" (#101): the shop's suggestions, worked out in PHP from the FDA's list
        $vat_exempt = Vat_exempt_store::enabled($this->shop_config());
        $vat_ids = $vat_exempt && $filters['vat_exempt'] ? array_keys($this->vat()->all()) : null;
        $query = $this->table->query(Items_list::spec($filters, $this->shown_definitions(), Items_list::strftime_format(\Radiance\AppConfig::get('dateformat', 'm/d/Y')), $vat_ids));
        $destination_tax = \Radiance\AppConfig::enabled('use_destination_based_tax');
        $multi_pack = \Radiance\AppConfig::get('multi_pack_enabled') === '1';
        \Radiance\Lang::load('rpos_chat');
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        $money = static fn (string $field): array => [
            'value' => static fn (array $r): string => rpos_e(\Radiance\Money::format((int) $r[$field])),
        ];
        $action = static fn (string $path, string $title, string $glyph, array $buttons, string $loading = ''): array => [
            'title' => '',
            'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url($path . '/' . (int) $r['item_id']), $title, '<span class="glyphicon ' . $glyph . '"></span>', $buttons, 'a', 'modal-dlg', $loading),
        ];
        $submit = ['submit' => $L('common_submit')];

        return $this->table->define([
            'id' => 'items',
            'url' => rpos_url('items/search'),
            'export_name' => 'items',
            'query' => $query,
            'key' => 'item_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '10'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('items_no_items_to_display'),
            // #156: narrowed by a filter or by Archived / All; none yet: New item, Import, the tutorial
            'filtered' => in_array(true, $filters['flags'], true) || !empty($filters['vat_exempt']) || ($filters['status'] ?? 'active') !== 'active',
            'next' => Table_list::next([[rpos_url('items/view'), $L('items_new'), $L('items_new')], [rpos_url('items/csv_import'), $L('common_import_csv'), $L('items_import_items_csv')]], $this->db(), $this->person_id, 'items'),
            'prepare' => function (array $rows) use ($destination_tax, $vat_exempt): array {
                $rows = $destination_tax ? $rows : $this->with_tax_percents($rows);
                if ($vat_exempt) {
                    // the chip "VAT-exempt by law?" on this page's suggestions (#101)
                    try {
                        $suggested = $this->vat()->suggestions($rows);
                    } catch (Throwable $e) {
                        error_log('radiance-pos items vat_exempt: ' . $e->getMessage()); // never the list's fault
                        $suggested = [];
                    }
                    foreach ($rows as &$row) {
                        $row['vat_suggest'] = isset($suggested[(int) $row['item_id']]);
                    }
                    unset($row);
                }

                return $rows;
            },
            'columns' => [
                'items.item_id' => ['title' => $L('common_id'), 'field' => 'item_id'],
                'item_number' => ['title' => $L('items_item_number')],
                'name' => [
                    'title' => $L('items_name'),
                    'value' => static fn (array $r): string => rpos_e($multi_pack ? $r['name'] . Item_rules::NAME_SEPARATOR . $r['pack_name'] : (string) $r['name'])
                        . (!empty($r['vat_suggest']) ? ' <span class="rpos-vatx-chip rpos-export-skip" title="' . rpos_t('rpos_vat_exempt_chip_title') . '">' . rpos_t('rpos_vat_exempt_chip') . '</span>' : ''),
                ],
                'category' => ['title' => $L('items_category')],
                'cost_price' => ['title' => $L('items_cost_price')] + $money('cost_price'),
                'unit_price' => ['title' => $L('items_unit_price')] + $money('unit_price'),
                'profit' => ['title' => $L('reports_profit')] + $money('profit'), // "Tubo" (C-024)
                'quantity' => [
                    'title' => $L('items_quantity'),
                    'value' => static fn (array $r): string => rpos_e(\Radiance\Money::format_quantity((int) $r['quantity'])),
                ],
                'tax_percents' => [
                    'title' => $L($destination_tax ? 'items_tax_category' : 'items_tax_percents'),
                    'value' => static fn (array $r): string => rpos_e($destination_tax ? (($r['tax_category'] ?? '') !== '' ? (string) $r['tax_category'] : '-') : (string) ($r['tax_percents'] ?? '-')),
                ],
                'item_pic' => [
                    'title' => $L('items_image'),
                    'value' => fn (array $r): string => $this->thumbnail((string) ($r['pic_filename'] ?? '')),
                ],
                // Share in chat (owner, 2026-10-24: "add share button to entities -> share in internal chat only.", #62), the
                // first of the row's buttons (2026-10-25: "move share in chat button at most left.", #70); none while the
                // admin has the chat off for the shop (#326, core/Features)
            ] + (\Radiance\Features::on('chat') ? ['share' => [
                    'title' => '',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('chat/share') . '?ref=item:' . (int) $r['item_id'], $L('rpos_chat_share'), '<span class="glyphicon glyphicon-share"></span>', ['submit' => $L('rpos_chat_share_send')]),
                ]] : []) + [
                'inventory' => $action('items/inventory', $L('items_count'), 'glyphicon-pushpin', $submit),
                'stock' => $action('items/count_details', $L('items_details_count'), 'glyphicon-list-alt', [], 'fields+rows'),
                'edit' => ['card' => 'open'] + $action('items/view', $L('items_update'), 'glyphicon-edit', $submit),
            ],
            // a phone shows each item as a card: its name, then one line
            'card_line' => static function (array $r) use ($L): string {
                $parts = [rpos_e(\Radiance\Money::format((int) $r['unit_price'])), rpos_e($L('items_quantity') . ': ' . \Radiance\Money::format_quantity((int) $r['quantity']))];
                $parts[] = ($r['item_number'] ?? '') !== '' && $r['item_number'] !== null ? rpos_e((string) $r['item_number']) : '#' . (int) $r['item_id'];

                return implode(' · ', $parts);
            },
        ]);
    }

    /** The list's #toolbar: Delete, the date range, the filters, the location */
    private function toolbar(array $get): string
    {
        $locations = $this->locations();
        $filters = Items_list::filters($get, array_keys($locations), $this->current_location($locations), date('Y-m-d'));
        $today = new DateTimeImmutable('today');

        return $this->render('toolbar', [
            'filters' => $filters,
            'vat_exempt' => Vat_exempt_store::enabled($this->shop_config()),
            'locations' => $locations,
            'date_format' => \Radiance\AppConfig::get('dateformat', 'm/d/Y'),
        ]);
    }

    /** Item_taxes for a page of rows: "12.00%, 5.00%" (get_item_data_row), "-" when none */
    private function with_tax_percents(array $rows): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['item_id'], $rows);
        $taxes = [];
        if ($ids !== []) {
            $decimals = (int) \Radiance\AppConfig::get('tax_decimals', '2');
            foreach ($this->db()->select('SELECT item_id, percent FROM {items_taxes} WHERE item_id IN (' . implode(',', $ids) . ') ORDER BY item_id, name, percent') as $tax) {
                if ((int) $tax['percent'] !== 0) {
                    $taxes[(int) $tax['item_id']][] = Item_rules::tax_percent((int) $tax['percent'], $decimals) . '%';
                }
            }
        }
        foreach ($rows as &$row) {
            $row['tax_percents'] = isset($taxes[(int) $row['item_id']]) ? implode(', ', $taxes[(int) $row['item_id']]) : '-';
        }

        return $rows;
    }

    /**
     * The stored picture's file name in the shop's folder: as saved, or for an old name without an extension
     * (formerly pic_id), the file that starts with it (not written back here)
     */
    private function picture_file(string $file): ?string
    {
        $file = basename($file);
        if ($file === '' || $file[0] === '.') {
            return null;
        }
        if (is_file($this->picture_dir() . '/' . $file)) {
            return $file;
        }
        if (pathinfo($file, PATHINFO_EXTENSION) === '') {
            foreach (glob($this->picture_dir() . '/' . str_replace(['*', '?', '['], '', $file) . '.*') ?: [] as $match) {
                if (preg_match('/\.(jpe?g|png|gif|webp)$/i', $match) && !str_contains(basename($match), '_thumb.')) {
                    return basename($match);
                }
            }
        }

        return null;
    }

    private function thumbnail(string $file): string
    {
        $file = $this->picture_file($file);
        if ($file === null) {
            return '';
        }
        $file = rawurlencode($file);

        return '<a class="rollover" href="' . rpos_e(rpos_url('items/pic/' . $file)) . '" target="_blank" rel="noopener"><img src="' . rpos_e(rpos_url('items/pic_thumb/' . $file)) . '" alt="" width="52" height="32" loading="lazy" decoding="async" style="object-fit:contain" data-rpos-skeleton="box"></a>';
    }

    // ------------------------------------------------------------------ the item form

    /**
     * The item form (views/items/form.php): $item is the stored item (null = new), $posted what was sent back when
     * there is something to fix
     */
    private function form(?array $item, ?array $posted, array $errors): string
    {
        $locations = $this->locations();
        $item_id = $item !== null ? (int) $item['item_id'] : null;
        $destination_tax = \Radiance\AppConfig::enabled('use_destination_based_tax');
        $quantity_decimals = (int) \Radiance\AppConfig::get('quantity_decimals', '0');
        $currency_decimals = (int) \Radiance\AppConfig::get('currency_decimals', '2');
        $grouping = \Radiance\AppConfig::get('thousands_separator', '1') !== '0' && \Radiance\AppConfig::get('thousands_separator', '1') !== '';
        $qty = static fn (int $v): string => Item_rules::input_amount($v, 3, $quantity_decimals, false);
        $money = static fn (int $v): string => Item_rules::input_amount($v, 2, $currency_decimals, $grouping);

        $current = $item_id !== null ? $this->store()->quantities($item_id) : [];
        $values = [
            'item_number' => (string) ($item['item_number'] ?? ''),
            'name' => (string) ($item['name'] ?? ''),
            'category' => (string) ($item['category'] ?? ''),
            'supplier_id' => (string) ($item['supplier_id'] ?? ''),
            'cost_price' => $money((int) ($item['cost_price'] ?? 0)),
            'unit_price' => $money((int) ($item['unit_price'] ?? 0)),
            'receiving_quantity' => $qty((int) ($item['receiving_quantity'] ?? 1000)),
            'reorder_level' => $qty((int) ($item['reorder_level'] ?? 1000)),
            'description' => (string) ($item['description'] ?? ''),
            'stock_type' => (string) ($item['stock_type'] ?? Item_rules::HAS_STOCK),
            'item_type' => (string) ($item['item_type'] ?? Item_rules::ITEM),
            'is_serialized' => !empty($item['is_serialized']),
            'tax_category_id' => (string) ($item !== null ? ($item['tax_category_id'] ?? '') : ($destination_tax ? \Radiance\AppConfig::get('default_tax_category') : '')),
            'hsn_code' => (string) ($item['hsn_code'] ?? ''),
            'qty_per_pack' => $qty((int) ($item['qty_per_pack'] ?? 1000)),
            'pack_name' => (string) ($item['pack_name'] ?? \Radiance\Lang::line('items_default_pack_name')),
            'low_sell_item_id' => $item !== null && (int) ($item['low_sell_item_id'] ?? 0) > 0 ? (string) $item['low_sell_item_id'] : '',
        ];
        foreach ($locations as $location_id => $name) {
            $values['quantity_' . $location_id] = $qty($current[$location_id] ?? 0);
        }
        $taxes = [];
        if (!$destination_tax) {
            $stored = $item_id !== null ? $this->db()->select('SELECT name, percent FROM {items_taxes} WHERE item_id = :id ORDER BY name, percent', ['id' => $item_id]) : [];
            $tax_decimals = (int) \Radiance\AppConfig::get('tax_decimals', '2');
            for ($i = 0; $i < 2; $i++) {
                $default_rate = \Radiance\AppConfig::get('default_tax_' . ($i + 1) . '_rate');
                $taxes[$i] = [
                    'name' => isset($stored[$i]) ? (string) $stored[$i]['name'] : ($item_id === null ? \Radiance\AppConfig::get('default_tax_' . ($i + 1) . '_name') : ''),
                    // to_tax_decimals: a zero or empty percent is shown empty, so saving does not store a 0% tax
                    'percent' => isset($stored[$i]) ? ((int) $stored[$i]['percent'] === 0 ? '' : Item_rules::input_amount((int) $stored[$i]['percent'], 3, $tax_decimals, false))
                        : ($item_id === null && $default_rate !== '' && (float) $default_rate != 0 ? $default_rate : ''),
                ];
            }
        }
        if ($posted !== null) {
            // what was sent, as it was typed, so nothing has to be typed twice
            foreach ($values as $field => $value) {
                if (is_bool($value)) {
                    $values[$field] = isset($posted[$field]);
                } elseif (is_string($posted[$field] ?? null)) {
                    $values[$field] = $posted[$field];
                }
            }
            if (!$destination_tax) {
                foreach ([0, 1] as $i) {
                    $taxes[$i]['name'] = is_string($posted['tax_names'][$i] ?? null) ? $posted['tax_names'][$i] : $taxes[$i]['name'];
                    $taxes[$i]['percent'] = is_string($posted['tax_percents'][$i] ?? null) ? $posted['tax_percents'][$i] : $taxes[$i]['percent'];
                }
            }
        }

        $allow_temp = (int) ($_SESSION['rpos_allow_temp_items'] ?? 0) === 1 || (int) ($item['item_type'] ?? -1) === Item_rules::ITEM_TEMP;
        [$attributes] = $posted !== null ? $this->posted_attributes($posted, false) : [$this->stored_attributes($item_id)];
        $picture = (string) ($item['pic_filename'] ?? '');

        return $this->render('form', [
            'item_id' => $item_id,
            'values' => $values,
            'taxes' => $taxes,
            'errors' => $errors,
            'locations' => $locations,
            'destination_tax' => $destination_tax,
            'tax_categories' => $destination_tax ? array_column($this->db()->select('SELECT tax_category_id, tax_category FROM {tax_categories} WHERE deleted = 0 ORDER BY tax_group_sequence, tax_category'), 'tax_category', 'tax_category_id') : [],
            'suppliers' => array_column($this->db()->select('SELECT s.person_id, s.company_name FROM {suppliers} s WHERE s.deleted = 0 ORDER BY s.company_name'), 'company_name', 'person_id'),
            'categories' => array_column($this->db()->select("SELECT DISTINCT category FROM {items} WHERE deleted = 0 AND category != '' ORDER BY category"), 'category'),
            'allow_temp' => $allow_temp,
            'derive_sale_quantity' => \Radiance\AppConfig::get('derive_sale_quantity') === '1',
            'include_hsn' => \Radiance\AppConfig::get('include_hsn') === '1',
            'multi_pack' => \Radiance\AppConfig::get('multi_pack_enabled') === '1',
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'picture_url' => ($found = $this->picture_file($picture)) !== null ? rpos_url('items/pic/' . rawurlencode($found)) : '',
            'picture_size' => $found !== null ? $this->picture_size($found) : null,
            'attributes_html' => \Radiance\ItemAttributes::shown() ? $this->attributes_block($item_id, $attributes, -1, $errors) : '',
            'coverage_html' => $this->coverage_block($item, $posted),
            'vat_exempt_html' => $item !== null ? $this->vat_exempt_section($item) : '',
            'scan_photos_html' => $this->scan_section($item),
        ]);
    }

    /**
     * The item form's special-discount block (#99, views/coverage.php): its own marks or its category's, as stored, or
     * as posted when the form comes back to be fixed; '' on a shop file without the coverage tables
     */
    private function coverage_block(?array $item, ?array $posted): string
    {
        $coverage = $this->coverage();
        if (!$coverage->ready()) {
            return '';
        }
        $category = is_string($posted['category'] ?? null) ? $posted['category'] : (string) ($item['category'] ?? '');
        $own = $item !== null ? $coverage->item_marks((int) $item['item_id']) : null;
        if ($posted !== null && ($chosen = Item_coverage::parse($posted)) !== null) {
            $own = $chosen['marks'];
        }

        return $this->render('coverage', ['category' => \Radiance\Pos\Coverage::category($category), 'category_marks' => $coverage->category_marks($category), 'own' => $own]);
    }

    /** The bulk edit form: the ticked ids go along hidden; every field starts blank ("do nothing") */
    private function bulk_form(array $ids, array $posted, array $errors): string
    {
        $text = static fn (string $key): string => is_string($posted[$key] ?? null) ? $posted[$key] : '';
        $taxes = [];
        foreach ([0, 1] as $i) {
            $taxes[$i] = [
                'name' => is_string($posted['tax_names'][$i] ?? null) ? $posted['tax_names'][$i] : ($posted === [] ? \Radiance\AppConfig::get('default_tax_' . ($i + 1) . '_name') : ''),
                'percent' => is_string($posted['tax_percents'][$i] ?? null) ? $posted['tax_percents'][$i] : ($posted === [] ? \Radiance\AppConfig::get('default_tax_' . ($i + 1) . '_rate') : ''),
            ];
        }

        return $this->render('bulk', [
            'ids' => $ids,
            'values' => ['name' => $text('name'), 'category' => $text('category'), 'supplier_id' => $text('supplier_id'), 'cost_price' => $text('cost_price'), 'unit_price' => $text('unit_price'), 'reorder_level' => $text('reorder_level'), 'description' => $text('description'), 'is_serialized' => $text('is_serialized')],
            'taxes' => $taxes,
            'errors' => $errors,
            'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'suppliers' => array_column($this->db()->select('SELECT person_id, company_name FROM {suppliers} WHERE deleted = 0 ORDER BY company_name'), 'company_name', 'person_id'),
            'categories' => array_column($this->db()->select("SELECT DISTINCT category FROM {items} WHERE deleted = 0 AND category != '' ORDER BY category"), 'category'),
            'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'coverage_html' => $this->coverage()->ready() ? $this->render('coverage_bulk', ['chosen' => Item_coverage::parse($posted)]) : '',
        ]);
    }

    /** ids[] (the ticked rows) as item ids, or item_ids "1:2:3" as the barcode links post them */
    private function posted_ids(array $source): array
    {
        $ids = is_array($source['ids'] ?? null) ? $source['ids'] : (is_string($source['item_ids'] ?? null) ? explode(':', $source['item_ids']) : []);

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /** The checks Item_rules::parse_item needs from the database and the shop's settings */
    private function form_context(?array $existing, array $locations, ?int $item_id): array
    {
        $store = $this->store();
        // never "Kit" any more (owner, 2026-11-08: "pag item item lang sya"); an old kit-type item keeps its type, as it is
        $types = [Item_rules::ITEM];
        if (\Radiance\AppConfig::get('derive_sale_quantity') === '1') {
            $types[] = Item_rules::ITEM_AMOUNT_ENTRY;
        }
        if ((int) ($_SESSION['rpos_allow_temp_items'] ?? 0) === 1 || ($existing !== null && (int) $existing['item_type'] === Item_rules::ITEM_TEMP)) {
            $types[] = Item_rules::ITEM_TEMP;
        }

        return [
            'existing' => $existing,
            'locations' => $locations,
            'current_quantities' => $item_id !== null ? $store->quantities($item_id) : [],
            'destination_tax' => \Radiance\AppConfig::enabled('use_destination_based_tax'),
            'tax_category_ids' => array_map('intval', array_column($this->db()->select('SELECT tax_category_id FROM {tax_categories} WHERE deleted = 0'), 'tax_category_id')),
            'supplier_ids' => array_map('intval', array_column($this->db()->select('SELECT person_id FROM {suppliers}'), 'person_id')),
            'item_types' => $types,
            'default_pack_name' => \Radiance\Lang::line('items_default_pack_name'),
            'multi_pack' => \Radiance\AppConfig::get('multi_pack_enabled') === '1',
            'include_hsn' => \Radiance\AppConfig::get('include_hsn') === '1',
            'barcode_taken' => static fn (string $number): bool => $store->barcode_taken($number, $item_id),
        ];
    }

    /** quantity_<location> fields as posted (the "New" button keeps them) */
    private function posted_quantities(): array
    {
        return array_filter($_POST, static fn ($v, $k): bool => is_string($k) && str_starts_with($k, 'quantity_') && is_string($v), ARRAY_FILTER_USE_BOTH);
    }

    /** currency_side(): the symbol after the amount for the shop's number locale */
    private function currency_after(): bool
    {
        if (!class_exists('NumberFormatter')) {
            return false;
        }
        $fmt = new NumberFormatter(\Radiance\AppConfig::get('number_locale', 'en_US') ?: 'en_US', NumberFormatter::CURRENCY);
        $fmt->setSymbol(NumberFormatter::CURRENCY_SYMBOL, '¤');

        return !preg_match('/^¤/', (string) $fmt->format(1.0));
    }

    // ------------------------------------------------------------------ attributes

    /**
     * The attribute fields (views/attributes/item.php): the item's own attributes, plus a definition chosen in
     * "Add Attribute" (a group adds its members)
     * @param array<int, array{type: string, value: string, attribute_id: int|null}> $values definition => value
     */
    private function attributes_block(?int $item_id, array $values, int $chosen, array $errors): string
    {
        $definitions = [];
        foreach ($this->db()->select('SELECT definition_id, definition_name, definition_type, definition_unit, definition_fk FROM {attribute_definitions} WHERE deleted = 0 ORDER BY definition_name') as $row) {
            $definitions[(int) $row['definition_id']] = $row;
        }
        if ($definitions === []) {
            return '';
        }
        if ($chosen > 0 && isset($definitions[$chosen])) {
            // Attribute::get_values_by_definitions: the definition, or the members of a group, never a group itself
            foreach ($definitions as $id => $definition) {
                if (($id === $chosen || (int) $definition['definition_fk'] === $chosen) && $definition['definition_type'] !== 'GROUP' && !isset($values[$id])) {
                    $values[$id] = ['type' => (string) $definition['definition_type'], 'value' => '', 'attribute_id' => null];
                }
            }
        }
        $fields = [];
        foreach ($values as $id => $value) {
            if (!isset($definitions[$id])) {
                continue;
            }
            $options = [];
            if ($definitions[$id]['definition_type'] === 'DROPDOWN') {
                // Attribute::get_definition_values: the choices are values linked to no item
                foreach ($this->db()->select('SELECT av.attribute_id, av.attribute_value FROM {attribute_links} al JOIN {attribute_values} av ON av.attribute_id = al.attribute_id WHERE al.item_id IS NULL AND al.definition_id = :d ORDER BY av.attribute_value', ['d' => $id]) as $option) {
                    $options[(int) $option['attribute_id']] = (string) $option['attribute_value'];
                }
            }
            $fields[$id] = $definitions[$id] + ['value' => $value, 'options' => $options];
        }
        $names = [];
        foreach ($definitions as $id => $definition) {
            if (!isset($fields[$id])) {
                $names[$id] = (string) $definition['definition_name'];
            }
        }

        return $this->render('attributes', ['item_id' => $item_id, 'fields' => $fields, 'names' => $names, 'errors' => $errors]);
    }

    /** @return array<int, array{type: string, value: string, attribute_id: int|null}> */
    private function stored_attributes(?int $item_id): array
    {
        if ($item_id === null) {
            return [];
        }
        $values = [];
        $rows = $this->db()->select(
            'SELECT al.definition_id, al.attribute_id, d.definition_type, av.attribute_value, av.attribute_date, av.attribute_decimal
             FROM {attribute_links} al JOIN {attribute_definitions} d ON d.definition_id = al.definition_id
             LEFT JOIN {attribute_values} av ON av.attribute_id = al.attribute_id
             WHERE al.item_id = :id AND al.sale_id IS NULL AND al.receiving_id IS NULL AND d.deleted = 0',
            ['id' => $item_id]
        );
        foreach ($rows as $row) {
            $type = (string) $row['definition_type'];
            $value = match ($type) {
                'DATE' => (string) ($row['attribute_date'] ?? ''),
                'DECIMAL' => $row['attribute_decimal'] === null ? '' : Item_rules::input_amount((int) $row['attribute_decimal'], 3, 0, false),
                'DROPDOWN' => (string) ($row['attribute_id'] ?? ''),
                default => (string) ($row['attribute_value'] ?? ''),
            };
            $values[(int) $row['definition_id']] = ['type' => $type, 'value' => $value, 'attribute_id' => $row['attribute_id'] !== null ? (int) $row['attribute_id'] : null];
        }

        return $values;
    }

    /**
     * attribute_links[definition] as posted, checked against the definitions (Items::save): text without _ or |, a
     * decimal exactly, a date as YYYY-MM-DD, a dropdown value that belongs to it, a checkbox 0/1
     * @return array{0: array<int, array{type: string, value: string|int, attribute_id: int|null}>, 1: array<string, string>}
     */
    private function posted_attributes(array $post, bool $strict = true): array
    {
        $posted = is_array($post['attribute_links'] ?? null) ? $post['attribute_links'] : [];
        if ($posted === []) {
            return [[], []];
        }
        $types = array_column($this->db()->select("SELECT definition_id, definition_type FROM {attribute_definitions} WHERE deleted = 0 AND definition_type != 'GROUP'"), 'definition_type', 'definition_id');
        $values = [];
        $errors = [];
        foreach ($posted as $definition_id => $value) {
            $definition_id = (int) $definition_id;
            if (!isset($types[$definition_id])) {
                continue;
            }
            $type = (string) $types[$definition_id];
            $value = is_array($value) ? (string) end($value) : (string) $value; // a checkbox posts its hidden 0 and then 1
            $entry = ['type' => $type, 'value' => $value, 'attribute_id' => null];
            if (!$strict) {
                $values[$definition_id] = $entry;
                continue;
            }
            if ($type === 'DROPDOWN') {
                $valid = ctype_digit($value) && (int) $this->db()->value('SELECT COUNT(*) FROM {attribute_links} WHERE item_id IS NULL AND definition_id = :d AND attribute_id = :a', ['d' => $definition_id, 'a' => (int) $value]) > 0;
                if (!$valid) {
                    continue; // nothing chosen
                }
                $entry['attribute_id'] = (int) $value;
            } elseif ($type === 'DECIMAL') {
                if (trim($value) === '') {
                    continue;
                }
                $decimal = Item_rules::amount($value, 3, true);
                if ($decimal === null || abs($decimal) > 9999999) {
                    $errors['attribute_' . $definition_id] = 'items_quantity_number';
                    continue;
                }
                $entry['value'] = $decimal;
            } elseif ($type === 'DATE') {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    continue;
                }
            } elseif ($type === 'CHECKBOX') {
                $entry['value'] = $value === '1' ? '1' : '0';
            } else {
                if (trim($value) === '') {
                    continue;
                }
                if (preg_match('/[_|]/', $value)) {
                    $errors['attribute_' . $definition_id] = 'attributes_attribute_value_invalid_chars';
                    continue;
                }
            }
            $values[$definition_id] = $entry;
        }

        return [$values, $errors];
    }

    /** Attribute definitions shown on items (get_definitions_by_flags(SHOW_IN_ITEMS)) */
    private function shown_definitions(): array
    {
        if (!\Radiance\ItemAttributes::shown()) {
            return [];
        }

        return array_map('intval', array_column($this->db()->select("SELECT definition_id FROM {attribute_definitions} WHERE (definition_flags & 1) != 0 AND deleted = 0 AND definition_type != 'GROUP' ORDER BY definition_id"), 'definition_id'));
    }

    // ------------------------------------------------------------------ stock

    /** What the inventory and stock card dialogs show: the item, the person's locations, the chosen one and its quantity */
    private function stock_data(array $item, ?int $location_id = null): array
    {
        $locations = $this->locations();
        if ($location_id === null || !isset($locations[$location_id])) {
            $location_id = (int) array_key_first($locations);
        }
        $quantities = $this->store()->quantities((int) $item['item_id']);

        return [
            'item' => $item,
            'locations' => $locations,
            'location_id' => $location_id,
            'quantities' => $quantities,
            'quantity_text' => array_map(static fn (int $q): string => \Radiance\Money::format_quantity($q), array_replace(array_fill_keys(array_keys($locations), 0), array_intersect_key($quantities, $locations))),
        ];
    }

    // ------------------------------------------------------------------ pictures

    /**
     * The stored picture's own width and height (null when it cannot be read): the form's picture box keeps that room,
     * with a placeholder, while the picture loads, so the fields under it do not move when it arrives
     * @return array{0: int, 1: int}|null
     */
    private function picture_size(string $file): ?array
    {
        $size = @getimagesize($this->picture_dir() . '/' . $file);

        return is_array($size) && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : null;
    }

    /** The shop's own picture folder, outside the website (tenants/<slug>/uploads/item_pics) */
    private function picture_dir(): string
    {
        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : APPPATH . 'storage') . '/uploads/item_pics';
    }

    /**
     * The uploaded item_image, checked as the shop's upload settings say (image_allowed_types, image_max_size KB,
     * image_max_width / _height) and moved into the shop's folder
     * @return array{0: string|null, 1: string|null} the stored file name, or the problem
     */
    private function accept_picture(): array
    {
        $file = $_FILES['item_image'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return [null, null];
        }
        if (\Radiance\Demo::on()) {
            return [null, \Radiance\Demo::line('rpos_demo_no_upload')]; // the demo shop takes no file (#169)
        }
        $max_kb = (int) \Radiance\AppConfig::get('image_max_size', '128');
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($max_kb > 0 && (int) $file['size'] > $max_kb * 1024)) {
            return [null, \Radiance\Lang::line('rpos_items_image_too_large', (string) $max_kb)];
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return [null, \Radiance\Lang::line('rpos_items_image_upload_failed')];
        }
        $allowed = array_filter(explode('|', strtolower(\Radiance\AppConfig::get('image_allowed_types', 'jpg|gif|png'))));
        $info = @getimagesize((string) $file['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
        $extension = is_array($info) ? ($types[$info[2]] ?? null) : null;
        if ($extension === null || !(in_array($extension, $allowed, true) || ($extension === 'jpg' && in_array('jpeg', $allowed, true)))) {
            return [null, \Radiance\Lang::line('rpos_items_image_type', implode(', ', $allowed))];
        }
        $max_w = (int) \Radiance\AppConfig::get('image_max_width', '640');
        $max_h = (int) \Radiance\AppConfig::get('image_max_height', '480');
        if (($max_w > 0 && $info[0] > $max_w) || ($max_h > 0 && $info[1] > $max_h)) {
            return [null, \Radiance\Lang::line('rpos_items_image_dimensions', (string) $max_w, (string) $max_h)];
        }
        $dir = $this->picture_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return [null, \Radiance\Lang::line('rpos_items_image_upload_failed')];
        }
        $name = Item_rules::picture_name((string) $file['name'], $extension, static fn (string $n): bool => file_exists($dir . '/' . $n));
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
            return [null, \Radiance\Lang::line('rpos_items_image_upload_failed')];
        }

        return [$name, null];
    }

    /** items/pic/{file} and items/pic_thumb/{file} (52 x 32, made once beside the picture) */
    private function send_picture(bool $thumb): void
    {
        $name = basename(rawurldecode(explode('?', (string) (SEGMENTS[3] ?? ''))[0]));
        $path = $this->picture_dir() . '/' . $name;
        if ($name === '' || $name[0] === '.' || !is_file($path) || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $name)) {
            http_response_code(404);

            return;
        }
        if ($thumb) {
            $thumb_path = $this->picture_dir() . '/' . pathinfo($name, PATHINFO_FILENAME) . '_thumb.' . pathinfo($name, PATHINFO_EXTENSION);
            if (!is_file($thumb_path)) {
                $this->make_thumb($path, $thumb_path);
            }
            if (is_file($thumb_path)) {
                $path = $thumb_path;
            }
        }
        $info = @getimagesize($path);
        header('Content-Type: ' . (is_array($info) ? $info['mime'] : 'application/octet-stream'));
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    private function make_thumb(string $source, string $target): void
    {
        if (!function_exists('imagecreatefromstring')) {
            return;
        }
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if ($image === false) {
            return;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(52 / max(1, $w), 32 / max(1, $h), 1);
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($tw, $th);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $tw, $th, $w, $h);
        match (strtolower(pathinfo($target, PATHINFO_EXTENSION))) {
            'png' => imagepng($out, $target),
            'gif' => imagegif($out, $target),
            'webp' => imagewebp($out, $target),
            default => imagejpeg($out, $target, 85),
        };
    }

    private function scan_store(): Item_scan_photos
    {
        return new Item_scan_photos($this->db(), Item_scan_photos::default_dir(), $this->person_id);
    }

    /**
     * The item form's "Photos for the scan" section (views/scan_photos.php) for a stored $item; $error: a language key of
     * what went wrong with the last photo. '' for a new item (null: its form, also the Register's and Receiving's "New
     * item", stays as it was; the photos are taken once it is saved and opened from Items) and on a shop file without
     * migration 0051.
     */
    private function scan_section(?array $item, string $error = ''): string
    {
        if ($item === null || !Item_scan_photos::ready($this->db())) {
            return '';
        }
        $demo = \Radiance\Demo::on();
        $message = $error === '' ? '' : ($error === 'rpos_demo_no_upload' ? \Radiance\Demo::line($error) : \Radiance\Lang::line($error, (string) (int) (Item_scan_photos::MAX_BYTES / 1048576), (string) Item_scan_photos::OTHER_MAX));

        return $this->render('scan_photos', [
            'item_id' => (int) $item['item_id'],
            'photos' => $this->scan_store()->photos((int) $item['item_id']),
            'demo' => $demo,
            'error' => $message,
        ]);
    }

    // ------------------------------------------------------------------ plumbing

    /**
     * Every request: the "items" grant (module_id items), and a POST for a write. Loads the
     * wording the screens use.
     */
    private function open(bool $write = false): void
    {
        foreach (['items', 'bootstrap_tables', 'datepicker', 'reports', 'taxes', 'attributes', 'error', 'rpos_items', 'rpos_table', 'rpos_vat_exempt'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, 'items')) {
            http_response_code(403);
            $message = \Radiance\Refusal::no_permission(\Radiance\Lang::line('module_items'), $this->db(), $this->person_id);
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

    private function store(): Item_store
    {
        return new Item_store($this->db(), $this->person_id);
    }

    private function coverage(): Item_coverage
    {
        return new Item_coverage($this->db(), $this->person_id);
    }

    /** The item of the URL (items/inventory/{id}), or a 404 */
    private function found_item(): array
    {
        $id = $this->segment_id();
        $item = $id !== null ? $this->store()->item($id) : null;
        if ($item === null) {
            http_response_code(404);
            exit(rpos_e(\Radiance\Lang::line('items_cannot_find_item')));
        }

        return $item;
    }

    /** The id in items/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    /**
     * The stock locations this person may use for items (Stock_location::get_undeleted_all('items'): a granted
     * items_<location> permission)
     * @return array<int, string>
     */
    private function locations(): array
    {
        static $cache = [];
        if (!isset($cache[$this->person_id])) {
            $rows = $this->db()->select(
                "SELECT DISTINCT sl.location_id, sl.location_name FROM {stock_locations} sl
                 JOIN {permissions} p ON p.location_id = sl.location_id
                 JOIN {grants} g ON g.permission_id = p.permission_id
                 WHERE g.person_id = :person AND p.permission_id LIKE 'items%' AND sl.deleted = 0
                 ORDER BY sl.location_id",
                ['person' => $this->person_id]
            );
            $cache[$this->person_id] = array_map('strval', array_column($rows, 'location_name', 'location_id'));
        }

        return $cache[$this->person_id];
    }

    /** The location the list shows: the one chosen before (session), else the first one (get_default_location_id) */
    private function current_location(array $locations): int
    {
        $chosen = (int) ($_SESSION[self::LOCATION_KEY] ?? 0);

        return isset($locations[$chosen]) ? $chosen : (int) (array_key_first($locations) ?? 0);
    }

    /**
     * HTMX events for the page (HX-Trigger): a toast, a list refresh, closing the dialog. Plain ASCII JSON (₱ and ñ as
     * \u escapes): a header is read as Latin-1, so raw UTF-8 would arrive garbled.
     */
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

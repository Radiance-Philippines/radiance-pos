<?php
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/Attribute_rules.php';
require_once __DIR__ . '/Attribute_store.php';

/**
 * Attributes: the list of attribute
 * definitions, the definition form (types GROUP, DROPDOWN, DECIMAL, TEXT, DATE, CHECKBOX; group; visibility; unit;
 * dropdown values), deleting. The category dropdown (definition -1, Settings > "Category dropdown") is edited here
 * too: its values are the item form's categories. Everything needs the "attributes" grant
 * (Employee::has_module_grant); every write is a POST (modules/guard checks its CSRF token) and one transaction, by the
 * system user alone (owner, 2026-11-09: "only system users", core/Support::SYSTEM_ONLY): the rest see the list and the
 * forms read-only, a write refused 403.
 *
 *   GET  attributes                        the list (modules/table)
 *   GET  attributes/search, attributes/export   its rows (HTMX), its CSV
 *   GET  attributes/view/{id}              the definition form (no id or 0: a new definition; -1 the category dropdown)
 *   POST attributes/save_definition/{id}   save it
 *   POST attributes/save_attribute_value   add a value to a saved dropdown (definition_id, attribute_value): the list again
 *   POST attributes/delete_attribute_value remove one (definition_id, attribute_value): the list again
 *   POST attributes/delete                 delete the ticked definitions (ids[]; marked deleted)
 *   GET  attributes/suggest_attribute/{id}?term=   a definition's values (JSON)
 */
class Attributes extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_attributes'),
            'view_module' => 'attributes',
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

    /**
     * attributes/view/{id}: the definition form (Attributes::view). Trongate's view() helper has this name; called with
     * a view name it still does what Trongate's does.
     */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        $definition = $id !== Attribute_rules::NO_DEFINITION_ID ? $this->store()->definition($id) : null;
        if ($id !== Attribute_rules::NO_DEFINITION_ID && ($definition === null || (int) $definition['deleted'] !== 0)) {
            http_response_code(404);
            echo '<div class="rpos-attribute-form"><ul id="error_message_box" class="error_message_box" role="alert"><li><label class="has-error">' . rpos_e(\Radiance\Lang::line('attributes_definition_error_adding_updating', '')) . '</label></li></ul></div>';

            return null;
        }
        echo $this->form($definition, null, []);

        return null;
    }

    public function save_definition(): void
    {
        $this->open(true);
        $store = $this->store();
        $id = $this->segment_id();
        $existing = $id !== Attribute_rules::NO_DEFINITION_ID ? $store->definition($id) : null;
        if ($id !== Attribute_rules::NO_DEFINITION_ID && ($existing === null || (int) $existing['deleted'] !== 0)) {
            // a deleted definition is not brought back here: refused with the save error
            $this->refuse(\Radiance\Lang::line('attributes_definition_error_adding_updating', ''));

            return;
        }
        $parsed = Attribute_rules::definition($_POST, ['existing' => $existing, 'groups' => $store->groups($id)]);
        if ($parsed['errors'] !== []) {
            echo $this->form($existing, $_POST, $parsed['errors']);

            return;
        }
        $name = $parsed['definition']['definition_name'];
        try {
            $saved_id = $store->save($existing !== null ? $id : null, $parsed['definition'], $parsed['values'], \Radiance\AppConfig::get('dateformat', 'm/d/Y'));
        } catch (Throwable $e) {
            if (!$e instanceof Attribute_not_converted) {
                error_log('radiance-pos attributes/save_definition: ' . $e->getMessage());
            }
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('attributes_definition_error_adding_updating', $name)]]);
            echo $this->form($existing, $_POST, ['_' => $e instanceof Attribute_not_converted
                ? ['key' => 'rpos_catalogue_attribute_not_converted', 'args' => ['text:' . $parsed['definition']['definition_type']]]
                : ['key' => 'attributes_definition_error_adding_updating', 'args' => ['text:' . $name]]]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($existing === null ? 'attributes_definition_successful_adding' : 'attributes_definition_successful_updating') . ' ' . $name],
            'rpos-table-refresh' => ['table' => 'attributes', 'highlight' => (string) $saved_id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** "+" on a saved dropdown: the value is saved at once; the answer is the value list again */
    public function save_attribute_value(): void
    {
        $this->open(true);
        [$definition, $value] = $this->posted_value();
        $error = $value === '' ? null : Attribute_rules::value_problem($value);
        if ($definition !== null && $value !== '' && $error === null) {
            $this->store()->add_value((int) $definition['definition_id'], $value);
        }
        echo $this->render('values', ['definition_id' => $definition !== null ? (int) $definition['definition_id'] : 0, 'values' => $definition !== null ? $this->store()->values((int) $definition['definition_id']) : [], 'error' => $error, 'is_new' => false]);
    }

    /** The trash on a saved dropdown's value: removed at once; the answer is the value list again */
    public function delete_attribute_value(): void
    {
        $this->open(true);
        [$definition, $value] = $this->posted_value();
        if ($definition !== null && $value !== '') {
            $this->store()->remove_value((int) $definition['definition_id'], $value);
        }
        echo $this->render('values', ['definition_id' => $definition !== null ? (int) $definition['definition_id'] : 0, 'values' => $definition !== null ? $this->store()->values((int) $definition['definition_id']) : [], 'error' => null, 'is_new' => false]);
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
            $this->store()->delete($ids);
            $toast = ['type' => 'success', 'message' => \Radiance\Lang::line('attributes_definition_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('attributes_definition_one_or_multiple')];
        } catch (Throwable $e) {
            error_log('radiance-pos attributes/delete: ' . $e->getMessage());
            $toast = ['type' => 'danger', 'message' => \Radiance\Lang::line('attributes_definition_cannot_be_deleted')];
        }
        $this->trigger(['rpos-toast' => $toast]);
        $list = $this->list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true);
    }

    /** Attributes::suggest_attribute: JSON [{value, label}] */
    public function suggest_attribute(): void
    {
        $this->open();
        $term = is_string($_GET['term'] ?? null) ? mb_substr($_GET['term'], 0, Table_query::SEARCH_MAX) : '';
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($this->store()->suggestions($this->segment_id(), $term));
    }

    // ------------------------------------------------------------------ the list

    /** The list: its columns and rows */
    private function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'd.definition_id, d.definition_name, d.definition_type, d.definition_flags, p.definition_name AS definition_group',
            'from' => '{attribute_definitions} d LEFT JOIN {attribute_definitions} p ON p.definition_id = d.definition_fk',
            'where' => ['d.deleted = 0'],
            'sortable' => [
                'definition_id' => 'd.definition_id',
                'definition_name' => 'd.definition_name',
                'definition_type' => 'd.definition_type',
                'definition_flags' => 'd.definition_flags',
                'definition_group' => 'p.definition_name',
            ],
            'search' => ['d.definition_name', 'd.definition_type'],
            'default_sort' => ['definition_id', 'asc'], // no sort asked: the definitions in id order
            'tiebreak' => 'd.definition_id',
        ]);
        $L = static fn (string $key): string => \Radiance\Lang::line($key);
        // the shop's people open a definition to see it: no Submit (core/Support::SYSTEM_ONLY)
        $buttons = $this->system() ? ['submit' => $L('common_submit')] : [];

        return $this->table->define([
            'id' => 'attributes',
            'url' => rpos_url('attributes/search'),
            'export_name' => 'attributes',
            'query' => $query,
            'key' => 'definition_id',
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '10'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('attributes_no_attributes_to_display'),
            'columns' => [
                'definition_id' => ['title' => $L('attributes_definition_id')],
                'definition_name' => ['title' => $L('attributes_definition_name')],
                'definition_type' => ['title' => $L('attributes_definition_type')],
                'definition_flags' => [
                    'title' => $L('attributes_definition_flags'),
                    'value' => static fn (array $r): string => rpos_e(Attribute_rules::visibility((string) $r['definition_type'], (int) $r['definition_flags'])),
                ],
                'definition_group' => ['title' => $L('attributes_definition_group')],
                'edit' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static fn (array $r): string => Table_list::dialog_link(rpos_url('attributes/view/' . (int) $r['definition_id']), $L('attributes_update'), '<span class="glyphicon glyphicon-edit"></span>', $buttons),
                ],
            ],
            'card_line' => static fn (array $r): string => rpos_e(implode(' · ', array_filter([(string) $r['definition_type'], (string) ($r['definition_group'] ?? '')], static fn (string $s): bool => $s !== ''))),
        ]);
    }

    // ------------------------------------------------------------------ the form

    /**
     * The definition form (views/attributes/form.php): $definition the stored row (null = new: type GROUP, every
     * visibility ticked), $posted what was sent back when there is something to fix
     */
    private function form(?array $definition, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $id = $definition !== null ? (int) $definition['definition_id'] : Attribute_rules::NO_DEFINITION_ID;
        $type = $definition !== null ? strtoupper((string) $definition['definition_type']) : 'GROUP';
        $values = [
            'definition_name' => (string) ($definition['definition_name'] ?? ''),
            'definition_type' => (string) (int) array_search($type, Attribute_rules::TYPES, true),
            'definition_group' => $definition !== null && $definition['definition_fk'] !== null ? (string) (int) $definition['definition_fk'] : '',
            'definition_unit' => (string) ($definition['definition_unit'] ?? ''),
        ];
        $flags = $definition !== null ? (int) $definition['definition_flags'] : Attribute_rules::SHOW_ALL;
        $new_values = [];
        if ($posted !== null) {
            foreach (array_keys($values) as $field) {
                if (is_string($posted[$field] ?? null)) {
                    $values[$field] = $posted[$field];
                }
            }
            $flags = 0;
            foreach (is_array($posted['definition_flags'] ?? null) ? $posted['definition_flags'] : [] as $flag) {
                $flags |= is_string($flag) && ctype_digit($flag) && isset(Attribute_rules::FLAGS[(int) $flag]) ? (int) $flag : 0;
            }
            $new_values = array_values(array_filter(is_array($posted['definition_values'] ?? null) ? $posted['definition_values'] : [], static fn ($v): bool => is_string($v) && $v !== ''));
        }
        $flag_options = [];
        foreach (Attribute_rules::FLAGS as $flag => $key) {
            $flag_options[(string) $flag] = \Radiance\Lang::line($key);
        }
        $selected_flags = array_map('strval', array_values(array_filter(array_keys(Attribute_rules::FLAGS), static fn (int $f): bool => ($flags & $f) !== 0)));
        $is_new = $definition === null;

        return $this->render('form', [
            'readonly' => !$this->system(),
            'definition_id' => $id,
            'is_new' => $is_new,
            'is_category' => $id === Attribute_rules::CATEGORY_DEFINITION_ID,
            'stored_type' => $is_new ? null : $type,
            'values' => $values,
            'errors' => $errors,
            // Attributes::view: the groups, then "[Select]" last
            'groups' => $store->groups($id) + ['' => \Radiance\Lang::line('common_none_selected_text')],
            'flag_options' => $flag_options,
            'selected_flags' => $selected_flags,
            'values_html' => $this->render('values', [
                'definition_id' => $id,
                'values' => $is_new ? array_combine(array_map(static fn (int $i): string => 'new' . $i, array_keys($new_values)), $new_values) : $store->values($id),
                'error' => null,
                'is_new' => $is_new,
            ]),
        ]);
    }

    /** definition_id + attribute_value of the value buttons: the definition (not deleted) and the value as typed */
    private function posted_value(): array
    {
        $id = is_string($_POST['definition_id'] ?? null) && preg_match('/^-?[0-9]+$/', $_POST['definition_id']) ? (int) $_POST['definition_id'] : 0;
        $definition = $id !== 0 ? $this->store()->definition($id) : null;
        if ($definition !== null && ((int) $definition['deleted'] !== 0 || strtoupper((string) $definition['definition_type']) !== 'DROPDOWN')) {
            $definition = null;
        }

        return [$definition, is_string($_POST['attribute_value'] ?? null) ? $_POST['attribute_value'] : ''];
    }

    // ------------------------------------------------------------------ plumbing

    /** Every request: the "attributes" grant (module_id attributes), and a POST for a write */
    private function open(bool $write = false): void
    {
        foreach (['attributes', 'bootstrap_tables', 'error', 'rpos_table', 'rpos_catalogue', 'common'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        // hidden in every shop unless Radiance support turned them on for it (#155); support itself still opens it
        if (!\Radiance\ItemAttributes::shown() && !\Radiance\Support::signed_in($this->db())) {
            http_response_code(404);
            exit;
        }
        $refused = !\Radiance\Grants::has_module($this->db(), $this->person_id, 'attributes');
        if ($refused || ($write && !$this->system())) {
            http_response_code(403);
            \Radiance\Lang::load('common');
            $message = $refused ? \Radiance\Refusal::no_permission(\Radiance\Lang::line('module_attributes'), $this->db(), $this->person_id) : \Radiance\Lang::line('common_system_only');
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

    /** Whether the person signed in changes the shop's attributes: the system user alone (core/Support::SYSTEM_ONLY) */
    private function system(): bool
    {
        return \Radiance\Support::edits_modules($this->db(), $this->person_id);
    }

    /** A refusal the dialog shows as a toast, leaving the form as it is */
    private function refuse(string $message): void
    {
        $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
        header('HX-Reswap: none');
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    private function store(): Attribute_store
    {
        return new Attribute_store($this->db());
    }

    /** ids[] (the ticked rows; the category dropdown is -1) */
    private function posted_ids(array $source): array
    {
        $ids = is_array($source['ids'] ?? null) ? $source['ids'] : [];

        return array_values(array_unique(array_filter(array_map(static fn ($v): int => is_string($v) && preg_match('/^-?[0-9]+$/', $v) ? (int) $v : 0, $ids), static fn (int $id): bool => $id !== 0)));
    }

    /** The id in attributes/<method>/{id}: 0 (none) is a new definition, -1 the category dropdown */
    private function segment_id(): int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return preg_match('/^-?[0-9]+$/', $segment) ? (int) $segment : Attribute_rules::NO_DEFINITION_ID;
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

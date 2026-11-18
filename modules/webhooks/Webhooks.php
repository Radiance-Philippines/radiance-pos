<?php
use Radiance\Activity;
use Radiance\AppConfig;
use Radiance\Hooks\Actions;
use Radiance\Hooks\Hooks as HookStore;
use Radiance\Hooks\Path;
use Radiance\Hooks\Receiver;
use Radiance\Lang;

require_once dirname(__DIR__) . '/table/Table_query.php';
require_once dirname(__DIR__) . '/table/Table_list.php';

/**
 * Office > Webhooks (#382, phase 1): the shop's incoming webhooks. A hook is an address a provider (an online shop, a payment
 * app, a delivery app, any system) posts to, POST <shop>/hooks/<hook id> (modules/hooks); the owner picks what ONE hook does
 * with what it receives (a held sale for the counter, a notice, a payment reference on a sale) and maps the payload's fields to it.
 * Nothing becomes a sale by itself. The whole width, panels swapped in place (HTMX) so Back / Next, the lists and the
 * delivery's detail never leave the page; every address also answers as a whole page.
 *
 *   GET  webhooks                       the hooks (a page at a time) and New webhook
 *   GET  webhooks/add                   the new-hook form: three steps (the hook, what it does, the mapping), Back / Next
 *   POST webhooks/create                the hook made: its address and its secret, shown once (copy buttons, a curl example)
 *   GET  webhooks/edit/<hook>           the same form for a hook
 *   POST webhooks/save/<hook>           the hook changed (a new auth mode makes a new secret, shown once)
 *   POST webhooks/rotate/<hook>         a new secret, shown once; the old one stops working at once
 *   POST webhooks/toggle/<hook>         switched on or off (an off hook answers 404, as one that is not there)
 *   POST webhooks/remove/<hook>         the hook and its deliveries deleted (a question first)
 *   GET  webhooks/deliveries/<hook>     what it received, a page at a time, filtered by status
 *   GET  webhooks/delivery/<delivery>   one delivery: headers, the body with its secrets masked, the result
 *   POST webhooks/replay/<delivery>     its action run again (a question first)
 *   POST webhooks/test                  the form's mapping tried on a pasted sample or the hook's last delivery: nothing is written
 * For whoever has the Employees permission (the shop's owner or an admin), as Office > Phones and Devices; never Radiance support's
 * own person. Everything changed is in the activity log (hook.*).
 */
class Webhooks extends Trongate
{
    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        $this->show('list', $this->list_data(), 'rpos_hooks_title');
    }

    public function add(): void
    {
        $this->open();
        $this->show('form', $this->form_data(null, [], []), 'rpos_hooks_new');
    }

    public function create(): void
    {
        $this->open(true);
        $checked = HookStore::check($_POST, fn (int $id): bool => $this->is_employee($id));
        if ($checked['errors'] !== []) {
            echo $this->render('form', $this->form_data(null, $_POST, $checked['errors']));

            return;
        }
        if (HookStore::key() === '') {
            http_response_code(409);
            echo $this->render('form', $this->form_data(null, $_POST, ['_' => ['rpos_hooks_key_missing', []]]));

            return;
        }
        $made = HookStore::create($this->db, $checked['values'], $this->me);
        Activity::log($this->db, 'hook.created', 'rpos_hooks', $made['hook_id'], $checked['values']['name'] . ' · ' . Lang::line('rpos_hooks_action_' . $checked['values']['action']), null, ['name' => $checked['values']['name'], 'action' => $checked['values']['action']]);
        // no toast: the panel that shows the address and the secret is the answer, and a toast would stay over the pages after it
        echo $this->render('secret', ['hook' => HookStore::find($this->db, $made['hook_id']), 'secret' => $made['secret'], 'why' => 'made']);
    }

    public function edit(): void
    {
        $this->open();
        $hook = $this->found();
        $this->show('form', $this->form_data($hook, [], []), 'rpos_hooks_edit_title');
    }

    public function save(): void
    {
        $this->open(true);
        $hook = $this->found();
        $checked = HookStore::check($_POST, fn (int $id): bool => $this->is_employee($id));
        if ($checked['errors'] !== []) {
            echo $this->render('form', $this->form_data($hook, $_POST, $checked['errors']));

            return;
        }
        $secret = HookStore::change($this->db, $hook, $checked['values']);
        Activity::log($this->db, 'hook.changed', 'rpos_hooks', (string) $hook['hook_id'], $checked['values']['name'] . ' · ' . Lang::line('rpos_hooks_action_' . $checked['values']['action']), null, ['name' => $checked['values']['name'], 'action' => $checked['values']['action']]);
        if ($secret !== null) {
            Activity::log($this->db, 'hook.secret_rotated', 'rpos_hooks', (string) $hook['hook_id'], $checked['values']['name'], null, ['name' => $checked['values']['name']]);
            echo $this->render('secret', ['hook' => HookStore::find($this->db, (string) $hook['hook_id']), 'secret' => $secret, 'why' => 'mode']);

            return;
        }
        $this->toast('success', Lang::line('rpos_hooks_saved'));
        echo $this->render('list', $this->list_data());
    }

    public function rotate(): void
    {
        $this->open(true);
        $hook = $this->found();
        if (HookStore::key() === '') {
            http_response_code(409);
            $this->toast('danger', Lang::line('rpos_hooks_key_missing'));
            header('HX-Reswap: none');

            return;
        }
        $secret = HookStore::rotate($this->db, (string) $hook['hook_id']);
        Activity::log($this->db, 'hook.secret_rotated', 'rpos_hooks', (string) $hook['hook_id'], (string) $hook['name'], null, ['name' => (string) $hook['name']]);
        echo $this->render('secret', ['hook' => HookStore::find($this->db, (string) $hook['hook_id']), 'secret' => $secret, 'why' => 'rotated']);
    }

    public function toggle(): void
    {
        $this->open(true);
        $hook = $this->found();
        $on = (int) $hook['enabled'] !== 1;
        HookStore::set_enabled($this->db, (string) $hook['hook_id'], $on);
        Activity::log($this->db, $on ? 'hook.turned_on' : 'hook.turned_off', 'rpos_hooks', (string) $hook['hook_id'], (string) $hook['name'], null, ['name' => (string) $hook['name']]);
        $this->toast('success', Lang::line($on ? 'rpos_hooks_turned_on' : 'rpos_hooks_turned_off'));
        echo $this->render('list', $this->list_data());
    }

    public function remove(): void
    {
        $this->open(true);
        $hook = $this->found();
        HookStore::delete($this->db, (string) $hook['hook_id']);
        Activity::log($this->db, 'hook.deleted', 'rpos_hooks', (string) $hook['hook_id'], (string) $hook['name'], null, ['name' => (string) $hook['name']]);
        $this->toast('success', Lang::line('rpos_hooks_removed'));
        echo $this->render('list', $this->list_data());
    }

    public function deliveries(): void
    {
        $this->open();
        $hook = $this->found();
        $this->show('deliveries', $this->deliveries_data($hook), 'rpos_hooks_deliveries_title');
    }

    public function delivery(): void
    {
        $this->open();
        $delivery = HookStore::delivery($this->db, (int) $this->segment());
        $hook = $delivery !== null ? HookStore::find($this->db, (string) $delivery['hook_id']) : null;
        if ($delivery === null || $hook === null) {
            $this->not_found();
        }
        $this->show('delivery', ['hook' => $hook, 'delivery' => $delivery, 'back' => (string) ($_GET['back'] ?? '')], 'rpos_hooks_delivery_title');
    }

    public function replay(): void
    {
        $this->open(true);
        $delivery = HookStore::delivery($this->db, (int) $this->segment());
        $hook = $delivery !== null ? HookStore::find($this->db, (string) $delivery['hook_id']) : null;
        if ($delivery === null || $hook === null) {
            $this->not_found();
        }
        if ((string) $delivery['body'] === '' || (int) $delivery['signature_ok'] !== 1) {
            $this->toast('warning', Lang::line('rpos_hooks_replay_none'));
            header('HX-Reswap: none');

            return;
        }
        $headers = json_decode((string) $delivery['headers'], true);
        $status = Receiver::process($this->db, $hook, (int) $delivery['delivery_id'], (string) $delivery['body'], is_array($headers) ? (string) ($headers['content-type'] ?? '') : '', $this->me);
        Activity::log($this->db, 'hook.replayed', 'rpos_hook_deliveries', (string) $delivery['delivery_id'], $hook['name'] . ' · ' . Lang::line('rpos_hooks_status_' . $status), null, ['name' => (string) $hook['name'], 'status' => $status]);
        $this->toast($status === 'done' ? 'success' : 'warning', Lang::line('rpos_hooks_replayed_' . $status));
        echo $this->render('delivery', ['hook' => $hook, 'delivery' => HookStore::delivery($this->db, (int) $delivery['delivery_id']), 'back' => (string) ($_GET['back'] ?? '')]);
    }

    /** The form's mapping tried on the pasted sample, else on the hook's last delivery: nothing is written */
    public function test(): void
    {
        $this->open(true);
        $checked = HookStore::check($_POST, fn (int $id): bool => $this->is_employee($id));
        $sample = is_string($_POST['sample'] ?? null) ? trim($_POST['sample']) : '';
        $from = 'sample';
        if ($sample === '') {
            $hook_id = is_string($_POST['hook'] ?? null) ? $_POST['hook'] : '';
            $last = preg_match(Receiver::ID, $hook_id) === 1 ? HookStore::last_body($this->db, $hook_id) : null;
            if ($last === null) {
                echo $this->render('test', ['state' => 'nothing']);

                return;
            }
            $headers = json_decode((string) $last['headers'], true);
            $sample = (string) $last['body'];
            $type = is_array($headers) ? (string) ($headers['content-type'] ?? '') : '';
            $from = 'last';
        } else {
            $type = '';
        }
        if (mb_strlen($sample) > 100000) {
            echo $this->render('test', ['state' => 'big']);

            return;
        }
        $data = Path::parse($sample, $type);
        if ($data === null) {
            echo $this->render('test', ['state' => 'not_data', 'from' => $from]);

            return;
        }
        if ($checked['errors'] !== []) {
            echo $this->render('test', ['state' => 'incomplete', 'from' => $from, 'errors' => $checked['errors']]);

            return;
        }
        $hook = ['hook_id' => '', 'name' => $checked['values']['name'], 'action' => $checked['values']['action'],
            'mapping' => (string) json_encode($checked['values']['mapping']), 'created_by' => $this->me];
        $r = Actions::run($this->db, $hook, $data, true); // dry: nothing is written
        echo $this->render('test', ['state' => $r['ok'] ? 'ok' : 'failed', 'from' => $from, 'result' => Actions::words($r['result']),
            'found' => self::found_values($checked['values']['mapping'], $data)]);
    }

    /** The values the mapping finds in the sample, by field, for the test's table */
    private static function found_values(array $mapping, array $data): array
    {
        $out = [];
        foreach ($mapping as $field => $spec) {
            if (is_string($spec) && $field !== 'items' && $field !== 'item' && $field !== 'qty') {
                $out[$field] = Path::text($data, $spec);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------------------------------------- data

    private function list_data(): array
    {
        $total = HookStore::count($this->db);
        $state = Table_query::clamp(['sort' => '', 'order' => '', 'search' => '', 'limit' => Table_query::limit($_GET['limit'] ?? null, 10),
            'offset' => max(0, (int) (is_scalar($_GET['offset'] ?? null) ? $_GET['offset'] : 0)), 'page' => 1], $total);
        $pager = Table_list::pager($state, $total, static fn (int $offset, string $limit = ''): string => ' href="#" hx-get="' . rpos_e(rpos_url('webhooks') . '?' . http_build_query(['offset' => $offset, 'limit' => $limit !== '' ? $limit : (string) $state['limit']]))
            . '" hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading"');

        return ['hooks' => HookStore::page($this->db, (int) $state['limit'], (int) $state['offset']), 'total' => $total, 'pager' => $pager, 'key_ok' => HookStore::key() !== ''];
    }

    private function deliveries_data(array $hook): array
    {
        $status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], HookStore::STATUSES, true) ? $_GET['status'] : '';
        $id = (string) $hook['hook_id'];
        $total = HookStore::delivery_count($this->db, $id, $status);
        $state = Table_query::clamp(['sort' => '', 'order' => '', 'search' => '', 'limit' => Table_query::limit($_GET['limit'] ?? null, 10),
            'offset' => max(0, (int) (is_scalar($_GET['offset'] ?? null) ? $_GET['offset'] : 0)), 'page' => 1], $total);
        $url = rpos_url('webhooks/deliveries/' . $id);
        $pager = Table_list::pager($state, $total, static fn (int $offset, string $limit = ''): string => ' href="#" hx-get="' . rpos_e($url . '?' . http_build_query(['status' => $status, 'offset' => $offset, 'limit' => $limit !== '' ? $limit : (string) $state['limit']]))
            . '" hx-target="#rpos-webhooks-body" hx-swap="innerHTML" hx-indicator="#rpos-webhooks-loading"');

        return ['hook' => $hook, 'status' => $status, 'total' => $total, 'all' => HookStore::delivery_count($this->db, $id), 'pager' => $pager,
            'rows' => HookStore::deliveries($this->db, $id, (int) $state['limit'], (int) $state['offset'], $status),
            'back' => http_build_query(['status' => $status, 'offset' => $state['offset'], 'limit' => $state['limit']])];
    }

    /**
     * @param array<string, mixed>|null $hook the hook being changed, null for a new one
     * @param array<string, mixed> $posted the form as it was sent (shown again with its errors)
     * @param array<string, array{0: string, 1: list<string>}> $errors
     */
    private function form_data(?array $hook, array $posted, array $errors): array
    {
        $mapping = $hook !== null ? (array) json_decode((string) $hook['mapping'], true) : [];
        $values = ['name' => (string) ($hook['name'] ?? ''), 'auth_mode' => (string) ($hook['auth_mode'] ?? 'hmac'), 'action' => (string) ($hook['action'] ?? 'order')];
        foreach ($values as $field => $was) {
            if (isset($posted[$field]) && is_string($posted[$field])) {
                $values[$field] = $posted[$field];
            }
        }
        foreach (Actions::FIELDS as $action => $fields) {
            foreach (array_keys($fields) as $field) {
                $key = 'map_' . $field;
                $values[$key] = isset($posted[$key]) && is_string($posted[$key]) ? $posted[$key]
                    : ($hook !== null && $values['action'] === $action && isset($mapping[$field]) ? (string) $mapping[$field] : '');
            }
        }
        $employees = [];
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.deleted = 0' . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.last_name, p.first_name') as $row) {
            $employees[(int) $row['person_id']] = trim($row['first_name'] . ' ' . $row['last_name']);
        }

        return ['hook' => $hook, 'values' => $values, 'errors' => $errors, 'employees' => $employees, 'sample' => is_string($posted['sample'] ?? null) ? $posted['sample'] : '',
            'has_last' => $hook !== null && HookStore::last_body($this->db, (string) $hook['hook_id']) !== null, 'key_ok' => HookStore::key() !== ''];
    }

    // ------------------------------------------------------------------------------------------------- plumbing

    /** Whether a person id is one of the shop's employees (a hook's cashier: never deleted, never Radiance support) */
    private function is_employee(int $id): bool
    {
        return $id > 0 && $this->db->value('SELECT 1 FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $id]) !== null && !\Radiance\Support::is($this->db, $id);
    }

    /** The hook of the address, or 404 */
    private function found(): array
    {
        $id = (string) $this->segment();
        $hook = preg_match(Receiver::ID, $id) === 1 ? HookStore::find($this->db, $id) : null;
        if ($hook === null) {
            $this->not_found();
        }

        return $hook;
    }

    private function segment(): string
    {
        return explode('?', (string) (SEGMENTS[3] ?? ''))[0];
    }

    private function not_found(): never
    {
        http_response_code(404);
        if ($this->htmx()) {
            $this->toast('danger', Lang::line('rpos_hooks_gone'));
            header('HX-Reswap: none');
        }
        exit;
    }

    private function htmx(): bool
    {
        return !empty($_SERVER['HTTP_HX_REQUEST']);
    }

    private function toast(string $type, string $message): void
    {
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => $type, 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP));
    }

    /** The panel as the page's own body (a link of the page asked for it) or the whole page around it (an address opened) */
    private function show(string $view, array $data, string $title): void
    {
        $inner = $this->render($view, $data);
        if (($_SERVER['HTTP_HX_TARGET'] ?? '') === 'rpos-webhooks-body') {
            echo $inner;

            return;
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_hooks_title'),
            'view_module' => 'webhooks',
            'view_file' => 'page',
            'menu_module' => 'office',
            'inner' => $inner,
        ]);
    }

    private function render(string $view, array $data): string
    {
        extract($data);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    private function open(bool $write = false): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_hooks', 'bootstrap_tables', 'common'] as $file) {
            Lang::load($file);
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (HookStore::may($this->db, $this->me)) {
            // the tables come with migration 0061 (tools/migrate.php): a shop file without them has no page yet
            if ((int) $this->db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_hooks'), '`')]) !== 1) {
                http_response_code(503);
                $this->templates->radiance(['title' => Lang::line('rpos_hooks_title'), 'view_module' => 'webhooks', 'view_file' => 'refused', 'why' => 'migrate']);
                exit;
            }

            return;
        }
        http_response_code(403);
        if ($this->htmx()) {
            $this->toast('danger', Lang::line('rpos_hooks_refused'));
            header('HX-Reswap: none');
            exit;
        }
        $this->templates->radiance(['title' => Lang::line('rpos_hooks_title'), 'view_module' => 'webhooks', 'view_file' => 'refused', 'why' => 'grant']);
        exit;
    }

    /** Whoever may manage the shop's webhooks: the Employees permission (core/Hooks/Hooks::may) */
    public static function may(object $db, int $person_id): bool
    {
        return HookStore::may($db, $person_id);
    }
}

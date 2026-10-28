<?php
require_once __DIR__ . '/lib/Order_rules.php';
require_once __DIR__ . '/lib/Order_store.php';
require_once __DIR__ . '/lib/Order_suggest.php';
require_once __DIR__ . '/lib/Order_mail.php';
require_once dirname(__DIR__) . '/receivings/Receivings_store.php';
require_once dirname(__DIR__) . '/receivings/Receivings_state.php';
require_once dirname(__DIR__) . '/table/Table_query.php';
require_once dirname(__DIR__) . '/table/Table_list.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;

/**
 * Orders to suppliers (owner, 2026-10-25: "can email suppliers for orders", "Order mode in Receivings (Recommended)",
 * "Start from Low stock", "just like store. pls use historical data in-order to help our clients generate smart order
 * no overstock no understock."; #77, #78). An order is made in the Receivings screen's Order mode, or here from the
 * shop's sales history; it is received in the Receivings screen, filled with what is still to come.
 *
 *   GET  orders                      the list (modules/table): number, date, supplier, location, items, total, status,
 *                                    emailed; search; the statuses to show
 *   GET  orders/search               its rows (HTMX)
 *   GET  orders/show/<id>            the order: Print, Preview email, Email supplier, Receive, Change (open), Cancel
 *   POST orders/email/<id>           the order emailed to its supplier and recorded (Order_mail)
 *   GET  orders/email_preview/<id>   the email exactly as it would go, sent to no one
 *   POST orders/cancel/<id>          not coming any more (open, sent, partly received)
 *   GET  orders/low_stock            Start from Low stock: what to order from sales history (Order_suggest), by supplier
 *   GET  orders/low_stock_rows       its lines again for other settings (HTMX)
 *   POST orders/create               the ticked lines as orders, one per supplier
 *
 * Everything needs the Receivings module (checked on every request, Order_rules::refusal) and shows only orders for the
 * locations the person may receive at; linked mode refuses it all (modules/guard, as Receivings). Costs and totals
 * show, and the email (which has them) is offered, only with receivings_change_price, as the Receivings screen's Cost
 * column (C-111). Every write is a POST (CSRF checked by modules/guard).
 */
class Orders extends Trongate
{
    private const FLASH = Order_rules::FLASH;

    private ?Db $db = null;
    private int $person_id = 0;
    /** @var array<int, string> the locations the person may receive at */
    private array $locations = [];
    private ?Display $display = null;

    // =========================================================================================================
    // The list
    // =========================================================================================================

    public function index(): void
    {
        $this->open();
        $list = $this->list($_GET);
        $result = $list->fetch($this->db, $_GET);
        $this->page('manage', Lang::line('rpos_orders_title'), [
            'table_html' => $list->render($this->render('toolbar', ['statuses' => $this->status_labels(), 'chosen' => $this->chosen_statuses($_GET)]), $result),
            'flash' => $this->take_flash(),
        ]);
    }

    public function search(): void
    {
        $this->open();
        $list = $this->list($_GET);
        echo $list->body($list->fetch($this->db, $_GET), true);
    }

    // =========================================================================================================
    // One order
    // =========================================================================================================

    public function show(): void
    {
        $this->open();
        $order = $this->order_or_404();
        $id = (int) $order['order_id'];
        $orders = $this->orders();
        $lines = $orders->lines($id);
        $display = $this->display();
        $show_prices = $this->show_prices();
        $shown = [];
        foreach ($lines as $line) {
            $left = max(0, $line['ordered'] - $line['received']);
            $shown[] = [
                'line' => $line['line'],
                'item_id' => $line['item_id'],
                'name' => (string) ($line['name'] ?? ('#' . $line['item_id'])),
                'number' => (string) ($line['item_number'] ?? ''),
                'deleted' => (int) ($line['item_deleted'] ?? 0) === 1,
                'quantity' => Order_mail::quantity((int) $line['quantity'], (int) $line['receiving_quantity']),
                'ordered' => Order_rules::quantity_text($line['ordered']),
                'received' => Order_rules::quantity_text($line['received']),
                'left' => Order_rules::quantity_text($left),
                'done' => $left === 0,
                'cost' => $show_prices ? $display->currency(Num::scaled((int) $line['cost_price'], 2)) : '',
                'total' => $show_prices ? $display->currency(Num::scaled(Order_store::total([$line]), 2)) : '',
                'reason' => is_array($line['basis']) && isset($line['basis']['packs']) ? Order_suggest::reason($line['basis']) : '',
            ];
        }
        $status = (string) $order['status'];
        $sender = Sales_mail::from_settings();
        $email = trim((string) $order['supplier_email']);
        $this->page('show', Order_rules::number($id), [
            'order' => $order,
            'number' => Order_rules::number($id),
            'status' => $status,
            'status_label' => Lang::line('rpos_orders_status_' . $status),
            'lines' => $shown,
            'any_received' => array_sum(array_column($lines, 'received')) > 0,
            'total' => $show_prices ? $display->currency(Num::scaled(Order_store::total($lines), 2)) : '',
            'show_prices' => $show_prices,
            'supplier' => Order_mail::supplier_name($order),
            'supplier_contact' => trim($order['supplier_first_name'] . ' ' . $order['supplier_last_name']),
            'supplier_email' => $email,
            'email_ok' => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'mail_ready' => $sender->configured(),
            'can_email' => $show_prices && Order_rules::is_live($status),
            'can_receive' => Order_rules::is_live($status) && isset($this->locations[(int) $order['location_id']]),
            'can_edit' => Order_rules::can_edit($status) && isset($this->locations[(int) $order['location_id']]),
            'can_cancel' => Order_rules::is_live($status),
            'can_suppliers' => Grants::has_module($this->db, $this->person_id, 'suppliers'),
            'can_config' => Grants::has_module($this->db, $this->person_id, 'config'),
            // the Receivings screen has a receiving in progress: filling it from the order replaces it, so ask first
            'replaces' => Receivings_state::has_lines(isset($_SESSION['rpos_recv']) && is_string($_SESSION['rpos_recv']) ? $_SESSION['rpos_recv'] : null),
            'receivings' => $orders->receivings($id),
            'when' => fn (?string $time): string => $this->when($time),
            'who' => fn (?int $person_id): string => $this->person_name((int) $person_id),
            'shop' => $this->shop(),
            'show_location' => count($this->all_locations()) > 1,
            'flash' => $this->take_flash(),
        ]);
    }

    /** Email supplier: sent and recorded, or plainly why not (no address, email not set up); the page again */
    public function email(): void
    {
        $this->open(true);
        $order = $this->order_or_404();
        if (!$this->show_prices()) {
            $this->toast('danger', Lang::line('rpos_orders_email_needs_prices'));

            return;
        }
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        [$sent, $key, $args] = Order_mail::deliver(Sales_mail::from_settings(), $this->orders(), $order, $this->orders()->lines((int) $order['order_id']), $this->shop(), $this->display(), $this->person_id, $now);
        if (!$sent) {
            $this->toast('danger', Lang::line($key, ...$args));

            return;
        }
        $_SESSION[self::FLASH] = ['success', Lang::line($key, ...$args)];
        $this->go(rpos_url('orders/show/' . (int) $order['order_id']));
    }

    /** The email as it would go, in the browser, sent to no one (as Sales::email_preview, #79) */
    public function email_preview(): void
    {
        $this->open();
        $order = $this->order_or_404();
        if (!$this->show_prices()) {
            http_response_code(403);
            echo rpos_t('rpos_orders_email_needs_prices');

            return;
        }
        [$to, $subject, $html] = Order_mail::compose($order, $this->orders()->lines((int) $order['order_id']), $this->shop(), $this->display());
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        Lang::load('rpos_sales');
        $banner = '<div style="font:13px/1.5 system-ui,Arial,sans-serif;padding:10px 16px;background:#fef3c7;color:#78350f;border-bottom:1px solid #fcd34d">'
            . '<b>' . rpos_e(Lang::line('rpos_sales_email_preview')) . '</b> · ' . rpos_e(Lang::line('rpos_sales_email_preview_to', $to !== '' ? $to : '—')) . '<br>'
            . rpos_e(Lang::line('rpos_sales_email_preview_subject', $subject)) . '</div>';
        echo preg_replace('/<body([^>]*)>/', '<body$1>' . $banner, $html, 1);
    }

    public function cancel(): void
    {
        $this->open(true);
        $order = $this->order_or_404();
        $number = Order_rules::number((int) $order['order_id']);
        if (!$this->orders()->cancel((int) $order['order_id'], $this->person_id, (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'))) {
            $this->toast('danger', Lang::line('rpos_orders_not_live', $number));

            return;
        }
        $_SESSION[self::FLASH] = ['success', Lang::line('rpos_orders_cancelled', $number)];
        $this->go(rpos_url('orders/show/' . (int) $order['order_id']));
    }

    // =========================================================================================================
    // Start from Low stock (#78)
    // =========================================================================================================

    public function low_stock(): void
    {
        $this->open();
        $settings = $this->suggest_settings($_GET);
        $this->page('low_stock', Lang::line('rpos_orders_low_stock_title'), $this->suggest_data($settings, $_GET) + [
            'locations' => $this->locations,
            'windows' => array_combine(array_map('strval', Order_rules::WINDOWS), array_map(static fn (int $d): string => Lang::line('rpos_orders_window_days', (string) $d), Order_rules::WINDOWS)),
            'supplier_choices' => ['' => Lang::line('rpos_orders_each_supplier')] + array_map('strval', (new Order_suggest($this->db))->live_suppliers()),
            'flash' => $this->take_flash(),
        ]);
    }

    public function low_stock_rows(): void
    {
        $this->open();
        echo $this->render('low_stock_rows', $this->suggest_data($this->suggest_settings($_GET), $_GET));
    }

    /**
     * The ticked lines as orders: one per supplier (each item's own, the one chosen for items without one, or the one
     * supplier chosen for all), at the packs typed (more than 0), at the item's cost, each line keeping the figures it
     * was suggested from. The suggestion is worked out again here, so only stocked items that still need ordering are
     * taken; anything left out is said.
     */
    public function create(): void
    {
        $this->open(true);
        $settings = $this->suggest_settings($_POST);
        $rows = [];
        foreach ($this->suggest_rows($settings) as $row) {
            $rows[$row['item_id']] = $row;
        }
        $live = (new Order_suggest($this->db))->live_suppliers();
        $fallback = (int) ($_POST['none_supplier'] ?? 0);
        $picked = is_array($_POST['pick'] ?? null) ? $_POST['pick'] : [];
        $packs = is_array($_POST['packs'] ?? null) ? $_POST['packs'] : [];
        // the ticked lines of every page (#119; public/js/rpos-orders.js keeps them for the tab): one field, so a long
        // list never meets PHP's max_input_vars; each line is checked below as a page's own ticks are
        $all = Order_rules::ticked(is_string($_POST['ticked'] ?? null) ? $_POST['ticked'] : '');
        if ($all !== null) {
            [$picked, $packs] = [array_map('strval', array_keys($all['lines'])), $all['lines']];
            if ($all['none'] !== null) {
                $fallback = $all['none'];
            }
        }
        $picked = array_values(array_unique($picked));
        $by_supplier = [];
        $skipped = [];
        $no_supplier = false;
        foreach ($picked as $value) {
            $item_id = is_string($value) && ctype_digit($value) ? (int) $value : 0;
            if (!isset($rows[$item_id])) {
                continue;
            }
            $row = $rows[$item_id];
            $typed = Num::parse_text(trim(is_string($packs[$item_id] ?? null) ? $packs[$item_id] : ''));
            if ($typed === null || $typed->sign() <= 0 || $typed->gt(Order_rules::MAX_PACKS)) {
                $skipped[] = $row['name'];
                continue;
            }
            $supplier = $settings['supplier'] > 0 ? $settings['supplier'] : ($row['supplier_id'] > 0 ? $row['supplier_id'] : $fallback);
            if (!isset($live[$supplier])) {
                $no_supplier = true;
                continue;
            }
            $by_supplier[$supplier][] = ['item_id' => $item_id, 'quantity' => $typed->to_scaled(3), 'receiving_quantity' => $row['basis']['pack'],
                'cost_price' => $row['cost_price'], 'basis' => $row['basis']];
        }
        if ($by_supplier === []) {
            $this->toast('danger', Lang::line($no_supplier ? 'rpos_orders_pick_supplier' : 'rpos_orders_nothing_ticked'));

            return;
        }
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $made = [];
        try {
            $this->db->transaction(function () use ($by_supplier, $settings, $now, &$made): void {
                foreach ($by_supplier as $supplier => $lines) {
                    $made[] = $this->orders()->create(['supplier_id' => $supplier, 'location_id' => $settings['location'], 'employee_id' => $this->person_id,
                        'comment' => '', 'source' => 'low_stock'], $lines, $now);
                }
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos orders/create: ' . $e->getMessage());
            $this->toast('danger', Lang::line('rpos_orders_save_failed'));

            return;
        }
        $numbers = implode(', ', array_map([Order_rules::class, 'number'], $made));
        $message = Lang::line(count($made) === 1 ? 'rpos_orders_saved' : 'rpos_orders_saved_many', $numbers);
        if ($skipped !== []) {
            $message .= ' ' . Lang::line('rpos_orders_skipped', implode(', ', $skipped));
        }
        if ($no_supplier) {
            $message .= ' ' . Lang::line('rpos_orders_skipped_no_supplier');
        }
        $_SESSION[self::FLASH] = ['success', $message];
        $this->go(rpos_url(count($made) === 1 ? 'orders/show/' . $made[0] : 'orders'));
    }

    /**
     * The settings of a Low stock screen request: a location the person may receive at, a window offered, lead time
     * and cover (the shop's settings unless typed), the supplier (0: each item's own)
     * @return array{location: int, window: int, lead: int, cover: int, supplier: int}
     */
    private function suggest_settings(array $source): array
    {
        $location = (int) (is_string($source['location'] ?? null) ? $source['location'] : 0);
        $supplier = is_string($source['supplier'] ?? null) && ctype_digit($source['supplier']) ? (int) $source['supplier'] : 0;

        return [
            'location' => isset($this->locations[$location]) ? $location : (int) array_key_first($this->locations),
            'window' => Order_rules::window($source['window'] ?? null),
            'lead' => Order_rules::typed_days($source['lead'] ?? null, Order_rules::days(AppConfig::get('rpos_order_lead_days', ''), Order_rules::LEAD_DAYS)),
            'cover' => Order_rules::typed_days($source['cover'] ?? null, Order_rules::days(AppConfig::get('rpos_order_cover_days', ''), Order_rules::COVER_DAYS)),
            'supplier' => $supplier,
        ];
    }

    private function suggest_rows(array $settings): array
    {
        return (new Order_suggest($this->db))->rows($settings['location'], $settings['window'], $settings['lead'], $settings['cover'], new DateTimeImmutable('now'));
    }

    /**
     * The Low stock lines for the view, in groups: one per supplier (each item's own; those without one last, to give
     * a supplier), or one group for the supplier chosen, its own items ticked first, then the ones without a supplier
     * (ticked), then other suppliers' (not ticked). A page at a time (owner, 2026-10-25: "sge", #119): the same lines
     * in the same order, the page's ($page: offset, limit; the shop's lines per page) under their groups' headings.
     */
    private function suggest_data(array $settings, array $page = []): array
    {
        $rows = $this->suggest_rows($settings);
        $live = (new Order_suggest($this->db))->live_suppliers();
        $chosen = isset($live[$settings['supplier']]) ? $settings['supplier'] : 0;
        $settings['supplier'] = $chosen;
        $display = $this->display();
        $show_prices = $this->show_prices();
        $groups = [];
        foreach ($rows as $row) {
            $b = $row['basis'];
            $line = [
                'item_id' => $row['item_id'],
                'name' => $row['name'],
                'number' => $row['item_number'],
                'own_supplier' => $row['supplier_name'],
                'sold' => Order_suggest::qty($b['sold']),
                'stock' => Order_suggest::qty($b['stock']),
                'on_order' => Order_suggest::qty($b['on_order']),
                'reorder' => Order_suggest::qty($b['reorder']),
                'packs' => (string) $b['packs'],
                'pack' => $b['pack'] === 1000 ? '' : Order_rules::quantity_text($b['pack']),
                'cost' => $show_prices ? $display->currency(Num::scaled(Order_store::total([['quantity' => $b['packs'] * 1000, 'receiving_quantity' => $b['pack'], 'cost_price' => $row['cost_price']]]), 2)) : '',
                'cost_raw' => Order_store::total([['quantity' => $b['packs'] * 1000, 'receiving_quantity' => $b['pack'], 'cost_price' => $row['cost_price']]]),
                'reason' => Order_suggest::reason($b),
                'ticked' => $chosen === 0 || $row['supplier_id'] === $chosen || $row['supplier_id'] === 0,
                'rank' => $chosen === 0 ? 0 : ($row['supplier_id'] === $chosen ? 0 : ($row['supplier_id'] === 0 ? 1 : 2)),
            ];
            $key = $chosen > 0 ? $chosen : $row['supplier_id'];
            $groups[$key] ??= ['supplier_id' => $key, 'name' => $key > 0 ? ($live[$key] ?? '') : '', 'lines' => [], 'total' => 0];
            $groups[$key]['lines'][] = $line;
            $groups[$key]['total'] += $line['cost_raw'];
        }
        foreach ($groups as &$group) {
            usort($group['lines'], static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
        }
        unset($group);
        // the page: the lines in that order, offset .. offset + limit, each under its group (a group the page cuts shows
        // the page's part of it and its total)
        $state = Table_query::clamp([
            'limit' => Table_query::limit($page['limit'] ?? null, (int) AppConfig::get('lines_per_page', '25')),
            'offset' => max(0, (int) (is_scalar($page['offset'] ?? null) ? $page['offset'] : 0)),
            'page' => 1,
        ], count($rows));
        $suppliers_all = count(array_filter($groups, static fn (array $g): bool => $g['supplier_id'] > 0));
        $paged = Order_suggest::page(array_values($groups), (int) $state['offset'], (int) $state['limit']);
        foreach ($paged as &$group) {
            $group['total'] = $show_prices ? $display->currency(Num::scaled($group['total'], 2)) : '';
        }
        unset($group);
        // every line's tick and quantity as suggested, for the ticks kept across pages (#119, rpos-orders.js), and the
        // settings they belong to (another setting, another list)
        $all = [];
        foreach ($groups as $group) {
            foreach ($group['lines'] as $line) {
                $all[] = [(int) $line['item_id'], $line['ticked'] ? 1 : 0, (string) $line['packs']];
            }
        }
        $ticks_key = implode('-', [$settings['location'], $settings['window'], $settings['lead'], $settings['cover'], $settings['supplier']]);
        $pager = Table_list::pager($state, count($rows), static fn (int $offset, string $limit = ''): string => ' href="#" hx-get="' . rpos_e(rpos_url('orders/low_stock_rows')) . '"'
            . ' hx-include="#rpos-suggest-settings" hx-target="#rpos-suggest-rows" hx-swap="innerHTML" hx-indicator="#rpos-suggest-rows"'
            . ' hx-vals="' . rpos_e((string) json_encode(['offset' => (string) $offset, 'limit' => $limit !== '' ? $limit : (string) $state['limit']])) . '"');

        return [
            'settings' => $settings,
            'groups' => $paged,
            'supplier_count' => $suppliers_all,
            'pager' => $pager,
            'pages' => (int) ceil(count($rows) / max(1, (int) $state['limit'])),
            'all_lines' => $all,
            'ticks_key' => $ticks_key,
            'count' => count($rows),
            'show_prices' => $show_prices,
            'suppliers' => $live,
            'show_locations' => count($this->locations) > 1,
        ];
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /**
     * Every request: the Receivings module grant and not linked mode (Order_rules::refusal; modules/guard refuses linked
     * mode first), the shop's own file, a location the person may receive at; a POST for a write. Loads the wording.
     */
    private function open(bool $write = false): void
    {
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $this->db = new Db();
        foreach (['common', 'error', 'bootstrap_tables', 'datepicker', 'rpos_table', 'receivings', 'rpos_receivings', 'items', 'suppliers', 'sales', 'employees', 'rpos_orders'] as $file) {
            Lang::load($file);
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        $refusal = Order_rules::refusal($this->db, $this->person_id, Guard::linked());
        if ($refusal !== null) {
            $this->refuse(403, $refusal === 'error_no_permission_module' ? \Radiance\Refusal::no_permission(Lang::line('module_receivings'), $this->db, $this->person_id) : Lang::line($refusal));
        }
        if ($this->db->driver() !== 'sqlite') {
            $this->refuse(503, Lang::line('rpos_receivings_needs_sqlite'));
        }
        $this->locations = (new Receivings_store($this->db))->locations($this->person_id);
        if ($this->locations === []) {
            $this->refuse(403, Lang::line('rpos_receivings_no_location'));
        }
    }

    /** The page in the Radiance layout, with the Receivings menu item marked as the one open */
    private function page(string $view, string $title, array $data): void
    {
        $this->templates->radiance($data + [
            'title' => $title,
            'view_module' => 'orders',
            'view_file' => $view,
            'menu_module' => 'receivings',
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** The order of the address, for one of the person's locations; else a 404 */
    private function order_or_404(): array
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $order = ctype_digit($segment) && (int) $segment > 0 ? $this->orders()->order((int) $segment) : null;
        if ($order === null || !isset($this->locations[(int) $order['location_id']])) {
            http_response_code(404);
            if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
                $this->toast('danger', Lang::line('rpos_orders_not_found'));
                exit;
            }
            $this->page('not_found', Lang::line('rpos_orders_title'), []);
            exit;
        }

        return $order;
    }

    private function list(array $get): Table_list
    {
        $L = static fn (string $key): string => Lang::line($key);
        $display = $this->display();
        $show_prices = $this->show_prices();
        $columns = [
            'order_id' => ['title' => $L('rpos_orders_number'), 'value' => static fn (array $r): string => '<a href="' . rpos_e(rpos_url('orders/show/' . (int) $r['order_id'])) . '">' . rpos_e(Order_rules::number((int) $r['order_id'])) . '</a>'],
            'created_at' => ['title' => $L('rpos_orders_date'), 'value' => fn (array $r): string => rpos_e($this->when((string) $r['created_at'], false))],
            'supplier_name' => ['title' => $L('suppliers_supplier'), 'value' => static fn (array $r): string => rpos_e(trim((string) $r['company_name']) !== '' ? (string) $r['company_name'] : trim($r['supplier_first_name'] . ' ' . $r['supplier_last_name']))],
        ];
        if (count($this->locations) > 1) {
            $columns['location_name'] = ['title' => $L('rpos_orders_location'), 'field' => 'location_name'];
        }
        $columns['line_count'] = ['title' => $L('rpos_orders_items'), 'field' => 'line_count', 'sortable' => false];
        if ($show_prices) {
            $columns['total'] = ['title' => $L('rpos_orders_total'), 'value' => static fn (array $r): string => rpos_e($display->currency(Num::scaled(intdiv((int) $r['total_raw'] + 500000, 1000000), 2)))];
        }
        $columns['status'] = ['title' => $L('rpos_orders_status'), 'value' => static fn (array $r): string => self::badge((string) $r['status'])];
        $columns['sent_at'] = ['title' => $L('rpos_orders_emailed'), 'value' => fn (array $r): string => $r['sent_at'] === null ? '<span class="rpos-orders-none">—</span>' : rpos_e($this->when((string) $r['sent_at'], false))];
        $columns['open'] = ['title' => '', 'card' => 'open', 'value' => static fn (array $r): string => '<a class="rpos-orders-open" href="' . rpos_e(rpos_url('orders/show/' . (int) $r['order_id'])) . '" title="' . rpos_t('rpos_orders_open_order') . '" aria-label="' . rpos_t('rpos_orders_open_order') . '"><span class="glyphicon glyphicon-eye-open"></span></a>'];

        return $this->table->define([
            'id' => 'orders',
            'url' => rpos_url('orders/search'),
            'export_name' => 'orders',
            'query' => $this->table->query(Order_store::list_spec(array_keys($this->locations), $this->chosen_statuses($get))),
            'key' => 'order_id',
            'page_size' => (int) AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('rpos_orders_none_yet'),
            // #156: narrowed by a status: "Nothing matches" and the way back (a search is seen by the list itself)
            'filtered' => $this->chosen_statuses($get) !== [],
            'selectable' => false,
            'columns' => $columns,
        ]);
    }

    /** A status as its coloured label */
    public static function badge(string $status): string
    {
        return '<span class="rpos-order-status rpos-order-status-' . rpos_e($status) . '">' . rpos_e(Lang::line('rpos_orders_status_' . $status)) . '</span>';
    }

    /** @return array<string, string> status => its name, in the list's order */
    private function status_labels(): array
    {
        $out = [];
        foreach (Order_rules::STATUSES as $status) {
            $out[$status] = Lang::line('rpos_orders_status_' . $status);
        }

        return $out;
    }

    /** @return list<string> the statuses ticked in the toolbar (none: every status) */
    private function chosen_statuses(array $get): array
    {
        $chosen = is_array($get['status'] ?? null) ? array_filter($get['status'], 'is_string') : [];

        return array_values(array_intersect(Order_rules::STATUSES, $chosen));
    }

    private function orders(): Order_store
    {
        return new Order_store($this->db);
    }

    private function show_prices(): bool
    {
        return Grants::has($this->db, $this->person_id, 'receivings_change_price');
    }

    private function display(): Display
    {
        if ($this->display === null) {
            $config = [];
            foreach (['currency_decimals', 'tax_decimals', 'cash_decimals', 'quantity_decimals', 'currency_symbol', 'thousands_separator', 'tax_included', 'number_locale'] as $key) {
                $config[$key] = AppConfig::get($key, $key === 'currency_symbol' ? '₱' : ($key === 'thousands_separator' ? '1' : ''));
            }
            $this->display = new Display(new Shop($config));
        }

        return $this->display;
    }

    /** The shop as the order's page and its email show it */
    private function shop(): array
    {
        return [
            'company' => AppConfig::get('company'),
            'logo' => AppConfig::get('company_logo'),
            'address' => AppConfig::get('address'),
            'phone' => AppConfig::get('phone'),
            'email' => AppConfig::get('email'),
            'dateformat' => AppConfig::get('dateformat', 'm/d/Y') ?: 'm/d/Y',
            'show_location' => count($this->all_locations()) > 1,
        ];
    }

    /** @return array<int, string> the shop's locations, not deleted */
    private function all_locations(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0') as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** A stored time in the shop's date (and time) format, '' for none */
    private function when(?string $time, bool $with_time = true): string
    {
        if ($time === null || $time === '') {
            return '';
        }
        $stamp = strtotime($time);
        $format = AppConfig::get('dateformat', 'm/d/Y') ?: 'm/d/Y';

        return $stamp === false ? $time : date($with_time ? $format . ' ' . (AppConfig::get('timeformat', 'h:i:s A') ?: 'h:i:s A') : $format, $stamp);
    }

    private function person_name(int $person_id): string
    {
        $row = $person_id > 0 ? $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $person_id]) : null;

        return $row === null ? '' : trim($row['first_name'] . ' ' . $row['last_name']);
    }

    /** @return array{0: string, 1: string}|null the message the last write left for this page */
    private function take_flash(): ?array
    {
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);

        return is_array($flash) && count($flash) === 2 ? [(string) $flash[0], (string) $flash[1]] : null;
    }

    /** A view of this module as HTML */
    private function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    /** To another page: HX-Redirect for HTMX, else a redirect */
    private function go(string $url): void
    {
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON: a header is read as Latin-1 */
    private function toast(string $type, string $message): void
    {
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => $type, 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
    }

    private function refuse(int $code, string $message): never
    {
        http_response_code($code);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->toast('danger', $message);
            exit;
        }
        $this->templates->radiance(['title' => Lang::line('rpos_orders_title'), 'view_module' => 'orders', 'view_file' => 'refused', 'message' => $message, 'menu_module' => 'receivings']);
        exit;
    }
}

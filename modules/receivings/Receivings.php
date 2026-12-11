<?php
require_once __DIR__ . '/Receivings_rules.php';
require_once __DIR__ . '/Receivings_state.php';
require_once __DIR__ . '/Receivings_store.php';
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/../sales/Code128.php';
require_once __DIR__ . '/../orders/lib/Order_store.php';
require_once __DIR__ . '/../receiving_drafts/lib/Dr_links.php';
require_once __DIR__ . '/../guard/Guard.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;
use Radiance\Pos\Schema;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/**
 * Receivings (stock in): the money engine (core/Pos Receiving) behind the
 * receiving screen, on the shop's SQLite file (SqliteStore).
 *
 *   GET  receivings                        the receiving screen (Receive / Return / Requisition between locations)
 *   POST receivings/<action>               every action, sent by HTMX; answers the screen again (partial)
 *   GET  receivings/stock_item_search?item=     stocked items and kits (typed, 300 ms debounce)
 *   GET  receivings/supplier_search?supplier=   suppliers (companies, agencies, names)
 *   POST receivings/complete               Finish: one transaction (the receiving, its lines, the stock, the item
 *                                          prices, the attribute links, the notices); the receipt opens by HX-Redirect
 *   POST receivings/requisition_complete   Finish in a requisition: the stock moves from source to destination
 *   GET  receivings/receipt/<id>           the receipt (just finished: print after sale; later: a reprint), and below
 *                                          it the receiving's DR (#205: its pages, lines and draft; Attach its DR)
 *   GET  receivings/edit/<id>, POST receivings/save/<id>, POST receivings/delete   the Edit dialog (receivings_edit,
 *                                          #199: the owner and admins; its date locked after 24 hours)
 *   Orders to suppliers (modules/orders, #77): the "Order" mode makes one (the cart, its supplier and location,
 *   saved by POST receivings/save_order as an order: no stock, cost, SRP or notice changes);
 *   POST receivings/from_order/<id>        the order's still-to-come quantities into Receive mode: Finish receives as
 *                                          always and notes on the order what came (Order_store::record_receipt)
 *   POST receivings/edit_order/<id>        an open order back into Order mode; Save order changes that order
 *   POST receivings/unlink_order           the screen no longer fills that order
 *
 * The receiving lives in $_SESSION between requests (Receivings_state, as text). Cost and SRP come from the engine:
 * a posted price is used only with receivings_change_price and the items module, outside a requisition (C-017; the
 * server checks it, C-111). Nothing is cut to fit: a text longer than its column is refused.
 */
class Receivings extends Trongate
{
    private const SESSION = 'rpos_recv';
    private const RECEIPT = 'rpos_recv_receipt';
    private const FLASH = 'rpos_recv_flash';
    private const PRINT_AFTER = 'rpos_recv_print_after_sale';
    /** The order the screen fills (Receive mode: receiving it; Order mode: changing it), its id; none when unset */
    private const ORDER = 'rpos_recv_order';

    private Db $db;
    private SqliteStore $store;
    private Receiving $receiving;
    private Receivings_store $data;
    private int $person_id = 0;
    /** @var array<int, string> the person's receivings locations */
    private array $locations = [];
    private ?Display $display = null;

    // =========================================================================================================
    // Pages
    // =========================================================================================================

    public function index(): void
    {
        $this->open();
        $page = $this->receiving->index();
        if (isset($_SESSION[self::FLASH]) && is_array($_SESSION[self::FLASH])) {
            $page = $_SESSION[self::FLASH] + $page;
            unset($_SESSION[self::FLASH]);
        }
        $this->save_state();
        $this->templates->radiance([
            'title' => Lang::line('receivings_register'),
            'view_module' => 'receivings',
            'view_file' => 'register_page',
            'register_html' => $this->register_html($page),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** Receivings::stock_item_search(): stocked items by name, then by item number (unique), then kits */
    public function stock_item_search(): void
    {
        $this->open(false);
        $term = trim($this->get('item'));
        $suggestions = $term === '' ? [] : array_merge($this->item_suggestions($term), $this->kit_suggestions($term));
        $this->partial('suggestions', ['suggestions' => array_slice($suggestions, 0, 25), 'target' => 'item', 'term' => $term]);
    }

    /** suppliers/suggest (Supplier::get_search_suggestions, unique): companies, agencies, then names */
    public function supplier_search(): void
    {
        $this->open(false);
        $term = trim($this->get('supplier'));
        $this->partial('suggestions', ['suggestions' => $this->supplier_suggestions($term), 'target' => 'supplier', 'term' => $term]);
    }

    /**
     * The receipt of a receiving: right after Finish the page the engine returned (with the amount tendered and the
     * change; printed at once with "Print After Sale"), else a reprint of the saved receiving
     */
    public function receipt(): void
    {
        $this->open();
        $receiving_id = $this->url_id() ?? 0;
        $row = $receiving_id > 0 ? $this->mine($receiving_id) : null;
        if ($row === null) {
            $this->not_found();

            return;
        }
        $fresh = $this->fresh_receipt($receiving_id);
        if ($fresh !== null) {
            $page = $fresh['page'];
            $time = $fresh['time'];
            $print = !empty($fresh['print_after_sale']) && empty($fresh['shown']);
            $fresh['shown'] = true;
            $_SESSION[self::RECEIPT] = serialize($fresh);
        } else {
            $page = $this->receiving->receipt($receiving_id) ?? [];
            $time = (string) $row['receiving_time'];
            $print = false;
        }
        $this->templates->radiance([
            'title' => Lang::line('receivings_receipt'),
            'view_module' => 'receivings',
            'view_file' => 'receipt',
            'receipt' => $this->receipt_data($page, $row, $time, $fresh !== null, $print),
            // the receiving's DR (#205): the next step after Finish is attaching it (no longer filing it in Supplier papers)
            'dr_panel' => $this->dr_panel($receiving_id),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /**
     * The receipt's DR panel (#205, modules/receiving_drafts/views/dr_panel.php): every DR linked to the receiving
     * (Dr_links), whether this person may attach one (Dr_links::may_attach; never while the shop is linked to Radiance
     * Store), the message an attach left. A DR that cannot be read is said, never a broken receipt.
     * @return array{receiving_id: int, links: list<array>, can_attach: bool, attach_url: string, flash: ?array, error: bool}
     */
    private function dr_panel(int $receiving_id): array
    {
        Lang::load('rpos_drafts');
        $flash = $_SESSION[Dr_links::FLASH] ?? null;
        unset($_SESSION[Dr_links::FLASH]);
        $out = ['receiving_id' => $receiving_id, 'links' => [], 'can_attach' => false, 'attach_url' => rpos_url('receiving_drafts/attach/' . $receiving_id),
            'flash' => is_array($flash) ? $flash : null, 'error' => false];
        try {
            $links = new Dr_links($this->db);
            $out['links'] = $links->for_receiving($receiving_id);
            $receiving = $links->ready() ? $links->receiving($receiving_id) : null;
            $out['can_attach'] = $receiving !== null && !Guard::linked() && $links->may_attach($this->person_id, $receiving, new DateTimeImmutable('now'));
        } catch (\Throwable $e) {
            error_log('radiance-pos receivings/receipt: the DR panel was not read: ' . $e->getMessage());
            $out['error'] = true;
        }

        return $out;
    }

    // =========================================================================================================
    // Screen actions (POST, HTMX)
    // =========================================================================================================

    /**
     * Receivings::change_mode(): the mode when the source and destination sent are the current ones (the reference is
     * cleared), else the source and destination. Only what the screen offers is taken: a mode in the list, a source
     * and a destination among the person's locations (never any mode or any destination).
     */
    public function change_mode(): void
    {
        $this->act(function (): array {
            $source = (int) $this->post('stock_source');
            $destination = (int) $this->post('stock_destination');
            if (($source === 0 || $source === $this->receiving->location) && ($destination === 0 || $destination === $this->receiving->destination)) {
                $mode = $this->post('mode');
                $mode = isset($this->modes()[$mode]) ? $mode : $this->receiving->get_mode();
                if ($mode !== $this->receiving->get_mode()) {
                    // the order the screen filled belongs to the mode it was filled for
                    unset($_SESSION[self::ORDER]);
                }

                return $this->receiving->change_mode($mode);
            }
            if (isset($this->locations[$source])) {
                $this->receiving->location = $source;
                $this->receiving->destination = isset($this->locations[$destination]) ? $destination : (int) array_key_first($this->locations);
            }

            return $this->receiving->index();
        });
    }

    public function add(): void
    {
        $this->act(fn () => $this->receiving->add(trim($this->post('item'))));
    }

    /**
     * Receivings::edit_item(): what the line's form sends. What the screen did not offer to change is what the line
     * already has: cost and SRP without the grants or in a requisition (never what a hidden field
     * posts), the description unless the item allows another, the serial number and the
     * expiry date unless the item is serialized, a pack that is not one of the line's choices.
     */
    public function edit_item(): void
    {
        $this->act(function (): array {
            $key = $this->url_id() ?? 0;
            $line = $this->receiving->cart[$key] ?? null;
            if ($line === null) {
                return $this->receiving->index();
            }
            $item = $this->data->item((int) $line['item_id']) ?? [];
            $serialized = (int) ($item['is_serialized'] ?? 0) === 1;
            $post = [
                'quantity' => $this->post('quantity'),
                'cost' => $this->can_change_price() ? $this->post('cost') : $line['cost']->text(),
                // an order has no SRP box: the line keeps the item's (an order never changes it)
                'srp' => $this->can_change_price() && $this->receiving->get_mode() !== 'order' ? $this->post('srp') : $line['srp']->text(),
                // no alternate description any more (owner, 2026-11-08): the line keeps its own
                'description' => $line['description'],
                'serialnumber' => $serialized ? trim($this->post('serialnumber')) : '',
                'exp_date' => $serialized ? Receivings_rules::picked_date($this->post('exp_date'), $this->dateformat()) : '',
            ];
            $choices = Receivings_rules::pack_choices(Schema::num('items', 'receiving_quantity', $item['receiving_quantity'] ?? null), $line['receiving_quantity'], fn (Num $n): string => $this->display()->quantity($n));
            $pack = Num::parse_text(trim($this->post('receiving_quantity')));
            $post['receiving_quantity'] = $pack !== null && isset($choices[$pack->text()]) ? $pack->text() : $line['receiving_quantity']->text();
            foreach ([['description', Receivings_rules::MAX_DESCRIPTION, 'sales_description_abbrv'], ['serialnumber', Receivings_rules::MAX_SERIAL, 'receivings_serial_abbrv']] as [$field, $max, $label]) {
                if (Receivings_rules::too_long($post[$field], $max)) {
                    $page = $this->receiving->index();
                    $page['error'] = Lang::line('rpos_receivings_too_long', Lang::line($label), (string) $max);

                    return $page;
                }
            }

            return $this->receiving->edit_item($key, $post);
        });
    }

    public function delete_item(): void
    {
        $this->act(fn () => $this->receiving->delete_item($this->url_id() ?? 0));
    }

    public function select_supplier(): void
    {
        $this->act(fn () => $this->receiving->select_supplier(trim($this->post('supplier'))));
    }

    /** Receivings::remove_supplier(): the supplier and the reference go */
    public function remove_supplier(): void
    {
        $this->act(function (): array {
            $this->receiving->reference = null;
            $this->receiving->supplier_id = -1;

            return $this->receiving->index();
        });
    }

    public function set_comment(): void
    {
        $this->quiet(function (): void {
            $this->receiving->comment = $this->post('comment');
        });
    }

    public function set_reference(): void
    {
        $this->quiet(function (): void {
            $this->receiving->reference = $this->post('recv_reference');
        });
    }

    public function set_print_after_sale(): void
    {
        $this->quiet(function (): void {
            $_SESSION[self::PRINT_AFTER] = $this->post('recv_print_after_sale') === 'true' ? 'true' : 'false';
        });
    }

    public function cancel_receiving(): void
    {
        $this->act(function (): array {
            $this->clear();

            return $this->receiving->index();
        });
    }

    /** Receivings::complete(): Finish (in a requisition, the requisition's Finish) */
    public function complete(): void
    {
        $this->finish(false);
    }

    /** Receivings::requisition_complete(): the cart moves from the stock source to the destination */
    public function requisition_complete(): void
    {
        $this->finish(true);
    }

    // =========================================================================================================
    // Orders to suppliers (modules/orders, owner 2026-10-25: "Order mode in Receivings (Recommended)", #77)
    // =========================================================================================================

    /**
     * Order mode's Save order: the cart becomes an order to its supplier for the stock source, with the note typed
     * (or, when the screen was filling an open order, that order changes). Only the order tables are written: no
     * stock, cost, SRP, inventory row or notice. The cart must be the one on screen, have a supplier, and every
     * quantity must be more than 0. Saved, the order's page opens.
     */
    public function save_order(): void
    {
        $this->require_post();
        $this->open();
        if ($this->receiving->get_mode() !== 'order' || !hash_equals($this->version(), $this->post('cart_version')) || $this->receiving->cart === []) {
            $this->respond($this->receiving->index());

            return;
        }
        if (array_key_exists('comment', $_POST)) {
            $this->receiving->comment = $this->post('comment');
        }
        $error = null;
        if ($this->receiving->supplier_id === -1 || $this->data->supplier($this->receiving->supplier_id) === null) {
            $error = Lang::line('rpos_orders_need_supplier');
        } elseif (mb_strlen($this->receiving->comment, 'UTF-8') > Order_rules::MAX_COMMENT) {
            $error = Lang::line('rpos_receivings_too_long', Lang::line('rpos_orders_note'), (string) Order_rules::MAX_COMMENT);
        }
        foreach ($this->receiving->cart as $line) {
            if ($line['quantity']->sign() <= 0 || $line['quantity']->gt(Order_rules::MAX_PACKS)) {
                $error ??= Lang::line('rpos_orders_need_quantity', (string) ($this->data->item((int) $line['item_id'])['name'] ?? $line['item_id']), (string) Order_rules::MAX_PACKS);
            }
        }
        $lines = Order_rules::lines_from_cart($this->receiving->cart);
        if ($error !== null) {
            $page = $this->receiving->index();
            $page['error'] = $error;
            $this->save_state();
            $this->respond($page);

            return;
        }
        $orders = new Order_store($this->db);
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $order = ['supplier_id' => $this->receiving->supplier_id, 'location_id' => $this->receiving->location, 'employee_id' => $this->person_id, 'comment' => $this->receiving->comment];
        $editing = $this->linked_order();
        try {
            if ($editing !== null) {
                $id = (int) $editing['order_id'];
                if (!$orders->replace($id, $order, $lines, $now)) {
                    throw new RuntimeException('PO ' . $id . ' is no longer open');
                }
            } else {
                $id = $orders->create($order, $lines, $now);
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos receivings/save_order: ' . $e->getMessage());
            $page = $this->receiving->index();
            $page['error'] = Lang::line($editing !== null ? 'rpos_orders_not_open' : 'rpos_orders_save_failed', Order_rules::number((int) ($editing['order_id'] ?? 0)));
            $this->save_state();
            $this->respond($page);

            return;
        }
        $this->clear();
        $this->save_state();
        $_SESSION[Order_rules::FLASH] = ['success', Lang::line($editing !== null ? 'rpos_orders_updated' : 'rpos_orders_saved', Order_rules::number($id))];
        $this->go(rpos_url('orders/show/' . $id));
    }

    /**
     * An order's still-to-come quantities into Receive mode (the order's page, Receive): its supplier and location,
     * each item once with what has not come yet (whole packs of the order's pack when they divide it, else pieces), at
     * the order's cost for a person who may type a cost (receivings_change_price + Items, C-017), else at the item's.
     * The receiving in progress is replaced (the order's page asks first). Everything stays editable; Finish receives
     * exactly as any receiving, and notes what came on the order.
     */
    public function from_order(): void
    {
        $this->fill_from_order('receive');
    }

    /** An open order back into Order mode to change it (its page, Change): Save order then changes that order */
    public function edit_order(): void
    {
        $this->fill_from_order('order');
    }

    /** The screen stops filling the order (its lines stay on screen) */
    public function unlink_order(): void
    {
        $this->act(function (): array {
            unset($_SESSION[self::ORDER]);

            return $this->receiving->index();
        });
    }

    // =========================================================================================================
    // The Edit dialog (opened from Detailed Receivings): receivings_edit (#199)
    // =========================================================================================================

    public function edit(): void
    {
        $this->open_editor();
        $receiving_id = $this->url_id();
        $row = $receiving_id === null ? null : $this->mine($receiving_id);
        if ($row === null) {
            http_response_code(404);
            echo rpos_t('rpos_receivings_not_found');

            return;
        }
        echo $this->edit_form($row, [], []);
    }

    /** POST receivings/save/<id>: Submit, or the dialog's Delete (rpos_action) */
    public function save(): void
    {
        $this->require_post();
        $this->open_editor();
        $receiving_id = $this->url_id();
        $row = $receiving_id === null ? null : $this->mine($receiving_id);
        if ($row === null) {
            $this->toast('danger', Lang::line('receivings_unsuccessfully_updated'));
            header('HX-Reswap: none');

            return;
        }
        if ($this->post('rpos_action') === 'delete') {
            $this->remove([$receiving_id]);

            return;
        }
        $errors = [];
        $time = Receivings_rules::posted_time($this->post('date'), (string) $row['receiving_time'], $this->dateformat() . ' ' . AppConfig::get('timeformat', 'h:i:s A'));
        if ($time === null) {
            $errors[] = Lang::line('receivings_date_required');
        } elseif ($time !== (string) $row['receiving_time'] && $this->date_locked($row)) {
            // #199: past 24 hours only the owner or an admin moves a receiving's date; nothing else is saved either
            $errors[] = Lang::line('rpos_receivings_date_locked_refused');
        }
        $supplier_id = trim($this->post('supplier_id'));
        if ($supplier_id !== '' && (!ctype_digit($supplier_id) || !$this->data->supplier_exists((int) $supplier_id))) {
            $errors[] = Lang::line('rpos_receivings_supplier_unknown');
        }
        $employee_id = trim($this->post('employee_id'));
        if (!ctype_digit($employee_id) || !$this->data->employee_exists((int) $employee_id)) {
            $errors[] = Lang::line('rpos_receivings_employee_unknown');
        }
        $reference = $this->post('reference');
        if (Receivings_rules::too_long($reference, Receivings_rules::MAX_REFERENCE)) {
            $errors[] = Lang::line('rpos_receivings_too_long', Lang::line('receivings_reference'), (string) Receivings_rules::MAX_REFERENCE);
        }
        if ($errors !== []) {
            echo $this->edit_form($row, $_POST, $errors);

            return;
        }
        try {
            $this->data->update($receiving_id, [
                'receiving_time' => $time,
                'supplier_id' => $supplier_id === '' ? null : (int) $supplier_id,
                'employee_id' => (int) $employee_id,
                'comment' => $this->post('comment'),
                'reference' => $reference !== '' ? $reference : null,
            ]);
        } catch (\Throwable $e) {
            error_log('radiance-pos receivings/save: ' . $e->getMessage());
            echo $this->edit_form($row, $_POST, [Lang::line('receivings_unsuccessfully_updated')]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => Lang::line('receivings_successfully_updated')],
            'rpos-receivings-saved' => ['id' => $receiving_id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** POST receivings/delete: the receiving(s) in ids[] (Receivings::delete) */
    public function delete(): void
    {
        $this->require_post();
        $this->open_editor();
        $ids = [];
        foreach (is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [] as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0 && $this->data->at_locations((int) $id, $this->locations)) {
                $ids[] = (int) $id;
            }
        }
        $this->remove(array_values(array_unique($ids)));
    }

    /** The Edit dialog's supplier box (suppliers/suggest) */
    public function pick_supplier(): void
    {
        $this->open_editor();
        $this->partial('pick', ['suggestions' => $this->supplier_suggestions(trim($this->get('term'))), 'target' => 'supplier']);
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /**
     * Opens the shop: the receivings grant, a receivings location, the engine on the
     * shop's file and the receiving from the session. $state false: a read-only request that never saves it.
     */
    private function open(bool $state = true): void
    {
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $this->db = new Db();
        foreach (['receivings', 'rpos_receivings', 'rpos_orders', 'rpos_papers', 'sales', 'items', 'suppliers', 'employees', 'reports', 'error'] as $file) {
            Lang::load($file);
        }
        if (!Grants::has_module($this->db, $this->person_id, 'receivings')) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_receivings'), $this->db, $this->person_id));
        }
        if ($this->db->driver() !== 'sqlite') {
            $this->refuse(503, Lang::line('rpos_receivings_needs_sqlite'));
        }
        $this->data = new Receivings_store($this->db);
        $this->locations = $this->data->locations($this->person_id);
        if ($this->locations === []) {
            $this->refuse(403, Lang::line('rpos_receivings_no_location'));
        }
        $this->store = new SqliteStore($this->db);
        $this->receiving = new Receiving($this->store, $this->person_id, new DateTimeImmutable('now'));
        Receivings_state::load($this->receiving, isset($_SESSION[self::SESSION]) && is_string($_SESSION[self::SESSION]) ? $_SESSION[self::SESSION] : null);
        // Receiving_lib::get_stock_source / get_stock_destination: the first location the person may receive at
        $first = (int) array_key_first($this->locations);
        if (!isset($this->locations[$this->receiving->location])) {
            $this->receiving->location = $first;
        }
        if (!isset($this->locations[$this->receiving->destination])) {
            $this->receiving->destination = $first;
        }
        if (!isset($this->modes()[$this->receiving->get_mode()])) {
            $this->receiving->mode = 'receive';
        }
        $this->receiving->receive_at = array_keys($this->locations);
    }

    /**
     * The Edit dialog needs "Change or delete receivings" (receivings_edit, #199, migrations/0033: the owner and admins;
     * until 2026-11-01 the receivings report's grant opened it, which the Inventory job holds). Never anyone with
     * Receivings changing or deleting any receiving.
     */
    private function open_editor(): void
    {
        $this->open(false);
        foreach (['common', 'datepicker'] as $file) {
            Lang::load($file);
        }
        if (!$this->can_edit_receivings()) {
            http_response_code(403);
            Lang::load('rpos_people');
            $message = \Radiance\Refusal::no_permission(Lang::line('rpos_people_perm_receivings_edit'), $this->db, $this->person_id);
            if ($this->htmx()) {
                $this->toast('danger', $message);
                header('HX-Reswap: none');
                exit;
            }
            $this->templates->radiance(['title' => Lang::line('receivings_edit_sale'), 'view_module' => 'receivings', 'view_file' => 'refused', 'message' => $message]);
            exit;
        }
    }

    /** A screen action: the engine's page drawn again (the screen partial for HTMX, else back to the page) */
    private function act(callable $action): void
    {
        $this->require_post();
        $this->open();
        $page = $action();
        $this->save_state();
        $this->respond($page);
    }

    /** An action answered with nothing (comment, reference, print after sale) */
    private function quiet(callable $action): void
    {
        $this->require_post();
        $this->open();
        $action();
        $this->save_state();
        http_response_code(204);
    }

    /**
     * Finish: the receiving, its lines, the stock, the item prices (core/Pos Receiving), then the attribute links and
     * the notices, all in one transaction (BEGIN IMMEDIATE: the write lock first). The screen must be the one the
     * person finished from (a line edit sent at the same moment draws it again instead); what the finish form sends
     * (comment, reference, payment, amount tendered) is taken as sent. A failed save keeps the receiving on screen
     * with the message (the cart stays in place).
     */
    private function finish(bool $requisition): void
    {
        $this->require_post();
        $this->open();
        $requisition = $requisition || $this->receiving->get_mode() === 'requisition';
        // an order is saved by save_order, never received from Order mode (a stale form must not move stock)
        if ($this->receiving->get_mode() === 'order' || !hash_equals($this->version(), $this->post('cart_version')) || $this->receiving->cart === []) {
            $this->respond($this->receiving->index());

            return;
        }
        if (array_key_exists('comment', $_POST)) {
            $this->receiving->comment = $this->post('comment');
        }
        if (!$requisition && $this->receiving->get_mode() === 'receive' && array_key_exists('recv_reference', $_POST)) {
            $this->receiving->reference = $this->post('recv_reference');
        }
        if ($this->receiving->reference === '') {
            // no reference typed: none (NULL, also when the box was typed in and emptied again)
            $this->receiving->reference = null;
        }
        if (array_key_exists('recv_print_after_sale', $_POST)) {
            $_SESSION[self::PRINT_AFTER] = in_array($this->post('recv_print_after_sale'), ['1', 'true'], true) ? 'true' : 'false';
        }
        if (Receivings_rules::too_long($this->receiving->reference, Receivings_rules::MAX_REFERENCE)) {
            $page = $this->receiving->index();
            $page['error'] = Lang::line('rpos_receivings_too_long', Lang::line('receivings_reference'), (string) Receivings_rules::MAX_REFERENCE);
            $this->save_state();
            $this->respond($page);

            return;
        }
        foreach ($this->receiving->cart as $line) {
            if (Receivings_rules::too_long($line['description'], Receivings_rules::MAX_DESCRIPTION)) {
                $page = $this->receiving->index();
                $page['error'] = Lang::line('rpos_receivings_line_too_long', (string) ($this->data->item((int) $line['item_id'])['name'] ?? $line['item_id']), (string) Receivings_rules::MAX_DESCRIPTION);
                $this->save_state();
                $this->respond($page);

                return;
            }
        }
        $payment_type = null;
        $tendered = null;
        if (!$requisition) {
            $options = $this->payment_options();
            $payment_type = isset($options[$this->post('payment_type')]) ? $this->post('payment_type') : (string) array_key_first($options);
            $tendered = array_key_exists('amount_tendered', $_POST) ? $this->post('amount_tendered') : null;
        }
        $before = Receivings_state::save($this->receiving);
        $mode = $this->receiving->get_mode();
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        // the order this receiving fills (Receive mode only): what came is noted on it in the same transaction
        $order = $mode === 'receive' ? $this->linked_order() : null;
        try {
            $page = $this->store->transaction(function () use ($requisition, $payment_type, $tendered, $now, $order): array {
                $page = $requisition ? $this->receiving->requisition_complete() : $this->receiving->complete($payment_type, $tendered);
                $id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
                if (($page['view'] ?? '') === 'receivings/receipt' && $id > 0) {
                    $display = $this->display();
                    $notices = Receivings_rules::notices($this->receiving->saved, $id, rpos_url('receivings/receipt/' . $id), fn (Num $n): string => $display->currency($n), $this->data->location_names());
                    $this->data->after_save($id, $this->receiving->saved, $notices, $now);
                    if ($order !== null) {
                        (new Order_store($this->db))->record_receipt((int) $order['order_id'], $id, $this->receiving->saved, $now);
                    }
                }

                return $page;
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos receivings/complete: ' . $e->getMessage());
            $busy = $e instanceof \PDOException && (stripos($e->getMessage(), 'locked') !== false || stripos($e->getMessage(), 'busy') !== false);
            $page = ['error' => Lang::line($busy ? 'rpos_receivings_busy' : 'receivings_transaction_failed')];
        }
        if (($page['view'] ?? '') === 'receivings/receiving') {
            // the requisition refused (source = destination): the cart stays
            $this->save_state();
            $this->respond($page);

            return;
        }
        if (!empty($page['error']) || !empty($page['error_message']) || ($page['receiving_id'] ?? 'RECV -1') === 'RECV -1') {
            Receivings_state::load($this->receiving, $before);
            $shown = $this->receiving->index();
            $shown['error'] = $page['error'] ?? Lang::line('receivings_transaction_failed');
            $this->save_state();
            $this->respond($shown);

            return;
        }
        $this->clear();
        $this->save_state();
        $id = (int) substr((string) $page['receiving_id'], 5);
        $_SESSION[self::RECEIPT] = serialize([
            'id' => $id,
            'page' => $page + ['mode' => $mode],
            'time' => $now,
            'print_after_sale' => $this->print_after_sale(),
        ]);
        $url = rpos_url('receivings/receipt/' . $id);
        if ($this->htmx()) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    /**
     * from_order / edit_order: the order's lines into the screen in $mode (receive: what is still to come; order: as
     * ordered). Refused with a toast (the order's page stays) when the order cannot be received or changed any more,
     * or is for a location the person may not receive at. Items deleted since are left out, and said.
     */
    private function fill_from_order(string $mode): void
    {
        $this->require_post();
        $this->open();
        $orders = new Order_store($this->db);
        $id = $this->url_id() ?? 0;
        $order = $id > 0 ? $orders->order($id) : null;
        $status = (string) ($order['status'] ?? '');
        if ($order === null || !($mode === 'order' ? Order_rules::can_edit($status) : Order_rules::is_live($status))) {
            $this->toast('danger', Lang::line($mode === 'order' ? 'rpos_orders_not_open' : 'rpos_orders_not_live', Order_rules::number($id)));
            header('HX-Reswap: none');

            return;
        }
        if (!isset($this->locations[(int) $order['location_id']])) {
            $this->toast('danger', Lang::line('rpos_orders_not_your_location', (string) $order['location_name']));
            header('HX-Reswap: none');

            return;
        }
        $this->clear();
        $this->receiving->mode = $mode;
        $this->receiving->location = (int) $order['location_id'];
        $this->receiving->select_supplier((string) $order['supplier_id']);
        if ($mode === 'order') {
            $this->receiving->comment = (string) $order['comment'];
        }
        // each item once: what is still to come (or ordered) of it over its lines, in the first line's pack
        $items = [];
        foreach ($orders->lines($id) as $line) {
            $units = $mode === 'receive' ? max(0, $line['ordered'] - $line['received']) : $line['ordered'];
            if ($units <= 0) {
                continue;
            }
            $item = &$items[$line['item_id']];
            $item ??= ['units' => 0, 'packs' => 0, 'pack' => (int) $line['receiving_quantity'], 'same_pack' => true, 'cost' => (int) $line['cost_price'], 'name' => (string) ($line['name'] ?? $line['item_id'])];
            $item['units'] += $units;
            $item['packs'] += (int) $line['quantity'];
            $item['same_pack'] = $item['same_pack'] && $item['pack'] === (int) $line['receiving_quantity'];
            unset($item);
        }
        $missing = [];
        foreach ($items as $item_id => $item) {
            [$quantity, $pack] = $mode === 'order' && $item['same_pack'] ? [$item['packs'], $item['pack']] : Order_rules::remaining_cart($item['units'], $item['pack']);
            // C-017: the order's cost only for a person who may type a cost; anyone else receives at the item's
            $cost = $this->can_change_price() ? Num::scaled($item['cost'], 2) : null;
            if (!$this->receiving->add_item_id((int) $item_id, Num::scaled($quantity, 3), Num::scaled($pack, 3), $cost)) {
                $missing[] = $item['name'];
            }
        }
        $_SESSION[self::ORDER] = $id;
        $page = $this->receiving->index();
        if ($missing !== []) {
            $page['warning'] = Lang::line('rpos_orders_items_gone', implode(', ', $missing));
        }
        $_SESSION[self::FLASH] = array_intersect_key($page, array_flip(['warning']));
        $this->save_state();
        $this->go(rpos_url('receivings'));
    }

    /**
     * The order the screen fills, while it still may: received in Receive mode (open, sent, partly received), changed in
     * Order mode (open). Anything else (another mode, an order cancelled or sent meanwhile) lets it go.
     */
    private function linked_order(): ?array
    {
        $id = (int) ($_SESSION[self::ORDER] ?? 0);
        // none while the admin has Supplier orders off for the shop (#326): the cart is a plain receiving, the order untouched
        if ($id <= 0 || !\Radiance\Features::on('supplier_orders')) {
            return null;
        }
        $order = (new Order_store($this->db))->order($id);
        $mode = $this->receiving->get_mode();
        $status = (string) ($order['status'] ?? '');
        if ($order === null || !($mode === 'order' ? Order_rules::can_edit($status) : $mode === 'receive' && Order_rules::is_live($status))) {
            unset($_SESSION[self::ORDER]);

            return null;
        }

        return $order;
    }

    /** To another page: HX-Redirect for HTMX, else a redirect */
    private function go(string $url): void
    {
        if ($this->htmx()) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    /** Receiving_lib::clear_all(): mode, cart, supplier, comment, reference; and the order the screen filled */
    private function clear(): void
    {
        unset($_SESSION[self::ORDER]);
        $this->receiving->cart = [];
        $this->receiving->mode = null;
        $this->receiving->supplier_id = -1;
        $this->receiving->comment = '';
        $this->receiving->reference = null;
    }

    /**
     * Delete (Receiving::delete_list with the stock put back), from the dialog or a list: answered with a toast; the
     * receipt page of a deleted receiving goes to the receiving screen
     * @param list<int> $ids
     */
    /**
     * The receiving, if it is one of the person's (Receivings_store::at_locations); else null, said as not found
     * @return array<string, mixed>|null
     */
    private function mine(int $receiving_id): ?array
    {
        $row = $this->data->receiving($receiving_id);

        return $row !== null && $this->data->at_locations($receiving_id, $this->locations) ? $row : null;
    }

    private function remove(array $ids): void
    {
        $done = 0;
        try {
            $done = $ids === [] ? 0 : $this->data->delete($ids, $this->person_id, (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'));
        } catch (\Throwable $e) {
            error_log('radiance-pos receivings/delete: ' . $e->getMessage());
        }
        if ($done === 0) {
            $this->toast('danger', Lang::line('receivings_cannot_be_deleted'));
            header('HX-Reswap: none');

            return;
        }
        $message = Lang::line('receivings_successfully_deleted') . ' ' . $done . ' ' . Lang::line('receivings_one_or_multiple');
        $_SESSION[self::FLASH] = ['success' => $message];
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => $message], 'rpos-dialog-close' => true, 'rpos-receivings-deleted' => ['url' => rpos_url('receivings')]]);
        header('HX-Reswap: none');
    }

    private function respond(array $page): void
    {
        if ($this->htmx()) {
            echo $this->register_html($page);

            return;
        }
        $_SESSION[self::FLASH] = array_intersect_key($page, array_flip(['error', 'warning', 'success']));
        redirect(BASE_URL . 'receivings');
    }

    private function save_state(): void
    {
        $_SESSION[self::SESSION] = Receivings_state::save($this->receiving);
    }

    /** The screen partial (#rpos-register's content) for an engine page */
    private function register_html(array $page): string
    {
        return (string) $this->view('register', $this->register_data($page), true);
    }

    private function partial(string $view, array $data): void
    {
        $data['view_module'] = 'receivings';
        $this->view($view, $data);
    }

    /** What views/register.php needs (Receivings::_reload), from the engine's page and the shop */
    private function register_data(array $page): array
    {
        $display = $this->display();
        $mode = (string) ($page['mode'] ?? $this->receiving->get_mode());
        $dateformat = $this->dateformat();
        $names = $this->data->location_names();
        $quantity_decimals = (int) AppConfig::get('quantity_decimals', '0');
        $grouping = !in_array(AppConfig::get('thousands_separator'), ['', '0'], true);
        // Order mode: each line at its cost (packs x pack size x cost, what the supplier is asked for), with what is on
        // order already, so the same item is not ordered twice
        $order_mode = $mode === 'order';
        $link = $this->linked_order();
        // an order being changed is not "on order" for itself
        $on_order = $order_mode ? (new Order_store($this->db))->on_order($this->receiving->location, (int) ($link['order_id'] ?? 0)) : [];
        $order_total = 0;
        $lines = [];
        foreach ($page['lines'] ?? [] as $i => $line) {
            $item = $this->data->item((int) $line['item_id']) ?? [];
            $attributes = $this->data->attribute_values((int) $line['item_id'], null, $dateformat);
            $line_cost_total = 0;
            if ($order_mode) {
                $line_cost_total = Order_store::total(Order_rules::lines_from_cart([$line]));
                $order_total += $line_cost_total;
            }
            $lines[] = [
                'line' => (int) $line['line'],
                'item_id' => (int) $line['item_id'],
                'number' => isset($item['item_number']) && $item['item_number'] !== '' ? (string) $item['item_number'] : (string) $line['item_id'], // DECISIONS Q3
                'name' => trim((string) ($item['name'] ?? '') . (AppConfig::enabled('multi_pack_enabled') ? ' | ' . ($item['pack_name'] ?? '') : '') . ' ' . trim($attributes['values'] . ' ' . $attributes['dates'])),
                'in_stock' => Lang::line('rpos_receivings_stock_in', $display->quantity($line['in_stock']), $names[(int) $line['item_location']] ?? ''),
                'cost' => $line['cost'],
                'srp' => $line['srp'],
                'cost_input' => Receivings_rules::input_amount($line['cost'], (int) AppConfig::get('currency_decimals', '2'), $grouping),
                'srp_input' => Receivings_rules::input_amount($line['srp'], (int) AppConfig::get('currency_decimals', '2'), $grouping),
                'quantity_input' => Receivings_rules::input_amount($line['quantity'], $quantity_decimals, $grouping),
                'packs' => Receivings_rules::pack_choices(Schema::num('items', 'receiving_quantity', $item['receiving_quantity'] ?? null), $line['receiving_quantity'], fn (Num $n): string => $display->quantity($n)),
                'pack' => $line['receiving_quantity']->text(),
                'total' => $order_mode ? $display->currency(Num::scaled($line_cost_total, 2)) : ($page['display']['lines'][$i]['total'] ?? $display->currency($line['total'])),
                'on_order' => $order_mode && ($on_order[(int) $line['item_id']] ?? 0) > 0 ? Lang::line('rpos_orders_on_order_now', Order_rules::quantity_text($on_order[(int) $line['item_id']])) : '',
                'allow_alt_description' => (int) ($item['allow_alt_description'] ?? 0) === 1,
                'is_serialized' => (int) ($item['is_serialized'] ?? 0) === 1,
                'description' => (string) $line['description'],
                'serialnumber' => (string) $line['serialnumber'],
                'exp_date' => Receivings_rules::date_value((string) $line['expiration'], $dateformat),
            ];
        }
        $supplier = null;
        if ($this->receiving->supplier_id !== -1 && ($row = $this->data->supplier($this->receiving->supplier_id)) !== null) {
            $supplier = [
                'name' => (string) $row['company_name'],
                'email' => (string) $row['email'],
                'address' => (string) $row['address_1'],
                'location' => (!empty($row['zip']) || !empty($row['city'])) ? $row['zip'] . ' ' . $row['city'] : '',
            ];
        }
        $messages = [];
        foreach (['error' => 'danger', 'warning' => 'warning', 'success' => 'success'] as $key => $kind) {
            if (!empty($page[$key])) {
                $messages[] = [$kind, $this->message($page[$key])];
            }
        }
        return [
            'display' => $display,
            'mode' => $mode,
            'modes' => $this->modes(),
            'locations' => $this->locations,
            'show_locations' => count($this->locations) > 1,
            'source' => $this->receiving->location,
            'destination' => $this->receiving->destination,
            'lines' => $lines,
            'show_prices' => Grants::has($this->db, $this->person_id, 'receivings_change_price'),
            'can_change_price' => $this->can_change_price(),
            'supplier' => $supplier,
            'total' => $order_mode ? $display->currency(Num::scaled($order_total, 2)) : ($page['display']['total'] ?? $display->currency($page['total'] ?? Num::zero())),
            'comment' => $this->receiving->comment,
            'reference' => (string) ($this->receiving->reference ?? ''),
            'print_after_sale' => $this->print_after_sale(),
            'payment_options' => $this->payment_options(),
            'messages' => $messages,
            'cart_version' => $this->version(),
            'can_suppliers' => Grants::has_module($this->db, $this->person_id, 'suppliers'),
            'can_items' => Grants::has_module($this->db, $this->person_id, 'items'),
            // the suppliers' papers (#140): the owner or an admin (config) and Radiance support, never while viewing
            'can_papers' => \Radiance\Support::viewing() === 0 && (\Radiance\Support::signed_in($this->db) || Grants::has_module($this->db, $this->person_id, 'config')),
            'today' => (new DateTimeImmutable('today'))->format('Y-m-d'),
            'order_mode' => $order_mode,
            'order_link' => $link === null ? null : ['id' => (int) $link['order_id'], 'number' => Order_rules::number((int) $link['order_id']),
                'supplier' => trim((string) $link['company_name']) !== '' ? (string) $link['company_name'] : trim($link['supplier_first_name'] . ' ' . $link['supplier_last_name'])],
        ];
    }

    /**
     * The receipt's data (Receivings::complete / receipt + views/receivings/receipt.php): the shop, the supplier, the
     * employee, every line (returns and requisitions print theirs too: DECISIONS Q6), the total; the payment rows for
     * a receiving that has a payment (a requisition has none); the amount tendered and change right after Finish
     */
    private function receipt_data(array $page, array $row, string $time, bool $fresh, bool $print): array
    {
        $display = $this->display();
        $receiving_id = (int) $row['receiving_id'];
        $dateformat = $this->dateformat();
        $names = $this->data->location_names();
        $quantity_decimals = (int) AppConfig::get('quantity_decimals', '0');
        $grouping = !in_array(AppConfig::get('thousands_separator'), ['', '0'], true);
        $lines = [];
        foreach ($page['lines'] ?? [] as $i => $line) {
            $item = $this->data->item((int) $line['item_id']) ?? [];
            $attributes = $this->data->attribute_values((int) $line['item_id'], $fresh ? null : $receiving_id, $dateformat);
            $pack = $line['receiving_quantity'];
            $lines[] = [
                'name' => trim((string) ($item['name'] ?? '') . ' ' . $attributes['values']),
                'srp' => $display->currency($line['srp']),
                // never fewer decimals than received (to_quantity_decimals printed 1.5 as "2")
                'quantity' => Receivings_rules::input_amount($line['quantity'], $quantity_decimals, $grouping),
                'location' => $names[(int) $line['item_location']] ?? '',
                'pack' => $pack->is_zero() ? '1' : Receivings_rules::input_amount($pack, $quantity_decimals, $grouping),
                'total' => $page['display']['lines'][$i]['total'] ?? $display->currency($line['total']),
                'serialnumber' => (string) $line['serialnumber'],
                'discount' => $line['discount'] ?? Num::zero(),
                'discount_type' => (int) $line['discount_type'],
            ];
        }
        $supplier = $row['supplier_id'] !== null ? $this->data->supplier((int) $row['supplier_id']) : null;
        $mode = (string) ($page['mode'] ?? '');
        $payment_type = $page['payment_type'] ?? $row['payment_type'];
        $stamp = strtotime($time) ?: time();
        $number = 'RECV ' . $receiving_id;

        return [
            'receiving_id' => $receiving_id,
            'number' => $number,
            'display' => $display,
            'lines' => array_reverse($lines),
            'total' => $page['display']['total'] ?? $display->currency($page['total'] ?? Num::zero()),
            'show_payment' => $fresh ? $mode !== 'requisition' : $payment_type !== null,
            'payment_type' => (string) ($payment_type ?? ''),
            'amount_tendered' => $fresh && isset($page['amount_tendered']) ? $display->currency(Num::of((string) $page['amount_tendered'])) : null,
            'amount_change' => $fresh && isset($page['amount_change']) ? (string) $page['amount_change'] : null,
            'reference' => (string) ($row['reference'] ?? ''),
            'supplier' => $supplier === null ? null : (string) $supplier['company_name'],
            'employee' => $this->data->person_name($fresh ? $this->person_id : (int) $row['employee_id']),
            'time' => date($dateformat . ' ' . AppConfig::get('timeformat', 'h:i:s A'), $stamp),
            'show_locations' => count($this->locations) > 1,
            'company' => AppConfig::get('company'),
            'show_company' => AppConfig::enabled('receipt_show_company_name'),
            'logo' => AppConfig::get('company_logo'),
            'address' => AppConfig::get('address'),
            'phone' => AppConfig::get('phone'),
            'return_policy' => \Radiance\ReturnPolicy::for_shop(),
            'barcode' => Code128::svg($number, max(30, min(120, (int) AppConfig::get('barcode_height', '50')))),
            'print_after_sale' => $print,
            'autoreturn' => (int) AppConfig::get('print_delay_autoreturn', '0'),
        ];
    }

    /** The receipt kept in the session for the receiving just finished, if it is this one */
    private function fresh_receipt(int $receiving_id): ?array
    {
        if (!isset($_SESSION[self::RECEIPT]) || !is_string($_SESSION[self::RECEIPT])) {
            return null;
        }
        $saved = @unserialize($_SESSION[self::RECEIPT], ['allowed_classes' => [Num::class]]);

        return is_array($saved) && (int) ($saved['id'] ?? 0) === $receiving_id && $receiving_id > 0 && is_array($saved['page'] ?? null) ? $saved : null;
    }

    /**
     * The Edit dialog: the stored receiving, or what was sent back with what to fix
     * @param list<string> $errors
     */
    private function edit_form(array $row, array $posted, array $errors): string
    {
        $supplier = $row['supplier_id'] !== null ? $this->data->supplier((int) $row['supplier_id']) : null;
        $old = $this->older_than_a_day($row);

        Lang::load('rpos_drafts');
        $links = new Dr_links($this->db);

        return (string) $this->view('form', [
            'row' => $row,
            'posted' => $posted,
            'errors' => $errors,
            // its DRs (#205): a link to each, or Attach its DR (whoever opens this dialog may attach one)
            'drs' => $links->numbers([(int) $row['receiving_id']])[(int) $row['receiving_id']] ?? [],
            'supplier_name' => $supplier === null ? '' : (string) $supplier['company_name'],
            'employees' => $this->data->employees((int) $row['employee_id']),
            'date_format' => $this->dateformat() . ' ' . AppConfig::get('timeformat', 'h:i:s A'),
            // #199: past 24 hours the date is read-only, except for the owner or an admin (who are told it is logged)
            'date_locked' => $old && !$this->owner_or_admin(),
            'date_late' => $old,
        ], true);
    }

    /** More than 24 hours since the receiving was made (#199: Receivings_store::made_at, Receivings_rules::date_locked) */
    private function older_than_a_day(array $row): bool
    {
        return Receivings_rules::date_locked($this->data->made_at((int) $row['receiving_id']) ?? (string) $row['receiving_time'], new DateTimeImmutable('now'));
    }

    /** The owner or an admin: the Settings grant ("config"), or Radiance support's own session (core/Support) */
    private function owner_or_admin(): bool
    {
        return Grants::has($this->db, $this->person_id, 'config') || \Radiance\Support::signed_in($this->db);
    }

    /** This person may not change the receiving's date (#199): it is more than 24 hours old and they are not owner/admin */
    private function date_locked(array $row): bool
    {
        return $this->older_than_a_day($row) && !$this->owner_or_admin();
    }

    private function display(): Display
    {
        return $this->display ??= new Display(new Shop($this->store->config()));
    }

    /** What the screen shows of the receiving (its lines, mode, locations, supplier): Finish saves only that */
    private function version(): string
    {
        return hash('sha256', serialize([$this->receiving->cart, $this->receiving->get_mode(), $this->receiving->location, $this->receiving->destination, $this->receiving->supplier_id]));
    }

    private function dateformat(): string
    {
        return AppConfig::get('dateformat', 'm/d/Y') ?: 'm/d/Y';
    }

    /** Receivings::_reload's modes: Receive, Return, and Requisition when the person has more than one location; Order */
    private function modes(): array
    {
        $modes = ['receive' => Lang::line('receivings_receiving'), 'return' => Lang::line('receivings_return')];
        if (count($this->locations) > 1) {
            $modes['requisition'] = Lang::line('receivings_requisition');
        }
        // radiance-pos: an order to the supplier (owner, 2026-10-25: "Order mode in Receivings (Recommended)", #77), while
        // the admin has Supplier orders on for the shop (#326, core/Features): off, a cart left in Order mode is a receiving
        if (\Radiance\Features::on('supplier_orders')) {
            $modes['order'] = Lang::line('rpos_orders_mode');
        }

        return $modes;
    }

    /** Receiving::get_payment_options(): Cash, Check, Debit Card, Credit Card, Due (the stored labels) */
    private function payment_options(): array
    {
        $options = [];
        foreach (Receivings_rules::PAYMENT_KEYS as $key) {
            $options[Lang::line($key)] = Lang::line($key);
        }

        return $options;
    }

    /** C-017: cost and SRP can be typed with receivings_change_price and the items module, outside a requisition */
    private function can_change_price(): bool
    {
        return $this->receiving->get_mode() !== 'requisition'
            && Grants::has($this->db, $this->person_id, 'receivings_change_price')
            && Grants::has($this->db, $this->person_id, 'items');
    }

    /** "Change or delete receivings" (#199): the Edit dialog, its Submit and Delete */
    private function can_edit_receivings(): bool
    {
        return Grants::has($this->db, $this->person_id, 'receivings_edit');
    }

    /** Receiving_lib::is_print_after_sale() */
    private function print_after_sale(): bool
    {
        return ($_SESSION[self::PRINT_AFTER] ?? '') === 'true';
    }

    /** An engine message (a language key with %1 %2 arguments) in the person's wording */
    private function message(mixed $message): string
    {
        if (is_string($message)) {
            return $message;
        }
        if (!is_array($message) || !isset($message['key'])) {
            return '';
        }

        return Lang::line((string) $message['key'], ...array_map('strval', $message['args'] ?? []));
    }

    /** Item::get_stock_search_suggestions($term, unique): stocked items by name, then by item number */
    private function item_suggestions(string $term): array
    {
        $like = Table_query::like($term);
        $columns = array_values(array_filter([AppConfig::get('suggestions_first_column', 'name'), AppConfig::get('suggestions_second_column'), AppConfig::get('suggestions_third_column')], static fn ($c) => $c !== ''));
        $allowed = Schema::table('items')['columns'];
        $columns = array_values(array_filter($columns, static fn ($c) => isset($allowed[$c])));
        if ($columns === []) {
            $columns = ['name'];
        }
        $display = $this->display();
        $out = [];
        foreach (['name', 'item_number'] as $field) {
            $rows = $this->db->select("SELECT * FROM {items} WHERE deleted = 0 AND item_type IN (0, 2) AND stock_type = 0 AND `$field` LIKE :t ESCAPE '!' ORDER BY `$field` LIMIT 25", ['t' => $like]);
            foreach ($rows as $row) {
                $parts = [];
                foreach ($columns as $i => $column) {
                    // get_search_suggestion_label: the second and third columns show a unit price as money
                    $parts[] = $i > 0 && $column === 'unit_price' ? $display->currency(Schema::num('items', $column, $row[$column])) : $this->plain('items', $column, $row[$column]);
                }
                $out[] = ['value' => (string) $row['item_id'], 'label' => implode(' | ', $parts)];
            }
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** A column's value as the list's query returns it (decimals as MySQL prints them) */
    private function plain(string $table, string $column, mixed $value): string
    {
        return (string) (Schema::text($table, $column, $value) ?? '');
    }

    /** Item_kit::get_search_suggestions(): "KIT 3" by kit id, else by name or kit number; none while Item kits are off (#326) */
    private function kit_suggestions(string $term): array
    {
        $out = [];
        if (!\Radiance\Features::on('item_kits')) {
            return $out;
        }
        if (stripos($term, 'KIT ') !== false) {
            foreach ($this->db->select("SELECT item_kit_id FROM {item_kits} WHERE CAST(item_kit_id AS TEXT) LIKE :t ESCAPE '!' ORDER BY item_kit_id LIMIT 25", ['t' => Table_query::like(str_ireplace('KIT ', '', $term))]) as $row) {
                $out[] = ['value' => 'KIT ' . $row['item_kit_id'], 'label' => 'KIT ' . $row['item_kit_id']];
            }
        } else {
            foreach ($this->db->select("SELECT item_kit_id, name FROM {item_kits} WHERE name LIKE :t ESCAPE '!' OR item_kit_number LIKE :t ESCAPE '!' ORDER BY name LIMIT 25", ['t' => Table_query::like($term)]) as $row) {
                $out[] = ['value' => 'KIT ' . $row['item_kit_id'], 'label' => (string) $row['name']];
            }
        }

        return $out;
    }

    /** Supplier::get_search_suggestions($term, unique): companies, agencies, then names; at most 25 */
    private function supplier_suggestions(string $term): array
    {
        if ($term === '') {
            return [];
        }
        $like = Table_query::like($term);
        $rows = [];
        foreach ($this->db->select("SELECT s.person_id, s.company_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.company_name LIKE :t ESCAPE '!' ORDER BY s.company_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (string) $r['person_id'], 'label' => (string) $r['company_name'], 'name' => (string) $r['company_name']];
        }
        foreach ($this->db->select("SELECT DISTINCT s.person_id, s.agency_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.agency_name LIKE :t ESCAPE '!' AND s.agency_name IS NOT NULL ORDER BY s.agency_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (string) $r['person_id'], 'label' => (string) $r['agency_name'], 'name' => (string) $r['agency_name']];
        }
        foreach ($this->db->select("SELECT s.person_id, p.first_name, p.last_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!' OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!') ORDER BY p.last_name, s.person_id", ['t' => $like]) as $r) {
            $rows[] = ['value' => (string) $r['person_id'], 'label' => $r['first_name'] . ' ' . $r['last_name'], 'name' => $r['first_name'] . ' ' . $r['last_name']];
        }

        return array_slice($rows, 0, 25);
    }

    private function not_found(): void
    {
        http_response_code(404);
        $this->templates->radiance(['title' => Lang::line('receivings_receipt'), 'view_module' => 'receivings', 'view_file' => 'not_found']);
    }

    /** The id in receivings/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function url_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON: a header is read as Latin-1 */
    private function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    private function toast(string $type, string $message): void
    {
        $this->trigger(['rpos-toast' => ['type' => $type, 'message' => $message]]);
    }

    private function post(string $field): string
    {
        $value = $_POST[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    private function get(string $field): string
    {
        $value = $_GET[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    private function htmx(): bool
    {
        return !empty($_SERVER['HTTP_HX_REQUEST']);
    }

    private function require_post(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL . 'receivings');
            exit;
        }
    }

    private function refuse(int $code, string $message): never
    {
        http_response_code($code);
        if ($this->htmx()) {
            header('HX-Retarget: #rpos-register-messages');
            header('HX-Reswap: innerHTML');
            echo '<div class="tw-alert tw-alert-danger tw-pr-[35px]" role="alert">' . rpos_e($message) . '</div>';
            exit;
        }
        $this->templates->radiance(['title' => Lang::line('module_receivings'), 'view_module' => 'receivings', 'view_file' => 'refused', 'message' => $message]);
        exit;
    }
}

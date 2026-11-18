<?php
require_once __DIR__ . '/Code128.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/Sales_list.php';
require_once __DIR__ . '/Sales_edit.php';
require_once __DIR__ . '/Sales_print.php';
require_once __DIR__ . '/Sales_mail.php';
require_once __DIR__ . '/Sales_receipt.php';
require_once __DIR__ . '/Sales_tiles.php';
require_once __DIR__ . '/../reports/bir/Bir_device.php';
require_once __DIR__ . '/../reports/bir/Bir_shop.php';
// the opening cash before selling (#94): the cashier's own cash count, opened from the register
require_once __DIR__ . '/../cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../cashups/lib/Cashup_settings.php';
require_once __DIR__ . '/../cashups/lib/Cashup_gate.php';
// cash-in and cash-out (#212): the register's button, and the wallets' payment types
require_once __DIR__ . '/../cashups/lib/Wallet_store.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Pos\Cart;
use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\Register;
use Radiance\Pos\RegisterState;
use Radiance\Pos\SaveRows;
use Radiance\Pos\Schema;
use Radiance\Pos\SqliteStore;
use Radiance\RegisterView;

/**
 * The cashier (Kahera): the money engine (core/Pos
 * Register) behind the register screen, on the shop's SQLite file (SqliteStore).
 *
 *   GET  sales                         the register
 *   POST sales/<action>                every register action, sent by HTMX; answers the register again (partial)
 *   GET  sales/item_search?item=       item / kit / receipt suggestions (typed, 300 ms debounce)
 *   GET  sales/tiles?tab=&q=&page=     the Tiles view's items at the register's branch (#188, Sales_tiles); a tile's tap
 *                                      posts sales/add with the value the search would pick (ts/rpos-tiles.ts)
 *   GET  sales/tile_pic/<item id>      a tile's picture (the item's own, made tile-sized once)
 *   GET  sales/customer_search?customer=
 *   GET  sales/suspended, sales/help   the dialogs (New Customer is the customers module's form, customers/view)
 *   GET  sales/receipt/<id>            the receipt (just completed: the printer animation; later: a reprint)
 *   GET  sales/invoice/<id>            the invoice (or tax invoice) of a saved sale
 *   GET  sales/email_preview/<id>/<receipt|invoice|quote|work_order>  the customer email as it would go, sent to no one
 *   GET  sales/manage                  Daily Sales (reports_sales): the list, its search / export, the payments
 *   GET  sales/search, sales/export    summary; GET sales/edit/<id> the sale's dialog (a completed or voided sale
 *                                      read-only, #97; a suspended one its Update), POST sales/save/<id>
 *                                      (Update of a suspended sale; Void of a completed one, with a reason, sales_delete)
 *   POST sales/note/<id>               a note added to a sale (the activity log; the sale is not changed)
 *   GET  sales/void_slip/<id>          the VOID document of a voided sale
 *   POST sales/delete, sales/restore   refused, 409 (#97: no edits after completion; a void is final)
 *   POST sales/send_receipt/<id>, send_pdf/<id>/<type>: email
 *   POST sales/open_cash               the opening cash (#94): opens the cashier's cash count, then the register
 *   POST sales/set_return, check_return  a return's original receipt and reason (#350), kept as typed / checked now
 *   POST sales/open_table              (tables on, tables_serve; #392, docs/KITCHEN.md 3.2) the register works on a table's
 *                                      order: its active order comes into the cart, or a free table takes the cart; Hold
 *                                      (sales/suspend) saves it as the table's order, Complete closes it
 *   GET  sales/table_orders            (the same) the floor as JSON: every table, free or with its active order
 *
 * With Settings > General > Cash count "Ask for the opening cash before selling" on (Cashup_settings, off by default),
 * while the shop has no shift open the register shows "I-verify ang opening cash - Shift n" in place of the sale
 * (#94, #110: one shift open at a time, numbered by order in the day; Cashup_gate: never with a sale already started,
 * never in Return mode, never for "super"); a scan that comes meanwhile is kept and added once the shift is open.
 *
 * A customer with a discount code (SC, PWD, NAAC, Solo Parent) shows the buyer's ID number, name and TIN in the
 * customer panel (POST sales/set_buyer as typed; Complete sends them too), kept with the completed sale (#85).
 *
 * The sale lives in $_SESSION between requests (RegisterState, as text). Prices come from the engine: a posted
 * price is used only with the items module and the sales_change_price grant, as the price field shows
 * only then. A completed sale, a suspend, a cancel and their document numbers are written in one transaction
 * (BEGIN IMMEDIATE), so two cashiers never take the same number.
 *
 * Held sales are each cashier's own (#218; owner, 2026-11-07, "bawal mag share ng cart ang mga cashier"): On hold lists
 * a plain sale put on hold (a sale, invoice or return) only to the cashier who held it (sales.employee_id), and every one
 * to whoever holds the Employees module; quotes and work orders to everyone. Resuming another cashier's held sale by its
 * id is refused (403, said plainly, logged). So is opening one by its number anywhere else (#219; owner's dialog,
 * 2026-11-07), by the same rule (held_by_another): Return by its number, its receipt, invoice and email, and Daily Sales'
 * Update (for whoever sees the whole shop's sales too, so a hold is never handed over to another cashier there).
 *
 * A table's order (#392, T5; owner, 2026-11-18: "any cashier/server with the table grant", shared by the floor) is a held sale
 * with a row in rpos_table_orders: whoever holds tables_serve opens it, adds to it (Hold saves it again: still one order),
 * completes it or cancels it, whoever opened it; whoever does not is refused (403) and never sees it in On hold. Plain
 * holds stay each cashier's own. With the tables feature off none of this exists: no address, no query, no grant.
 *
 * The register shows the items as a List (the table under "Find or scan") or as Tiles to tap (#188): the person's own
 * choice in their Profile, else the shop's default in Configuration > General, else List (core/RegisterView).
 *
 * E-wallets (#212; owner's dialog 2026-11-02, off by default: core/Wallets): while the shop's switch is on, whoever holds
 * "Cash-in and cash-out" has a Cash-in / Cash-out button beside Daily Sales when the register's branch has a wallet
 * that offers them (the dialog is Cash count's, cashups/ewallet: its fee is rung on a register state of its own, never
 * this cart); a wallet that takes this branch's sales adds its payment type (Maya) to the payments offered; the fee
 * items (category "E-wallet services") are kept out of the item search and the tiles. Off: the register is as before.
 *
 * Every return (Return mode, or a minus line in a sale or invoice) needs its reason and its original receipt beside
 * Complete (#350; owner, 2026-11-15: "Cashiers keep Return + alert"; core/Pos/Returns): checked on the server against
 * that receipt (completed, holds the item, no more than it sold less the returns before), kept (migrations/0054), logged
 * (sale.returned names both) and told to the owner's phone as a void is. Without them nothing is saved and the cart stays.
 *
 * A device set as one of the shop's BIR machines (#86, Settings > Tax > Machines: Bir_device) gives each completed sale
 * that machine's next invoice number in the same transaction (Bir_counter); the register shows the machine's name. On
 * a device that is not one, in a shop that has machines, the people who may set it (the config grant) see a notice.
 */
class Sales extends Trongate
{
    private const SESSION = 'rpos_sale';
    private const RECEIPT = 'rpos_sale_receipt';
    private const FLASH = 'rpos_sale_flash';
    /** whether the register last drawn offered Complete (the button shown) */
    private const CAN_COMPLETE = 'rpos_sale_can_complete';

    /** the opening cash's "Open" refused with scripts off: what to say on the card drawn next (#94) */
    private const CASH_FLASH = 'rpos_cash_open_flash';

    /** the suspended sales every cashier sees and resumes (#218): quotes and work orders, as the customer comes back to anyone */
    private const SHARED_HOLDS = [SaveRows::SALE_TYPE_WORK_ORDER, SaveRows::SALE_TYPE_QUOTE];

    private Db $db;
    private SqliteStore $store;
    private Register $register;
    private int $person_id = 0;
    /** this device's BIR machine (Bir_device), null: none */
    private ?array $machine = null;
    /** @var array{required: bool, super: bool, open: ?array}|null the opening cash's state this request (#94) */
    private ?array $cash = null;
    /** a scan refused by the card, added once the cash count is open */
    private string $cash_item = '';

    // =========================================================================================================
    // Pages
    // =========================================================================================================

    public function index(): void
    {
        $this->open();
        $page = $this->register->index();
        if (isset($_SESSION[self::FLASH]) && is_array($_SESSION[self::FLASH])) {
            $page = $_SESSION[self::FLASH] + $page;
            unset($_SESSION[self::FLASH]);
        }
        $this->save_state();
        if ($this->machine !== null) {
            Bir_device::renew($this->db);
        }
        $_SESSION['rpos_allow_temp_items'] = 1; // Sales::index: the New Item form offers temporary items
        Lang::load('bootstrap_tables');
        Lang::load('datepicker');
        Lang::load('rpos_table');
        $this->templates->radiance([
            'title' => Lang::line('sales_register'),
            'view_module' => 'sales',
            'view_file' => 'register_page',
            'register_html' => $this->register_html($page),
            'dialog_html' => $this->table->dialog(),
            'ewallet_assets' => $this->ewallet_button() || $this->opening_wallets() !== [],
        ]);
    }

    /**
     * The register's Cash-in / Cash-out button (#212): e-wallets on, the person holds "Cash-in and cash-out", and a
     * wallet at the register's branch (or the whole shop's) offers a cash-in or a cash-out
     */
    private function ewallet_button(): bool
    {
        if (!\Radiance\Wallets::on($this->db) || !Grants::has($this->db, $this->person_id, \Radiance\Wallets::PERMISSION)) {
            return false;
        }
        foreach ((new Wallet_store($this->db))->wallets($this->register->location) as $wallet) {
            if (Wallet_store::offers($wallet, 'cash_in') || Wallet_store::offers($wallet, 'cash_out')) {
                return true;
            }
        }

        return false;
    }

    /** The payment types of the wallets that take this branch's sales (#212: Maya as a payment when a Maya wallet does) */
    private function wallet_payment_types(): array
    {
        if (!\Radiance\Wallets::on($this->db)) {
            return [];
        }
        $types = [];
        foreach ((new Wallet_store($this->db))->wallets($this->register->location) as $wallet) {
            if ((int) $wallet['takes_sales'] === 1) {
                $types[(string) $wallet['payment_type']] = true;
            }
        }

        return array_keys($types);
    }

    // =========================================================================================================
    // Daily Sales (Arawang benta): sales/manage, the reports_sales grant
    // =========================================================================================================

    public function manage(): void
    {
        $this->open_takings();
        $list = $this->takings_list($_GET);
        $result = $list->fetch($this->db, $_GET);
        $this->templates->radiance([
            'title' => Lang::line('sales_takings'),
            'view_module' => 'sales',
            'view_file' => 'manage',
            'table_html' => $this->takings_body($list->render($this->takings_toolbar($_GET), $result)),
            'summary_html' => $this->takings_summary($_GET, false, $result['total'] > 0),
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** The rows again (HTMX), with the payments summary under the table (out of band) */
    public function search(): void
    {
        $this->open_takings();
        $this->takings_rows($_GET);
    }

    /**
     * sales/edit/<id>: the sale's dialog. A completed or voided sale is shown read-only (#97: never changed; its
     * receipt, invoice, Share, notes and, with sales_delete, Void with a reason); a suspended sale is the Update
     * dialog (views/sales/form.php)
     */
    public function edit(): void
    {
        $this->open_takings();
        $sale_id = $this->url_id();
        $form = $sale_id === null || !$this->may_open_sale($sale_id) ? null : $this->editor()->form($sale_id);
        if ($form === null) {
            http_response_code(404);
            echo rpos_t('rpos_sales_receipt_not_found');

            return;
        }
        // another cashier's held sale does not open here (#219), not even for whoever sees the whole shop's sales
        if ($this->held_by_another($form['sale'])) {
            $this->refuse_toast($this->held_refusal($sale_id, 'update'));

            return;
        }
        echo $form['locked'] ? $this->locked_form($form, []) : $this->edit_form($form, [], []);
    }

    /**
     * POST sales/save/<id>: Submit of a suspended sale's Update dialog, or Void (rpos_action void) of a completed one.
     * Any change of a completed or voided sale is refused (409, said plainly, logged): its date, customer, cashier,
     * invoice number, payments, comment, buyer, Delete (now Void, with a reason) and Restore (gone: a void is
     * final, the sale is rung again).
     */
    public function save(): void
    {
        $this->require_post();
        $this->open_takings();
        $sale_id = $this->url_id();
        $editor = $this->editor();
        $form = $sale_id === null || !$this->may_open_sale($sale_id) ? null : $editor->form($sale_id);
        if ($form === null) {
            $this->toast('danger', Lang::line('sales_unsuccessfully_updated'));
            header('HX-Reswap: none');

            return;
        }
        // nor is it saved here (#219): its cashier is never changed, so a hold is never handed over this way
        if ($this->held_by_another($form['sale'])) {
            $this->refuse_toast($this->held_refusal($sale_id, 'update'));

            return;
        }
        $action = $this->post('rpos_action');
        if ($action === 'void') {
            $this->void_sale($sale_id, $form);

            return;
        }
        if ($action === 'delete' || $action === 'restore') {
            $this->refuse_change([$sale_id], $action === 'restore' ? 'rpos_void_no_restore' : 'rpos_void_use_void');

            return;
        }
        if ($form['locked']) {
            $this->refuse_change([$sale_id], 'rpos_void_locked');

            return;
        }
        $display = $this->register->display();
        $plan = $editor->plan($sale_id, $_POST, $this->edit_payment_options(), fn (string $text) => $text === '' ? null : $display->parse($text),
            AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'), AppConfig::enabled('invoice_enable'));
        if ($plan['errors'] !== []) {
            echo $this->edit_form($form, $_POST, $plan['errors']);

            return;
        }
        try {
            $editor->apply($sale_id, $plan, $this->person_id, (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'));
        } catch (Sales_locked) {
            // completed by a cashier while this dialog was open: refused, never changed
            $this->refuse_change([$sale_id], 'rpos_void_locked');

            return;
        } catch (\Throwable $e) {
            error_log('radiance-pos sales/save: ' . $e->getMessage());
            echo $this->edit_form($form, $_POST, [['sales_unsuccessfully_updated']]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => Lang::line('sales_successfully_updated')],
            'rpos-table-refresh' => ['table' => 'sales', 'highlight' => (string) $sale_id],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /**
     * POST sales/delete (a toolbar Delete of the ticked sales): refused, 409 (#97). A sale is voided one at a
     * time, from its own dialog, with its own reason; the toolbar has no Delete any more.
     */
    public function delete(): void
    {
        $this->require_post();
        $this->open_takings();
        $this->refuse_change($this->posted_ids(), 'rpos_void_use_void');
    }

    /** POST sales/restore: refused, 409 (#97: a void is final; the sale is rung again) */
    public function restore(): void
    {
        $this->require_post();
        $this->open_takings();
        $this->refuse_change($this->posted_ids(), 'rpos_void_no_restore');
    }

    /**
     * POST sales/note/<id>: a note added to the sale (#97), kept in the activity log with who and when; the sale is not
     * changed. Answers the dialog's notes again (with what to fix, or the note added and the box emptied).
     */
    public function note(): void
    {
        $this->require_post();
        $this->open_takings();
        Lang::load('rpos_void');
        $sale_id = $this->url_id();
        $errors = $sale_id === null || !$this->may_open_sale($sale_id) ? [['rpos_sales_receipt_not_found']] : $this->editor()->note($sale_id, $_POST['note'] ?? '', $this->person_id);
        if ($sale_id !== null && $errors === []) {
            $this->toast('success', Lang::line('rpos_void_note_added', 'POS ' . $sale_id));
        }
        echo $this->view('sale_notes', [
            'sale_id' => (int) $sale_id,
            'notes' => $sale_id === null ? [] : \Radiance\Activity::notes($this->db, $sale_id),
            'errors' => array_map(fn (array $e): string => Lang::line(...$e), $errors),
            'typed' => $errors === [] ? '' : (is_string($_POST['note'] ?? null) ? $_POST['note'] : ''),
            'date_format' => AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'),
        ], true);
    }

    /**
     * GET sales/void_slip/<id>: the VOID document of a voided sale (#97; RMO 24-2023 Annex F: a void document with its
     * own serial that names the invoice it voids): the shop, VOID, its number (the machine's VOID number, else the void
     * record's), the invoice it voids, the amount, the reason, who and when. Its first print is noted in the activity log;
     * every later one says REPRINT with when (RR 7-2024 Sec. 6(B)(20)).
     */
    public function void_slip(): void
    {
        $this->open();
        Lang::load('rpos_void');
        $sale_id = $this->url_id() ?? 0;
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null || (int) $sale['sale_status'] !== SaveRows::CANCELED || !$this->may_open_sale($sale_id)) {
            $this->not_found();

            return;
        }
        $printed = \Radiance\Activity::count($this->db, 'sale.void_printed', 'sales', $sale_id);
        $void = \Radiance\Pos\Voids::latest($this->db, $sale_id);
        $info = $this->register->takings($sale_id);
        \Radiance\Activity::log($this->db, 'sale.void_printed', 'sales', $sale_id, 'POS ' . $sale_id . ($printed > 0 ? ' (REPRINT)' : ''));
        $shop = new Bir_shop($this->store->config());
        $this->templates->radiance([
            'title' => 'VOID',
            'view_module' => 'sales',
            'view_file' => 'void_slip',
            'slip' => [
                'sale' => $sale,
                'void' => $void,
                'amount' => $info !== null ? $this->register->display()->currency($info['amount_due']) : '',
                'reference' => (new Bir_machines($this->db))->reference($sale_id),
                'reprint' => $printed > 0 ? $this->reprint_time() : null,
                'name' => $shop->registered_name(),
                'trade_name' => $shop->trade_name(),
                'address' => $shop->address(),
                'tin_label' => $shop->tin_label(),
                'tin' => $shop->tin(),
                'date_format' => AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'),
                'font_size' => (int) AppConfig::get('receipt_font_size', '12'),
            ],
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** The customer box of the Update dialog (Customers::suggest) */
    public function pick_customer(): void
    {
        $this->open_takings();
        $this->partial('pick', ['suggestions' => $this->customer_suggestions(trim($this->get('term'))), 'target' => 'customer']);
    }

    /** The employee box of the Update dialog (Employees::suggest: names, then emails, usernames; deleted ones too) */
    public function pick_employee(): void
    {
        $this->open_takings();
        $term = trim($this->get('term'));
        $out = [];
        if ($term !== '') {
            $like = Table_query::like($term);
            foreach ([
                ['p.first_name LIKE :t ESCAPE \'!\' OR p.last_name LIKE :t ESCAPE \'!\' OR (p.first_name || \' \' || p.last_name) LIKE :t ESCAPE \'!\'', 'p.last_name', null],
                ['p.email LIKE :t ESCAPE \'!\'', 'p.email', 'email'],
                ['e.username LIKE :t ESCAPE \'!\'', 'e.username', 'username'],
                ['p.phone_number LIKE :t ESCAPE \'!\'', 'p.phone_number', 'phone_number'],
            ] as [$where, $order, $label]) {
                // never Radiance support (#124, core/Support)
                foreach ($this->db->select("SELECT p.person_id, p.first_name, p.last_name, p.email, p.phone_number, e.username FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE ($where)" . \Radiance\Support::not_sql($this->db, 'e.person_id') . " ORDER BY $order COLLATE NOCASE", ['t' => $like]) as $row) {
                    $out[] = ['value' => (string) $row['person_id'], 'label' => $label === null ? $row['first_name'] . ' ' . $row['last_name'] : (string) $row[$label],
                        'name' => $row['first_name'] . ' ' . $row['last_name']];
                }
            }
        }
        $this->partial('pick', ['suggestions' => array_slice($out, 0, 5), 'target' => 'employee']);
    }

    /** Item, kit and (in return mode) receipt suggestions, (names, then item numbers, then kits) */
    public function item_search(): void
    {
        $this->open(false);
        $term = trim($this->get('item'));
        $suggestions = [];
        if ($term !== '') {
            if ($this->register->get_mode() === 'return' && $this->receipt_sale($term) !== null) {
                $suggestions[] = ['value' => $term, 'label' => $term];
            }
            $suggestions = array_merge($suggestions, $this->item_suggestions($term), $this->kit_suggestions($term));
        }
        $this->partial('suggestions', ['suggestions' => array_slice($suggestions, 0, 25), 'target' => 'item', 'term' => $term]);
    }

    /**
     * The Tiles view's items (#188): a tab of tiles (best: Best sellers, all, kits, cat:<category>) or what the text
     * typed in "Find or scan" finds (q), at the register's own branch, PAGE at a time (page). Page 1 answers the whole
     * panel (the tabs, the tiles, Show more); a later page only its tiles and the next Show more. Read only: the sale
     * is not touched, the session is let go as soon as the best sellers are kept (a picture asked meanwhile waits on
     * nothing).
     */
    public function tiles(): void
    {
        $this->open(false);
        $tiles = new Sales_tiles($this->db, $this->register->location);
        $best = $this->best_sellers($tiles);
        session_write_close();
        $q = mb_substr(trim($this->get('q')), 0, 100);
        $page = max(1, min(100000, (int) $this->get('page')));
        $categories = $tiles->categories();
        $has_kits = $tiles->has_kits();
        [$tab, $category] = Sales_tiles::tab($this->get('tab'), $categories, $best['ids'] !== [], $has_kits);
        $result = $tiles->page($tab, $category, $q, $page, $best['ids']);
        $dir = $this->picture_dir();
        $display = $this->register->display();
        foreach ($result['tiles'] as &$tile) {
            $file = $tile['pic'] !== '' ? Sales_tiles::picture($dir, $tile['pic']) : null;
            $tile['pic_url'] = $file !== null ? rpos_url('sales/tile_pic/' . $tile['item_id']) . '?v=' . substr(md5($file . '|' . (int) @filemtime($dir . '/' . $file)), 0, 10) : '';
            $tile['price_text'] = $tile['price'] !== null ? $display->currency(Schema::num('items', 'unit_price', $tile['price'])) : '';
            $tile['stock_num'] = $tile['stock'] !== null ? Schema::num('item_quantities', 'quantity', $tile['stock']) : null;
            $tile['stock_text'] = $tile['stock_num'] !== null ? $display->quantity($tile['stock_num']) : '';
        }
        unset($tile);
        header('Cache-Control: no-store');
        $this->partial('tiles', [
            'page_only' => $page > 1,
            'page' => $page,
            'result' => $result,
            'tab' => $tab,
            'category' => $category,
            'q' => $q,
            'categories' => $categories,
            'has_best' => $best['ids'] !== [],
            'best_days' => $best['days'],
            'has_kits' => $has_kits,
            'has_items' => $page > 1 || $result['total'] > 0 || $tiles->has_items(),
            'can_new_item' => Grants::has_module($this->db, $this->person_id, 'items'),
            'location' => $this->register->location,
        ]);
    }

    /** GET sales/tile_pic/<item id> (#188): the item's picture, tile-sized (Sales_tiles::tile_file); 404 without one */
    public function tile_pic(): void
    {
        $this->open(false);
        session_write_close();
        $id = $this->url_id();
        $stored = $id !== null ? $this->db->value('SELECT pic_filename FROM {items} WHERE item_id = :id AND deleted = 0', ['id' => $id]) : null;
        $dir = $this->picture_dir();
        $file = is_string($stored) && $stored !== '' ? Sales_tiles::picture($dir, $stored) : null;
        if ($file === null) {
            http_response_code(404);

            return;
        }
        $path = Sales_tiles::tile_file($dir, $file);
        $info = @getimagesize($path);
        header('Content-Type: ' . (is_array($info) ? $info['mime'] : 'application/octet-stream'));
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    /**
     * The branch's best sellers (Sales_tiles::best), worked out once every 10 minutes per branch for this person (kept
     * in the session): the tabs and every redraw of the tiles ask for them
     * @return array{ids: list<int>, days: int}
     */
    private function best_sellers(Sales_tiles $tiles): array
    {
        $key = 'rpos_tiles_best';
        $location = $this->register->location;
        $kept = $_SESSION[$key][$location] ?? null;
        if (is_array($kept) && (int) ($kept['at'] ?? 0) > time() - 600 && is_array($kept['ids'] ?? null)) {
            return ['ids' => array_map('intval', $kept['ids']), 'days' => (int) ($kept['days'] ?? 0)];
        }
        $best = $tiles->best(new DateTimeImmutable('now'));
        $_SESSION[$key] = [$location => ['at' => time(), 'ids' => $best['ids'], 'days' => $best['days']]];

        return $best;
    }

    /** The shop's item pictures (Items::picture_dir) */
    private function picture_dir(): string
    {
        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : APPPATH . 'storage') . '/uploads/item_pics';
    }

    /** Customers::suggest (first / last / full name, email, phone, company; not deleted; by last name) */
    public function customer_search(): void
    {
        $this->open(false);
        $term = trim($this->get('customer'));
        $this->partial('suggestions', ['suggestions' => $this->customer_suggestions($term), 'target' => 'customer', 'term' => $term]);
    }

    /** Gift card numbers (Giftcards::suggest) for the payment box */
    public function giftcard_search(): void
    {
        $this->open(false);
        $term = trim($this->get('amount_tendered'));
        $suggestions = [];
        if ($term !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            foreach ($this->db->select("SELECT giftcard_number FROM {giftcards} WHERE deleted = 0 AND giftcard_number LIKE :t ESCAPE '!' ORDER BY giftcard_number LIMIT 25", ['t' => $like]) as $row) {
                $suggestions[] = ['value' => (string) $row['giftcard_number'], 'label' => (string) $row['giftcard_number']];
            }
        }
        $this->partial('suggestions', ['suggestions' => $suggestions, 'target' => 'amount_tendered', 'term' => $term]);
    }

    /**
     * Sales::suspended(): the suspended sales (all, or the selected customer's) to resume. A plain held sale only to the
     * cashier who held it, every one to whoever holds Employees; quotes and work orders to everyone (#218, own_holds_only)
     */
    public function suspended(): void
    {
        $this->open(false);
        $sql = "SELECT s.sale_id, s.sale_type, s.quote_number, s.work_order_number, s.sale_time, s.customer_id, s.employee_id, s.comment,
                       cp.first_name AS c_first, cp.last_name AS c_last, ep.first_name AS e_first, ep.last_name AS e_last, dt.name AS dinner_table
                FROM {sales} s
                LEFT JOIN {people} cp ON cp.person_id = s.customer_id
                LEFT JOIN {people} ep ON ep.person_id = s.employee_id
                LEFT JOIN {dinner_tables} dt ON dt.dinner_table_id = s.dinner_table_id
                WHERE s.sale_status = " . SaveRows::SUSPENDED;
        // the status written in, so the partial index sales__suspended (migrations/0011) answers it: a few rows,
        // never a scan of every sale (6 ms at 133,000 sales, 0.1 ms now)
        $params = [];
        $own = $this->own_holds_only();
        // a table's order is the floor's (#392): shown to whoever serves tables, to no one else; only while the shop uses tables
        $tables = AppConfig::enabled('dinner_table_enable');
        $serves = $tables && $this->serves_tables();
        $order = "EXISTS (SELECT 1 FROM {rpos_table_orders} o WHERE o.sale_id = s.sale_id AND o.state IN ('open', 'bill_asked'))";
        if ($own !== null) {
            $sql .= ' AND (s.sale_type IN (' . implode(', ', self::SHARED_HOLDS) . ') OR (s.employee_id = :own' . ($tables ? ' AND NOT ' . $order : '') . ')' . ($serves ? ' OR ' . $order : '') . ')';
            $params['own'] = $own;
        } elseif ($tables && !$serves) {
            $sql .= ' AND NOT ' . $order;
        }
        if ($this->register->customer_id !== -1) {
            $sql .= ' AND s.customer_id = :customer';
            $params['customer'] = $this->register->customer_id;
        }
        $rows = $this->db->select($sql . ' ORDER BY s.sale_id', $params);
        foreach ($rows as &$row) {
            $row['doc_id'] = match ((int) $row['sale_type']) {
                SaveRows::SALE_TYPE_QUOTE => (string) $row['quote_number'],
                SaveRows::SALE_TYPE_WORK_ORDER => (string) $row['work_order_number'],
                default => (string) $row['sale_id'],
            };
        }
        unset($row);
        $this->partial('suspended', ['suspended_sales' => $rows, 'dateformat' => AppConfig::get('dateformat', 'm/d/Y'), 'dinner_tables' => AppConfig::enabled('dinner_table_enable')]);
    }

    public function help(): void
    {
        $this->open(false);
        $this->partial('help', []);
    }

    /**
     * The receipt of a sale: right after Complete the page the engine returned (printer animation; an invoice, quote
     * or work order prints as that document), else a reprint in the shop's receipt template (Settings > Resibo)
     */
    public function receipt(): void
    {
        $this->open();
        $sale_id = $this->url_id() ?? 0;
        $fresh = $this->fresh_receipt($sale_id);
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null) {
            $this->not_found();

            return;
        }
        // another cashier's held sale does not open here (#219): refused on this page as a sale not found is, logged
        if ($this->held_by_another($sale)) {
            $this->not_found($this->held_refusal($sale_id, 'receipt'));

            return;
        }
        if ($fresh !== null) {
            $page = $fresh['page'];
            $time = $fresh['time'];
            $employee_id = $this->person_id;
            $print = (bool) $fresh['print_after_sale'];
        } else {
            $page = $this->register->receipt($sale_id);
            $time = (string) $sale['sale_time'];
            $employee_id = (int) $sale['employee_id'];
            $print = false;
        }
        $data = $this->receipt_data($page, $sale, $time, $employee_id);
        $data['void'] = $this->void_mark($sale);
        $data['can_send'] = $data['can_send'] && $data['void'] === null; // a voided sale is not emailed (#97)
        $data['animate'] = $fresh !== null && empty($fresh['shown']);
        if ($data['machine'] !== null && !$data['animate']) {
            $data['machine']['reprint'] = $this->reprint_time();
        }
        $data['print_after_sale'] = $print && $data['animate'];
        // "Email Receipt" ticked at the register sends it as the receipt opens
        $data['auto_email'] = $data['animate'] && !empty($fresh['email_receipt']) && $data['can_send'];
        if ($fresh !== null && empty($fresh['shown'])) {
            $fresh['shown'] = true;
            $_SESSION[self::RECEIPT] = serialize($fresh);
        }
        $kind = $data['is_document'] ? $this->document_kind((string) ($page['view'] ?? '')) : null;
        $this->templates->radiance([
            'title' => $kind === null ? Lang::line('sales_receipt') : $data['title'],
            'view_module' => 'sales',
            'view_file' => $kind === null ? 'receipt' : 'document',
            'receipt' => $data + ['kind' => $kind],
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** Sales::invoice(): the saved sale printed as the shop's invoice type (invoice or tax invoice) */
    public function invoice(): void
    {
        $this->open();
        $sale_id = $this->url_id() ?? 0;
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null) {
            $this->not_found();

            return;
        }
        if ($this->held_by_another($sale)) {
            $this->not_found($this->held_refusal($sale_id, 'invoice'));

            return;
        }
        $data = $this->receipt_data($this->register->receipt($sale_id), $sale, (string) $sale['sale_time'], (int) $sale['employee_id']);
        $data['void'] = $this->void_mark($sale);
        $data['can_send'] = $data['can_send'] && $data['void'] === null; // a voided sale is not emailed (#97)
        if ($data['machine'] !== null) {
            $data['machine']['reprint'] = $this->reprint_time();
        }
        $kind = AppConfig::get('invoice_type') === 'tax_invoice' ? 'tax_invoice' : 'invoice';
        $data['title'] = Lang::line($kind === 'tax_invoice' ? 'sales_tax_invoice' : 'sales_invoice');
        $data['animate'] = false;
        $data['print_after_sale'] = false;
        $data['auto_email'] = false;
        $this->templates->radiance([
            'title' => $data['title'],
            'view_module' => 'sales',
            'view_file' => 'document',
            'receipt' => $data + ['kind' => $kind],
            'dialog_html' => $this->table->dialog(),
        ]);
    }

    /** POST sales/send_receipt/<id>: the receipt to the customer's email (Sales::send_receipt) */
    public function send_receipt(): void
    {
        $this->require_post();
        $this->open(false);
        $this->send_mail('receipt');
    }

    /** POST sales/send_pdf/<id>/<invoice|quote|work_order>: the document to the customer's email (no PDF: in the mail) */
    public function send_pdf(): void
    {
        $this->require_post();
        $this->open(false);
        $type = explode('?', (string) (SEGMENTS[4] ?? 'invoice'))[0];
        $this->send_mail(in_array($type, ['invoice', 'quote', 'work_order'], true) ? $type : 'invoice');
    }

    /**
     * POST sales/discard_suspended_sale: the quote / work order just printed is canceled (Sale::delete_suspended_sale;
     * a POST, never a plain link)
     */
    public function discard_suspended_sale(): void
    {
        $this->require_post();
        $this->open();
        $sale_id = (int) ($this->register->suspended_id ?? 0);
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale !== null && (int) $sale['sale_status'] === SaveRows::SUSPENDED) {
            $this->write(fn () => (new SaveRows($this->register->shop, $this->store, (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')))->update_sale_status($sale_id, SaveRows::CANCELED, $this->person_id));
        }
        $this->register->suspended_id = null;
        $this->save_state();
        redirect(BASE_URL . 'sales');
    }

    // =========================================================================================================
    // Register actions (POST, HTMX)
    // =========================================================================================================

    public function change_mode(): void
    {
        $this->act(function (): array {
            $location = (int) $this->post('stock_location');
            if ($location > 0 && $location !== $this->register->location && isset($this->locations()[$location])) {
                $this->register->location = $location;
                $_SESSION['rpos_sale_location'] = $location;
                $this->cash = null; // the other branch's drawer (#165)
            }
            $mode = $this->post('mode');

            return $this->register->change_mode(isset($this->modes()[$mode]) ? $mode : $this->register->get_mode());
        });
    }

    public function add(): void
    {
        $this->act(function (): array {
            $item = trim($this->post('item'));
            // another cashier's held sale is never returned by its number (#219): refused as Resume is, said plainly and
            // logged; the cart on this register stays as it was
            $sale = $this->register->get_mode() === 'return' ? $this->receipt_sale($item) : null;
            if ($this->held_by_another($sale)) {
                $this->refuse(403, $this->held_refusal((int) $sale['sale_id'], 'return'));
            }
            // an item just made in New item was never sold, so it is never returned (owner, 2026-11-09: "bawal mag return
            // ng product na hindi pa naman na cecreate"): Return mode hides New item, and a form saved after the mode
            // changed (another tab) adds nothing (ts/rpos-sales.ts sends new_item)
            if ($this->post('new_item') === '1' && $this->register->get_mode() === 'return') {
                $this->refuse(409, Lang::line('rpos_sales_new_item_no_return'));
            }
            // the opening cash first (#94): a scan from a register drawn before is kept on the card, not lost
            if ($this->cash_blocked()) {
                $this->cash_item = mb_substr($item, 0, 255);

                return $this->register->index();
            }

            return $this->register->add($item);
        });
    }

    /**
     * POST sales/open_cash (#94): "Open the cash count first". The opening cash typed on the card (the shop's number
     * format, 0.00 or more) opens the cashier's own cash count now, exactly as the Cash count screen's New does
     * (Cashup_store::open_for: never a second one), then the register; a scan the card kept is added. Anything to fix
     * is said on the card. Nothing is opened when the shop does not ask for it or the cashier needs no count.
     */
    public function open_cash(): void
    {
        $this->require_post();
        $this->open();
        $item = mb_substr(trim($this->post('item')), 0, 255);
        if (!$this->cash_blocked()) {
            $page = $item !== '' ? $this->register->add($item) : $this->register->index();
            $this->save_state();
            $this->respond($page);

            return;
        }
        $text = trim($this->post('open_amount_cash'));
        $amount = Office_rules::amount($text, true);
        $error = Office_rules::amount_error($amount, 'cashups_open_amount_cash', 'rpos_cashups_open_amount_required', 'cashups_amount_number');
        if ($error === null && $amount < 0) {
            $error = ['rpos_cashups_open_negative', []];
        }
        // #212: each wallet's balance from its app at every opening, while e-wallets are on
        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $wallets = $this->opening_wallets();
        $counts = $wallets !== [] ? (new Wallet_store($this->db))->typed_counts($wallets, $_POST, $now) : [];
        $wallet_remark = trim($this->post('wallet_remark'));
        $wallet_errors = $wallets !== [] ? Wallet_store::opening_errors($counts, $wallet_remark) : [];
        if ($error === null && $wallet_errors !== []) {
            $error = reset($wallet_errors);
        }
        if ($error === null) {
            try {
                $cashups = new Cashup_store($this->db);
                $opened = (int) $this->db->transaction(function () use ($cashups, $amount, $now, $counts, $wallet_remark): int {
                    $opened = $cashups->open_for($this->person_id, $amount, $now, $this->register->location);
                    $cashups->wallets()->keep_counts($counts, $opened, Wallet_store::OPENING, $wallet_remark, $this->person_id, $now);

                    return $opened;
                });
                $shift = $cashups->shift_number((array) $cashups->cashup($opened));
                $this->cash = null;
            } catch (\Throwable $e) {
                error_log('radiance-pos sales/open_cash: ' . $e->getMessage());
                $error = ['cashups_error_adding_updating', []];
            }
        }
        if ($error !== null) {
            $card = ['error' => Office_rules::message($error), 'text' => $text, 'item' => $item, 'wallets' => $counts, 'wallet_remark' => $wallet_remark, 'wallet_errors' => $wallet_errors];
            if ($this->htmx()) {
                echo $this->register_html($this->register->index(), $card);

                return;
            }
            $_SESSION[self::CASH_FLASH] = $card;
            redirect(BASE_URL . 'sales');

            return;
        }
        $page = $item !== '' ? $this->register->add($item) : $this->register->index();
        if (empty($page['error']) && empty($page['success'])) {
            $page['success'] = Lang::line('rpos_cashups_opened', (string) ($shift ?? 1), Cashup_settings::currency($amount));
        }
        $this->save_state();
        $this->respond($page);
    }

    public function edit_item(): void
    {
        $this->act(function (): array {
            $key = (int) segment(3);
            $line = $this->register->cart->lines[$key] ?? null;
            $post = [];
            foreach (['price', 'quantity', 'discount', 'description', 'serialnumber', 'discounted_total'] as $field) {
                if (array_key_exists($field, $_POST)) {
                    $post[$field] = $this->post($field);
                }
            }
            if (array_key_exists('discount_type', $_POST)) {
                $post['discount_type'] = $this->post('discount_type') === '1' ? '1' : '0';
            }
            if ($line !== null) {
                $display = $this->register->display();
                // what the page did not offer to change is what the line already has (never a hidden field)
                if (!$this->can_change_price()) {
                    $post['price'] = $display->currency_no_money($line->price);
                }
                if ($line->is_serialized) {
                    $post['quantity'] = $line->quantity->text();
                } else {
                    $post['serialnumber'] = '';
                }
                // no alternate description any more (owner, 2026-11-08): the line keeps its own
                $post['description'] = $line->description;
                if ($line->item_type !== Cart::ITEM_AMOUNT_ENTRY) {
                    unset($post['discounted_total']);
                }
                $post['location'] = (string) $line->item_location;
                $post += ['price' => '', 'quantity' => '', 'discount' => '', 'description' => '', 'serialnumber' => ''];
            }

            return $this->register->edit_item($key, $post);
        });
    }

    public function delete_item(): void
    {
        $this->act(fn () => $this->register->delete_item((int) segment(3)));
    }

    public function select_customer(): void
    {
        $this->act(fn () => $this->register->select_customer(trim($this->post('customer'))));
    }

    public function remove_customer(): void
    {
        $this->act(fn () => $this->register->remove_customer());
    }

    public function add_payment(): void
    {
        $this->act(function (): array {
            $type = $this->post('payment_type');
            if (!isset($this->payment_options()[$type])) {
                $type = Payment::CASH;
            }

            return $this->register->add_payment($type, $this->post('amount_tendered'));
        });
    }

    public function delete_payment(): void
    {
        $this->act(fn () => $this->register->delete_payment(rawurlencode($this->post('payment_id'))));
    }

    public function set_payment_type(): void
    {
        $this->act(function (): array {
            $type = $this->post('selected_payment_type');

            return $this->register->set_payment_type(isset($this->payment_options()[$type]) ? $type : null);
        });
    }

    public function set_comment(): void
    {
        $this->quiet(fn () => $this->register->set_comment(mb_substr($this->post('comment'), 0, 65535)));
    }

    /** The customer panel's buyer fields (an SC, PWD, NAAC or Solo Parent customer), as typed */
    public function set_buyer(): void
    {
        $this->quiet(fn () => $this->register->set_buyer($this->posted_buyer()));
    }

    public function set_invoice_number(): void
    {
        $this->quiet(fn () => $this->register->set_invoice_number(mb_substr($this->post('sales_invoice_number'), 0, 32)));
    }

    /** #350: a return's receipt and reason as typed beside Complete (kept; checked at Complete) */
    public function set_return(): void
    {
        $this->quiet(fn () => $this->register->set_return(...$this->posted_return()));
    }

    /** #350: a scan's Enter (or a typed one) in the return's receipt box: kept, then checked against the receipt now */
    public function check_return(): void
    {
        $this->act(function (): array {
            $this->register->set_return(...$this->posted_return());

            return $this->register->check_return();
        });
    }

    public function set_price_work_orders(): void
    {
        $this->quiet(fn () => $this->register->set_price_work_orders($this->post('price_work_orders') === 'true' ? 'true' : 'false'));
    }

    public function set_email_receipt(): void
    {
        $this->quiet(function (): void {
            $_SESSION['rpos_sale_email_receipt'] = $this->post('email_receipt') === 'true' ? 'true' : 'false';
        });
    }

    public function set_print_after_sale(): void
    {
        $this->quiet(function (): void {
            $_SESSION['rpos_sales_print_after_sale'] = $this->post('sales_print_after_sale') === 'true' ? 'true' : 'false';
        });
    }

    /** Sales::complete(): saved in one transaction; the receipt opens by HX-Redirect, an error stays on the register */
    public function complete(): void
    {
        $this->require_post();
        $this->open();
        $this->table_gate(false);
        if (empty($_SESSION[self::CAN_COMPLETE])) {
            // the register on screen did not offer Complete (e.g. a line edit cleared the payments meanwhile)
            $this->respond($this->register->index());

            return;
        }
        // the buyer fields as they are on screen (Complete sends them: a field typed just before the click counts)
        $this->register->set_buyer($this->posted_buyer());
        // and a return's receipt and reason (#350), the same way
        if (array_key_exists('return_receipt', $_POST)) {
            $this->register->set_return(...$this->posted_return());
        }
        $page = $this->write(fn () => $this->register->complete());
        if ($page === null) {
            $page = $this->register->index();
            $page['error'] = ['key' => 'sales_transaction_failed'];
        }
        if ($page['view'] === 'sales/register') {
            $this->save_state();
            $this->respond($page);

            return;
        }
        $this->save_state();
        $_SESSION[self::RECEIPT] = serialize([
            'page' => $page,
            'time' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'print_after_sale' => $this->print_after_sale(),
            'email_receipt' => $this->email_receipt(),
        ]);
        $url = BASE_URL . 'sales/receipt/' . (int) $page['sale_id_num'];
        if ($this->htmx()) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    public function suspend(): void
    {
        $this->act(fn () => $this->register->suspend(), true, 'register');
    }

    /**
     * POST sales/open_table (#392, T5): the register works on the table_id posted: its active order comes into the cart (a
     * second open of a busy table resumes that one order, never a second), or a free table takes the cart; refused 403 without
     * tables_serve, and in a shop without tables (core/Features: 403 "not in this shop" while the admin has them off)
     */
    public function open_table(): void
    {
        $this->act(function (): array {
            // the opening cash first (#94), as Resume: the held order stays held until the cash count is open
            if ($this->cash_blocked()) {
                return $this->register->index();
            }

            return $this->register->open_table((int) $this->post('table_id'));
        }, true, 'always');
    }

    /**
     * GET sales/table_orders (#392, T5): the floor as JSON for the register's Mesa picker (T6): every table of the shop in its
     * area's order, with its active order (who opened it, when, how many lines) or none. 403 without tables_serve.
     */
    public function table_orders(): void
    {
        $this->open(false);
        $this->table_gate(true);
        $rows = $this->db->select("SELECT t.dinner_table_id, t.name, t.area_id, t.seats, t.shape, o.order_id, o.sale_id, o.bill_no, o.state, o.channel, o.opened_by, o.opened_at,
                   p.first_name, p.last_name, (SELECT COUNT(*) FROM {sales_items} i WHERE i.sale_id = o.sale_id) AS lines
            FROM {dinner_tables} t
            LEFT JOIN {rpos_table_orders} o ON o.dinner_table_id = t.dinner_table_id AND o.state IN ('open', 'bill_asked')
            LEFT JOIN {people} p ON p.person_id = o.opened_by
            WHERE t.deleted = 0 ORDER BY t.area_id, t.sort, t.dinner_table_id, o.bill_no");
        $tables = [];
        foreach ($rows as $r) {
            $tables[] = ['table_id' => (int) $r['dinner_table_id'], 'name' => (string) $r['name'], 'area_id' => $r['area_id'] === null ? null : (int) $r['area_id'],
                'seats' => (int) $r['seats'], 'shape' => (string) $r['shape'],
                'status' => $r['order_id'] === null ? 'free' : ($r['state'] === 'bill_asked' ? 'bill_asked' : 'ordering'),
                'order' => $r['order_id'] === null ? null : ['order_id' => (int) $r['order_id'], 'sale_id' => (int) $r['sale_id'], 'bill_no' => (int) $r['bill_no'],
                    'channel' => (string) $r['channel'], 'opened_by' => (int) $r['opened_by'], 'server' => trim($r['first_name'] . ' ' . $r['last_name']),
                    'opened_at' => (string) $r['opened_at'], 'lines' => (int) $r['lines']]];
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['tables' => $tables], JSON_UNESCAPED_UNICODE);
    }

    public function unsuspend(): void
    {
        $this->act(function (): array {
            // only a suspended sale comes back (fixed: never any sale id, so a completed sale is never resumed
            // and saved again, taking its stock twice)
            $sale_id = (int) $this->post('suspended_sale_id');
            $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
            // another cashier's held sale is never taken by its id (#218): refused, said plainly and logged; the cart
            // on this register stays as it was
            if ($this->held_by_another($sale)) {
                $table = $this->is_table_order($sale);
                \Radiance\Activity::log($this->db, 'sale.refused', 'sales', $sale_id, 'POS ' . $sale_id . ($table ? ' · table order, no tables_serve' : ' · held by another cashier'));
                $this->refuse(403, Lang::line($table ? 'rpos_sales_table_not_served' : 'rpos_sales_held_not_yours'));
            }
            // the opening cash first (#94): the suspended sale stays suspended until the cash count is open
            if ($this->cash_blocked()) {
                return $this->register->index();
            }

            return $sale !== null && (int) $sale['sale_status'] === SaveRows::SUSPENDED ? $this->register->unsuspend($sale_id) : $this->register->index();
        });
    }

    public function cancel(): void
    {
        $this->act(fn () => $this->register->cancel(), true, 'register');
    }

    // =========================================================================================================
    // Daily Sales plumbing
    // =========================================================================================================

    /**
     * Daily Sales and the Update dialog need reports_sales (on the list, the edit and the
     * save: never anyone with just the sales module). Without "See the whole shop's sales" (#96) the list, its totals,
     * its payments summary, its export, the Update dialog and Delete / Restore are the person's own sales only.
     */
    private function open_takings(): void
    {
        $this->open(false);
        foreach (['bootstrap_tables', 'datepicker', 'rpos_table', 'common'] as $file) {
            Lang::load($file);
        }
        if (!Grants::has($this->db, $this->person_id, 'reports_sales')) {
            $message = \Radiance\Refusal::no_permission(Lang::line('sales_takings'), $this->db, $this->person_id);
            http_response_code(403);
            if ($this->htmx()) {
                $this->toast('danger', $message);
                header('HX-Reswap: none');
                exit;
            }
            $this->templates->radiance(['title' => Lang::line('sales_takings'), 'view_module' => 'sales', 'view_file' => 'refused', 'message' => $message]);
            exit;
        }
    }

    /** The request's filters (Sales::search); the person's own sales only when they may not see the shop's (#96) */
    private function takings_filters(array $get): array
    {
        return Sales_list::filters(
            $get,
            (new DateTimeImmutable('today'))->format('Y-m-d'),
            AppConfig::enabled('invoice_enable'),
            fn (int $id): bool => $this->store->rows('sales', ['sale_id' => $id]) !== [],
            function (string $number): ?int {
                $row = $this->store->rows('sales', ['invoice_number' => $number])[0] ?? null;

                return $row === null ? null : (int) $row['sale_id'];
            },
            $this->own_sales_only()
        );
    }

    /**
     * The person whose sales alone Daily Sales shows (#96; owner, 2026-10-25: "they should only be able to see their own
     * sales at all times"): the signed-in one, unless they may see the whole shop's sales (core/Grants::shop_sales)
     */
    private function own_sales_only(): ?int
    {
        return Grants::shop_sales($this->db, $this->person_id) ? null : $this->person_id;
    }

    /** A sale this person may open in Daily Sales' Update dialog: any, or with own_sales_only() one they rang up */
    private function may_open_sale(int $sale_id): bool
    {
        $own = $this->own_sales_only();

        return $own === null || (int) ($this->db->value('SELECT employee_id FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]) ?? 0) === $own;
    }

    /**
     * The person whose plain held sales alone the On hold list shows and Resume takes (#218): the signed-in one, unless
     * they hold the Employees module (the owner, an admin: every held sale, with its cashier's name, so a hold left
     * behind can be cleared)
     */
    private function own_holds_only(): ?int
    {
        return Grants::has_module($this->db, $this->person_id, 'employees') ? null : $this->person_id;
    }

    /** Whether this person may serve tables (#392): the grant tables_serve, which counts for nothing while the tables feature is off */
    private function serves_tables(): bool
    {
        return Grants::has($this->db, $this->person_id, Grants::TABLES_SERVE);
    }

    /** Whether a sale (its sales row) is a table's active order (#392); a sale with no table, or a shop with tables off, never touches rpos_table_orders */
    private function is_table_order(?array $sale): bool
    {
        if ($sale === null || ($sale['dinner_table_id'] ?? null) === null || !AppConfig::enabled('dinner_table_enable')) {
            return false;
        }
        $order = $this->store->table_order((int) $sale['sale_id']);

        return $order !== null && in_array($order['state'], ['open', 'bill_asked'], true);
    }

    /**
     * A table's order is the floor's, never anyone's (#392): $always (a table address), or the register's sale being one
     * (its table_id), needs tables_serve; refused 403, said plainly and logged, and nothing changes
     */
    private function table_gate(bool $always): void
    {
        if (($always || $this->register->table_id !== null) && !$this->serves_tables()) {
            \Radiance\Activity::log($this->db, 'sale.refused', 'sales', (int) $this->register->sale_id, 'tables · no tables_serve');
            $this->refuse(403, Lang::line('rpos_sales_table_not_served'));
        }
    }

    /** Whether this person may resume a suspended sale (its sales row): a quote or work order anyone, a plain hold own_holds_only() */
    private function may_resume(array $sale): bool
    {
        // a table's order (#392): the floor's, for whoever has tables_serve, whoever opened it; for no one else
        if ($this->is_table_order($sale)) {
            return $this->serves_tables();
        }
        $own = $this->own_holds_only();

        return $own === null || in_array((int) $sale['sale_type'], self::SHARED_HOLDS, true) || (int) $sale['employee_id'] === $own;
    }

    /**
     * Whether a sale (its sales row) is another cashier's held sale this person may not resume (may_resume), so may not
     * open by its number either (#219): Return, its receipt, invoice and email, Daily Sales' Update. A completed or voided
     * sale, a quote or work order, one's own hold, anything for whoever holds Employees: never
     */
    private function held_by_another(?array $sale): bool
    {
        return $sale !== null && (int) $sale['sale_status'] === SaveRows::SUSPENDED && !$this->may_resume($sale);
    }

    /** The words refusing another cashier's held sale on $path (#219: return, receipt, invoice, email, update), logged */
    private function held_refusal(int $sale_id, string $path): string
    {
        \Radiance\Activity::log($this->db, 'sale.refused', 'sales', $sale_id, 'POS ' . $sale_id . ' · held by another cashier · ' . $path);

        return Lang::line('rpos_sales_held_not_yours_open');
    }

    /** A refusal answered as a toast (#219: Daily Sales' Update, Send by email): 403; plain text for a hand-made request */
    private function refuse_toast(string $message): void
    {
        http_response_code(403);
        if ($this->htmx()) {
            $this->toast('danger', $message);
            header('HX-Reswap: none');

            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }

    /** The list (the sales' headers and rows) */
    private function takings_list(array $get): Table_list
    {
        $filters = $this->takings_filters($get);
        $display = $this->register->display();
        $deleted = $filters['flags']['only_deleted'];
        $invoices = AppConfig::enabled('invoice_enable');
        $format = AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A');
        $L = static fn (string $key): string => Lang::line($key);
        $e4 = static fn (?int $v): ?Num => $v === null ? null : Num::scaled($v, 4);
        $cents = static fn (?int $v): ?Num => $v === null ? null : Num::scaled($v, 2);
        // the cell as the list shows it (to_currency: empty for none)
        $money = static fn (string $key, callable $num): array => [
            'value' => static fn (array $r): string => !empty($r['_total']) ? '<b>' . rpos_e($display->currency($num($r[$key]) ?? Num::zero())) . '</b>' : rpos_e(($n = $num($r[$key])) === null ? '' : $display->currency($n)),
        ];
        $dash = static fn (callable $cell): callable => static fn (array $r): string => !empty($r['_total']) ? '-' : $cell($r);
        $columns = [
            'sale_id' => ['title' => $L('common_id'), 'value' => static fn (array $r): string => !empty($r['_total']) ? '-' : (string) (int) $r['sale_id']],
            'sale_time' => [
                'title' => $L('sales_sale_time'),
                'value' => static fn (array $r): string => !empty($r['_total']) ? '<b>' . rpos_t('sales_total') . '</b>' : rpos_e(date($format, strtotime((string) $r['sale_time']) ?: 0)),
            ],
            'customer_name' => ['title' => $L('customers_customer'), 'value' => $dash(static fn (array $r): string => rpos_e((string) ($r['customer_name'] ?? '')))],
            'amount_due' => ['title' => $L('sales_amount_due')] + $money('amount_due_e4', $e4),
            'amount_tendered' => ['title' => $L('sales_amount_tendered')] + $money('paid', $cents),
            'change_due' => ['title' => $L('sales_change_due')] + $money('change_due_e4', $e4),
            'payment_type' => ['title' => $L('sales_payment_type'), 'value' => $dash(static fn (array $r): string => rpos_e((string) ($r['payment_type'] ?? '')))],
        ];
        if ($invoices) {
            $columns['invoice_number'] = ['title' => $L('sales_invoice_number'), 'value' => $dash(static fn (array $r): string => rpos_e((string) ($r['invoice_number'] ?? '')))];
            // headed by a no-break space, an '&nbsp' title (the export reads it: JSON writes 0 for it)
            $columns['invoice'] = ['title' => "\u{00A0}", 'action' => true, 'class' => 'print_hide rpos-sales-link', 'value' => $dash(static fn (array $r): string => empty($r['invoice_number']) ? ''
                : '<a href="' . rpos_e(rpos_url('sales/invoice/' . (int) $r['sale_id'])) . '" title="' . rpos_t('sales_show_invoice') . '" aria-label="' . rpos_t('sales_show_invoice') . '"><span class="glyphicon glyphicon-list-alt"></span></a>')];
        }
        $columns['receipt'] = ['title' => "\u{00A0}", 'action' => true, 'class' => 'print_hide rpos-sales-link', 'value' => $dash(static fn (array $r): string => '<a href="' . rpos_e(rpos_url('sales/receipt/' . (int) $r['sale_id'])) . '" title="' . rpos_t('sales_show_receipt') . '" aria-label="' . rpos_t('sales_show_receipt') . '"><span class="glyphicon glyphicon-usd"></span></a>')];
        // a completed or voided sale opens read-only (#97): Close, and Void (with a reason) for a sale not voided yet
        Lang::load('rpos_void');
        $buttons = $deleted ? [] : ['void' => $L('rpos_void_button')];
        $columns['edit'] = ['title' => '', 'card' => 'open', 'value' => $dash(static fn (array $r): string => Table_list::dialog_link(rpos_url('sales/edit/' . (int) $r['sale_id']), $L('rpos_void_view_title'), '<span class="glyphicon glyphicon-file"></span>', $buttons))];

        return $this->table->define([
            'id' => 'sales',
            'url' => rpos_url('sales/search'),
            'export_name' => 'sales',
            'query' => $this->table->query(Sales_list::spec($filters, (int) AppConfig::get('currency_decimals', '2'))),
            'key' => 'sale_id',
            'page_size' => (int) AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id,
            'no_rows' => $L('sales_no_sales_to_display'),
            // #156: other dates or a filter narrow it; none yet: back to the register
            'filtered' => in_array(true, $filters['flags'], true) || $filters['start_date'] !== date('Y-m-d') || $filters['end_date'] !== date('Y-m-d'),
            'clear_url' => rpos_url('sales/manage'),
            'next' => Table_list::next([[rpos_url('sales'), Lang::line('module_sales'), null]], $this->db, $this->person_id, 'sales'),
            // no bulk action: a sale is voided one at a time, from its dialog, with its own reason (#97)
            'selectable' => false,
            // the page's Total row under the sales (get_sale_data_last_row); the export takes it too
            'prepare' => fn (array $rows): array => $rows === [] ? $rows : array_merge($rows, [['sale_id' => '-', '_total' => true] + Sales_list::page_totals($rows) + ['sale_time' => '', 'payment_type' => null]]),
            'columns' => $columns,
            'card_line' => static function (array $r) use ($display, $e4): string {
                if (!empty($r['_total'])) {
                    return rpos_e($display->currency($e4((int) $r['amount_due_e4']) ?? Num::zero()));
                }

                return implode(' · ', array_filter(['POS ' . (int) $r['sale_id'], rpos_e($display->currency($e4((int) $r['amount_due_e4']) ?? Num::zero())), rpos_e((string) ($r['payment_type'] ?? '')), rpos_e((string) ($r['customer_name'] ?? ''))], static fn (string $s): bool => $s !== ''));
            },
        ]);
    }

    /** The list's #toolbar: the date range, the "[Select]" filters (no Delete / Restore, #97) */
    private function takings_toolbar(array $get): string
    {
        $filters = $this->takings_filters($get);
        $ranges = [];
        require_once __DIR__ . '/../items/Items_list.php';
        foreach (Items_list::date_ranges(new DateTimeImmutable('today'), (int) AppConfig::get('financial_year', '1')) as $key => $range) {
            $ranges[Lang::line($key)] = $range;
        }

        $own = null;
        if ($filters['employee'] !== null) {
            $person = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $filters['employee']]) ?? [];
            $own = trim((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? ''));
        }

        return (string) $this->view('manage_toolbar', [
            'own_name' => $own,
            'filters' => $filters,
            'ranges' => $ranges,
            'date_format' => AppConfig::get('dateformat', 'm/d/Y'),
            'filter_labels' => array_map(static fn (string $key): string => Lang::line($key), Sales_list::FILTERS),
        ], true);
    }

    /** The rows for $get (the list's own request), the summary out of band */
    private function takings_rows(array $get): void
    {
        $list = $this->takings_list($get);
        $result = $list->fetch($this->db, $get);
        echo $this->takings_body($list->body($result, true));
        echo $this->takings_summary($get, true, $result['total'] > 0);
    }

    /** The Total row has no tick box (its first cell is empty) */
    private function takings_body(string $html): string
    {
        return (string) preg_replace('#<label><input data-index="\d+" name="ids\[\]" value="-" type="checkbox" aria-label="-"><span></span></label>#', '', $html);
    }

    /**
     * The payments summary under the table (get_sales_manage_payments_summary), shown while the list has rows (an
     * empty list empties it, never leaving the previous day's figures standing)
     */
    private function takings_summary(array $get, bool $oob, bool $rows): string
    {
        $summary = null;
        if ($rows) {
            [$sql, $params] = Sales_list::summary_sql($this->takings_filters($get));
            $summary = Sales_list::summary($this->db->select($sql, $params), Payment::GIFT_CARD);
        }

        return (string) $this->view('payment_summary', ['summary' => $summary, 'display' => $this->register->display(), 'oob' => $oob], true);
    }

    private function editor(): Sales_edit
    {
        return new Sales_edit($this->db, $this->store, $this->register->shop);
    }

    /**
     * The Update dialog: the stored sale, or what was sent back with what to fix
     * @param list<array> $errors language keys with their arguments
     */
    private function edit_form(array $form, array $posted, array $errors): string
    {
        $options = $this->edit_payment_options();

        return (string) $this->view('form', [
            'form' => $form,
            'posted' => $posted,
            'errors' => array_map(fn (array $e): string => Lang::line(...$e), $errors),
            'display' => $this->register->display(),
            'options' => $options,
            'new_options' => $options + [Sales_edit::UNASSIGNED => Lang::line('common_none_selected_text')],
            'invoice_enable' => AppConfig::enabled('invoice_enable'),
            'currency_symbol' => AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'date_format' => AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'),
            'can_mail' => Sales_mail::from_settings()->configured() && AppConfig::enabled('invoice_enable'),
        ], true);
    }

    /**
     * The payment types the Update dialog offers (Sale::get_payment_options(false)): the locale's order, no gift
     * card, Cash Adjustment when the shop rounds cash
     */
    private function edit_payment_options(): array
    {
        $options = [];
        foreach ($this->payment_options() as $value => $label) {
            if ($value === Lang::line('sales_giftcard') || $value === Lang::line('sales_rewards') || $value === Lang::line('sales_cash_deposit') || $value === Lang::line('sales_credit_deposit')) {
                continue;
            }
            $options[$value] = $label;
        }
        if ($this->register->shop->cash_rounding()) {
            $options[Payment::CASH_ADJUSTMENT] = Lang::line('sales_cash_adjustment');
        }

        return $options;
    }

    /**
     * A completed or voided sale's dialog (#97, views/sales/sale_locked.php): read-only, its receipt, invoice and Share,
     * its notes, and Void with a reason while it may be voided (sales_delete, completed, its Z not closed)
     * @param list<array> $errors language keys with their arguments
     */
    private function locked_form(array $form, array $errors): string
    {
        Lang::load('rpos_void');
        Lang::load('rpos_chat');
        Lang::load('rpos_return');
        $sale = $form['sale'];
        $completed = (int) $sale['sale_status'] === SaveRows::COMPLETED;
        $info = $form['info'];

        return (string) $this->view('sale_locked', [
            'form' => $form,
            'posted' => $_POST,
            'errors' => array_map(fn (array $e): string => Lang::line(...$e), $errors),
            'display' => $this->register->display(),
            'document' => (new Bir_machines($this->db))->receipt((int) $sale['sale_id']),
            'total' => $info !== null ? $this->register->display()->currency($info['amount_due']) : '',
            'can_void' => $completed && $form['closed_z'] === null && Grants::has($this->db, $this->person_id, 'sales_delete'),
            'may_void' => Grants::has($this->db, $this->person_id, 'sales_delete'),
            'invoice_enable' => AppConfig::enabled('invoice_enable'),
            'can_mail' => $completed && Sales_mail::from_settings()->configured() && AppConfig::enabled('invoice_enable'),
            'date_format' => AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'),
        ], true);
    }

    /**
     * Void (the dialog's footer, rpos_action void, sales_delete): the reason checked, the sale voided (Sales_edit::void),
     * then the same dialog again showing the void, with its slip to print; what to fix comes back in the dialog
     */
    private function void_sale(int $sale_id, array $form): void
    {
        Lang::load('rpos_void');
        if (!Grants::has($this->db, $this->person_id, 'sales_delete')) {
            \Radiance\Activity::log($this->db, 'sale.refused', 'sales', $sale_id, 'POS ' . $sale_id . ' · void without sales_delete');
            http_response_code(403);
            $this->toast('danger', Lang::line('sales_not_authorized'));
            header('HX-Reswap: none');

            return;
        }
        try {
            $result = $this->editor()->void($sale_id, $this->person_id, (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'), $_POST['void_reason'] ?? null, $_POST['void_text'] ?? null);
        } catch (Sales_locked) {
            $result = ['errors' => [['rpos_void_already']], 'void' => null];
        } catch (\Throwable $e) {
            error_log('radiance-pos sales/void: ' . $e->getMessage());
            $result = ['errors' => [['sales_unsuccessfully_deleted']], 'void' => null];
        }
        $form = $this->editor()->form($sale_id) ?? $form;
        if ($result['errors'] !== []) {
            // a suspended sale (not an invoice yet) is canceled at the register: its own dialog says so
            echo $form['locked'] ? $this->locked_form($form, $result['errors']) : $this->edit_form($form, [], $result['errors']);

            return;
        }
        $void = $result['void'];
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => Lang::line('rpos_void_done', 'POS ' . $sale_id, $void !== null && $void['number'] !== null ? 'VOID No. ' . Bir_machines::number((int) $void['number']) : 'VOID'),
                // the next step (#159): the sale rung again, right, at the register
                'next' => [['label' => Lang::line('rpos_void_next_ring'), 'href' => rpos_url('sales')]]],
            'rpos-table-refresh' => ['table' => 'sales'],
        ]);
        echo $this->locked_form($form, []);
    }

    /**
     * A change of a completed or voided sale, or a Delete / Restore, refused (#97): 409 with the reason in plain
     * words (a toast for the screen, the same text for a hand-made POST), and logged as refused
     * @param list<int> $ids
     */
    private function refuse_change(array $ids, string $key): void
    {
        Lang::load('rpos_void');
        $message = Lang::line($key);
        \Radiance\Activity::log($this->db, 'sale.refused', 'sales', count($ids) === 1 ? (string) $ids[0] : '', ($ids !== [] ? 'POS ' . implode(', POS ', $ids) . ' · ' : '') . $key);
        http_response_code(409);
        if ($this->htmx()) {
            $this->toast('danger', $message);
            header('HX-Reswap: none');

            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }

    /**
     * What a reprint of a voided sale prints (#97): "VOID", the void's number, when and why; null for a sale that is not
     * voided. A sale canceled before the voids were recorded (#86) is VOID without a number.
     */
    private function void_mark(array $sale): ?array
    {
        if ((int) $sale['sale_status'] !== SaveRows::CANCELED) {
            return null;
        }
        Lang::load('rpos_void');
        $void = \Radiance\Pos\Voids::latest($this->db, (int) $sale['sale_id']);
        $format = AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A');

        return [
            'number' => $void !== null && $void['number'] !== null ? 'VOID No. ' . Bir_machines::number((int) $void['number']) : null,
            'at' => $void !== null ? date($format, strtotime((string) $void['voided_at']) ?: 0) : null,
            'reason' => $void !== null && $void['reason_code'] !== null ? Lang::line('rpos_void_reason_' . $void['reason_code']) . ($void['reason_text'] !== '' ? ': ' . $void['reason_text'] : '') : null,
            'slip' => rpos_url('sales/void_slip/' . (int) $sale['sale_id']),
        ];
    }

    /** @return list<int> the ticked sale ids (ids[]) */
    private function posted_ids(): array
    {
        $ids = [];
        foreach (is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [] as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** The id in sales/<method>/{id} (Trongate keeps the query string on the last segment) */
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

    /** The currency symbol after the amount (number_locale), as the item form decides it */
    private function currency_after(): bool
    {
        $formatter = new \NumberFormatter(AppConfig::get('number_locale', 'en_PH') ?: 'en_PH', \NumberFormatter::CURRENCY);
        $pattern = (string) $formatter->getPattern();

        return strpos($pattern, '¤') !== false && strpos($pattern, '¤') > strpos($pattern, '#');
    }

    /** Customers::suggest (first / last / full name, email, phone, company; not deleted; by last name) */
    private function customer_suggestions(string $term): array
    {
        $suggestions = [];
        if ($term !== '') {
            $rows = $this->db->select(
                "SELECT c.person_id, p.first_name, p.last_name, p.phone_number, c.company_name
                 FROM {customers} c JOIN {people} p ON p.person_id = c.person_id
                 WHERE c.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!'
                    OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!' OR p.email LIKE :t ESCAPE '!'
                    OR p.phone_number LIKE :t ESCAPE '!' OR c.company_name LIKE :t ESCAPE '!')
                 ORDER BY p.last_name LIMIT 25",
                ['t' => Table_query::like($term)]
            );
            foreach ($rows as $row) {
                $suggestions[] = ['value' => (string) $row['person_id'], 'label' => $row['first_name'] . ' ' . $row['last_name']
                    . (!empty($row['company_name']) ? ' [' . $row['company_name'] . ']' : '') . (!empty($row['phone_number']) ? ' [' . $row['phone_number'] . ']' : ''),
                    'name' => $row['first_name'] . ' ' . $row['last_name']];
            }
        }

        return $suggestions;
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /**
     * Opens the shop: the sales grant, the engine on the shop's file and the sale
     * from the session. $state false: a read-only request (suggestions, dialogs) that never saves the sale.
     */
    private function open(bool $state = true): void
    {
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $this->db = new Db();
        foreach (['sales', 'rpos_sales', 'rpos_return', 'giftcards', 'customers', 'employees'] as $file) {
            Lang::load($file);
        }
        if (!Grants::has_module($this->db, $this->person_id, 'sales')) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_sales'), $this->db, $this->person_id));
        }
        if ($this->db->driver() !== 'sqlite') {
            $this->refuse(503, Lang::line('rpos_sales_needs_sqlite'));
        }
        $this->store = new SqliteStore($this->db);
        $this->register = new Register($this->store, $this->person_id, new DateTimeImmutable('now'));
        RegisterState::load($this->register, isset($_SESSION[self::SESSION]) && is_string($_SESSION[self::SESSION]) ? $_SESSION[self::SESSION] : null);
        $locations = $this->locations();
        // no branch to sell from (#154; found by the sweep #151, the owner's dialog 2026-10-28: "Refuse until set"):
        // refused, the page and every action, never the shop's default branch as before
        if ($locations === []) {
            $this->refuse(403, Lang::line('rpos_sales_no_branch'), Grants::has_module($this->db, $this->person_id, 'employees')
                ? [rpos_url('employees'), Lang::line('rpos_sales_no_branch_open')] : null);
        }
        if (!isset($locations[$this->register->location])) {
            $chosen = (int) ($_SESSION['rpos_sale_location'] ?? 0);
            $this->register->location = isset($locations[$chosen]) ? $chosen : (int) array_key_first($locations);
        }
        // this PC keeps the register's branch for its time clock (#202): its sign-in page and top bar show that QR;
        // never from Radiance support's own session or a view-as, nor an access key's sign-in (#213)
        if (!\Radiance\Support::is($this->db, $this->person_id) && \Radiance\Support::viewing() === 0 && !\Radiance\AccessKey::is($this->db, $this->person_id)) {
            \Radiance\TimeClock::remember_pc((int) $this->register->location);
        }
        if ($this->register->employee === -1) {
            $this->register->employee = $this->person_id;
        }
        $this->machine = Bir_device::machine($this->db);
        $this->register->machine = $this->machine !== null ? new Bir_counter($this->db, (int) $this->machine['machine_id']) : null;
        // #350: every return here needs its reason and original receipt, checked, logged and told to the owner
        $this->register->return_rules = true;
    }

    /** A register action: the engine's page drawn again (the register partial for HTMX, else back to the page) */
    private function act(callable $action, bool $write = false, string $gate = ''): void
    {
        $this->require_post();
        $this->open();
        if ($gate !== '') {
            $this->table_gate($gate === 'always');
        }
        $page = $write ? $this->write($action) : $action();
        $this->save_state();
        $this->respond($page);
    }

    /** An action answered with nothing (comment, invoice number, check boxes) */
    private function quiet(callable $action): void
    {
        $this->require_post();
        $this->open();
        $action();
        $this->save_state();
        http_response_code(204);
    }

    /** Writes run in one store transaction (BEGIN IMMEDIATE); a lock that does not come in time is said plainly */
    private function write(callable $action): mixed
    {
        try {
            return $this->store->transaction($action);
        } catch (\PDOException $e) {
            if (stripos($e->getMessage(), 'locked') === false && stripos($e->getMessage(), 'busy') === false) {
                throw $e;
            }
            $page = $this->register->index();
            $page['error'] = Lang::line('rpos_sales_busy');

            return $page;
        }
    }

    private function respond(array $page): void
    {
        if ($this->htmx()) {
            echo $this->register_html($page);

            return;
        }
        $_SESSION[self::FLASH] = array_intersect_key($page, array_flip(['error', 'warning', 'success']));
        redirect(BASE_URL . 'sales');
    }

    private function save_state(): void
    {
        $_SESSION[self::SESSION] = RegisterState::save($this->register);
    }

    /**
     * The register partial (#rpos-register's content) for an engine page; "Open the cash count first" in its place
     * while Cashup_gate blocks (#94). $card: the card's error, the amount and the scan as posted.
     */
    private function register_html(array $page, array $card = []): string
    {
        if ($this->cash_blocked()) {
            $_SESSION[self::CAN_COMPLETE] = false;

            return (string) $this->view('cash_open', $this->cash_card($card), true);
        }
        $ui = $page['ui'] ?? [];
        $_SESSION[self::CAN_COMPLETE] = !empty($ui['complete_offered']);
        $data = $this->register_data($page);
        // a shift left open from an earlier day: said, never blocking (a night shift goes past midnight)
        $open = $this->cash_state()['open'];
        if (Cashup_gate::stale($open, (new DateTimeImmutable('today'))->format('Y-m-d'))) {
            $data['messages'][] = ['warning', Lang::line('rpos_cashups_open_stale', (string) (new Cashup_store($this->db))->shift_number($open), date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'), strtotime((string) $open['open_date']) ?: 0))];
        }

        return (string) $this->view('register', $data, true);
    }

    // =========================================================================================================
    // The opening cash before selling (#94)
    // =========================================================================================================

    /**
     * Whether the shop asks for the opening cash, whether this is "super", the open shift of the register's branch
     * (#110: one at a time, whoever opened it; #165: each branch its own); read once a request (open_cash() reads it again after opening), nothing at all while the
     * shop does not ask for it
     * @return array{required: bool, super: bool, open: ?array}
     */
    private function cash_state(): array
    {
        if ($this->cash === null) {
            $required = Cashup_settings::required();
            $this->cash = ['required' => $required, 'super' => false, 'open' => null];
            if ($required) {
                foreach (['cashups', 'rpos_cashups', 'rpos_office'] as $file) {
                    Lang::load($file);
                }
                $this->cash['super'] = Cashup_gate::is_super($this->db, $this->person_id);
                $this->cash['open'] = (new Cashup_store($this->db))->open_count(null, $this->register->location);
            }
        }

        return $this->cash;
    }

    /** Cashup_gate::blocks for this cashier and the sale as it is now */
    private function cash_blocked(): bool
    {
        if (!Cashup_settings::required() || $this->register->cart->count() > 0) {
            return false;
        }
        $cash = $this->cash_state();

        return Cashup_gate::blocks($cash['required'], $cash['super'], $this->register->cart->count(), $cash['open']);
    }

    /** The wallets an opening at the register's branch asks (#212): e-wallets on, the branch's and the shop's; [] off */
    private function opening_wallets(): array
    {
        return \Radiance\Wallets::on($this->db) ? (new Wallet_store($this->db))->wallets($this->register->location) : [];
    }

    /** What views/cash_open.php needs: the default amount, the cashier, the ways out (the last receipt, Daily Sales) */
    private function cash_card(array $card): array
    {
        if ($card === [] && isset($_SESSION[self::CASH_FLASH]) && is_array($_SESSION[self::CASH_FLASH])) {
            $card = $_SESSION[self::CASH_FLASH];
        }
        unset($_SESSION[self::CASH_FLASH]);
        $default = Cashup_settings::default_amount();
        $person = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $this->person_id]);
        $receipt = isset($_SESSION[self::RECEIPT]) && is_string($_SESSION[self::RECEIPT]) ? @unserialize($_SESSION[self::RECEIPT], ['allowed_classes' => [Num::class]]) : null;

        return [
            'shift' => count((new Cashup_store($this->db))->day_shifts((new DateTimeImmutable('today'))->format('Y-m-d'), $this->register->location)) + 1,
            'amount_text' => array_key_exists('text', $card) ? (string) $card['text'] : ($default !== null ? Cashup_settings::amount_text($default) : ''),
            'default_text' => $default !== null ? Cashup_settings::currency($default) : '',
            'error' => (string) ($card['error'] ?? ''),
            'item' => (string) ($card['item'] ?? $this->cash_item),
            'cashier' => trim(($person['first_name'] ?? '') . ' ' . ($person['last_name'] ?? '')),
            'currency_symbol' => AppConfig::get('currency_symbol', '₱'),
            'currency_after' => $this->currency_after(),
            'last_receipt' => is_array($receipt) && (int) ($receipt['page']['sale_id_num'] ?? 0) > 0 ? (int) $receipt['page']['sale_id_num'] : null,
            'can_takings' => Grants::has($this->db, $this->person_id, 'reports_sales'),
        ] + $this->cash_card_wallets($card);
    }

    /** The register's opening card's wallets (#212): each wallet's balance as typed, the remark; nothing while off */
    private function cash_card_wallets(array $card): array
    {
        $wallets = $this->opening_wallets();
        if ($wallets === []) {
            return [];
        }
        Lang::load('rpos_ewallet');
        $store = new Wallet_store($this->db);

        return ['wallets' => $card['wallets'] ?? $store->typed_counts($wallets, [], (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')),
            'wallet_remark' => (string) ($card['wallet_remark'] ?? ''), 'wallet_errors' => $card['wallet_errors'] ?? [],
            'money_text' => static fn (int $centavos): string => Cashup_settings::currency($centavos),
            'time_text' => static fn (string $stored): string => date(AppConfig::get('timeformat', 'h:i:s A'), strtotime($stored) ?: 0)];
    }

    private function partial(string $view, array $data): void
    {
        $data['view_module'] = 'sales';
        $this->view($view, $data);
    }

    /** What views/sales/register.php needs, from the engine's page and the shop's settings */
    private function register_data(array $page): array
    {
        $display = $this->register->display();
        $mode = (string) ($page['mode'] ?? $this->register->get_mode());
        $data = [
            'page' => $page,
            'display' => $display,
            'mode' => $mode,
            'modes' => $this->modes(),
            'locations' => $this->locations(),
            'location' => $this->register->location,
            'payment_options' => $this->payment_options(),
            'can_change_price' => $this->can_change_price(),
            'messages' => [],
            'customer' => null,
            'comment' => $this->register->comment,
            'print_after_sale' => $this->print_after_sale(),
            'invoice_enabled' => AppConfig::enabled('invoice_enable'),
            'currency_symbol' => AppConfig::get('currency_symbol', '₱'),
            'stock_names' => $this->stock_names(),
            'can_takings' => Grants::has($this->db, $this->person_id, 'reports_sales'),
            // New Item / New Customer only for whoever may use those screens (#152: a cashier got "403 Unexpected error")
            'can_new_item' => Grants::has_module($this->db, $this->person_id, 'items'),
            'can_new_customer' => Grants::has_module($this->db, $this->person_id, 'customers'),
            'can_mail' => Sales_mail::from_settings()->configured(),
            'email_receipt' => $this->email_receipt(),
            'machine' => $this->machine,
            // a shop with machines, on a device that is none: said to everyone on the register (#127; owner, 2026-10-27:
            // "Sell, warn everyone"), with the way to Settings for whoever may set it (the config grant)
            'machine_notice' => $this->machine === null && (new Bir_machines($this->db))->count() > 0,
            'machine_can_set' => Grants::has($this->db, $this->person_id, 'config'),
            // List or Tiles (#188): the person's own choice, else the shop's default
            'view' => RegisterView::of($this->db, $this->person_id),
            // #212: the Cash-in / Cash-out button beside Daily Sales
            'ewallet_button' => $this->ewallet_button(),
        ];
        foreach (['error' => 'danger', 'warning' => 'warning', 'success' => 'success'] as $key => $kind) {
            if (!empty($page[$key])) {
                $data['messages'][] = [$kind, $this->message($page[$key])];
            }
        }
        $data['mode_label'] = match ($mode) {
            'sale_invoice' => Lang::line('sales_invoice'),
            'sale_quote' => Lang::line('sales_quote'),
            'sale_work_order' => Lang::line('sales_work_order'),
            'return' => Lang::line('sales_return'),
            default => Lang::line('sales_receipt'),
        };
        $data['customer_required'] = Lang::line(in_array($mode, ['sale_invoice', 'sale_quote', 'sale_work_order'], true) ? 'sales_customer_required' : 'sales_customer_optional');
        if (isset($page['customer_id'])) {
            $row = $this->store->customer($page['customer_id']);
            if ($row !== null) {
                $location = (!empty($row['zip']) || !empty($row['city'])) ? $row['zip'] . ' ' . $row['city'] . "\n" . $row['state'] : '';
                $discount = $page['customer_discount'] instanceof Num ? $page['customer_discount'] : Num::zero();
                $data['customer'] = [
                    'id' => (int) $page['customer_id'],
                    'name' => !empty($row['company_name']) ? (string) $row['company_name'] : $row['first_name'] . ' ' . $row['last_name'],
                    'email' => (string) $row['email'],
                    'address' => (string) $row['address_1'],
                    'location' => $location,
                    'discount_code' => (string) ($row['discount_code'] ?? ''),
                    'discount' => (int) $row['discount_type'] === Line::FIXED ? $display->currency($discount) : $discount->text(2) . '%',
                    'rewards' => AppConfig::enabled('customer_reward_enable') ? ($page['customer_rewards'] ?? null) : null,
                    'total' => $display->currency($page['customer_total'] ?? Num::zero()),
                    // the special-discount buyer's ID, name and TIN (Register::buyer)
                    'buyer' => $page['buyer'] ?? null,
                ];
            }
        }

        return $data;
    }

    /** A printout's data (Sales_receipt::data) */
    private function receipt_data(array $page, array $sale, string $time, int $employee_id): array
    {
        return $this->receipts()->data($page, $sale, $time, $employee_id);
    }

    /** When a machine's invoice is printed again (#86): "REPRINT" and this, in the shop's date and time format */
    private function reprint_time(): string
    {
        return date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'));
    }

    private function receipts(): Sales_receipt
    {
        return new Sales_receipt($this->db, $this->store, $this->register, $this->person_id);
    }

    /** The page of the sale just completed (kept in the session until another sale), if it is this sale */
    private function fresh_receipt(int $sale_id): ?array
    {
        if (!isset($_SESSION[self::RECEIPT]) || !is_string($_SESSION[self::RECEIPT])) {
            return null;
        }
        $saved = @unserialize($_SESSION[self::RECEIPT], ['allowed_classes' => [Num::class]]);

        return is_array($saved) && (int) ($saved['page']['sale_id_num'] ?? 0) === $sale_id && $sale_id > 0 ? $saved : null;
    }

    /** Which document an engine page prints: invoice, tax_invoice, quote, work_order (an empty invoice type: invoice) */
    private function document_kind(string $view): string
    {
        return match (true) {
            str_contains($view, 'quote') => 'quote',
            str_contains($view, 'work_order') => 'work_order',
            str_contains($view, 'tax_invoice') => 'tax_invoice',
            default => 'invoice',
        };
    }

    /** The receipt page's "no such sale" (404); $refused: the words of a refusal in its place (403, #219) */
    private function not_found(?string $refused = null): void
    {
        http_response_code($refused === null ? 404 : 403);
        $this->templates->radiance(['title' => Lang::line('sales_receipt'), 'view_module' => 'sales', 'view_file' => 'not_found', 'message' => $refused]);
    }

    /**
     * Sales::send_receipt / send_pdf: the printout to the customer's email, when the shop has email set up. The
     * answer is a toast: sent to / not sent to <email>, or the customer has no email.
     */
    private function send_mail(string $type): void
    {
        // another cashier's held sale is not sent (#219)
        $sale_id = $this->url_id() ?? 0;
        if ($this->held_by_another($this->sale_row($sale_id))) {
            $this->refuse_toast($this->held_refusal($sale_id, 'email'));

            return;
        }
        $mail = $this->compose_mail($type);
        if ($mail === null) {
            $this->toast('danger', Lang::line('rpos_sales_receipt_not_found'));
            header('HX-Reswap: none');

            return;
        }
        [$to, $subject, $html] = $mail;
        $sender = Sales_mail::from_settings();
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->toast('danger', Lang::line($type === 'receipt' ? 'sales_receipt_no_email' : 'sales_invoice_no_email'));
        } elseif (!$sender->configured()) {
            $this->toast('danger', Lang::line('rpos_sales_mail_not_set_up'));
        } else {
            $sent = $sender->send($to, $subject, $html);
            $key = $type === 'receipt' ? ($sent ? 'sales_receipt_sent' : 'sales_receipt_unsent') : ($sent ? 'sales_' . $type . '_sent' : 'sales_' . $type . '_unsent');
            $this->toast($sent ? 'success' : 'danger', Lang::line($key) . ' ' . $to);
        }
        header('HX-Reswap: none');
    }

    /**
     * GET sales/email_preview/<id>/<receipt|invoice|quote|work_order>: the email exactly as it would go, in the
     * browser, sent to no one (owner, 2026-10-25: so a shop sees its own email, its logo and its colours; #79)
     */
    public function email_preview(): void
    {
        $this->open(false);
        // another cashier's held sale is not shown (#219): refused as its receipt is
        $sale_id = $this->url_id() ?? 0;
        if ($this->held_by_another($this->sale_row($sale_id))) {
            $this->not_found($this->held_refusal($sale_id, 'email'));

            return;
        }
        $type = explode('?', (string) (SEGMENTS[4] ?? 'receipt'))[0];
        $mail = $this->compose_mail(in_array($type, ['receipt', 'invoice', 'quote', 'work_order'], true) ? $type : 'receipt');
        if ($mail === null) {
            http_response_code(404);
            exit;
        }
        [$to, $subject, $html] = $mail;
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        $banner = '<div style="font:13px/1.5 system-ui,Arial,sans-serif;padding:10px 16px;background:#fef3c7;color:#78350f;border-bottom:1px solid #fcd34d">'
            . '<b>' . rpos_e(Lang::line('rpos_sales_email_preview')) . '</b> · ' . rpos_e(Lang::line('rpos_sales_email_preview_to', $to !== '' ? $to : '—')) . '<br>'
            . rpos_e(Lang::line('rpos_sales_email_preview_subject', $subject)) . '</div>';
        echo preg_replace('/<body([^>]*)>/', '<body$1>' . $banner, $html, 1);
    }

    /** [to, subject, html] of the sale of the address (Sales_receipt::email), or null when there is no such sale */
    private function compose_mail(string $type): ?array
    {
        $sale_id = $this->url_id() ?? 0;

        return $this->receipts()->email($sale_id, $type, $sale_id > 0 ? $this->fresh_receipt($sale_id) : null);
    }

    /** Sale_lib::get_register_mode_options() */
    private function modes(): array
    {
        $modes = [];
        if (!AppConfig::enabled('invoice_enable')) {
            $modes['sale'] = Lang::line('sales_sale');
        } else {
            $modes['sale'] = Lang::line('sales_receipt');
            $modes['sale_quote'] = Lang::line('sales_quote');
            if (AppConfig::get('work_order_enable') === '1') {
                $modes['sale_work_order'] = Lang::line('sales_work_order');
            }
            $modes['sale_invoice'] = Lang::line('sales_invoice');
        }
        $modes['return'] = Lang::line('sales_return');

        return $modes;
    }

    /**
     * Sale::get_payment_options(): the locale's order ("cashgcash": Cash, GCash; Due and Check are not
     * offered, DECISIONS Q1), Gift Card always (but while the admin has it off, #326), Withholding Tax with a customer on a sale or invoice (#84), Reward Points
     * with a customer when rewards are on, the deposits for a work order. The labels are the stored payment types (English in every language).
     */
    private function payment_options(): array
    {
        $order = match (AppConfig::get('payment_options_order')) {
            'debitcreditcash' => ['sales_debit', 'sales_credit', 'sales_cash'],
            'debitcashcredit' => ['sales_debit', 'sales_cash', 'sales_credit'],
            'creditdebitcash' => ['sales_credit', 'sales_debit', 'sales_cash'],
            'creditcashdebit' => ['sales_credit', 'sales_cash', 'sales_debit'],
            'cashgcash' => ['sales_cash', 'sales_gcash'],
            default => ['sales_cash', 'sales_debit', 'sales_credit'],
        };
        if (stripos(AppConfig::get('country_codes'), 'IN') !== false) {
            $order[] = 'sales_upi';
        }
        $base = count($order);
        // a gift card: while the admin has Gift cards on for the shop (#326, core/Features); add_payment takes only these
        if (\Radiance\Features::on('giftcards')) {
            $order[] = 'sales_giftcard';
        }
        // a buyer that withholds tax gives the shop a 2307 in its name, so it is a customer of a sale or invoice (#84)
        if ($this->register->customer_id !== -1 && in_array($this->register->get_mode(), ['sale', 'sale_invoice'], true)) {
            $order[] = 'sales_withholding';
        }
        if ($this->register->customer_id !== -1 && AppConfig::enabled('customer_reward_enable')) {
            $order[] = 'sales_rewards';
        }
        if ($this->register->get_mode() === 'sale_work_order') {
            $order[] = 'sales_cash_deposit';
            $order[] = 'sales_credit_deposit';
        }
        $options = [];
        foreach ($order as $i => $key) {
            $options[Lang::line($key)] = Lang::line($key);
            if ($i === $base - 1) {
                // #212: a wallet's type that takes this branch's sales (Maya; GCash too when the shop's order has none)
                foreach ($this->wallet_payment_types() as $type) {
                    $options[$type] ??= $type;
                }
            }
        }

        return $options;
    }

    /** Stock_location::get_allowed_locations('sales'): the locations this employee may sell from */
    private function locations(): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT s.location_id, s.location_name FROM {stock_locations} s
             JOIN {permissions} p ON p.location_id = s.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND p.module_id = 'sales' AND s.deleted = 0 ORDER BY s.location_id",
            ['person' => $this->person_id]
        ) as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    private function stock_names(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations}') as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** The price field shows only with the items module and sales_change_price */
    private function can_change_price(): bool
    {
        return Grants::has($this->db, $this->person_id, 'items') && Grants::has($this->db, $this->person_id, 'sales_change_price');
    }

    /** Sale_lib::is_email_receipt() */
    private function email_receipt(): bool
    {
        return match (AppConfig::get('email_receipt_check_behaviour')) {
            'always' => true,
            'never' => false,
            default => ($_SESSION['rpos_sale_email_receipt'] ?? '') === 'true',
        };
    }

    /** Sale_lib::is_print_after_sale() */
    private function print_after_sale(): bool
    {
        return match (AppConfig::get('print_receipt_check_behaviour')) {
            'always' => true,
            'never' => false,
            default => ($_SESSION['rpos_sales_print_after_sale'] ?? '') === 'true',
        };
    }

    /** An engine message (a language key, %1 %2 arguments, a suffix) in the employee's wording */
    private function message(mixed $message): string
    {
        if (is_string($message)) {
            return $message;
        }
        if (!is_array($message) || !isset($message['key'])) {
            return '';
        }
        $line = Lang::line((string) $message['key']);
        foreach ($message['args'] ?? [] as $i => $arg) {
            $line = str_replace('%' . ($i + 1), (string) $arg, $line);
        }

        return $line . ($message['suffix'] ?? '');
    }

    /** Item::get_search_suggestions($term, unique): by name, then by item number; label = the shop's columns */
    private function item_suggestions(string $term): array
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
        $columns = array_values(array_filter([AppConfig::get('suggestions_first_column', 'name'), AppConfig::get('suggestions_second_column'), AppConfig::get('suggestions_third_column')], static fn ($c) => $c !== ''));
        $allowed = Schema::table('items')['columns'];
        $columns = array_values(array_filter($columns, static fn ($c) => isset($allowed[$c])));
        $out = [];
        foreach (['name', 'item_number'] as $field) {
            $rows = $this->db->select("SELECT * FROM {items} WHERE deleted = 0 AND item_type IN (0, 2) AND `$field` LIKE :t ESCAPE '!'" . $this->not_fee_items() . " ORDER BY `$field` LIMIT 25", ['t' => $like]);
            foreach ($rows as $row) {
                $parts = [];
                foreach ($columns as $column) {
                    $parts[] = $column === 'unit_price' || $column === 'cost_price'
                        ? $this->register->display()->currency(Schema::num('items', $column, $row[$column]))
                        : (string) $row[$column];
                }
                $out[] = ['value' => (string) $row['item_id'], 'label' => implode(' | ', $parts)];
            }
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** SQL: the e-wallet fee items left out of the item search (#212; '' when the shop has none) */
    private function not_fee_items(string $alias = ''): string
    {
        $ids = Wallet_store::item_ids($this->db);

        return $ids === [] ? '' : ' AND ' . $alias . 'item_id NOT IN (' . implode(', ', array_map('intval', $ids)) . ')';
    }

    /**
     * Item_kit::get_search_suggestions(): "KIT 3" by kit id, else by name or kit number; none while the admin has Item kits
     * off for the shop (#326, core/Features)
     */
    private function kit_suggestions(string $term): array
    {
        $out = [];
        if (!\Radiance\Features::on('item_kits')) {
            return $out;
        }
        if (stripos($term, 'KIT ') !== false) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], str_ireplace('KIT ', '', $term)) . '%';
            foreach ($this->db->select("SELECT item_kit_id FROM {item_kits} WHERE CAST(item_kit_id AS TEXT) LIKE :t ESCAPE '!' ORDER BY item_kit_id LIMIT 25", ['t' => $like]) as $row) {
                $out[] = ['value' => 'KIT ' . $row['item_kit_id'], 'label' => 'KIT ' . $row['item_kit_id']];
            }
        } else {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            foreach ($this->db->select("SELECT item_kit_id, name FROM {item_kits} WHERE name LIKE :t ESCAPE '!' OR item_kit_number LIKE :t ESCAPE '!' ORDER BY name LIMIT 25", ['t' => $like]) as $row) {
                $out[] = ['value' => 'KIT ' . $row['item_kit_id'], 'label' => (string) $row['name']];
            }
        }

        return $out;
    }

    /**
     * The sale a receipt number names, as Register::is_valid_receipt() reads it in Return mode (the suggestions, and
     * Return's refusal of another cashier's held sale, #219): "POS 12" that exists, or (invoices on) an invoice number
     */
    private function receipt_sale(string $term): ?array
    {
        $pieces = explode(' ', $term);
        if (count($pieces) === 2 && preg_match('/(POS)/i', $pieces[0])) {
            return ctype_digit($pieces[1]) ? $this->sale_row((int) $pieces[1]) : null;
        }

        return $term !== '' && AppConfig::enabled('invoice_enable') ? ($this->store->rows('sales', ['invoice_number' => $term])[0] ?? null) : null;
    }

    /** A sale's row (sales), null: no such sale */
    private function sale_row(int $sale_id): ?array
    {
        return $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
    }

    /** The buyer fields posted (buyer_id_number, buyer_name, buyer_tin, buyer_child_name, buyer_child_birth_date) */
    private function posted_buyer(): array
    {
        $typed = [];
        foreach (['id_number', 'name', 'tin', 'child_name', 'child_birth_date'] as $field) {
            if (array_key_exists('buyer_' . $field, $_POST)) {
                $typed[$field] = $this->post('buyer_' . $field);
            }
        }

        return $typed;
    }

    /** #350: a return's fields as posted (receipt, reason code, its words) */
    private function posted_return(): array
    {
        return [$this->post('return_receipt'), $this->post('return_reason'), $this->post('return_text')];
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
            redirect(BASE_URL . 'sales');
            exit;
        }
    }

    /** $link: [url, label] of where to fix it, for whoever may (#154: Employees, for the owner) */
    private function refuse(int $code, string $message, ?array $link = null): never
    {
        http_response_code($code);
        if ($this->htmx()) {
            header('HX-Retarget: #rpos-register-messages');
            header('HX-Reswap: innerHTML');
            echo '<div class="tw-alert tw-alert-danger tw-pr-[35px]">' . rpos_e($message)
                . ($link !== null ? ' <a href="' . rpos_e($link[0]) . '">' . rpos_e($link[1]) . '</a>' : '') . '</div>';
            exit;
        }
        $this->templates->radiance(['title' => Lang::line('module_sales'), 'view_module' => 'sales', 'view_file' => 'refused', 'message' => $message, 'link' => $link]);
        exit;
    }
}

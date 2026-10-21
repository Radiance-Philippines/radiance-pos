<?php
require_once __DIR__ . '/Code128.php';
require_once __DIR__ . '/lang.php';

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

/**
 * The cashier (Kahera; RadOSPOS controllers/Sales.php + views/sales/register.php): the money engine (core/Pos
 * Register) behind the RadOSPOS register screen, on the shop's SQLite file (SqliteStore).
 *
 *   GET  sales                         the register
 *   POST sales/<action>                every register action, sent by HTMX; answers the register again (partial)
 *   GET  sales/item_search?item=       item / kit / receipt suggestions (typed, 300 ms debounce)
 *   GET  sales/customer_search?customer=
 *   GET  sales/suspended, sales/help, sales/new_customer   the dialogs
 *   GET  sales/receipt/<id>            the receipt (just completed: the printer animation; later: a reprint)
 *
 * The sale lives in $_SESSION between requests (RegisterState, as text). Prices come from the engine: a posted
 * price is used only with the items module and the sales_change_price grant, as RadOSPOS shows the price field
 * only then. A completed sale, a suspend, a cancel and their document numbers are written in one transaction
 * (BEGIN IMMEDIATE), so two cashiers never take the same number.
 */
class Sales extends Trongate
{
    private const SESSION = 'rpos_sale';
    private const RECEIPT = 'rpos_sale_receipt';
    private const FLASH = 'rpos_sale_flash';
    /** whether the register last drawn offered Complete (the button RadOSPOS shows) */
    private const CAN_COMPLETE = 'rpos_sale_can_complete';

    private Db $db;
    private SqliteStore $store;
    private Register $register;
    private int $person_id = 0;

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
        $_SESSION['rpos_menu_group'] = 'home';
        $this->templates->radiance([
            'title' => Lang::line('sales_register'),
            'view_module' => 'sales',
            'view_file' => 'register_page',
            'register_html' => $this->register_html($page),
        ]);
    }

    /** Item, kit and (in return mode) receipt suggestions, as RadOSPOS item_search (names, then item numbers, then kits) */
    public function item_search(): void
    {
        $this->open(false);
        $term = trim($this->get('item'));
        $suggestions = [];
        if ($term !== '') {
            if ($this->register->get_mode() === 'return' && $this->is_receipt($term)) {
                $suggestions[] = ['value' => $term, 'label' => $term];
            }
            $suggestions = array_merge($suggestions, $this->item_suggestions($term), $this->kit_suggestions($term));
        }
        $this->partial('suggestions', ['suggestions' => array_slice($suggestions, 0, 25), 'target' => 'item', 'term' => $term]);
    }

    /** Customers::suggest (first / last / full name, email, phone, company; not deleted; by last name) */
    public function customer_search(): void
    {
        $this->open(false);
        $term = trim($this->get('customer'));
        $suggestions = [];
        if ($term !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            $rows = $this->db->select(
                "SELECT c.person_id, p.first_name, p.last_name, p.phone_number, c.company_name
                 FROM {customers} c JOIN {people} p ON p.person_id = c.person_id
                 WHERE c.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!'
                    OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!' OR p.email LIKE :t ESCAPE '!'
                    OR p.phone_number LIKE :t ESCAPE '!' OR c.company_name LIKE :t ESCAPE '!')
                 ORDER BY p.last_name LIMIT 25",
                ['t' => $like]
            );
            foreach ($rows as $row) {
                $suggestions[] = ['value' => (string) $row['person_id'], 'label' => $row['first_name'] . ' ' . $row['last_name']
                    . (!empty($row['company_name']) ? ' [' . $row['company_name'] . ']' : '') . (!empty($row['phone_number']) ? ' [' . $row['phone_number'] . ']' : '')];
            }
        }
        $this->partial('suggestions', ['suggestions' => $suggestions, 'target' => 'customer', 'term' => $term]);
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

    /** Sales::suspended(): the suspended sales (all, or the selected customer's) to resume */
    public function suspended(): void
    {
        $this->open(false);
        $sql = "SELECT s.sale_id, s.sale_type, s.quote_number, s.work_order_number, s.sale_time, s.customer_id, s.employee_id, s.comment,
                       cp.first_name AS c_first, cp.last_name AS c_last, ep.first_name AS e_first, ep.last_name AS e_last
                FROM {sales} s
                LEFT JOIN {people} cp ON cp.person_id = s.customer_id
                LEFT JOIN {people} ep ON ep.person_id = s.employee_id
                WHERE s.sale_status = :status";
        $params = ['status' => SaveRows::SUSPENDED];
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
        $this->partial('suspended', ['suspended_sales' => $rows, 'dateformat' => AppConfig::get('dateformat', 'm/d/Y')]);
    }

    public function help(): void
    {
        $this->open(false);
        $this->partial('help', []);
    }

    /** The quick New Customer form (the customers module's full form is its own screen) */
    public function new_customer(): void
    {
        $this->open(false);
        Lang::load('customers');
        $this->partial('new_customer', ['values' => [], 'errors' => []]);
    }

    /** The receipt of a sale: right after Complete the page the engine returned (printer animation), else a reprint */
    public function receipt(): void
    {
        $this->open();
        $sale_id = (int) segment(3);
        $fresh = null;
        if (isset($_SESSION[self::RECEIPT]) && is_string($_SESSION[self::RECEIPT])) {
            $saved = @unserialize($_SESSION[self::RECEIPT], ['allowed_classes' => [Num::class]]);
            if (is_array($saved) && (int) ($saved['page']['sale_id_num'] ?? 0) === $sale_id) {
                $fresh = $saved;
            }
        }
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null) {
            http_response_code(404);
            $this->templates->radiance(['title' => Lang::line('sales_receipt'), 'view_module' => 'sales', 'view_file' => 'not_found']);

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
        $data['animate'] = $fresh !== null && empty($fresh['shown']);
        $data['print_after_sale'] = $print && $data['animate'];
        if ($fresh !== null && empty($fresh['shown'])) {
            $fresh['shown'] = true;
            $_SESSION[self::RECEIPT] = serialize($fresh);
        }
        $this->templates->radiance([
            'title' => Lang::line('sales_receipt'),
            'view_module' => 'sales',
            'view_file' => 'receipt',
            'receipt' => $data,
        ]);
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
            }
            $mode = $this->post('mode');

            return $this->register->change_mode(isset($this->modes()[$mode]) ? $mode : $this->register->get_mode());
        });
    }

    public function add(): void
    {
        $this->act(fn () => $this->register->add(trim($this->post('item'))));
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
                // what the page did not offer to change is what the line already has (RadOSPOS posts it hidden)
                if (!$this->can_change_price()) {
                    $post['price'] = $display->currency_no_money($line->price);
                }
                if ($line->is_serialized) {
                    $post['quantity'] = $line->quantity->text();
                } else {
                    $post['serialnumber'] = '';
                }
                if (!$line->allow_alt_description) {
                    $post['description'] = $line->description;
                }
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

    public function set_invoice_number(): void
    {
        $this->quiet(fn () => $this->register->set_invoice_number(mb_substr($this->post('sales_invoice_number'), 0, 32)));
    }

    public function set_price_work_orders(): void
    {
        $this->quiet(fn () => $this->register->set_price_work_orders($this->post('price_work_orders') === 'true' ? 'true' : 'false'));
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
        if (empty($_SESSION[self::CAN_COMPLETE])) {
            // the register on screen did not offer Complete (e.g. a line edit cleared the payments meanwhile)
            $this->respond($this->register->index());

            return;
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
        $this->act(fn () => $this->register->suspend(), true);
    }

    public function unsuspend(): void
    {
        $this->act(function (): array {
            // only a suspended sale comes back (fixed: RadOSPOS took any sale id, and completing a resumed completed
            // sale saved it again, taking its stock twice)
            $sale_id = (int) $this->post('suspended_sale_id');
            $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;

            return $sale !== null && (int) $sale['sale_status'] === SaveRows::SUSPENDED ? $this->register->unsuspend($sale_id) : $this->register->index();
        });
    }

    public function cancel(): void
    {
        $this->act(fn () => $this->register->cancel(), true);
    }

    /** The quick New Customer form posted: saved, then chosen for this sale (RadOSPOS handle_submit) */
    public function save_customer(): void
    {
        $this->require_post();
        $this->open(false);
        Lang::load('customers');
        $values = [];
        foreach (['first_name', 'last_name', 'phone_number', 'email', 'discount_code', 'consent'] as $field) {
            $values[$field] = trim($this->post($field));
        }
        $errors = [];
        if ($values['first_name'] === '') {
            $errors[] = Lang::line('common_first_name_required');
        }
        if ($values['last_name'] === '') {
            $errors[] = Lang::line('common_last_name_required');
        }
        if ($values['consent'] === '') {
            $errors[] = Lang::line('customers_consent_required');
        }
        if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = Lang::line('common_email_invalid_format');
        }
        if (!in_array($values['discount_code'], ['', 'SC', 'PWD'], true)) {
            $values['discount_code'] = '';
        }
        if ($values['email'] !== '' && $errors === []) {
            $taken = $this->db->value('SELECT 1 FROM {people} p JOIN {customers} c ON c.person_id = p.person_id WHERE c.deleted = 0 AND p.email = :e', ['e' => strtolower($values['email'])]);
            if ($taken !== null) {
                $errors[] = Lang::line('customers_email_duplicate');
            }
        }
        if ($errors !== []) {
            $this->partial('new_customer', ['values' => $values, 'errors' => $errors]);

            return;
        }
        $name = static fn (string $text): string => mb_convert_case(mb_strtolower($text), MB_CASE_TITLE, 'UTF-8'); // Customers::nameize
        $person_id = $this->db->transaction(function (Db $db) use ($values, $name): int {
            $id = $db->insert('people', ['first_name' => $name($values['first_name']), 'last_name' => $name($values['last_name']), 'gender' => null,
                'phone_number' => $values['phone_number'], 'email' => strtolower($values['email']), 'address_1' => '', 'address_2' => '',
                'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $sc_pwd = $values['discount_code'] !== '';
            $db->insert('customers', ['person_id' => $id, 'company_name' => null, 'account_number' => null, 'taxable' => 1, 'tax_id' => '',
                'sales_tax_code_id' => null, 'discount' => $sc_pwd ? 2000 : 0, 'discount_type' => Line::PERCENT, // DECISIONS Q10: 20%, never a fixed 20
                'discount_code' => $values['discount_code'], 'package_id' => null, 'points' => null, 'deleted' => 0,
                'date' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'), 'employee_id' => $this->person_id, 'consent' => 1]);

            return $id;
        });
        $page = $this->register->select_customer((string) $person_id);
        $page['success'] = Lang::line('customers_successful_adding') . ' ' . $name($values['first_name']) . ' ' . $name($values['last_name']);
        $this->save_state();
        header('HX-Retarget: #rpos-register');
        header('HX-Reswap: innerHTML');
        header('HX-Trigger: rpos-dialog-close');
        echo $this->register_html($page);
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /**
     * Opens the shop: the sales grant (Secure_Controller('sales')), the engine on the shop's file and the sale
     * from the session. $state false: a read-only request (suggestions, dialogs) that never saves the sale.
     */
    private function open(bool $state = true): void
    {
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $this->db = new Db();
        foreach (['sales', 'rpos_sales', 'giftcards', 'customers', 'employees'] as $file) {
            Lang::load($file);
        }
        if (!Grants::has_module($this->db, $this->person_id, 'sales')) {
            $this->refuse(403, Lang::line('error_no_permission_module') . ' ' . Lang::line('module_sales'));
        }
        if ($this->db->driver() !== 'sqlite') {
            $this->refuse(503, Lang::line('rpos_sales_needs_sqlite'));
        }
        $this->store = new SqliteStore($this->db);
        $this->register = new Register($this->store, $this->person_id, new DateTimeImmutable('now'));
        RegisterState::load($this->register, isset($_SESSION[self::SESSION]) && is_string($_SESSION[self::SESSION]) ? $_SESSION[self::SESSION] : null);
        $locations = $this->locations();
        if ($locations !== [] && !isset($locations[$this->register->location])) {
            $chosen = (int) ($_SESSION['rpos_sale_location'] ?? 0);
            $this->register->location = isset($locations[$chosen]) ? $chosen : (int) array_key_first($locations);
        }
        if ($this->register->employee === -1) {
            $this->register->employee = $this->person_id;
        }
    }

    /** A register action: the engine's page drawn again (the register partial for HTMX, else back to the page) */
    private function act(callable $action, bool $write = false): void
    {
        $this->require_post();
        $this->open();
        $page = $write ? $this->write($action) : $action();
        $this->save_state();
        $this->respond($page);
    }

    /** An action OSPOS answers with nothing (comment, invoice number, check boxes) */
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

    /** The register partial (#rpos-register's content) for an engine page */
    private function register_html(array $page): string
    {
        $ui = $page['ui'] ?? [];
        $_SESSION[self::CAN_COMPLETE] = !empty($ui['complete_offered']);

        return (string) $this->view('register', $this->register_data($page), true);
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
                ];
            }
        }

        return $data;
    }

    /** A receipt page's data: the engine's page plus the shop, the customer, the cashier and the barcode */
    private function receipt_data(array $page, array $sale, string $time, int $employee_id): array
    {
        $display = $this->register->display();
        $employee = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $employee_id]) ?? ['first_name' => '', 'last_name' => ''];
        $customer = isset($page['customer_id']) ? $this->store->customer($page['customer_id']) : null;
        $stamp = strtotime($time) ?: time();
        $sale_id = (int) $sale['sale_id'];
        $number = 'POS ' . $sale_id; // DECISIONS Q4: "POS 123" on every print, scannable for a return
        $view = (string) ($page['view'] ?? 'sales/receipt');
        $title = match (true) {
            str_contains($view, 'quote') => Lang::line('sales_quote'),
            str_contains($view, 'work_order') => Lang::line('sales_work_order'),
            str_contains($view, 'invoice') => Lang::line('sales_invoice'),
            default => Lang::line('sales_receipt'),
        };
        $payments = [];
        $giftcard = false;
        foreach ($page['payments'] ?? [] as $i => $payment) {
            $shown = (string) ($page['display']['payments'][$i] ?? '');
            $payments[] = ['type' => explode(':', (string) $payment['payment_type'])[0], 'amount' => (string) substr($shown, (int) strrpos($shown, ' ') + 1)];
            $giftcard = $giftcard || str_starts_with((string) $payment['payment_type'], Payment::GIFT_CARD);
        }
        $taxes = [];
        foreach ($page['taxes'] ?? [] as $tax) {
            $taxes[] = ['label' => $tax['tax_rate']->float14()->text() . '% ' . $tax['tax_group'], 'amount' => $display->currency_tax($tax['sale_tax_amount'])];
        }
        $lines = [];
        foreach ($page['lines'] as $i => $line) {
            $lines[] = $line + ['shown' => $page['display']['lines'][$i]];
        }

        return [
            'page' => $page,
            'display' => $display,
            'title' => $title,
            'number' => $number,
            'sale_id' => $sale_id,
            'is_document' => $view !== 'sales/receipt',
            'company' => AppConfig::get('company'),
            'show_company' => AppConfig::enabled('receipt_show_company_name'),
            'logo' => AppConfig::get('company_logo'),
            'address' => AppConfig::get('address'),
            'phone' => AppConfig::get('phone'),
            'font_size' => (int) AppConfig::get('receipt_font_size', '12'),
            'time' => date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'), $stamp),
            'employee' => trim($employee['first_name'] . ' ' . mb_substr((string) $employee['last_name'], 0, 1)),
            'customer' => $customer === null ? null : (!empty($customer['company_name']) ? (string) $customer['company_name'] : $customer['first_name'] . ' ' . $customer['last_name']),
            'invoice_number' => $page['invoice_number'] ?? null,
            'quote_number' => $page['quote_number'] ?? null,
            'work_order_number' => $page['work_order_number'] ?? null,
            'lines' => $lines,
            'taxes' => $taxes,
            'payments' => $payments,
            'giftcard_balance' => $giftcard && ($page['cur_giftcard_value'] ?? null) instanceof Num ? $display->currency($page['cur_giftcard_value']) : null,
            'print_price_info' => ($page['print_price_info'] ?? true) !== false,
            'return_policy' => AppConfig::get('return_policy'),
            'show_taxes' => AppConfig::enabled('receipt_show_taxes'),
            'show_total_discount' => AppConfig::enabled('receipt_show_total_discount'),
            'show_tax_ind' => AppConfig::enabled('receipt_show_tax_ind'),
            'show_description' => AppConfig::enabled('receipt_show_description'),
            'show_serialnumber' => AppConfig::enabled('receipt_show_serialnumber'),
            'barcode' => Code128::svg($number, max(30, min(120, (int) AppConfig::get('barcode_height', '50')))),
            'template' => AppConfig::get('receipt_template', 'receipt_default'),
        ];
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
     * Sale::get_payment_options(): the locale's order (RadOSPOS "cashgcash": Cash, GCash; Due and Check are not
     * offered, DECISIONS Q1), Gift Card always, Reward Points with a customer when rewards are on, the deposits for a
     * work order. The labels are the stored payment types (English in every language).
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
        $order[] = 'sales_giftcard';
        if ($this->register->customer_id !== -1 && AppConfig::enabled('customer_reward_enable')) {
            $order[] = 'sales_rewards';
        }
        if ($this->register->get_mode() === 'sale_work_order') {
            $order[] = 'sales_cash_deposit';
            $order[] = 'sales_credit_deposit';
        }
        $options = [];
        foreach ($order as $key) {
            $options[Lang::line($key)] = Lang::line($key);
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

    /** RadOSPOS shows the price field only with the items module and sales_change_price */
    private function can_change_price(): bool
    {
        return Grants::has($this->db, $this->person_id, 'items') && Grants::has($this->db, $this->person_id, 'sales_change_price');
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
            $rows = $this->db->select("SELECT * FROM {items} WHERE deleted = 0 AND item_type IN (0, 2) AND `$field` LIKE :t ESCAPE '!' ORDER BY `$field` LIMIT 25", ['t' => $like]);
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

    /** Item_kit::get_search_suggestions(): "KIT 3" by kit id, else by name or kit number */
    private function kit_suggestions(string $term): array
    {
        $out = [];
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

    /** Sale::is_valid_receipt() for the suggestions: "POS 12" that exists, or an invoice number */
    private function is_receipt(string $term): bool
    {
        $pieces = explode(' ', $term);
        if (count($pieces) === 2 && preg_match('/(POS)/i', $pieces[0])) {
            return ctype_digit($pieces[1]) && $this->store->rows('sales', ['sale_id' => (int) $pieces[1]]) !== [];
        }

        return AppConfig::enabled('invoice_enable') && $this->store->rows('sales', ['invoice_number' => $term]) !== [];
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

    private function refuse(int $code, string $message): never
    {
        http_response_code($code);
        if ($this->htmx()) {
            header('HX-Retarget: #rpos-register-messages');
            header('HX-Reswap: innerHTML');
            echo '<div class="tw-alert tw-alert-danger tw-pr-[35px]">' . rpos_e($message) . '</div>';
            exit;
        }
        $this->templates->radiance(['title' => Lang::line('module_sales'), 'view_module' => 'sales', 'view_file' => 'refused', 'message' => $message]);
        exit;
    }
}

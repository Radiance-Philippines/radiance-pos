<?php
use PHPUnit\Framework\TestCase;

/*
 * GCash and the other e-wallets through the web server (#212; owner's dialog 2026-11-02): off by default, nothing of it
 * shows (Cash count, the register, the expense form, the employee's permissions, the reports); whoever has Settings
 * turns it on and sets the wallets up (three steps; a shop's tab again since #320, core/SettingsTabs; a cashier
 * refused); the cashier opens the shift with the wallet's balance, records a
 * cash-in in two steps (its fee invoiced, its reference used once), may not move money or void without the Void
 * permission; the owner voids it (its invoice too); the closing goes Cash · the wallet · Check, a remark asked when one
 * is off; an expense paid from the wallet; the E-wallet services report; off again, everything kept.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class WalletHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-wallet-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Wallet Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        // a cashier as the jobs make one (#177): sales, her branch, the cash count, and "Cash-in and cash-out" as
        // migrations/0039 gives everyone with the cash count and a sales grant
        foreach (['home', 'sales', 'sales_stock', 'cashups', 'cashups_ewallet'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        // an item to ring (the register shows its payments only with a sale started)
        $db->exec("INSERT INTO items (name, category, supplier_id, item_number, description, cost_price, unit_price, reorder_level, receiving_quantity, allow_alt_description, is_serialized, stock_type, item_type, deleted, tax_category_id, qty_per_pack, pack_name, low_sell_item_id, hsn_code)
            VALUES ('Biogesic', 'MEDICINE', NULL, NULL, '', 475, 650, 0, 1000, 0, 0, 0, 0, 0, NULL, 1000, 'Each', 0, '')");
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) SELECT MAX(item_id), 1, 100000 FROM items');
        self::$db = $db;
        self::$secret = rpos_test_support_key(self::$dir);
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        ), $pipes];
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$db = null;
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-wallet-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))][] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            }];
        if ($jar !== null) {
            $opts[CURLOPT_COOKIEJAR] = $jar;
            $opts[CURLOPT_COOKIEFILE] = $jar;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $out];
    }

    /** @return array{0: string, 1: string} the cookie jar and the page's CSRF token */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-wallet-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** An HTMX post with the session's token */
    private static function post(array $who, string $path, array $fields): array
    {
        return self::request($who[0], 'POST', $path, http_build_query($fields), ['X-CSRF-Token: ' . $who[1], 'HX-Request: true']);
    }

    /** The toast's words (HX-Trigger, JSON) */
    private static function toast(array $headers): string
    {
        $events = json_decode((string) ($headers['hx-trigger'][0] ?? ''), true);

        return is_array($events) ? (string) ($events['rpos-toast']['message'] ?? '') : '';
    }

    private static function owner(): array
    {
        return self::sign_in('manager', 'manager-password');
    }

    private static function cashier(): array
    {
        return self::sign_in('carla', 'cashier-password');
    }

    /** Radiance support, who saves every Settings tab (core/SettingsTabs): [cookie jar, CSRF token] */
    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-wallet-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    public function test_1_off_nothing_of_it_shows_anywhere(): void
    {
        $owner = self::owner();
        $this->assertFalse(self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn(), 'no value: off');
        [$status, , $page] = self::request($owner[0], 'GET', 'cashups');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('rpos-ew', $page);
        $this->assertStringNotContainsString('rpos-ewallet', $page);
        [$status] = self::request($owner[0], 'GET', 'cashups/ewallet', '', ['HX-Request: true']);
        $this->assertSame(409, $status, 'Cash-in / Cash-out: off');
        [, , $register] = self::request($owner[0], 'GET', 'sales');
        $this->assertStringNotContainsString('rpos_ewallet_button', $register);
        $this->assertStringNotContainsString('rpos-ewallet.css', $register);
        [, , $expense] = self::request($owner[0], 'GET', 'expenses/view', '', ['HX-Request: true']);
        $this->assertStringNotContainsString('wallet_id', $expense);
        [, , $employee] = self::request($owner[0], 'GET', 'employees/view/3', '', ['HX-Request: true']);
        $this->assertStringNotContainsString('cashups_ewallet', $employee, 'the permission is not offered while off');
        [, , $reports] = self::request($owner[0], 'GET', 'reports');
        $this->assertStringNotContainsString('ewallet_services', $reports);
        [$status] = self::request($owner[0], 'GET', 'reports/ewallet_services');
        $this->assertSame(409, $status);
        [$status, , $tab] = self::request($owner[0], 'GET', 'config/tab/ewallets');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="rpos_ewallets" value="1" aria-describedby', $tab, 'the switch, not ticked');
        $this->assertStringNotContainsString('rpos-ew-wallets', $tab);
    }

    public function test_2_whoever_has_settings_turns_it_on(): void
    {
        $cashier = self::cashier();
        [$status] = self::post($cashier, 'config/save_ewallets', ['rpos_ewallets' => '1']);
        $this->assertSame(403, $status);
        $this->assertFalse(self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn());
        // the owner (the Settings permission): E-wallets is a shop's tab again (#320)
        $owner = self::owner();
        [$status, $headers, $card] = self::post($owner, 'config/save_ewallets', ['rpos_ewallets' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('E-wallets are on', self::toast($headers));
        $this->assertStringContainsString('hx-swap-oob="true"', $card);
        $this->assertStringContainsString('rpos-ew-add', $card, 'Add a wallet');
        $this->assertSame('1', self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn());
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'wallet.turned_on'")->fetchColumn());
        $this->assertSame('manager', (string) self::$db->query("SELECT e.username FROM rpos_activity a JOIN employees e ON e.person_id = a.person_id WHERE a.action = 'wallet.turned_on'")->fetchColumn(), 'by the owner');
        // on, without a wallet yet: Cash count says so, with the way to Settings (the owner's to add one, #320)
        [, , $page] = self::request($owner[0], 'GET', 'cashups');
        $this->assertStringContainsString('rpos-ew-none', $page);
        $this->assertStringContainsString('config/tab/ewallets', $page, 'Add a wallet in Settings');
    }

    public function test_3_a_wallet_in_three_steps(): void
    {
        // the owner sets it up (a shop's tab again, #320)
        $owner = self::owner();
        [$status, , $form] = self::request($owner[0], 'GET', 'config/wallet/0', '', ['HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-dialog-buttons', $form);
        $fields = ['provider' => 'gcash', 'payment_type' => 'GCash', 'location_id' => '0', 'name' => 'Shop GCash', 'number_last4' => '4821', 'takes_sales' => '1', 'partner_outlet' => '0',
            'cash_in_on' => '1', 'cash_in_mode' => 'percent', 'cash_in_percent' => '1', 'cash_in_minimum' => '10', 'cash_in_step_fee' => '10', 'cash_in_step_per' => '500', 'cash_in_fee_paid' => 'cash',
            'cash_out_on' => '1', 'cash_out_mode' => 'percent', 'cash_out_percent' => '2', 'cash_out_minimum' => '10', 'cash_out_step_fee' => '20', 'cash_out_step_per' => '1000', 'cash_out_fee_paid' => 'wallet',
            'fee_editable' => '1', 'service_slip' => '1', 'start' => ''];
        [, , $two] = self::post($owner, 'config/save_wallet/0', $fields + ['step' => 'wallet', 'rpos_action' => 'next']);
        $this->assertStringContainsString('data-rpos-ew-step="services">', $two, 'Next: the services and fees');
        [, , $three] = self::post($owner, 'config/save_wallet/0', $fields + ['step' => 'services', 'rpos_action' => 'next']);
        $this->assertStringContainsString('data-rpos-ew-step="start">', $three);
        [, , $missing] = self::post($owner, 'config/save_wallet/0', $fields + ['step' => 'start', 'rpos_action' => 'submit']);
        $this->assertStringContainsString('Type the balance the app shows now', $missing, 'the starting balance is asked');
        [$status, $headers] = self::post($owner, 'config/save_wallet/0', ['start' => '15,000.00'] + $fields + ['step' => 'start', 'rpos_action' => 'submit']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-dialog-close', (string) ($headers['hx-trigger'][0] ?? ''));
        $wallet = self::$db->query('SELECT * FROM rpos_wallets')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['Shop GCash', 'GCash', 1, 0], [$wallet['name'], $wallet['payment_type'], (int) $wallet['takes_sales'], (int) $wallet['location_id']]);
        $this->assertSame('1500000', (string) self::$db->query("SELECT counted FROM rpos_wallet_counts WHERE moment = 'start'")->fetchColumn());
        $this->assertSame('2', (string) self::$db->query("SELECT COUNT(*) FROM items WHERE category = 'E-wallet services'")->fetchColumn(), 'the fee items');
        // a second wallet may not take the same sales
        [, , $taken] = self::post($owner, 'config/save_wallet/0', ['name' => 'Other GCash'] + $fields + ['step' => 'wallet', 'rpos_action' => 'next']);
        $this->assertStringContainsString('already takes its GCash sales', $taken);
    }

    public function test_3b_the_owner_sets_a_wallets_fees(): void
    {
        // owner, 2026-11-09: "Owner may set it" (an exception to #276); since #320 the whole tab is the owner's again, and
        // the fees' own slide-over still saves the fees alone
        $owner = self::owner();
        $id = (int) self::$db->query('SELECT wallet_id FROM rpos_wallets ORDER BY wallet_id LIMIT 1')->fetchColumn();
        $before = self::$db->query('SELECT name, payment_type, takes_sales, location_id, partner_outlet FROM rpos_wallets WHERE wallet_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        [, , $tab] = self::request($owner[0], 'GET', 'config/tab/ewallets');
        $this->assertStringNotContainsString('rpos-system-only-fields', $tab, 'the tab live for the owner');
        $this->assertStringNotContainsString('id="rpos-ew-fees"', $tab, 'no fees list of its own: the wallets are the owner\'s');
        $this->assertStringContainsString('config/wallet/' . $id, $tab, 'Edit');
        [$status, , $form] = self::request($owner[0], 'GET', 'config/wallet_fees/' . $id, '', ['HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="cash_in_percent"', $form);
        $this->assertStringNotContainsString('name="name"', $form, 'only the fees');
        // a bad percent: the form again, nothing saved
        [$status, , $again] = self::post($owner, 'config/save_wallet_fees/' . $id, ['cash_in_percent' => 'abc', 'cash_in_minimum' => '10', 'cash_out_percent' => '2', 'cash_out_minimum' => '10', 'fee_editable' => '1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-cashup-field-error', $again);
        // saved: the fees changed, the rest of the wallet as it was; posted fields beyond the fees not read
        [$status, $headers] = self::post($owner, 'config/save_wallet_fees/' . $id, ['cash_in_percent' => '1.5', 'cash_in_minimum' => '15', 'cash_out_percent' => '2.5', 'cash_out_minimum' => '20', 'fee_editable' => '0', 'name' => 'Renamed', 'takes_sales' => '0']);
        $this->assertSame(200, $status);
        $this->assertSame("Shop GCash's fees are saved.", self::toast($headers));
        $services = json_decode((string) self::$db->query('SELECT services FROM rpos_wallets WHERE wallet_id = ' . $id)->fetchColumn(), true);
        $this->assertSame([150, 1500, 250, 2000], [$services['cash_in']['percent'], $services['cash_in']['minimum'], $services['cash_out']['percent'], $services['cash_out']['minimum']]);
        $this->assertSame(0, (int) self::$db->query('SELECT fee_editable FROM rpos_wallets WHERE wallet_id = ' . $id)->fetchColumn());
        $this->assertSame($before, self::$db->query('SELECT name, payment_type, takes_sales, location_id, partner_outlet FROM rpos_wallets WHERE wallet_id = ' . $id)->fetch(PDO::FETCH_ASSOC));
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'wallet.changed'")->fetchColumn());
        // the cashier: no Settings at all, neither the wallet nor its fees
        [$status] = self::post(self::cashier(), 'config/save_wallet/' . $id, ['step' => 'services', 'rpos_action' => 'submit', 'name' => 'Renamed']);
        $this->assertSame(403, $status);
        [$status] = self::post(self::cashier(), 'config/save_wallet_fees/' . $id, ['cash_in_percent' => '9']);
        $this->assertSame(403, $status);
        $this->assertSame($before, self::$db->query('SELECT name, payment_type, takes_sales, location_id, partner_outlet FROM rpos_wallets WHERE wallet_id = ' . $id)->fetch(PDO::FETCH_ASSOC));
        // back to GCash's suggested fees for the tests after this one
        self::post($owner, 'config/save_wallet_fees/' . $id, ['cash_in_percent' => '1', 'cash_in_minimum' => '10', 'cash_out_percent' => '2', 'cash_out_minimum' => '10', 'fee_editable' => '1']);
    }

    public function test_4_the_cashier_opens_with_the_wallets_balance_and_records_a_cash_in_with_its_invoice(): void
    {
        $cashier = self::cashier();
        // the opening asks the wallet's balance
        [, , $form] = self::request($cashier[0], 'GET', 'cashups/opening', '', ['HX-Request: true']);
        $this->assertStringContainsString('name="wallet_counted[1]"', $form);
        [, , $again] = self::post($cashier, 'cashups/open_shift', ['open_amount_cash' => '2,000.00']);
        $this->assertStringContainsString('Type the balance the app shows', $again);
        [, , $off] = self::post($cashier, 'cashups/open_shift', ['open_amount_cash' => '2,000.00', 'wallet_counted' => [1 => '14,980.00']]);
        $this->assertStringContainsString('write why in the remark', $off, 'a balance off its last count asks a remark');
        [$status, $headers] = self::post($cashier, 'cashups/open_shift', ['open_amount_cash' => '2,000.00', 'wallet_counted' => [1 => '15,000.00']]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-cashup-today', (string) ($headers['hx-trigger'][0] ?? ''));
        $this->assertSame('15000001500000', (string) self::$db->query("SELECT counted || expected FROM rpos_wallet_counts WHERE moment = 'opening'")->fetchColumn());
        sleep(1); // the expense below is dated to the second, after the opening's count
        // the page: the bar (no Move money for her), the wallet card
        [, , $page] = self::request($cashier[0], 'GET', 'cashups');
        $this->assertStringContainsString('rpos-ewallet-bar', $page);
        $this->assertStringContainsString('cashups/ewallet?kind=cash_in', $page);
        $this->assertStringNotContainsString('cashups/ewallet_move', $page);
        // the register's button
        [, , $register] = self::request($cashier[0], 'GET', 'sales');
        $this->assertStringContainsString('id="rpos_ewallet_button"', $register);
        // step 1, the amount: the fee from the table, what to collect
        [, , $one] = self::request($cashier[0], 'GET', 'cashups/ewallet?kind=cash_in', '', ['HX-Request: true']);
        $this->assertStringContainsString('name="amount"', $one);
        [, , $summary] = self::post($cashier, 'cashups/ewallet', ['rpos_refresh' => '1', 'wallet_id' => '1', 'kind' => 'cash_in', 'amount' => '1,000.00', 'fee' => '', 'fee_for' => '', 'fee_paid' => 'cash']);
        $this->assertStringContainsString('₱1,010.00', $summary, 'collect ₱1,000.00 + the ₱10.00 fee');
        $this->assertStringContainsString('value="10.00"', $summary, 'the fee follows the table (out of band)');
        $step = ['wallet_id' => '1', 'kind' => 'cash_in', 'amount' => '1,000.00', 'fee' => '10.00', 'fee_for' => '1,000.00', 'fee_paid' => 'cash'];
        [, , $two] = self::post($cashier, 'cashups/ewallet', $step + ['step' => 'amount', 'rpos_action' => 'next']);
        $this->assertStringContainsString('name="reference"', $two, 'step 2: send and reference');
        [, , $need] = self::post($cashier, 'cashups/ewallet', $step + ['step' => 'send', 'rpos_action' => 'submit', 'reference' => '']);
        $this->assertStringContainsString('Type the reference no.', $need);
        [$status, $headers, $done] = self::post($cashier, 'cashups/ewallet', $step + ['step' => 'send', 'rpos_action' => 'submit', 'reference' => '7012 345 678 901', 'customer_last4' => '3381']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Cash-in of ₱1,000.00 from Shop GCash saved', self::toast($headers));
        $this->assertStringContainsString('rpos-ew-print-invoice', $done);
        $this->assertStringContainsString('rpos-ew-print-slip', $done);
        $entry = self::$db->query('SELECT * FROM rpos_wallet_entries')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['cash_in', 100000, 1000, '7012345678901', 3], [$entry['kind'], (int) $entry['amount'], (int) $entry['fee'], $entry['reference'], (int) $entry['employee_id']]);
        $sale = self::$db->query('SELECT sale_status, employee_id FROM sales WHERE sale_id = ' . (int) $entry['sale_id'])->fetch(PDO::FETCH_NUM);
        $this->assertSame([0, 3], array_map('intval', $sale), 'the fee: a completed sale, hers');
        // the invoice prints as the register's just-completed sale (no REPRINT); the slip is not an invoice
        [$status, , $receipt] = self::request($cashier[0], 'GET', 'sales/receipt/' . (int) $entry['sale_id']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('E-wallet cash-in service fee', $receipt);
        [, , $slip] = self::request($cashier[0], 'GET', 'cashups/ewallet_slip/' . (int) $entry['entry_id']);
        $this->assertStringContainsString('THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX', $slip);
        $this->assertStringContainsString('09•• ••• 3381', $slip);
        // the same reference twice: refused
        [, , $twice] = self::post($cashier, 'cashups/ewallet', $step + ['step' => 'send', 'rpos_action' => 'submit', 'reference' => '7012345678901']);
        $this->assertStringContainsString('already recorded on this wallet', $twice);
        $this->assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM rpos_wallet_entries')->fetchColumn());
        // a cashier changes the fee for one customer: logged
        $mine = ['wallet_id' => '1', 'kind' => 'cash_out', 'amount' => '500.00', 'fee' => '5.00', 'fee_for' => '500.00', 'fee_paid' => 'cash'];
        self::post($cashier, 'cashups/ewallet', $mine + ['step' => 'send', 'rpos_action' => 'submit', 'reference' => '5702118']);
        $this->assertSame('500', (string) self::$db->query("SELECT fee FROM rpos_wallet_entries WHERE reference = '5702118'")->fetchColumn());
        $this->assertSame('1', (string) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'wallet.fee_changed'")->fetchColumn());
        // GCash is a payment of the register now (the wallet takes the shop's GCash sales)
        $item = (string) self::$db->query("SELECT item_id FROM items WHERE name = 'Biogesic'")->fetchColumn();
        $this->assertStringContainsString('value="GCash"', self::post($cashier, 'sales/add', ['item' => $item])[2]);
        self::post($cashier, 'sales/cancel', []);
        // Move money: the owner's or an admin's
        [$status] = self::request($cashier[0], 'GET', 'cashups/ewallet_move', '', ['HX-Request: true']);
        $this->assertSame(403, $status);
        // Void: the Void permission
        [$status] = self::request($cashier[0], 'GET', 'cashups/ewallet_void/' . (int) $entry['entry_id'], '', ['HX-Request: true']);
        $this->assertSame(403, $status);
    }

    public function test_5_the_owner_moves_money_and_voids_with_a_reason(): void
    {
        $owner = self::owner();
        [$status, $headers] = self::post($owner, 'cashups/ewallet_move', ['wallet_id' => '1', 'kind' => 'transfer_out', 'amount' => '500.00', 'reference' => '', 'reason' => 'to the bank', 'rpos_action' => 'submit']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-dialog-close', (string) ($headers['hx-trigger'][0] ?? ''));
        [, , $why] = self::post($owner, 'cashups/ewallet_move', ['wallet_id' => '1', 'kind' => 'adjust', 'amount' => '15.00', 'direction' => 'minus', 'reason' => '', 'rpos_action' => 'submit']);
        $this->assertStringContainsString('Write why', $why, 'an adjustment needs its reason');
        $entry = (int) self::$db->query("SELECT entry_id FROM rpos_wallet_entries WHERE reference = '5702118'")->fetchColumn();
        $sale = (int) self::$db->query('SELECT sale_id FROM rpos_wallet_entries WHERE entry_id = ' . $entry)->fetchColumn();
        [, , $empty] = self::post($owner, 'cashups/ewallet_void/' . $entry, ['reason' => '']);
        $this->assertStringContainsString('Write why it is voided', $empty);
        [$status, $headers] = self::post($owner, 'cashups/ewallet_void/' . $entry, ['reason' => 'customer changed mind']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('voided', self::toast($headers));
        $this->assertSame('customer changed mind', self::$db->query('SELECT void_reason FROM rpos_wallet_entries WHERE entry_id = ' . $entry)->fetchColumn());
        $this->assertSame('2', (string) self::$db->query('SELECT sale_status FROM sales WHERE sale_id = ' . $sale)->fetchColumn(), 'its invoice voided too');
    }

    public function test_6_an_expense_paid_from_the_wallet(): void
    {
        $owner = self::owner();
        self::$db->exec("INSERT INTO expense_categories (category_name, category_description, deleted) VALUES ('Utilities', '', 0)");
        $category = (int) self::$db->query('SELECT MAX(expense_category_id) FROM expense_categories')->fetchColumn();
        [, , $form] = self::request($owner[0], 'GET', 'expenses/view', '', ['HX-Request: true']);
        $this->assertStringContainsString('name="wallet_id"', $form);
        $zone = new DateTimeZone((string) (self::$db->query("SELECT value FROM app_config WHERE key = 'timezone'")->fetchColumn() ?: 'Asia/Manila'));
        $base = ['date' => (new DateTimeImmutable('now', $zone))->format('m/d/Y h:i:s A'), 'supplier_id' => '', 'supplier_name' => '', 'supplier_tax_code' => '', 'amount' => '1,250.00', 'tax_amount' => '0.00',
            'expense_category_id' => (string) $category, 'location_id' => '', 'employee_id' => '1', 'description' => 'Internet bill', 'rpos_action' => 'submit'];
        [, , $wrong] = self::post($owner, 'expenses/save/-1', $base + ['payment_type' => 'Cash', 'wallet_id' => '1']);
        $this->assertStringContainsString('choose GCash as the payment type', $wrong);
        [$status] = self::post($owner, 'expenses/save/-1', $base + ['payment_type' => 'GCash', 'wallet_id' => '1']);
        $this->assertSame(200, $status);
        $this->assertSame('1', (string) self::$db->query("SELECT wallet_id FROM expenses WHERE description = 'Internet bill'")->fetchColumn());
        $this->assertSame('1', (string) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'wallet.expense'")->fetchColumn());
    }

    public function test_7_the_closing_goes_cash_the_wallet_check(): void
    {
        $cashier = self::cashier();
        $shift = (int) self::$db->query('SELECT MAX(cashup_id) FROM cash_up')->fetchColumn();
        [, , $form] = self::request($cashier[0], 'GET', 'cashups/closing/' . $shift, '', ['HX-Request: true']);
        $this->assertStringContainsString('data-rpos-ew-step="cash">', $form, 'step 1: the cash');
        // the drawer: 2,000 + the ₱10 fee (cash) + 1,000 cash-in (the voided cash-out out); the wallet: 15,000 - 1,000 - 500 - 1,250
        $drawer = '3,010.00';
        $fields = ['closed_amount_cash' => $drawer, 'wallet_counted' => [1 => '12,250.00'], 'remark' => ''];
        [, , $two] = self::post($cashier, 'cashups/close_shift/' . $shift, $fields + ['step' => 'cash', 'rpos_action' => 'next']);
        $this->assertStringContainsString('data-rpos-ew-step="wallets">', $two);
        $this->assertStringContainsString('Should be in GCash now', $two);
        [, , $three] = self::post($cashier, 'cashups/close_shift/' . $shift, $fields + ['step' => 'wallets', 'rpos_action' => 'next']);
        $this->assertStringContainsString('data-rpos-ew-step="check">', $three);
        $this->assertStringContainsString('Cash-in and cash-out (net cash)', $three, 'the drawer\'s new line');
        // GCash short by ₱20.00: a remark first
        [, , $remark] = self::post($cashier, 'cashups/close_shift/' . $shift, ['wallet_counted' => [1 => '12,230.00']] + $fields + ['step' => 'check', 'rpos_action' => 'submit']);
        $this->assertStringContainsString('write why in the remark', $remark);
        [$status, $headers] = self::post($cashier, 'cashups/close_shift/' . $shift, ['wallet_counted' => [1 => '12,230.00'], 'remark' => 'customer sent 20 short'] + $fields + ['step' => 'check', 'rpos_action' => 'submit']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('SHORT by ₱20.00', self::toast($headers));
        $closing = self::$db->query("SELECT counted, expected FROM rpos_wallet_counts WHERE moment = 'closing'")->fetch(PDO::FETCH_NUM);
        $this->assertSame([1223000, 1225000], array_map('intval', $closing));
        $this->assertNull(self::$db->query('SELECT gcash_counted FROM rpos_cash_shifts WHERE cashup_id = ' . $shift)->fetchColumn(), 'the wallet takes the place of "GCash received"');
        $this->assertSame('301000', (string) self::$db->query('SELECT closed_amount_cash FROM cash_up WHERE cashup_id = ' . $shift)->fetchColumn());
        // the slip and the list
        [, , $slip] = self::request($cashier[0], 'GET', 'cashups/slip/' . $shift);
        $this->assertStringContainsString('Cash-in and cash-out (net cash)', $slip);
        $this->assertStringContainsString('Shop GCash', $slip);
    }

    public function test_7b_the_registers_opening_card_asks_the_wallet_too(): void
    {
        self::$db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_cash_open_required', '1') ON CONFLICT (key) DO UPDATE SET value = '1'");
        $cashier = self::cashier();
        [, , $register] = self::request($cashier[0], 'GET', 'sales');
        $this->assertStringContainsString('data-rpos-cash-open', $register);
        $this->assertStringContainsString('name="wallet_counted[1]"', $register);
        [, , $card] = self::post($cashier, 'sales/open_cash', ['open_amount_cash' => '2,000.00']);
        $this->assertStringContainsString('Type the balance the app shows', $card);
        [$status] = self::post($cashier, 'sales/open_cash', ['open_amount_cash' => '2,000.00', 'wallet_counted' => [1 => '12,230.00']]);
        $this->assertSame(200, $status);
        $this->assertSame(2, (int) self::$db->query("SELECT COUNT(*) FROM rpos_wallet_counts WHERE moment = 'opening'")->fetchColumn(), 'Shift 2 opened from the register, its wallet counted');
        self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'rpos_cash_open_required'");
    }

    public function test_8_the_e_wallet_services_report(): void
    {
        $owner = self::owner();
        [, , $reports] = self::request($owner[0], 'GET', 'reports');
        $this->assertStringContainsString('reports/ewallet_services', $reports);
        [$status, , $page] = self::request($owner[0], 'GET', 'reports/ewallet_services');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Shop GCash', $page);
        $this->assertStringContainsString('₱10.00', $page, 'the fee earned');
        [$status, $headers, $csv] = self::request($owner[0], 'GET', 'reports/ewallet_services?format=csv');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('text/csv', (string) $headers['content-type'][0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2},"Shop GCash",1,1000\.00,0,0\.00,10\.00,0\.00,15000\.00,12230\.00,"SHORT 20\.00"$/m', $csv, $csv);
        $cashier = self::cashier();
        $this->assertSame(403, self::request($cashier[0], 'GET', 'reports/ewallet_services')[0]);
    }

    public function test_9_off_again_hides_it_and_keeps_everything(): void
    {
        $owner = self::owner();
        $entries = (string) self::$db->query('SELECT COUNT(*) FROM rpos_wallet_entries')->fetchColumn();
        self::post(self::support(), 'config/save_ewallets', []);
        $this->assertSame('0', self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn());
        [, , $page] = self::request($owner[0], 'GET', 'cashups');
        $this->assertStringNotContainsString('rpos-ewallet', $page);
        $this->assertSame($entries, (string) self::$db->query('SELECT COUNT(*) FROM rpos_wallet_entries')->fetchColumn(), 'nothing deleted');
        $this->assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM rpos_wallets')->fetchColumn());
        // a closed count with entries keeps its figures and its line while off
        $shift = (int) self::$db->query('SELECT MIN(cashup_id) FROM rpos_wallet_entries')->fetchColumn();
        [, , $slip] = self::request($owner[0], 'GET', 'cashups/slip/' . $shift);
        $this->assertStringContainsString('Cash-in and cash-out (net cash)', $slip);
        $this->assertSame(3, (int) self::$db->query("SELECT COUNT(*) FROM grants WHERE permission_id = 'cashups_ewallet'")->fetchColumn(), 'her grant kept (and the admin\'s and super\'s)');
    }
}

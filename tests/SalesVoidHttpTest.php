<?php
use PHPUnit\Framework\TestCase;

/*
 * A completed sale is never changed, a mistake is voided with a reason (#97), over HTTP end to end through Trongate,
 * modules/guard and the Sales controller: a throwaway shop under dev/tenants (made as tools/new-shop.php makes one,
 * removed afterwards) served by `php -S` with dev/router.php. Every edit path of a completed sale is refused by a
 * direct POST too (409, said plainly): the Update dialog's fields, OSPOS's Delete and Restore (from the dialog and from
 * the toolbar). Void needs the sales_delete grant and a reason, records it, gives the stock back once, numbers its slip
 * (REPRINT after the first print) and marks the receipt VOID; a note changes nothing of the sale. The activity log
 * holds each of it, and only a manager opens it.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class SalesVoidHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-void-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");

        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Void Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a cashier: sells and sees Daily Sales, but may not void (no sales_delete) nor open the activity log (no config)
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Kim', 'Cashier', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('kim', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock', 'reports', 'reports_sales'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted) VALUES (1, 'Gauze', 'Medical', '', 500, 10000, 0, 0, 0, 0, 0)");
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 8000)'); // 10, less the two sales below
        // sale 2 is the cashier's own (#96: a cashier opens only the sales they rang up)
        foreach ([1, 2] as $sale) {
            $by = $sale === 2 ? 3 : 2;
            $db->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, invoice_number, sale_status, sale_type) VALUES ($sale, '" . date('Y-m-d') . " 09:0$sale:00', NULL, $by, 'as rung', NULL, 0, 0)");
            $db->exec("INSERT INTO sales_items (sale_id, item_id, line, description, serialnumber, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location, print_option) VALUES ($sale, 1, 1, '', '', 1000, 500, 10000, 0, 0, 1, 0)");
            $db->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, employee_id, payment_time, reference_code) VALUES ($sale, 'Cash', 10000, 0, 0, 2, '" . date('Y-m-d') . " 09:0$sale:00', '')");
            $db->exec("INSERT INTO inventory (trans_date, trans_items, trans_user, trans_location, trans_comment, trans_inventory) VALUES ('" . date('Y-m-d') . " 09:0$sale:00', 1, 2, 1, 'POS $sale', -1000)");
        }
        self::$db = $db;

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
        foreach (glob(sys_get_temp_dir() . '/rpos-void-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** Signed in as $username: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-void-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status);
        [, , $home] = self::request($jar, 'GET', 'sales/manage');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'signed in as ' . $username);

        return [$jar, $m[1]];
    }

    private static function sale(int $id): array
    {
        return self::$db->query('SELECT * FROM sales WHERE sale_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    private static function stock(): int
    {
        return (int) self::$db->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn();
    }

    public function test_a_completed_sale_refuses_every_edit_by_direct_post_and_is_voided_with_a_reason(): void
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        $before = self::sale(1);

        // the dialog: read-only, Void offered (the manager holds sales_delete)
        [$status, , $dialog] = self::request($jar, 'GET', 'sales/edit/1', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-sale-locked data-rpos-can-void="1"', $dialog);
        $this->assertStringNotContainsString('name="date"', $dialog);
        $this->assertStringNotContainsString('name="customer_id"', $dialog);

        // every edit path, posted by hand: 409, said plainly, nothing changed
        $edits = [
            ['sales/save/1', ['rpos_action' => 'submit', 'date' => '01/01/2026 08:00:00 AM', 'customer_id' => '', 'employee_id' => '1', 'comment' => 'changed', 'invoice_number' => 'X1', 'number_of_payments' => '1', 'payment_id_0' => '1', 'payment_type_0' => 'GCash', 'refund_type_0' => 'Cash']],
            ['sales/save/1', ['rpos_action' => 'submit', 'buyer_id_number' => 'OSCA-1', 'buyer_name' => 'x']],
            ['sales/save/1', ['rpos_action' => 'delete']],
            ['sales/save/1', ['rpos_action' => 'restore']],
            ['sales/delete', ['ids' => ['1', '2']]],
            ['sales/restore', ['ids' => ['1']]],
        ];
        foreach ($edits as [$path, $post]) {
            foreach ([false, true] as $htmx) {
                [$status, $headers, $body] = self::request($jar, 'POST', $path, $post + ['csrf_token' => $csrf], $htmx);
                $this->assertSame(409, $status, $path . ' ' . json_encode($post));
                if ($htmx) {
                    $this->assertStringContainsString('rpos-toast', $headers['hx-trigger'] ?? '', $path);
                } else {
                    $this->assertStringStartsWith('text/plain', $headers['content-type'] ?? '');
                    $this->assertStringContainsString('void', strtolower($body), $path);
                }
            }
        }
        $this->assertSame($before, self::sale(1));
        $this->assertSame([8000, 0], [self::stock(), (int) self::$db->query('SELECT COUNT(*) FROM rpos_voids')->fetchColumn()]);

        // Void without a reason: the dialog again with what to fix
        [$status, , $body] = self::request($jar, 'POST', 'sales/save/1', ['rpos_action' => 'void', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Choose why the sale is voided.', $body);
        [, , $body] = self::request($jar, 'POST', 'sales/save/1', ['rpos_action' => 'void', 'void_reason' => 'other', 'void_text' => '', 'csrf_token' => $csrf], true);
        $this->assertStringContainsString('Other needs the details', $body);
        $this->assertSame(0, (int) self::sale(1)['sale_status']);

        // with a reason: voided, recorded, the stock back once, the dialog now shows the void
        [$status, $headers, $body] = self::request($jar, 'POST', 'sales/save/1', ['rpos_action' => 'void', 'void_reason' => 'wrong_price', 'void_text' => 'P100 not P90', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-void-banner', $body);
        $this->assertStringContainsString('data-rpos-can-void="0"', $body);
        $this->assertStringContainsString('POS 1 voided', json_decode($headers['hx-trigger'], true)['rpos-toast']['message']);
        // the next step (#159): ring it again at the register
        $next = json_decode($headers['hx-trigger'], true)['rpos-toast']['next'] ?? [];
        $this->assertSame('Ring it again', $next[0]['label'] ?? null);
        $this->assertStringEndsWith('/sales', (string) ($next[0]['href'] ?? ''));
        $this->assertSame(2, (int) self::sale(1)['sale_status']);
        $this->assertSame(9000, self::stock());
        $void = self::$db->query('SELECT * FROM rpos_voids')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([1, 0, 2, 'wrong_price', 'P100 not P90'], [(int) $void['sale_id'], (int) $void['was_status'], (int) $void['voided_by'], $void['reason_code'], $void['reason_text']]);
        [, , $body] = self::request($jar, 'POST', 'sales/save/1', ['rpos_action' => 'void', 'void_reason' => 'duplicate', 'csrf_token' => $csrf], true);
        $this->assertStringContainsString('already voided', $body);
        $this->assertSame([9000, 1], [self::stock(), (int) self::$db->query('SELECT COUNT(*) FROM rpos_voids')->fetchColumn()], 'once');

        // the VOID slip: its number, what it voids, why; REPRINT from the second print on
        [$status, , $slip] = self::request($jar, 'GET', 'sales/void_slip/1');
        $this->assertSame(200, $status);
        $text = html_entity_decode(strip_tags($slip));
        foreach (['VOID', 'Void record no. ' . (int) $void['void_id'], 'POS 1', 'Wrong price: P100 not P90', 'THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.'] as $line) {
            $this->assertStringContainsString($line, $text, $line);
        }
        $this->assertStringNotContainsString('REPRINT', $slip);
        [, , $again] = self::request($jar, 'GET', 'sales/void_slip/1');
        $this->assertStringContainsString('id="void_reprint">REPRINT', $again);
        [, , $none] = self::request($jar, 'GET', 'sales/void_slip/2');
        $this->assertStringNotContainsString('rpos-void-slip-title', $none, 'a sale not voided has no void slip');
        // its receipt printed again says VOID
        [, , $receipt] = self::request($jar, 'GET', 'sales/receipt/1');
        $this->assertStringContainsString('id="rpos-void-mark"', $receipt);
        $this->assertStringContainsString('rpos-voided', $receipt);
        [, , $kept] = self::request($jar, 'GET', 'sales/receipt/2');
        $this->assertStringNotContainsString('id="rpos-void-mark"', $kept);

        // a note: kept in the activity log, the sale unchanged
        [$status, , $notes] = self::request($jar, 'POST', 'sales/note/2', ['note' => 'Customer asked for a copy.', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Customer asked for a copy.', $notes);
        $this->assertSame('as rung', self::sale(2)['comment']);

        // the activity log: each of it, for the manager; print and CSV
        $actions = self::$db->query("SELECT action FROM rpos_activity WHERE action LIKE 'sale.%' ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(array_merge(array_fill(0, 12, 'sale.refused'), ['sale.voided', 'sale.void_printed', 'sale.void_printed', 'sale.note']), $actions);
        $this->assertSame('manager', self::$db->query("SELECT e.username FROM rpos_activity a JOIN employees e ON e.person_id = a.person_id WHERE a.action = 'auth.sign_in'")->fetchColumn());
        [$status, , $page] = self::request($jar, 'GET', 'activity_log');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Activity log', $page);
        $this->assertStringContainsString('Sale voided', $page);
        [$status, $headers, $csv] = self::request($jar, 'GET', 'activity_log/csv?start_date=' . date('Y-m-d') . '&end_date=' . date('Y-m-d') . '&group=sale');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('text/csv', $headers['content-type']);
        $this->assertStringContainsString('sale.voided', $csv);
        [$status, , $print] = self::request($jar, 'GET', 'activity_log/print?start_date=' . date('Y-m-d') . '&end_date=' . date('Y-m-d'));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('AUDIT TRAIL', $print);
        $this->assertStringContainsString('User ID: manager', html_entity_decode(strip_tags($print)));
        $this->assertSame(['activity.exported', 'activity.printed'], self::$db->query("SELECT action FROM rpos_activity WHERE action LIKE 'activity.%' ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_cashier_cannot_void_nor_open_the_activity_log(): void
    {
        [$jar, $csrf] = self::sign_in('kim', 'cashier-password');
        [, , $dialog] = self::request($jar, 'GET', 'sales/edit/2', [], true);
        $this->assertStringContainsString('data-rpos-can-void="0"', $dialog);
        [$status] = self::request($jar, 'GET', 'sales/edit/1', [], true);
        $this->assertSame(404, $status, "another cashier's sale is not theirs to open (#96)");
        [$status] = self::request($jar, 'POST', 'sales/save/2', ['rpos_action' => 'void', 'void_reason' => 'duplicate', 'csrf_token' => $csrf], true);
        $this->assertSame(403, $status);
        $this->assertSame(0, (int) self::sale(2)['sale_status']);
        [$status, , $page] = self::request($jar, 'GET', 'activity_log');
        $this->assertSame(403, $status);
        $this->assertStringContainsString("for the shop's managers", html_entity_decode($page, ENT_QUOTES));
        [$status] = self::request($jar, 'GET', 'activity_log/csv');
        $this->assertSame(403, $status);
    }

    public function test_a_pc_that_is_no_machine_warns_everyone_on_the_register(): void
    {
        // a shop without machines: no word of them
        [$jar] = self::sign_in('kim', 'cashier-password');
        [, , $page] = self::request($jar, 'GET', 'sales');
        $this->assertStringNotContainsString('rpos-register-machine-notice', $page);
        // a shop with a machine, on a PC that is none of them (#127; owner, 2026-10-27: "Sell, warn everyone"): the cashier
        // is warned too and told who sets it; whoever has Settings gets the way there
        self::$db->exec("INSERT INTO rpos_machines (name, location_id, min, serial_no, ptu_no, ptu_date, created_at, updated_at) VALUES ('Counter 1', 1, 'MIN-127', 'SN-127', 'PTU-127', '2026-01-02', '2026-10-27 21:00:00', '2026-10-27 21:00:00')");
        try {
            [, , $page] = self::request($jar, 'GET', 'sales');
            $this->assertStringContainsString('id="rpos-register-machine-notice"', $page);
            $this->assertStringContainsString("This device is not one of the shop's BIR machines", html_entity_decode($page, ENT_QUOTES));
            $this->assertStringContainsString('Ask whoever has Settings in your shop', $page);
            $this->assertStringNotContainsString('config/tab/tax', $page, 'not a way they cannot take');
            [$manager] = self::sign_in('manager', 'manager-password');
            [, , $page] = self::request($manager, 'GET', 'sales');
            $this->assertStringContainsString('id="rpos-register-machine-notice"', $page);
            $this->assertStringContainsString('config/tab/tax#rpos-machines', $page);
            $this->assertStringNotContainsString('Ask whoever has Settings in your shop', $page);
        } finally {
            self::$db->exec('DELETE FROM rpos_machines');
        }
    }
}

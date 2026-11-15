<?php
use PHPUnit\Framework\TestCase;

/*
 * Every return names its original receipt and its reason (#350; owner, 2026-11-15 dialog "Cashiers keep Return +
 * alert"; core/Pos/Returns, migrations/0054), over HTTP end to end through Trongate, modules/guard and the Sales
 * controller, as a cashier who holds no Void (sales_delete) and no Reports: a throwaway shop under dev/tenants (made as
 * tools/new-shop.php makes one, removed afterwards) served by `php -S` with dev/router.php.
 *   - A return without its reason, or without its receipt, saves nothing: the cart stays and the register says what is
 *     missing.
 *   - A receipt that doesn't exist, was voided, is on hold, or doesn't hold the item is refused; so is more than it sold,
 *     counting the returns made against it before.
 *   - A good return saves, keeps its receipt and reason (rpos_sale_returns), logs sale.returned naming both, prints them
 *     on its receipt, and queues one alert: to the owner (Reports, a phone), never to the cashier who rang it.
 *   - A minus line in a normal sale is held to the same rules.
 * A device's pushed return (no reason or receipt) is in tests/SyncHttpTest.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class SalesReturnsHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private const OWNER_TOKEN = 'fcm-owner:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const CASHIER_TOKEN = 'fcm-jeana:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-return-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");

        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Return Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // the cashier (the job's preset: Sales, no Void, no Reports), as at KXP
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Jeana', 'Catambay', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('jeana', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        // a phone for alerts each: the owner's (person 2, every grant) and the cashier's own
        foreach ([2 => self::OWNER_TOKEN, 3 => self::CASHIER_TOKEN] as $person => $token) {
            $db->prepare("INSERT INTO rpos_phones (person_id, public_key, linked_at, push_token) VALUES (?, 'k', '2026-11-15 08:00:00', ?)")->execute([$person, $token]);
        }
        $items = [[1, 'Mefenamic 500mg', 1100], [2, 'Best Nipple Small', 3500], [3, 'Efficascent 25ml', 4500]];
        foreach ($items as [$id, $name, $price]) {
            $db->prepare("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted) VALUES (?, ?, 'Pharmacy', '', 500, ?, 0, 0, 0, 0, 0)")->execute([$id, $name, $price]);
            $db->exec("INSERT INTO item_quantities (item_id, location_id, quantity) VALUES ($id, 1, 50000)");
        }
        $today = date('Y-m-d');
        // POS 10: Mefenamic x2 and Best Nipple x1, completed; POS 11 voided; POS 12 on hold; POS 13 Mefenamic x1, already
        // returned once (POS 14, a return linked to it)
        $sale = static function (int $id, int $status, int $type, array $lines) use ($db, $today): void {
            $db->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, invoice_number, sale_status, sale_type) VALUES ($id, '$today 09:00:00', NULL, 3, '', NULL, $status, $type)");
            $n = 0;
            $total = 0;
            foreach ($lines as [$item, $quantity, $price]) {
                $n++;
                $total += intdiv($quantity * $price, 1000);
                $db->exec("INSERT INTO sales_items (sale_id, item_id, line, description, serialnumber, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location, print_option) VALUES ($id, $item, $n, '', '', $quantity, 500, $price, 0, 0, 1, 0)");
            }
            $db->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, employee_id, payment_time, reference_code) VALUES ($id, 'Cash', $total, 0, 0, 3, '$today 09:00:00', '')");
        };
        $sale(10, 0, 0, [[1, 2000, 1100], [2, 1000, 3500]]);
        $sale(11, 2, 0, [[1, 1000, 1100]]);
        $sale(12, 1, 0, [[1, 1000, 1100]]);
        $sale(13, 0, 0, [[1, 1000, 1100]]);
        $sale(14, 0, 4, [[1, -1000, 1100]]);
        $db->exec("INSERT INTO rpos_sale_returns (sale_id, return_of, reason_code, reason_text, source, device_id, created_by, created_at) VALUES (14, 13, 'defective', '', 'register', NULL, 3, '$today 10:00:00')");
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
        $run = dirname(__DIR__) . '/dev/run/push';
        foreach ([self::$dir, $run . '/out/' . self::$slug] as $dir) {
            if (self::$slug !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        if (self::$slug !== '') {
            @unlink($run . '/tokens/' . self::$slug . '.json');
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-return-jar-*') ?: [] as $jar) {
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

    /** Signed in as $username, a fresh register: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-return-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status);
        [, , $page] = self::request($jar, 'GET', 'sales');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'signed in as ' . $username);

        return [$jar, $m[1]];
    }

    /** A register action (HTMX): [status, headers, the register drawn again, its text as read] */
    private static function act(array $session, string $path, array $post = []): array
    {
        [$status, $headers, $body] = self::request($session[0], 'POST', $path, $post + ['csrf_token' => $session[1]], true);

        return [$status, $headers, $body, html_entity_decode(strip_tags($body), ENT_QUOTES)];
    }

    /** The cashier, in Return mode with $items in the cart (each a minus line) and their money paid out */
    private static function return_cart(array $items, string $paid): array
    {
        $jeana = self::sign_in('jeana', 'cashier-password');
        [$status] = self::act($jeana, 'sales/change_mode', ['mode' => 'return']);
        TestCase::assertSame(200, $status);
        foreach ($items as $item) {
            self::act($jeana, 'sales/add', ['item' => (string) $item]);
        }
        [$status, , $body] = self::act($jeana, 'sales/add_payment', ['payment_type' => 'Cash', 'amount_tendered' => $paid]);
        TestCase::assertSame(200, $status);
        TestCase::assertStringContainsString('id="finish_sale_button"', $body, 'Complete is offered');

        return $jeana;
    }

    private static function rows_of(string $sql): int
    {
        return (int) self::$db->query($sql)->fetchColumn();
    }

    /**
     * The alerts queued, or already written out for the admin (dev/run/push/out, when that folder exists): each with the
     * person it is for, once, in the order they were queued. The request writes its queue out after its answer (Push::soon,
     * at shutdown, in a transaction), so a read in between can find an alert in both places, or a new one still queued
     * beside an older one written out: each is keyed by its push id
     * @return list<array{person_id: int, kind: string, title: string, body: string, tag: string}>
     */
    private static function alerts(): array
    {
        $out = [];
        foreach (self::$db->query('SELECT push_id, person_id, kind, title, body, tag FROM rpos_push_queue ORDER BY push_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['push_id']] = ['person_id' => (int) $row['person_id'], 'kind' => $row['kind'], 'title' => $row['title'], 'body' => $row['body'], 'tag' => $row['tag']];
        }
        foreach (glob(dirname(__DIR__) . '/dev/run/push/out/' . self::$slug . '/*.json') ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true)['messages'] ?? [] as $m) {
                $person = self::$db->prepare('SELECT person_id FROM rpos_phones WHERE push_token = ?');
                $person->execute([$m['token']]);
                $out[(int) $m['id']] = ['person_id' => (int) $person->fetchColumn(), 'kind' => $m['kind'], 'title' => $m['title'], 'body' => $m['body'], 'tag' => $m['tag']];
            }
        }
        ksort($out);

        return array_values($out);
    }

    public function test_a_return_without_its_reason_or_its_receipt_saves_nothing(): void
    {
        // a sale's register has no such box; and its own refusals stay at the register's top
        $plain = self::sign_in('jeana', 'cashier-password');
        [, , $body] = self::act($plain, 'sales/add', ['item' => '1']);
        $this->assertStringNotContainsString('id="rpos-return"', $body);
        [, , $body] = self::act($plain, 'sales/add', ['item' => 'no-such-item-350']);
        $this->assertMatchesRegularExpression('/<div id="rpos-register-messages">\s*<div class="[^"]*tw-alert-danger" role="alert">/', $body, 'an item refused: said at the top as before');

        $jeana = self::return_cart([1], '-11.00');
        // a scan's Enter (or a typed one) in the receipt box checks the fields (sales/check_return)
        [, , $body] = self::act($jeana, 'sales/check_return', ['return_receipt' => '', 'return_reason' => '', 'return_text' => '']);
        $this->assertStringContainsString('id="rpos-return"', $body, 'the two fields beside Complete in Return mode');
        $this->assertStringContainsString('name="return_receipt"', $body);
        $this->assertStringContainsString('name="return_reason"', $body);
        $this->assertStringContainsString('hx-post="' . 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/sales/check_return" hx-trigger="keydown[key==\'Enter\'] from:#rpos-return-receipt"', $body, 'the receipt box\'s Enter checks');
        // no button of its own (the reason's picker is the box's only button): the cashier's flow gains only the fields
        $start = (int) strpos($body, 'id="rpos-return"');
        $box = substr($body, $start, (int) strpos($body, '</form>', $start) - $start);
        $this->assertSame(1, substr_count($box, '<button'), 'only the picker');
        $this->assertStringContainsString('<button type="button" class="btn dropdown-toggle', $box);
        $this->assertStringNotContainsString('rpos-return-check', $body);
        // in the register's own Tab order: after the amount, the receipt, the reason's button, the details, then Complete
        $tab = static function (string $pattern) use ($body): int {
            TestCase::assertSame(1, preg_match($pattern, $body, $m), $pattern);

            return (int) $m[1];
        };
        $receipt = $tab('/id="rpos-return-receipt"[^>]*tabindex="(\d+)"/s');
        $this->assertGreaterThan($tab('/id="amount_tendered"[^>]*tabindex="(\d+)"/s'), $receipt);
        $this->assertSame([$receipt + 1, $receipt + 2, $receipt + 3], [$tab('/data-id="rpos-return-reason" tabindex="(\d+)"/'), $tab('/id="rpos-return-text"[^>]*tabindex="(\d+)"/s'), $tab('/id="finish_sale_button"[^>]*tabindex="(\d+)"/s')]);
        // the reason's picker as wide as the boxes
        $this->assertMatchesRegularExpression('/<div class="dropdown bootstrap-select show-menu-arrow bs3" style="width: 100%;" data-rpos-picker><select name="return_reason" id="rpos-return-reason"/', $body);
        $sales = self::rows_of('SELECT COUNT(*) FROM sales');
        $cases = [
            [[], 'This return needs its reason and the original receipt number.', 'rpos-return-receipt'],
            [['return_reason' => 'wrong_item'], 'Scan or type the number of the receipt being returned', 'rpos-return-receipt'],
            [['return_receipt' => 'POS 10'], 'Choose why the item is returned.', null],
            [['return_receipt' => 'POS 10', 'return_reason' => 'other', 'return_text' => '  '], 'Other needs the details.', 'rpos-return-text'],
        ];
        foreach ($cases as [$post, $said, $marked]) {
            [$status, $headers, $body, $text] = self::act($jeana, 'sales/complete', $post + ['return_receipt' => '', 'return_reason' => '', 'return_text' => '']);
            $this->assertSame(200, $status, json_encode($post));
            $this->assertArrayNotHasKey('hx-redirect', $headers, 'no receipt: nothing was completed');
            $this->assertStringContainsString($said, $text, json_encode($post));
            $this->assertStringContainsString('Mefenamic 500mg', $text, 'the cart stays');
            $this->assertMatchesRegularExpression('/id="rpos-return-said" role="alert">.*' . preg_quote(htmlspecialchars($said, ENT_QUOTES), '/') . '/', $body, 'said beside the fields');
            // and only there: not again at the register's top
            $this->assertSame(1, substr_count($text, $said), 'said once');
            $this->assertMatchesRegularExpression('/<div id="rpos-register-messages">\s*<\/div>/', $body, 'nothing at the top');
            if ($marked !== null) {
                $this->assertMatchesRegularExpression('/id="' . $marked . '"[^>]*aria-invalid="true"/s', $body, 'the field to fix is marked');
            }
        }
        $this->assertSame($sales, self::rows_of('SELECT COUNT(*) FROM sales'), 'nothing saved');
        $this->assertSame(0, self::rows_of("SELECT COUNT(*) FROM rpos_activity WHERE action = 'sale.returned'"));
        $this->assertSame([], self::alerts());
    }

    public function test_a_receipt_that_is_unknown_voided_on_hold_or_without_the_item_is_refused(): void
    {
        $jeana = self::return_cart([1], '-11.00');
        $sales = self::rows_of('SELECT COUNT(*) FROM sales');
        foreach (['POS 9999' => 'No sale has the number POS 9999', '9999' => 'No sale has the number 9999', 'POS 11' => "POS 11 was voided, so it can't be returned.",
            'POS 12' => 'POS 12 is not a completed sale', 'POS 14' => 'POS 14 is itself a return'] as $receipt => $said) {
            [$status, $headers, , $text] = self::act($jeana, 'sales/complete', ['return_receipt' => $receipt, 'return_reason' => 'wrong_item', 'return_text' => '']);
            $this->assertSame(200, $status, $receipt);
            $this->assertArrayNotHasKey('hx-redirect', $headers, $receipt);
            $this->assertStringContainsString($said, $text, $receipt);
        }
        // an item the receipt never sold
        $other = self::return_cart([3], '-45.00');
        [, , , $text] = self::act($other, 'sales/complete', ['return_receipt' => 'POS 10', 'return_reason' => 'wrong_item', 'return_text' => '']);
        $this->assertStringContainsString('Efficascent 25ml is not on POS 10: only what that receipt sold can be returned.', $text);
        // the receipt box's Enter (sales/check_return) says the same before Complete, and a scan's text is read as the
        // barcode prints it
        [$status, , , $text] = self::act($other, 'sales/check_return', ['return_receipt' => 'pos10', 'return_reason' => 'wrong_item', 'return_text' => '']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Efficascent 25ml is not on POS 10', $text);
        $this->assertSame($sales, self::rows_of('SELECT COUNT(*) FROM sales'), 'nothing saved');
        $this->assertSame([], self::alerts());
    }

    public function test_more_than_the_receipt_sold_less_its_earlier_returns_is_refused(): void
    {
        // POS 13 sold one Mefenamic and POS 14 already returned it
        $jeana = self::return_cart([1], '-11.00');
        [, , , $text] = self::act($jeana, 'sales/complete', ['return_receipt' => 'POS 13', 'return_reason' => 'defective', 'return_text' => '']);
        $this->assertStringContainsString('Mefenamic 500mg: at most 0 can be returned on POS 13 (bought 1, returned before 1).', $text);
        // POS 10 sold two: three is too many
        $three = self::return_cart([1, 1, 1], '-33.00');
        [, , $body, $text] = self::act($three, 'sales/complete', ['return_receipt' => 'POS 10', 'return_reason' => 'defective', 'return_text' => '']);
        $this->assertStringContainsString('Mefenamic 500mg: at most 2 can be returned on POS 10 (bought 2, returned before 0).', $text);
        $this->assertSame(0, self::rows_of('SELECT COUNT(*) FROM sales WHERE sale_id > 14'));
    }

    public function test_a_good_return_is_kept_logged_printed_and_told_to_the_owner_only(): void
    {
        // a receipt scanned in Return mode fills its number
        $scan = self::sign_in('jeana', 'cashier-password');
        self::act($scan, 'sales/change_mode', ['mode' => 'return']);
        [, , $body] = self::act($scan, 'sales/add', ['item' => 'POS 10']);
        $this->assertMatchesRegularExpression('/id="rpos-return-receipt" value="POS 10"/', $body);

        // KXP's: one Best Nipple Small of POS 10 back, its ₱35 out of the drawer
        $jeana = self::return_cart([2], '-35.00');
        [$status, , $body, $text] = self::act($jeana, 'sales/check_return', ['return_receipt' => 'POS 10', 'return_reason' => 'exchange', 'return_text' => 'pinapalitan ng wideneck']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('The receipt and the items match: return for POS 10.', $text);
        $this->assertStringContainsString('id="rpos-return-said" role="status"', $body);
        [$status, $headers] = self::act($jeana, 'sales/complete', ['return_receipt' => 'POS 10', 'return_reason' => 'exchange', 'return_text' => 'pinapalitan ng wideneck']);
        $this->assertSame(204, $status);
        $this->assertMatchesRegularExpression('#/sales/receipt/(\d+)$#', $headers['hx-redirect'] ?? '');
        $id = (int) preg_replace('#^.*/sales/receipt/#', '', $headers['hx-redirect']);
        $sale = self::$db->query('SELECT * FROM sales WHERE sale_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([0, 4, 3], [(int) $sale['sale_status'], (int) $sale['sale_type'], (int) $sale['employee_id']]);

        // kept: its receipt and reason
        $row = self::$db->query('SELECT * FROM rpos_sale_returns WHERE sale_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([10, 'exchange', 'pinapalitan ng wideneck', 'register', null, 3], [(int) $row['return_of'], $row['reason_code'], $row['reason_text'], $row['source'], $row['device_id'], (int) $row['created_by']]);
        // logged: sale.returned names both
        $log = self::$db->query("SELECT * FROM rpos_activity WHERE action = 'sale.returned' AND what_id = '$id'")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $log);
        $this->assertSame(3, (int) $log[0]['person_id']);
        $this->assertStringContainsString('return of POS 10', $log[0]['summary']);
        $this->assertStringContainsString('exchange: pinapalitan ng wideneck', $log[0]['summary']);
        $after = json_decode((string) $log[0]['after_json'], true);
        $this->assertSame([10, 'exchange', 'pinapalitan ng wideneck'], [$after['return_of'], $after['reason']['code'], $after['reason']['text']]);
        // told: one alert, to the owner, never to the cashier who rang it
        $alerts = self::alerts();
        $this->assertCount(1, $alerts);
        $this->assertSame([2, 'sale_voided', 'sale_returned-' . $id], [$alerts[0]['person_id'], $alerts[0]['kind'], $alerts[0]['tag']]);
        $this->assertSame('Return · ₱35.00', $alerts[0]['title']);
        $this->assertSame('POS ' . $id . ' for POS 10, by Jeana Catambay · Exchange for another item: pinapalitan ng wideneck', $alerts[0]['body']);

        // its receipt says what it returns and why
        [$status, , $receipt] = self::request($jeana[0], 'GET', 'sales/receipt/' . $id);
        $this->assertSame(200, $status);
        $text = html_entity_decode(strip_tags($receipt), ENT_QUOTES);
        $this->assertStringContainsString('Return for POS 10', $text);
        // the reason as the VOID slip prints one: its label, then the reason with its words (one colon, never two)
        $this->assertStringContainsString('<dt>Reason</dt><dd id="rpos-return-mark-reason">Exchange for another item: pinapalitan ng wideneck</dd>', $receipt);
        $this->assertStringNotContainsString('Reason:', $text);
        // the register's reason picker keeps its id to itself
        $this->assertStringNotContainsString('id="rpos-return-reason"', $receipt);
        [, , $plain] = self::request($jeana[0], 'GET', 'sales/receipt/10');
        $this->assertStringNotContainsString('id="rpos-return-mark"', $plain, 'a sale says nothing of returns');
        // and the owner's Daily Sales dialog of it: the original receipt and the reason, a row each
        $owner = self::sign_in('manager', 'manager-password');
        [$status, , $dialog] = self::request($owner[0], 'GET', 'sales/edit/' . $id, [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<dt>Original receipt</dt><dd>POS 10</dd>', $dialog);
        $this->assertStringContainsString('<dt>Reason</dt><dd>Exchange for another item: pinapalitan ng wideneck</dd>', $dialog);

        // that Best Nipple is back now: a second return of it against POS 10 is refused
        $again = self::return_cart([2], '-35.00');
        [, , , $text] = self::act($again, 'sales/complete', ['return_receipt' => 'POS 10', 'return_reason' => 'exchange', 'return_text' => '']);
        $this->assertStringContainsString('Best Nipple Small: at most 0 can be returned on POS 10 (bought 1, returned before 1).', $text);
        $this->assertCount(1, self::alerts());
    }

    public function test_a_minus_line_in_a_normal_sale_is_a_return_too(): void
    {
        $jeana = self::sign_in('jeana', 'cashier-password');
        [, , $body] = self::act($jeana, 'sales/add', ['item' => '1']);
        $this->assertStringNotContainsString('id="rpos-return"', $body);
        $this->assertSame(1, preg_match('#sales/edit_item/(\d+)#', $body, $m));
        [, , $body] = self::act($jeana, 'sales/edit_item/' . $m[1], ['price' => '11.00', 'quantity' => '-1', 'discount' => '0', 'description' => '', 'serialnumber' => '']);
        $this->assertStringContainsString('id="rpos-return"', $body, 'a minus line brings the two fields');
        $this->assertStringContainsString('id="finish_sale_button"', $body, 'and the sale is offered to complete with money out, as before');
        $before = self::rows_of('SELECT COUNT(*) FROM sales');
        [$status, $headers, , $text] = self::act($jeana, 'sales/complete', ['return_receipt' => '', 'return_reason' => '', 'return_text' => '']);
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('hx-redirect', $headers);
        $this->assertStringContainsString('This return needs its reason and the original receipt number.', $text);
        $this->assertSame($before, self::rows_of('SELECT COUNT(*) FROM sales'));
        $alerts = count(self::alerts());

        [$status, $headers] = self::act($jeana, 'sales/complete', ['return_receipt' => 'POS 10', 'return_reason' => 'wrong_item', 'return_text' => '']);
        $this->assertSame(204, $status);
        $id = (int) preg_replace('#^.*/sales/receipt/#', '', $headers['hx-redirect'] ?? '');
        $this->assertSame(0, (int) self::$db->query('SELECT sale_type FROM sales WHERE sale_id = ' . $id)->fetchColumn(), 'still a sale');
        $this->assertSame([10, 'wrong_item'], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, self::$db->query('SELECT return_of, reason_code FROM rpos_sale_returns WHERE sale_id = ' . $id)->fetch(PDO::FETCH_ASSOC))));
        $this->assertStringContainsString('return of POS 10 · wrong_item', (string) self::$db->query("SELECT summary FROM rpos_activity WHERE action = 'sale.returned' AND what_id = '$id'")->fetchColumn());
        $new = array_slice(self::alerts(), $alerts);
        $this->assertCount(1, $new);
        $this->assertSame([2, 'sale_returned-' . $id, 'POS ' . $id . ' for POS 10, by Jeana Catambay · Wrong item'], [$new[0]['person_id'], $new[0]['tag'], $new[0]['body']]);
    }
}

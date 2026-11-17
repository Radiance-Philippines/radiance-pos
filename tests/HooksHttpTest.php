<?php
use PHPUnit\Framework\TestCase;
use Radiance\Hooks\Receiver;

/*
 * Incoming webhooks through the web server, end to end (#382; modules/hooks, modules/webhooks, core/Hooks), on a throwaway shop under
 * dev/tenants served by `php -S` with dev/router.php: the owner makes hooks in Office > Webhooks (the form's POST, the secret shown
 * once), a sender posts to /<shop>/hooks/<id> with a signature, and each action does its one thing on the shop's own tables:
 *   - a held sale (the register's own On hold row: suspended, POS, no payment, no number, no stock moved) found by the cashier it is held
 *     for, never by another cashier; nothing becomes a sale by itself;
 *   - a notice to every employee, its text escaped; a payment reference noted in the activity log against a sale, the sale untouched;
 *   - a mapping that cannot be used stored as failed with its reason, and Replay (owner only) running it again once the shop has the item;
 *   - the permission (a cashier is refused the page and every change), the detail with its secrets masked, the mapping test that
 *     writes nothing, the secret sealed in the file and replaced by a new one, an off hook that answers as one that is not there,
 *     the staging copy that keeps and does nothing, and no session cookie for the sender.
 * The signature, replay, size and rate rules themselves are in HooksReceiverTest.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class HooksHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private static int $manager = 0;
    /** @var array{0: string, 1: string}|null the owner's cookie jar and CSRF token */
    private static ?array $owner = null;
    private static ?array $cashier = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-hooks-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::write_env('');
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Hooks Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$manager = (int) $db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        // a cashier: sells (with the branch's stock) and nothing else
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        $item = static fn (int $id, string $name, string $number, int $price): mixed => $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number) VALUES ($id, '$name', 'Medicine', '', 150, $price, 0, 0, 0, 0, 0, '$number')");
        $item(1, 'Paracetamol 500mg', '4800016644115', 250);
        $item(2, 'Ibuprofen 200mg', 'IB200', 400);
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 40000), (2, 1, 40000)');
        // a completed sale a payment reference is noted on (no stock or payment rows needed for that)
        $db->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, invoice_number, quote_number, work_order_number, sale_status, sale_type) VALUES (50, '2026-11-18 09:00:00', NULL, " . self::$manager . ", 'rung at the counter', 'INV-50', NULL, NULL, 0, 0)");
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
        foreach (glob(sys_get_temp_dir() . '/rpos-hooks-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        self::$owner ??= self::sign_in('manager', 'manager-password');
        self::$cashier ??= self::sign_in('carla', 'cashier-password');
    }

    private static function write_env(string $more): void
    {
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . str_repeat('k9', 20) . "\nHOOKS_IP_LIMIT=100000\n" . $more);
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ];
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

    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-hooks-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** A panel's request as the page makes it (HTMX into #rpos-webhooks-body) by $who ([jar, csrf]) */
    private static function panel(array $who, string $method, string $path, array $post = []): array
    {
        return self::request($who[0], $method, $path, http_build_query($post), ['X-CSRF-Token: ' . $who[1], 'HX-Request: true', 'HX-Target: rpos-webhooks-body']);
    }

    /** A hook made through the form: [id, secret, the panel's HTML] */
    private static function make_hook(array $fields): array
    {
        [$status, , $html] = self::panel(self::$owner, 'POST', 'webhooks/create', $fields + ['name' => 'Test hook', 'auth_mode' => 'hmac']);
        TestCase::assertSame(200, $status, $html);
        TestCase::assertStringContainsString('data-rpos-wh-secret', $html, 'the address and secret are shown');
        preg_match('#<code id="rpos-wh-url"[^>]*>[^<]*/hooks/([a-f0-9]{24})</code>#', $html, $url);
        preg_match('#<code id="rpos-wh-secret"[^>]*>(rpwh_[a-f0-9]{48})</code>#', $html, $secret);
        TestCase::assertNotEmpty($url[1] ?? '', 'the address');
        TestCase::assertNotEmpty($secret[1] ?? '', 'the secret');

        return [$url[1], $secret[1], $html];
    }

    private static function call(string $id, string $secret, string $body, array $more = [], ?int $time = null, ?string $nonce = null): array
    {
        // every call its own timestamp (inside the 5 minutes): the signature is what makes a call "the same call"
        static $n = 0;
        $time ??= time() - 100 + (++$n % 200);
        $headers = ['Content-Type: application/json', 'X-Radiance-Timestamp: ' . $time, 'X-Radiance-Nonce: ' . ($nonce ?? bin2hex(random_bytes(6))),
            'X-Radiance-Signature: sha256=' . Receiver::sign($secret, $time, $body)];
        [$status, $headers, $out] = self::request(null, 'POST', 'hooks/' . $id, $body, array_merge($headers, $more));

        return [$status, json_decode($out, true) ?? ['raw' => $out], $headers];
    }

    private static function one(string $sql, array $params = []): mixed
    {
        $st = self::$db->prepare($sql);
        $st->execute($params);

        return $st->fetchColumn();
    }

    private static function delivery(int $id): array
    {
        return self::$db->query('SELECT * FROM rpos_hook_deliveries WHERE delivery_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    }

    /** The comments of the held sales the On hold dialog lists for $who */
    private static function on_hold(array $who): array
    {
        [$status, , $html] = self::request($who[0], 'GET', 'sales/suspended', '', ['HX-Request: true']);
        TestCase::assertSame(200, $status);
        preg_match_all('#suspended_sale_id&quot;:&quot;(\d+)&quot;#', $html, $m);

        return array_map('intval', $m[1]);
    }

    private const ORDER = ['action' => 'order', 'map_items' => 'order.lines', 'map_item' => 'sku', 'map_qty' => 'qty', 'map_reference' => 'order.id', 'map_customer' => 'customer.name', 'map_note' => 'note'];

    public function test_a_signed_call_makes_a_notice_for_everyone_and_the_sender_gets_no_session(): void
    {
        [$id, $secret] = self::make_hook(['name' => 'Alerts', 'action' => 'notice', 'map_title' => 'Order {order.id}', 'map_message' => '{customer.name} ordered {total} pesos']);
        [$status, $answer, $headers] = self::call($id, $secret, json_encode(['order' => ['id' => 'A-1001'], 'customer' => ['name' => 'Ana <b>Cruz</b>'], 'total' => 250]));
        $this->assertSame([202, true, 'done'], [$status, $answer['ok'], $answer['status']]);
        $this->assertArrayNotHasKey('set-cookie', $headers, 'no session or cookie for the sender');
        $this->assertSame('application/json; charset=utf-8', $headers['content-type']);
        $notice = self::$db->query("SELECT * FROM notices WHERE title = 'Order A-1001'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($notice, 'the notice');
        $this->assertSame(['MEMO', self::$manager], [$notice['category'], (int) $notice['author_id']]);
        $this->assertStringContainsString('Ana &lt;b&gt;Cruz&lt;/b&gt; ordered 250 pesos', $notice['message'], 'the payload is text, never markup');
        $this->assertSame([self::$manager, 3], array_map('intval', self::$db->query('SELECT person_id FROM notice_persons WHERE notice_id = ' . (int) $notice['notice_id'] . ' ORDER BY person_id')->fetchAll(PDO::FETCH_COLUMN)), 'every employee');
        $d = self::delivery($answer['id']);
        $this->assertSame(['done', 'notice:' . $notice['notice_id'], 1], [$d['status'], $d['action_ref'], (int) $d['signature_ok']]);
        // the address with a query string, and the other answers over the wire
        [$status] = self::request(null, 'POST', 'hooks/' . $id . '?from=test', '{}', ['Content-Type: application/json']);
        $this->assertSame(401, $status, 'unsigned');
        [$status, , $body] = self::request(null, 'GET', 'hooks/' . $id);
        $this->assertSame([405], [$status]);
        [$status, , $body] = self::request(null, 'POST', 'hooks/' . str_repeat('c', 24), '{}');
        $this->assertSame([404, '{"ok":false,"error":"not_found"}'], [$status, $body]);
        [$status] = self::call($id, $secret, json_encode(['pad' => str_repeat('x', 1048577)]));
        $this->assertSame(413, $status);
    }

    public function test_an_order_is_held_for_the_counter_and_nothing_becomes_a_sale(): void
    {
        [$id, $secret] = self::make_hook(self::ORDER + ['name' => 'Online store']);
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        $completed = (int) self::one('SELECT COUNT(*) FROM sales WHERE sale_status = 0');
        $body = json_encode(['order' => ['id' => 'A-1001', 'lines' => [['sku' => '4800016644115', 'qty' => 2, 'price' => '0.01'], ['sku' => 'IB200', 'qty' => '1.5', 'price' => '99.50']]], 'customer' => ['name' => 'Ana Cruz'], 'note' => 'Deliver after 5']);
        [$status, $answer] = self::call($id, $secret, $body);
        $this->assertSame([202, 'done'], [$status, $answer['status']]);
        $d = self::delivery($answer['id']);
        $this->assertMatchesRegularExpression('/^sale:\d+$/', $d['action_ref']);
        $sale_id = (int) substr($d['action_ref'], 5);
        $sale = self::$db->query("SELECT * FROM sales WHERE sale_id = $sale_id")->fetch(PDO::FETCH_ASSOC);
        // exactly the register's own hold: suspended, a plain POS sale, no number, held for whoever made the hook
        $this->assertSame([1, 0, self::$manager, null, null, null, null], [(int) $sale['sale_status'], (int) $sale['sale_type'], (int) $sale['employee_id'], $sale['invoice_number'], $sale['quote_number'], $sale['work_order_number'], $sale['customer_id']]);
        $this->assertSame('Webhook: Online store · #A-1001 · Ana Cruz · Deliver after 5', $sale['comment']);
        $this->assertSame($sales + 1, (int) self::one('SELECT COUNT(*) FROM sales'));
        $this->assertSame($completed, (int) self::one('SELECT COUNT(*) FROM sales WHERE sale_status = 0'), 'no completed sale was made');
        $lines = self::$db->query("SELECT item_id, quantity_purchased, item_unit_price FROM sales_items WHERE sale_id = $sale_id ORDER BY line")->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([[1, 2000, (int) self::one('SELECT unit_price FROM items WHERE item_id = 1')], [2, 1500, (int) self::one('SELECT unit_price FROM items WHERE item_id = 2')]], array_map(static fn (array $l): array => array_map('intval', $l), $lines), 'quantities in thousandths; always the shop\'s own price: the price in the payload is ignored');
        $this->assertSame(0, (int) self::one("SELECT COUNT(*) FROM sales_payments WHERE sale_id = $sale_id"), 'no payment');
        $this->assertSame(0, (int) self::one("SELECT COUNT(*) FROM sales_taxes WHERE sale_id = $sale_id"), 'no taxes');
        $this->assertSame([40000, 40000], array_map('intval', self::$db->query('SELECT quantity FROM item_quantities ORDER BY item_id')->fetchAll(PDO::FETCH_COLUMN)), 'no stock moved');
        $this->assertSame(0, (int) self::one("SELECT COUNT(*) FROM inventory WHERE trans_comment LIKE 'POS $sale_id'"));
        $this->assertSame(1, (int) self::one("SELECT COUNT(*) FROM rpos_activity WHERE action = 'sale.suspended' AND what_id = '$sale_id'"), 'the register\'s own log line');
        // the owner finds it On hold in Register and resumes it; a cashier it is not held for does not see it (a hold is its cashier's own, #218)
        $this->assertContains($sale_id, self::on_hold(self::$owner));
        $this->assertNotContains($sale_id, self::on_hold(self::$cashier));
        // held for a named cashier, it is hers
        [$id2, $secret2] = self::make_hook(self::ORDER + ['name' => 'For Carla', 'map_assign_to' => '3']);
        [, $answer2] = self::call($id2, $secret2, $body);
        $mine = (int) substr(self::delivery($answer2['id'])['action_ref'], 5);
        $this->assertSame(3, (int) self::one("SELECT employee_id FROM sales WHERE sale_id = $mine"));
        $this->assertContains($mine, self::on_hold(self::$cashier));
        $this->assertNotContains($sale_id, self::on_hold(self::$cashier), 'and only hers');
        // the cashier resumes it at the register: its lines are the order's
        [$status, , $register] = self::request(self::$cashier[0], 'POST', 'sales/unsuspend', http_build_query(['suspended_sale_id' => $mine]), ['X-CSRF-Token: ' . self::$cashier[1], 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Paracetamol 500mg', $register);
        $this->assertStringContainsString('Ibuprofen 200mg', $register);
    }

    public function test_a_mapping_that_cannot_be_used_is_failed_with_its_reason_and_replay_runs_it_again(): void
    {
        [$id, $secret] = self::make_hook(self::ORDER + ['name' => 'Strict']);
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        $body = json_encode(['order' => ['id' => 'B-7', 'lines' => [['sku' => '4800016644115', 'qty' => 1], ['sku' => 'NEW-ITEM', 'qty' => 3]]]]);
        [$status, $answer] = self::call($id, $secret, $body);
        $this->assertSame([202, 'failed'], [$status, $answer['status']], 'stored and answered; its action did not happen');
        $d = self::delivery($answer['id']);
        $this->assertSame('failed', $d['status']);
        $this->assertSame("rpos_hooks_why_line_item_unknown\x1f2\x1fNEW-ITEM", $d['result'], 'line 2 has no item in this shop: the whole order is refused, never half of it');
        $this->assertSame($sales, (int) self::one('SELECT COUNT(*) FROM sales'), 'nothing was held');
        // other ways to fail, each with its own words
        $cases = [
            ['{"order":{"id":"x"}}', 'rpos_hooks_why_no_lines'],
            ['{"order":{"lines":[{"qty":1}]}}', 'rpos_hooks_why_line_no_item'],
            ['{"order":{"lines":[{"sku":"IB200","qty":"many"}]}}', 'rpos_hooks_why_line_bad_quantity'],
            ['{"order":{"lines":["IB200"]}}', 'rpos_hooks_why_line_not_object'],
            ['[1,2]', 'rpos_hooks_why_no_lines'],
            ['not json at all', 'rpos_hooks_why_not_data'],
        ];
        foreach ($cases as [$payload, $key]) {
            [, $answer] = self::call($id, $secret, $payload);
            $this->assertSame('failed', $answer['status'], $payload);
            $this->assertStringStartsWith($key, self::delivery($answer['id'])['result'], $payload);
        }
        $this->assertSame($sales, (int) self::one('SELECT COUNT(*) FROM sales'));
        // the failed delivery's detail says why, in the page's language; the cashier may not replay it, the owner may
        [$status, , $html] = self::panel(self::$owner, 'GET', 'webhooks/delivery/' . $d['delivery_id']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Line 2: this shop has no item NEW-ITEM.', $html);
        $this->assertStringContainsString('data-rpos-wh-replay', $html);
        [$status] = self::panel(self::$cashier, 'POST', 'webhooks/replay/' . $d['delivery_id']);
        $this->assertSame(403, $status, 'a cashier cannot replay');
        $this->assertSame('failed', self::delivery((int) $d['delivery_id'])['status']);
        // the shop gets the item; Replay holds the sale
        self::$db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number) VALUES (9, 'New item', 'Medicine', '', 100, 300, 0, 0, 0, 0, 0, 'NEW-ITEM')");
        self::$db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (9, 1, 5000)');
        [$status, , $html] = self::panel(self::$owner, 'POST', 'webhooks/replay/' . $d['delivery_id']);
        $this->assertSame(200, $status);
        $after = self::delivery((int) $d['delivery_id']);
        $this->assertSame(['done', self::manager_id(), 1], [$after['status'], (int) $after['replayed_by'], $after['replayed_at'] !== null ? 1 : 0]);
        $this->assertMatchesRegularExpression('/^sale:\d+$/', $after['action_ref']);
        $this->assertSame($sales + 1, (int) self::one('SELECT COUNT(*) FROM sales'));
        $this->assertSame(2, (int) self::one('SELECT COUNT(*) FROM sales_items WHERE sale_id = ' . (int) substr($after['action_ref'], 5)));
        $this->assertSame(1, (int) self::one("SELECT COUNT(*) FROM rpos_activity WHERE action = 'hook.replayed' AND what_id = '" . $d['delivery_id'] . "'"));
        // a call refused for its signature has no body to run again
        self::call($id, 'wrong', '{}');
        $bad = (int) self::one('SELECT delivery_id FROM rpos_hook_deliveries WHERE signature_ok = 0 ORDER BY delivery_id DESC LIMIT 1');
        $this->assertSame('', self::delivery($bad)['body']);
        [$status, $headers] = self::panel(self::$owner, 'POST', 'webhooks/replay/' . $bad);
        $this->assertSame('none', $headers['hx-reswap'] ?? '', 'nothing to run');
        $this->assertSame('ignored', self::delivery($bad)['status']);
    }

    private static function manager_id(): int
    {
        return self::$manager;
    }

    public function test_a_payment_reference_is_noted_on_the_sale_and_the_sale_is_never_touched(): void
    {
        [$id, $secret] = self::make_hook(['name' => 'GCash', 'action' => 'payment_ref', 'map_sale' => 'order.pos', 'map_reference' => 'pay.id', 'map_amount' => 'pay.amount', 'map_provider' => 'pay.method', 'map_note' => 'pay.note']);
        $before = self::$db->query('SELECT * FROM sales WHERE sale_id = 50')->fetch(PDO::FETCH_ASSOC);
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['pos' => 'POS 50'], 'pay' => ['id' => 'GC-777', 'amount' => '250.00', 'method' => 'GCash', 'note' => 'paid at 10:02']]));
        $this->assertSame('done', $answer['status']);
        $this->assertSame('sale:50', self::delivery($answer['id'])['action_ref']);
        $note = self::$db->query("SELECT * FROM rpos_activity WHERE action = 'sale.payment_ref' ORDER BY activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['sales', '50', 0], [$note['what_table'], $note['what_id'], (int) $note['person_id']]);
        $this->assertStringContainsString('GC-777', $note['summary']);
        $this->assertStringContainsString('GCash', $note['summary']);
        $this->assertSame('GC-777', json_decode($note['after_json'], true)['reference']);
        $this->assertSame($before, self::$db->query('SELECT * FROM sales WHERE sale_id = 50')->fetch(PDO::FETCH_ASSOC), 'the sale is as it was');
        $this->assertSame(0, (int) self::one('SELECT COUNT(*) FROM sales_payments WHERE sale_id = 50'), 'no payment was added');
        // found by its invoice number too; a sale that is not there fails with its words
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['pos' => 'INV-50'], 'pay' => ['id' => 'GC-778']]));
        $this->assertSame('sale:50', self::delivery($answer['id'])['action_ref']);
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['pos' => 'POS 9999'], 'pay' => ['id' => 'GC-779']]));
        $this->assertSame(['failed', "rpos_hooks_why_sale_unknown\x1fPOS 9999"], [self::delivery($answer['id'])['status'], self::delivery($answer['id'])['result']]);
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['pos' => '50']]));
        $this->assertSame("rpos_hooks_why_no_field\x1freference\x1fpay.id", self::delivery($answer['id'])['result']);
    }

    public function test_a_captured_call_cannot_be_resent_with_a_fresh_nonce_and_one_order_is_held_once(): void
    {
        [$id, $secret] = self::make_hook(self::ORDER + ['name' => 'Replay-proof']);
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        $body = json_encode(['order' => ['id' => 'R-1', 'lines' => [['sku' => 'IB200', 'qty' => 1]]]]);
        $time = time();
        $headers = static fn (string $nonce): array => ['Content-Type: application/json', 'X-Radiance-Timestamp: ' . $time, 'X-Radiance-Nonce: ' . $nonce,
            'X-Radiance-Signature: sha256=' . Receiver::sign($secret, $time, $body)];
        $this->assertSame(202, self::request(null, 'POST', 'hooks/' . $id, $body, $headers('first'))[0]);
        // the attacker holds the request and changes the one header the signature does not cover
        foreach (['second', 'third', ''] as $nonce) {
            [$status, , $out] = self::request(null, 'POST', 'hooks/' . $id, $body, $headers($nonce));
            $this->assertSame([409, 'replay'], [$status, json_decode($out, true)['error']], 'nonce "' . $nonce . '"');
        }
        $this->assertSame($sales + 1, (int) self::one('SELECT COUNT(*) FROM sales'), 'one hold');
        // the same order number in a call that is signed afresh (another body) gives the first hold back
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['id' => 'R-1', 'lines' => [['sku' => 'IB200', 'qty' => 5]]], 'note' => 'sent again by the shop']));
        $this->assertSame('done', $answer['status']);
        $first = (string) self::one("SELECT action_ref FROM rpos_hook_deliveries WHERE hook_id = ? AND reference = 'R-1' ORDER BY delivery_id LIMIT 1", [$id]);
        $this->assertMatchesRegularExpression('/^sale:\d+$/', $first);
        $this->assertSame($first, self::delivery($answer['id'])['action_ref'], 'the first hold again');
        $this->assertStringStartsWith('rpos_hooks_held_again', self::delivery($answer['id'])['result']);
        $this->assertSame($sales + 1, (int) self::one('SELECT COUNT(*) FROM sales'), 'still one hold for order R-1');
        // another order number is another order; the owner's Replay of the second delivery makes no second hold either
        self::call($id, $secret, json_encode(['order' => ['id' => 'R-2', 'lines' => [['sku' => 'IB200', 'qty' => 1]]]]));
        $this->assertSame($sales + 2, (int) self::one('SELECT COUNT(*) FROM sales'));
        self::panel(self::$owner, 'POST', 'webhooks/replay/' . $answer['id']);
        $this->assertSame($sales + 2, (int) self::one('SELECT COUNT(*) FROM sales'), 'Replay does not hold order R-1 twice');
    }

    public function test_a_secret_token_hook_resent_makes_no_second_hold(): void
    {
        [$id, $secret] = self::make_hook(self::ORDER + ['name' => 'Token order hook', 'auth_mode' => 'bearer']);
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        $body = json_encode(['order' => ['lines' => [['sku' => 'IB200', 'qty' => 1]]]]);
        $send = static fn (string $nonce): array => self::request(null, 'POST', 'hooks/' . $id, $body, ['Content-Type: application/json', 'Authorization: Bearer ' . $secret, 'X-Radiance-Nonce: ' . $nonce]);
        $this->assertSame(202, $send('one')[0]);
        $this->assertSame(409, $send('two')[0], 'the same body with a fresh nonce');
        $this->assertSame(409, $send('one')[0]);
        $this->assertSame($sales + 1, (int) self::one('SELECT COUNT(*) FROM sales'), 'no second hold');
    }

    public function test_the_address_limit_answers_429_before_the_hook_is_even_looked_up(): void
    {
        self::request(null, 'POST', 'hooks/' . str_repeat('e', 24), '{}'); // a call to be counted
        self::write_env("HOOKS_IP_LIMIT=1\n");
        try {
            [$status, $headers, $body] = self::request(null, 'POST', 'hooks/' . str_repeat('e', 24), '{}');
            $this->assertSame(429, $status, 'this address has made far more than one call this minute');
            $this->assertSame('{"ok":false,"error":"limited"}', $body);
            $this->assertArrayHasKey('retry-after', $headers);
            $this->assertArrayNotHasKey('set-cookie', $headers);
            [$status] = self::request(null, 'POST', 'hooks/zzz', 'not even a hook id');
            $this->assertSame(429, $status, 'wrong signatures and unknown addresses count too');
        } finally {
            self::write_env('');
        }
        $this->assertSame(404, self::request(null, 'POST', 'hooks/' . str_repeat('e', 24), '{}')[0], 'the usual limit again');
    }

    public function test_only_the_owner_and_admins_manage_webhooks(): void
    {
        $count = (int) self::one('SELECT COUNT(*) FROM rpos_hooks');
        [$status, , $html] = self::request(self::$cashier[0], 'GET', 'webhooks');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Webhooks are for the shop', $html);
        $this->assertStringNotContainsString('data-rpos-wh-new', $html);
        [$status] = self::panel(self::$cashier, 'POST', 'webhooks/create', ['name' => 'Sneaky', 'auth_mode' => 'hmac', 'action' => 'notice', 'map_title' => 'a', 'map_message' => 'b']);
        $this->assertSame(403, $status);
        $this->assertSame($count, (int) self::one('SELECT COUNT(*) FROM rpos_hooks'), 'nothing was made');
        $any = (string) self::one('SELECT hook_id FROM rpos_hooks LIMIT 1');
        foreach (['toggle', 'rotate', 'remove'] as $what) {
            [$status] = self::panel(self::$cashier, 'POST', 'webhooks/' . $what . '/' . $any);
            $this->assertSame(403, $status, $what);
        }
        foreach (['webhooks/deliveries/' . $any, 'webhooks/edit/' . $any, 'webhooks/add'] as $path) {
            [$status] = self::panel(self::$cashier, 'GET', $path);
            $this->assertSame(403, $status, $path);
        }
        $this->assertSame(1, (int) self::one('SELECT enabled FROM rpos_hooks WHERE hook_id = ?', [$any]));
        // the owner: the page, a tile in Office, a change is a POST only
        [$status, , $html] = self::request(self::$owner[0], 'GET', 'webhooks');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-webhooks', $html);
        $this->assertStringContainsString('Office', $html);
        [, , $office] = self::request(self::$owner[0], 'GET', 'office');
        $this->assertMatchesRegularExpression('#href="http://127\.0\.0\.1:\d+/' . preg_quote(self::$slug, '#') . '/webhooks"#', $office, 'the Office tile');
        [$status] = self::request(self::$owner[0], 'GET', 'webhooks/toggle/' . $any, '', ['X-CSRF-Token: ' . self::$owner[1]]);
        $this->assertSame(405, $status, 'a change by GET is refused');
        // no CSRF token: refused before the module runs
        [$status] = self::request(self::$owner[0], 'POST', 'webhooks/toggle/' . $any);
        $this->assertSame(403, $status);
        $this->assertSame(1, (int) self::one('SELECT enabled FROM rpos_hooks WHERE hook_id = ?', [$any]));
    }

    public function test_the_form_asks_for_what_is_missing_and_the_hook_is_not_made(): void
    {
        $count = (int) self::one('SELECT COUNT(*) FROM rpos_hooks');
        [$status, , $html] = self::panel(self::$owner, 'POST', 'webhooks/create', ['name' => '', 'auth_mode' => 'hmac', 'action' => 'order', 'map_items' => 'order lines']);
        $this->assertSame(200, $status);
        $this->assertSame($count, (int) self::one('SELECT COUNT(*) FROM rpos_hooks'));
        $this->assertStringContainsString('Give the webhook a name.', $html);
        $this->assertStringContainsString('Write it like order.id', $html);
        $this->assertStringContainsString('This one is needed.', $html);
        $this->assertStringContainsString('data-step="1"', $html, 'the first step with a mistake opens first');
        $this->assertStringNotContainsString('data-rpos-wh-secret', $html);
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/create', ['name' => 'Fine', 'auth_mode' => 'hmac', 'action' => 'order', 'map_items' => 'order lines', 'map_item' => 'sku']);
        $this->assertStringContainsString('data-step="3"', $html, 'only the mapping is wrong: step 3');
        // the mapping's person must be one of the shop's employees
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/create', ['name' => 'Fine', 'auth_mode' => 'hmac', 'action' => 'order', 'map_items' => 'a', 'map_item' => 'b', 'map_assign_to' => '999']);
        $this->assertStringContainsString('Pick one of the shop', $html);
        $this->assertSame($count, (int) self::one('SELECT COUNT(*) FROM rpos_hooks'));
    }

    public function test_a_delivery_is_shown_with_its_secrets_masked_and_the_lists_paginate(): void
    {
        [$id, $secret] = self::make_hook(['name' => 'Masked', 'action' => 'notice', 'map_title' => 'order.id', 'map_message' => 'order.id']);
        [, $answer] = self::call($id, $secret, json_encode(['order' => ['id' => 'M-1'], 'password' => 'hunter2', 'card' => ['number' => '4111111111111111'], 'api_key' => 'sk-live-999']), ['User-Agent: Shop/9']);
        [$status, , $html] = self::request(self::$owner[0], 'GET', 'webhooks/delivery/' . $answer['id']);
        $this->assertSame(200, $status, 'an address opened as a whole page');
        $this->assertStringContainsString('<html', $html);
        $this->assertStringContainsString('M-1', $html);
        foreach (['hunter2', '4111111111111111', 'sk-live-999', $secret] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, $hidden);
        }
        $this->assertStringContainsString('••••••', $html);
        $this->assertStringContainsString('Shop/9', $html, 'the headers kept');
        $this->assertStringContainsString('x-radiance-signature', $html);
        // the hooks' list never has an address or secret
        [, , $list] = self::panel(self::$owner, 'GET', 'webhooks');
        $this->assertStringNotContainsString($secret, $list);
        $this->assertStringNotContainsString('/hooks/' . $id, $list);
        $this->assertStringContainsString('Address ends in ' . substr($id, -6), $list);
        // the deliveries paginate and filter
        for ($i = 0; $i < 12; $i++) {
            self::call($id, $secret, json_encode(['order' => ['id' => 'P-' . $i]]));
        }
        [, , $page1] = self::panel(self::$owner, 'GET', 'webhooks/deliveries/' . $id . '?limit=10');
        $this->assertSame(10, substr_count($page1, 'data-rpos-delivery='), 'a page at a time');
        $this->assertStringContainsString('page-link', $page1);
        [, , $page2] = self::panel(self::$owner, 'GET', 'webhooks/deliveries/' . $id . '?limit=10&offset=10');
        $this->assertSame(3, substr_count($page2, 'data-rpos-delivery='));
        [, , $none] = self::panel(self::$owner, 'GET', 'webhooks/deliveries/' . $id . '?status=failed');
        $this->assertStringContainsString('data-rpos-wh-noresults', $none, 'no results, not an empty table');
        [, , $empty] = self::panel(self::$owner, 'GET', 'webhooks/deliveries/' . self::make_hook(['name' => 'Quiet', 'action' => 'notice', 'map_title' => 'a', 'map_message' => 'b'])[0]);
        $this->assertStringContainsString('data-rpos-wh-none', $empty, 'nothing received yet');
    }

    public function test_the_mapping_test_writes_nothing(): void
    {
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        $notices = (int) self::one('SELECT COUNT(*) FROM notices');
        $fields = ['name' => 'Try', 'auth_mode' => 'hmac'] + self::ORDER;
        [$status, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', $fields + ['sample' => '{"order":{"id":"T-1","lines":[{"sku":"IB200","qty":2}]},"customer":{"name":"Tess"}}']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-wh-test-state="ok"', $html);
        $this->assertStringContainsString('It would hold a sale of 1 lines: Ibuprofen 200mg × 2', $html);
        $this->assertStringContainsString('Tess', $html);
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', $fields + ['sample' => '{"order":{"lines":[{"sku":"NOPE","qty":1}]}}']);
        $this->assertStringContainsString('data-rpos-wh-test-state="failed"', $html);
        $this->assertStringContainsString('this shop has no item NOPE', $html);
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', $fields + ['sample' => 'nope']);
        $this->assertStringContainsString('data-rpos-wh-test-state="not_data"', $html);
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', $fields + ['sample' => '']);
        $this->assertStringContainsString('data-rpos-wh-test-state="nothing"', $html, 'no sample and no last call');
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', ['name' => 'Try', 'action' => 'order', 'auth_mode' => 'hmac', 'sample' => '{"a":1}']);
        $this->assertStringContainsString('data-rpos-wh-test-state="incomplete"', $html, 'the mapping is not filled in yet');
        // a notice's dry run
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/test', ['name' => 'Try', 'auth_mode' => 'hmac', 'action' => 'notice', 'map_title' => 'Hi {who}', 'map_message' => 'msg', 'sample' => '{"who":"Ana","msg":"Hello"}']);
        $this->assertStringContainsString('It would post the notice: Hi Ana.', $html);
        $this->assertSame([$sales, $notices], [(int) self::one('SELECT COUNT(*) FROM sales'), (int) self::one('SELECT COUNT(*) FROM notices')], 'nothing was written');
    }

    public function test_the_secret_is_sealed_a_new_one_replaces_it_and_an_off_hook_is_not_there(): void
    {
        [$id, $secret] = self::make_hook(['name' => 'Rotating', 'action' => 'notice', 'map_title' => 'a', 'map_message' => 'b']);
        $stored = (string) self::one('SELECT secret FROM rpos_hooks WHERE hook_id = ?', [$id]);
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertGreaterThan(128, strlen($stored), 'sealed with the shop\'s key');
        $this->assertSame(202, self::call($id, $secret, '{"a":"x","b":"y"}')[0]);
        [$status, , $html] = self::panel(self::$owner, 'POST', 'webhooks/rotate/' . $id);
        $this->assertSame(200, $status);
        preg_match('#<code id="rpos-wh-secret"[^>]*>(rpwh_[a-f0-9]{48})</code>#', $html, $m);
        $this->assertNotSame($secret, $m[1]);
        $this->assertSame(401, self::call($id, $secret, '{"a":"x","b":"y"}')[0], 'the old secret stops at once');
        $this->assertSame(202, self::call($id, $m[1], '{"a":"x","b":"y"}')[0]);
        $this->assertSame(1, (int) self::one("SELECT COUNT(*) FROM rpos_activity WHERE action = 'hook.secret_rotated' AND what_id = ?", [$id]));
        // off: the same answer as a hook that is not there; on again: it works
        [$status] = self::panel(self::$owner, 'POST', 'webhooks/toggle/' . $id);
        $this->assertSame(200, $status);
        $off = self::call($id, $m[1], '{"a":"x","b":"y"}');
        $unknown = self::call(str_repeat('d', 24), $m[1], '{"a":"x","b":"y"}');
        $this->assertSame([404, ['ok' => false, 'error' => 'not_found']], [$off[0], $off[1]]);
        $this->assertSame([$unknown[0], $unknown[1]], [$off[0], $off[1]]);
        self::panel(self::$owner, 'POST', 'webhooks/toggle/' . $id);
        $again = self::call($id, $m[1], '{"a":"x","b":"y"}');
        $this->assertSame(202, $again[0], json_encode($again));
        // a change of the auth mode makes a new secret, shown once; the token then works as a bearer
        [, , $html] = self::panel(self::$owner, 'POST', 'webhooks/save/' . $id, ['name' => 'Rotating', 'auth_mode' => 'bearer', 'action' => 'notice', 'map_title' => 'a', 'map_message' => 'b']);
        preg_match('#<code id="rpos-wh-secret"[^>]*>(rpwh_[a-f0-9]{48})</code>#', $html, $token);
        $this->assertNotEmpty($token[1] ?? '', 'the new token');
        [$status] = self::request(null, 'POST', 'hooks/' . $id, '{"a":"x","b":"y"}', ['Content-Type: application/json', 'Authorization: Bearer ' . $token[1], 'X-Radiance-Nonce: bearer-1']);
        $this->assertSame(202, $status);
        // Delete takes the hook and its calls
        [$status] = self::panel(self::$owner, 'POST', 'webhooks/remove/' . $id);
        $this->assertSame(200, $status);
        $this->assertSame([0, 0], [(int) self::one('SELECT COUNT(*) FROM rpos_hooks WHERE hook_id = ?', [$id]), (int) self::one('SELECT COUNT(*) FROM rpos_hook_deliveries WHERE hook_id = ?', [$id])]);
        $this->assertSame(404, self::call($id, $token[1], '{}')[0]);
    }

    public function test_the_staging_copy_keeps_the_call_and_does_nothing(): void
    {
        [$id, $secret] = self::make_hook(self::ORDER + ['name' => 'Staged']);
        $sales = (int) self::one('SELECT COUNT(*) FROM sales');
        self::write_env("RPOS_STAGING=1\n");
        try {
            [$status, $answer] = self::call($id, $secret, json_encode(['order' => ['id' => 'S-1', 'lines' => [['sku' => 'IB200', 'qty' => 1]]]]));
        } finally {
            self::write_env('');
        }
        $this->assertSame([202, 'ignored'], [$status, $answer['status']]);
        $d = self::delivery($answer['id']);
        $this->assertSame(['ignored', ''], [$d['status'], $d['action_ref']]);
        $this->assertStringContainsString('S-1', $d['body'], 'kept');
        $this->assertSame($sales, (int) self::one('SELECT COUNT(*) FROM sales'), 'no action');
    }
}

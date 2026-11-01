<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance POS V3 for Android through the web server (#172, modules/phones, modules/api): the owner shows a one-time
 * QR for a person; a phone (a key made here) links with it; every later request is signed, and the person's own
 * grants decide: me, a scan sent to their register (a live "scan" event for them only), price check, a count through
 * Update stock's own change. No session or cookie for the phone; the browser's CSRF rule untouched for everyone else.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class PhonesApiHttpTest extends TestCase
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
        self::$slug = 'rpos-phones-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Phones Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a cashier: sells (with the branch's stock) and nothing else
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number) VALUES (1, 'Paracetamol 500mg', 'Medicine', '', 150, 250, 0, 0, 0, 0, 0, '4800016644115')");
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 40000)');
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
        foreach (glob(sys_get_temp_dir() . '/rpos-phones-jar-*') ?: [] as $jar) {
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
    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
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
        $jar = sys_get_temp_dir() . '/rpos-phones-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** A signed request from the phone, as the app makes it */
    private static function phone(\OpenSSLAsymmetricKey $key, int $phone_id, string $method, string $path, array $json = [], ?int $time = null): array
    {
        $body = $method === 'GET' ? '' : json_encode($json);
        $uri = '/' . self::$slug . '/' . $path;
        $time ??= time();
        openssl_sign(strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body), $sig, $key, OPENSSL_ALGO_SHA256);
        [$status, $headers, $out] = self::request(null, $method, $path, $body, ['Content-Type: application/json', 'X-Rpos-Phone: ' . $phone_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)]);

        return [$status, json_decode($out, true) ?? ['raw' => $out], $headers];
    }

    /** The owner shows Carla's QR; the phone links with it: [key, phone_id, link response] */
    private function link_carla(): array
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $panel] = self::request($jar, 'POST', 'phones/link/3', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#data-rpos-qr="http://127\.0\.0\.1:\d+/' . preg_quote(self::$slug, '#') . '/api/v1/link\?code=[A-Za-z0-9_-]{24}"#', $panel);
        preg_match('#link\?code=([A-Za-z0-9_-]{24})#', $panel, $m);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $headers, $out] = self::request(null, 'POST', 'api/v1/link', json_encode(['code' => $m[1], 'public_key' => $public, 'model' => 'Pixel 9', 'android' => '16', 'app_version' => '0.1.0']), ['Content-Type: application/json']);
        $this->assertSame(200, $status, $out);
        $this->assertArrayNotHasKey('set-cookie', $headers, 'no session for the phone');
        $r = json_decode($out, true);

        return [$key, (int) $r['phone_id'], $r, $m[1], $jar];
    }

    public function test_the_owner_links_a_phone_and_the_phone_is_signed_from_then_on(): void
    {
        [$key, $phone_id, $r, $code, $jar] = $this->link_carla();
        $this->assertTrue($r['ok']);
        $this->assertSame(3, $r['person']['id']);
        $this->assertSame('Carla Cruz', $r['person']['name']);
        $this->assertSame('Phones Test', $r['shop']['name']);
        $this->assertSame('', $r['attested'], 'no attestation: scan only');
        // the code works once
        [$status, , $again] = self::request(null, 'POST', 'api/v1/link', json_encode(['code' => $code, 'public_key' => 'x']), ['Content-Type: application/json']);
        $this->assertSame(409, $status);
        $this->assertSame('code_used', json_decode($again, true)['error']);
        // a camera that opened the QR without the app
        [$status, , $page] = self::request(null, 'GET', 'api/v1/link?code=' . $code);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Radiance POS app', $page);

        [$status, $me] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status, json_encode($me));
        $this->assertSame(['scan_register' => true, 'scan_receiving' => false, 'price_check' => true, 'count' => false], $me['can']);
        $this->assertSame([['location_id' => 1, 'name' => 'stock']], $me['branches']);
        $this->assertSame([], $me['count_branches'], 'no Items grant: nothing to count');

        // unsigned, out of time, or another key: refused
        [$status, $no] = self::phone(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $phone_id, 'GET', 'api/v1/me');
        $this->assertSame([401, 'signature'], [$status, $no['error']]);
        [$status, $no] = self::phone($key, $phone_id, 'GET', 'api/v1/me', [], time() - 600);
        $this->assertSame([401, 'clock'], [$status, $no['error']]);
        $this->assertStringContainsString('clock', $no['message']);
        [$status] = self::request(null, 'GET', 'api/v1/me');
        $this->assertSame(401, $status);

        // Today, as Home has it for a cashier: her own sales, the unread counts
        [$status, $today] = self::phone($key, $phone_id, 'GET', 'api/v1/today');
        $this->assertSame(200, $status, json_encode($today));
        $this->assertContains('today', $today['panels']);
        $this->assertNotContains('shop_today', $today['panels'], 'a cashier sees her own sales only');
        $this->assertSame(0, $today['mine']['sales']);
        $this->assertArrayNotHasKey('shop', $today);
        $this->assertSame(['notice', 'chat'], array_keys($today['unread']));

        // the Phones page shows it
        [, , $page] = self::request($jar, 'GET', 'phones');
        $this->assertStringContainsString('data-rpos-phones-attested=""', $page);
        $this->assertStringContainsString('Pixel 9', $page);
    }

    public function test_a_scan_goes_to_the_persons_register_and_price_check_reads_the_item(): void
    {
        [$key, $phone_id] = $this->link_carla();
        $before = (int) self::$db->query("SELECT COALESCE(MAX(event_id), 0) FROM rpos_events")->fetchColumn();
        [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/scan', ['code' => '4800016644115', 'to' => 'register']);
        $this->assertSame(200, $status, json_encode($r));
        $rows = self::$db->query("SELECT person_id, type, payload FROM rpos_events WHERE event_id > $before")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'for Carla only');
        $this->assertSame(['3', 'scan'], [(string) $rows[0]['person_id'], $rows[0]['type']]);
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertSame(['4800016644115', 'register'], [$payload['code'], $payload['to']]);
        $this->assertEqualsWithDelta(time(), $payload['at'], 5);
        // not to receiving: no grant
        [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/scan', ['code' => '4800016644115', 'to' => 'receiving']);
        $this->assertSame([403, 'grant'], [$status, $r['error']]);

        [$status, $r] = self::phone($key, $phone_id, 'GET', 'api/v1/item?code=4800016644115');
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('Paracetamol 500mg', $r['item']['name']);
        $this->assertEquals(2.5, $r['item']['price']);
        $this->assertSame([['location_id' => 1, 'name' => 'stock', 'quantity' => 40, 'text' => '40']], $r['item']['stock']);
        [$status, $r] = self::phone($key, $phone_id, 'GET', 'api/v1/item?code=000');
        $this->assertSame([404, 'no_item'], [$status, $r['error']]);
        // a count: not without the Items grant
        [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/count', ['location_id' => 1, 'lines' => [['item_id' => 1, 'counted' => 38]]]);
        $this->assertSame([403, 'grant'], [$status, $r['error']]);
    }

    public function test_a_count_is_update_stocks_own_change_and_unlinking_ends_the_phone(): void
    {
        foreach (['items', 'items_stock'] as $permission) {
            self::$db->prepare("INSERT OR IGNORE INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        [$key, $phone_id, , , $jar] = $this->link_carla();
        [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/count', ['location_id' => 1, 'lines' => [['item_id' => 1, 'counted' => 37], ['item_id' => 99, 'counted' => 1]], 'note' => 'shelf A']);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['item_id' => 1, 'ok' => true, 'before' => 40, 'after' => 37, 'change' => -3], $r['lines'][0]);
        $this->assertSame(['item_id' => 99, 'ok' => false, 'error' => 'line'], $r['lines'][1]);
        $this->assertSame(37000, (int) self::$db->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn());
        $row = self::$db->query('SELECT trans_user, trans_comment, trans_inventory FROM inventory ORDER BY trans_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['3', 'Count: Counted on the phone (Pixel 9) · shelf A', '-3000'], [(string) $row['trans_user'], $row['trans_comment'], (string) $row['trans_inventory']]);
        // another branch: refused
        [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/count', ['location_id' => 9, 'lines' => [['item_id' => 1, 'counted' => 1]]]);
        $this->assertSame([403, 'location'], [$status, $r['error']]);

        // the owner unlinks it: refused from then on
        [, $csrf] = self::sign_in('manager', 'manager-password');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'phones/unlink/' . $phone_id, '', ['X-CSRF-Token: ' . $m[1], 'HX-Request: true']);
        $this->assertSame(200, $status);
        [$status, $r] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame([401, 'unlinked'], [$status, $r['error']]);
        $this->assertSame(['phone.link_shown', 'phone.linked', 'phone.unlinked'], array_values(array_unique(self::$db->query("SELECT action FROM rpos_activity WHERE action LIKE 'phone.%' ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function test_the_app_turns_alerts_on_the_owner_sends_a_test_and_the_admins_file_is_written(): void
    {
        // #175: the token (api/v1/push), the test alert, run/push/out/<slug>/ and run/push/tokens/<slug>.json
        $run = dirname(__DIR__) . '/dev/run';
        $made = !is_dir($run) && mkdir($run, 0700, true);
        $out = $run . '/push/out/' . self::$slug;
        $files = static function () use ($out): array {
            for ($i = 0; $i < 20 && glob($out . '/*.json') === []; $i++) {
                usleep(50000);
            }

            return glob($out . '/*.json') ?: [];
        };
        try {
            [$key, $phone_id, , , $jar] = $this->link_carla();
            [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/push', ['token' => 'not a token']);
            $this->assertSame([400, 'push_token'], [$status, $r['error']]);
            $token = 'fcm-carla:' . str_repeat('B', 140);
            [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/push', ['token' => $token, 'test' => true]);
            $this->assertSame(200, $status, json_encode($r));
            $this->assertSame([true, true], [$r['alerts'], $r['test']]);
            $written = $files();
            $this->assertCount(1, $written);
            $this->assertMatchesRegularExpression('/^\d{8}T\d{6}-[0-9a-f]{8}\.json$/D', basename($written[0]));
            $message = json_decode((string) file_get_contents($written[0]), true)['messages'][0];
            $this->assertSame([$token, 'test', 'Alerts are on', 'http://127.0.0.1:' . self::$port . '/' . self::$slug . '/'], [$message['token'], $message['kind'], $message['title'], $message['url']]);
            $listed = json_decode((string) file_get_contents($run . '/push/tokens/' . self::$slug . '.json'), true);
            $this->assertSame([['token' => $token, 'lang' => 'en-US']], $listed['phones']);
            // the owner's Phones page: alerts on, and a test from there
            [, , $page] = self::request($jar, 'GET', 'phones');
            $this->assertStringContainsString('gets alerts', $page);
            $this->assertStringContainsString('phones/test/' . $phone_id, $page);
            preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
            [$status, , $html] = self::request($jar, 'POST', 'phones/test/' . $phone_id, '', ['X-CSRF-Token: ' . $m[1], 'HX-Request: true']);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('Test alert sent', $html);
            for ($i = 0; $i < 20 && count(glob($out . '/*.json') ?: []) < 2; $i++) {
                usleep(50000);
            }
            $this->assertCount(2, glob($out . '/*.json'));
            // the app turns them off: off the list too
            [$status, $r] = self::phone($key, $phone_id, 'POST', 'api/v1/push', ['token' => '']);
            $this->assertSame([200, false], [$status, $r['alerts']]);
            for ($i = 0; $i < 20 && (json_decode((string) file_get_contents($run . '/push/tokens/' . self::$slug . '.json'), true)['phones'] ?? null) !== []; $i++) {
                usleep(50000);
            }
            $this->assertSame([], json_decode((string) file_get_contents($run . '/push/tokens/' . self::$slug . '.json'), true)['phones']);
        } finally {
            foreach (array_merge(glob($out . '/*') ?: [], [$run . '/push/tokens/' . self::$slug . '.json']) as $f) {
                @unlink($f);
            }
            @rmdir($out);
            if ($made) {
                foreach ([$run . '/push/out', $run . '/push/tokens', $run . '/push', $run] as $d) {
                    @rmdir($d);
                }
            }
        }
    }

    public function test_the_phones_page_is_the_owners_and_the_browser_still_needs_its_token(): void
    {
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($jar, 'GET', 'phones');
        $this->assertSame(403, $status);
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status] = self::request($jar, 'POST', 'phones/link/3', '', ['HX-Request: true']);
        $this->assertSame(403, $status, 'no CSRF token: the guard refuses as for any page');
        [, , $office] = self::request($jar, 'GET', 'office');
        $this->assertStringContainsString('rpos-module-tile-phones', $office);
    }
}

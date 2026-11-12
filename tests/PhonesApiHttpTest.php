<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance Kasama (the phone app) through the web server (#172, #194, modules/phones, modules/home, modules/api): a person
 * shows a one-time QR for their own phone in their Profile; a phone (a key made here) links with it and waits; an owner
 * or admin approves it (or rejects it); every later request is signed, and the person's own grants decide: me, a scan
 * sent to their register (a live "scan" event for them only), price check, a count through Update stock's own change.
 * A waiting phone does nothing; its approvers get a notice and an alert. No session or cookie for the phone; the
 * browser's CSRF rule untouched for everyone else.
 * Radiance Kasama retired (#344, core/Phones::RETIRED): what needs a phone linking and asking is skipped while it is
 * (tests/KasamaRetiredHttpTest has the refusals instead); the Phones page's own rules run either way.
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

    /** A phone linking and asking through the app (#344, core/Phones::RETIRED) */
    private function needs_kasama(): void
    {
        if (\Radiance\Phones::RETIRED) {
            $this->markTestSkipped('Radiance Kasama is retired (#344, core/Phones::RETIRED)');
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

    /**
     * A person shows their own QR in their Profile (home/phone_link) and a phone links with it: [key, phone_id, link
     * response, code]
     */
    private function self_link(string $username, string $password, string $model = 'Pixel 9'): array
    {
        [$jar, $csrf] = self::sign_in($username, $password);
        [$status, , $panel] = self::request($jar, 'POST', 'home/phone_link', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#data-rpos-qr="http://127\.0\.0\.1:\d+/' . preg_quote(self::$slug, '#') . '/api/v1/link\?code=[A-Za-z0-9_-]{24}"#', $panel);
        preg_match('#link\?code=([A-Za-z0-9_-]{24})#', $panel, $m);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $headers, $out] = self::request(null, 'POST', 'api/v1/link', json_encode(['code' => $m[1], 'public_key' => $public, 'model' => $model, 'android' => '16', 'app_version' => '0.1.0']), ['Content-Type: application/json']);
        $this->assertSame(200, $status, $out);
        $this->assertArrayNotHasKey('set-cookie', $headers, 'no session for the phone');

        return [$key, (int) json_decode($out, true)['phone_id'], json_decode($out, true), $m[1]];
    }

    /** An owner or admin presses Approve or Reject on the Phones page: [status, the list's HTML] */
    private static function decide(string $username, string $password, string $what, int $phone_id): array
    {
        [$jar, $csrf] = self::sign_in($username, $password);
        [$status, , $html] = self::request($jar, 'POST', 'phones/' . $what . '/' . $phone_id, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);

        return [$status, $html];
    }

    /** Carla links her own phone and the owner approves it: [key, phone_id, link response, code, the owner's jar] */
    private function link_carla(): array
    {
        [$key, $phone_id, $r, $code] = $this->self_link('carla', 'cashier-password');
        $this->assertTrue($r['waiting'], 'it waits for the owner');
        [$status] = self::decide('manager', 'manager-password', 'approve', $phone_id);
        $this->assertSame(200, $status);
        [$jar] = self::sign_in('manager', 'manager-password');

        return [$key, $phone_id, $r, $code, $jar];
    }

    public function test_a_person_links_their_own_phone_the_owner_approves_it_and_it_is_signed_from_then_on(): void
    {
        $this->needs_kasama();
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
        $this->assertStringContainsString('Radiance Kasama', $page);

        [$status, $me] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status, json_encode($me));
        // the shop's time clock (#210): off, as every shop starts, so the app shows no Time clock
        $this->assertSame(['scan_register' => true, 'scan_receiving' => false, 'price_check' => true, 'count' => false, 'time_clock' => false], $me['can']);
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
        $this->needs_kasama();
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
        $this->needs_kasama();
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
        $this->assertSame(['phone.link_shown', 'phone.linked', 'phone.approved', 'phone.unlinked'], array_values(array_unique(self::$db->query("SELECT action FROM rpos_activity WHERE action LIKE 'phone.%' ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function test_the_app_turns_alerts_on_the_owner_sends_a_test_and_the_admins_file_is_written(): void
    {
        $this->needs_kasama();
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
        [$status] = self::request($jar, 'POST', 'home/phone_link', '', ['HX-Request: true']);
        $this->assertSame(403, $status, 'no CSRF token: the guard refuses as for any page');
        [, , $office] = self::request($jar, 'GET', 'office');
        $this->assertStringContainsString('rpos-module-tile-phones', $office);
        // nobody links a phone for someone else any more (#194)
        [$status] = self::request($jar, 'POST', 'phones/link/3', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(404, $status);
        [, , $page] = self::request($jar, 'GET', 'phones');
        $this->assertStringNotContainsString('phones/link/', $page);
        // the page says where a person links their own; Radiance Kasama retired (#344): that none is linked now
        $this->assertStringContainsString(\Radiance\Phones::RETIRED ? 'data-rpos-phones-retired' : 'My phone', $page);
    }

    public function test_a_waiting_phone_does_nothing_until_approved_and_its_approvers_are_told(): void
    {
        $this->needs_kasama();
        $run = dirname(__DIR__) . '/dev/run';
        $made = !is_dir($run) && mkdir($run, 0700, true);
        $out = $run . '/push/out/' . self::$slug;
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        self::$db->exec("DELETE FROM rpos_phones WHERE person_id = $manager");
        self::$db->exec("INSERT INTO rpos_phones (person_id, public_key, linked_at, push_token) VALUES ($manager, 'k', '2026-10-31 08:00:00', 'fcm-manager:" . str_repeat('D', 140) . "')");
        try {
            // Carla's Profile offers her own phone, nobody else's
            [$jar] = self::sign_in('carla', 'cashier-password');
            [$status, , $profile] = self::request($jar, 'GET', 'home/profile', '', ['HX-Request: true']);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('data-rpos-my-phone', $profile);
            $this->assertStringContainsString('home/phone_link', $profile);

            $notices = (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn();
            [$key, $phone_id, $r] = $this->self_link('carla', 'cashier-password', 'Galaxy A15');
            $this->assertTrue($r['waiting']);
            // nothing until approved: no Today, no scans, no alert token
            foreach ([['GET', 'api/v1/me', []], ['POST', 'api/v1/scan', ['code' => '4800016644115', 'to' => 'register']], ['POST', 'api/v1/push', ['token' => 'fcm-carla:' . str_repeat('E', 140)]], ['GET', 'api/v1/clock', []]] as [$method, $path, $json]) {
                [$status, $no] = self::phone($key, $phone_id, $method, $path, $json);
                $this->assertSame([403, 'phone_waiting'], [$status, $no['error']], $path);
            }
            $this->assertStringContainsString('approve', $no['message']);
            // the notice: to the owner, never to Carla
            $notice = self::$db->query('SELECT notice_id, category, title, message FROM notices ORDER BY notice_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($notices + 1, (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn());
            $this->assertSame(['SYSTEM', 'Phone waiting for approval: Carla Cruz'], [$notice['category'], $notice['title']]);
            $this->assertStringContainsString('Galaxy A15', $notice['message']);
            $to = self::$db->query('SELECT person_id FROM notice_persons WHERE notice_id = ' . (int) $notice['notice_id'])->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame([(string) $manager], array_map('strval', $to));
            // the alert: to the owner's phone only
            $messages = [];
            for ($i = 0; $i < 20 && glob($out . '/*.json') === []; $i++) {
                usleep(50000);
            }
            foreach (glob($out . '/*.json') ?: [] as $f) {
                $messages = array_merge($messages, json_decode((string) file_get_contents($f), true)['messages']);
                unlink($f);
            }
            $this->assertCount(1, $messages);
            $this->assertSame(['phone_waiting', 'fcm-manager:' . str_repeat('D', 140), 'A phone is waiting for your approval'], [$messages[0]['kind'], $messages[0]['token'], $messages[0]['title']]);
            $this->assertStringContainsString('Carla Cruz', $messages[0]['body']);

            // the Phones page: Carla first, waiting, with Approve and Reject
            [$owner] = self::sign_in('manager', 'manager-password');
            [, , $page] = self::request($owner, 'GET', 'phones');
            $this->assertStringContainsString('data-rpos-phones-waiting="' . $phone_id . '"', $page);
            $this->assertStringContainsString('phones/approve/' . $phone_id, $page);
            $this->assertStringContainsString('phones/reject/' . $phone_id, $page);
            $this->assertLessThan(strpos($page, 'data-rpos-phones-person="' . $manager . '"'), strpos($page, 'data-rpos-phones-person="3"'), 'waiting first');
            $this->assertStringNotContainsString('data-rpos-focus', $page, 'nobody ringed without a notice\'s button');

            // the notice says where to go and goes there (#207): its place stored, its button on the owner's board
            $this->assertSame(['phones', (string) $phone_id], array_map('strval', array_values(self::$db->query('SELECT target_route, target_id FROM notices WHERE notice_id = ' . (int) $notice['notice_id'])->fetch(PDO::FETCH_ASSOC))));
            [$status, , $board] = self::request($owner, 'GET', 'home/notice_list', '', ['HX-Request: true']);
            $this->assertSame(200, $status);
            $this->assertStringContainsString('href="http://127.0.0.1:' . self::$port . '/' . self::$slug . '/phones?focus=' . $phone_id . '" data-rpos-notice-go="phones"><span class="glyphicon glyphicon-smartphone rpos-icon" aria-hidden="true"></span><span>Open Office &gt; Phones</span></a>', $board);
            // it opens Phones with Carla's card ringed, the keyboard's place there
            [, , $page] = self::request($owner, 'GET', 'phones?focus=' . $phone_id);
            $this->assertMatchesRegularExpression('/<li class="rpos-phones-person is-waiting rpos-focus" data-rpos-phones-person="3" data-rpos-focus tabindex="-1">/', $page);
            $this->assertSame(1, substr_count($page, 'data-rpos-focus'));
            foreach (['phones?focus=999999', 'phones?focus=x', 'phones?focus[]=' . $phone_id] as $path) {
                [$status, , $page] = self::request($owner, 'GET', $path);
                $this->assertSame([200, 0], [$status, substr_count($page, 'data-rpos-focus')], $path);
            }
            // someone who may not open Phones and has the notice anyway (their Employees permission taken away since):
            // why not, never a button
            self::$db->exec('INSERT INTO notice_persons (notice_id, person_id) VALUES (' . (int) $notice['notice_id'] . ', 3)');
            [$carla] = self::sign_in('carla', 'cashier-password');
            [, , $board] = self::request($carla, 'GET', 'home/notice_list', '', ['HX-Request: true']);
            $this->assertStringContainsString('<span class="rpos-nc-go is-denied" role="note" data-rpos-notice-go="phones"><span class="glyphicon glyphicon-lock rpos-icon" aria-hidden="true"></span><span>Only the owner or an admin (the Employees permission) can open Office &gt; Phones.</span></span>', $board);
            $this->assertStringNotContainsString('phones?focus=', $board);
            self::$db->exec('DELETE FROM notice_persons WHERE person_id = 3 AND notice_id = ' . (int) $notice['notice_id']);

            // Carla can't approve it herself
            [$status] = self::decide('carla', 'cashier-password', 'approve', $phone_id);
            $this->assertSame(403, $status);

            [$status, $html] = self::decide('manager', 'manager-password', 'approve', $phone_id);
            $this->assertSame(200, $status);
            $this->assertStringNotContainsString('data-rpos-phones-waiting', $html);
            [$status, $me] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
            $this->assertSame(200, $status, json_encode($me));
            [$status] = self::decide('manager', 'manager-password', 'approve', $phone_id);
            $this->assertSame(404, $status, 'approved once');
        } finally {
            foreach (glob($out . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($out);
            @unlink($run . '/push/tokens/' . self::$slug . '.json');
            if ($made) {
                foreach ([$run . '/push/out', $run . '/push/tokens', $run . '/push', $run] as $d) {
                    @rmdir($d);
                }
            }
            self::$db->exec("DELETE FROM rpos_phones WHERE person_id = $manager");
        }
    }

    public function test_a_new_phone_waits_while_the_approved_one_works_and_a_rejected_one_never_does(): void
    {
        $this->needs_kasama();
        [$key, $phone_id] = $this->link_carla();
        [$key2, $phone2, $r] = $this->self_link('carla', 'cashier-password', 'Redmi 13');
        $this->assertTrue($r['waiting']);
        [$status] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status, 'the approved phone keeps working while the new one waits');
        [$status] = self::decide('manager', 'manager-password', 'reject', $phone2);
        $this->assertSame(200, $status);
        [$status, $no] = self::phone($key2, $phone2, 'GET', 'api/v1/me');
        $this->assertSame([401, 'unlinked'], [$status, $no['error']]);
        $this->assertSame('1', (string) self::$db->query("SELECT rejected FROM rpos_phones WHERE phone_id = $phone2")->fetchColumn());
        [$status] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status, 'rejecting the new one leaves the approved one');

        // a third one, approved: the first is unlinked (one phone per person)
        [$key3, $phone3] = $this->self_link('carla', 'cashier-password', 'Pixel 9a');
        [$status] = self::decide('manager', 'manager-password', 'approve', $phone3);
        $this->assertSame(200, $status);
        [$status, $no] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame([401, 'unlinked'], [$status, $no['error']]);
        [$status] = self::phone($key3, $phone3, 'GET', 'api/v1/me');
        $this->assertSame(200, $status);

        // Carla unlinks her own phone in her Profile
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        [$status, $headers, $html] = self::request($jar, 'POST', 'home/phone_unlink', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('home/phone_link', $html);
        [$status, $no] = self::phone($key3, $phone3, 'GET', 'api/v1/me');
        $this->assertSame([401, 'unlinked'], [$status, $no['error']]);
        $this->assertSame(['phone.rejected', 'phone.approved', 'phone.unlinked'], array_values(array_unique(self::$db->query("SELECT action FROM rpos_activity WHERE action IN ('phone.rejected', 'phone.approved', 'phone.unlinked') AND activity_id > (SELECT MAX(activity_id) FROM rpos_activity WHERE action = 'phone.linked' AND summary LIKE '%Redmi 13%') ORDER BY activity_id")->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function test_an_owners_own_phone_is_approved_by_another_or_at_once_when_alone(): void
    {
        $this->needs_kasama();
        // the manager is the shop's only owner or admin: their phone works as soon as it's linked, noted in the log
        [$key, $phone_id, $r] = $this->self_link('manager', 'manager-password', 'Pixel 8');
        $this->assertFalse($r['waiting']);
        [$status] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status);
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'phone.approved_alone' AND what_id = '$phone_id'")->fetchColumn());

        // with a second admin, the manager's next phone waits for that admin, and the manager can't approve it
        self::$db->exec("INSERT OR IGNORE INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (4, 'Olive', 'Reyes', '', '', '', '', '', '', '', '', '')");
        self::$db->prepare("INSERT OR IGNORE INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('olive', ?, 4, 0, 2, '', '')")->execute([password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'employees', 'office'] as $permission) {
            self::$db->prepare("INSERT OR IGNORE INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 4, 'office' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        try {
            [$key2, $phone2, $r] = $this->self_link('manager', 'manager-password', 'Pixel 9 Pro');
            $this->assertTrue($r['waiting']);
            [$jar] = self::sign_in('manager', 'manager-password');
            [, , $page] = self::request($jar, 'GET', 'phones');
            $this->assertStringNotContainsString('phones/approve/' . $phone2, $page, 'not their own');
            $this->assertStringContainsString('another owner or admin approves it', $page);
            [$status] = self::decide('manager', 'manager-password', 'approve', $phone2);
            $this->assertSame(404, $status);
            [$status] = self::decide('olive', 'admin-password', 'approve', $phone2);
            $this->assertSame(200, $status);
            [$status] = self::phone($key2, $phone2, 'GET', 'api/v1/me');
            $this->assertSame(200, $status);
            [$status, $no] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
            $this->assertSame([401, 'unlinked'], [$status, $no['error']]);
        } finally {
            self::$db->exec('DELETE FROM grants WHERE person_id = 4');
            self::$db->exec('UPDATE employees SET deleted = 1 WHERE person_id = 4');
        }
    }
}

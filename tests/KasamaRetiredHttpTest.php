<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance Kasama retired (#344; owner, 2026-11-12: "decommission kasama app all in one na yung posv3 sa android",
 * "Ngayon na"), through the web server. Kasama's switch (core/Phones::RETIRED): every api/v1 route, linking too, answers
 * 410 {"ok":false,"error":"kasama_retired","message":<the shop's language>}, which the shipped app shows on its Home;
 * no phone is linked from the Profile or approved on Office > Phones, which shows a note and keeps its list to read,
 * reject and unlink. The time clock's own switch (core/TimeClock::PHONES_PAUSED): no QR card on the sign-in page, the
 * PC's Time clock button, its kiosk and its setup say it's paused, clock/qr refuses; Office > Time clock's hours, fixes
 * and spots work as before. Help and the tutorials swap their pages. Nothing kept is deleted. The words: en-US and
 * tl-PH, the same keys in the same order, the Tagalog in the owner's terms.
 * With a switch turned back off, its tests here are skipped (and the ones of the live app run again:
 * tests/PhonesApiHttpTest, tests/TimeClockHttpTest).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class KasamaRetiredHttpTest extends TestCase
{
    private const SPOT = [13.9411, 121.1631];
    /** what the Tagalog never says (the owner's terms) */
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu',
        '/\bkawani\b/iu', '/\bkustomer\b/iu', '/\x6f\x73\x70\x6f\x73/iu',
    ];
    /** the lines #344 added or changed: file => keys */
    private const WORDS = [
        'rpos_api' => ['rpos_api_error_kasama_retired'],
        'rpos_phones' => ['rpos_phones_retired_lead', 'rpos_phones_retired_note', 'rpos_phones_retired_kept', 'rpos_phones_retired_refused', 'rpos_phones_mine_retired'],
        'rpos_clock' => ['rpos_clock_paused_title', 'rpos_clock_paused', 'rpos_clock_paused_kept'],
        'rpos_config' => ['rpos_config_clock_on_phone_paused', 'rpos_config_clock_paused'],
        'rpos_help' => ['rpos_help_kasama_retired_q', 'rpos_help_kasama_retired_a', 'rpos_help_time_clock_paused_q', 'rpos_help_time_clock_paused_a'],
        'rpos_tutorials' => ['rpos_tutorial_profile_steps'],
    ];

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    private static string $enc = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-kasama-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$enc = bin2hex(random_bytes(32));
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . self::$enc . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Kasama Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // the shop's time clock on (#210), so its screens show
        $db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_time_clock', '1')");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number) VALUES (1, 'Paracetamol 500mg', 'Medicine', '', 150, 250, 0, 0, 0, 0, 0, '4800016644115')");
        $db->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 40000)');
        // branch 1's spot, set before the retirement
        $db->prepare('INSERT INTO rpos_clock_spots (location_id, lat, lng, radius, set_by, set_at) VALUES (1, ?, ?, 100, 1, ?)')->execute([self::SPOT[0], self::SPOT[1], date('Y-m-d H:i:s')]);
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
        foreach (glob(sys_get_temp_dir() . '/rpos-kasama-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null && $this->name() !== 'test_the_words_in_both_languages') {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private function kasama_retired(): void
    {
        if (!\Radiance\Phones::RETIRED) {
            $this->markTestSkipped('Radiance Kasama is not retired (core/Phones::RETIRED is false)');
        }
    }

    private function phones_paused(): void
    {
        if (!\Radiance\TimeClock::PHONES_PAUSED) {
            $this->markTestSkipped('phones may time in (core/TimeClock::PHONES_PAUSED is false)');
        }
    }

    /** @return array{0: int, 1: array<string, list<string>>, 2: string} */
    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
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

    /** @return array{0: string, 1: string} the jar, the page's CSRF token */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-kasama-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** A phone of a person, as Kasama linked it before the retirement: [its key, phone_id] */
    private static function linked_phone(int $person_id, string $model, int $waiting = 0): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $at = date('Y-m-d H:i:s', time() - 86400);
        self::$db->prepare('INSERT INTO rpos_phones (person_id, public_key, attested, model, android, app_version, linked_at, linked_by, waiting, approved_at, approved_by) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)')
            ->execute([$person_id, openssl_pkey_get_details($key)['key'], 'tee', $model, '16', '0.1.0', $at, $waiting, $waiting ? null : $at, $waiting ? null : 1]);

        return [$key, (int) self::$db->lastInsertId()];
    }

    /** A request signed by the phone's key, as the app makes it: [status, headers, the body as JSON or raw] */
    private static function phone(\OpenSSLAsymmetricKey $key, int $phone_id, string $method, string $path, ?array $json = null): array
    {
        $body = $method === 'GET' ? '' : json_encode($json ?? new stdClass());
        $time = time();
        openssl_sign(strtoupper($method) . "\n/" . self::$slug . '/' . $path . "\n" . $time . "\n" . hash('sha256', $body), $sig, $key, OPENSSL_ALGO_SHA256);
        [$status, $headers, $out] = self::request(null, $method, $path, $body, ['Content-Type: application/json', 'X-Rpos-Phone: ' . $phone_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)]);

        return [$status, $headers, json_decode($out, true) ?? ['raw' => $out]];
    }

    /** What nothing here may change: the rows of the phones' and the time clock's tables */
    private static function kept(): array
    {
        $out = [];
        foreach (['rpos_phones', 'rpos_phone_links', 'rpos_phone_sigs', 'rpos_punches', 'rpos_punch_fixes', 'rpos_punch_refusals', 'rpos_clock_spots', 'rpos_clock_devices', 'rpos_push_queue', 'notices'] as $table) {
            $out[$table] = (int) self::$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }

        return $out;
    }

    /** A punch as the time clock wrote it (in its chain), before the retirement */
    private static function chained_punch(int $person_id, string $kind, string $at): int
    {
        $prev = (string) (self::$db->query('SELECT hash FROM rpos_punches ORDER BY punch_id DESC LIMIT 1')->fetchColumn() ?: str_repeat('0', 64));
        [$lat, $lng, $accuracy, $distance, $window] = [self::SPOT[0], self::SPOT[1], 12.0, 8, (int) floor(strtotime($at) / 30)];
        $fields = (new ReflectionMethod(\Radiance\TimeClock::class, 'punch_fields'))->invoke(null, $person_id, 1, $kind, $at, 0, $lat, $lng, $accuracy, $distance, $window, 'location');
        $hash = (new ReflectionMethod(\Radiance\TimeClock::class, 'hash'))->invoke(null, $prev, $fields);
        self::$db->prepare('INSERT INTO rpos_punches (person_id, location_id, kind, at, phone_id, lat, lng, accuracy, distance, "window", prev_hash, hash, proof) VALUES (?, 1, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$person_id, $kind, $at, $lat, $lng, $accuracy, $distance, $window, $prev, $hash, 'location']);

        return (int) self::$db->lastInsertId();
    }

    public function test_every_api_route_answers_410_kasama_retired_in_the_shops_language(): void
    {
        $this->kasama_retired();
        [$key, $phone_id] = self::linked_phone(3, 'Pixel 9');
        $before = self::kept();
        $en = \Radiance\Lang::in('en-US', 'rpos_api', 'rpos_api_error_kasama_retired');
        $this->assertStringContainsString('Radiance POS app for Android', $en);
        $retired = ['ok' => false, 'error' => 'kasama_retired', 'message' => $en];
        // every route the app knows, and one it doesn't, from a phone linked and approved before: the same plain refusal
        $routes = [
            ['GET', 'api/v1/me', null], ['POST', 'api/v1/scan', ['code' => '4800016644115', 'to' => 'register']], ['GET', 'api/v1/item?code=4800016644115', null],
            ['POST', 'api/v1/count', ['location_id' => 1, 'lines' => [['item_id' => 1, 'counted' => 3]], 'note' => '']], ['GET', 'api/v1/today', null],
            ['GET', 'api/v1/clock', null], ['POST', 'api/v1/punch', ['qr' => 'rposclock:1:x:1:1:x', 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 10, 'age' => 1, 'mock' => false]],
            ['POST', 'api/v1/clock_spot', ['location_id' => 1, 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 10]], ['POST', 'api/v1/push', ['token' => str_repeat('a', 40)]],
            ['GET', 'api/v1/nothing', null],
        ];
        foreach ($routes as [$method, $path, $json]) {
            [$status, $headers, $r] = self::phone($key, $phone_id, $method, $path, $json);
            $this->assertSame(410, $status, $method . ' ' . $path . ': ' . json_encode($r));
            $this->assertSame($retired, $r, $method . ' ' . $path);
            $this->assertStringStartsWith('application/json', $headers['content-type'][0] ?? '', $path);
            $this->assertArrayNotHasKey('set-cookie', $headers, 'no session for the phone');
        }
        // unsigned, or linking a new phone (the pairing route): the same
        [$status, , $out] = self::request(null, 'GET', 'api/v1/me');
        $this->assertSame([410, $retired], [$status, json_decode($out, true)]);
        [$status, , $out] = self::request(null, 'POST', 'api/v1/link', json_encode(['code' => str_repeat('A', 24), 'public_key' => 'x', 'model' => 'Pixel 9']), ['Content-Type: application/json']);
        $this->assertSame([410, $retired], [$status, json_decode($out, true)], 'pairing refused');
        // a camera that opens an old link QR: the same words, as a page
        [$status, $headers, $page] = self::request(null, 'GET', 'api/v1/link?code=' . str_repeat('A', 24));
        $this->assertSame(410, $status);
        $this->assertStringStartsWith('text/html', $headers['content-type'][0] ?? '');
        $this->assertStringContainsString('data-rpos-api-retired', $page);
        $this->assertStringContainsString($en, html_entity_decode($page, ENT_QUOTES));
        // in the shop's language
        self::$db->exec("UPDATE app_config SET value = 'tl-PH' WHERE key = 'language_code'");
        self::$db->exec("UPDATE app_config SET value = 'talong' WHERE key = 'language'");
        try {
            [$status, , $r] = self::phone($key, $phone_id, 'GET', 'api/v1/me');
            $tl = \Radiance\Lang::in('tl-PH', 'rpos_api', 'rpos_api_error_kasama_retired');
            $this->assertNotSame($en, $tl);
            $this->assertSame([410, ['ok' => false, 'error' => 'kasama_retired', 'message' => $tl]], [$status, $r]);
        } finally {
            self::$db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
            self::$db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        }
        // nothing read or kept: no signature remembered, no punch, refusal, count, alert or spot; the phone not "seen"
        $this->assertSame($before, self::kept());
        $this->assertNull(self::$db->query('SELECT last_seen_at FROM rpos_phones WHERE phone_id = ' . $phone_id)->fetchColumn() ?: null);
        $this->assertSame(40000, (int) self::$db->query('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1')->fetchColumn(), 'no count');
        $this->assertSame('', (string) self::$db->query('SELECT push_token FROM rpos_phones WHERE phone_id = ' . $phone_id)->fetchColumn(), 'no alert token');
    }

    public function test_a_person_cannot_link_a_phone_and_keeps_unlink_in_their_profile(): void
    {
        $this->kasama_retired();
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        [$status, , $profile] = self::request($jar, 'GET', 'home/profile', '', ['HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-my-phone-retired', $profile);
        $this->assertStringContainsString(\Radiance\Lang::in('en-US', 'rpos_phones', 'rpos_phones_mine_retired'), html_entity_decode($profile, ENT_QUOTES));
        $this->assertStringNotContainsString('home/phone_link', $profile, 'no Link my phone');
        $this->assertStringNotContainsString('data-rpos-my-phone-link>', $profile, 'its button');
        $links = self::kept()['rpos_phone_links'];
        [$status, $headers] = self::request($jar, 'POST', 'home/phone_link', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(410, $status, 'pairing refused');
        $this->assertStringContainsString('Radiance POS app for Android', (string) ($headers['hx-trigger'][0] ?? ''));
        $this->assertSame($links, self::kept()['rpos_phone_links'], 'no code made');
        // her phone linked before: shown, and she may still unlink it
        [, $phone_id] = self::linked_phone(3, 'Galaxy A15');
        [, , $profile] = self::request($jar, 'GET', 'home/profile', '', ['HX-Request: true']);
        $this->assertStringContainsString('Galaxy A15', $profile);
        $this->assertStringContainsString('home/phone_unlink', $profile);
        [$status] = self::request($jar, 'POST', 'home/phone_unlink', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertNotNull(self::$db->query('SELECT revoked_at FROM rpos_phones WHERE phone_id = ' . $phone_id)->fetchColumn() ?: null);
        $this->assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM rpos_phones WHERE phone_id = ' . $phone_id)->fetchColumn(), 'unlinked, never deleted');
    }

    public function test_office_phones_shows_the_note_keeps_the_list_and_approves_no_phone(): void
    {
        $this->kasama_retired();
        self::$db->exec('UPDATE rpos_phones SET revoked_at = ' . self::$db->quote(date('Y-m-d H:i:s')) . ' WHERE revoked_at IS NULL');
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        [, $approved] = self::linked_phone($manager, 'Owner Pixel');
        [, $waiting] = self::linked_phone(3, 'Redmi 13', 1);
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'phones');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-phones-retired', $page);
        $this->assertStringContainsString(\Radiance\Lang::in('en-US', 'rpos_phones', 'rpos_phones_retired_note'), html_entity_decode($page, ENT_QUOTES));
        $this->assertStringNotContainsString('class="rpos-phones-how"', $page, 'no steps to link one');
        // the list, readable: each person, their phone, the one still waiting
        $this->assertStringContainsString('Owner Pixel', $page);
        $this->assertStringContainsString('Redmi 13', $page);
        $this->assertStringContainsString('data-rpos-phones-waiting="' . $waiting . '"', $page);
        $this->assertStringNotContainsString('phones/approve/', $page, 'no Approve');
        $this->assertStringContainsString('phones/reject/' . $waiting, $page);
        $this->assertStringContainsString('phones/unlink/' . $approved, $page);
        [, , $office] = self::request($jar, 'GET', 'office');
        $this->assertStringContainsString('rpos-module-tile-phones', $office, 'Office keeps its Phones');
        // Approve refused, the phone still waiting; Reject and Unlink as before, nothing deleted
        [$status, $headers] = self::request($jar, 'POST', 'phones/approve/' . $waiting, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(410, $status);
        $this->assertStringContainsString('Radiance POS app for Android', (string) ($headers['hx-trigger'][0] ?? ''));
        $this->assertSame(1, (int) self::$db->query('SELECT waiting FROM rpos_phones WHERE phone_id = ' . $waiting)->fetchColumn());
        [$status] = self::request($jar, 'POST', 'phones/reject/' . $waiting, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        [$status, , $list] = self::request($jar, 'POST', 'phones/unlink/' . $approved, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('phones/approve/', $list);
        $rows = self::$db->query('SELECT phone_id, revoked_at FROM rpos_phones WHERE phone_id IN (' . $approved . ', ' . $waiting . ') ORDER BY phone_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertCount(2, $rows, 'kept');
        $this->assertNotContains(null, $rows, 'both ended');
        // someone without the Employees grant is told what happened, not how to link
        [$cashier] = self::sign_in('carla', 'cashier-password');
        [$status, , $refused] = self::request($cashier, 'GET', 'phones');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Radiance POS app for Android', $refused);
    }

    public function test_the_sign_in_page_has_no_qr_card_and_the_pcs_time_clock_button_says_paused(): void
    {
        $this->phones_paused();
        // the register opened at the branch: this PC is the branch's (#202)
        [$jar] = self::sign_in('carla', 'cashier-password');
        self::request($jar, 'GET', 'sales');
        [, , $home] = self::request($jar, 'GET', 'home');
        // the top bar's Time clock stays; its dialog says it's paused, with no QR to ask for
        $this->assertStringContainsString('data-rpos-clock-open="rpos-clock-dialog"', $home);
        $this->assertStringContainsString('<dialog id="rpos-clock-dialog"', $home);
        $this->assertStringContainsString('data-rpos-clock-paused', $home);
        $this->assertStringContainsString(\Radiance\Lang::in('en-US', 'rpos_clock', 'rpos_clock_paused'), html_entity_decode($home, ENT_QUOTES));
        $this->assertStringContainsString("Time in with the Radiance POS app for Android when it's ready", html_entity_decode($home, ENT_QUOTES));
        $this->assertStringNotContainsString('data-rpos-clock="', $home);
        $this->assertStringNotContainsString('data-rpos-qr=""', $home);
        // signed out: the sign-in page as on a PC without a time clock, its news and sign-in card; only the QR card gone
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $m);
        self::request($jar, 'POST', 'login/logout', http_build_query(['csrf_token' => $m[1] ?? '']));
        [$status, , $login] = self::request($jar, 'GET', 'login');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('data-rpos-signin-clock', $login);
        $this->assertStringNotContainsString('rpos-clock-card', $login);
        $this->assertStringNotContainsString('has-clock', $login);
        $this->assertStringNotContainsString('data-rpos-clock=', $login);
        $this->assertStringContainsString('radiance-news-list', $login);
        $this->assertStringContainsString('<div class="container-login', $login);
        $this->assertStringContainsString('login/submit', $login);
        // no QR for anyone
        [$status, , $out] = self::request($jar, 'GET', 'clock/qr');
        $this->assertSame([403, ['ok' => false, 'error' => 'phones_paused']], [$status, json_decode($out, true)]);
    }

    public function test_the_time_clock_pc_and_its_setup_say_paused_and_office_time_clock_keeps_its_hours_fixes_and_spots(): void
    {
        $this->phones_paused();
        [$owner, $csrf] = self::sign_in('manager', 'manager-password');
        [$status] = self::request($owner, 'POST', 'clock/use', http_build_query(['csrf_token' => $csrf, 'location_id' => 1, 'name' => 'Front counter']));
        $this->assertSame(302, $status, 'a PC is still set up');
        [$status, , $kiosk] = self::request($owner, 'GET', 'clock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-paused', $kiosk);
        $this->assertStringContainsString('Front counter', $kiosk);
        $this->assertStringNotContainsString('data-rpos-clock="', $kiosk, 'no QR');
        $this->assertStringNotContainsString('rpos-clock.js', $kiosk);
        [$status, , $setup] = self::request($owner, 'GET', 'clock?setup=1');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-paused', $setup);
        $this->assertStringNotContainsString('class="rpos-phones-how"', $setup);
        $this->assertSame(403, self::request($owner, 'GET', 'clock/qr')[0]);

        // Office > Time clock: the hours and the fixes as before, and the note
        $day = date('Y-m-d', strtotime('-1 day'));
        $punch = self::chained_punch(3, 'in', $day . ' 08:00:00');
        self::chained_punch(3, 'out', $day . ' 17:00:00');
        $before = self::kept();
        [$status, , $sheet] = self::request($owner, 'GET', 'timesheet?from=' . $day . '&to=' . $day);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-paused', $sheet);
        $this->assertStringContainsString('data-rpos-timesheet-person="3"', $sheet);
        $this->assertStringContainsString('data-rpos-timesheet-whole', $sheet, 'the chain whole');
        [$status] = self::request($owner, 'POST', 'timesheet/void/' . $punch, http_build_query(['csrf_token' => $csrf, 'reason' => 'Tapped by mistake']));
        $this->assertSame(302, $status, 'a fix still works');
        [$status] = self::request($owner, 'POST', 'timesheet/add', http_build_query(['csrf_token' => $csrf, 'person_id' => 3, 'location_id' => 1, 'kind' => 'in', 'date' => $day, 'time' => '08:05', 'reason' => 'Phone was charging']));
        $this->assertSame(302, $status);
        $this->assertSame($before['rpos_punch_fixes'] + 2, self::kept()['rpos_punch_fixes']);
        $this->assertSame($before['rpos_punches'], self::kept()['rpos_punches'], 'no punch changed or deleted');
        [, $headers, $csv] = self::request($owner, 'GET', 'timesheet/csv?from=' . $day . '&to=' . $day);
        $this->assertStringContainsString('text/csv', $headers['content-type'][0] ?? '');
        $this->assertStringContainsString('Phone was charging', $csv);
        // Settings > Time clock: the switch, the note, the spots kept
        [$status, , $tab] = self::request($owner, 'GET', 'config/tab/clock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-time-clock="on"', $tab);
        $this->assertStringContainsString('data-rpos-time-clock-paused', $tab);
        $this->assertStringContainsString('id="rpos-clock-spots"', $tab);
        $this->assertStringContainsString('data-rpos-clock-spot="1"', $tab);
        $this->assertStringNotContainsString('Radiance Kasama on each linked phone', $tab);
        $this->assertSame(1, self::kept()['rpos_clock_spots']);
    }

    public function test_help_and_the_tutorials_say_what_took_kasamas_place(): void
    {
        [$owner] = self::sign_in('manager', 'manager-password');
        [$status, , $help] = self::request($owner, 'GET', 'help');
        $this->assertSame(200, $status);
        preg_match_all('/id="q-([a-z-]+)"/', $help, $m);
        $ids = $m[1];
        $this->assertNotEmpty($ids);
        $this->assertSame(\Radiance\Phones::RETIRED, in_array('kasama-retired', $ids, true));
        $this->assertSame(!\Radiance\Phones::RETIRED, in_array('link-phone', $ids, true));
        $this->assertSame(\Radiance\TimeClock::PHONES_PAUSED, in_array('time-clock-paused', $ids, true));
        $this->assertSame(!\Radiance\TimeClock::PHONES_PAUSED, in_array('time-clock', $ids, true));
        [, , $tutorials] = self::request($owner, 'GET', 'tutorials');
        $this->assertSame(!\Radiance\TimeClock::PHONES_PAUSED, str_contains($tutorials, 'data-rpos-tutorial-card="time-clock"'));
        $this->assertStringContainsString('data-rpos-tutorial-card="profile"', $tutorials);
    }

    /** @return list<array{0: string, 1: string}> key, value, in the file's order */
    private static function pairs(string $code, string $file): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/' . $file . '_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_the_words_in_both_languages(): void
    {
        foreach (self::WORDS as $file => $keys) {
            $en = self::pairs('en-US', $file);
            $tl = self::pairs('tl-PH', $file);
            $this->assertSame(array_column($en, 0), array_column($tl, 0), $file . ': the same keys in the same order');
            $en = array_column($en, 1, 0);
            $tl = array_column($tl, 1, 0);
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $en, $key);
                $this->assertArrayHasKey($key, $tl, $key);
                $this->assertNotSame($en[$key], $tl[$key], $key . ': Taglish, not a copy');
                $this->assertSame(substr_count($en[$key], '|'), substr_count($tl[$key], '|'), $key . ': as many parts');
                foreach (self::BANNED as $re) {
                    $this->assertDoesNotMatchRegularExpression($re, $tl[$key], $key);
                }
                $this->assertDoesNotMatchRegularExpression('/\x6f\x73\x70\x6f\x73/iu', $en[$key], $key);
            }
        }
        // what replaces Kasama is named the same way everywhere
        foreach (['rpos_api_error_kasama_retired', 'rpos_phones_retired_note', 'rpos_phones_mine_retired', 'rpos_clock_paused', 'rpos_config_clock_paused'] as $key) {
            $file = (string) preg_replace('/^(rpos_[a-z]+)_.*$/', '$1', $key);
            $this->assertStringContainsString('Radiance POS app', array_column(self::pairs('en-US', $file), 1, 0)[$key], $key);
            $this->assertStringContainsString('Radiance POS app para sa Android', array_column(self::pairs('tl-PH', $file), 1, 0)[$key], $key);
        }
        $this->assertStringContainsString("Time in with the Radiance POS app for Android when it's ready", array_column(self::pairs('en-US', 'rpos_clock'), 1, 0)['rpos_clock_paused']);
        // the tutorial's step and what Sinag says in its next recording are the same (tools/tutorials/clips/profile.cjs)
        $clip = (string) file_get_contents(__DIR__ . '/../tools/tutorials/clips/profile.cjs');
        foreach (['en-US', 'tl-PH'] as $code) {
            $steps = explode('|', array_column(self::pairs($code, 'rpos_tutorials'), 1, 0)['rpos_tutorial_profile_steps']);
            $this->assertStringContainsString('Radiance POS app', $steps[3], $code);
            $this->assertStringContainsString((string) preg_replace('/^(My phone|Sa bahaging Ang phone ko)/', '', $steps[3]), strip_tags($clip), $code);
        }
    }
}

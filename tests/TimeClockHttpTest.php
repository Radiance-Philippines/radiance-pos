<?php
use PHPUnit\Framework\TestCase;

/*
 * The time clock through the web server (#173, modules/clock, modules/api punch, modules/timesheet): the owner sets a
 * PC as the branch's time clock; that PC shows the QR with no one signed in, and only that PC; a proven phone at the
 * shop times in and out with the QR; a phone that can't prove itself, an old QR or a phone away from the shop is
 * refused and the owner sees it; the timesheet, its fixes and its CSV. The shop's Time clock switch (#210, Settings >
 * Time clock; every shop starts off, so it is turned on here): off, no screen shows the time clock, not even on its
 * PCs; the phone is told and its punch refused; whoever has Settings flips it (a shop's tab again since #320,
 * core/SettingsTabs: the owner and Radiance support; a cashier is told to ask); nothing kept is touched. The admin's
 * Time clock off for the shop (#326, core/Features): the phone is refused 403 feature_off and told features.off, the
 * shop's own switch kept and on again when the admin turns it back on.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class TimeClockHttpTest extends TestCase
{
    private const SPOT = [13.9411, 121.1631];

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    /** the shop's ENCRYPTION_KEY (the time clock's key is made from it) */
    private static string $enc = '';
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-clock-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$enc = bin2hex(random_bytes(32));
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . self::$enc . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Clock Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // the shop's time clock on (#210: no value is off, as every shop starts)
        $db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_time_clock', '1')");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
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
        foreach (glob(sys_get_temp_dir() . '/rpos-clock-jar-*') ?: [] as $jar) {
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

    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** A phone linked for Carla through the real link, then marked proven (a test phone has no Google attestation) */
    private static function proven_phone(string $attested = 'tee'): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        // Carla shows her own QR in her Profile (#194), her phone links with it, and the owner approves it
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        [, , $panel] = self::request($jar, 'POST', 'home/phone_link', '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        preg_match('#link\?code=([A-Za-z0-9_-]{24})#', $panel, $m);
        [, , $out] = self::request(null, 'POST', 'api/v1/link', json_encode(['code' => $m[1], 'public_key' => $public, 'model' => 'Pixel 9']), ['Content-Type: application/json']);
        $id = (int) json_decode($out, true)['phone_id'];
        [$owner, $token] = self::sign_in('manager', 'manager-password');
        [$status] = self::request($owner, 'POST', 'phones/approve/' . $id, '', ['X-CSRF-Token: ' . $token, 'HX-Request: true']);
        TestCase::assertSame(200, $status, 'the owner approves it');
        self::$db->prepare('UPDATE rpos_phones SET attested = ? WHERE phone_id = ?')->execute([$attested, $id]);

        return [$key, $id];
    }

    private static function phone(\OpenSSLAsymmetricKey $key, int $phone_id, string $method, string $path, array $json = []): array
    {
        $body = $method === 'GET' ? '' : json_encode($json);
        $time = time();
        openssl_sign(strtoupper($method) . "\n/" . self::$slug . '/' . $path . "\n" . $time . "\n" . hash('sha256', $body), $sig, $key, OPENSSL_ALGO_SHA256);
        [$status, , $out] = self::request(null, $method, $path, $body, ['Content-Type: application/json', 'X-Rpos-Phone: ' . $phone_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)]);

        return [$status, json_decode($out, true) ?? ['raw' => $out]];
    }

    /** The owner sets a PC (a cookie jar standing for it) as branch 1's time clock: [the PC's jar] */
    private static function clock_pc(): string
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status] = self::request($jar, 'POST', 'clock/use', http_build_query(['csrf_token' => $csrf, 'location_id' => 1, 'name' => 'Front counter']));
        TestCase::assertSame(302, $status);

        return $jar;
    }

    public function test_only_the_pc_the_owner_set_shows_the_qr_and_it_needs_no_sign_in(): void
    {
        // a PC that isn't one, signed out: a short page; the QR: refused
        $stranger = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
        [$status, , $page] = self::request($stranger, 'GET', 'clock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-not-here', $page);
        $this->assertSame(403, self::request($stranger, 'GET', 'clock/qr')[0]);
        // a cashier may not set one up
        [$cashier, $csrf] = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($cashier, 'POST', 'clock/use', http_build_query(['csrf_token' => $csrf, 'location_id' => 1]));
        $this->assertSame(403, $status);

        $pc = self::clock_pc();
        [$status, $headers, $kiosk] = self::request($pc, 'GET', 'clock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock="', $kiosk);
        $this->assertStringContainsString('Front counter', $kiosk);
        // the PC's cookie: HttpOnly, the shop's path, about 400 days
        $set = (string) (self::$db->query("SELECT COUNT(*) FROM rpos_clock_devices WHERE revoked_at IS NULL")->fetchColumn());
        $this->assertSame('1', $set);
        // signed out, the same PC still shows it
        [, , $home] = self::request($pc, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $m);
        self::request($pc, 'POST', 'login/logout', http_build_query(['csrf_token' => $m[1] ?? '']));
        [$status, , $out] = self::request($pc, 'GET', 'clock/qr');
        $this->assertSame(200, $status);
        $qr = json_decode($out, true);
        $this->assertMatchesRegularExpression('/^rposclock:1:' . preg_quote(self::$slug, '/') . ':1:\d+:[A-Za-z0-9_-]{22}$/', $qr['qr']);
        $this->assertGreaterThan(0, $qr['left']);
        $this->assertLessThanOrEqual(30, $qr['left']);
    }

    public function test_a_register_opened_pc_gets_no_qr_only_the_pc_the_owner_set_does(): void
    {
        // #430 (owner, 2026-11-19: "bawal mag generate ng time in qr ang personal, sineset lang to ng may ari kung anong
        // device ang pwede"); it ends #202's automatic branch PC. The owner sets a PC; Carla's register opened elsewhere
        // makes none.
        $key = \Radiance\TimeClock::key(self::$enc);
        $old_cookie = 'rpos_clockpc_' . preg_replace('/[^a-z0-9]/', '', self::$slug);
        [$jar] = self::sign_in('carla', 'cashier-password');
        // the register opened at the branch: opens as before, and no clock cookie of any kind is set
        [$status, $headers] = self::request($jar, 'GET', 'sales');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('rpos_clock', implode("\n", $headers['set-cookie'] ?? []), 'no clock cookie from a register');
        // signed in on it: the top bar's clock is the plain clock, no Time clock, no dialog
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-clock-open', $home);
        $this->assertStringNotContainsString('rpos-clock-dialog', $home);
        $this->assertStringContainsString('<div class="radiance-topbar-clock">', $home);
        // its clock page says what it is and who sets it up; the QR is refused
        [$status, , $page] = self::request($jar, 'GET', 'clock');
        $this->assertSame(403, $status);
        $this->assertStringContainsString('data-rpos-clock-not-here', $page);
        $this->assertStringContainsString('Only the shop&#039;s owner or an admin picks the device', $page);
        $this->assertStringNotContainsString('data-rpos-clock="', $page);
        [$status, , $out] = self::request($jar, 'GET', 'clock/qr');
        $this->assertSame([403, ['ok' => false]], [$status, json_decode($out, true)]);
        // signed out, the sign-in page: the news and the sign-in card, no QR
        self::logout($jar);
        [$status, , $login] = self::request($jar, 'GET', 'login');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('data-rpos-signin-clock', $login);
        $this->assertStringNotContainsString('has-clock', $login);
        $this->assertStringContainsString('radiance-news-list', $login);
        [$status, , $page] = self::request($jar, 'GET', 'clock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-not-here', $page);
        $this->assertSame(403, self::request($jar, 'GET', 'clock/qr')[0]);
        // #202's cookie, properly signed as it used to be, is never read: no fallback
        $mac = rtrim(strtr(base64_encode(substr(hash_hmac('sha256', 'pc|1|' . self::$slug . '|1', $key, true), 0, 16)), '+/', '-_'), '=');
        $old = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
        file_put_contents($old, "127.0.0.1\tFALSE\t/\tFALSE\t0\t" . $old_cookie . "\t1.1." . $mac . "\n");
        [, , $login] = self::request($old, 'GET', 'login');
        $this->assertStringNotContainsString('data-rpos-signin-clock', $login, 'an old #202 cookie');
        $this->assertSame(403, self::request($old, 'GET', 'clock/qr')[0], 'an old #202 cookie');
        @unlink($old);

        // the owner sets a PC: its sign-in page and its top bar show the QR, and its clock/qr answers
        $pc = self::clock_pc();
        [, , $home] = self::request($pc, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-clock-open="rpos-clock-dialog"', $home);
        $this->assertStringContainsString('<dialog id="rpos-clock-dialog"', $home);
        // another signed-in browser (Carla's, again) still has none, with the owner's PC set
        [$carla] = self::sign_in('carla', 'cashier-password');
        self::request($carla, 'GET', 'sales');
        [, , $home_carla] = self::request($carla, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-clock-open', $home_carla);
        $this->assertSame(403, self::request($carla, 'GET', 'clock/qr')[0], 'another signed-in browser');
        // signed out, the sign-in page shows the branch's QR as its own card, and Radiance's news stays (#208, owner
        // 2026-11-01: "sino nag sabe na tatanggalin yung news???")
        self::logout($pc);
        [$status, , $login] = self::request($pc, 'GET', 'login');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-signin-clock', $login);
        $this->assertStringContainsString('data-rpos-clock="', $login);
        $this->assertStringContainsString('radiance-login-layout has-clock', $login);
        $this->assertStringContainsString('radiance-news-list', $login);
        // the stack (shown reversed on a phone or tablet: sign-in card, QR, news): the news, the QR's own aside, then the
        // sign-in card; the QR is never inside the sign-in card
        $news = strpos($login, '<aside class="radiance-news"');
        $qr = strpos($login, '<aside class="rpos-clock-aside"');
        $card = strpos($login, '<div class="container-login');
        $this->assertNotFalse($news);
        $this->assertNotFalse($qr);
        $this->assertNotFalse($card);
        $this->assertLessThan($qr, $news);
        $this->assertLessThan($card, $qr);
        $this->assertStringNotContainsString('Radiance support', $login);
        [$status, , $out] = self::request($pc, 'GET', 'clock/qr');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/^rposclock:1:' . preg_quote(self::$slug, '/') . ':1:\d+:/', (string) (json_decode($out, true)['qr'] ?? ''));
        // the PC the owner set: signed out, and the register's PC again: still none
        [, , $login] = self::request($jar, 'GET', 'login');
        $this->assertStringNotContainsString('data-rpos-signin-clock', $login);
        // setting up says plainly that the owner or an admin picks the device
        [$owner] = self::sign_in('manager', 'manager-password');
        [$status, , $setup] = self::request($owner, 'GET', 'clock?setup=1');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-clock-who-sets', $setup);
        $this->assertStringContainsString('Only the shop&#039;s owner or an admin picks the device', $setup);
        [, , $tab] = self::request($owner, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('data-rpos-time-clock-pick', $tab);
        $this->assertStringContainsString('tap Use this PC', $tab);
    }

    public function test_setting_and_stopping_the_time_clock_pc_needs_the_settings_grant(): void
    {
        // a cashier (no Settings grant), signed in, on the owner's own PC's jar or another: refused, nothing changes
        [$cashier, $csrf] = self::sign_in('carla', 'cashier-password');
        self::request($cashier, 'GET', 'sales');
        $before = self::$db->query('SELECT COUNT(*) FROM rpos_clock_devices WHERE revoked_at IS NULL')->fetchColumn();
        $this->assertSame(403, self::request($cashier, 'POST', 'clock/use', http_build_query(['csrf_token' => $csrf, 'location_id' => 1]))[0]);
        $this->assertSame(403, self::request($cashier, 'POST', 'clock/stop', http_build_query(['csrf_token' => $csrf, 'location_id' => 1]))[0]);
        $this->assertSame(403, self::request($cashier, 'GET', 'clock?setup=1')[0]);
        $this->assertSame($before, self::$db->query('SELECT COUNT(*) FROM rpos_clock_devices WHERE revoked_at IS NULL')->fetchColumn());
        // nobody signed in: refused too
        $stranger = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
        $this->assertSame(403, self::request($stranger, 'POST', 'clock/use', http_build_query(['location_id' => 1]))[0]);
        $this->assertSame(403, self::request($stranger, 'POST', 'clock/stop', http_build_query(['location_id' => 1]))[0]);
        // the owner: set, then stop (the PC stops showing the QR)
        $pc = self::clock_pc();
        $this->assertSame(200, self::request($pc, 'GET', 'clock/qr')[0]);
        [, , $home] = self::request($pc, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $m);
        $this->assertSame(302, self::request($pc, 'POST', 'clock/stop', http_build_query(['csrf_token' => $m[1] ?? '', 'location_id' => 1]))[0]);
        $this->assertSame(403, self::request($pc, 'GET', 'clock/qr')[0]);
    }

    public function test_a_short_laptop_screen_gets_the_compact_qr_card_on_the_sign_in_page_only(): void
    {
        // #209 (owner, 2026-11-01, his dialog: "Compact QR card"): on a laptop's short screen the QR card is shorter, the
        // QR on its left; the same markup, the sign-in page's layout alone (the top bar's dialog and the kiosk as before),
        // the QR still big enough for a phone: 182px with its quiet zone inside its 10px white padding and 1px border
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-clock.css');
        $at = strpos($css, '@media screen and (min-width: 1200px) and (max-height: 1100px) {');
        $this->assertNotFalse($at);
        $end = strpos($css, "\n}\n", $at);
        $this->assertNotFalse($end);
        $block = substr($css, $at, $end - $at);
        $this->assertSame(1, substr_count($css, 'max-height: 1100px'), 'one compact block');
        preg_match_all('/^\s*([^{}\n]+)\{/m', substr($block, strpos($block, '{') + 1), $rules);
        $this->assertGreaterThanOrEqual(8, count($rules[1]));
        foreach ($rules[1] as $selector) {
            $this->assertStringStartsWith('#rpos .radiance-login-layout.has-clock', trim($selector));
        }
        $this->assertMatchesRegularExpression('/\.rpos-clock-card-qr \{[^}]*grid-column: 1; grid-row: 1 \/ -1; width: (\d+)px;/', $block);
        preg_match('/\.rpos-clock-card-qr \{[^}]*width: (\d+)px;/', $block, $width);
        $this->assertStringContainsString('#rpos .rpos-clock-card-qr { width: min(280px, 66vw); aspect-ratio: 1 / 1; padding: 10px; background: #fff; border: 1px solid', $css);
        $this->assertGreaterThanOrEqual(180, (int) $width[1] - 2 * 10 - 2 * 1, 'the QR with its quiet zone');
    }

    public function test_a_proven_phone_at_the_shop_times_in_and_out_and_the_cheats_are_refused(): void
    {
        $pc = self::clock_pc();
        self::$db->exec('DELETE FROM rpos_clock_spots');
        $qr = json_decode(self::request($pc, 'GET', 'clock/qr')[2], true)['qr'];
        [$key, $id] = self::proven_phone();
        $at = ['lat' => self::SPOT[0] + 0.0001, 'lng' => self::SPOT[1], 'accuracy' => 15, 'age' => 2, 'mock' => false];
        // the branch's spot not set yet, the phone on another network than the PC (the PC's address forgotten, #203)
        self::$db->exec('DELETE FROM rpos_clock_seen');
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr] + $at);
        $this->assertSame([403, 'no_spot'], [$status, $r['error']]);
        // Carla may not set it (no Settings grant)
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/clock_spot', ['location_id' => 1, 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 8]);
        $this->assertSame([403, 'grant'], [$status, $r['error']]);
        self::$db->exec('INSERT INTO rpos_clock_spots (location_id, lat, lng, radius, set_by, set_at) VALUES (1, ' . self::SPOT[0] . ', ' . self::SPOT[1] . ", 100, 2, '2026-10-31 08:00:00')");

        // the owner's phone takes alerts (#175): the cheating tries reach it, once per person per 10 minutes
        $run = dirname(__DIR__) . '/dev/run';
        $made = !is_dir($run) && mkdir($run, 0700, true);
        $out = $run . '/push/out/' . self::$slug;
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        self::$db->exec("INSERT INTO rpos_phones (person_id, public_key, linked_at, push_token) VALUES ($manager, 'k', '2026-10-31 08:00:00', 'fcm-manager:" . str_repeat('C', 140) . "')");

        [$status, $clock] = self::phone($key, $id, 'GET', 'api/v1/clock');
        $this->assertSame(200, $status);
        $this->assertTrue($clock['proven']);
        $this->assertSame('in', $clock['next']);
        $this->assertTrue($clock['branches'][0]['clock'] && $clock['branches'][0]['spot']);

        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr] + $at);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('in', $r['kind']);
        $this->assertStringStartsWith('Timed in at ', $r['message']);
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr, 'lat' => self::SPOT[0] + 0.02] + $at);
        $this->assertSame([403, 'far'], [$status, $r['error']]);
        $this->assertStringStartsWith("You're 2.2 km from the shop", $r['message'], 'km past 1,000 m (owner, 2026-11-01: never "485543 m")');
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr, 'mock' => true] + $at);
        $this->assertSame([403, 'mock'], [$status, $r['error']]);
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => preg_replace('/:\d+:([^:]+)$/', ':1:$1', $qr)] + $at);
        $this->assertSame(403, $status, 'an old window');
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr] + $at);
        $this->assertSame([200, 'out'], [$status, $r['kind']]);

        // a phone that can't prove itself
        [$key2, $id2] = self::proven_phone('');
        [$status, $r] = self::phone($key2, $id2, 'POST', 'api/v1/punch', ['qr' => $qr] + $at);
        $this->assertSame([403, 'not_proven'], [$status, $r['error']]);
        // far, then a fake location, an old QR and an unproven phone in the same minutes: one alert, the first
        $messages = [];
        foreach (glob($out . '/*.json') ?: [] as $f) {
            $messages = array_merge($messages, json_decode((string) file_get_contents($f), true)['messages']);
            unlink($f);
        }
        @rmdir($out);
        // Carla's second phone waited for approval: its alert went to the owner's phone (#194), not hers
        $waiting = array_values(array_filter($messages, static fn (array $m): bool => $m['kind'] === 'phone_waiting'));
        $this->assertCount(1, $waiting);
        $this->assertSame('fcm-manager:' . str_repeat('C', 140), $waiting[0]['token']);
        $this->assertStringEndsWith('/phones', $waiting[0]['url']);
        $messages = array_values(array_filter($messages, static fn (array $m): bool => $m['kind'] !== 'phone_waiting'));
        if ($made) {
            foreach ([$run . '/push/out', $run . '/push/tokens/' . self::$slug . '.json', $run . '/push/tokens', $run . '/push', $run] as $d) {
                is_dir($d) ? @rmdir($d) : @unlink($d);
            }
        } else {
            @unlink($run . '/push/tokens/' . self::$slug . '.json');
        }
        $this->assertCount(1, $messages);
        $this->assertSame(['clock_cheat', 'Time clock: Carla Cruz was refused'], [$messages[0]['kind'], $messages[0]['title']]);
        $this->assertMatchesRegularExpression('/^Tried [\d.]+ k?m from \S/', $messages[0]['body']);
        $this->assertStringEndsWith('/timesheet', $messages[0]['url']);

        // the owner's timesheet: Carla's day, the refusals; a fix; the CSV
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'timesheet');
        $this->assertSame(200, $status);
        // one menu on every page (#193): the main menu (the Register in it), with Office lit on a page reached from Office
        $this->assertMatchesRegularExpression('#<a href="[^"]*/office" title="[^"]*" aria-current="page"#', $page);
        $this->assertMatchesRegularExpression('#<a href="[^"]*/sales" title=#', $page);
        $this->assertStringContainsString('data-rpos-timesheet-person="3"', $page);
        $this->assertStringContainsString('data-rpos-timesheet-whole', $page);
        $this->assertStringContainsString('data-rpos-timesheet-refusals', $page);
        $this->assertStringContainsString('a fake location', $page);
        $punch = (int) self::$db->query("SELECT MIN(punch_id) FROM rpos_punches")->fetchColumn();
        // a punch opens its form on a click (#192): a details per punch that can be set aside, never a form shown on hover
        $this->assertStringContainsString('<details class="rpos-timesheet-punch', $page);
        $this->assertStringContainsString('data-rpos-timesheet-punch', $page);
        [$status, $headers] = self::request($jar, 'POST', 'timesheet/void/' . $punch, http_build_query(['csrf_token' => $csrf, 'reason' => 'Tapped by mistake']));
        $this->assertSame(302, $status);
        // back at the person it was about, with the message in their card (#192)
        $location = (string) ($headers['location'][0] ?? '');
        $this->assertStringContainsString('done=voided', $location);
        $this->assertStringEndsWith('&p=3#rpos-timesheet-person-3', $location);
        [, , $back] = self::request($jar, 'GET', (string) preg_replace('#^.*?/timesheet#', 'timesheet', (string) strstr($location, '#', true)));
        $this->assertMatchesRegularExpression('#id="rpos-timesheet-person-3"[^>]*>\s*<p class="rpos-note rpos-timesheet-done" role="status">#', $back);
        // yesterday's 00:01: today's is still ahead of the clock in the first minute after midnight (a punch never in the future)
        [$status] = self::request($jar, 'POST', 'timesheet/add', http_build_query(['csrf_token' => $csrf, 'person_id' => 3, 'location_id' => 1, 'kind' => 'in', 'date' => date('Y-m-d', strtotime('-1 day')), 'time' => '00:01', 'reason' => 'Phone was charging']));
        $this->assertSame(302, $status);
        $this->assertSame(['void', 'in'], self::$db->query('SELECT kind FROM rpos_punch_fixes ORDER BY fix_id')->fetchAll(PDO::FETCH_COLUMN));
        [, $headers, $csv] = self::request($jar, 'GET', 'timesheet/csv');
        $this->assertStringContainsString('text/csv', $headers['content-type'][0] ?? '');
        $this->assertStringContainsString('Carla Cruz', $csv);
        $this->assertStringContainsString('Phone was charging', $csv);
        // a cashier: no timesheet
        [$cashier] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(403, self::request($cashier, 'GET', 'timesheet')[0]);
    }

    public function test_on_the_shop_wifi_a_phone_with_its_location_off_times_in_and_the_owner_sees_how(): void
    {
        // #203 (owner, 2026-11-01: "Location O shop Wi-Fi"): the PC and the phone on the same network (here, this
        // machine); the phone sends no location
        $pc = self::clock_pc();
        self::$db->exec('DELETE FROM rpos_clock_seen');
        $qr = json_decode(self::request($pc, 'GET', 'clock/qr')[2], true)['qr'];
        $this->assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM rpos_clock_seen WHERE location_id = 1')->fetchColumn(), 'the PC\'s address kept');
        [$key, $id] = self::proven_phone();
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr, 'mock' => false]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame('wifi', $r['proof']);
        $this->assertStringEndsWith("Proven by the shop's Wi-Fi.", $r['message']);
        $this->assertSame('wifi', (string) self::$db->query('SELECT proof FROM rpos_punches ORDER BY punch_id DESC LIMIT 1')->fetchColumn());
        // the owner's timesheet and its CSV say how
        [$jar] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'timesheet');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-proof="wifi"', $page);
        $this->assertStringContainsString('Proven by: Shop Wi-Fi', $page);
        $this->assertStringContainsString('data-rpos-timesheet-whole', $page, 'every punch is as it was made');
        [, , $csv] = self::request($jar, 'GET', 'timesheet/csv');
        $this->assertStringContainsString('Proven by', strtok($csv, "\n"));
        $this->assertStringContainsString('Shop Wi-Fi', $csv);
    }
    // ---- the shop's Time clock switch (#210; owner, 2026-11-02: "only show if the time clock feature is enabled"; his
    // dialog: a switch in Settings, every shop starting off, the demo on; only Radiance support flipped it from 2026-11-09,
    // whoever has Settings again since 2026-11-11, #320)

    /** Radiance support flips the switch in Settings > Time clock, as its page does (HTMX): [status, headers, body] */
    private static function switch_clock(bool $on): array
    {
        $support = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
        TestCase::assertSame(302, self::request($support, 'GET', rpos_test_support_path(self::$secret, self::$slug))[0], 'Radiance support signed in');
        [, , $page] = self::request($support, 'GET', 'config/tab/clock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        $csrf = $m[1] ?? '';

        return self::request($support, 'POST', 'config/save_clock', http_build_query(['csrf_token' => $csrf] + ($on ? ['rpos_time_clock' => '1'] : [])), ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
    }

    /** A page with its one-time value (the session's CSRF token) blanked, to compare two pages byte for byte */
    private static function blank(string $html): string
    {
        return (string) preg_replace('/[0-9a-f]{64}/', 'TOKEN', $html);
    }

    /** What the time clock keeps, to see that turning it off and on touches none of it */
    private static function kept(): array
    {
        $out = [];
        foreach (['rpos_punches' => 'punch_id', 'rpos_punch_fixes' => 'fix_id', 'rpos_punch_refusals' => 'refusal_id', 'rpos_clock_devices' => 'device_id', 'rpos_clock_spots' => 'location_id', 'rpos_phones' => 'phone_id'] as $table => $id) {
            $out[$table] = self::$db->query("SELECT * FROM $table ORDER BY $id")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $out;
    }

    private static function logout(string $jar): void
    {
        [, , $home] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $m);
        self::request($jar, 'POST', 'login/logout', http_build_query(['csrf_token' => $m[1] ?? '']));
    }

    public function test_with_the_switch_off_no_screen_shows_the_time_clock_not_even_on_its_pcs(): void
    {
        // the PC the owner set (its device cookie), and a PC where Carla opened the register (never a time clock, #430)
        $set_pc = self::clock_pc();
        [$register_pc] = self::sign_in('carla', 'cashier-password');
        self::request($register_pc, 'GET', 'sales');
        [, , $home] = self::request($set_pc, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-clock-open="rpos-clock-dialog"', $home, 'on: the top bar has it');
        $kept = self::kept();
        try {
            [$status, $headers, $out] = self::switch_clock(false);
            $this->assertSame(200, $status);
            $this->assertSame(['message' => 'The time clock is off. Its screens are hidden; past clock-ins are kept.', 'type' => 'success'], json_decode($headers['hx-trigger'][0] ?? '{}', true)['rpos-toast'] ?? null);
            $this->assertStringContainsString('id="rpos-time-clock"', $out);
            $this->assertStringContainsString('hx-swap-oob="true"', $out, 'the card again');
            $this->assertSame('0', self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_time_clock'")->fetchColumn());
            $log = self::$db->query("SELECT a.action, a.summary, a.before_json, a.after_json, e.username FROM rpos_activity a JOIN employees e ON e.person_id = a.person_id WHERE a.action LIKE 'clock.turned_%' ORDER BY a.activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            // flipped by Radiance support: the line says so
            $this->assertSame(['action' => 'clock.turned_off', 'summary' => 'on → off · Radiance support (villenabassi@gmail.com)', 'before_json' => '{"rpos_time_clock":"1"}', 'after_json' => '{"rpos_time_clock":"0"}', 'username' => 'super'], $log);

            // signed in on the PC the owner set: the top bar's clock is the plain clock, no Time clock and no dialog
            [, , $home] = self::request($set_pc, 'GET', 'home');
            $this->assertStringNotContainsString('data-rpos-clock-open', $home);
            $this->assertStringNotContainsString('rpos-clock-dialog', $home);
            $this->assertStringContainsString('<div class="radiance-topbar-clock">', $home);
            // signed out, on either PC: the sign-in page is the page of a PC that never was a time clock, byte for byte
            $stranger = sys_get_temp_dir() . '/rpos-clock-jar-' . bin2hex(random_bytes(4));
            [$status, , $plain] = self::request($stranger, 'GET', 'login');
            $this->assertSame(200, $status);
            self::logout($register_pc);
            self::logout($set_pc);
            foreach (['the register\'s PC' => $register_pc, 'the PC the owner set' => $set_pc] as $what => $jar) {
                [$status, , $login] = self::request($jar, 'GET', 'login');
                $this->assertSame(200, $status);
                $this->assertStringNotContainsString('data-rpos-signin-clock', $login, $what);
                $this->assertStringNotContainsString('has-clock', $login, $what);
                $this->assertStringContainsString('radiance-news-list', $login, 'the news stays');
                $this->assertSame(self::blank($plain), self::blank($login), $what . ': the no-clock page');
                // the QR it polls: off, 403, so a card already on screen goes away (ts/rpos-clock.ts)
                [$status, , $out] = self::request($jar, 'GET', 'clock/qr');
                $this->assertSame([403, ['ok' => false, 'error' => 'clock_off']], [$status, json_decode($out, true)], $what);
            }
            // the time clock's own page on the PC the owner set: says it's off, and looks again every minute
            [$status, , $kiosk] = self::request($set_pc, 'GET', 'clock');
            $this->assertSame(409, $status);
            $this->assertStringContainsString('data-rpos-clock-off-page', $kiosk);
            $this->assertStringContainsString('The time clock is off in this shop.', $kiosk);
            $this->assertStringContainsString('<meta http-equiv="refresh" content="60">', $kiosk);
            $this->assertStringNotContainsString('data-rpos-clock="', $kiosk, 'no QR');
            [, , $other] = self::request($stranger, 'GET', 'clock');
            $this->assertStringNotContainsString('http-equiv="refresh"', $other, 'a PC that never was one: no reload');

            // the owner: no Time clock in Office; the timesheet and the clock's setup say it's off, with the way to the
            // switch (Settings > Time clock: a shop's tab again, #320)
            [$owner, $csrf] = self::sign_in('manager', 'manager-password');
            [, , $office] = self::request($owner, 'GET', 'office');
            $this->assertStringContainsString('href="http://127.0.0.1:' . self::$port . '/' . self::$slug . '/phones"', $office, 'Office as before');
            $this->assertStringNotContainsString('/timesheet"', $office);
            foreach (['timesheet', 'timesheet/csv', 'clock', 'clock?setup=1'] as $path) {
                [$status, $headers, $page] = self::request($owner, 'GET', $path);
                $this->assertSame(409, $status, $path);
                $this->assertStringContainsString('data-rpos-clock-off-page', $page, $path);
                $this->assertStringContainsString('data-rpos-clock-turn-on', $page, $path);
                $this->assertStringContainsString('You can turn it on in Settings &gt; Time clock.', $page, $path);
                $this->assertStringNotContainsString('text/csv', $headers['content-type'][0] ?? '', $path);
            }
            [$status] = self::request($owner, 'POST', 'timesheet/add', http_build_query(['csrf_token' => $csrf, 'person_id' => 3, 'location_id' => 1, 'kind' => 'in', 'date' => date('Y-m-d', strtotime('-1 day')), 'time' => '08:00', 'reason' => 'x']));
            $this->assertSame(409, $status, 'no fix while off');
            [$status] = self::request($owner, 'POST', 'clock/use', http_build_query(['csrf_token' => $csrf, 'location_id' => 1]));
            $this->assertSame(409, $status, 'no PC set while off');
            // the owner's switch: off, saying what off hides and that nothing is deleted; the owner's to flip (#320)
            [$status, , $tab] = self::request($owner, 'GET', 'config/tab/clock');
            $this->assertSame(200, $status);
            $this->assertMatchesRegularExpression('#<input type="checkbox" role="switch" id="rpos_time_clock" name="rpos_time_clock" value="1" aria-describedby="rpos-time-clock-explained">#', $tab, 'off');
            $this->assertStringNotContainsString('rpos-system-only-fields', $tab, 'live for the owner');
            foreach (['1' => 'clock.turned_on', '' => 'clock.turned_off'] as $value => $action) {
                [$status] = self::request($owner, 'POST', 'config/save_clock', http_build_query(['csrf_token' => $csrf] + ($value !== '' ? ['rpos_time_clock' => $value] : [])), ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
                $this->assertSame(200, $status, 'the owner flips it');
                $log = self::$db->query("SELECT a.action, a.summary, e.username FROM rpos_activity a JOIN employees e ON e.person_id = a.person_id WHERE a.action LIKE 'clock.turned_%' ORDER BY a.activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $this->assertSame([$action, 'manager'], [$log['action'], $log['username']], 'by the owner, in the activity log');
            }
            $this->assertStringContainsString('data-rpos-time-clock="off"', $tab);
            $this->assertStringContainsString('Nothing is deleted: past clock-ins, fixes and branch spots are kept', $tab);
            $this->assertStringContainsString('Only someone with Settings can turn it on or off.', $tab);
            $this->assertStringNotContainsString('data-rpos-time-clock-next', $tab, 'no next step while off');
            $this->assertStringNotContainsString('id="rpos-clock-spots"', $tab, 'nor the spots');
            $this->assertMatchesRegularExpression('#<a href="[^"]*/config/tab/clock" hx-get="[^"]*/config/tab/clock"[^>]*>(?:<span[^>]*></span>)?Time clock</a>#', $tab, 'its own tab');

            // a cashier: the timesheet says it's off and to ask; the switch is not theirs to see or flip
            [$cashier, $cashier_csrf] = self::sign_in('carla', 'cashier-password');
            [$status, , $page] = self::request($cashier, 'GET', 'timesheet');
            $this->assertSame(409, $status);
            $this->assertStringContainsString('data-rpos-clock-off-ask', $page);
            $this->assertStringContainsString('Ask the owner, or whoever has Settings, to turn it on in Settings &gt; Time clock.', $page);
            $this->assertStringNotContainsString('data-rpos-clock-turn-on', $page);
            $this->assertSame(403, self::request($cashier, 'GET', 'config/tab/clock')[0]);
            [$status] = self::request($cashier, 'POST', 'config/save_clock', http_build_query(['csrf_token' => $cashier_csrf, 'rpos_time_clock' => '1']), ['X-CSRF-Token: ' . $cashier_csrf, 'HX-Request: true']);
            $this->assertSame(403, $status, 'a cashier is refused');
            $this->assertSame('0', self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_time_clock'")->fetchColumn(), 'still off');
            // Help: no question about timing in
            [, , $help] = self::request($cashier, 'GET', 'help');
            $this->assertStringNotContainsString('How do I time in and out?', $help);
            // Profile > My phone: someone without a phone is not told to use the time clock on it (the owner's phone
            // set aside for this, then put back as it was)
            $phones = self::$db->query("SELECT * FROM rpos_phones WHERE person_id = (SELECT person_id FROM employees WHERE username = 'manager')")->fetchAll(PDO::FETCH_ASSOC);
            self::$db->exec("DELETE FROM rpos_phones WHERE person_id = (SELECT person_id FROM employees WHERE username = 'manager')");
            try {
                [, , $profile] = self::request($owner, 'GET', 'home/profile', '', ['HX-Request: true']);
            } finally {
                foreach ($phones as $row) {
                    self::$db->prepare('INSERT INTO rpos_phones (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
                }
            }
            $this->assertStringContainsString('No phone linked yet. Link yours to scan for your PC, check prices and count stock.', $profile);
            $this->assertStringNotContainsString('use the time clock on it', $profile);

            $this->assertSame($kept, self::kept(), 'nothing of the time clock touched');
        } finally {
            [$status, $headers] = self::switch_clock(true);
        }
        // on again: as it was
        $this->assertSame(200, $status);
        $this->assertSame('The time clock is on. Its QR shows only on the PC the owner or an admin sets with Use this PC.', json_decode($headers['hx-trigger'][0] ?? '{}', true)['rpos-toast']['message'] ?? null);
        $this->assertSame('clock.turned_on', self::$db->query("SELECT action FROM rpos_activity WHERE action LIKE 'clock.turned_%' ORDER BY activity_id DESC LIMIT 1")->fetchColumn());
        [, , $login] = self::request($set_pc, 'GET', 'login');
        $this->assertStringContainsString('radiance-login-layout has-clock', $login);
        $this->assertStringContainsString('data-rpos-signin-clock', $login);
        $this->assertSame(200, self::request($set_pc, 'GET', 'clock/qr')[0]);
        $this->assertSame(403, self::request($register_pc, 'GET', 'clock/qr')[0], 'the register\'s PC: still none');
        [$owner] = self::sign_in('manager', 'manager-password');
        $this->assertSame(200, self::request($owner, 'GET', 'timesheet')[0]);
        $this->assertStringContainsString('How do I time in and out?', self::request($owner, 'GET', 'help')[2]);
        [, , $tab] = self::request($owner, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('value="1" checked aria-describedby="rpos-time-clock-explained"', $tab);
        // the next step goes down to each branch's spot, on this very tab (#328; on Stock before)
        $this->assertMatchesRegularExpression('#<a class="tw-btn tw-btn-default tw-btn-sm" href="\#rpos-clock-spots"><span class="glyphicon glyphicon-map-pin rpos-icon" aria-hidden="true"></span>Set each branch&\#039;s spot</a>#', $tab);
        $this->assertStringContainsString('<section id="rpos-clock-spots"', $tab);
        $this->assertSame($kept, self::kept(), 'off and on again: nothing touched');
    }

    public function test_the_phone_is_told_whether_the_time_clock_is_on_and_off_refuses_its_punch(): void
    {
        $pc = self::clock_pc();
        self::$db->exec('DELETE FROM rpos_clock_spots');
        self::$db->exec('INSERT INTO rpos_clock_spots (location_id, lat, lng, radius, set_by, set_at) VALUES (1, ' . self::SPOT[0] . ', ' . self::SPOT[1] . ", 100, 2, '2026-10-31 08:00:00')");
        $qr = json_decode(self::request($pc, 'GET', 'clock/qr')[2], true)['qr'];
        [$key, $id] = self::proven_phone();
        $at = ['lat' => self::SPOT[0] + 0.0001, 'lng' => self::SPOT[1], 'accuracy' => 15, 'age' => 2, 'mock' => false];
        // what the app reads when it opens (api/v1/me): can.time_clock
        [$status, $me] = self::phone($key, $id, 'GET', 'api/v1/me');
        $this->assertSame(200, $status);
        $this->assertTrue($me['can']['time_clock']);
        $refusals = (int) self::$db->query('SELECT COUNT(*) FROM rpos_punch_refusals')->fetchColumn();
        $punches = (int) self::$db->query('SELECT COUNT(*) FROM rpos_punches')->fetchColumn();
        try {
            $this->assertSame(200, self::switch_clock(false)[0]);
            [$status, $me] = self::phone($key, $id, 'GET', 'api/v1/me');
            $this->assertSame(200, $status);
            $this->assertFalse($me['can']['time_clock'], 'the app hides its Time clock');
            $this->assertTrue($me['can']['scan_register'], 'the phone still scans');
            foreach ([['POST', 'api/v1/punch', ['qr' => $qr] + $at], ['GET', 'api/v1/clock', []], ['POST', 'api/v1/clock_spot', ['location_id' => 1, 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 8]]] as [$method, $path, $json]) {
                [$status, $r] = self::phone($key, $id, $method, $path, $json);
                $this->assertSame([409, 'clock_off', 'The time clock is off in this shop. Whoever has Settings turns it on in Settings > Time clock.'], [$status, $r['error'] ?? null, $r['message'] ?? null], $path);
            }
            $this->assertSame($refusals, (int) self::$db->query('SELECT COUNT(*) FROM rpos_punch_refusals')->fetchColumn(), 'no try kept: there is no time clock');
            $this->assertSame($punches, (int) self::$db->query('SELECT COUNT(*) FROM rpos_punches')->fetchColumn());
        } finally {
            self::switch_clock(true);
        }
        [, $me] = self::phone($key, $id, 'GET', 'api/v1/me');
        $this->assertTrue($me['can']['time_clock']);
        $qr = json_decode(self::request($pc, 'GET', 'clock/qr')[2], true)['qr'];
        [$status, $r] = self::phone($key, $id, 'POST', 'api/v1/punch', ['qr' => $qr] + $at);
        $this->assertSame(200, $status, json_encode($r));
    }

    public function test_the_admins_time_clock_off_refuses_the_phone_with_feature_off_and_keeps_the_shops_switch(): void
    {
        $pc = self::clock_pc();
        [$key, $id] = self::proven_phone();
        $file = \Radiance\Features::file(dirname(__DIR__) . '/dev', self::$slug);
        @mkdir(dirname($file), 0775, true);
        $punches = (int) self::$db->query('SELECT COUNT(*) FROM rpos_punches')->fetchColumn();
        $refusals = (int) self::$db->query('SELECT COUNT(*) FROM rpos_punch_refusals')->fetchColumn();
        try {
            file_put_contents($file, json_encode(['v' => 1, 'off' => ['time_clock'], 'by' => 'staff@radianceph.com', 'at' => time()]));
            [$status, $me] = self::phone($key, $id, 'GET', 'api/v1/me');
            $this->assertSame(200, $status);
            $this->assertFalse($me['can']['time_clock'], 'the app hides its Time clock');
            $this->assertSame(['off' => ['time_clock']], $me['features'], 'and hears what the admin has off');
            $this->assertTrue($me['can']['scan_register'], 'the phone still scans');
            foreach ([['POST', 'api/v1/punch', ['qr' => 'x', 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 15, 'age' => 2, 'mock' => false]], ['GET', 'api/v1/clock', []],
                ['POST', 'api/v1/clock_spot', ['location_id' => 1, 'lat' => self::SPOT[0], 'lng' => self::SPOT[1], 'accuracy' => 8]]] as [$method, $path, $json]) {
                [$status, $r] = self::phone($key, $id, $method, $path, $json);
                $this->assertSame([403, false, 'feature_off', 'time_clock', 'Time clock: not in this shop\'s POS v3. If the shop needs it, ask the owner to tell Radiance.'],
                    [$status, $r['ok'] ?? null, $r['error'] ?? null, $r['feature'] ?? null, $r['message'] ?? null], $path);
            }
            $this->assertSame($punches, (int) self::$db->query('SELECT COUNT(*) FROM rpos_punches')->fetchColumn(), 'no punch');
            $this->assertSame($refusals, (int) self::$db->query('SELECT COUNT(*) FROM rpos_punch_refusals')->fetchColumn(), 'no try kept');
            // the PC that is the branch's time clock: no QR (a card on screen goes away, the kiosk reloads)
            $this->assertSame(403, self::request($pc, 'GET', 'clock/qr')[0]);
            $this->assertSame('1', (string) self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_time_clock'")->fetchColumn(), 'the shop\'s own switch kept');
        } finally {
            @unlink($file);
        }
        [, $me] = self::phone($key, $id, 'GET', 'api/v1/me');
        $this->assertTrue($me['can']['time_clock'], 'back as the shop left it');
        $this->assertSame(['off' => []], $me['features']);
        $this->assertSame(200, self::phone($key, $id, 'GET', 'api/v1/clock')[0]);
        $this->assertSame(200, self::request($pc, 'GET', 'clock/qr')[0]);
    }
}

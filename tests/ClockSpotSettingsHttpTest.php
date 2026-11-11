<?php
use PHPUnit\Framework\TestCase;

/*
 * A branch's time clock spot set on the map in Settings > Time clock (#204; owner, 2026-11-01: "sa address and location
 * talaga tayo amg bebase???", his choice: the map here and a phone at the branch; on the Time clock tab since #328,
 * owner, 2026-11-12: "Move them to Time clock"), over HTTP on a throwaway shop under dev/tenants served by `php -S` with
 * dev/router.php:
 * - the owner (the Settings permission, not Radiance support) sees each branch's spot under the switch ("Not set yet"
 *   first) and its "Set on the map", live; the map's form in the slide-over;
 * - a save: the spot through TimeClock::set_spot, the radius kept within 30–1000 m, the activity log's clock.spot_set by
 *   the owner; the tab then shows it with its small map; a pin off the globe or no pin: the form again with what to fix,
 *   nothing saved; a branch that isn't there: 404;
 * - the Stock tab: no spots any more, a line with the way to them; its branches stay Radiance support's (the owner's
 *   save refused 403, Radiance support's saved, core/SettingsTabs #320); Radiance support sets a spot too, its line says so;
 * - someone without the Settings permission: refused (403), the spot as it was;
 * - Radiance support viewing the shop as the owner (#130, see only): no button, and a save refused (403);
 * - the shop's time clock off (#210): no spots on the tab, the map's form and a save refused (409), the spots kept and
 *   back once it is on (the switch's own answer brings them); viewing as the owner, the switch can't be flipped (403).
 * The shop's time clock is on for these (no value is off).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ClockSpotSettingsHttpTest extends TestCase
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
        self::$slug = 'rpos-spot-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Spot Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_time_clock', '1')");
        // a cashier: no Settings permission
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        self::$db = $db;
        // Radiance support's pass (#124): this shop's own test key, read only by the built-in server
        $pair = sodium_crypto_sign_keypair();
        self::$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        file_put_contents(self::$dir . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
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
        foreach (glob(sys_get_temp_dir() . '/rpos-spot-jar-*') ?: [] as $jar) {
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
        $jar = sys_get_temp_dir() . '/rpos-spot-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for ' . $username);

        return [$jar, $m[1]];
    }

    /** Radiance support, who alone saves the Stock tab and saves every other (core/SettingsTabs): [cookie jar, CSRF token] */
    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-spot-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', 'sso/support?pass=' . \Radiance\SupportPass::mint(self::$secret, self::$slug, 'villenabassi@gmail.com', 'Bassi', time()));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'config/tab/stock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** @return array<string, mixed>|false branch 1's spot */
    private static function spot(): array|false
    {
        return self::$db->query('SELECT lat, lng, radius FROM rpos_clock_spots WHERE location_id = 1')->fetch(PDO::FETCH_ASSOC);
    }

    public function test_the_owner_sets_a_branch_spot_on_the_time_clock_tab_and_the_page_shows_it(): void
    {
        self::$db->exec('DELETE FROM rpos_clock_spots');
        // the owner: the Settings permission, not Radiance support (#328: the spots are the Time clock tab's, the shop's)
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, $headers, $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('rpos-system-only-fields', $page, 'live for the owner');
        $this->assertStringContainsString('id="rpos-clock-spots"', $page);
        $this->assertStringContainsString('Not set yet: no one can time in at this branch', $page);
        $this->assertMatchesRegularExpression('#hx-get="[^"]*/config/spot/1"#', $page, 'Set on the map, in the slide-over');
        $this->assertStringContainsString('<span class="glyphicon glyphicon-map-pin" aria-hidden="true"></span> Set on the map', $page, 'its leading icon');
        $this->assertStringContainsString('Each branch&#039;s time clock spot, below on this tab', $page);
        $this->assertStringContainsString('href="#rpos-clock-spots"', $page, 'the next step goes down to them');
        $this->assertLessThan(strpos($page, 'id="rpos-clock-spots"'), strpos($page, 'id="rpos-time-clock"'), 'in the card, under the switch');
        $this->assertStringContainsString('js/rpos-spot.js', $page);
        $this->assertStringContainsString('geolocation=(self)', $headers['permissions-policy'] ?? '', "this PC's location, on Settings only");

        // the map's form: three steps, the pin's fields, the radius at 100 m
        [$status, , $form] = self::request($jar, 'GET', 'config/spot/1', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-spot-editor', $form);
        $this->assertStringContainsString('name="lat"', $form);
        $this->assertStringContainsString('name="radius" min="30" max="1000" step="10" value="100"', $form);
        $this->assertSame(404, self::request($jar, 'GET', 'config/spot/99', [], true)[0]);

        // no pin, a pin off the globe: the form again with what to fix, nothing saved
        [$status, , $again] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '', 'lng' => '', 'radius' => '100', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Put the pin on the branch first', $again);
        self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '95.1', 'lng' => '121.16', 'radius' => '100', 'csrf_token' => $csrf], true);
        $this->assertFalse(self::spot());
        $this->assertSame(404, self::request($jar, 'POST', 'config/save_spot/99', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '100', 'csrf_token' => $csrf], true)[0]);

        // a save: the radius kept within 30–1000 m, the spot, the activity log, the spots again with the slide-over closed
        [$status, $headers, $out] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411234', 'lng' => '121.1631234', 'radius' => '5000', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('rpos-dialog-close', $headers['hx-trigger'] ?? '');
        $this->assertStringContainsString('The time clock spot of', $headers['hx-trigger'] ?? '');
        $this->assertStringContainsString('id="rpos-clock-spots"', $out);
        $this->assertStringContainsString('hx-swap-oob="true"', $out);
        $this->assertStringContainsString('data-rpos-spot-preview', $out);
        $spot = self::spot();
        $this->assertEqualsWithDelta(13.9411234, (float) $spot['lat'], 0.000001);
        $this->assertEqualsWithDelta(121.1631234, (float) $spot['lng'], 0.000001);
        $this->assertSame(1000, (int) $spot['radius']);
        $log = self::$db->query("SELECT a.summary, e.username FROM rpos_activity a JOIN employees e ON e.person_id = a.person_id WHERE a.action = 'clock.spot_set' ORDER BY a.activity_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['13.94112, 121.16312 · 1000 m · set on the map in Settings', 'manager'], [$log['summary'], $log['username']], 'by the owner');
        self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '5', 'csrf_token' => $csrf], true);
        $this->assertSame(30, (int) self::spot()['radius'], 'at least 30 m');
        // without scripts: back to the tab
        [$status, $headers] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '30', 'csrf_token' => $csrf]);
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/config/tab/clock', $headers['location'] ?? '');

        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('Set · a time in counts within 30 m', $page);
        $this->assertStringContainsString('13.94110, 121.16310', $page);
        $this->assertMatchesRegularExpression('#data-rpos-spot-preview data-lat="13\.9411" data-lng="121\.1631" data-radius="30"#', $page);
        $this->assertStringContainsString('Change on the map', $page);
    }

    public function test_the_stock_tab_shows_the_way_to_the_spots_and_its_branches_stay_radiance_supports(): void
    {
        $name = static fn (): string => (string) self::$db->query('SELECT location_name FROM stock_locations WHERE location_id = 1')->fetchColumn();
        $before = $name();
        // the owner: Stock read-only, no spots on it, the way to the Time clock tab; a branch's save refused
        [$owner, $owner_csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($owner, 'GET', 'config/tab/stock');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<fieldset class="rpos-system-only-fields" disabled>', $page);
        $this->assertStringNotContainsString('id="rpos-clock-spots"', $page, 'the spots are not on Stock any more');
        $this->assertStringContainsString('data-rpos-clock-spots-moved', $page);
        $this->assertStringContainsString('Each branch&#039;s time clock spot is on the Time clock tab now, for anyone with Settings.', $page);
        $this->assertMatchesRegularExpression('#<a class="tw-btn tw-btn-default tw-btn-sm" href="[^"]*/config/tab/clock\#rpos-clock-spots"><span class="glyphicon glyphicon-arrow-right rpos-icon" aria-hidden="true"></span>Open Time clock</a>#', $page);
        foreach ([['config/save_locations', ['stock_location' => ['1' => 'Hers']]], ['config/archive_location/1', []], ['config/restore_location/1', []]] as [$path, $post]) {
            [$status, $headers] = self::request($owner, 'POST', $path, ['csrf_token' => $owner_csrf] + $post, true);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('Only Radiance can change this.', $headers['hx-trigger'] ?? '', $path);
        }
        $this->assertSame($before, $name(), 'the branch as it was');

        // Radiance support: Stock saved as before (its answer redraws the branches, no spots), and a spot set too
        [$jar, $csrf] = self::support();
        [, , $page] = self::request($jar, 'GET', 'config/tab/stock');
        $this->assertStringNotContainsString('rpos-system-only-fields', $page);
        $this->assertStringNotContainsString('id="rpos-clock-spots"', $page);
        [$status, $headers, $out] = self::request($jar, 'POST', 'config/save_locations', ['stock_location' => ['1' => 'Lipa'], 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertSame('success', json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast']['type'] ?? '');
        $this->assertSame('Lipa', $name());
        $this->assertStringNotContainsString('rpos-clock-spots"', $out);
        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('<strong class="rpos-clock-spot-name">Lipa</strong>', $page, 'the spots name the branch as Stock has it');
        [$status] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '120', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertSame(120, (int) self::spot()['radius']);
        $log = self::$db->query("SELECT summary FROM rpos_activity WHERE action = 'clock.spot_set' ORDER BY activity_id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('13.9411, 121.1631 · 120 m · set on the map in Settings · Radiance support (villenabassi@gmail.com)', $log);
        self::request($jar, 'POST', 'config/save_locations', ['stock_location' => ['1' => $before], 'csrf_token' => $csrf], true);
        $this->assertSame($before, $name());
    }

    public function test_someone_without_the_settings_permission_is_refused(): void
    {
        self::$db->exec('DELETE FROM rpos_clock_spots');
        [$jar, $csrf] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(403, self::request($jar, 'GET', 'config/spot/1', [], false)[0]);
        $this->assertSame(403, self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '100', 'csrf_token' => $csrf])[0]);
        $this->assertFalse(self::spot());
    }

    public function test_viewing_the_shop_as_the_owner_changes_no_spot(): void
    {
        self::$db->exec('DELETE FROM rpos_clock_spots');
        $jar = sys_get_temp_dir() . '/rpos-spot-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', 'sso/support?pass=' . \Radiance\SupportPass::mint(self::$secret, self::$slug, 'villenabassi@gmail.com', 'Bassi', time()));
        $this->assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        [$status] = self::request($jar, 'POST', 'sso/view_as/' . $manager, ['csrf_token' => $m[1] ?? ''], true);
        $this->assertSame(200, $status);
        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('id="rpos-clock-spots"', $page);
        $this->assertDoesNotMatchRegularExpression('#hx-get="[^"]*/config/spot/1"#', $page, 'no Set on the map while viewing as');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '13.9411', 'lng' => '121.1631', 'radius' => '100', 'csrf_token' => $m[1] ?? ''], true);
        $this->assertSame(403, $status);
        $this->assertFalse(self::spot());
    }
    public function test_with_the_time_clock_off_the_spots_hide_are_kept_and_come_back(): void
    {
        // #210 (owner, 2026-11-02: "only show if the time clock feature is enabled")
        self::$db->exec('DELETE FROM rpos_clock_spots');
        self::$db->exec("INSERT INTO rpos_clock_spots (location_id, lat, lng, radius, set_by, set_at) VALUES (1, 13.9411, 121.1631, 100, 2, '2026-11-01 08:00:00')");
        self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'rpos_time_clock'");
        try {
            [$jar, $csrf] = self::sign_in('manager', 'manager-password');
            [$status, , $page] = self::request($jar, 'GET', 'config/tab/clock');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('data-rpos-time-clock="off"', $page);
            $this->assertStringNotContainsString('rpos-clock-spots', $page, 'no spots while off');
            [$status, , $page] = self::request($jar, 'GET', 'config/tab/stock');
            $this->assertSame(200, $status);
            $this->assertStringNotContainsString('rpos-clock-spots', $page, 'nor the way to them');
            $this->assertStringContainsString('location_config_form', $page, 'the locations as before');
            [$status, , $out] = self::request($jar, 'GET', 'config/spot/1', [], true);
            $this->assertSame([409, 'The time clock is off in this shop. Turn it on first in Settings &gt; Time clock.'], [$status, $out]);
            [$status, $headers] = self::request($jar, 'POST', 'config/save_spot/1', ['lat' => '14.5', 'lng' => '121.0', 'radius' => '200', 'csrf_token' => $csrf], true);
            $this->assertSame(409, $status);
            $this->assertStringContainsString('The time clock is off', $headers['hx-trigger'] ?? '');
            $this->assertSame(['lat' => 13.9411, 'lng' => 121.1631, 'radius' => 100.0], array_map('floatval', self::spot()), 'the spot kept as it was');
            // the owner turns it on: the switch's answer is the card again, the spots in it (not out of band themselves)
            [$status, , $out] = self::request($jar, 'POST', 'config/save_clock', ['rpos_time_clock' => '1', 'csrf_token' => $csrf], true);
            $this->assertSame(200, $status);
            $this->assertMatchesRegularExpression('#<section id="rpos-time-clock" [^>]*hx-swap-oob="true"#', $out);
            $this->assertMatchesRegularExpression('#<section id="rpos-clock-spots" [^>]*>#', $out, 'the spots come with it');
            $this->assertDoesNotMatchRegularExpression('#<section id="rpos-clock-spots" [^>]*hx-swap-oob#', $out);
            $this->assertStringContainsString('Set · a time in counts within 100 m', $out);
        } finally {
            self::$db->exec("UPDATE app_config SET value = '1' WHERE key = 'rpos_time_clock'");
        }
        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertStringContainsString('id="rpos-clock-spots"', $page, 'on again: the spots as before');
        $this->assertStringContainsString('Set · a time in counts within 100 m', $page);
    }

    public function test_viewing_the_shop_as_the_owner_never_turns_the_time_clock_on_or_off(): void
    {
        $jar = sys_get_temp_dir() . '/rpos-spot-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', 'sso/support?pass=' . \Radiance\SupportPass::mint(self::$secret, self::$slug, 'villenabassi@gmail.com', 'Bassi', time()));
        $this->assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        [$status] = self::request($jar, 'POST', 'sso/view_as/' . $manager, ['csrf_token' => $m[1] ?? ''], true);
        $this->assertSame(200, $status);
        [$status, , $page] = self::request($jar, 'GET', 'config/tab/clock');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#<input type="checkbox" role="switch" id="rpos_time_clock" name="rpos_time_clock" value="1" checked disabled#', $page, 'seen, not changed');
        $this->assertStringContainsString('data-rpos-time-clock-viewing', $page);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        // refused (the view-only guard first, #130; Config::may_clock behind it)
        [$status] = self::request($jar, 'POST', 'config/save_clock', ['csrf_token' => $m[1] ?? ''], true);
        $this->assertSame(403, $status);
        $this->assertSame('1', self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_time_clock'")->fetchColumn(), 'still on');
    }
}

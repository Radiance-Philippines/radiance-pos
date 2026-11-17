<?php
use PHPUnit\Framework\TestCase;

/*
 * The Settings tabs the shop saves again (#320; owner, 2026-11-11: "huy bakit hindi maedit ng owner / admin yung settings
 * ???? sa android???", "Ilang tab lang"; who: "Anyone with Settings"; core/SettingsTabs), through the real app on a
 * throwaway shop served by `php -S` with dev/router.php:
 * - the web: the owner (the Settings permission) sees each shop's tab live and saves it (Information, General, Language
 *   and region, Barcode, Receipt, Invoice, Reward, Table, Time clock, E-wallets), its activity line by the owner; sees
 *   Tax, Stock and Setup read-only and is refused every write of theirs (403, "Only Radiance can change this");
 *   someone without Settings is refused; Radiance support saves every tab;
 * - a paired device (POST sync/office/settings, modules/sync/lib/Sync_office): the pull says which tabs the person may
 *   save (settings.editable); the owner saves a shop's tab through the web's own save, its activity line the very one
 *   the web writes; the values come back as saved (never a secret); rows come back for Reward and Table; the switches;
 *   403 system_only for Tax, Stock and Setup, 403 grant without Settings, 422 invalid for fields the tab refuses
 *   (nothing saved), 422 tab for a tab that isn't, 400 body for fields that aren't an object.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class SettingsTabsHttpTest extends TestCase
{
    private const ICONS = ['info' => 'store', 'general' => 'sliders-horizontal', 'locale' => 'languages', 'barcode' => 'barcode', 'receipt' => 'receipt', 'invoice' => 'file-text', 'reward' => 'gift', 'table' => 'armchair', 'clock' => 'time', 'ewallets' => 'wallet'];
    private const SHOP = ['info', 'general', 'locale', 'barcode', 'receipt', 'invoice', 'reward', 'table', 'clock', 'ewallets'];
    private const REFUSED = 'Only Radiance can change this. Ask Radiance support.';

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-tabs-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
        self::$secret = rpos_test_support_key(self::$dir);
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$repo . '/dev/router.php'],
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
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        if (self::$slug === '') {
            return;
        }
        foreach (array_merge([self::$dir], glob(self::$repo . '/dev/run/*/' . self::$slug) ?: []) as $dir) {
            if (is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(self::$repo . '/dev/run/*/' . self::$slug . '*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-tabs-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** dev/sync-e2e.php, its JSON answer */
    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        TestCase::assertSame(0, $code, 'sync-e2e ' . implode(' ', $args) . ': ' . $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    private static function setting(string $key): ?string
    {
        $q = self::pdo()->prepare('SELECT value FROM app_config WHERE key = ?');
        $q->execute([$key]);
        $value = $q->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** @return array<string, mixed>|false the newest activity line with this action */
    private static function last(string $action): array|false
    {
        $q = self::pdo()->prepare('SELECT person_id, action, what_table, what_id, summary, before_json, after_json FROM rpos_activity WHERE action = ? ORDER BY activity_id DESC LIMIT 1');
        $q->execute([$action]);

        return $q->fetch();
    }

    // ---- the web

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $out];
    }

    /** @return array{0: string, 1: string} [cookie jar, the session's CSRF token] */
    private static function token(string $jar): array
    {
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session');

        return [$jar, $m[1]];
    }

    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-tabs-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, $username . ' signed in');

        return self::token($jar);
    }

    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-tabs-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');

        return self::token($jar);
    }

    /** @return array{message?: string, type?: string} */
    private static function toast(array $headers): array
    {
        return (array) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? []);
    }

    public function test_the_owner_saves_each_shop_tab_on_the_web_and_never_tax_stock_or_setup(): void
    {
        [$owner, $csrf] = self::sign_in('manager', 'manager-password');
        foreach (self::SHOP as $tab) {
            [$status, , $page] = self::request($owner, 'GET', 'config/tab/' . $tab);
            $this->assertSame(200, $status, $tab);
            $this->assertStringNotContainsString('rpos-system-only-fields', $page, $tab . ': live for the owner');
            $this->assertStringContainsString('glyphicon glyphicon-' . self::ICONS[$tab] . ' rpos-icon', $page, $tab . ': its pill leads with an icon (#393)');
        }
        foreach (['tax', 'stock', 'system', 'system_info', 'email', 'integrations', 'license'] as $tab) {
            [$status, , $page] = self::request($owner, 'GET', 'config/tab/' . $tab);
            $this->assertSame(200, $status, $tab);
            $this->assertStringContainsString('<fieldset class="rpos-system-only-fields" disabled>', $page, $tab . ': read-only');
            $this->assertStringContainsString('You can look, but only Radiance can make changes here.', $page, $tab);
        }

        // each shop's tab saved, as its form posts it
        $saves = [
            'info' => ['config/save_info', ['company' => 'Tabs Pharmacy'], ['company' => 'Tabs Pharmacy']],
            'general' => ['config/save_general', ['lines_per_page' => '30'], ['lines_per_page' => '30']],
            'locale' => ['config/save_locale', ['currency_decimals' => '2'], ['currency_decimals' => '2']],
            'barcode' => ['config/save_barcode', ['barcode_width' => '250'], ['barcode_width' => '250']],
            'receipt' => ['config/save_receipt', ['receipt_font_size' => '12'], ['receipt_font_size' => '12']],
            'invoice' => ['config/save_invoice', ['invoice_default_comments' => 'Salamat po'], ['invoice_default_comments' => 'Salamat po']],
            'reward' => ['config/save_rewards', ['customer_reward_enable' => '1', 'customer_reward_new' => ['Gold'], 'reward_points_new' => ['5']], ['customer_reward_enable' => '1']],
            'table' => ['config/save_tables', ['dinner_table_enable' => '1', 'dinner_table_new' => ['Table 1']], ['dinner_table_enable' => '1']],
            'clock' => ['config/save_clock', ['rpos_time_clock' => '1'], ['rpos_time_clock' => '1']],
            'ewallets' => ['config/save_ewallets', ['rpos_ewallets' => '1'], ['rpos_ewallets' => '1']],
        ];
        foreach ($saves as $tab => [$path, $post, $stored]) {
            [$status, $headers] = self::request($owner, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
            $this->assertSame(200, $status, $tab);
            $this->assertContains(self::toast($headers)['type'] ?? '', ['success', 'warning'], $tab . ': ' . (self::toast($headers)['message'] ?? ''));
            foreach ($stored as $key => $value) {
                $this->assertSame($value, self::setting($key), $tab . ': ' . $key);
            }
        }
        $this->assertSame(['Gold'], array_column(self::pdo()->query('SELECT package_name FROM customers_packages WHERE deleted = 0')->fetchAll(), 'package_name'));
        $this->assertSame(['Table 1'], array_column(self::pdo()->query('SELECT name FROM dinner_tables WHERE deleted = 0')->fetchAll(), 'name'));
        // in the activity log, by the owner (person 2)
        $line = self::last('settings.saved');
        $this->assertSame(2, (int) $line['person_id']);
        foreach (['clock.turned_on', 'wallet.turned_on'] as $action) {
            $this->assertSame(2, (int) self::last($action)['person_id'], $action);
        }
        $company = self::pdo()->query("SELECT person_id, summary FROM rpos_activity WHERE action = 'settings.saved' AND what_table = 'app_config' AND what_id = 'company' ORDER BY activity_id DESC LIMIT 1")->fetch();
        $this->assertSame([2, 'company: Sync Test Pharmacy → Tabs Pharmacy'], [(int) $company['person_id'], $company['summary']]);
        // the switches back off (the device test turns them on again)
        foreach (['config/save_clock', 'config/save_ewallets'] as $path) {
            $this->assertSame(200, self::request($owner, 'POST', $path, ['csrf_token' => $csrf], true)[0]);
        }

        // Tax, Stock and Setup: every write refused, nothing saved
        $before = self::pdo()->query('SELECT key, value FROM app_config ORDER BY key')->fetchAll(PDO::FETCH_KEY_PAIR);
        $refused = [
            ['config/save_tax', ['bir_signatory_title' => 'Owner']],
            ['config/save_locations', ['stock_location' => [1 => 'Renamed']]],
            ['config/archive_location/1', []],
            ['config/restore_location/1', []],
            ['config/save_machine/0', ['name' => 'Counter 9', 'location_id' => '1', 'min' => '987654321', 'serial_no' => 'SN-9', 'ptu_no' => 'PTU-9', 'ptu_date' => '2026-01-02']],
            ['config/remove_machine/1', []],
            ['config/save_email', ['smtp_host' => 'smtp.example.com']],
            ['config/save_mailchimp', ['mailchimp_api_key' => 'key-us1']],
            ['config/check_mailchimp_api_key', ['mailchimp_api_key' => 'key-us1']],
            ['config/save_google', ['google_signin' => '1']],
        ];
        foreach ($refused as [$path, $post]) {
            [$status, $headers] = self::request($owner, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
            $this->assertSame([403, self::REFUSED], [$status, self::toast($headers)['message'] ?? ''], $path);
        }
        [$status, , $body] = self::request($owner, 'POST', 'config/save_tax', ['csrf_token' => $csrf, 'bir_signatory_title' => 'Owner']);
        $this->assertSame([403, self::REFUSED], [$status, trim($body)], 'without scripts: the words');
        $this->assertSame($before, self::pdo()->query('SELECT key, value FROM app_config ORDER BY key')->fetchAll(PDO::FETCH_KEY_PAIR), 'nothing saved');
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_machines')->fetchColumn());
        $this->assertSame('stock', (string) self::pdo()->query('SELECT location_name FROM stock_locations WHERE location_id = 1')->fetchColumn());
        // a branch's time clock spot is the Time clock tab's (#328): not refused as Radiance's; with the time clock off
        // (just above) it waits for the switch, nothing saved (the spot's own tests: ClockSpotSettingsHttpTest)
        $spots = self::pdo()->query('SELECT * FROM rpos_clock_spots ORDER BY location_id')->fetchAll();
        [$status, $headers] = self::request($owner, 'POST', 'config/save_spot/1', ['csrf_token' => $csrf, 'lat' => '13.9411', 'lng' => '121.1631', 'radius' => '100'], true);
        $this->assertSame([409, 'danger'], [$status, self::toast($headers)['type'] ?? ''], 'config/save_spot/1');
        $this->assertStringContainsString('The time clock is off in this shop.', self::toast($headers)['message'] ?? '');
        $this->assertSame($spots, self::pdo()->query('SELECT * FROM rpos_clock_spots ORDER BY location_id')->fetchAll());
    }

    public function test_someone_without_settings_is_refused_and_radiance_support_saves_every_tab(): void
    {
        $company = self::setting('company');
        [$cashier, $cashier_csrf] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(403, self::request($cashier, 'GET', 'config/tab/info')[0]);
        foreach (['config/save_info' => ['company' => 'Hers'], 'config/save_clock' => ['rpos_time_clock' => '1'], 'config/save_tax' => ['bir_signatory_title' => 'Hers']] as $path => $post) {
            [$status] = self::request($cashier, 'POST', $path, ['csrf_token' => $cashier_csrf] + $post);
            $this->assertSame(403, $status, $path);
        }
        $this->assertSame($company, self::setting('company'), 'nothing saved');
        $this->assertNotSame('Hers', self::setting('bir_signatory_title'));

        // Radiance support: every tab live, a shop's and its own saved
        [$support, $csrf] = self::support();
        foreach (['info', 'tax', 'stock', 'email'] as $tab) {
            [, , $page] = self::request($support, 'GET', 'config/tab/' . $tab);
            $this->assertStringNotContainsString('rpos-system-only-fields', $page, $tab);
        }
        foreach ([['config/save_info', ['company' => 'Tabs Pharmacy Lipa'], 'company', 'Tabs Pharmacy Lipa'], ['config/save_tax', ['bir_signatory_title' => 'Proprietor'], 'bir_signatory_title', 'Proprietor'],
            ['config/save_email', ['smtp_host' => 'smtp.example.com'], 'smtp_host', 'smtp.example.com']] as [$path, $post, $key, $value]) {
            [$status, $headers] = self::request($support, 'POST', $path, ['csrf_token' => $csrf] + $post, true);
            $this->assertSame(200, $status, $path);
            $this->assertContains(self::toast($headers)['type'] ?? '', ['success', 'warning'], $path . ': ' . (self::toast($headers)['message'] ?? ''));
            $this->assertSame($value, self::setting($key), $path);
        }
        $line = self::last('settings.saved');
        $this->assertSame([1, 'smtp_host'], [(int) $line['person_id'], $line['what_id']]);
        $this->assertStringEndsWith('→ smtp.example.com · Radiance support (villenabassi@gmail.com)', $line['summary'], 'by Radiance support, its line says so');
    }

    // ---- a paired device

    /** A request signed as the device signs it: [status, JSON answer or raw body] */
    private static function signed(\OpenSSLAsymmetricKey $key, int $device_id, string $method, string $path, ?array $json = null, string $person = '', ?string $raw = null): array
    {
        $body = $raw ?? ($json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $uri = '/' . self::$slug . '/' . $path;
        // never the same signed request twice for the same second (core/Sync/Devices: a replay)
        static $signed = [];
        $request = strtoupper($method) . ' ' . $uri . ' ' . hash('sha256', $body) . ' ' . $person . ' ' . $device_id;
        $time = min(time(), ($signed[$request] ?? PHP_INT_MAX) - 1);
        $signed[$request] = $time;
        openssl_sign(strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n" . $person, $sig, $key, OPENSSL_ALGO_SHA256);
        $headers = ['Content-Type: application/json', 'X-Rpos-Device: ' . $device_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)];
        if ($person !== '') {
            $headers[] = 'X-Rpos-Person: ' . $person;
        }
        $ch = curl_init('http://127.0.0.1:' . self::$port . $uri);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method]
            + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
        $out = (string) curl_exec($ch);
        $decoded = json_decode($out, true);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_array($decoded) ? $decoded : $out];
    }

    /** A device paired anew, the owner and the cashier signed in on it: [key, device id, owner's header, cashier's] */
    private function paired(string $name): array
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        [$status, $r] = self::signed($key, 0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => $name, 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        $people = [];
        foreach (['manager' => 'manager-password', 'carla' => 'cashier-password'] as $username => $password) {
            [$status, $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => $username, 'password' => $password]);
            $this->assertSame(200, $status, json_encode($r));
            $people[$username] = $r['person_id'] . '.' . $r['person_token'];
        }

        return [$key, $device, $people['manager'], $people['carla']];
    }

    public function test_the_owner_saves_a_shop_tab_from_a_paired_device_with_the_webs_activity_line(): void
    {
        [$key, $device, $owner, $carla] = $this->paired('OWNER-TAB');
        $save = fn (string $person, mixed $body, ?string $raw = null) => self::signed($key, $device, 'POST', 'sync/office/settings', is_array($body) ? $body : null, $person, $raw);

        // what the device may save, in the pull's answer (an added field: the rest as it was)
        [$status, $r] = self::signed($key, $device, 'GET', 'sync/pull?after=0&limit=1', null, $owner);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(self::SHOP, $r['settings']['editable'] ?? null);
        $this->assertArrayHasKey('ops', $r);
        $this->assertArrayHasKey('platform_unlock', $r['device']);
        [, $r] = self::signed($key, $device, 'GET', 'sync/pull?after=0&limit=1', null, $carla);
        $this->assertSame([], $r['settings']['editable'] ?? null, 'a cashier: none');

        // the same change on the web and from the device: the same activity line
        $was = (string) self::setting('company');
        [$web, $csrf] = self::sign_in('manager', 'manager-password');
        $this->assertSame(200, self::request($web, 'POST', 'config/save_info', ['csrf_token' => $csrf, 'company' => 'Device Pharmacy'], true)[0]);
        $from_web = self::last('settings.saved');
        self::pdo()->prepare("UPDATE app_config SET value = ? WHERE key = 'company'")->execute([$was]);
        [$status, $r] = $save($owner, ['tab' => 'info', 'fields' => ['company' => 'Device Pharmacy']]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['ok' => true, 'tab' => 'info', 'values' => ['company' => 'Device Pharmacy'], 'warnings' => [], 'editable' => self::SHOP], $r);
        $this->assertSame('Device Pharmacy', self::setting('company'));
        $from_device = self::last('settings.saved');
        $this->assertSame($from_web, $from_device, 'the web\'s own line, by the owner');
        $this->assertSame(2, (int) $from_device['person_id']);

        // General: the opening cash as the form posts it, a box unticked (false), a number; never a secret back
        [$status, $r] = $save($owner, ['tab' => 'general', 'fields' => ['rpos_cash_open_required' => true, 'rpos_cash_open_default' => '1,500.00', 'enforce_privacy' => false,
            'lines_per_page' => 25, 'gcaptcha_enable' => false, 'gcaptcha_site_key' => 'site-key', 'gcaptcha_secret_key' => 'secret-key', 'application_status' => '0']]);
        $this->assertSame(200, $status, json_encode($r));
        $expected = ['enforce_privacy' => '0', 'gcaptcha_enable' => '0', 'gcaptcha_site_key' => 'site-key', 'lines_per_page' => '25', 'rpos_cash_open_default' => '150000', 'rpos_cash_open_required' => '1'];
        $got = array_intersect_key($r['values'], $expected);
        ksort($got);
        $this->assertSame($expected, $got);
        $this->assertArrayNotHasKey('gcaptcha_secret_key', $r['values'], 'a secret never comes back (as the pull never carries it)');
        $this->assertSame('secret-key', self::setting('gcaptcha_secret_key'), 'but it is saved');
        $this->assertSame('1', self::setting('application_status'), 'Application status is Radiance support\'s (C-052): not read');
        $this->assertArrayNotHasKey('application_status', $r['values']);
        $this->assertSame(2, (int) self::last('settings.saved')['person_id']);

        // Reward and Table: the rows as the form posts them, and back as the table holds them
        $gold = (int) self::pdo()->query("SELECT package_id FROM customers_packages WHERE package_name = 'Gold' AND deleted = 0")->fetchColumn();
        [$status, $r] = $save($owner, ['tab' => 'reward', 'fields' => ['customer_reward_enable' => true, 'customer_reward' => [(string) $gold => 'Gold'], 'reward_points' => [(string) $gold => 6], 'customer_reward_new' => ['Silver'], 'reward_points_new' => [2.5]]]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['customer_reward_enable' => '1'], $r['values']);
        $this->assertSame([['Gold', 6.0, 0], ['Silver', 2.5, 0]], array_map(static fn (array $row): array => [$row['package_name'], (float) $row['points_percent'], $row['deleted']], $r['rows']));
        $this->assertSame($gold, $r['rows'][0]['package_id'], 'the saved one kept its id');
        $this->assertSame(['person_id' => 2, 'what_table' => 'customers_packages'], array_intersect_key(self::pdo()->query("SELECT person_id, what_table FROM rpos_activity WHERE action = 'settings.saved' AND what_table = 'customers_packages' ORDER BY activity_id DESC LIMIT 1")->fetch(), ['person_id' => 1, 'what_table' => 1]));
        [$status, $r] = $save($owner, ['tab' => 'table', 'fields' => ['dinner_table_enable' => true, 'dinner_table_new' => ['Table 2']]]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['Table 2'], array_column($r['rows'], 'name'), 'Table 1 not posted: removed, as the web does');
        $this->assertSame(['dinner_table_id', 'name', 'status', 'deleted'], array_keys($r['rows'][0]));

        // the switches, logged by the owner
        foreach (['clock' => ['rpos_time_clock', 'clock'], 'ewallets' => ['rpos_ewallets', 'wallet']] as $tab => [$switch, $log]) {
            [$status, $r] = $save($owner, ['tab' => $tab, 'fields' => [$switch => true]]);
            $this->assertSame([200, [$switch => '1']], [$status, $r['values'] ?? null], $tab);
            $this->assertSame(2, (int) self::last($log . '.turned_on')['person_id'], $tab);
            [$status, $r] = $save($owner, ['tab' => $tab, 'fields' => []]);
            $this->assertSame([200, [$switch => '0']], [$status, $r['values'] ?? null], $tab . ': off, as an unticked switch');
            $this->assertSame(2, (int) self::last($log . '.turned_off')['person_id'], $tab);
        }

        // refused: Tax, Stock and Setup (Radiance support's, on the web), whatever is posted
        foreach (['tax', 'stock', 'system', 'system_info', 'email', 'integrations', 'license'] as $tab) {
            [$status, $r] = $save($owner, ['tab' => $tab, 'fields' => ['bir_signatory_title' => 'Owner', 'smtp_host' => 'x']]);
            $this->assertSame([403, 'system_only', 'Only Radiance can change this part of Settings. Ask Radiance support.'], [$status, $r['error'] ?? null, $r['message'] ?? null], $tab);
        }
        $this->assertNotSame('Owner', self::setting('bir_signatory_title'));
        // someone without Settings
        foreach (['info', 'tax'] as $tab) {
            [$status, $r] = $save($carla, ['tab' => $tab, 'fields' => ['company' => 'Hers']]);
            $this->assertSame([403, 'grant'], [$status, $r['error'] ?? null], $tab);
        }
        $this->assertSame('Device Pharmacy', self::setting('company'));
        // fields the tab refuses: what to fix, nothing saved
        [$status, $r] = $save($owner, ['tab' => 'barcode', 'fields' => ['barcode_width' => 5000, 'barcode_height' => 40]]);
        $this->assertSame([422, 'invalid'], [$status, $r['error'] ?? null], json_encode($r));
        $this->assertArrayHasKey('barcode_width', $r['errors']);
        $this->assertNotSame('40', self::setting('barcode_height'), 'nothing of it saved');
        [$status, $r] = $save($owner, ['tab' => 'info', 'fields' => ['company' => '']]);
        $this->assertSame([422, 'invalid'], [$status, $r['error'] ?? null]);
        $this->assertNotSame('', (string) ($r['errors']['company'] ?? ''));
        $this->assertSame('Device Pharmacy', self::setting('company'));
        // a tab that isn't, fields that aren't an object, a body that isn't JSON, a GET
        foreach ([['tab' => 'nope', 'fields' => []], ['fields' => ['company' => 'X']], ['tab' => 'Info', 'fields' => []]] as $body) {
            [$status, $r] = $save($owner, $body);
            $this->assertSame([422, 'tab'], [$status, $r['error'] ?? null], json_encode($body));
        }
        [$status, $r] = $save($owner, ['tab' => 'info', 'fields' => ['company', 'X']]);
        $this->assertSame([400, 'body'], [$status, $r['error'] ?? null]);
        [$status, $r] = $save($owner, null, 'not json');
        $this->assertSame([400, 'body'], [$status, $r['error'] ?? null]);
        [$status, $r] = self::signed($key, $device, 'GET', 'sync/office/settings', null, $owner);
        $this->assertSame([404, 'unknown'], [$status, $r['error'] ?? null]);
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'info', 'fields' => []]);
        $this->assertSame([401, 'person'], [$status, $r['error'] ?? null], 'nobody signed in');
    }

    public function test_radiance_support_on_a_device_saves_the_shops_tabs_and_never_its_own_there(): void
    {
        [$key, $device] = $this->paired('SUPPORT-TAB');
        // Radiance support never signs in with a password: its token on this device, as a sign-in would make it
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        self::pdo()->prepare('INSERT INTO rpos_device_people (device_id, person_id, token_hash, issued_at, expires_at, revoked_at) VALUES (?, 1, ?, ?, ?, NULL)')
            ->execute([$device, hash('sha256', $token), time(), time() + 86400]);
        $support = '1.' . $token;
        [$status, $r] = self::signed($key, $device, 'GET', 'sync/pull?after=0&limit=1', null, $support);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(self::SHOP, $r['settings']['editable'], 'a device saves the shop\'s tabs only');
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'tax', 'fields' => ['bir_signatory_title' => 'Support']], $support);
        $this->assertSame([403, 'system_only'], [$status, $r['error'] ?? null], 'Tax on the web only');
        [$status, $r] = self::signed($key, $device, 'POST', 'sync/office/settings', ['tab' => 'invoice', 'fields' => ['invoice_default_comments' => 'From support']], $support);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(['invoice_default_comments' => 'From support'], $r['values']);
        $this->assertSame(1, (int) self::last('settings.saved')['person_id']);
    }
}

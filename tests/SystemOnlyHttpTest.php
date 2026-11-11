<?php
use PHPUnit\Framework\TestCase;

/*
 * The shop's modules are Radiance's to change (owner, 2026-11-09: "oh no do not allow others to edit the modules. only
 * system users", "All of the above"; core/Support::SYSTEM_ONLY), through the real app on a throwaway shop:
 * - Settings since #320 (owner, 2026-11-11: "Ilang tab lang", "Anyone with Settings"; core/SettingsTabs): the owner
 *   sees Tax, Stock and Setup read-only under the note, their saves refused (403, the toast says to ask Radiance
 *   support), and saves the shop's tabs; Radiance support saves every tab; the BIR machine's "Use on this device" stays
 *   the owner's (owner's dialog). Every tab, the web and a paired device: SettingsTabsHttpTest;
 * - the setup guide (it saves Settings): step by step by its tabs, the BIR steps read-only to the owner;
 * - Notices: the owner reads the list and a notice (no New, no Delete, no Submit), a write refused; Radiance support
 *   writes one;
 * - Item attributes (turned on for the shop): the same.
 * The jobs and switches of Employees > Permissions: EmployeeWizardHttpTest, EmployeesPermissionsHttpTest.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class SystemOnlyHttpTest extends TestCase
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
        self::$slug = 'rpos-system-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'System Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // Item attributes shown in this shop (#155: Radiance support turns them on)
        $db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_attributes_shown', '1') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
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
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        self::$db = null;
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-system-jar-*') ?: [] as $jar) {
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

    private static function owner(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-system-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'the owner signed in');

        return self::token($jar);
    }

    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-system-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');

        return self::token($jar);
    }

    private static function toast(array $headers): string
    {
        return (string) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast']['message'] ?? '');
    }

    public function test_tax_stock_and_setup_are_read_only_to_the_owner_and_saved_by_radiance_support(): void
    {
        [$owner, $csrf] = self::owner();
        foreach (['tax', 'stock', 'system', 'email', 'integrations', 'license'] as $tab) {
            [$status, , $page] = self::request($owner, 'GET', 'config/tab/' . $tab);
            $this->assertSame(200, $status, $tab);
            $this->assertStringContainsString('You can look, but only Radiance can make changes here.', $page, $tab);
            $this->assertStringContainsString('<fieldset class="rpos-system-only-fields" disabled>', $page, $tab);
        }
        // the shop's tabs are the owner's again (#320): no note, the fields live
        foreach (['info', 'general', 'receipt', 'clock', 'ewallets'] as $tab) {
            [, , $page] = self::request($owner, 'GET', 'config/tab/' . $tab);
            $this->assertStringNotContainsString('rpos-system-only-fields', $page, $tab);
        }
        $smtp = (string) (self::$db->query("SELECT value FROM app_config WHERE key = 'smtp_host'")->fetchColumn() ?: '');
        foreach ([true, false] as $htmx) {
            [$status, $headers, $body] = self::request($owner, 'POST', 'config/save_email', ['csrf_token' => $csrf, 'smtp_host' => 'smtp.example.com'], $htmx);
            $this->assertSame(403, $status);
            $this->assertSame('Only Radiance can change this. Ask Radiance support.', $htmx ? self::toast($headers) : trim($body));
        }
        $this->assertSame($smtp, (string) (self::$db->query("SELECT value FROM app_config WHERE key = 'smtp_host'")->fetchColumn() ?: ''), 'nothing saved');
        [$status] = self::request($owner, 'POST', 'config/save_ewallets', ['csrf_token' => $csrf, 'rpos_ewallets' => '1'], true);
        $this->assertSame(200, $status, 'E-wallets: the owner\'s again (#320)');
        self::request($owner, 'POST', 'config/save_ewallets', ['csrf_token' => $csrf], true);

        // Radiance support: no note, the fields live, a save done
        [$support, $support_csrf] = self::support();
        [, , $page] = self::request($support, 'GET', 'config/tab/tax');
        $this->assertStringNotContainsString('rpos-system-only-fields', $page);
        [$status, $headers] = self::request($support, 'POST', 'config/save_ewallets', ['csrf_token' => $support_csrf, 'rpos_ewallets' => '1'], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('E-wallets are on', self::toast($headers));
        self::request($support, 'POST', 'config/save_ewallets', ['csrf_token' => $support_csrf], true);
        $this->assertSame('0', (string) self::$db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn());
    }

    public function test_this_pc_as_the_bir_machine_stays_the_owners(): void
    {
        self::$db->exec("INSERT INTO rpos_machines (name, location_id, min, serial_no, ptu_no, ptu_date, created_at, updated_at, deleted) VALUES ('Counter 1', 1, '123456789', 'SN-1', 'PTU-1', '2026-01-02', '2026-11-09 08:00:00', '2026-11-09 08:00:00', 0)");
        $id = (int) self::$db->lastInsertId();
        [$owner, $csrf] = self::owner();
        [, , $page] = self::request($owner, 'GET', 'config/tab/tax');
        // the machines list after the read-only fields: Use on this device, no Add, Edit or Remove
        $fields_end = strrpos($page, '</fieldset>');
        $list = strpos($page, 'id="rpos-machines"');
        $this->assertNotFalse($list);
        $this->assertGreaterThan($fields_end, $list, 'outside the disabled fields');
        $this->assertStringContainsString('config/use_machine/' . $id, $page);
        $this->assertStringNotContainsString('config/remove_machine/', $page);
        $this->assertStringNotContainsString('config/machine/0', $page);
        [$status, $headers] = self::request($owner, 'POST', 'config/use_machine/' . $id, ['csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertSame('success', json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast']['type'] ?? null, self::toast($headers));
        [$status] = self::request($owner, 'POST', 'config/remove_machine/' . $id, ['csrf_token' => $csrf], true);
        $this->assertSame(403, $status, 'removing a machine is Radiance support\'s');
        [$status] = self::request($owner, 'POST', 'config/stop_machine', ['csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
    }

    public function test_the_setup_guide_follows_each_steps_tabs(): void
    {
        self::$db->exec("INSERT INTO app_config (key, value) VALUES ('rpos_setup_wizard', '1') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        try {
            // the owner (#320): the shop's steps live, BIR, VAT and the branch read-only under the note; Next goes on
            [$owner, $csrf] = self::owner();
            [$status, , $page] = self::request($owner, 'GET', 'setup/step/business');
            $this->assertSame(200, $status, 'the owner opens the setup');
            $this->assertStringContainsString('<fieldset class="rpos-sectioned">', $page, 'Your shop: live');
            $this->assertStringNotContainsString('rpos-system-only', $page);
            [$status, , $page] = self::request($owner, 'GET', 'setup/step/bir');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('<fieldset class="rpos-sectioned" disabled>', $page, 'BIR: read-only');
            $this->assertStringContainsString('You can look, but only Radiance can make changes here.', $page);
            $this->assertStringContainsString('formaction="http://127.0.0.1:' . self::$port . '/' . self::$slug . '/setup/later/bir"', $page, 'Next goes on, saving nothing');
            $tin = (string) (self::$db->query("SELECT value FROM app_config WHERE key = 'business_tin'")->fetchColumn() ?: '');
            [$status, , $body] = self::request($owner, 'POST', 'setup/save/bir', ['csrf_token' => $csrf, 'business_tin' => '123-456-789-00000']);
            $this->assertSame([403, 'Only Radiance can change this. Ask Radiance support.'], [$status, trim($body)]);
            $this->assertSame($tin, (string) (self::$db->query("SELECT value FROM app_config WHERE key = 'business_tin'")->fetchColumn() ?: ''), 'nothing saved');
            [$status, $headers] = self::request($owner, 'POST', 'setup/later/bir', ['csrf_token' => $csrf]);
            $this->assertSame(302, $status);
            $this->assertStringEndsWith('/setup/step/vat', $headers['location'] ?? '');
            [$status] = self::request($owner, 'POST', 'setup/save/language', ['csrf_token' => $csrf, 'language' => 'en-US:english']);
            $this->assertSame(302, $status, 'the language step: the owner\'s, saved');
            [$support] = self::support();
            [$status, , $page] = self::request($support, 'GET', 'setup/step/bir');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('<fieldset class="rpos-sectioned">', $page, 'Radiance support: every step live');
        } finally {
            self::$db->exec("UPDATE app_config SET value = '0' WHERE key = 'rpos_setup_wizard'");
        }
    }

    public function test_notices_are_read_by_the_owner_and_written_by_radiance_support(): void
    {
        [$owner, $csrf] = self::owner();
        [$status, , $page] = self::request($owner, 'GET', 'notices');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('You can look, but only Radiance can make changes here.', $page);
        $this->assertStringNotContainsString('notices/delete', $page, 'no Delete');
        $this->assertDoesNotMatchRegularExpression('#<[^>]+id="title_bar"#', $page, 'no New notice');
        $count = (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn();
        $notice = ['csrf_token' => $csrf, 'category' => 'MEMO', 'title' => 'Inventory on Friday', 'message' => 'Everyone stays until 7.', 'stock_location' => '-1'];
        [$status, $headers] = self::request($owner, 'POST', 'notices/save', $notice, true);
        $this->assertSame(403, $status);
        $this->assertSame('Only Radiance can change this. Ask Radiance support.', self::toast($headers));
        $this->assertSame($count, (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn());

        [$support, $support_csrf] = self::support();
        [, , $page] = self::request($support, 'GET', 'notices');
        $this->assertStringContainsString('id="title_bar"', $page, 'New notice');
        [$status] = self::request($support, 'POST', 'notices/save', ['csrf_token' => $support_csrf] + $notice, true);
        $this->assertSame(200, $status);
        $this->assertSame($count + 1, (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn());
        $id = (int) self::$db->query('SELECT MAX(notice_id) FROM notices')->fetchColumn();

        // the owner opens it to read: its fields disabled, no Submit
        [, , $form] = self::request($owner, 'GET', 'notices/view/' . $id, [], true);
        $this->assertStringContainsString('<fieldset id="notice_info" disabled>', $form);
        [, , $list] = self::request($owner, 'GET', 'notices/search', [], true);
        $this->assertStringNotContainsString('data-btn-submit', $list);
        [$status] = self::request($owner, 'POST', 'notices/delete', ['csrf_token' => $csrf, 'ids' => [(string) $id]], true);
        $this->assertSame(403, $status);
        $this->assertSame($count + 1, (int) self::$db->query('SELECT COUNT(*) FROM notices')->fetchColumn());
    }

    public function test_item_attributes_are_read_by_the_owner_and_written_by_radiance_support(): void
    {
        [$owner, $csrf] = self::owner();
        [$status, , $page] = self::request($owner, 'GET', 'attributes');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('You can look, but only Radiance can make changes here.', $page);
        $this->assertStringNotContainsString('attributes/delete', $page);
        $count = (int) self::$db->query('SELECT COUNT(*) FROM attribute_definitions WHERE deleted = 0')->fetchColumn();
        $definition = ['definition_name' => 'Dosage', 'definition_type' => '3', 'definition_flags' => ['1']];
        [$status, $headers] = self::request($owner, 'POST', 'attributes/save_definition', ['csrf_token' => $csrf] + $definition, true);
        $this->assertSame(403, $status);
        $this->assertSame('Only Radiance can change this. Ask Radiance support.', self::toast($headers));
        $this->assertSame($count, (int) self::$db->query('SELECT COUNT(*) FROM attribute_definitions WHERE deleted = 0')->fetchColumn());
        [, , $form] = self::request($owner, 'GET', 'attributes/view', [], true);
        $this->assertStringContainsString('<fieldset id="attribute_basic_info" disabled>', $form);

        [$support, $support_csrf] = self::support();
        [$status] = self::request($support, 'POST', 'attributes/save_definition', ['csrf_token' => $support_csrf] + $definition, true);
        $this->assertSame(200, $status);
        $this->assertSame($count + 1, (int) self::$db->query('SELECT COUNT(*) FROM attribute_definitions WHERE deleted = 0')->fetchColumn());
    }

    public function test_the_kits_v2_report_is_radiance_supports(): void
    {
        [$owner] = self::owner();
        [$status] = self::request($owner, 'GET', 'item_kits/report');
        $this->assertSame(404, $status, 'the owner: no such page');
        [, , $page] = self::request($owner, 'GET', 'item_kits');
        $this->assertStringNotContainsString('item_kits/report', $page, 'no button');
        [$support] = self::support();
        [, , $page] = self::request($support, 'GET', 'item_kits');
        $this->assertStringContainsString('item_kits/report', $page);
        [$status, , $page] = self::request($support, 'GET', 'item_kits/report');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Kits v2: what each kit will cost', $page);
        $this->assertStringContainsString('Kits v2 is off in this shop: kits ring as before.', $page, 'migration 0045 leaves it off');
        $this->assertStringContainsString('This shop has no kits.', $page);
    }
}

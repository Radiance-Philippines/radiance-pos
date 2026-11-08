<?php
use PHPUnit\Framework\TestCase;

/*
 * The employee form's Permissions tab through the real app (#177; owner, 2026-10-31: "Role first + plain switches",
 * menu place "Automatic"): on a new shop with two branches (Lacson, the first, whose permissions are *_stock; and
 * Mandalagan), the tab names the branches, has no menu group dropdowns and no SMS module; a cashier saved with the
 * branch picked once gets exactly the cashier's grants with MENU_MAP's groups and Home by itself; an employee whose
 * branches differ per part keeps them when saved untouched; a manager without Settings cannot give it whatever job is
 * posted; Radiance support's form is refused to the manager. Who holds which module is the system user's (owner,
 * 2026-11-09, core/Support::SYSTEM_ONLY): the jobs and switches here are set by Radiance support.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class EmployeesPermissionsHttpTest extends TestCase
{
    /** @var array{0: resource, 1: array}|null */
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
        self::$slug = 'rpos-perms-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Perms Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => 'Lacson',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // the second branch, as Settings > Stock locations adds one: its permissions, held by the manager
        $db->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (2, 'Mandalagan', 0)");
        foreach (['items', 'sales', 'receivings'] as $module) {
            $db->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('{$module}_Mandalagan', '$module', 2)");
            $db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('{$module}_Mandalagan', 2, '--')");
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
        foreach (glob(sys_get_temp_dir() . '/rpos-perms-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** @return array{0: int, 1: string} */
    private static function request(string $jar, string $method, string $path, array $post = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => ['HX-Request: true']] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $out];
    }

    /** @return array{0: string, 1: string} the cookie jar and the CSRF token */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-perms-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** @return array<string, string> permission => menu group */
    private static function grants(int $person_id): array
    {
        $rows = self::$db->query('SELECT permission_id, menu_group FROM grants WHERE person_id = ' . $person_id . ' ORDER BY permission_id')->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map('strval', $rows);
    }

    private static function person(string $username): int
    {
        return (int) self::$db->query("SELECT person_id FROM employees WHERE username = '$username'")->fetchColumn();
    }

    /** Radiance support, who alone gives and takes modules (core/Support::SYSTEM_ONLY): [cookie jar, CSRF token] */
    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-perms-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    public function test_the_tab_names_the_branches_and_a_cashier_is_saved_with_the_branch_picked_once(): void
    {
        [$jar, $csrf] = self::support();
        [$status, $form] = self::request($jar, 'GET', 'employees/view');
        $this->assertSame(200, $status);
        // the job, the branches by name (the first branch's permissions are *_stock), no menu group dropdowns, no SMS
        foreach (['name="perm_role" value="cashier"', 'name="perm_role" value="owner"', 'name="branches[]" value="1"', 'name="branches[]" value="2"', 'data-rpos-branches-mode', '>Lacson<', '>Mandalagan<', 'Sell and take returns', 'Cash count of their own shift', 'What is their job?'] as $needle) {
            $this->assertStringContainsString($needle, $form, $needle);
        }
        foreach (['data-rpos-menu-group', 'menu_group[', '>Stock</option>', 'value="messages"', 'value="home"', 'value="office"'] as $needle) {
            $this->assertStringNotContainsString($needle, $form, $needle);
        }
        $this->assertSame(0, preg_match('/<input[^>]+name="perm_role"[^>]+checked/', $form), 'a new employee has no job yet');

        // a cashier at Mandalagan: the boxes the Cashier job ticks, the branch once; a posted dropdown is not read
        [$status, $out] = self::request($jar, 'POST', 'employees/save', ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'password' => 'ana-password-1', 'repeat_password' => 'ana-password-1', 'language' => ':',
            'perm_role' => 'cashier', 'branches_mode' => 'all', 'branches' => ['2'], 'grants' => ['sales', 'sales_stock', 'cashups', 'giftcards', 'customers'], 'menu_group' => ['sales' => 'office']]);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('error_message_box" class="error_message_box">', $out . '', 'saved');
        $ana = self::person('anasantos');
        $this->assertGreaterThan(0, $ana, $out);
        $this->assertSame(['cashups' => 'home', 'customers' => 'home', 'giftcards' => 'home', 'home' => 'both', 'sales' => 'home', 'sales_Mandalagan' => '--'], self::grants($ana));
        // she opens as a Cashier at Mandalagan
        [, $form] = self::request($jar, 'GET', 'employees/view/' . $ana);
        $this->assertMatchesRegularExpression('/<input type="radio" name="perm_role" value="cashier" checked/', $form);
        $this->assertMatchesRegularExpression('/name="branches\[\]" value="2" data-rpos-branch="2" checked/', $form);
        $this->assertMatchesRegularExpression('/What is Ana(\'|&#0?39;|&apos;)s job\?/', $form);

        // a branch is needed for selling
        [, $out] = self::request($jar, 'POST', 'employees/save/' . $ana, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'language' => ':', 'branches_mode' => 'all', 'grants' => ['sales', 'cashups']]);
        $this->assertStringContainsString('Pick at least one branch for Sell and take returns.', $out);
        $this->assertSame('sales_Mandalagan', self::$db->query("SELECT permission_id FROM grants WHERE person_id = $ana AND permission_id LIKE 'sales_%'")->fetchColumn(), 'nothing saved');

        // an Office module brings Office with it
        self::request($jar, 'POST', 'employees/save/' . $ana, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'language' => ':', 'branches_mode' => 'all', 'branches' => ['2'], 'grants' => ['sales', 'notices']]);
        $this->assertSame(['home' => 'both', 'notices' => 'office', 'office' => 'home', 'sales' => 'home', 'sales_Mandalagan' => '--'], self::grants($ana));
    }

    public function test_branches_that_differ_per_part_stay_and_a_manager_gives_only_what_they_hold(): void
    {
        [$jar, $csrf] = self::support();
        // Ben sells at Lacson and counts stock at both: saved untouched, he keeps it
        self::request($jar, 'POST', 'employees/save', ['csrf_token' => $csrf, 'first_name' => 'Ben', 'last_name' => 'Cruz', 'username' => 'bencruz', 'password' => 'ben-password-1', 'repeat_password' => 'ben-password-1', 'language' => ':',
            'branches_mode' => 'parts', 'grants' => ['sales', 'sales_stock', 'items', 'items_stock', 'items_Mandalagan']]);
        $ben = self::person('bencruz');
        $kept = ['home' => 'both', 'items' => 'home', 'items_Mandalagan' => '--', 'items_stock' => '--', 'sales' => 'home', 'sales_stock' => '--'];
        $this->assertSame($kept, self::grants($ben));
        [, $form] = self::request($jar, 'GET', 'employees/view/' . $ben);
        $this->assertStringContainsString('name="branches_mode" value="parts"', $form);
        $this->assertStringContainsString('Their branches differ from part to part.', $form);
        // the form posted back as drawn (its enabled boxes): the same grants
        preg_match_all('/<input type="checkbox"[^>]*name="grants\[\]" value="([^"]+)"[^>]*>/', $form, $m, PREG_SET_ORDER);
        $posted = [];
        foreach ($m as $box) {
            if (str_contains($box[0], ' checked') && !str_contains($box[0], ' disabled')) {
                $posted[] = $box[1];
            }
        }
        self::request($jar, 'POST', 'employees/save/' . $ben, ['csrf_token' => $csrf, 'first_name' => 'Ben', 'last_name' => 'Cruz', 'username' => 'bencruz', 'language' => ':', 'branches_mode' => 'parts', 'grants' => $posted]);
        $this->assertSame($kept, self::grants($ben));

        // a manager without Settings: Settings is greyed out and refused, whatever job is posted
        $carla = (int) self::$db->query("SELECT MAX(person_id) + 1 FROM people")->fetchColumn();
        self::$db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ($carla, 'Carla', 'Lim', '', '', '', '', '', '', '', '', '')");
        self::$db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carlalim', ?, $carla, 0, 2, '', '')")->execute([password_hash('carla-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'office', 'employees', 'sales', 'sales_stock', 'customers'] as $permission) {
            self::$db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('$permission', $carla, '" . ($permission === 'employees' ? 'office' : (str_contains($permission, '_') ? '--' : 'home')) . "')");
        }
        [$jar2, $csrf2] = self::sign_in('carlalim', 'carla-password');
        [, $form] = self::request($jar2, 'GET', 'employees/view');
        $this->assertMatchesRegularExpression('/value="config"[^>]*disabled data-rpos-locked/', $form);
        $this->assertMatchesRegularExpression('/name="branches\[\]" value="2"[^>]*disabled data-rpos-locked/', $form);
        [, $out] = self::request($jar2, 'POST', 'employees/save', ['csrf_token' => $csrf2, 'first_name' => 'Dan', 'last_name' => 'Reyes', 'username' => 'danreyes', 'password' => 'dan-password-1', 'repeat_password' => 'dan-password-1', 'language' => ':',
            'perm_role' => 'owner', 'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'config']]);
        $this->assertStringContainsString('You cannot give a permission you do not have yourself.', $out);
        $this->assertSame(0, self::person('danreyes'));
        // nor Radiance support's own form (#124)
        [, $out] = self::request($jar2, 'GET', 'employees/view/1');
        $this->assertStringNotContainsString('name="perm_role"', $out);
    }
}

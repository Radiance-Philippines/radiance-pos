<?php
use PHPUnit\Framework\TestCase;

/*
 * Add employee, step by step (#253; owner via the PM, 2026-11-08: "yung add employee gawen na syang step by step
 * wizard", "edit stays the same"), through the real app: a new employee's form is the wizard (Information, Sign-in,
 * Job and branch, a step per permission group, Review; the rail, Next in the footer), an employee's own form keeps the
 * tabs; employees/check answers with save's own rules (People_rules, Employee_rules), each problem with the step that
 * fixes it and the step it counts from, and stores nothing; a form Save sends back opens on the first step to fix.
 * Who holds which module is the system user's (owner, 2026-11-09, core/Support::SYSTEM_ONLY): the whole wizard above is
 * Radiance support's; the owner's has no permission steps and saves one of the jobs only ("Role on add only"), and an
 * employee's Permissions tab is read-only to the owner, a save keeping them as they are.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class EmployeeWizardHttpTest extends TestCase
{
    /** @var array{0: resource, 1: array}|null */
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static string $secret = '';
    private static int $port = 0;
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-wiz-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Wizard Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => 'Lacson',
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
        foreach (glob(sys_get_temp_dir() . '/rpos-wiz-jar-*') ?: [] as $jar) {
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
        $jar = sys_get_temp_dir() . '/rpos-wiz-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** Radiance support, who alone gives and takes modules (core/Support::SYSTEM_ONLY): [cookie jar, CSRF token] */
    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-wiz-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    /** @return list<string> a job's switches as the form gives them (its radio's data-rpos-role-ids) */
    private static function role_ids(string $form, string $role): array
    {
        preg_match('/value="' . $role . '"(?: checked)? data-rpos-role-ids=\'([^\']+)\'/', $form, $m);
        TestCase::assertNotEmpty($m[1] ?? '', $role . ' offered');

        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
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

    /** @return list<string> the steps of the rail, in order, from the steps drawn in the form */
    private static function steps(string $form): array
    {
        preg_match_all('/data-rpos-wiz-step="([a-z-]+)"/', $form, $m);

        return $m[1];
    }

    /** @return list<string> the steps drawn without "hidden" (the one shown) */
    private static function shown(string $form): array
    {
        preg_match_all('/data-rpos-wiz-step="([a-z-]+)"(?! hidden)/', $form, $m);

        return $m[1];
    }

    /** @return array<string, array{step: string, after: string, message: string}> field => its problem */
    private static function check(string $jar, array $post): array
    {
        [$status, $out] = self::request($jar, 'POST', 'employees/check', $post);
        TestCase::assertSame(200, $status, $out);
        $data = json_decode($out, true);
        TestCase::assertIsArray($data, $out);
        $by = [];
        foreach ($data['errors'] as $e) {
            $by[$e['field']] = ['step' => $e['step'], 'after' => $e['after'], 'message' => $e['message']];
        }

        return $by;
    }

    public function test_a_new_employee_is_added_step_by_step_and_an_employee_is_still_edited_in_tabs(): void
    {
        [$jar] = self::support();
        [$status, $form] = self::request($jar, 'GET', 'employees/view');
        $this->assertSame(200, $status);
        $this->assertSame(['info', 'signin', 'job', 'group-selling', 'group-stock', 'group-people', 'group-money', 'group-settings', 'group-others', 'review'], self::steps($form), 'a new shop has more permissions than the five groups: Other');
        $this->assertSame(['info'], self::shown($form), 'it opens on Information alone');
        $this->assertStringContainsString('data-rpos-wiz ', $form);
        $this->assertStringContainsString('data-rpos-dialog-default="next"', $form);
        $this->assertMatchesRegularExpression('/data-rpos-dialog-buttons="\[\{&quot;id&quot;:&quot;next&quot;/', $form, 'Next alone in the footer');
        $this->assertStringContainsString('Step 1 of 10', $form);
        foreach (['>Information<', '>Sign-in<', '>Job and branch<', '>Review<'] as $name) {
            $this->assertStringContainsString($name, $form, $name);
        }
        $this->assertStringNotContainsString('data-toggle="tab"', $form, 'no tabs');
        // every field is still in the one form (Back keeps what was typed): the person, the login, the job, the switches
        foreach (['name="first_name"', 'name="username"', 'name="password"', 'name="perm_role"', 'name="branches[]"', 'value="sales"', 'value="config"'] as $needle) {
            $this->assertStringContainsString($needle, $form, $needle);
        }

        // the manager's own form: the three tabs as before, no steps
        [, $edit] = self::request($jar, 'GET', 'employees/view/' . self::person('manager'));
        $this->assertStringContainsString('data-toggle="tab"', $edit);
        $this->assertStringNotContainsString('data-rpos-wiz', $edit);
        $this->assertStringContainsString('the switches below follow', $edit);
    }

    public function test_next_asks_the_save_rules_and_stores_nothing(): void
    {
        [$jar, $csrf] = self::support();
        $people = (int) self::$db->query('SELECT COUNT(*) FROM people')->fetchColumn();

        // nothing typed: each problem with its step; the permissions' only once the last permission step is left
        $none = self::check($jar, ['csrf_token' => $csrf, 'language' => ':']);
        $this->assertSame(['step' => 'info', 'after' => 'info', 'message' => 'Type the first name.'], $none['first_name']);
        $this->assertSame('signin', $none['username']['step']);
        $this->assertSame(['step' => 'signin', 'after' => 'signin', 'message' => 'Type a password.'], $none['password']);
        $this->assertArrayNotHasKey('grants', $none, 'Home alone is allowed');

        // Information done; a username someone has, passwords that differ
        $taken = self::check($jar, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'manager', 'password' => 'ana-password-1', 'repeat_password' => 'ana-password-2', 'language' => ':']);
        $this->assertArrayNotHasKey('first_name', $taken);
        $this->assertSame('Someone already has that username. Choose another.', $taken['username']['message']);
        $this->assertSame("The two passwords aren't the same.", $taken['repeat_password']['message']);

        // selling with no branch picked: Job and branch, counted once the last permission step (Other) is left
        $branch = self::check($jar, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'password' => 'ana-password-1', 'repeat_password' => 'ana-password-1', 'language' => ':',
            'branches_mode' => 'all', 'grants' => ['sales']]);
        $this->assertSame(['step' => 'job', 'after' => 'group-others', 'message' => 'Pick at least one branch for Sell and take returns.'], $branch['grants']);

        // Reports on with no report picked: the Money step
        $reports = self::check($jar, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'password' => 'ana-password-1', 'repeat_password' => 'ana-password-1', 'language' => ':',
            'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['reports']]);
        $this->assertSame(['step' => 'group-money', 'after' => 'group-others', 'message' => 'Pick at least one report.'], $reports['grants']);

        // all of it right: no problem, and still nobody new
        $fine = self::check($jar, ['csrf_token' => $csrf, 'first_name' => 'Ana', 'last_name' => 'Santos', 'username' => 'anasantos', 'password' => 'ana-password-1', 'repeat_password' => 'ana-password-1', 'language' => ':',
            'perm_role' => 'cashier', 'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'cashups', 'customers']]);
        $this->assertSame([], $fine);
        $this->assertSame($people, (int) self::$db->query('SELECT COUNT(*) FROM people')->fetchColumn(), 'check stores nothing');
        $this->assertSame(0, self::person('anasantos'));

        // a GET, or no CSRF token, is turned away as save is
        [$status] = self::request($jar, 'GET', 'employees/check');
        $this->assertSame(405, $status);
        [$status] = self::request($jar, 'POST', 'employees/check', ['first_name' => 'Ana']);
        $this->assertNotSame(200, $status);
    }

    public function test_a_form_save_sends_back_opens_on_the_first_step_to_fix_with_every_step_open(): void
    {
        [$jar, $csrf] = self::support();
        [$status, $out] = self::request($jar, 'POST', 'employees/save', ['csrf_token' => $csrf, 'first_name' => 'Ben', 'last_name' => 'Cruz', 'username' => 'manager', 'password' => 'ben-password-1', 'repeat_password' => 'ben-password-1', 'language' => ':',
            'perm_role' => 'cashier', 'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'cashups', 'customers']]);
        $this->assertSame(200, $status);
        $this->assertSame(['signin'], self::shown($out), 'the username is on Sign-in');
        $this->assertStringContainsString('Step 2 of 10', $out);
        $this->assertStringContainsString('Someone already has that username. Choose another.', $out);
        $this->assertSame(0, preg_match('/data-rpos-wiz-go="\d+" disabled/', $out), 'every step open on the rail');
        $this->assertStringContainsString('value="Ben"', $out, 'what was typed is kept');

        // fixed, it saves as before
        self::request($jar, 'POST', 'employees/save', ['csrf_token' => $csrf, 'first_name' => 'Ben', 'last_name' => 'Cruz', 'username' => 'bencruz', 'password' => 'ben-password-1', 'repeat_password' => 'ben-password-1', 'language' => ':',
            'perm_role' => 'cashier', 'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'cashups', 'customers']]);
        $this->assertGreaterThan(0, self::person('bencruz'));
    }

    public function test_the_owner_adds_with_a_job_only_and_sees_an_employees_permissions_read_only(): void
    {
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, $form] = self::request($jar, 'GET', 'employees/view');
        $this->assertSame(200, $status);
        $this->assertSame(['info', 'signin', 'job', 'review'], self::steps($form), 'no permission steps: the switches follow the job');
        $this->assertStringContainsString('Step 1 of 4', $form);
        $this->assertStringNotContainsString('value="custom"', $form, 'no Custom job');
        $this->assertStringContainsString('value="cashier"', $form);
        $this->assertStringContainsString('value="sales"', $form, 'the switches are still in the form, hidden, for the job to tick');
        $this->assertGreaterThan(0, preg_match_all('/<section class="rpos-perms-section rpos-perms-group"/', $form), 'the switch groups are there');
        $this->assertSame(0, preg_match('/<section class="rpos-perms-section rpos-perms-group"(?![^>]*\shidden)[^>]*>/', $form), 'every switch group hidden');
        $this->assertStringContainsString('#rpos .rpos-perms-section[hidden] { display: none !important; }', (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-forms.css'),
            'and kept hidden on every step: a section is display: grid');
        $this->assertStringContainsString('The job decides what they may do; only Radiance changes single permissions.', $form, 'the job step says so');
        $this->assertStringContainsString('Pick a job: it decides what they may do.', $form);
        $this->assertStringNotContainsString('or tick them yourself', $form);
        $cashier = self::role_ids($form, 'cashier');
        $base = ['csrf_token' => $csrf, 'first_name' => 'Dina', 'last_name' => 'Reyes', 'username' => 'dinareyes', 'password' => 'dina-password-1', 'repeat_password' => 'dina-password-1', 'language' => ':',
            'branches_mode' => 'all', 'branches' => ['1']];

        // nothing picked, or a mix of switches no job is: the job step says to pick one
        $none = self::check($jar, $base);
        $this->assertSame(['step' => 'job', 'after' => 'job', 'message' => 'Pick one of the jobs. Only Radiance can turn single permissions on or off.'], $none['grants'] ?? null);
        $mix = self::check($jar, $base + ['perm_role' => 'cashier', 'grants' => array_merge($cashier, ['reports', 'reports_sales'])]);
        $this->assertSame('Pick one of the jobs. Only Radiance can turn single permissions on or off.', $mix['grants']['message'] ?? null);
        [$status, $out] = self::request($jar, 'POST', 'employees/save', $base + ['perm_role' => 'custom', 'grants' => ['sales', 'reports', 'reports_sales']]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Pick one of the jobs.', $out);
        $this->assertSame(0, self::person('dinareyes'), 'nothing saved');

        // a job exactly: saved, with the branch picked
        $this->assertSame([], self::check($jar, $base + ['perm_role' => 'cashier', 'grants' => $cashier]));
        self::request($jar, 'POST', 'employees/save', $base + ['perm_role' => 'cashier', 'grants' => $cashier]);
        $dina = self::person('dinareyes');
        $this->assertGreaterThan(0, $dina);
        $held = self::grants($dina);
        $this->assertArrayHasKey('sales', $held);
        $this->assertArrayHasKey('sales_stock', $held, 'her branch');
        $this->assertArrayNotHasKey('reports', $held);

        // her own form: Permissions read-only, with the note; a save that sends switches keeps them as they are
        [, $edit] = self::request($jar, 'GET', 'employees/view/' . $dina);
        $this->assertStringContainsString('data-toggle="tab"', $edit);
        $this->assertStringContainsString('Only Radiance can change what someone may do.', $edit);
        $this->assertMatchesRegularExpression('/<fieldset class="rpos-perms" data-rpos-perms disabled>/', $edit);
        self::request($jar, 'POST', 'employees/save/' . $dina, ['csrf_token' => $csrf, 'first_name' => 'Dina', 'last_name' => 'Reyes-Cruz', 'username' => 'dinareyes', 'password' => '', 'repeat_password' => '', 'language' => ':',
            'perm_role' => 'owner', 'branches_mode' => 'all', 'branches' => ['1', '2'], 'grants' => ['sales', 'reports', 'reports_sales', 'config', 'employees']]);
        $this->assertSame('Reyes-Cruz', (string) self::$db->query('SELECT last_name FROM people WHERE person_id = ' . $dina)->fetchColumn(), 'her information is saved');
        $this->assertSame($held, self::grants($dina), 'her permissions as they were');

        // Radiance support changes them
        [$support, $support_csrf] = self::support();
        self::request($support, 'POST', 'employees/save/' . $dina, ['csrf_token' => $support_csrf, 'first_name' => 'Dina', 'last_name' => 'Reyes-Cruz', 'username' => 'dinareyes', 'password' => '', 'repeat_password' => '', 'language' => ':',
            'branches_mode' => 'all', 'branches' => ['1'], 'grants' => array_merge($cashier, ['reports', 'reports_sales'])]);
        $this->assertArrayHasKey('reports_sales', self::grants($dina));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Support;
use Radiance\SupportPass;

/*
 * Radiance support's sign-in over HTTP (#124; owner, 2026-10-26: "switch to sso. i don't know how but allow me only me
 * as the system user / super seperate account from their db"), through Trongate, modules/guard and modules/sso, on a
 * throwaway shop under dev/tenants (made as tools/new-shop.php makes one, removed afterwards) served by `php -S` with
 * dev/router.php, which trusts the shop's own test key (the host's shops trust config/support_sso.php alone):
 * - a good pass signs in as the shop's super person: Home, with the "Signed in as Radiance support" banner on every
 *   page, the activity log's support.signed_in with the admin's email, and that name on the session's other rows;
 * - the same pass again, one for another shop, an expired one, a badly signed or broken one: 403 and a plain page that
 *   gives no reason, no session, each refusal logged with its reason;
 * - a closed shop still lets the pass in;
 * - "super" with any password gets the sign-in page's normal "The username or the password is wrong." (nothing names it);
 *   its Profile has no password to change, and a change posted by hand is refused;
 * - super is not in the shop's Employees list nor the chat's people, and has no co-worker card.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class SupportSsoHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $secret = '';
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-sso-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'SSO Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        // this shop's own key, as tools/dev-support-pass.php makes one: only the built-in server reads it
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
        @unlink(dirname(__DIR__) . '/dev/run/modes/' . self::$slug . '.json');
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-sso-jar-*') ?: [] as $jar) {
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

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-sso-jar-' . bin2hex(random_bytes(4));
    }

    private static function pass(array $over = [], ?string $secret = null): string
    {
        $claims = $over + ['v' => 1, 'aud' => 'rpos-support', 'shop' => self::$slug, 'email' => 'villenabassi@gmail.com', 'name' => 'Bassi',
            'iat' => time(), 'exp' => time() + 60, 'nonce' => bin2hex(random_bytes(16))];
        $body = SupportPass::b64url_encode((string) json_encode($claims));

        return $body . '.' . SupportPass::b64url_encode(sodium_crypto_sign_detached(SupportPass::CONTEXT . $body, (string) base64_decode($secret ?? self::$secret)));
    }

    /** Signed in as Radiance support with a fresh pass: [cookie jar, the session's CSRF token] */
    public static function support_sign_in(): array
    {
        $jar = self::jar();
        [$status, $headers] = rpos_test_support_post('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $jar, self::pass());
        TestCase::assertSame(302, $status, 'the pass signs in');
        TestCase::assertSame('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $headers['location'] ?? '');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for Radiance support');

        return [$jar, $m[1]];
    }

    /** Signed in as $username with a password: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = self::jar();
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for ' . $username);

        return [$jar, $m[1]];
    }

    /** @return list<array<string, mixed>> the log's rows of $action, oldest first */
    private static function logged(string $action): array
    {
        $st = self::$db->prepare('SELECT person_id, summary FROM rpos_activity WHERE action = ? ORDER BY activity_id');
        $st->execute([$action]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // =========================================================================================================

    public function test_a_good_pass_signs_in_as_super_with_the_banner_and_the_log(): void
    {
        $super = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'super'")->fetchColumn();
        $this->assertSame(1, $super);
        [$jar, $csrf] = self::support_sign_in();
        // the banner, on every page of the session
        foreach (['home', 'office', 'config/tab/stock', 'employees'] as $page_path) {
            [$status, , $page] = self::request($jar, 'GET', $page_path);
            $this->assertSame(200, $status, $page_path);
            $this->assertStringContainsString('data-rpos-support', $page, $page_path);
            $this->assertStringContainsString('Signed in as Radiance support', $page, $page_path);
            $this->assertStringContainsString('villenabassi@gmail.com', $page, $page_path);
        }
        // its powers are super's: the application status of Settings > General (C-034) is for Radiance support only
        [, , $page] = self::request($jar, 'GET', 'config/tab/general');
        $this->assertStringContainsString('name="application_status"', $page);
        // logged, with the admin's email; its other rows carry it too
        $rows = self::logged('support.signed_in');
        $this->assertCount(1, $rows);
        $this->assertSame([$super, 'Radiance support (villenabassi@gmail.com)'], [(int) $rows[0]['person_id'], $rows[0]['summary']]);
        [$status] = self::request($jar, 'POST', 'login/logout', ['csrf_token' => $csrf]);
        $this->assertSame(302, $status);
        $out = self::logged('auth.sign_out');
        $this->assertSame('Radiance support (villenabassi@gmail.com)', end($out)['summary']);
        // signed out: the banner and the session are gone
        [$status, $headers] = self::request($jar, 'GET', 'home');
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
        // the shop's own admin: no banner, no application status
        [$manager] = self::sign_in('manager', 'manager-password');
        [, , $page] = self::request($manager, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-support', $page);
        [, , $page] = self::request($manager, 'GET', 'config/tab/general');
        $this->assertStringNotContainsString('name="application_status"', $page);
    }

    public function test_a_used_pass_another_shops_an_expired_or_a_badly_signed_one_is_refused(): void
    {
        $refused = static function (string $pass): array {
            $jar = self::jar();
            [$status, $headers, $body] = rpos_test_support_post('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $jar, $pass);
            [$after, $where] = self::request($jar, 'GET', 'home');

            return [$status, $body, $after, $where['location'] ?? '', $headers['cache-control'] ?? ''];
        };
        $used = self::pass();
        $this->assertSame(302, rpos_test_support_post('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', self::jar(), $used)[0]);
        $other = sodium_crypto_sign_keypair();
        $cases = [
            'reused' => $used,
            'wrong_shop' => self::pass(['shop' => 'lr']),
            'expired' => self::pass(['iat' => time() - 600, 'exp' => time() - 540]),
            'bad_signature' => self::pass([], base64_encode(sodium_crypto_sign_secretkey($other))),
            'malformed' => 'not-a-pass',
        ];
        foreach ($cases as $reason => $pass) {
            [$status, $body, $after, $where, $cache] = $refused($pass);
            $this->assertSame(403, $status, $reason);
            $this->assertStringContainsString('This sign-in link did not work.', $body, $reason);
            foreach (['reused', 'wrong_shop', 'expired', 'signature', 'malformed', 'nonce'] as $detail) {
                $this->assertStringNotContainsString($detail, $body, $reason . ': no detail on the page');
            }
            $this->assertStringContainsString('no-store', $cache, $reason);
            $this->assertSame(302, $after, $reason . ': no session');
            $this->assertStringEndsWith('/login', $where, $reason);
        }
        $this->assertSame(403, $refused('')[0], 'no pass at all');
        // a pass in the address is never read by the server: the page that posts it, no session
        $jar = self::jar();
        [$status, $headers, $page] = self::request($jar, 'GET', 'sso/support?pass=' . self::pass());
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-support-pass"', $page);
        $this->assertStringContainsString("script-src 'nonce-", $headers['content-security-policy'] ?? '');
        $this->assertSame(302, self::request($jar, 'GET', 'home')[0], 'not signed in by the address');
        // each refusal logged with its reason, by no one
        $logged = array_column(self::logged('support.refused'), 'summary');
        foreach (['reused · villenabassi@gmail.com', 'wrong_shop', 'expired', 'bad_signature', 'malformed'] as $reason) {
            $this->assertContains($reason, $logged);
        }
        $this->assertSame([0], array_values(array_unique(array_map('intval', array_column(self::logged('support.refused'), 'person_id')))));
    }

    public function test_a_closed_shop_still_lets_the_pass_in(): void
    {
        $modes = dirname(__DIR__) . '/dev/run/modes';
        @mkdir($modes, 0700, true);
        file_put_contents($modes . '/' . self::$slug . '.json', json_encode(['mode' => 'ban', 'set_at' => date('c')]));
        try {
            [$status] = self::request(self::jar(), 'GET', 'login');
            $this->assertSame(403, $status, 'closed: the stop page');
            [$jar] = self::support_sign_in();
            [$status, , $page] = self::request($jar, 'GET', 'home');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('Signed in as Radiance support', $page);
            // the stop page offers no password sign-in for Radiance any more
            [, , $page] = self::request(self::jar(), 'GET', 'home');
            $this->assertStringNotContainsString('?radiance=1', $page);
        } finally {
            unlink($modes . '/' . self::$slug . '.json');
        }
    }

    public function test_supers_password_is_refused_and_none_can_be_set(): void
    {
        $this->assertSame(Support::UNUSABLE_HASH, self::$db->query("SELECT password FROM employees WHERE username = 'super'")->fetchColumn(), 'a new shop: no password');
        // even a shop whose super still had a password (a file from before migrations/0021): refused, whatever is typed
        self::$db->prepare("UPDATE employees SET password = ? WHERE username = 'super'")->execute([password_hash('super-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        try {
            foreach ([['super', 'super-password'], ['SUPER', 'super-password'], ['super', 'wrong']] as [$user, $password]) {
                $jar = self::jar();
                [, , $page] = self::request($jar, 'GET', 'login');
                preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
                [$status, $headers] = self::request($jar, 'POST', 'login/submit', ['username' => $user, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
                $this->assertSame(302, $status);
                $this->assertStringEndsWith('/login', $headers['location'] ?? '');
                [, , $page] = self::request($jar, 'GET', 'login');
                $this->assertStringContainsString('The username or the password is wrong.', $page, $user);
                $this->assertStringNotContainsString('Radiance support', $page, $user);
                [$status] = self::request($jar, 'GET', 'home');
                $this->assertSame(302, $status, 'not signed in');
            }
            $failed = array_column(self::logged('auth.failed'), 'summary');
            $this->assertContains('super · login_invalid_username_and_password', $failed, 'logged as any refused sign-in');
        } finally {
            self::$db->prepare("UPDATE employees SET password = ? WHERE username = 'super'")->execute([Support::UNUSABLE_HASH]);
        }
        // its Profile has no password to change, and one posted by hand is refused
        [$jar, $csrf] = self::support_sign_in();
        [, , $page] = self::request($jar, 'GET', 'home/profile', [], true);
        $this->assertStringContainsString('It has no password.', $page);
        $this->assertStringNotContainsString('name="current_password"', $page);
        [$status, $headers, $page] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'x', 'password' => 'a new password', 'repeat_password' => 'a new password', 'csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('It has no password.', $page);
        $this->assertSame(Support::UNUSABLE_HASH, self::$db->query("SELECT password FROM employees WHERE username = 'super'")->fetchColumn());
        // nor through its employee form: the login is locked, a posted password refused
        [, , $form] = self::request($jar, 'GET', 'employees/view/1', [], true);
        $this->assertStringContainsString('data-rpos-support-login', $form);
        [, , $page] = self::request($jar, 'POST', 'employees/save/1', ['first_name' => 'Bassan Jr.', 'last_name' => 'Saba', 'password' => 'a new password', 'repeat_password' => 'a new password', 'grants' => ['home'], 'csrf_token' => $csrf], true);
        $this->assertSame(Support::UNUSABLE_HASH, self::$db->query("SELECT password FROM employees WHERE username = 'super'")->fetchColumn());
        $this->assertSame('super', self::$db->query('SELECT username FROM employees WHERE person_id = 1')->fetchColumn());
    }

    public function test_super_is_not_one_of_the_shops_people(): void
    {
        [$manager] = self::sign_in('manager', 'manager-password');
        // the Employees list and its look-up (person 1 is "Bassan Jr. Saba" in the install)
        [, , $page] = self::request($manager, 'GET', 'employees');
        $this->assertStringContainsString('Company', $page);
        $this->assertStringNotContainsString('Bassan Jr.', $page);
        [, , $json] = self::request($manager, 'GET', 'employees/suggest?term=Bassan');
        $this->assertSame([], json_decode($json, true));
        [, , $json] = self::request($manager, 'GET', 'employees/suggest?term=super');
        $this->assertSame([], json_decode($json, true));
        // the chat's people, and no co-worker card
        [, , $page] = self::request($manager, 'GET', 'chat', [], true);
        $this->assertStringNotContainsString('Bassan Jr.', $page);
        [$status] = self::request($manager, 'GET', 'chat/person/1', [], true);
        $this->assertSame(404, $status);
        // nor for Radiance support itself
        [$support] = self::support_sign_in();
        [$status] = self::request($support, 'GET', 'chat/person/1', [], true);
        $this->assertSame(404, $status);
    }

    public function test_support_views_the_shop_as_an_employee_and_nothing_changes(): void
    {
        // #130 (owner, 2026-10-27: "mag add ng impersonate button. or bumalik sa admin.radianceph.com"; dialog: "See
        // only, no changes", "Sign out, then the admin")
        $super = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'super'")->fetchColumn();
        $manager = (int) self::$db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        self::$db->exec("INSERT INTO people (first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ('Kim', 'Cashier', '', '', '', '', '', '', '', '', '')");
        $kim = (int) self::$db->lastInsertId();
        self::$db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('kim', ?, ?, 0, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4]), $kim]);
        // the register needs a branch to sell from (#154): sales_stock, the shop's branch
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            self::$db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, ?, 'home' FROM permissions WHERE permission_id = ?")->execute([$kim, $permission]);
        }
        $count = static fn (string $table): int => (int) self::$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();

        // nobody but Radiance support's own session may
        [$cashier, $cashier_csrf] = self::sign_in('kim', 'cashier-password');
        $this->assertSame(404, self::request($cashier, 'GET', 'sso/view_as', [], true)[0]);
        $this->assertSame(404, self::request($cashier, 'POST', 'sso/view_as/' . $manager, ['csrf_token' => $cashier_csrf], true)[0]);
        $this->assertSame(404, self::request($cashier, 'POST', 'sso/leave', ['csrf_token' => $cashier_csrf])[0]);

        [$jar, $csrf] = self::support_sign_in();
        [, , $page] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('Back to admin.radianceph.com', $page);
        $this->assertMatchesRegularExpression('#hx-get="[^"]*/sso/view_as"#', $page, 'View as an employee, in the slide-over');
        [$status, , $list] = self::request($jar, 'GET', 'sso/view_as', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Kim Cashier', $list);
        $this->assertStringContainsString('sso/view_as/' . $manager, $list);
        $this->assertStringNotContainsString('sso/view_as/' . $super . '"', $list, 'never super itself');
        $this->assertSame(404, self::request($jar, 'POST', 'sso/view_as/' . $super, ['csrf_token' => $csrf], true)[0]);

        // the manager's every page opens while viewed as (the shop file read-only: nothing a page writes may break it)
        [$status, $headers] = self::request($jar, 'POST', 'sso/view_as/' . $manager, ['csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $this->assertStringEndsWith('/' . self::$slug . '/', $headers['hx-redirect'] ?? '');
        foreach (['home', 'sales', 'receivings', 'items', 'customers', 'suppliers', 'employees', 'reports', 'office', 'config/tab/general', 'cashups', 'expenses', 'activity_log', 'tutorials', 'chat'] as $path) {
            [$status, , $page] = self::request($jar, 'GET', $path);
            $this->assertContains($status, [200, 302], $path);
            if ($status === 200 && $path !== 'chat') {
                $this->assertStringContainsString('data-rpos-viewing', $page, $path . ': the viewing bar');
            }
        }
        [$status, , $page] = self::request($jar, 'GET', 'config/tab/general');
        $this->assertStringNotContainsString('name="application_status"', $page, "the manager's Settings, not super's");
        $this->assertSame(200, self::request($jar, 'POST', 'sso/stop_view', ['csrf_token' => $csrf], true)[0]);

        // as the cashier: their screens only, and every change refused, nothing written
        $sales = $count('sales');
        $presence = $count('rpos_presence');
        $activity = $count('rpos_activity');
        self::request($jar, 'POST', 'sso/view_as/' . $kim, ['csrf_token' => $csrf], true);
        [, , $page] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('Viewing as Kim Cashier', $page);
        $this->assertStringContainsString('view only, nothing changes', $page);
        $this->assertStringNotContainsString('Signed in as Radiance support', $page);
        $this->assertStringContainsString('&quot;beat&quot;:false', $page, 'not shown as online');
        [$status] = self::request($jar, 'GET', 'config/tab/general');
        $this->assertNotSame(200, $status, "the cashier has no Settings");
        $this->assertSame(200, self::request($jar, 'GET', 'sales')[0]);
        foreach ([['sales/add', ['item' => '1']], ['sales/change_mode', ['mode' => 'return']], ['chat/presence', []], ['customers/save', ['first_name' => 'X', 'last_name' => 'Y']]] as [$path, $fields]) {
            [$status, $headers, $body] = self::request($jar, 'POST', $path, $fields + ['csrf_token' => $csrf], true);
            $this->assertSame(403, $status, $path);
            $this->assertStringContainsString('View only while you view the POS as someone else', $body, $path);
            $this->assertStringContainsString('rpos-toast', $headers['hx-trigger'] ?? '', $path . ': said as a toast');
        }
        $this->assertSame($sales, $count('sales'));
        $this->assertSame($presence, $count('rpos_presence'));
        $this->assertSame($activity + 1, $count('rpos_activity'), 'only Radiance support\'s own support.viewed_as');
        $viewed = self::logged('support.viewed_as');
        $this->assertSame($super, (int) end($viewed)['person_id'], 'logged as Radiance support, never as the person viewed');

        // Itigil: Radiance support again
        [$status, $headers] = self::request($jar, 'POST', 'sso/stop_view', ['csrf_token' => $csrf], true);
        $this->assertSame(200, $status);
        $ended = self::logged('support.view_ended');
        $this->assertSame($super, (int) end($ended)['person_id']);
        [, , $page] = self::request($jar, 'GET', 'home');
        $this->assertStringContainsString('Signed in as Radiance support', $page);
        $this->assertStringNotContainsString('data-rpos-viewing', $page);

        // Bumalik sa admin while viewing: the session ends as Radiance support's, then the admin
        self::request($jar, 'POST', 'sso/view_as/' . $kim, ['csrf_token' => $csrf], true);
        [$status, $headers] = self::request($jar, 'POST', 'sso/leave', ['csrf_token' => $csrf]);
        $this->assertSame(302, $status);
        $this->assertSame('https://admin.radianceph.com/pos', $headers['location'] ?? '');
        $left = self::logged('support.left');
        $this->assertSame($super, (int) end($left)['person_id']);
        [$status, $headers] = self::request($jar, 'GET', 'home');
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
    }
}

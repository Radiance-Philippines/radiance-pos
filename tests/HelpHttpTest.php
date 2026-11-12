<?php
use PHPUnit\Framework\TestCase;

/*
 * Help / FAQ through the web server (#170, modules/help): each person sees the questions of their own screens (a
 * cashier the Kahera's and their own, the shop's admin all of them but what the shop has no screen for), the top bar's
 * Help button and the footer link reach it on every page, a question points at its tutorials, and the sign-in page has
 * its own few for whoever cannot sign in yet. A new shop on the built-in server (dev/router.php).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class HelpHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-help-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Help Test', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        // a cashier: Home and Sales only
        $db->exec("INSERT INTO people (first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ('Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $cashier = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO employees (username, password, person_id, hash_version, language, language_code) VALUES ('carla', ?, ?, 2, '', '')")->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4]), $cashier]);
        foreach ([['home', 'both'], ['sales', 'home']] as [$permission, $group]) {
            $db->prepare('INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, ?)')->execute([$permission, $cashier, $group]);
        }
        $db = null;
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
        foreach ([self::$dir] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-help-jar-*') ?: [] as $jar) {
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
    private static function request(string $jar, string $method, string $path, string $post = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** Signed in: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-help-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function ids(string $page): array
    {
        preg_match_all('/<details class="rpos-help-q" id="q-([a-z-]+)"/', $page, $m);

        return $m[1];
    }

    public function test_the_admin_has_every_question_the_shop_has_a_screen_for(): void
    {
        [$jar] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'help');
        $this->assertSame(200, $status);
        // one branch: no branch drawers, no moving stock; quotes and the time clock turned off, as a new shop starts (#210);
        // linking a phone or what took Radiance Kasama's place, by its switch (#344, core/Phones::RETIRED)
        $none = ['quote', 'branch-count', 'transfer', 'time-clock', 'time-clock-paused', \Radiance\Phones::RETIRED ? 'link-phone' : 'kasama-retired'];
        $this->assertSame(array_values(array_diff(array_keys(\Radiance\Help::ALL), $none)), self::ids($page));
        $this->assertStringContainsString('data-rpos-help-find', $page, 'the search box');
        $this->assertStringContainsString('js/rpos-help.js', $page);
        $this->assertStringContainsString('<h2 id="rpos-help-bir">BIR</h2>', $page);
        $this->assertStringContainsString('tutorials/show/bir-z"', $page, 'the Z-Reading question points at its tutorial');
        $this->assertStringContainsString('href="mailto:support@radianceph.com"', $page);
        $this->assertStringContainsString('/training"', $page, 'the admin may ask for the free training');
        // the top bar's Help button, marked as the page open, and the footer's link
        $this->assertMatchesRegularExpression('#<a class="radiance-topbar-btn rpos-help-link" href="[^"]*/help" aria-current="page">#', $page);
        $this->assertStringContainsString('class="rpos-help-footer"', $page);
        [, , $home] = self::request($jar, 'GET', 'home');
        $this->assertMatchesRegularExpression('#<a class="radiance-topbar-btn rpos-help-link" href="[^"]*/help">#', $home, 'on every page');
    }

    public function test_a_cashier_has_the_cashiers_questions_only(): void
    {
        [$jar] = self::sign_in('carla', 'cashier-password');
        [$status, , $page] = self::request($jar, 'GET', 'help');
        $this->assertSame(200, $status);
        $ids = self::ids($page);
        foreach (['ring-sale', 'sc-pwd', 'mistake', 'no-branch', 'remittance', 'password', 'chat', 'updating'] as $id) {
            $this->assertContains($id, $ids, 'a cashier has ' . $id);
        }
        foreach (['cash-count', 'add-stock', 'new-employee', 'bir-badge', 'z-reading', 'backup', 'gift-card'] as $id) {
            $this->assertNotContains($id, $ids, 'not one of their screens: ' . $id);
        }
        $this->assertStringContainsString('How do I ring a sale?', $page);
        $this->assertStringContainsString('tutorials/show/benta"', $page);
        $this->assertStringNotContainsString('tutorials/show/bir-z"', $page);
        $this->assertStringNotContainsString('/training"', $page, 'the free training is the admin\'s to ask for');
    }

    public function test_the_sign_in_page_helps_whoever_cannot_sign_in_and_help_needs_signing_in(): void
    {
        $jar = sys_get_temp_dir() . '/rpos-help-jar-' . bin2hex(random_bytes(4));
        [$status, , $page] = self::request($jar, 'GET', 'login');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-signin-help', $page);
        $this->assertStringContainsString('Can&#039;t sign in?', $page);
        $this->assertStringContainsString('This is the sign-in page of Help Test.', $page);
        foreach (\Radiance\Help::SIGNIN as $id) {
            \Radiance\Lang::use('en-US');
            \Radiance\Lang::load('rpos_help');
            $this->assertStringContainsString(htmlspecialchars(\Radiance\Lang::line(\Radiance\Help::signin_key($id) . '_q'), ENT_QUOTES), $page, $id);
        }
        $this->assertStringNotContainsString('rpos-help-link', $page, 'no top bar before signing in');
        $this->assertStringNotContainsString('Radiance support', $page, 'never named on the sign-in page');
        $this->assertStringContainsString('href="mailto:support@radianceph.com"', $page);
        [$status, $headers] = self::request($jar, 'GET', 'help');
        $this->assertSame(302, $status, 'the Help page is for whoever is signed in');
        $this->assertStringContainsString('login', $headers['location'] ?? '');
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * academy/go through the web server (radianceph docs/ACADEMY.md §API 2): without the key, this site's own pages and
 * no Academy link; with it, a 302 to the Academy with a pass signed by that key, its payload what the contract says
 * (the person, their language, their modules, the branches only for Settings), and the Help button there in a new tab.
 * The shop: the new-shop install (manager = the owner: every grant), kim (sales only).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class AcademyHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static string $key = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !function_exists('sodium_crypto_sign_detached')) {
            return;
        }
        date_default_timezone_set('Asia/Manila');
        self::$slug = 'rpos-academy-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        self::$key = self::$dir . '/academy-pass';
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nACADEMY_KEY=" . self::$key . "\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Academy Test', 'address' => 'Bacolod', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Kim', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('kim', ?, 3, 0, 2, '', '')")->execute([password_hash('kim-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock'] as $permission) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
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
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open, curl and libsodium');
        }
        @unlink(self::$key);
    }

    private static function request(string $jar, string $method, string $path, array $post = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30,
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

    private static function sign_in(string $username, string $password): string
    {
        $jar = sys_get_temp_dir() . '/rpos-academy-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);

        return $jar;
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} the payload, its encoded text, the signature */
    private static function pass(string $location): array
    {
        $prefix = 'https://academy.radianceph.com/pass?p=';
        TestCase::assertStringStartsWith($prefix, $location);
        [$encoded, $sig] = explode('.', substr($location, strlen($prefix)));
        $raw = static fn (string $s): string => (string) base64_decode(strtr($s, '-_', '+/'), true);

        return [json_decode($raw($encoded), true), $encoded, $raw($sig)];
    }

    public function test_without_the_key_this_sites_own_pages_and_no_academy_link(): void
    {
        $kim = self::sign_in('kim', 'kim-password');
        [$status, $headers] = self::request($kim, 'GET', 'academy/go?to=tutorials/benta');
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/' . self::$slug . '/tutorials/show/benta', $headers['location'] ?? '');
        [, $headers] = self::request($kim, 'GET', 'academy/go?to=help/sales');
        $this->assertStringEndsWith('/' . self::$slug . '/help', $headers['location'] ?? '');
        [, , $page] = self::request($kim, 'GET', 'sales');
        $this->assertStringNotContainsString('academy/go', $page);
        $this->assertMatchesRegularExpression('#class="radiance-topbar-btn rpos-help-link" href="[^"]*/help"#', $page);
    }

    public function test_with_the_key_a_pass_the_academy_takes(): void
    {
        $pair = sodium_crypto_sign_keypair();
        file_put_contents(self::$key, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
        chmod(self::$key, 0600);
        $public = sodium_crypto_sign_publickey($pair);

        $kim = self::sign_in('kim', 'kim-password');
        $before = time();
        [$status, $headers] = self::request($kim, 'GET', 'academy/go?to=help/sales');
        $this->assertSame(302, $status);
        $this->assertStringContainsString('no-store', $headers['cache-control'] ?? '');
        $this->assertSame('no-referrer', $headers['referrer-policy'] ?? '');
        [$payload, $encoded, $sig] = self::pass($headers['location'] ?? '');
        $this->assertTrue(sodium_crypto_sign_verify_detached($sig, 'rpos-academy-v1.' . $encoded, $public), 'signed by the key on this host');
        $this->assertSame(['v', 'aud', 'shop', 'shop_name', 'person', 'name', 'lang', 'grants', 'flags', 'branches', 'support', 'demo', 'to', 'iat', 'exp', 'nonce'], array_keys($payload));
        $this->assertSame([1, 'rpos-academy', self::$slug, 'Academy Test', 3, 'Kim Cruz', 'en'], [$payload['v'], $payload['aud'], $payload['shop'], $payload['shop_name'], $payload['person'], $payload['name'], $payload['lang']]);
        $this->assertContains('sales', $payload['grants']);
        $this->assertNotContains('config', $payload['grants'], 'only what she holds');
        $this->assertSame(['branches' => 1, 'invoices' => false, 'time_clock' => false], $payload['flags']);
        $this->assertNull($payload['branches'], 'no Settings: no branches');
        $this->assertSame([null, false, 'help/sales'], [$payload['support'], $payload['demo'], $payload['to']]);
        $this->assertEqualsWithDelta($before, $payload['iat'], 5);
        $this->assertSame($payload['iat'] + 60, $payload['exp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['nonce']);
        [, $headers] = self::request($kim, 'GET', 'academy/go?to=help/sales');
        $this->assertNotSame($payload['nonce'], self::pass($headers['location'] ?? '')[0]['nonce'], 'each pass its own nonce');
        [, $headers] = self::request($kim, 'GET', 'academy/go?to=../admin');
        $this->assertSame('home', self::pass($headers['location'] ?? '')[0]['to'], 'a place it does not know: home');

        // the owner holds Settings: the branches come too
        $owner = self::sign_in('manager', 'manager-password');
        [, $headers] = self::request($owner, 'GET', 'academy/go?to=certified');
        [$payload] = self::pass($headers['location'] ?? '');
        $this->assertSame([['id' => 1, 'name' => 'stock']], $payload['branches']);
        $this->assertContains('config', $payload['grants']);

        // the Help button: that page's questions in the Academy, in a new tab; Get certified too
        [, , $page] = self::request($kim, 'GET', 'sales');
        $this->assertMatchesRegularExpression('#<a class="radiance-topbar-btn rpos-help-link" href="[^"]*/academy/go\?to=help%2Fsales" target="_blank" rel="noopener"#', $page);
        [, , $profile] = self::request($kim, 'GET', 'home/profile');
        $this->assertStringContainsString('academy/go?to=certified', $profile);

        // a key readable by others is not trusted: this site's own pages again
        chmod(self::$key, 0644);
        [, $headers] = self::request($kim, 'GET', 'academy/go?to=help/sales');
        $this->assertStringEndsWith('/' . self::$slug . '/help', $headers['location'] ?? '');
    }

    public function test_signed_out_it_is_the_sign_in(): void
    {
        [$status, $headers] = self::request(sys_get_temp_dir() . '/rpos-academy-anon-' . bin2hex(random_bytes(4)), 'GET', 'academy/go?to=help');
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('/login', $headers['location'] ?? '');
    }
}

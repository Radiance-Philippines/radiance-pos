<?php
use PHPUnit\Framework\TestCase;

/*
 * Settings > Setup > Email with the settings Radiance Flow deploys (core/DeployedConfig, #393), through the real app on a
 * throwaway shop served by `php -S` with dev/router.php, and a fake <home>/run/config/shops/<slug>.json:
 * - the fields the file covers show its values, greyed (disabled) and "Set by Radiance"; the password's field shows no value;
 * - a save from that screen (even a forged one that posts the greyed fields) keeps the file's values AND the shop's own
 *   app_config values; the rest of the screen still saves;
 * - the shop's own values are back when the file is removed;
 * - the password appears in no page, no activity line, no database row and no server log.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class DeployedConfigHttpTest extends TestCase
{
    private const PASS = 'FAKE-s3cret-pass-do-not-print';

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';
    private static string $secret = '';
    private static string $file = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-dcfg-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        self::$file = self::$repo . '/dev/run/config/shops/' . self::$slug . '.json';
        self::$log = self::$dir . '/logs/php-errors.log'; // public/boot.php: the shop's own PHP log
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $p = proc_open([PHP_BINARY, self::$repo . '/dev/sync-e2e.php', 'make-shop', self::$slug, (string) self::$port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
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
        @unlink(self::$file);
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
        foreach (glob(sys_get_temp_dir() . '/rpos-dcfg-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
        foreach (glob(self::$repo . '/dev/run/cache/dcfg-*') ?: [] as $marker) {
            @unlink($marker);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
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

    /** @return array{0: string, 1: string} Radiance support's cookie jar and CSRF token */
    private static function support(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-dcfg-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', rpos_test_support_path(self::$secret, self::$slug));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session');

        return [$jar, $m[1]];
    }

    private static function deploy(?array $data): void
    {
        if ($data === null) {
            @unlink(self::$file);

            return;
        }
        @mkdir(dirname(self::$file), 0700, true);
        file_put_contents(self::$file, json_encode($data));
    }

    /** the <input|select ...> tag of a field in a page */
    private static function tag(string $page, string $name): string
    {
        preg_match('/<(?:input|select)\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*>/', $page, $m);

        return $m[0] ?? '';
    }

    public function test_the_email_screen_shows_what_radiance_set_greyed_and_a_save_keeps_it_and_the_shops_own(): void
    {
        [$jar, $csrf] = self::support();
        // the shop's own values, saved before Radiance sets anything
        [, $headers] = self::request($jar, 'POST', 'config/save_email', ['csrf_token' => $csrf, 'protocol' => 'sendmail', 'mailpath' => '/usr/sbin/sendmail', 'smtp_host' => 'own.example.com', 'smtp_port' => '587', 'smtp_crypto' => 'tls', 'smtp_timeout' => '5', 'smtp_user' => 'own-user', 'smtp_pass' => 'own-password'], true);
        $this->assertSame('own.example.com', self::setting('smtp_host'));
        // (the dev shop has no encryption key, so the password is stored by hand: the shop's own, which must stay as it is)
        self::pdo()->prepare("INSERT OR REPLACE INTO app_config (key, value) VALUES ('smtp_pass', ?)")->execute(['own-stored-blob']);
        $own_pass = self::setting('smtp_pass');
        [, , $page] = self::request($jar, 'GET', 'config/tab/email');
        $this->assertStringNotContainsString('Set by Radiance', $page, 'no file: the screen as it was');
        $this->assertStringNotContainsString(' disabled', self::tag($page, 'smtp_host'));
        $this->assertStringContainsString('value="own.example.com"', self::tag($page, 'smtp_host'));

        self::deploy(['version' => 1, 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_crypto' => 'ssl', 'smtp_user' => 'hello@radianceph.com', 'smtp_pass' => self::PASS, 'smtp_from' => 'hello@radianceph.com', 'smtp_from_name' => 'Radiance']);
        [, , $page] = self::request($jar, 'GET', 'config/tab/email');
        $this->assertStringContainsString('Set by Radiance', $page);
        foreach (['protocol', 'smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user', 'smtp_pass'] as $name) {
            $this->assertStringContainsString(' disabled', self::tag($page, $name), $name . ' greyed');
            $this->assertStringContainsString('data-rpos-locked', self::tag($page, $name), $name);
        }
        $this->assertStringContainsString('value="smtp.gmail.com"', self::tag($page, 'smtp_host'));
        $this->assertStringContainsString('value="465"', self::tag($page, 'smtp_port'));
        $this->assertStringContainsString('value="hello@radianceph.com"', self::tag($page, 'smtp_user'));
        $this->assertMatchesRegularExpression('/<option value="smtp" selected>/', $page);
        $this->assertMatchesRegularExpression('/<option value="ssl" selected>/', $page);
        $this->assertStringNotContainsString(' disabled', self::tag($page, 'smtp_timeout'), 'what Radiance does not set stays the shop\'s');
        $this->assertStringContainsString('hello@radianceph.com', self::tag($page, 'smtp_from_shown'));
        $this->assertStringNotContainsString('value="' . self::PASS, $page);
        $this->assertStringContainsString('<span class="glyphicon glyphicon-save rpos-icon" aria-hidden="true"></span>Save</button>', $page, 'the Save button keeps its icon');

        // a forged save that posts every field, the greyed ones too: the file's values and the shop's own both stay
        $before = self::pdo()->query('SELECT key, value FROM app_config ORDER BY key')->fetchAll(PDO::FETCH_KEY_PAIR);
        [, $headers] = self::request($jar, 'POST', 'config/save_email', ['csrf_token' => $csrf, 'protocol' => 'mail', 'mailpath' => '/usr/sbin/sendmail', 'smtp_host' => 'evil.example.com', 'smtp_port' => '25', 'smtp_crypto' => '', 'smtp_timeout' => '9', 'smtp_user' => 'evil', 'smtp_pass' => 'evil-password'], true);
        $toast = (array) (json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast'] ?? []);
        $this->assertContains($toast['type'] ?? '', ['success', 'warning']);
        $after = self::pdo()->query('SELECT key, value FROM app_config ORDER BY key')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['protocol', 'smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user', 'smtp_pass'] as $key) {
            $this->assertSame($before[$key] ?? null, $after[$key] ?? null, $key . ': the shop\'s own value is not wiped or replaced');
        }
        $this->assertSame('9', $after['smtp_timeout'], 'a field Radiance does not set still saves');
        [, , $page] = self::request($jar, 'GET', 'config/tab/email');
        $this->assertStringContainsString('value="smtp.gmail.com"', self::tag($page, 'smtp_host'), "the file's value still shows");

        // a save the page itself makes (the greyed fields are not posted)
        [, $headers] = self::request($jar, 'POST', 'config/save_email', ['csrf_token' => $csrf, 'mailpath' => '/usr/sbin/sendmail', 'smtp_timeout' => '7'], true);
        $this->assertSame('7', self::setting('smtp_timeout'));
        $this->assertSame($before['smtp_host'], self::setting('smtp_host'));

        // the file goes: the shop's own values come back
        self::deploy(null);
        [, , $page] = self::request($jar, 'GET', 'config/tab/email');
        $this->assertStringNotContainsString('Set by Radiance', $page);
        $this->assertStringContainsString('value="own.example.com"', self::tag($page, 'smtp_host'));
        $this->assertStringContainsString('value="own-user"', self::tag($page, 'smtp_user'));
        $this->assertMatchesRegularExpression('/<option value="sendmail" selected>/', $page);
        $this->assertSame($own_pass, self::setting('smtp_pass'), 'the shop\'s own password was never touched');
    }

    public function test_the_password_is_in_no_page_no_activity_line_no_row_and_no_log(): void
    {
        [$jar, $csrf] = self::support();
        self::deploy(['version' => 1, 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_user' => 'hello@radianceph.com', 'smtp_pass' => self::PASS, 'unknown_key' => self::PASS]);
        foreach (['info', 'general', 'locale', 'receipt', 'invoice', 'tax', 'stock', 'email', 'integrations', 'system_info', 'license'] as $tab) {
            [, , $page] = self::request($jar, 'GET', 'config/tab/' . $tab);
            $this->assertStringNotContainsString(self::PASS, $page, $tab);
            [, , $page] = self::request($jar, 'GET', 'config/tab/' . $tab, [], true);
            $this->assertStringNotContainsString(self::PASS, $page, $tab . ' (HTMX)');
        }
        self::request($jar, 'POST', 'config/save_email', ['csrf_token' => $csrf, 'smtp_timeout' => '6'], true);
        foreach (['home', 'sales', 'reports', 'api/ping'] as $path) {
            [, , $page] = self::request($jar, 'GET', $path);
            $this->assertStringNotContainsString(self::PASS, $page, $path);
        }
        foreach (['app_config' => 'SELECT * FROM app_config', 'activity' => 'SELECT * FROM rpos_activity'] as $what => $sql) {
            $this->assertStringNotContainsString(self::PASS, json_encode(self::pdo()->query($sql)->fetchAll()), $what);
        }
        $log = (string) @file_get_contents(self::$log);
        $this->assertStringNotContainsString(self::PASS, $log, 'the server log');
        $this->assertStringContainsString('radiance-pos deployed config', $log, 'the unknown key is said once');
        $this->assertSame(1, substr_count($log, 'unknown key "unknown_key"'), 'once, not on each request');
        self::deploy(null);
    }
}

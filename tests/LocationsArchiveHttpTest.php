<?php
use PHPUnit\Framework\TestCase;

/*
 * Settings > Stock locations over HTTP (#123; owner, 2026-10-26: "branch archive only not deleted. contact radiance
 * support to return."), through Trongate, modules/guard and the Config controller, on a throwaway shop under dev/tenants
 * (made as tools/new-shop.php makes one, removed afterwards) served by `php -S` with dev/router.php:
 * - only person 1 archives (register C-033): the shop's admin is refused (403), whatever they post;
 * - the archived branch is listed under Archived with "Contact Radiance support to restore.", for the admin without a
 *   Restore button, for Radiance support ("super") with one;
 * - only "super" restores: the admin is refused (403) by a direct POST too, as HTMX and as a plain form.
 * Radiance support signs in with a pass (#124, modules/sso): the shop trusts its own test key here (dev/router.php).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class LocationsArchiveHttpTest extends TestCase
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
        self::$slug = 'rpos-archive-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Archive Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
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
        foreach (glob(sys_get_temp_dir() . '/rpos-archive-jar-*') ?: [] as $jar) {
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

    /** Signed in as Radiance support, with a pass (#124): [cookie jar, the session's CSRF token] */
    private static function support_sign_in(): array
    {
        $jar = sys_get_temp_dir() . '/rpos-archive-jar-' . bin2hex(random_bytes(4));
        [$status] = self::request($jar, 'GET', 'sso/support?pass=' . \Radiance\SupportPass::mint(self::$secret, self::$slug, 'villenabassi@gmail.com', 'Bassi', time()));
        TestCase::assertSame(302, $status, 'Radiance support signed in');
        [, , $page] = self::request($jar, 'GET', 'config/tab/stock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for Radiance support');

        return [$jar, $m[1]];
    }

    /** Signed in as $username: [cookie jar, the session's CSRF token] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-archive-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'config/tab/stock');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);
        TestCase::assertNotEmpty($m[1] ?? '', 'a session for ' . $username);

        return [$jar, $m[1]];
    }

    private static function deleted(int $id): int
    {
        return (int) self::$db->query('SELECT deleted FROM stock_locations WHERE location_id = ' . $id)->fetchColumn();
    }

    public function test_only_person_1_archives_and_only_radiance_support_restores(): void
    {
        [$super, $csrf_super] = self::support_sign_in();
        [$admin, $csrf_admin] = self::sign_in('manager', 'manager-password');
        // a second branch, by person 1 (C-033)
        [$status] = self::request($super, 'POST', 'config/save_locations', ['stock_location' => ['1' => 'stock'], 'stock_location_new' => ['Branch 2'], 'csrf_token' => $csrf_super], true);
        $this->assertSame(200, $status);
        $id = (int) self::$db->query("SELECT location_id FROM stock_locations WHERE location_name = 'Branch 2'")->fetchColumn();
        $holders = self::$db->query("SELECT COUNT(*) FROM grants WHERE permission_id = 'sales_Branch_2'")->fetchColumn();
        $this->assertGreaterThan(0, (int) $holders);
        [, , $page] = self::request($super, 'GET', 'config/tab/stock');
        $this->assertStringContainsString('data-rpos-archive-open="rpos-archive-' . $id . '"', $page, 'person 1 is offered Archive');
        $this->assertStringContainsString('<dialog id="rpos-archive-' . $id . '"', $page, 'with its confirm');
        [, , $page] = self::request($admin, 'GET', 'config/tab/stock');
        $this->assertStringNotContainsString('data-rpos-archive-open', $page, 'the shop\'s admin is not (C-033)');

        // the admin's archive, posted by hand: refused, nothing changed
        foreach ([true, false] as $htmx) {
            [$status, $headers, $body] = self::request($admin, 'POST', 'config/archive_location/' . $id, ['csrf_token' => $csrf_admin], $htmx);
            $this->assertSame(403, $status);
            // every Settings save is the system user's (core/Support::SYSTEM_ONLY): refused before the location's own rule
            $this->assertStringContainsString($htmx ? 'rpos-toast' : 'Only Radiance can change this.', $htmx ? ($headers['hx-trigger'] ?? '') : $body);
        }
        $this->assertSame(0, self::deleted($id));

        // person 1 archives it: kept, its grants too
        [$status, $headers] = self::request($super, 'POST', 'config/archive_location/' . $id, ['csrf_token' => $csrf_super], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Branch 2 is archived.', $headers['hx-trigger'] ?? '');
        $this->assertSame(1, self::deleted($id));
        $this->assertSame($holders, self::$db->query("SELECT COUNT(*) FROM grants WHERE permission_id = 'sales_Branch_2'")->fetchColumn());
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'settings.location_archived'")->fetchColumn());

        // the admin sees it archived, the way back said, no Restore
        [, , $page] = self::request($admin, 'GET', 'config/tab/stock');
        $this->assertStringContainsString('Contact Radiance support to restore.', $page);
        $this->assertStringContainsString('Branch 2', $page);
        $this->assertStringNotContainsString('config/restore_location/', $page);
        [, , $page] = self::request($super, 'GET', 'config/tab/stock');
        $this->assertStringContainsString('config/restore_location/' . $id, $page, 'Radiance support has the button');

        // the admin's restore, posted by hand: 403 as HTMX and as a plain form, nothing changed
        foreach ([true, false] as $htmx) {
            [$status, $headers, $body] = self::request($admin, 'POST', 'config/restore_location/' . $id, ['csrf_token' => $csrf_admin], $htmx);
            $this->assertSame(403, $status, 'restore by the admin, ' . ($htmx ? 'HTMX' : 'plain'));
            $this->assertStringContainsString('Only Radiance can change this.', $htmx ? (string) json_decode($headers['hx-trigger'] ?? '{}', true)['rpos-toast']['message'] : $body);
        }
        $this->assertSame(1, self::deleted($id));

        // Radiance support restores it
        [$status, $headers] = self::request($super, 'POST', 'config/restore_location/' . $id, ['csrf_token' => $csrf_super], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Branch 2 is back.', $headers['hx-trigger'] ?? '');
        $this->assertSame(0, self::deleted($id));
        $this->assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'settings.location_restored'")->fetchColumn());
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * The bridge over HTTP, end to end through Trongate and modules/guard: a throwaway shop under dev/tenants (removed
 * afterwards) served by `php -S` with dev/router.php. Off = 404 {"error":"not_found"} as RadOSPOS; unsigned, stale and
 * replayed requests 401; plain HTTP 403; a signed manifest and page answer with RadOSPOS's JSON / CSV and headers; the
 * bridge sends no cookie and keeps no session; signing in and CSRF do not stand in its way.
 */
require_once __DIR__ . '/../modules/radiance_sync/Sync_auth.php';

final class RadianceSyncHttpTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef';

    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-sync-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::write_env(true);

        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_ospos_schema.sql'));
        $db->exec("INSERT INTO app_config (key, value) VALUES ('company', 'Bridge Test'), ('smtp_pass', 'hunter2')");
        $db->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'stock', 0)");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'A', 'B', '', '', '', '', '', '', '', '', '')");
        $db->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized) VALUES (1, 'Gauze', '-', '', 375, 1200, 0, 0)");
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
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    private static function write_env(bool $enabled): void
    {
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nRADIANCE_SYNC_ENABLED=" . ($enabled ? 'true' : 'false') . "\nRADIANCE_SYNC_SECRET=" . self::SECRET . "\n");
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function get(string $path, array $headers = [], bool $https = true): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge($headers, $https ? ['X-Forwarded-Proto: https'] : []),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** headers for a request signed as Store signs it */
    private static function signed(string $path, ?string $nonce = null, ?int $ts = null): array
    {
        $nonce ??= bin2hex(random_bytes(16));
        $ts ??= time();
        $uri = '/' . self::$slug . '/' . $path;

        return ["X-Radiance-Timestamp: $ts", "X-Radiance-Nonce: $nonce", 'X-Radiance-Signature: ' . Sync_auth::sign(self::SECRET, 'GET', $uri, (string) $ts, $nonce)];
    }

    private static function sessions(): int
    {
        return count(glob(self::$dir . '/sessions/sess_*') ?: []);
    }

    public function test_a_signed_manifest_and_page(): void
    {
        [$status, $headers, $body] = self::get('radiance_sync/manifest', self::signed('radiance_sync/manifest'));
        $this->assertSame(200, $status, $body);
        $this->assertSame('application/json', $headers['content-type']);
        $this->assertSame('no-store', $headers['cache-control']);
        $this->assertArrayNotHasKey('set-cookie', $headers, 'no session cookie');
        $manifest = json_decode($body, true);
        $this->assertSame(self::$slug, $manifest['tenant']);
        $this->assertSame('pos.sqlite', $manifest['database'], 'no MYSQL_DB_NAME in this shop\'s .env: the file\'s name');
        $this->assertSame('Bridge Test', $manifest['company']);
        $this->assertContains(['name' => 'ospos_items', 'key' => 'item_id', 'rows' => 1, 'until' => 1], $manifest['tables']);

        $path = 'radiance_sync/table?name=ospos_items&after=0&until=1&limit=20000';
        [$status, $headers, $body] = self::get($path, self::signed($path));
        $this->assertSame(200, $status, $body);
        $this->assertSame('text/csv; charset=utf-8', $headers['content-type']);
        $this->assertSame(['ospos_items', '1', '1'], [$headers['x-radiance-table'], $headers['x-radiance-next-after'], $headers['x-radiance-done']]);
        $this->assertStringEndsWith("\n" . '"Gauze","-",NULL,NULL,,"3.75","12.00","0.000","1.000","1",NULL,"0","0","0","0","0",NULL,"1.000","Each","0",' . "\n", $body);

        $path = 'radiance_sync/table?name=ospos_app_config';
        [, $headers, $body] = self::get($path, self::signed($path));
        $this->assertSame(['ospos_app_config', '0', '1'], [$headers['x-radiance-table'], $headers['x-radiance-next-after'], $headers['x-radiance-done']]);
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertSame(0, self::sessions(), 'no session file is kept');
    }

    public function test_refusals_before_any_work(): void
    {
        $this->assertSame([401, '{"error":"unauthorized"}'], array_values(array_diff_key(self::get('radiance_sync/manifest'), [1 => 1])));
        $this->assertSame(403, self::get('radiance_sync/manifest', self::signed('radiance_sync/manifest'), false)[0], 'plain HTTP');
        $stale = self::get('radiance_sync/manifest', self::signed('radiance_sync/manifest', null, time() - 301));
        $this->assertSame([401, '{"error":"unauthorized"}'], [$stale[0], $stale[2]]);
        $other = self::get('radiance_sync/manifest', self::signed('radiance_sync/table'));
        $this->assertSame(401, $other[0], 'signed for another address');
        [$status, , $body] = self::get('radiance_sync/table?name=ospos_sessions', self::signed('radiance_sync/table?name=ospos_sessions'));
        $this->assertSame([404, '{"error":"unknown_table"}'], [$status, $body]);
        [$status, , $body] = self::get('radiance_sync', self::signed('radiance_sync'));
        $this->assertSame([404, '{"error":"not_found"}'], [$status, $body]);
        $this->assertSame(0, self::sessions());
    }

    public function test_a_replayed_nonce_is_refused(): void
    {
        $nonce = bin2hex(random_bytes(16));
        $headers = self::signed('radiance_sync/manifest', $nonce);
        $this->assertSame(200, self::get('radiance_sync/manifest', $headers)[0]);
        [$status, , $body] = self::get('radiance_sync/manifest', $headers);
        $this->assertSame([401, '{"error":"unauthorized"}'], [$status, $body]);
    }

    public function test_off_is_404_as_radospos(): void
    {
        self::write_env(false);
        try {
            foreach (['radiance_sync/manifest', 'radiance_sync/table?name=ospos_items', 'radiance_sync'] as $path) {
                [$status, , $body] = self::get($path, self::signed($path));
                $this->assertSame([404, '{"error":"not_found"}'], [$status, $body], $path);
                $this->assertSame([404, '{"error":"not_found"}'], array_values(array_diff_key(self::get($path, [], false), [1 => 1])), "$path unsigned over HTTP");
            }
        } finally {
            self::write_env(true);
        }
    }
}

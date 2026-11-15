<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance ID's compare through the real app (radiance-pos #321 step 6; core/RadianceIdCompare, core/Auth::attempt): a
 * local test shop with its switch on (.env RADIANCE_ID=shadow) and a test intake key (RADIANCE_ID_TEST_INTAKE, honoured
 * only by PHP's built-in server with ENV=local), and NO Radiance ID to talk to (its address is the code's own, which a
 * test host never reaches: PHP's built-in server can't close a connection early, so the request sends nothing and only
 * queues, and the sign-in answers at once):
 *   - the sign-in page (login/submit): the right password, a wrong one and an unknown name each leave one sealed compare
 *     in the shop file; Radiance support's "super" leaves none; the answer is the same 302 as ever and never slow;
 *   - the apps (sync/signin, sync/new_password): the same;
 *   - the switch off: nothing; the typed password is in no file and no log, and the seal opens with the intake key only.
 * The shop: dev/sync-e2e.php make-shop (manager / manager-password, carla / cashier-password).
 */
final class RadianceIdCompareHttpTest extends TestCase
{
    private static ?array $server = null;
    private static int $pid = 0;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';
    private static string $log = '';
    private static string $intake = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-cmp-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
        self::$intake = sodium_crypto_box_keypair();
        self::switch(true);
        self::$log = sys_get_temp_dir() . '/rpos-cmp-http-log-' . bin2hex(random_bytes(4));
        self::$server = [proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . self::$log, '-S', '127.0.0.1:' . self::$port, self::$repo . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', self::$log, 'a'], 2 => ['file', self::$log, 'a']], $pipes), $pipes];
        self::$pid = (int) proc_get_status(self::$server[0])['pid'];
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
            if (self::$pid > 0) {
                exec('kill -TERM ' . self::$pid . ' 2>/dev/null');
            }
            proc_close(self::$server[0]);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
        foreach (array_merge([self::$log], glob(sys_get_temp_dir() . '/rpos-cmp-http-jar-*') ?: []) as $file) {
            @unlink($file);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        self::switch(true);
        self::pdo()->exec('DELETE FROM rpos_iam_compare');
    }

    private static function switch(bool $on): void
    {
        $env = 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n";
        if ($on) {
            $env .= "RADIANCE_ID=shadow\nRADIANCE_ID_TEST_INTAKE=" . base64_encode(sodium_crypto_box_publickey(self::$intake)) . "\n";
        }
        file_put_contents(self::$dir . '/.env', $env);
    }

    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p), $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** @return array{0: int, 1: string, 2: array<string, string>, 3: float} [status, body, headers, seconds] */
    private static function request(string $jar, string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]
            + ($body !== null ? [CURLOPT_POSTFIELDS => http_build_query($body)] : []));
        $began = microtime(true);
        $out = (string) curl_exec($ch);
        $took = microtime(true) - $began;
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = [];
        foreach (explode("\r\n", substr($out, 0, $size)) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $head[strtolower(trim($name))] = trim($value);
            }
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($out, $size), $head, $took];
    }

    /** The sign-in page's answer: [status, seconds, where it goes] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-cmp-http-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status, , $head, $took] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);

        return [$status, $took, $head['location'] ?? ''];
    }

    /** @return list<array{username: string, result: string, hash_version: ?int, plain: string}> what the shop queued, the seal opened */
    private function queue(): array
    {
        return array_map(function (array $r): array {
            $plain = sodium_crypto_box_seal_open((string) base64_decode((string) $r['password_sealed'], true), self::$intake);
            $this->assertIsString($plain, 'the seal opens with the intake key');
            $this->assertLessThanOrEqual(1024, strlen((string) $r['password_sealed']));

            return ['username' => (string) $r['username'], 'result' => (string) $r['result'], 'hash_version' => $r['hash_version'] === null ? null : (int) $r['hash_version'], 'plain' => $plain];
        }, self::pdo()->query('SELECT username, result, hash_version, password_sealed FROM rpos_iam_compare ORDER BY id')->fetchAll());
    }

    public function test_the_sign_in_page_queues_a_sealed_compare_and_answers_as_ever(): void
    {
        [$status, $took, $to] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(302, $status);
        $this->assertLessThan(3.0, $took, 'the answer never waits on Radiance ID');
        $this->assertStringNotContainsString('login', $to, 'signed in');
        [$status, , $to] = self::sign_in('carla', 'not-her-password');
        $this->assertSame(302, $status);
        $this->assertStringContainsString('login', $to, 'refused as ever');
        self::sign_in('nobody.here', 'nobody-password');
        self::sign_in('super', 'super-password'); // Radiance support: a name that isn't here, never compared
        $this->assertSame([
            ['username' => 'carla', 'result' => 'ok', 'hash_version' => 2, 'plain' => 'cashier-password'],
            ['username' => 'carla', 'result' => 'denied', 'hash_version' => 2, 'plain' => 'not-her-password'],
            ['username' => 'nobody.here', 'result' => 'denied', 'hash_version' => null, 'plain' => 'nobody-password'],
        ], $this->queue());
        $this->assertNothingPlain(['cashier-password', 'not-her-password', 'nobody-password', 'super-password']);
    }

    public function test_the_apps_queue_the_same_and_a_shop_that_is_off_queues_nothing(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        $sent = [];
        $signed = function (int $device, string $method, string $path, ?array $json) use ($key, &$sent): array {
            $body = $json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_SLASHES);
            $uri = '/' . self::$slug . '/' . $path;
            $request = $method . $path . $body;
            $time = $sent[$request] = min(time(), ($sent[$request] ?? PHP_INT_MAX) - 1);
            openssl_sign($method . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n", $sig, $key, OPENSSL_ALGO_SHA256);
            $headers = ['Content-Type: application/json', 'X-Rpos-Device: ' . $device, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig)];
            $ch = curl_init('http://127.0.0.1:' . self::$port . $uri);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
            $began = microtime(true);
            $out = (string) curl_exec($ch);

            return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (array) json_decode($out, true), microtime(true) - $began];
        };
        $code = self::cli(['pair-code', self::$slug])['code'];
        [$status, $r] = $signed(0, 'POST', 'sync/pair', ['code' => $code, 'public_key' => $public, 'key_store' => 'strongbox', 'name' => 'S24', 'platform' => 'android', 'app_version' => '0.1.0', 'schema' => 41]);
        $this->assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        self::pdo()->exec('DELETE FROM rpos_iam_compare');

        [$status, $r, $took] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame([200, 'password'], [$status, $r['method']]);
        $this->assertLessThan(3.0, $took);
        [$status, $r] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'app-wrong-password']);
        $this->assertSame([401, 'login'], [$status, $r['error'] ?? null]);
        [$status] = $signed($device, 'POST', 'sync/signin', ['username' => 'ghost', 'password' => 'app-ghost-password']);
        $this->assertSame(401, $status);
        $this->assertSame([
            ['username' => 'carla', 'result' => 'ok', 'hash_version' => 2, 'plain' => 'cashier-password'],
            ['username' => 'carla', 'result' => 'denied', 'hash_version' => 2, 'plain' => 'app-wrong-password'],
            ['username' => 'ghost', 'result' => 'denied', 'hash_version' => null, 'plain' => 'app-ghost-password'],
        ], $this->queue());

        // the switch off: the same sign-ins, nothing queued
        self::pdo()->exec('DELETE FROM rpos_iam_compare');
        self::switch(false);
        [$status] = $signed($device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        $this->assertSame(200, $status);
        self::sign_in('carla', 'off-page-password');
        $this->assertSame([], $this->queue());
        $this->assertNothingPlain(['cashier-password', 'app-wrong-password', 'app-ghost-password', 'off-page-password']);
    }

    public function test_a_shop_set_to_decide_where_radiance_id_is_not_set_up_signs_in_as_ever_and_never_slower(): void
    {
        // P2 (#360): RADIANCE_ID=decide, but this host has no host key (so Radiance ID can't be asked): the shop's own
        // answer, at once, on the web and in the apps' path (core/Auth is the same); the P1 compare still queues
        $env = 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\nRADIANCE_ID=decide\nRADIANCE_ID_TEST_INTAKE=" . base64_encode(sodium_crypto_box_publickey(self::$intake)) . "\n";
        file_put_contents(self::$dir . '/.env', $env);
        [$status, $took, $to] = self::sign_in('carla', 'cashier-password');
        $this->assertSame(302, $status);
        $this->assertLessThan(3.0, $took);
        $this->assertStringNotContainsString('login', $to, 'signed in');
        [, , $to] = self::sign_in('carla', 'not-her-password');
        $this->assertStringContainsString('login', $to, 'refused as ever');
        $this->assertCount(2, $this->queue());
        // the activity log says nothing about Radiance ID when it had no part
        $log = (string) self::pdo()->query("SELECT group_concat(summary, '|') FROM rpos_activity WHERE action IN ('auth.sign_in', 'auth.failed')")->fetchColumn();
        $this->assertStringNotContainsString('Radiance ID', $log);
    }

    /** @param list<string> $passwords */
    private function assertNothingPlain(array $passwords): void
    {
        self::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $bytes = (string) file_get_contents(self::$dir . '/pos.sqlite');
        foreach (['-wal', '-journal'] as $suffix) {
            $bytes .= is_file(self::$dir . '/pos.sqlite' . $suffix) ? (string) file_get_contents(self::$dir . '/pos.sqlite' . $suffix) : '';
        }
        $bytes .= is_file(self::$log) ? (string) file_get_contents(self::$log) : '';
        foreach ($passwords as $password) {
            $this->assertStringNotContainsString($password, $bytes . '', 'the shop file and the server log hold no typed password');
        }
    }
}

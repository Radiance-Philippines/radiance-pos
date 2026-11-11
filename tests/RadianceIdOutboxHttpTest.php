<?php
use PHPUnit\Framework\TestCase;

/*
 * Radiance ID's outbox through the real app (radiance-pos #321; core/RadianceIdOutbox): a local test shop with its
 * switch on (.env RADIANCE_ID=shadow) and a test intake key (RADIANCE_ID_TEST_INTAKE, honoured only by PHP's built-in
 * server with ENV=local): Profile's own password change, the md5 upgrade at the sign-in page and the new password step
 * each write one password_set, its hash sealed; with the switch off, nothing. Never a hash or a password in the
 * server's log. The shop: dev/sync-e2e.php make-shop (manager / manager-password, carla / cashier-password).
 */
final class RadianceIdOutboxHttpTest extends TestCase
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
        self::$slug = 'rpos-iam-test-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
        self::$intake = sodium_crypto_box_keypair();
        self::switch(true);
        self::$log = sys_get_temp_dir() . '/rpos-iam-http-log-' . bin2hex(random_bytes(4));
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
        foreach (array_merge([self::$log], glob(sys_get_temp_dir() . '/rpos-iam-http-jar-*') ?: []) as $file) {
            @unlink($file);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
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

    /** @return array{0: int, 1: string, 2: array<string, string>} */
    private static function request(string $jar, string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]
            + ($body !== null ? [CURLOPT_POSTFIELDS => http_build_query($body)] : []));
        $out = (string) curl_exec($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = [];
        foreach (explode("\r\n", substr($out, 0, $size)) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $head[strtolower(trim($name))] = trim($value);
            }
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), substr($out, $size), $head];
    }

    /** Signed in on the sign-in page: the jar */
    private static function sign_in(string $username, string $password): string
    {
        $jar = sys_get_temp_dir() . '/rpos-iam-http-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        TestCase::assertSame(302, $status, 'signed in as ' . $username);

        return $jar;
    }

    private static function session_token(string $jar, string $page = 'home'): string
    {
        [, $html] = self::request($jar, 'GET', $page);
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $html, $m) || preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $html, $m);

        return $m[1] ?? '';
    }

    /** @return list<array{seq: int, type: string, person: int, change: array<string, mixed>}> */
    private static function outbox(int $after = 0): array
    {
        $s = self::pdo()->prepare('SELECT seq, type, person_id, change_json FROM rpos_iam_outbox WHERE seq > ? ORDER BY seq');
        $s->execute([$after]);

        return array_map(static fn (array $r): array => ['seq' => (int) $r['seq'], 'type' => (string) $r['type'], 'person' => (int) $r['person_id'], 'change' => json_decode((string) $r['change_json'], true)], $s->fetchAll());
    }

    private function opened(array $change, int $person): string
    {
        $plain = sodium_crypto_box_seal_open((string) base64_decode((string) $change['hash_sealed'], true), self::$intake);
        $this->assertIsString($plain);
        $this->assertSame((string) self::pdo()->query('SELECT password FROM employees WHERE person_id = ' . $person)->fetchColumn(), $plain, 'the hash the shop keeps now');

        return $plain;
    }

    public function test_profile_the_md5_upgrade_and_the_new_password_step_land_in_the_outbox(): void
    {
        $this->assertSame([], self::outbox(), 'nothing yet');

        // Profile: the signed-in person's own password
        $jar = self::sign_in('carla', 'cashier-password');
        [$status] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'cashier-password', 'password' => 'new-cashier-pw-1', 'repeat_password' => 'new-cashier-pw-1'],
            ['X-CSRF-Token: ' . self::session_token($jar), 'HX-Request: true']);
        $this->assertSame(200, $status);
        $rows = self::outbox();
        $this->assertSame([['password_set', 3]], array_map(static fn (array $r): array => [$r['type'], $r['person']], $rows));
        $this->assertTrue(password_verify('new-cashier-pw-1', $this->opened($rows[0]['change'], 3)));
        $this->assertSame([2, false], [$rows[0]['change']['hash_version'], $rows[0]['change']['new_password_due']]);
        $this->assertIsInt($rows[0]['change']['password_at']);

        // the old md5 at the sign-in page: upgraded on the spot, and mirrored
        $db = self::pdo();
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (9, 'Old', 'Timer', '', '', '', '', '', '', '', '', '')");
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('oldtimer', ?, 9, 0, 1, '', '')")->execute([md5('legacy-pass')]);
        $db->exec("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 9, 'home' FROM permissions WHERE permission_id = 'home'");
        $db = null;
        $seq = $rows[0]['seq'];
        self::sign_in('oldtimer', 'legacy-pass');
        $rows = self::outbox($seq);
        $this->assertSame([['password_set', 9, 2]], array_map(static fn (array $r): array => [$r['type'], $r['person'], $r['change']['hash_version']], $rows));
        $this->assertTrue(password_verify('legacy-pass', $this->opened($rows[0]['change'], 9)));
        self::sign_in('oldtimer', 'legacy-pass');
        $this->assertCount(1, self::outbox($seq), 'once: version 2 now');

        // the new password step of a shop's admin asked for one
        $seq = $rows[0]['seq'];
        $this->assertSame(['person_id' => 2, 'due' => true], self::cli(['admin-due', self::$slug]));
        $jar = self::sign_in('manager', 'manager-password');
        $token = self::session_token($jar, 'login/new_password');
        [$status, , $head] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => 'my-own-password', 'repeat_password' => 'my-own-password', 'csrf_token' => $token]);
        $this->assertSame(302, $status, json_encode($head));
        $rows = self::outbox($seq);
        $this->assertSame([['password_set', 2, false]], array_map(static fn (array $r): array => [$r['type'], $r['person'], $r['change']['new_password_due']], $rows));
        $this->assertTrue(password_verify('my-own-password', $this->opened($rows[0]['change'], 2)));

        // the switch off: the same change writes nothing
        self::switch(false);
        try {
            $seq = $rows[0]['seq'];
            $jar = self::sign_in('carla', 'new-cashier-pw-1');
            [$status] = self::request($jar, 'POST', 'home/save_password', ['current_password' => 'new-cashier-pw-1', 'password' => 'new-cashier-pw-2', 'repeat_password' => 'new-cashier-pw-2'],
                ['X-CSRF-Token: ' . self::session_token($jar), 'HX-Request: true']);
            $this->assertSame(200, $status);
            $this->assertSame([], self::outbox($seq));
        } finally {
            self::switch(true);
        }

        // never a hash, a sealed value or a password in the server's log
        $log = is_file(self::$log) ? (string) file_get_contents(self::$log) : '';
        foreach (['$2y$', md5('legacy-pass'), 'legacy-pass', 'new-cashier-pw', 'my-own-password', 'manager-password'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
        foreach (self::pdo()->query('SELECT change_json FROM rpos_iam_outbox')->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $this->assertStringNotContainsString('$2y$', (string) $json);
            $this->assertStringNotContainsString($log === '' ? "\0" : (string) json_decode((string) $json, true)['hash_sealed'], $log);
        }
    }
}

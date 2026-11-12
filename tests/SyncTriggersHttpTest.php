<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Triggers;

/*
 * The sync's triggers only while a device is paired, through the web server (#330, batch 2; the PM's rules for the
 * device sync) and the admin's status file (#343), on a shop made as dev/sync-e2e.php makes one (the apps' end-to-end
 * tests use the same): a new shop has no trigger; a pairing makes every one before the device's copy, which carries them;
 * a change pushed from the device is logged; a second device paired and unpaired leaves them; the last one unpaired
 * takes them out, the log and its sequence as they were, the epoch on; paired again they are back and the device gets a
 * fresh copy; a copy older than the epoch is neither sent nor answered again; a shop that lost them while a device is
 * paired gets them back at the device's next request. run/status/<slug>.json counts the paired devices after each step;
 * tools/shop-status.php writes it for shops that already exist.
 */
final class SyncTriggersHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $repo = '';
    /** @var list<string> */
    private static array $remove = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$slug = 'rpos-sync-triggers-' . bin2hex(random_bytes(3));
        self::$dir = self::$repo . '/dev/tenants/' . self::$slug;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', self::$slug, (string) self::$port]);
        self::$remove[] = self::$dir;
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
        @unlink(self::status_file());
        foreach (self::$remove as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($path);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-sync-trig-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** dev/sync-e2e.php, its JSON answer */
    private static function cli(array $args): mixed
    {
        $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/dev/sync-e2e.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        TestCase::assertSame(0, $code, 'sync-e2e ' . implode(' ', $args) . ': ' . $err . $out);

        return json_decode((string) $out, true);
    }

    private static function pdo(): PDO
    {
        return new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** The dev shops' radiance-pos home is dev/ (core/ShopMode::home): dev/run/status/<slug>.json */
    private static function status_file(): string
    {
        return self::$repo . '/dev/run/status/' . self::$slug . '.json';
    }

    /** @return array<string, mixed>|null the status file, or null when there is none */
    private static function status_json(): ?array
    {
        $raw = @file_get_contents(self::status_file());

        return $raw === false ? null : json_decode($raw, true);
    }

    /** @return array{0: int, 1: int, 2: int} the log's entries, its last seq, its sqlite_sequence */
    private static function log_marks(): array
    {
        $pdo = self::pdo();

        return [
            (int) $pdo->query('SELECT COUNT(*) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query('SELECT coalesce(max(seq), 0) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query("SELECT coalesce(max(seq), 0) FROM sqlite_sequence WHERE name = 'rpos_sync_log'")->fetchColumn(),
        ];
    }

    /** @return array{0: int, 1: int, 2: bool} the sync triggers the shop has, its epoch, whether its state says it has them */
    private static function triggers(): array
    {
        $pdo = self::pdo();
        $state = Triggers::state($pdo, '');

        return [count(Triggers::present($pdo, '')), (int) $state['epoch'], (bool) $state['present']];
    }

    private static function wanted(): int
    {
        return 3 * count(Triggers::tables(self::pdo(), ''));
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(?string $jar, string $method, string $path, string $body = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ];
        if ($jar !== null) {
            $opts[CURLOPT_COOKIEJAR] = $jar;
            $opts[CURLOPT_COOKIEFILE] = $jar;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $out];
    }

    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-sync-trig-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in as ' . $username);
        [, , $page] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $page, $m);

        return [$jar, $m[1] ?? ''];
    }

    private static function key(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        return [$key, preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key'])];
    }

    /** A request signed as the device signs it: [status, headers, JSON answer or raw body] */
    private static function signed(\OpenSSLAsymmetricKey $key, int $device_id, string $method, string $path, ?array $json = null, array $headers = [], ?int $time = null): array
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $uri = '/' . self::$slug . '/' . $path;
        $time ??= time();
        $person = '';
        foreach ($headers as $h) {
            if (stripos($h, 'X-Rpos-Person:') === 0) {
                $person = trim(substr($h, strlen('X-Rpos-Person:')));
            }
        }
        openssl_sign(strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n" . $person, $sig, $key, OPENSSL_ALGO_SHA256);
        [$status, $got, $out] = self::request(null, $method, $path, $body, array_merge([
            'Content-Type: application/json', 'X-Rpos-Device: ' . $device_id, 'X-Rpos-Time: ' . $time, 'X-Rpos-Sig: ' . base64_encode($sig),
        ], $headers));
        $decoded = json_decode($out, true);

        return [$status, $got, is_array($decoded) ? $decoded : $out];
    }

    /** A device paired with a new code, the cashier signed in on it: [key, device_id, the person header] */
    private static function paired(string $name): array
    {
        $code = self::cli(['pair-code', self::$slug])['code'];
        [$key, $public] = self::key();
        [$status, , $r] = self::signed($key, 0, 'POST', 'sync/pair', [
            'code' => $code, 'public_key' => $public, 'key_store' => 'tpm', 'name' => $name, 'platform' => 'windows', 'app_version' => '0.1.0', 'schema' => 41,
        ]);
        TestCase::assertSame(200, $status, json_encode($r));
        $device = (int) $r['device_id'];
        [$status, , $r] = self::signed($key, $device, 'POST', 'sync/signin', ['username' => 'carla', 'password' => 'cashier-password']);
        TestCase::assertSame(200, $status, json_encode($r));

        return [$key, $device, ['X-Rpos-Person: 3.' . $r['person_token']]];
    }

    /** The device's copy (made at once), downloaded and unpacked: [manifest, the plain copy's path] */
    private static function copied(\OpenSSLAsymmetricKey $key, int $device, array $person, int $at): array
    {
        [$status, , $manifest] = self::signed($key, $device, 'POST', 'sync/copy', null, $person, $at);
        TestCase::assertSame(200, $status, json_encode($manifest));
        [$status, , $whole] = self::signed($key, $device, 'GET', 'sync/copy/' . $manifest['copy_id'], null, $person, $at + 1);
        TestCase::assertSame(200, $status);
        $file = sys_get_temp_dir() . '/rpos-sync-trig-copy-' . bin2hex(random_bytes(4)) . '.sqlite';
        self::$remove[] = $file;
        file_put_contents($file, gzdecode($whole));

        return [$manifest, $file];
    }

    private function assertStatus(int $paired, string $why): void
    {
        $status = self::status_json();
        $this->assertIsArray($status, 'run/status/<slug>.json is there: ' . $why);
        $this->assertSame(['v', 'paired_devices', 'at'], array_keys($status), $why);
        $this->assertSame([1, $paired], [$status['v'], $status['paired_devices']], $why);
        $this->assertEqualsWithDelta(time(), $status['at'], 60, $why);
        $this->assertSame('0644', substr(sprintf('%o', fileperms(self::status_file())), -4), 'readable by the admin: ' . $why);
        $this->assertSame([], glob(dirname(self::status_file()) . '/.' . self::$slug . '.json.*') ?: [], 'no temporary file left: ' . $why);
    }

    public function test_the_triggers_follow_the_paired_devices_and_the_status_counts_them(): void
    {
        $wanted = self::wanted();
        $this->assertGreaterThan(200, $wanted);
        // a new shop: no device, no trigger (tools/new-shop.php migrates it: 0052 settles them)
        $this->assertSame([0, 2, false], self::triggers(), 'a new shop has no device and keeps no trigger');
        $this->assertNull(self::status_json(), 'nothing paired yet, nothing written');

        // paired: every trigger made in the pairing, before any copy is asked for
        [$key, $a, $person] = self::paired('COUNTER-A');
        $this->assertSame([$wanted, 3, true], self::triggers());
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_device_copies')->fetchColumn(), 'no copy yet');
        $this->assertSame('1', (string) self::pdo()->query('SELECT enabled FROM rpos_sync_self')->fetchColumn());
        $this->assertStatus(1, 'the first device paired');

        // its copy carries them, with the pairing's epoch
        [$manifest, $copy] = self::copied($key, $a, $person, time());
        $this->assertSame(3, (int) self::pdo()->query("SELECT epoch FROM rpos_device_copies WHERE copy_id = '" . $manifest['copy_id'] . "'")->fetchColumn());
        $c = new PDO('sqlite:' . $copy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertSame([], Triggers::missing($c, ''), 'the copy has every trigger');
        $this->assertSame($wanted, count(Triggers::present($c, '')));
        $c->exec('UPDATE rpos_sync_self SET node = ' . $a);
        $c = null;

        // a sale rung on the device, logged there by the copy's triggers, pushed and logged on the server as the device's
        $sale = self::cli(['device-sell', $copy, '1:2', '20.00']);
        $this->assertNotEmpty($sale['ops'], 'the device logged its own sale');
        $ops = $sale['ops'];
        $prev = str_repeat('0', 64);
        foreach ($ops as $i => $op) {
            $ops[$i]['hash'] = $prev = \Radiance\Sync\Push::hash($prev, $op);
        }
        $token = substr($person[0], strlen('X-Rpos-Person: 3.'));
        [$status, , $r] = self::signed($key, $a, 'POST', 'sync/push', ['device' => $a, 'schema' => 41, 'core' => 'php-test', 'people' => ['3' => $token], 'ops' => $ops]);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertSame(count($ops), (int) self::pdo()->query('SELECT COUNT(*) FROM rpos_sync_log WHERE origin = ' . $a)->fetchColumn(), 'the pushed change is logged on the server');

        // a second device: the triggers stay as they are
        [$key_b, $b] = self::paired('COUNTER-B');
        $this->assertSame([$wanted, 3, true], self::triggers(), 'already there: nothing made, the epoch the same');
        $this->assertStatus(2, 'two devices');
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status] = self::request($jar, 'POST', 'devices/revoke/' . $b, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertSame([$wanted, 3, true], self::triggers(), 'one of two unpaired: they stay');
        $this->assertStatus(1, 'one of two unpaired');
        [$status, , $r] = self::signed($key_b, $b, 'GET', 'sync/hello');
        $this->assertSame([401, 'revoked'], [$status, $r['error']]);

        // the last one unpaired: every trigger out, the log and its sequence as they were, the epoch on
        $marks = self::log_marks();
        $this->assertGreaterThan(0, $marks[0]);
        [$status] = self::request($jar, 'POST', 'devices/revoke/' . $a, '', ['X-CSRF-Token: ' . $csrf, 'HX-Request: true']);
        $this->assertSame(200, $status);
        $this->assertSame([0, 4, false], self::triggers());
        $this->assertSame($marks, self::log_marks(), 'the log and its sequence untouched');
        $this->assertSame('0', (string) self::pdo()->query('SELECT enabled FROM rpos_sync_self')->fetchColumn());
        $this->assertStatus(0, 'the last device unpaired');
        // the browser's change now logs nothing (no trigger), and is still saved
        self::cli(['web-price', self::$slug, '1', '7.75']);
        $this->assertSame($marks, self::log_marks());

        // paired again: the triggers back, a fresh copy at the new epoch, the log going on from its sequence
        [$key_c, $c_id, $person_c] = self::paired('COUNTER-C');
        $this->assertSame([$wanted, 5, true], self::triggers());
        $this->assertStatus(1, 'paired again');
        [$fresh, $fresh_file] = self::copied($key_c, $c_id, $person_c, time());
        $this->assertNotSame($manifest['copy_id'], $fresh['copy_id']);
        $this->assertSame(5, (int) self::pdo()->query("SELECT epoch FROM rpos_device_copies WHERE copy_id = '" . $fresh['copy_id'] . "'")->fetchColumn());
        $this->assertSame([], Triggers::missing(new PDO('sqlite:' . $fresh_file), ''));
        self::cli(['web-price', self::$slug, '1', '8.00']);
        $after = self::log_marks();
        $this->assertGreaterThan($marks[0], $after[0], 'logged again');
        $this->assertSame($marks[1] + 1, (int) self::pdo()->query('SELECT min(seq) FROM rpos_sync_log WHERE seq > ' . $marks[1])->fetchColumn(), 'the next entry\'s seq follows the last one: never one given twice');
        $this->assertSame($after[1], $after[2]);
        $this->assertSame(1, (int) self::pdo()->query("SELECT COUNT(*) FROM rpos_sync_log WHERE tbl = 'items' AND op = 'U' AND seq > " . $marks[1])->fetchColumn(), 'the browser\'s price logged once paired again');

        // a copy older than the shop's epoch (made before a drop and a create) is neither sent nor answered again
        self::pdo()->exec("UPDATE rpos_device_copies SET epoch = 4 WHERE copy_id = '" . $fresh['copy_id'] . "'");
        [$status, , $r] = self::signed($key_c, $c_id, 'GET', 'sync/copy/' . $fresh['copy_id'], null, $person_c, time() + 3);
        $this->assertSame([404, 'no_copy'], [$status, $r['error']], 'not sent');
        self::pdo()->exec('DELETE FROM rpos_device_copy_makes WHERE device_id = ' . $c_id);
        [$status, , $r] = self::signed($key_c, $c_id, 'POST', 'sync/copy', null, $person_c, time() + 4);
        $this->assertSame(200, $status, json_encode($r));
        $this->assertNotSame($fresh['copy_id'], $r['copy_id'], 'not answered again: a new copy');
        $this->assertSame(5, (int) self::pdo()->query("SELECT epoch FROM rpos_device_copies WHERE copy_id = '" . $r['copy_id'] . "'")->fetchColumn());

        // a shop that lost them while a device is paired (paired by the release before, between the migration and the
        // switch) gets them back at the device's next request, before anything of it is taken
        $pdo = self::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        Triggers::drop($pdo, '');
        $pdo->exec('COMMIT');
        $pdo = null;
        $this->assertSame([0, 6, false], self::triggers());
        [$status] = self::signed($key_c, $c_id, 'GET', 'sync/hello', null, [], time() + 5);
        $this->assertSame(200, $status);
        $this->assertSame([$wanted, 7, true], self::triggers());
    }

    /** tools/shop-status.php: the file for shops that already exist, one or every one (RPOS_HOME) */
    public function test_the_tool_writes_the_status_of_existing_shops(): void
    {
        $home = sys_get_temp_dir() . '/rpos-status-home-' . bin2hex(random_bytes(4));
        self::$remove[] = $home;
        mkdir($home . '/tenants/with-one', 0700, true);
        mkdir($home . '/tenants/old-line', 0700, true);
        $one = new PDO('sqlite:' . $home . '/tenants/with-one/pos.sqlite');
        $one->exec((string) Triggers::head((string) file_get_contents(self::$repo . '/migrations/0041_device_sync.sql')));
        $one->exec("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at) VALUES (1, 'k', 'u', '2026-11-12 09:00:00'), (2, 'k', 'u', '2026-11-12 09:00:00')");
        $one->exec("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at, revoked_at) VALUES (3, 'k', 'u', '2026-11-12 09:00:00', '2026-11-12 10:00:00')");
        $one = null;
        // a shop on the current line, before 0041: no device table, no device
        $old = new PDO('sqlite:' . $home . '/tenants/old-line/pos.sqlite');
        $old->exec('CREATE TABLE app_config (key TEXT PRIMARY KEY, value TEXT)');
        $old = null;
        $run = static function (array $args) use ($home): array {
            $p = proc_open(array_merge([PHP_BINARY, self::$repo . '/tools/shop-status.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => $home] + getenv());
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);

            return [proc_close($p), $out, $err];
        };
        $this->assertSame(2, $run([])[0], 'usage');
        [$code, $out] = $run(['with-one']);
        $this->assertSame([0, "with-one: 2 paired devices\n"], [$code, $out]);
        $this->assertSame(['v' => 1, 'paired_devices' => 2], array_intersect_key(json_decode((string) file_get_contents($home . '/run/status/with-one.json'), true), ['v' => 1, 'paired_devices' => 1]));
        $this->assertFileDoesNotExist($home . '/run/status/old-line.json');
        [$code, $out] = $run(['--all']);
        $this->assertSame([0, "old-line: 0 paired devices\nwith-one: 2 paired devices\n"], [$code, $out]);
        $this->assertSame(0, json_decode((string) file_get_contents($home . '/run/status/old-line.json'), true)['paired_devices']);
        $this->assertSame('0644', substr(sprintf('%o', fileperms($home . '/run/status/old-line.json')), -4));
        [$code, , $err] = $run(['no-such-shop']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no-such-shop: not written', $err);
    }
}

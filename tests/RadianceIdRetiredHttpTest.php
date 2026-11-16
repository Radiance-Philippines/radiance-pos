<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceIdCache;

/*
 * The offline part of IAM P3a's proof (T19; radiance-pos #366), END TO END through the real app: a local test shop on PHP's built-in
 * server (dev/router.php, dev/sync-e2e.php make-shop) with RADIANCE_ID=retired and the test settings that point it at the stateful
 * stand-in Radiance ID (RADIANCE_ID_TEST_URL, _ANSWER, _HOME, _INTAKE: honoured only by the built-in server with ENV=local), the
 * retirement and the step back run by the real tools (tests/fixtures/iam_tool_runner.php), and what a person does in the browser:
 *   retire -> sign in: yes / no / paused / limited / Radiance ID unreachable -> the cache / cache missing (its own words) ->
 *   a write-first change: Radiance ID down (nothing changed, "try again in a minute"), then up (the change made, the marker kept,
 *   Radiance ID has the password) -> the step back: the shop signs people in on its own record again, Radiance ID down or not.
 * The shop's name is `lmt` (the stand-in's), so a dev/tenants/lmt already there skips the test.
 * Never a real shop, never a real Radiance ID. The run book's go-live on /test repeats this by hand after the owner's dialog.
 */
require_once __DIR__ . '/IamP3Case.php';

final class RadianceIdRetiredHttpTest extends IamP3Case
{
    private static string $repo = '';
    private static string $dir = '';
    private static int $app_port = 0;
    private static ?array $app = null;
    private static int $app_pid = 0;
    private static string $app_log = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$server === null) {
            return;
        }
        self::$repo = dirname(__DIR__);
        self::$dir = self::$repo . '/dev/tenants/lmt';
        if (file_exists(self::$dir)) {
            self::$app = null;

            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$app_port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::cli(['make-shop', 'lmt', (string) self::$app_port]);
        mkdir(self::$root . '/tenants', 0700, true);
        symlink(self::$dir, self::$root . '/tenants/lmt');
        self::env("RADIANCE_ID=retired\n");
        self::$app_log = self::$root . '/app.log';
        self::$app = [proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . self::$app_log, '-S', '127.0.0.1:' . self::$app_port, self::$repo . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', self::$app_log, 'a'], 2 => ['file', self::$app_log, 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => (string) getenv('PATH')]), $pipes];
        self::$app_pid = (int) proc_get_status(self::$app[0])['pid'];
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$app_port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$app !== null) {
            if (self::$app_pid > 0) {
                exec('pkill -TERM -P ' . self::$app_pid . ' 2>/dev/null; kill -TERM ' . self::$app_pid . ' 2>/dev/null');
            }
            proc_close(self::$app[0]);
            if (self::$dir !== '' && is_dir(self::$dir)) {
                exec('rm -rf ' . escapeshellarg(self::$dir));
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-p3-http-jar-*') ?: [] as $file) {
            @unlink($file);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$app === null) {
            $this->markTestSkipped('needs a free dev/tenants/lmt, proc_open and curl');
        }
    }

    private static function env(string $switch): void
    {
        $env = 'BASE_URL=http://127.0.0.1:' . self::$app_port . "/lmt/\nENV=local\nDB_DRIVER=sqlite\n" . $switch
            . 'RADIANCE_ID_TEST_INTAKE=' . base64_encode(sodium_crypto_box_publickey(self::$intake)) . "\n"
            . 'RADIANCE_ID_TEST_URL=http://127.0.0.1:' . self::$port . "\n"
            . 'RADIANCE_ID_TEST_ANSWER=' . base64_encode(sodium_crypto_sign_publickey(self::$answer)) . "\n"
            . 'RADIANCE_ID_TEST_HOME=' . self::$root . "\n";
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

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 10000');

        return $pdo;
    }

    /** @return array{0: int, 1: string} [code, output] */
    private function tool(string $what): array
    {
        $config = json_encode(['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
        $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/iam_tool_runner.php', $what, self::$root, 'lmt'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['IAM_TEST_CONFIG' => $config, 'PATH' => (string) getenv('PATH')]);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($p), $out];
    }

    /** @return array{0: int, 1: string, 2: array<string, string>} */
    private static function request(string $jar, string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$app_port . '/lmt/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_CUSTOMREQUEST => $method]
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

    /** @return array{0: bool, 1: string, 2: string} [signed in, the sign-in page's words, the cookie jar] */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-p3-http-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [, , $head] = self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        $where = $head['location'] ?? '';
        $signed = $where !== '' && !str_contains($where, 'login');
        $words = '';
        if (!$signed) {
            [, $login] = self::request($jar, 'GET', 'login');
            $words = html_entity_decode(strip_tags($login), ENT_QUOTES | ENT_HTML5);
        }

        return [$signed, $words, $jar];
    }

    /** @return list<string> */
    private function shop_activity(): array
    {
        return array_map(static fn (array $r): string => $r['action'] . ': ' . $r['summary'], $this->pdo()->query('SELECT action, summary FROM rpos_activity ORDER BY activity_id')->fetchAll());
    }

    private function last(string $action): string
    {
        $found = array_values(array_filter($this->shop_activity(), static fn (string $l): bool => str_starts_with($l, $action . ':')));

        return (string) end($found);
    }

    public function test_the_drill_retire_sign_in_every_way_a_change_written_first_and_the_step_back(): void
    {
        $epoch = (string) $this->pdo()->query('SELECT epoch FROM rpos_iam_epoch')->fetchColumn();
        $this->state()->exec('DELETE FROM shops');
        $this->state()->prepare('INSERT INTO shops (slug, epoch, last, imported, cache_seq, retired_in_effect) VALUES (?, ?, 0, 1, 0, 0)')->execute(['lmt', $epoch]);

        // ---- retire (the shop's admin is still asked for a new password, as a new shop's is)
        self::cli(['admin-due', 'lmt']);
        [$code, $out] = $this->tool('retire');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('the shop is Retired from the next request', $out);
        $this->assertSame(RadianceIdCache::MARKER, $this->pdo()->query("SELECT password FROM employees WHERE username = 'manager'")->fetchColumn());

        // ---- sign in: yes
        [$in, , $jar] = self::sign_in('carla', 'cashier-password');
        $this->assertTrue($in, 'Radiance ID says yes: in, as the answer\'s person');
        $this->assertStringEndsWith('carla · password · Radiance ID', $this->last('auth.sign_in'));
        // no
        [$in, $words] = self::sign_in('carla', 'not-her-password');
        $this->assertFalse($in);
        $this->assertStringNotContainsString("Signing in isn't possible", $words);
        $this->assertSame(0, (int) $this->pdo()->query('SELECT c_cache FROM rpos_iam_cache_state')->fetchColumn(), 'never the cache on a no');
        // paused
        $this->rid_set(3, ['paused' => 1]);
        [$in] = self::sign_in('carla', 'cashier-password');
        $this->assertFalse($in);
        $this->assertStringEndsWith('paused in Radiance ID', $this->last('auth.failed'));
        $this->rid_set(3, ['paused' => 0]);
        // limited: the contract's words, a wrong password's neither
        $this->setting('limited', '600');
        [$in, $words] = self::sign_in('carla', 'cashier-password');
        $this->assertFalse($in);
        $this->assertStringContainsString('Too many tries. Try again in 10 minutes.', $words);
        $this->setting('limited', null);

        // ---- Radiance ID unreachable: the cache answers; a pause set in IAM reaches it within a pull (the cron's minute)
        $this->assertSame(0, $this->tool('send')[0]);
        $this->setting('down', '1');
        [$in] = self::sign_in('carla', 'cashier-password');
        $this->assertTrue($in, 'the cache answers');
        $this->assertStringEndsWith('carla · password · cache', $this->last('auth.sign_in'));
        $this->assertGreaterThanOrEqual(1, (int) $this->pdo()->query('SELECT c_cache FROM rpos_iam_cache_state')->fetchColumn());
        // ... a pause set in IAM reaches the cache by the next pull and refuses within the minute, Radiance ID still down
        $this->setting('down', null);
        $this->rid_set(3, ['paused' => 1]);
        $this->assertSame(0, $this->tool('send')[0]);
        $this->setting('down', '1');
        [$in] = self::sign_in('carla', 'cashier-password');
        $this->assertFalse($in);
        $this->assertStringEndsWith('paused (cache)', $this->last('auth.failed'));
        $this->setting('down', null);
        $this->rid_set(3, ['paused' => 0]);
        $this->assertSame(0, $this->tool('send')[0]);
        $this->setting('down', '1');
        // ... cache missing: its own words, never "wrong"
        $key = (string) file_get_contents(RadianceIdCache::key_path(self::$root, 'lmt'));
        unlink(RadianceIdCache::key_path(self::$root, 'lmt'));
        [$in, $words] = self::sign_in('carla', 'cashier-password');
        $this->assertFalse($in);
        $this->assertStringContainsString("Signing in isn't possible right now. Try again in a few minutes.", $words);
        file_put_contents(RadianceIdCache::key_path(self::$root, 'lmt'), $key);
        chmod(RadianceIdCache::key_path(self::$root, 'lmt'), 0600);
        $this->assertGreaterThanOrEqual(1, (int) $this->pdo()->query('SELECT c_cache_missing FROM rpos_iam_cache_state')->fetchColumn());

        // ---- a change written first: refused while Radiance ID is down (the owner's new-password step, as the shop asks it of its admin)
        [$in, , $jar] = self::sign_in('manager', 'manager-password');
        $this->assertTrue($in, 'the admin signs in on the cache while Radiance ID is down');
        $this->assertStringEndsWith('manager · password · cache', $this->last('auth.sign_in'));
        $post = function (string $jar, string $new): string {
            [, $page] = self::request($jar, 'GET', 'login/new_password');
            preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
            [, $body] = self::request($jar, 'POST', 'login/new_password', ['current_password' => 'manager-password', 'password' => $new, 'repeat_password' => $new, 'csrf_token' => $m[1] ?? '']);

            return html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5);
        };
        $words = $post($jar, 'manager-new-password');
        $this->assertStringContainsString("The account change can't be saved right now. Nothing was changed. Try again in a minute.", $words);
        $this->assertSame(RadianceIdCache::MARKER, $this->pdo()->query("SELECT password FROM employees WHERE username = 'manager'")->fetchColumn());
        $this->assertNotNull($this->pdo()->query('SELECT new_password_due FROM rpos_person_auth WHERE person_id = 2')->fetchColumn(), 'still asked');
        $this->assertGreaterThanOrEqual(1, (int) $this->pdo()->query('SELECT c_change_wait FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertTrue(password_verify('manager-password', (string) $this->state()->query('SELECT hash FROM people WHERE person = 2')->fetchColumn()));
        // ... and made once Radiance ID is back: its password, the marker here, the entry in the cache
        $this->setting('down', null);
        $this->state()->exec('UPDATE shops SET cache_seq = cache_seq'); // (nothing: Radiance ID is simply up)
        $this->pdo()->exec('UPDATE rpos_iam_decide SET skip_until = 0, fails = 0');
        $post($jar, 'manager-new-password');
        $this->assertTrue(password_verify('manager-new-password', (string) $this->state()->query('SELECT hash FROM people WHERE person = 2')->fetchColumn()), 'Radiance ID has the new password');
        $this->assertSame(RadianceIdCache::MARKER, $this->pdo()->query("SELECT password FROM employees WHERE username = 'manager'")->fetchColumn(), 'no hash here');
        $this->assertNull($this->pdo()->query('SELECT new_password_due FROM rpos_person_auth WHERE person_id = 2')->fetchColumn());
        $this->assertStringEndsWith('Radiance ID', $this->last('auth.new_password'));
        [$in] = self::sign_in('manager', 'manager-new-password');
        $this->assertTrue($in);
        $this->assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM rpos_iam_outbox')->fetchColumn());

        // ---- the step back: the shop signs people in on its own record again, Radiance ID down or not
        [$code, $out] = $this->tool('back');
        $this->assertSame(0, $code, $out);
        $this->assertTrue(password_verify('manager-new-password', (string) $this->pdo()->query("SELECT password FROM employees WHERE username = 'manager'")->fetchColumn()));
        $this->setting('down', '1');
        [$in] = self::sign_in('carla', 'cashier-password');
        $this->assertTrue($in, 'at Decides again, on the shop\'s own record, with Radiance ID down');
        $this->assertStringEndsWith('local fallback (unreachable)', $this->last('auth.sign_in'));
        [$in] = self::sign_in('manager', 'manager-new-password');
        $this->assertTrue($in);
        // and no password, hash or sealed value in what the app logged
        $this->assertStringNotContainsString('cashier-password', (string) file_get_contents(self::$app_log));
        $this->assertStringNotContainsString('manager-new-password', (string) file_get_contents(self::$app_log) . (string) file_get_contents(self::$log));
    }
}

<?php
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Radiance\Auth;
use Radiance\RadianceId;
use Radiance\RadianceIdCompare;
use Radiance\RadianceIdOutbox;
use Radiance\Sync\Triggers;

/*
 * Radiance ID's compare after a password sign-in (radiance-pos #321 step 6; migrations/0057, core/RadianceIdCompare;
 * radianceph docs/IAM.md §API 6) against a stand-in Radiance ID on PHP's built-in server (tests/fixtures/
 * fake_radiance_id.php, which checks the admin's ShadowCompare fields and opens the seal):
 *   - a password sign-in (core/Auth::attempt: the web's and the apps') on a Shadow shop queues ONE sealed compare: ok,
 *     denied for a wrong password and for an unknown name, the hash version as it was BEFORE an md5 upgrade; the plain
 *     password is in no table, file or log, and the seal opens only with the intake key;
 *   - nothing for the demo, a shop whose switch is off or without Radiance ID's key, Radiance support, an access key's
 *     name, reCAPTCHA, unpaid or stopped answers, or a passkey (only Auth::attempt calls record());
 *   - the sign-in never talks to Radiance ID: a slow stand-in changes nothing for it; the compare leaves AFTER the answer
 *     (the connection closed first), only when the account-change outbox is empty, and a host that can't close the
 *     connection sends nothing from the request;
 *   - the sender side: acknowledged compares are deleted, a Radiance ID that is down or slow (3 s) leaves them, one it
 *     calls wrong drops them, two senders never take the same one, and the queue is bounded in size, age and tries.
 */
require_once __DIR__ . '/../modules/people/lib/People_store.php';

final class RadianceIdCompareTest extends TestCase
{
    private static ?array $server = null;
    private static int $pid = 0;
    private static int $port = 0;
    private static string $root = '';
    private static string $state = '';
    private static string $log = '';
    private static string $intake = '';
    private static string $answer = '';

    /** @var list<string> */
    private array $files = [];
    /** @var list<string> */
    private array $groups = [];
    private string $errors = '';
    private string $previous_log = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$root = sys_get_temp_dir() . '/rpos-iam-compare-' . bin2hex(random_bytes(4));
        mkdir(self::$root . '/run/keys', 0700, true);
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/iam-keys.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => self::$root, 'PATH' => (string) getenv('PATH')]);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p));
        TestCase::assertSame(1, preg_match('/^public key: (\S+)$/m', $out, $m));
        self::$intake = sodium_crypto_box_keypair();
        self::$answer = sodium_crypto_sign_keypair();
        self::$state = self::$root . '/fake-rid.sqlite';
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE shops (slug TEXT PRIMARY KEY, imported INTEGER NOT NULL DEFAULT 0, last INTEGER NOT NULL DEFAULT 0, epoch TEXT)');
        $db->exec('CREATE TABLE nonces (nonce TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE applied (id INTEGER PRIMARY KEY, shop TEXT, seq INTEGER, type TEXT, person INTEGER, sealed INTEGER, opened INTEGER)');
        $db->exec('CREATE TABLE calls (id INTEGER PRIMARY KEY, path TEXT, at INTEGER, bytes INTEGER, status INTEGER, error TEXT, changes INTEGER, first_seq INTEGER, epoch TEXT)');
        $db->exec('CREATE TABLE imports (id INTEGER PRIMARY KEY, shop TEXT, batch TEXT, epoch TEXT, outbox_seq INTEGER, people INTEGER, opened INTEGER, restarted INTEGER)');
        $db->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
        $db->exec('CREATE TABLE compares (id INTEGER PRIMARY KEY, shop TEXT, username TEXT, result TEXT, hash_version INTEGER, address TEXT, at INTEGER, method TEXT, pw_len INTEGER, pw_sha TEXT)');
        $db = null;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$log = self::$root . '/fake-rid.log';
        self::$server = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/fake_radiance_id.php'], [0 => ['pipe', 'r'], 1 => ['file', self::$log, 'a'], 2 => ['file', self::$log, 'a']], $pipes, null, [
            'PHP_CLI_SERVER_WORKERS' => '4',
            'FAKE_RID_DB' => self::$state,
            'FAKE_RID_POS' => $m[1],
            'FAKE_RID_ANSWER' => base64_encode(sodium_crypto_sign_secretkey(self::$answer)),
            'FAKE_RID_INTAKE' => base64_encode(self::$intake),
            'PATH' => (string) getenv('PATH'),
        ]), $pipes];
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
                exec('pkill -TERM -P ' . self::$pid . ' 2>/dev/null; kill -TERM ' . self::$pid . ' 2>/dev/null');
            }
            proc_close(self::$server[0]);
        }
        if (self::$root !== '') {
            exec('rm -rf ' . escapeshellarg(self::$root));
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        date_default_timezone_set('Asia/Manila');
        \Radiance\AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '0']);
        $this->errors = sys_get_temp_dir() . '/rpos-iam-compare-errors-' . bin2hex(random_bytes(4));
        $this->previous_log = (string) ini_set('error_log', $this->errors);
        $this->state()->exec('DELETE FROM shops; DELETE FROM calls; DELETE FROM settings; DELETE FROM compares');
        $this->state()->prepare('INSERT INTO shops (slug, imported, last, epoch) VALUES (?, 1, 0, ?)')->execute(['lmt', 'epoch-epoch-epoch-1']);
        $this->on();
        RadianceIdCompare::use_shop('lmt');
    }

    protected function tearDown(): void
    {
        RadianceIdOutbox::use_switch(null);
        RadianceId::forget();
        RadianceIdCompare::use_finisher(null);
        RadianceIdCompare::use_shop(null);
        ini_set('error_log', $this->previous_log);
        @unlink($this->errors);
        foreach ($this->groups as $group) {
            Db::disconnect($group);
        }
        foreach ($this->files as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    private function on(string $url = ''): void
    {
        RadianceIdOutbox::use_switch(true);
        RadianceId::use(['url' => $url !== '' ? $url : 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
    }

    private function state(): PDO
    {
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 10000');

        return $db;
    }

    /** @return list<array<string, mixed>> what the stand-in recorded */
    private function recorded(): array
    {
        return $this->state()->query('SELECT shop, username, result, hash_version, address, at, method, pw_len, pw_sha FROM compares ORDER BY id')->fetchAll();
    }

    private function calls(): int
    {
        return (int) $this->state()->query("SELECT COUNT(*) FROM calls WHERE path = '/iam/shadow/compare'")->fetchColumn();
    }

    /** A test shop file with the tests' shop_ prefix, up to 0057 */
    private function db(bool $queue = true): Db
    {
        \Radiance\Support::forget();
        \Radiance\AccessKey::forget();
        $root = dirname(__DIR__);
        $file = $this->files[] = sys_get_temp_dir() . '/rpos-iam-compare-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($this->groups[] = 'iam_compare_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require $root . '/core/schema_map.php');
        $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
        $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents($root . '/migrations/0041_device_sync.sql'))));
        foreach (array_merge(['0046_passkeys.sql', '0048_google_signin.sql', '0049_new_password.sql', '0050_iam_outbox.sql'], $queue ? ['0057_iam_compare.sql'] : []) as $migration) {
            $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/' . $migration)));
        }
        $db->insert('modules', ['name_lang_key' => 'module_home', 'desc_lang_key' => 'module_home_desc', 'sort' => 1, 'module_id' => 'home']);
        $db->insert('permissions', ['permission_id' => 'home', 'module_id' => 'home']);
        $people = [[1, 'super', \Radiance\Support::UNUSABLE_HASH, 2], [2, 'olivia', password_hash('olivia-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2],
            [3, 'carla', password_hash('carla-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2], [4, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), \Radiance\AccessKey::UNUSABLE_HASH, 2],
            [5, 'oldtimer', md5('legacy-pw'), 1]];
        foreach ($people as [$id, $user, $hash, $version]) {
            $db->insert('people', ['person_id' => $id, 'first_name' => ucfirst($user), 'last_name' => 'Test', 'gender' => null, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['person_id' => $id, 'username' => $user, 'password' => $hash, 'hash_version' => $version, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        }

        return $db;
    }

    /** @return list<array<string, mixed>> the shop's own queue */
    private static function queue(Db $db): array
    {
        return $db->select('SELECT * FROM {rpos_iam_compare} ORDER BY id');
    }

    private function open(string $sealed): string
    {
        $plain = sodium_crypto_box_seal_open((string) base64_decode($sealed, true), self::$intake);
        $this->assertIsString($plain, 'the seal opens with the intake key');

        return $plain;
    }

    /** Every byte the shop file, its journal and the error log hold: none of them may carry a typed password */
    private function assertNoPlain(Db $db, string ...$plain): void
    {
        $db->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $bytes = '';
        foreach ($this->files as $file) {
            foreach (['', '-wal'] as $suffix) {
                $bytes .= is_file($file . $suffix) ? (string) file_get_contents($file . $suffix) : '';
            }
        }
        $bytes .= is_file($this->errors) ? (string) file_get_contents($this->errors) : '';
        foreach ($plain as $password) {
            $this->assertStringNotContainsString($password, $bytes);
        }
    }

    public function test_a_password_sign_in_queues_one_sealed_compare_for_each_answer(): void
    {
        $db = $this->db();
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, ' carla ', 'not-carlas-pw'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'nobody.here', 'nobody-pw'));
        // the md5 is upgraded on the spot, but the compare says the version it was BEFORE
        $this->assertSame([Auth::OK, 5], Auth::attempt($db, 'oldtimer', 'legacy-pw'));
        $this->assertSame(2, (int) $db->value('SELECT hash_version FROM {employees} WHERE person_id = 5'));
        $rows = self::queue($db);
        $this->assertSame([['olivia', 'ok', 2], ['carla', 'denied', 2], ['nobody.here', 'denied', null], ['oldtimer', 'ok', 1]],
            array_map(static fn (array $r): array => [$r['username'], $r['result'], $r['hash_version'] === null ? null : (int) $r['hash_version']], $rows));
        $this->assertSame(['olivia-pw', 'not-carlas-pw', 'nobody-pw', 'legacy-pw'], array_map(fn (array $r): string => $this->open((string) $r['password_sealed']), $rows));
        foreach ($rows as $r) {
            $this->assertLessThanOrEqual(1024, strlen((string) $r['password_sealed']));
            $this->assertEqualsWithDelta(time(), (int) $r['at'], 5);
            $this->assertSame([0, null], [(int) $r['tries'], $r['claimed_at']]);
        }
        $this->assertNoPlain($db, 'olivia-pw', 'not-carlas-pw', 'nobody-pw', 'legacy-pw');
        $this->assertSame(0, $this->calls(), 'the sign-ins talked to nobody');
    }

    public function test_nothing_for_support_access_keys_the_gates_a_shop_off_or_without_the_key(): void
    {
        $db = $this->db();
        // Radiance support and an access key's person: answered as a name that isn't there, and never compared
        Auth::attempt($db, 'super', 'anything');
        Auth::attempt($db, 'SUPER', 'anything');
        Auth::attempt($db, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), 'anything');
        // empty typed name or password: not a sign-in at all
        Auth::attempt($db, '', 'x');
        Auth::attempt($db, 'olivia', '');
        // reCAPTCHA failed, unpaid, stopped
        \Radiance\AppConfig::set_all(['turnstile_enable' => '1']);
        Auth::attempt($db, 'olivia', 'olivia-pw', static fn (string $r): bool => false);
        \Radiance\AppConfig::set_all(['turnstile_enable' => '0', 'application_status' => '0']);
        Auth::attempt($db, 'olivia', 'olivia-pw');
        \Radiance\AppConfig::set_all(['application_status' => '1']);
        // a username Radiance ID can't keep
        Auth::attempt($db, str_repeat('a', 161), 'x');
        Auth::attempt($db, "bad\x01name", 'x');
        $this->assertSame([], self::queue($db));
        // the switch off, or on without Radiance ID's intake key
        RadianceIdOutbox::use_switch(false);
        Auth::attempt($db, 'olivia', 'olivia-pw');
        RadianceIdOutbox::use_switch(true);
        RadianceId::use(['intake' => '', 'answer' => []]);
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $this->on();
        // a shop file without migration 0057, a request without a shop
        Auth::attempt($this->db(false), 'olivia', 'olivia-pw');
        RadianceIdCompare::use_shop('Not A Slug');
        Auth::attempt($db, 'olivia', 'olivia-pw');
        RadianceIdCompare::use_shop('demo');
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $this->assertSame([], self::queue($db));
        // and the same call, everything on, is queued (the test is not blind)
        RadianceIdCompare::use_shop('lmt');
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $this->assertCount(1, self::queue($db));
        $this->assertNoPlain($db, 'olivia-pw');
    }

    #[RunInSeparateProcess]
    public function test_never_for_the_demo_shop(): void
    {
        define('ENV', 'demo');
        define('RPOS_TENANT', 'demo');
        $this->on();
        RadianceIdCompare::use_shop(null);
        $db = $this->db();
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        Auth::attempt($db, 'olivia', 'wrong');
        $this->assertSame([], self::queue($db));
    }

    public function test_only_auth_attempt_queues_so_no_passkey_google_pass_or_key_is_compared(): void
    {
        $callers = [];
        $root = dirname(__DIR__);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || preg_match('#/(tests|dev|vendor|node_modules|core/lib|\.claude)/#', $path) === 1) {
                continue;
            }
            if (str_contains((string) file_get_contents($path), 'RadianceIdCompare::record(')) {
                $callers[] = substr($path, strlen($root) + 1);
            }
        }
        $this->assertSame(['core/Auth.php'], $callers);
        // and both password sign-ins of the people go through it
        $this->assertStringContainsString('Auth::attempt(', (string) file_get_contents($root . '/modules/login/Login.php'));
        $this->assertStringContainsString('Auth::attempt(', (string) file_get_contents($root . '/modules/sync/Sync.php'));
    }

    public function test_the_queue_is_bounded_in_size_age_and_tries(): void
    {
        $db = $this->db();
        $pdo = $db->pdo();
        $now = time();
        // size: the oldest are dropped, counted in the error log, and the newest stay
        $insert = $pdo->prepare('INSERT INTO shop_rpos_iam_compare (at, username, result, hash_version, password_sealed) VALUES (?, ?, ?, 2, ?)');
        for ($i = 1; $i <= RadianceIdCompare::MAX_ROWS; $i++) {
            $insert->execute([$now, 'user' . $i, 'ok', 'c2VhbGVk']);
        }
        Auth::attempt($db, 'olivia', 'olivia-pw');
        Auth::attempt($db, 'carla', 'carla-pw');
        $rows = self::queue($db);
        $this->assertCount(RadianceIdCompare::MAX_ROWS, $rows);
        $this->assertSame(['user3', 'olivia', 'carla'], [$rows[0]['username'], $rows[RadianceIdCompare::MAX_ROWS - 2]['username'], $rows[RadianceIdCompare::MAX_ROWS - 1]['username']]);
        $this->assertStringContainsString('dropped 1 ', (string) file_get_contents($this->errors));
        // age: older than MAX_AGE is dropped
        $pdo->exec('DELETE FROM shop_rpos_iam_compare');
        $insert->execute([$now - RadianceIdCompare::MAX_AGE - 1, 'stale', 'ok', 'c2VhbGVk']);
        $insert->execute([$now - RadianceIdCompare::MAX_AGE + 60, 'fresh', 'ok', 'c2VhbGVk']);
        $this->assertSame(1, RadianceIdCompare::trim($pdo, 'shop_', $now));
        $this->assertSame(['fresh'], array_column(self::queue($db), 'username'));
        // tries: tried MAX_TRIES times and left alone is dropped
        $pdo->exec('UPDATE shop_rpos_iam_compare SET tries = ' . RadianceIdCompare::MAX_TRIES);
        $this->assertSame(1, RadianceIdCompare::trim($pdo, 'shop_', $now));
        $this->assertSame([], self::queue($db));
        $this->assertNoPlain($db, 'olivia-pw', 'carla-pw');
    }

    public function test_the_sender_sends_what_the_admin_checks_and_deletes_what_it_acknowledged(): void
    {
        $db = $this->db();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        try {
            Auth::attempt($db, 'olivia', 'olivia-pw');
            Auth::attempt($db, 'oldtimer', 'legacy-pw');
            Auth::attempt($db, 'ghost', 'ghost-pw');
            Auth::attempt($db, 'carla', 'wrong-pw');
        } finally {
            unset($_SERVER['REMOTE_ADDR']);
        }
        $now = time();
        $sent = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now, 10);
        $this->assertSame(['sent' => 4, 'left' => 0, 'dropped' => 0, 'stopped' => null], $sent);
        $this->assertSame([], self::queue($db));
        $got = $this->recorded();
        $this->assertSame([['olivia', 'ok', 2], ['oldtimer', 'ok', 1], ['ghost', 'denied', null], ['carla', 'denied', 2]],
            array_map(static fn (array $r): array => [$r['username'], $r['result'], $r['hash_version'] === null ? null : (int) $r['hash_version']], $got));
        foreach ($got as $r) {
            $this->assertSame(['lmt', 'password', '203.0.113.7'], [$r['shop'], $r['method'], $r['address']]);
            $this->assertEqualsWithDelta($now, (int) $r['at'], 5);
        }
        // the password the stand-in opened is the one typed, and only that
        $this->assertSame(array_map(static fn (string $p): string => hash('sha256', $p), ['olivia-pw', 'legacy-pw', 'ghost-pw', 'wrong-pw']), array_column($got, 'pw_sha'));
        $this->assertNoPlain($db, 'olivia-pw', 'legacy-pw', 'ghost-pw', 'wrong-pw');
        $this->assertStringNotContainsString('olivia-pw', (string) file_get_contents(self::$log));
        // nothing waiting: nothing sent
        $this->assertSame(0, RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now, 10)['sent']);
    }

    public function test_radiance_id_down_not_copied_or_calling_it_wrong_never_costs_the_sign_in(): void
    {
        $db = $this->db();
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $now = time();
        // not copied yet: kept for the next try (one try counted, and left alone for a minute)
        $this->state()->exec('UPDATE shops SET imported = 0');
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now, 10);
        $this->assertSame([0, 1, 'not_imported'], [$r['sent'], $r['left'], $r['stopped']]);
        $this->assertSame(1, (int) self::queue($db)[0]['tries']);
        $this->assertSame(0, RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now + 5, 10)['sent'], 'another sender has it, for a minute');
        $this->assertSame(1, $this->calls() - 0, 'and was not asked again');
        // down: nothing listens
        $this->on('http://127.0.0.1:1');
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now + 120, 10);
        $this->assertSame([0, 1, 'unreachable'], [$r['sent'], $r['left'], $r['stopped']]);
        // tried MAX_TRIES times (3): then dropped, never forever
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now + 240, 10);
        $this->assertSame([0, 1, 3], [$r['sent'], $r['left'], (int) self::queue($db)[0]['tries']]);
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now + 360, 10);
        $this->assertSame([0, 0, 1], [$r['sent'], $r['left'], $r['dropped']]);
        $this->assertSame([], self::queue($db));
        // Radiance ID calls it wrong: dropped at once
        $this->on();
        $this->state()->exec('UPDATE shops SET imported = 1');
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['force', json_encode(['status' => 422, 'error' => 'invalid', 'field' => 'username'])]);
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', $now, 10);
        $this->assertSame([0, 0, 1, 'invalid'], [$r['sent'], $r['left'], $r['dropped'], $r['stopped']]);
        $this->assertNoPlain($db, 'olivia-pw');
    }

    public function test_a_slow_radiance_id_is_given_up_on_after_three_seconds(): void
    {
        $db = $this->db();
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['delay', '6']);
        $began = microtime(true);
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', time(), 10);
        $took = microtime(true) - $began;
        $this->assertSame([0, 1, 'unreachable'], [$r['sent'], $r['left'], $r['stopped']]);
        $this->assertGreaterThan(2.5, $took);
        $this->assertLessThan(4.5, $took, 'the compare is forgotten after 3 s (TIMEOUTS)');
        $this->state()->exec('DELETE FROM settings');
        // the stand-in is still asleep on the call the client gave up on and records it when it wakes (about 6 s): let it finish, or its
        // row lands in whichever test runs then (the intermittent stray 'olivia' in test_two_senders_never_take_the_same_compare)
        for ($i = 0; $i < 100 && (int) $this->state()->query("SELECT COUNT(*) FROM calls WHERE path = '/iam/shadow/compare' AND status IS NULL")->fetchColumn() > 0; $i++) {
            usleep(100000);
        }
        $this->state()->exec('DELETE FROM compares');
    }

    public function test_the_sign_in_never_waits_the_compare_leaves_after_the_connection_is_closed(): void
    {
        $db = $this->db();
        $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)')->execute(['delay', '2']);
        $closed_when = [];
        RadianceIdCompare::use_finisher(function () use (&$closed_when): bool {
            $closed_when[] = $this->calls(); // what Radiance ID had been asked when the connection closed
            return true;
        });
        // the sign-in itself: no call, however slow Radiance ID is
        $began = microtime(true);
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        $this->assertLessThan(0.5, microtime(true) - $began, 'the answer does not wait on Radiance ID');
        $this->assertSame(0, $this->calls());
        // what the request does after its answer: closes first, then asks (here 2 s slow), and the row is deleted
        RadianceIdCompare::after_answer($db->pdo(), 'shop_', 'lmt');
        $this->assertSame([0], $closed_when, 'the connection closed before Radiance ID was asked');
        $this->assertSame(1, $this->calls());
        $this->assertSame([], self::queue($db));
        $this->assertSame(['olivia'], array_column($this->recorded(), 'username'));
        $this->state()->exec('DELETE FROM settings');
    }

    public function test_the_request_waits_for_the_account_changes_and_a_host_that_cannot_close_sends_nothing(): void
    {
        $db = $this->db();
        Auth::attempt($db, 'olivia', 'olivia-pw');
        // an account change still waiting in the outbox: its compare waits for the sender, which sends changes first
        $db->pdo()->exec("INSERT INTO shop_rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        RadianceIdCompare::use_finisher(static fn (): bool => true);
        RadianceIdCompare::after_answer($db->pdo(), 'shop_', 'lmt');
        $this->assertSame(0, $this->calls());
        $this->assertCount(1, self::queue($db));
        // outbox empty, but a host that can't close the connection (CLI, php -S): nothing from the request
        $db->pdo()->exec('DELETE FROM shop_rpos_iam_outbox');
        RadianceIdCompare::use_finisher(static fn (): bool => false);
        RadianceIdCompare::after_answer($db->pdo(), 'shop_', 'lmt');
        $this->assertSame(0, $this->calls());
        RadianceIdCompare::use_finisher(null);
        $this->assertSame(function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request'), RadianceIdCompare::can_finish());
        $this->assertCount(1, self::queue($db));
    }

    public function test_two_senders_never_take_the_same_compare_and_a_failing_record_never_throws(): void
    {
        $db = $this->db();
        Auth::attempt($db, 'olivia', 'olivia-pw');
        Auth::attempt($db, 'carla', 'carla-pw');
        // another sender took the first a moment ago: only the second is sent
        $db->pdo()->exec('UPDATE shop_rpos_iam_compare SET claimed_at = ' . time() . ', tries = 1 WHERE id = (SELECT MIN(id) FROM shop_rpos_iam_compare)');
        $r = RadianceIdCompare::send($db->pdo(), 'shop_', 'lmt', time(), 10);
        $this->assertSame([1, 1], [$r['sent'], $r['left']]);
        $this->assertSame(['carla'], array_column($this->recorded(), 'username'));
        // the queue broken (a table that isn't there): the sign-in is unaffected and only the class is in the log
        $db->pdo()->exec('DROP TABLE shop_rpos_iam_compare');
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        $this->assertNoPlain($db, 'olivia-pw');
    }
}

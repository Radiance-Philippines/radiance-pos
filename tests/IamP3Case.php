<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;
use Radiance\RadianceIdCache;
use Radiance\RadianceIdCompare;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdOutbox;
use Radiance\RadianceIdPull;
use Radiance\Sync\Triggers;

/*
 * The shared stage of IAM P3a's tests (radiance-pos #366): a stateful stand-in Radiance ID on PHP's built-in server
 * (tests/fixtures/fake_radiance_id_p3.php, written apart from core/ from radianceph docs/IAM.md §API (P3), PR #138), the POS
 * host's keys made by tools/iam-keys.php (host key and --seal) in the test's own home, and a shop file with the tests' shop_
 * prefix up to migration 0070 whose retirement is made by the real pull (core/RadianceIdPull), then the markers, as
 * tools/iam-retire.php writes them. Not a test itself (the name has no Test suffix).
 */
require_once dirname(__DIR__) . '/modules/people/lib/People_store.php';

abstract class IamP3Case extends TestCase
{
    protected const EPOCH = '6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64';
    protected const SLUG = 'lmt';

    protected static ?array $server = null;
    protected static int $pid = 0;
    protected static int $port = 0;
    protected static string $root = '';
    protected static string $state = '';
    protected static string $log = '';
    protected static string $intake = '';
    protected static string $answer = '';
    protected static string $seal = '';

    /** @var list<string> */
    protected array $files = [];
    /** @var list<string> */
    protected array $groups = [];
    protected string $errors = '';
    protected string $previous_log = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$root = sys_get_temp_dir() . '/rpos-iam-p3-' . bin2hex(random_bytes(4));
        mkdir(self::$root . '/run/keys', 0700, true);
        $run = static function (array $args) {
            $p = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/tools/iam-keys.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => self::$root, 'PATH' => (string) getenv('PATH')]);
            $out = (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            TestCase::assertSame(0, proc_close($p));
            TestCase::assertSame(1, preg_match('/^public key: (\S+)$/m', $out, $m));

            return $m[1];
        };
        $host_public = $run([]);
        $seal_public = $run(['--seal']);
        self::$intake = sodium_crypto_box_keypair();
        self::$answer = sodium_crypto_sign_keypair();
        self::$state = self::$root . '/fake-rid.sqlite';
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE shops (slug TEXT PRIMARY KEY, epoch TEXT, last INTEGER NOT NULL DEFAULT 0, imported INTEGER NOT NULL DEFAULT 0, cache_seq INTEGER NOT NULL DEFAULT 0, retired_in_effect INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE people (shop TEXT, person INTEGER, username TEXT, deleted INTEGER, paused INTEGER, kind TEXT, hash TEXT, password_at INTEGER, new_password TEXT, mfa INTEGER, totp TEXT, seq INTEGER, name TEXT, email TEXT, PRIMARY KEY (shop, person))');
        $db->exec('CREATE TABLE nonces (nonce TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE calls (id INTEGER PRIMARY KEY, path TEXT, at INTEGER, bytes INTEGER, status INTEGER, error TEXT)');
        $db->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
        $db->exec('CREATE TABLE imports (id INTEGER PRIMARY KEY, shop TEXT, for_what TEXT, people INTEGER, hashes INTEGER)');
        $db->exec('CREATE TABLE checks (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, username TEXT, purpose TEXT, device TEXT, cursor INTEGER, hash_version INTEGER, pw_sha TEXT, at INTEGER)');
        $db->exec('CREATE TABLE pulls (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, cursor INTEGER, shop_step TEXT, fallbacks TEXT, check_rows INTEGER, at INTEGER)');
        $db->exec('CREATE TABLE account_calls (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, person INTEGER, via TEXT, by_person INTEGER, types TEXT, at INTEGER)');
        $db = null;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$log = self::$root . '/fake-rid.log';
        self::$server = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/fake_radiance_id_p3.php'], [0 => ['pipe', 'r'], 1 => ['file', self::$log, 'a'], 2 => ['file', self::$log, 'a']], $pipes, null, [
            'PHP_CLI_SERVER_WORKERS' => '4',
            'FAKE_RID_DB' => self::$state,
            'FAKE_RID_POS' => $host_public,
            'FAKE_RID_ANSWER' => base64_encode(sodium_crypto_sign_secretkey(self::$answer)),
            'FAKE_RID_INTAKE' => base64_encode(self::$intake),
            'FAKE_RID_SEAL' => $seal_public,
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
        $this->errors = sys_get_temp_dir() . '/rpos-iam-p3-errors-' . bin2hex(random_bytes(4));
        $this->previous_log = (string) ini_set('error_log', $this->errors);
        $state = $this->state();
        $state->exec('DELETE FROM shops; DELETE FROM people; DELETE FROM calls; DELETE FROM settings; DELETE FROM imports; DELETE FROM checks; DELETE FROM pulls; DELETE FROM account_calls');
        $state->prepare('INSERT INTO shops (slug, epoch, last, imported, cache_seq, retired_in_effect) VALUES (?, ?, 0, 1, 0, 0)')->execute([self::SLUG, self::EPOCH]);
        $this->on();
        RadianceIdCompare::use_shop(self::SLUG);
        RadianceIdOutbox::use_switch(true);
        RadianceIdDecide::use_mode(RadianceIdDecide::RETIRED);
        RadianceId::use(['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
    }

    protected function tearDown(): void
    {
        RadianceIdOutbox::use_switch(null);
        RadianceIdDecide::use_mode(null);
        RadianceId::forget();
        RadianceIdCompare::use_finisher(null);
        RadianceIdCompare::use_shop(null);
        unset($_SERVER['REMOTE_ADDR']);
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
        @unlink(RadianceIdCache::key_path(self::$root, self::SLUG));
        foreach (glob(RadianceIdCache::key_dir(self::$root) . '/*.old-*') ?: [] as $old) {
            @unlink($old);
        }
    }

    protected function on(array $more = []): void
    {
        RadianceId::use($more + ['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
    }

    protected function state(): PDO
    {
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 10000');

        return $db;
    }

    protected function setting(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->state()->prepare('DELETE FROM settings WHERE key = ?')->execute([$key]);

            return;
        }
        $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** One person in Radiance ID's own state (what an import or its IAM > People would have made); returns the entry number */
    protected function rid_person(int $person, string $username, ?string $password, string $kind = 'bcrypt', bool $paused = false, bool $deleted = false, string $new_password = 'none'): int
    {
        $db = $this->state();
        $db->prepare('UPDATE shops SET cache_seq = cache_seq + 1 WHERE slug = ?')->execute([self::SLUG]);
        $seq = (int) $db->query('SELECT cache_seq FROM shops WHERE slug = ' . $db->quote(self::SLUG))->fetchColumn();
        $hash = $password === null ? null : match ($kind) {
            'md5_wrapped' => password_hash(md5($password), PASSWORD_BCRYPT, ['cost' => 4]),
            'argon2id' => password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]),
            default => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
        };
        $db->prepare('INSERT INTO people (shop, person, username, deleted, paused, kind, hash, password_at, new_password, mfa, totp, seq, name, email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, ?, NULL, NULL)
            ON CONFLICT (shop, person) DO UPDATE SET username = excluded.username, deleted = excluded.deleted, paused = excluded.paused, kind = excluded.kind, hash = excluded.hash,
            password_at = excluded.password_at, new_password = excluded.new_password, seq = excluded.seq')
            ->execute([self::SLUG, $person, $username, $deleted ? 1 : 0, $paused ? 1 : 0, $password === null ? null : $kind, $hash, $password === null ? null : 1794787200, $new_password, $seq]);

        return $seq;
    }

    protected function rid_set(int $person, array $columns): int
    {
        $db = $this->state();
        $db->prepare('UPDATE shops SET cache_seq = cache_seq + 1 WHERE slug = ?')->execute([self::SLUG]);
        $seq = (int) $db->query('SELECT cache_seq FROM shops WHERE slug = ' . $db->quote(self::SLUG))->fetchColumn();
        foreach ($columns as $column => $value) {
            $db->prepare('UPDATE people SET "' . $column . '" = ?, seq = ? WHERE shop = ? AND person = ?')->execute([$value, $seq, self::SLUG, $person]);
        }

        return $seq;
    }

    /** @return list<array<string, mixed>> */
    protected function calls(string $path = ''): array
    {
        $sql = 'SELECT path, status, error FROM calls' . ($path !== '' ? ' WHERE path = ' . $this->state()->quote($path) : '') . ' ORDER BY id';

        return $this->state()->query($sql)->fetchAll();
    }

    /** A test shop file (the tests' shop_ prefix) up to 0070: the shop's people as the Decide tests have them */
    protected function db(): Db
    {
        \Radiance\Support::forget();
        \Radiance\AccessKey::forget();
        $root = dirname(__DIR__);
        $file = $this->files[] = sys_get_temp_dir() . '/rpos-iam-p3-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($this->groups[] = 'iam_p3_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require $root . '/core/schema_map.php');
        $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
        $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents($root . '/migrations/0041_device_sync.sql'))));
        foreach (['0046_passkeys.sql', '0048_google_signin.sql', '0049_new_password.sql', '0050_iam_outbox.sql', '0056_iam_epoch.sql', '0057_iam_compare.sql', '0058_new_password_declined.sql', '0060_iam_decide.sql', '0070_iam_cache.sql', '0071_iam_banned.sql'] as $migration) {
            $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/' . $migration)));
        }
        $db->pdo()->prepare('INSERT OR REPLACE INTO shop_rpos_iam_epoch (id, epoch, made_at, why) VALUES (1, ?, ?, ?)')->execute([self::EPOCH, time(), 'first']);
        $db->insert('modules', ['name_lang_key' => 'module_home', 'desc_lang_key' => 'module_home_desc', 'sort' => 1, 'module_id' => 'home']);
        $db->insert('permissions', ['permission_id' => 'home', 'module_id' => 'home']);
        $db->insert('modules', ['name_lang_key' => 'module_employees', 'desc_lang_key' => 'module_employees_desc', 'sort' => 2, 'module_id' => 'employees']);
        $db->insert('permissions', ['permission_id' => 'employees', 'module_id' => 'employees']);
        // person => [username, password (null: none), hash_version]; the same people sit in Radiance ID (rid_person) in the tests
        $people = [[1, 'super', \Radiance\Support::UNUSABLE_HASH, 2], [2, 'olivia', password_hash('olivia-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2],
            [3, 'carla', password_hash('carla-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2], [4, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), \Radiance\AccessKey::UNUSABLE_HASH, 2],
            [5, 'oldtimer', md5('legacy-pw'), 1], [6, 'dora', password_hash(md5('dora-pw'), PASSWORD_BCRYPT, ['cost' => 4]), 3]];
        foreach ($people as [$id, $user, $hash, $version]) {
            $db->insert('people', ['person_id' => $id, 'first_name' => ucfirst($user), 'last_name' => 'Test', 'gender' => null, 'phone_number' => '', 'email' => $user . '@example.test', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['person_id' => $id, 'username' => $user, 'password' => $hash, 'hash_version' => $version, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        }

        return $db;
    }

    /**
     * The shop as tools/iam-retire.php leaves it: Radiance ID holds the same people (olivia, carla, oldtimer, dora; $more names more),
     * a cache key and a full pull (the real core/RadianceIdPull), the markers in employees, retired_at, and Radiance ID told
     * (retired in effect). Returns the db
     * @param array<int, array{0: string, 1: ?string, 2?: string}> $more person => [username, password, kind]
     */
    protected function retired_db(array $more = [], int $now = 0): Db
    {
        $db = $this->db();
        $now = $now > 0 ? $now : time();
        $this->rid_person(2, 'olivia', 'olivia-pw');
        $this->rid_person(3, 'carla', 'carla-pw');
        $this->rid_person(5, 'oldtimer', 'legacy-pw', 'md5_wrapped');
        $this->rid_person(6, 'dora', 'dora-pw', 'md5_wrapped');
        foreach ($more as $person => $p) {
            $this->rid_person($person, $p[0], $p[1], $p[2] ?? 'bcrypt');
        }
        $key = RadianceIdCache::make_key(self::$root, self::SLUG, true);
        $this->assertNotNull($key);
        RadianceIdCache::put($db, ['key_id' => RadianceIdCache::key_id($key), 'cursor' => 0]);
        $pull = RadianceIdPull::run($db, self::SLUG, self::$root, 'retiring', $now, ['cursor' => 0]);
        $this->assertNull($pull['stopped'], (string) $pull['stopped']);
        foreach (array_merge([2, 3, 5, 6], array_keys($more)) as $id) {
            $db->exec('UPDATE {employees} SET password = :m, hash_version = 0 WHERE person_id = :p', ['m' => RadianceIdCache::MARKER, 'p' => $id]);
        }
        foreach (array_keys($more) as $id) {
            $this->assertNotNull(RadianceIdCache::row($db, $id));
        }
        RadianceIdCache::put($db, ['retired_at' => $now]);
        $told = RadianceIdPull::run($db, self::SLUG, self::$root, 'retired', $now);
        $this->assertNull($told['stopped'], (string) $told['stopped']);

        return $db;
    }

    /** @return list<string> */
    protected static function activity(Db $db): array
    {
        return array_map(static fn (array $r): string => $r['action'] . ': ' . $r['summary'], $db->select('SELECT action, summary FROM {rpos_activity} ORDER BY activity_id'));
    }

    /** Every byte the shop file, its journal, the stand-in's log and the error log hold: none may carry a typed password or a plain hash */
    protected function assertNoPlain(Db $db, string ...$plain): void
    {
        $db->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $bytes = '';
        foreach ($this->files as $file) {
            foreach (['', '-wal'] as $suffix) {
                $bytes .= is_file($file . $suffix) ? (string) file_get_contents($file . $suffix) : '';
            }
        }
        $bytes .= is_file($this->errors) ? (string) file_get_contents($this->errors) : '';
        $bytes .= (string) file_get_contents(self::$log);
        foreach ($plain as $text) {
            $this->assertStringNotContainsString($text, $bytes);
        }
    }
}

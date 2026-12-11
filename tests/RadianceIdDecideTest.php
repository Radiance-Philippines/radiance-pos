<?php
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Radiance\Auth;
use Radiance\RadianceId;
use Radiance\RadianceIdCompare;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdOutbox;
use Radiance\Sync\Triggers;

/*
 * Radiance ID decides the password at sign-in, P2 (radiance-pos #360; core/RadianceIdDecide, core/Auth::attempt;
 * migrations/0060; radianceph docs/IAM.md §4.19 and §API (P2)) against the stand-in Radiance ID on PHP's built-in server
 * (tests/fixtures/fake_radiance_id.php, which now answers POST iam/check):
 *   - the table of 4.19, a test per row, with the owner's change (2026-11-16, "2 with throttling"): Radiance ID yes and the
 *     shop no is REFUSED, counted, throttled, logged, the shop marked out of step and the person's hash queued again;
 *   - Radiance ID down, slow, behind, limited, unsigned, erroring or paused: the sign-in still works at the shop's answer
 *     (never a lockout; paused refuses, the owner's own action); 3 failures in a row skip Radiance ID for 60 s; a check
 *     never waits past its cap;
 *   - the demo never asks; Radiance support and an access key's name never ask; the switch's matrix (the lower of the
 *     shop's switch and the owner's step); no password or hash in any file or log, only sealed in the check.
 */
require_once __DIR__ . '/../modules/people/lib/People_store.php';

final class RadianceIdDecideTest extends TestCase
{
    private const EPOCH = '6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64';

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
        self::$root = sys_get_temp_dir() . '/rpos-iam-decide-' . bin2hex(random_bytes(4));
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
        $this->errors = sys_get_temp_dir() . '/rpos-iam-decide-errors-' . bin2hex(random_bytes(4));
        $this->previous_log = (string) ini_set('error_log', $this->errors);
        $state = $this->state();
        $state->exec('DELETE FROM shops; DELETE FROM calls; DELETE FROM settings; DELETE FROM compares; DROP TABLE IF EXISTS checks; DROP TABLE IF EXISTS beats');
        $state->prepare('INSERT INTO shops (slug, imported, last, epoch) VALUES (?, 1, 0, ?)')->execute(['lmt', self::EPOCH]);
        $this->on();
        RadianceIdCompare::use_shop('lmt');
        RadianceIdOutbox::use_switch(true);
        RadianceIdDecide::use_mode(RadianceIdDecide::DECIDE);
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
    }

    private function on(string $url = '', array $more = []): void
    {
        RadianceId::use($more + ['url' => $url !== '' ? $url : 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
    }

    private function state(): PDO
    {
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 10000');

        return $db;
    }

    private function setting(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->state()->prepare('DELETE FROM settings WHERE key = ?')->execute([$key]);

            return;
        }
        $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** What Radiance ID says to every check: answer, current and the owner's step */
    private function says(string $answer, bool $current = true, string $step = 'decide'): void
    {
        $this->setting('check', json_encode(['answer' => $answer, 'current' => $current, 'step' => $step]));
    }

    /** @return list<array<string, mixed>> the checks the stand-in took */
    private function checks(): array
    {
        $this->state()->exec('CREATE TABLE IF NOT EXISTS checks (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, username TEXT, device TEXT, epoch TEXT, outbox_seq INTEGER, hash_version INTEGER, pw_len INTEGER, pw_sha TEXT, at INTEGER)');

        return $this->state()->query('SELECT shop, username, device, epoch, outbox_seq, hash_version, pw_len, pw_sha FROM checks ORDER BY id')->fetchAll();
    }

    /** A test shop file (the tests' shop_ prefix) up to 0060 with its epoch */
    private function db(): Db
    {
        \Radiance\Support::forget();
        \Radiance\AccessKey::forget();
        $root = dirname(__DIR__);
        $file = $this->files[] = sys_get_temp_dir() . '/rpos-iam-decide-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($this->groups[] = 'iam_decide_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require $root . '/core/schema_map.php');
        $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
        $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents($root . '/migrations/0041_device_sync.sql'))));
        foreach (['0046_passkeys.sql', '0048_google_signin.sql', '0049_new_password.sql', '0050_iam_outbox.sql', '0056_iam_epoch.sql', '0057_iam_compare.sql', '0060_iam_decide.sql'] as $migration) {
            $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/' . $migration)));
        }
        $db->pdo()->prepare('INSERT OR REPLACE INTO shop_rpos_iam_epoch (id, epoch, made_at, why) VALUES (1, ?, ?, ?)')->execute([self::EPOCH, time(), 'first']);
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

    /** @return array<string, mixed> */
    private static function memory(Db $db): array
    {
        return (array) RadianceIdDecide::state($db->pdo(), 'shop_');
    }

    /** @return list<array<string, mixed>> */
    private static function outbox(Db $db): array
    {
        return $db->select('SELECT seq, type, person_id, change_json FROM {rpos_iam_outbox} ORDER BY seq');
    }

    /** @return list<string> */
    private static function activity(Db $db): array
    {
        return array_map(static fn (array $r): string => $r['action'] . ': ' . $r['summary'], $db->select('SELECT action, summary FROM {rpos_activity} ORDER BY activity_id'));
    }

    /** Every byte the shop file, its journal and the error log hold: none may carry a typed password or a plain hash */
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
        // and the stand-in's own log
        $this->assertStringNotContainsString('olivia-pw', (string) file_get_contents(self::$log));
    }

    // ---- the switch ------------------------------------------------------------------------------------------------

    public function test_the_switch_reads_off_shadow_decide_and_decide_does_all_shadow_does(): void
    {
        $key = RadianceIdOutbox::ENV;
        foreach (['' => 'off', 'off' => 'off', 'nonsense' => 'off', 'shadow' => 'shadow', ' SHADOW ' => 'shadow', 'decide' => 'decide', 'Decide' => 'decide'] as $text => $mode) {
            $this->assertSame($mode, RadianceIdDecide::mode([$key => $text]), "'$text'");
            $this->assertSame($mode !== 'off', RadianceIdOutbox::switched_on([$key => $text]), "outbox for '$text'");
        }
        $this->assertSame('off', RadianceIdDecide::mode([]));
        $this->assertSame('off', RadianceIdDecide::lower('off', 'decide'));
        $this->assertSame('local', RadianceIdDecide::lower('decide', 'local'));
        $this->assertSame('off', RadianceIdDecide::lower('local', 'off'));
        $this->assertSame('shadow', RadianceIdDecide::lower('decide', 'shadow'));
        $this->assertSame('shadow', RadianceIdDecide::lower('shadow', 'decide'));
        $this->assertSame('decide', RadianceIdDecide::lower('decide', 'decide'));
    }

    public function test_the_effective_step_is_the_lower_of_the_shops_switch_and_the_owners_step_for_every_pair(): void
    {
        $db = $this->db();
        $now = time();
        // [the shop's switch, the owner's last step (null: none heard yet)] => [effective, the plan at a sign-in]
        $matrix = [
            ['off', null, 'off', 'off'], ['off', 'shadow', 'off', 'off'], ['off', 'decide', 'off', 'off'],
            ['shadow', null, 'shadow', 'shadow'], ['shadow', 'shadow', 'shadow', 'shadow'], ['shadow', 'decide', 'shadow', 'shadow'],
            ['decide', null, 'decide', 'ask'], ['decide', 'shadow', 'shadow', 'shadow'], ['decide', 'decide', 'decide', 'ask'],
            ['decide', 'local', 'local', 'hold'], ['shadow', 'local', 'shadow', 'shadow'],
        ];
        foreach ($matrix as [$mine, $theirs, $effective, $plan]) {
            RadianceIdDecide::use_mode($mine);
            $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET admin_step = ' . ($theirs === null ? 'NULL' : "'" . $theirs . "'") . ', admin_step_at = ' . $now . ', skip_until = 0, fails = 0');
            RadianceIdDecide::state($db->pdo(), 'shop_');
            $this->assertSame($effective, RadianceIdDecide::effective($db, $now), "$mine / " . ($theirs ?? 'none'));
            $this->assertSame($plan, RadianceIdDecide::plan($db, $now), "plan $mine / " . ($theirs ?? 'none'));
        }
        // a shadow older than 5 minutes is asked about again (so a step forward is heard)
        RadianceIdDecide::use_mode('decide');
        $db->pdo()->exec("UPDATE shop_rpos_iam_decide SET admin_step = 'shadow', admin_step_at = " . ($now - RadianceIdDecide::STEP_FRESH - 1));
        $this->assertSame('decide', RadianceIdDecide::effective($db, $now));
        // decide without Radiance ID's keys here: the shop alone
        $this->on('', ['intake' => '', 'answer' => []]);
        $this->assertSame('off', RadianceIdDecide::effective($db, $now));
        // stepping back from either side takes effect at the next sign-in
        $this->on();
        $this->says('no');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertCount(1, $this->checks());
        RadianceIdDecide::use_mode('shadow');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertCount(1, $this->checks(), 'the shop stepped back: Radiance ID is not asked');
        $this->assertNull(Auth::how());
    }

    // ---- the table of 4.19 --------------------------------------------------------------------------------------------

    public function test_yes_and_the_shop_says_yes_lets_the_person_in_as_radiance_id(): void
    {
        $db = $this->db();
        $this->says('yes');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, ' olivia ', 'olivia-pw'));
        $this->assertSame('Radiance ID', Auth::how());
        $got = $this->checks();
        $this->assertCount(1, $got);
        // the old username as typed (trimmed), the shop, the epoch, the counter (0: nothing was ever written), the version
        $this->assertSame(['lmt', 'olivia', 'web', self::EPOCH, 0, 2, strlen('olivia-pw'), hash('sha256', 'olivia-pw')], array_values($got[0]));
        // the P1 compare is KEPT at Decides (the PM's contract): the shop's answer, so the admin counts every try; no fallback is counted
        $this->assertSame([['olivia', 'ok']], array_map(static fn (array $r): array => [$r['username'], $r['result']], $db->select('SELECT username, result FROM {rpos_iam_compare} ORDER BY id')));
        $this->assertSame(0, array_sum(RadianceIdDecide::counts($db->pdo(), 'shop_')));
        $this->assertNoPlain($db, 'olivia-pw');
    }

    public function test_yes_but_the_shop_says_no_is_refused_counted_logged_marked_and_the_hash_sent_again(): void
    {
        $db = $this->db();
        // Radiance ID takes 'carla-new' (a password that never reached the shop); the shop knows only 'carla-pw'
        $this->setting('check_sha', hash('sha256', 'carla-new'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-new'));
        $this->assertSame('refused (shop says no)', Auth::how());
        $memory = self::memory($db);
        $this->assertSame(1, (int) $memory['c_local_no']);
        $this->assertNotNull($memory['out_of_step_at']);
        $this->assertSame('local_no', $memory['out_of_step_why']);
        $this->assertSame(['local_no' => 1], array_filter(RadianceIdDecide::counts($db->pdo(), 'shop_')));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_mismatch}'));
        // the compare goes as `denied`, so Radiance ID counts the wrong try on the account too (the PM's contract)
        $this->assertSame([['carla', 'denied']], array_map(static fn (array $r): array => [$r['username'], $r['result']], $db->select('SELECT username, result FROM {rpos_iam_compare} ORDER BY id')));
        // logged, a name and words only
        $this->assertContains('iam.mismatch: carla · Radiance ID said yes, the shop said no: refused (local_no, its record sent again)', self::activity($db));
        // the person's CURRENT hash queued again, sealed (the stand-in opens it later); once, however many mismatches
        $rows = self::outbox($db);
        $this->assertSame([['password_set', 3]], array_map(static fn (array $r): array => [$r['type'], (int) $r['person_id']], $rows));
        $fields = json_decode((string) $rows[0]['change_json'], true);
        $this->assertSame(2, $fields['hash_version']);
        $hash = sodium_crypto_box_seal_open((string) base64_decode($fields['hash_sealed'], true), self::$intake);
        $this->assertTrue(password_verify('carla-pw', (string) $hash), 'it is the shop\'s own hash');
        Auth::attempt($db, 'carla', 'carla-new');
        $this->assertCount(1, self::outbox($db));
        $this->assertSame(2, (int) self::memory($db)['c_local_no']);
        // and the shop's own right password still signs her in (the shop's yes is the shop's yes)
        $this->setting('check_sha', hash('sha256', 'carla-pw'));
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertNoPlain($db, 'carla-new', 'carla-pw');
    }

    public function test_a_mismatch_for_a_name_the_shop_does_not_have_is_refused_and_marks_the_shop(): void
    {
        $db = $this->db();
        $this->says('yes');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'ghost', 'ghost-pw'));
        $this->assertSame(1, (int) self::memory($db)['c_local_no']);
        $this->assertNotNull(self::memory($db)['out_of_step_at']);
        $this->assertSame([], self::outbox($db), 'nobody to send');
    }

    public function test_the_throttle_stops_asking_about_a_name_after_five_mismatches_and_never_locks_anyone_out(): void
    {
        $db = $this->db();
        $this->setting('check_sha', hash('sha256', 'carla-new'));
        for ($i = 0; $i < RadianceIdDecide::MISMATCH_LIMIT; $i++) {
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'Carla', 'carla-new'));
        }
        $this->assertCount(RadianceIdDecide::MISMATCH_LIMIT, $this->checks());
        // the sixth: Radiance ID is not asked about the shop's no; the shop's yes is still asked (a pause would stand),
        // and Radiance ID's no with the shop's yes lets her in on the shop's record, as the table says
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-new'));
        $this->assertSame('local fallback (throttled)', Auth::how());
        $this->assertCount(RadianceIdDecide::MISMATCH_LIMIT, $this->checks());
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        // other names are asked as ever
        $this->setting('check_sha', hash('sha256', 'olivia-pw'));
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        $this->assertSame('Radiance ID', Auth::how());
        // never permanent: after the window the name is asked about again
        $db->pdo()->exec('UPDATE shop_rpos_iam_mismatch SET at = at - ' . (RadianceIdDecide::MISMATCH_WINDOW + 1));
        $before = count($this->checks());
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertCount($before + 1, $this->checks());
    }

    public function test_no_and_the_shop_says_yes_lets_in_on_the_shops_record_counts_and_sends_the_hash_again(): void
    {
        $db = $this->db();
        $this->says('no');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('local fallback (disagree)', Auth::how());
        $this->assertSame(['disagree' => 1], array_filter(RadianceIdDecide::counts($db->pdo(), 'shop_')));
        $this->assertNotNull(self::memory($db)['out_of_step_at']);
        $this->assertSame([['password_set', 3]], array_map(static fn (array $r): array => [$r['type'], (int) $r['person_id']], self::outbox($db)));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_mismatch}'), 'only the shop-no mismatch is throttled');
    }

    public function test_no_and_the_shop_says_no_is_refused_as_today(): void
    {
        $db = $this->db();
        $this->says('no');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'));
        $this->assertNull(Auth::how());
        $this->assertSame(0, array_sum(RadianceIdDecide::counts($db->pdo(), 'shop_')));
        $this->assertSame([], self::outbox($db));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'ghost', 'ghost-pw'));
    }

    public function test_radiance_id_behind_leaves_it_to_the_shop_either_way_and_is_not_a_mismatch(): void
    {
        $db = $this->db();
        foreach (['yes', 'no'] as $answer) {
            $this->says($answer, false);
            $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'), $answer);
            $this->assertSame('local fallback (behind)', Auth::how());
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'), $answer);
        }
        $this->assertSame(['behind' => 4], array_filter(RadianceIdDecide::counts($db->pdo(), 'shop_')));
        $this->assertNull(self::memory($db)['out_of_step_at']);
        $this->assertSame([], self::outbox($db));
    }

    public function test_paused_in_radiance_id_is_refused_with_the_words_of_a_wrong_password(): void
    {
        $db = $this->db();
        $this->says('paused');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('paused in Radiance ID', Auth::how());
        $this->assertSame(Auth::BAD_LOGIN, Auth::attempt($db, 'carla', 'wrong-pw')[0], 'the same result as a wrong password');
    }

    public function test_limited_in_radiance_id_leaves_it_to_the_shop(): void
    {
        $db = $this->db();
        $this->says('limited');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('local fallback (limited)', Auth::how());
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'));
        $this->assertSame(['limited' => 2], array_filter(RadianceIdDecide::counts($db->pdo(), 'shop_')));
    }

    public function test_every_way_radiance_id_can_fail_falls_back_to_the_shops_answer(): void
    {
        $db = $this->db();
        $errors = [
            ['status' => 500, 'error' => 'boom'], ['status' => 503, 'error' => 'not_set_up'], ['status' => 409, 'error' => 'not_imported'],
            ['status' => 422, 'error' => 'invalid', 'field' => 'epoch'], ['status' => 422, 'error' => 'demo'], ['status' => 429, 'error' => 'rate_limited'],
            ['status' => 401, 'error' => 'expired'], ['status' => 409, 'error' => 'replayed'], ['status' => 413, 'error' => 'too_large'],
        ];
        foreach ($errors as $forced) {
            $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET fails = 0, skip_until = 0');
            $this->setting('force', json_encode($forced));
            $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'), $forced['error']);
            $this->assertSame('local fallback (unreachable)', Auth::how(), $forced['error']);
            $this->setting('force', json_encode($forced));
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'), $forced['error']);
        }
        // an unsigned or badly signed answer is never trusted: not even a "yes" with the owner's step
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET fails = 0, skip_until = 0');
        $this->setting('answer', 'bad_signature');
        $this->says('yes', true, 'decide');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'));
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('local fallback (unreachable)', Auth::how());
        $this->assertNull(self::memory($db)['admin_step'], 'an unsigned answer never changes the step');
        // nothing listens at all
        $this->setting('answer', null);
        $this->on('http://127.0.0.1:1');
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET fails = 0, skip_until = 0');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('local fallback (unreachable)', Auth::how());
        $this->assertGreaterThan(0, RadianceIdDecide::counts($db->pdo(), 'shop_')['unreachable']);
        $this->assertNoPlain($db, 'carla-pw', 'wrong-pw');
    }

    public function test_three_failures_in_a_row_skip_radiance_id_for_sixty_seconds_then_it_is_tried_again(): void
    {
        $db = $this->db();
        $this->setting('answer', 'bad_signature');
        for ($i = 0; $i < RadianceIdDecide::FAIL_LIMIT; $i++) {
            $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        }
        $this->assertCount(3, $this->checks());
        $skip = (int) self::memory($db)['skip_until'];
        $this->assertEqualsWithDelta(time() + RadianceIdDecide::SKIP_SECONDS, $skip, 3);
        // skipped: no request at all, the shop's answer, and no fallback counted for it
        $began = microtime(true);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertCount(3, $this->checks());
        $this->assertLessThan(1.0, microtime(true) - $began);
        $this->assertSame(RadianceIdDecide::PLAN_HOLD, RadianceIdDecide::plan($db));
        $this->assertSame(RadianceIdDecide::PLAN_ASK, RadianceIdDecide::plan($db, $skip));
        // after the minute it is tried again; one failure more skips it again (the run of failures is not forgotten)
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET skip_until = ' . (time() - 1));
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertCount(4, $this->checks());
        $this->assertGreaterThan(time(), (int) self::memory($db)['skip_until']);
        // a good answer ends the run
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET skip_until = ' . (time() - 1));
        $this->setting('answer', null);
        $this->says('yes');
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame('Radiance ID', Auth::how());
        $this->assertSame([0, 0], [(int) self::memory($db)['fails'], (int) self::memory($db)['skip_until']]);
    }

    public function test_a_slow_radiance_id_never_holds_a_sign_in_past_the_cap(): void
    {
        $this->assertSame(3, RadianceId::TIMEOUTS['check'], 'the doc\'s hard cap: 3 seconds');
        $db = $this->db();
        $this->setting('delay', '3');
        $this->on('', ['timeouts' => ['check' => 0.5]]);
        $began = microtime(true);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $took = microtime(true) - $began;
        $this->assertSame('local fallback (unreachable)', Auth::how());
        $this->assertLessThan(1.5, $took, 'the wait ended at the cap, not at the stand-in\'s 3 s');
        // and the real cap, 3 s, on a Radiance ID that takes 4: back in about 3 s with the shop's answer
        $this->setting('delay', '4');
        $this->on();
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET fails = 0, skip_until = 0');
        $began = microtime(true);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $took = microtime(true) - $began;
        $this->assertGreaterThan(2.5, $took);
        $this->assertLessThan(3.9, $took, 'never more than the cap and one bcrypt');
        $this->assertSame('local fallback (unreachable)', Auth::how());
        // let the stand-in's slow workers finish before the next test clears its tables
        $this->setting('delay', null);
        sleep(2);
    }

    public function test_the_owners_step_shadow_makes_the_shop_decide_and_sends_the_compare_as_in_p1(): void
    {
        $db = $this->db();
        $this->says('no', true, 'shadow');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertNull(Auth::how(), 'the shop decides: nothing to say');
        $this->assertSame('shadow', self::memory($db)['admin_step']);
        $this->assertCount(1, $this->checks());
        // from then on (for 5 minutes) it is not asked, and the P1 compare is queued (as it is at every step)
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertCount(1, $this->checks());
        $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_compare}'));
        // the owner steps forward: heard at the next sign-in after the 5 minutes
        $this->says('yes', true, 'decide');
        $db->pdo()->exec('UPDATE shop_rpos_iam_decide SET admin_step_at = admin_step_at - ' . (RadianceIdDecide::STEP_FRESH + 1));
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame('Radiance ID', Auth::how());
        $this->assertSame('decide', self::memory($db)['admin_step']);
    }

    public function test_the_owners_step_local_makes_the_shop_decide_and_radiance_id_is_not_asked_again(): void
    {
        $db = $this->db();
        $this->says('yes', true, 'local');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-pw'));
        $this->assertNull(Auth::how());
        $this->assertSame('local', self::memory($db)['admin_step']);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertCount(1, $this->checks(), 'asked once; local is believed for 5 minutes');
        $this->assertSame(0, array_sum(RadianceIdDecide::counts($db->pdo(), 'shop_')));
    }

    public function test_an_md5_password_still_upgrades_at_the_shop_and_goes_out_through_the_outbox(): void
    {
        $db = $this->db();
        $this->says('yes');
        $this->assertSame([Auth::OK, 5], Auth::attempt($db, 'oldtimer', 'legacy-pw'));
        $this->assertSame(2, (int) $db->value('SELECT hash_version FROM {employees} WHERE person_id = 5'));
        $this->assertSame([1], array_map(static fn (array $c): int => (int) $c['hash_version'], $this->checks()), 'the version before the upgrade');
        $this->assertContains('password_set', array_column(self::outbox($db), 'type'));
        $this->assertNoPlain($db, 'legacy-pw');
    }

    public function test_an_unknown_name_takes_the_time_of_a_wrong_password_and_support_and_keys_are_never_asked(): void
    {
        $db = $this->db();
        $this->says('no');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'nobody.here', 'x-pw'));
        $this->assertCount(1, $this->checks(), 'an unknown name is asked like any other (Radiance ID spends the same time)');
        foreach (['super', 'SUPER', \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1')] as $name) {
            $this->assertSame(Auth::BAD_LOGIN, Auth::attempt($db, $name, 'anything')[0]);
        }
        $this->assertCount(1, $this->checks(), 'Radiance support and an access key\'s name never leave the shop');
    }

    public function test_the_sign_in_gates_come_before_radiance_id_and_the_apps_say_their_device(): void
    {
        $db = $this->db();
        $this->says('yes');
        \Radiance\AppConfig::set_all(['application_status' => '0']);
        $this->assertSame(Auth::UNPAID, Auth::attempt($db, 'carla', 'carla-pw')[0]);
        \Radiance\AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '1']);
        $this->assertSame(Auth::BAD_CAPTCHA, Auth::attempt($db, 'carla', 'carla-pw', static fn (string $r): bool => false)[0]);
        \Radiance\AppConfig::set_all(['turnstile_enable' => '0']);
        $this->assertSame([], $this->checks(), 'unpaid and reCAPTCHA are checked first, as today');
        // sync/signin passes the device's platform (B3: the same table, device windows or android)
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw', null, '', 'windows'));
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw', null, '', 'android'));
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw', null, '', 'something-else'));
        $this->assertSame(['windows', 'android', 'unknown'], array_column($this->checks(), 'device'));
        $sync = (string) file_get_contents(dirname(__DIR__) . '/modules/sync/Sync.php');
        $this->assertStringContainsString("(string) (\$this->device['platform'] ?? 'unknown')", $sync);
    }

    public function test_a_password_too_long_to_seal_or_a_file_without_an_epoch_is_the_shops_alone(): void
    {
        $db = $this->db();
        $this->says('yes');
        $long = str_repeat('p', 1100);
        $this->assertSame(Auth::BAD_LOGIN, Auth::attempt($db, 'carla', $long)[0]);
        $this->assertSame([], $this->checks());
        $db->pdo()->exec('DELETE FROM shop_rpos_iam_epoch');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame([], $this->checks());
    }

    #[RunInSeparateProcess]
    public function test_the_demo_never_asks_radiance_id_whatever_its_env_says(): void
    {
        define('ENV', 'demo');
        define('RPOS_TENANT', 'demo');
        RadianceIdCompare::use_shop(null);
        RadianceIdDecide::use_mode(null);
        $this->on();
        $GLOBALS['rpos_env'] = ['RADIANCE_ID' => 'decide'];
        $this->says('no');
        $db = $this->db();
        $this->assertSame('off', RadianceIdDecide::mode());
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'olivia', 'wrong'));
        $this->assertNull(Auth::how());
        $this->assertSame([], $this->checks(), 'the demo never calls iam/check');
        $this->assertSame(0, (int) $this->state()->query("SELECT COUNT(*) FROM calls")->fetchColumn(), 'nor anything else');
    }

    public function test_only_auth_attempt_calls_the_check(): void
    {
        $callers = [];
        $root = dirname(__DIR__);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || preg_match('#/(tests|dev|vendor|node_modules|core/lib|\.claude)/#', $path) === 1) {
                continue;
            }
            if (str_contains((string) file_get_contents($path), 'RadianceIdDecide::judge(')) {
                $callers[] = substr($path, strlen($root) + 1);
            }
        }
        $this->assertSame(['core/Auth.php'], $callers, 'passkeys, Google, passes and access keys are the shop\'s alone');
    }

    public function test_the_logs_hold_the_typed_name_and_words_never_a_password_or_a_hash(): void
    {
        $db = $this->db();
        $this->setting('check_sha', hash('sha256', 'carla-new'));
        Auth::attempt($db, 'carla', 'carla-new');
        $this->says('no');
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->says('yes', false);
        Auth::attempt($db, 'olivia', 'olivia-pw');
        $hash = (string) $db->value('SELECT password FROM {employees} WHERE person_id = 3');
        // the shop's own file keeps its hash (that is its record); the typed passwords are in no file and no log
        $this->assertNoPlain($db, 'carla-new', 'carla-pw', 'olivia-pw');
        $this->assertStringNotContainsString($hash, is_file($this->errors) ? (string) file_get_contents($this->errors) : '');
        $this->assertStringNotContainsString($hash, (string) file_get_contents(self::$log));
        $log = implode("\n", self::activity($db));
        foreach (['carla-new', 'carla-pw', 'olivia-pw', $hash] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
        $this->assertStringNotContainsString('olivia-pw', (string) file_get_contents(self::$log));
    }
}

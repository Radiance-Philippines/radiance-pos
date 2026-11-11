<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;
use Radiance\RadianceIdOutbox;

/*
 * Radiance ID's sender (radiance-pos #321; tools/iam-send.php; radianceph docs/IAM.md §API 5 and 7) against a stand-in
 * Radiance ID on PHP's built-in server with 4 workers (tests/fixtures/fake_radiance_id.php, as the admin's
 * FakeRadianceId): every switched-on shop's outbox oldest first, at most 500 a call; acknowledged, deleted up to
 * acked_through; a batch sent again applied once; 409 gap sent again from `expected`, or stopped when the outbox can't
 * fill it; not_imported and not_set_up stop the shop and the next run goes on; an answer whose signature doesn't check
 * deletes nothing; never the demo or a shop with the switch off; counts only, never a hash or a sealed value, in its
 * output or the stand-in's log. The host key is the one tools/iam-keys.php makes in the test's own home.
 */
require_once dirname(__DIR__) . '/tools/new-shop.php';
require_once dirname(__DIR__) . '/tools/iam-send.php';

final class RadianceIdSendTest extends TestCase
{
    private static ?array $server = null;
    private static int $pid = 0;
    private static int $port = 0;
    private static string $root = '';
    private static string $state = '';
    private static string $log = '';
    private static string $intake = '';
    private static string $answer = '';
    private static string $built = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$root = sys_get_temp_dir() . '/rpos-iam-send-' . bin2hex(random_bytes(4));
        mkdir(self::$root . '/tenants', 0700, true);
        self::$built = self::$root . '/built.sqlite';
        rpos_new_shop_build(self::$built, ['company' => 'Send Test', 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'admin',
            'admin_password_hash' => password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        // POS v3's host key, as the host makes it
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/iam-keys.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => self::$root, 'PATH' => (string) getenv('PATH')]);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        TestCase::assertSame(0, proc_close($p));
        TestCase::assertSame(1, preg_match('/^public key: (\S+)$/m', $out, $m));
        $pos_public = $m[1];
        self::$intake = sodium_crypto_box_keypair();
        self::$answer = sodium_crypto_sign_keypair();

        self::$state = self::$root . '/fake-rid.sqlite';
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE shops (slug TEXT PRIMARY KEY, imported INTEGER NOT NULL DEFAULT 0, last INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE nonces (nonce TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE applied (id INTEGER PRIMARY KEY, shop TEXT, seq INTEGER, type TEXT, person INTEGER, sealed INTEGER, opened INTEGER)');
        $db->exec('CREATE TABLE calls (id INTEGER PRIMARY KEY, path TEXT, at INTEGER, bytes INTEGER, status INTEGER, error TEXT, changes INTEGER, first_seq INTEGER)');
        $db->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
        $db = null;

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$log = self::$root . '/fake-rid.log';
        self::$server = [proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/fake_radiance_id.php'], [0 => ['pipe', 'r'], 1 => ['file', self::$log, 'a'], 2 => ['file', self::$log, 'a']], $pipes, null, [
            'PHP_CLI_SERVER_WORKERS' => '4',
            'FAKE_RID_DB' => self::$state,
            'FAKE_RID_POS' => $pos_public,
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
            // by its PID: the server and its 4 workers (its children)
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
        RadianceId::use(['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
        $this->state()->exec('DELETE FROM shops; DELETE FROM applied; DELETE FROM calls; DELETE FROM settings');
        foreach (glob(self::$root . '/tenants/*', GLOB_ONLYDIR) ?: [] as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        putenv('RPOS_HOME=' . self::$root);
    }

    protected function tearDown(): void
    {
        putenv('RPOS_HOME');
        RadianceId::forget();
    }

    private function state(): PDO
    {
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 10000');

        return $db;
    }

    /** A shop with its .env (the switch on unless said) and its outbox: $changes of the kinds the hooks write */
    private function shop(string $slug, int $changes, string $env = "RADIANCE_ID=shadow\n"): PDO
    {
        mkdir(self::$root . '/tenants/' . $slug, 0700, true);
        copy(self::$built, self::$root . '/tenants/' . $slug . '/pos.sqlite');
        file_put_contents(self::$root . '/tenants/' . $slug . '/.env', 'BASE_URL=https://posv3.example.test/' . $slug . "/\n" . $env);
        $db = $this->pdo($slug);
        $insert = $db->prepare('INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (?, ?, ?, ?)');
        $kinds = [
            static fn (): array => ['made', RadianceIdOutbox::sealed(['username' => 'maria', 'name' => 'Maria Santos', 'email' => null, 'hash_version' => 2, 'hash' => self::seeded(), 'password_at' => 1794787200, 'new_password_due' => false, 'deleted' => false])],
            static fn (): array => ['renamed', ['username' => 'maria.s']],
            static fn (): array => ['password_set', ['hash_version' => 2, 'hash_sealed' => RadianceId::seal(self::seeded()), 'password_at' => 1794787300, 'new_password_due' => false]],
            static fn (): array => ['updated', ['name' => 'Maria S. Santos', 'email' => 'maria@example.com', 'new_password_due' => true]],
            static fn (): array => ['deleted', []],
        ];
        for ($i = 0; $i < $changes; $i++) {
            [$type, $fields] = $kinds[$i % 5]();
            $insert->execute([1794787200 + $i, $type, 3, json_encode($fields, JSON_UNESCAPED_SLASHES)]);
        }

        return $db;
    }

    private function pdo(string $slug): PDO
    {
        return new PDO('sqlite:' . self::$root . '/tenants/' . $slug . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** The hash the tests seed (one bcrypt, made once): it must never show anywhere but sealed */
    private static function seeded(): string
    {
        static $hash = null;

        return $hash ??= password_hash('seeded-password', PASSWORD_BCRYPT, ['cost' => 4]);
    }

    private static function seqs(PDO $db): array
    {
        return array_map('intval', $db->query('SELECT seq FROM rpos_iam_outbox ORDER BY seq')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function imported(string $slug, int $last = 0): void
    {
        $this->state()->prepare('INSERT INTO shops (slug, imported, last) VALUES (?, 1, ?) ON CONFLICT (slug) DO UPDATE SET imported = 1, last = excluded.last')->execute([$slug, $last]);
    }

    private function mode(string $key, ?string $value): void
    {
        $value === null ? $this->state()->prepare('DELETE FROM settings WHERE key = ?')->execute([$key])
            : $this->state()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** @return array{0: int, 1: string, 2: string} [exit, stdout, stderr] */
    private function send(array $args = []): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = rpos_iam_send_main(array_merge(['iam-send.php'], $args), $out, $err);
        rewind($out);
        rewind($err);
        $said = [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
        $this->assertNothingSecret($said[1] . $said[2]);

        return $said;
    }

    private function assertNothingSecret(string $text): void
    {
        $this->assertStringNotContainsString(self::seeded(), $text);
        $this->assertStringNotContainsString('$2y$', $text);
        $this->assertStringNotContainsString('seeded-password', $text);
    }

    /** @return list<array{seq: int, type: string, sealed: int, opened: int}> what the stand-in applied for a shop */
    private function applied(string $slug): array
    {
        $s = $this->state()->prepare('SELECT seq, type, sealed, opened FROM applied WHERE shop = ? ORDER BY id');
        $s->execute([$slug]);

        return array_map(static fn (array $r): array => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $r), $s->fetchAll());
    }

    public function test_not_imported_then_acked_then_safe_to_run_again(): void
    {
        $db = $this->shop('lmt', 7);
        // before the shop's first copy: stopped, nothing deleted, the next run tries again
        [$code, $out] = $this->send();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('iam-send: lmt: 7 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 7 left; stopped: not_imported (the next run tries again)', $out);
        $this->assertSame(range(1, 7), self::seqs($db));

        // copied: every change sent in order, every seal opened, all of it deleted
        $this->imported('lmt');
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('iam-send: lmt: 7 waiting, 7 sent in 1 call(s), acked through 7, 7 deleted, 0 left', $out);
        $this->assertStringContainsString('iam-send: 1 shop(s): 7 sent, 7 deleted, 0 left', $out);
        $this->assertSame([], self::seqs($db));
        $applied = $this->applied('lmt');
        $this->assertSame(range(1, 7), array_column($applied, 'seq'));
        $this->assertSame(['made', 'renamed', 'password_set', 'updated', 'deleted', 'made', 'renamed'], array_column($applied, 'type'));
        foreach ($applied as $a) {
            $this->assertSame($a['sealed'], $a['opened'], 'every sealed hash opened with the intake key, as a hash: ' . $a['seq']);
        }
        $this->assertSame(3, array_sum(array_column($applied, 'sealed')));

        // again: nothing waiting, nothing sent
        $calls = (int) $this->state()->query('SELECT COUNT(*) FROM calls')->fetchColumn();
        [$code, $out] = $this->send();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('lmt: 0 waiting, 0 sent in 0 call(s)', $out);
        $this->assertSame($calls, (int) $this->state()->query('SELECT COUNT(*) FROM calls')->fetchColumn());

        // more changes: numbered on (never 1 again), sent on
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        $this->assertSame([8], self::seqs($db));
        $this->send();
        $this->assertSame(range(1, 8), array_column($this->applied('lmt'), 'seq'));
    }

    public function test_a_batch_whose_answer_was_lost_is_sent_again_and_applied_once(): void
    {
        $db = $this->shop('lmt', 3);
        $this->imported('lmt');
        $this->mode('answer', 'lost');
        [, $out] = $this->send();
        $this->assertStringContainsString('lmt: 3 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 3 left; stopped: untrusted (the next run tries again)', $out);
        $this->assertSame([1, 2, 3], self::seqs($db), 'no trusted answer: nothing deleted');
        $this->assertSame([1, 2, 3], array_column($this->applied('lmt'), 'seq'), 'Radiance ID has them');
        // the next run: the same numbers again, acknowledged, not applied twice
        $this->mode('answer', null);
        [, $out] = $this->send();
        $this->assertStringContainsString('lmt: 3 waiting, 3 sent in 1 call(s), acked through 3, 3 deleted, 0 left', $out);
        $this->assertSame([1, 2, 3], array_column($this->applied('lmt'), 'seq'));
        $this->assertSame([], self::seqs($db));
    }

    public function test_a_gap_is_sent_again_from_expected_or_stops_when_the_outbox_cant_fill_it(): void
    {
        // Radiance ID has 1..4 already and says so with a gap: sent again from 5
        $db = $this->shop('lmt', 8);
        $this->imported('lmt', 4);
        $this->mode('force', json_encode(['status' => 409, 'error' => 'gap', 'expected' => 5]));
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 8 waiting, 4 sent in 2 call(s), acked through 8, 8 deleted, 0 left', $out);
        $this->assertSame([5, 6, 7, 8], array_column($this->applied('lmt'), 'seq'));
        $this->assertSame([null, 5], array_map(static fn ($v) => $v === null ? null : (int) $v, $this->state()->query('SELECT first_seq FROM calls ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame([], self::seqs($db));

        // Radiance ID lost what it had (a restore): it expects 1, the outbox starts at 9; nothing here fills it
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}'), (2, 'deleted', 3, '{}')");
        $this->imported('lmt', 0);
        [$code, $out] = $this->send();
        $this->assertSame(1, $code, 'a person has to look');
        $this->assertStringContainsString('lmt: 2 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 2 left; stopped: gap (a gap the outbox can\'t fill: export the shop again (tools/iam-export.php))', $out);
        $this->assertSame([9, 10], self::seqs($db), 'nothing deleted');
    }

    public function test_an_answer_not_signed_by_radiance_id_deletes_nothing(): void
    {
        $db = $this->shop('lmt', 4);
        $this->imported('lmt');
        $this->mode('answer', 'bad_signature');
        [$code, $out] = $this->send();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('lmt: 4 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 4 left; stopped: untrusted (the next run tries again)', $out);
        $this->assertSame([1, 2, 3, 4], self::seqs($db));
        // nor a forged error: a refusal signed by someone else is not acted on either
        $this->mode('force', json_encode(['status' => 409, 'error' => 'gap', 'expected' => 3]));
        [, $out] = $this->send();
        $this->assertStringContainsString('stopped: untrusted', $out);
        $this->assertSame([1, 2, 3, 4], self::seqs($db));
    }

    public function test_not_set_up_stops_the_shop_and_the_next_run_goes_on(): void
    {
        $db = $this->shop('lmt', 2);
        $this->imported('lmt');
        $this->mode('force', json_encode(['status' => 503, 'error' => 'not_set_up']));
        [, $out] = $this->send();
        $this->assertStringContainsString('lmt: 2 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 2 left; stopped: not_set_up (the next run tries again)', $out);
        $this->assertSame([1, 2], self::seqs($db));
        [, $out] = $this->send();
        $this->assertStringContainsString('lmt: 2 waiting, 2 sent in 1 call(s), acked through 2, 2 deleted, 0 left', $out);

        // not set up here (no keys, as before iam:keys ran): nothing is sent at all
        $this->shop('pgt', 2);
        $calls = (int) $this->state()->query('SELECT COUNT(*) FROM calls')->fetchColumn();
        RadianceId::use(['url' => 'http://127.0.0.1:' . self::$port, 'home' => self::$root, 'intake' => '', 'answer' => []]);
        [$code, $out] = $this->send();
        $this->assertSame([0, "iam-send: Radiance ID is not set up here (its keys in core/RadianceId, or run/keys/iam-host): nothing sent for 2 shop(s); the next run tries again\n"], [$code, $out]);
        $this->assertSame($calls, (int) $this->state()->query('SELECT COUNT(*) FROM calls')->fetchColumn());
    }

    public function test_at_most_500_a_call_and_only_switched_on_shops(): void
    {
        $db = $this->shop('lmt', 0);
        $db->exec('BEGIN');
        $insert = $db->prepare("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (?, 'updated', 3, ?)");
        for ($i = 1; $i <= 1203; $i++) {
            $insert->execute([$i, json_encode(['name' => 'Name ' . $i])]);
        }
        $db->exec('COMMIT');
        $this->imported('lmt');
        $this->shop('demo', 3);
        $this->imported('demo');
        $this->shop('off', 3, "RADIANCE_ID=\n");
        $this->imported('off');
        $this->shop('local', 3, "RADIANCE_ID=local\n");
        $this->imported('local');
        $this->shop('demoenv', 3, "ENV=demo\nRADIANCE_ID=shadow\n");
        $this->imported('demoenv');
        $this->assertSame(['lmt'], array_keys(rpos_iam_send_shops(self::$root)), 'never the demo, never a shop with the switch off');
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 1203 waiting, 1203 sent in 3 call(s), acked through 1203, 1203 deleted, 0 left', $out);
        $this->assertStringNotContainsString('demo', $out);
        $this->assertSame([500, 500, 203], array_map('intval', $this->state()->query('SELECT changes FROM calls ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame([], $this->applied('demo'));
        $this->assertSame([], $this->applied('off'));
        // one shop by its slug
        $this->shop('pgt', 2);
        $this->imported('pgt');
        [, $out] = $this->send(['pgt']);
        $this->assertStringContainsString('pgt: 2 waiting, 2 sent', $out);
        $this->assertStringNotContainsString('lmt:', $out);
        $this->assertSame(2, $this->send(['../x'])[0]);
    }

    public function test_a_second_run_at_the_same_time_leaves_it_to_the_first(): void
    {
        $db = $this->shop('lmt', 2);
        $this->imported('lmt');
        @mkdir(self::$root . '/run', 0700, true);
        $lock = fopen(self::$root . '/run/iam-send.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            [$code, $out] = $this->send();
            $this->assertSame([0, "iam-send: another run is sending; this one leaves it to that\n"], [$code, $out]);
            $this->assertSame([1, 2], self::seqs($db));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_no_hash_or_seal_in_the_stand_ins_log(): void
    {
        $this->shop('lmt', 5);
        $this->imported('lmt');
        $this->send();
        clearstatcache();
        $log = is_file(self::$log) ? (string) file_get_contents(self::$log) : '';
        $this->assertNothingSecret($log);
        // nor in the stand-in's state (it keeps numbers and types, never a hash)
        $state = (string) file_get_contents(self::$state) . (is_file(self::$state . '-wal') ? (string) file_get_contents(self::$state . '-wal') : '');
        $this->assertNothingSecret($state);
    }
}

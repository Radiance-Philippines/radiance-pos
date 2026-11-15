<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;
use Radiance\RadianceIdCompare;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdEpoch;
use Radiance\RadianceIdOutbox;

/*
 * Radiance ID's sender (radiance-pos #321; tools/iam-send.php; radianceph docs/IAM.md §API 5 and 7) against a stand-in
 * Radiance ID on PHP's built-in server with 4 workers (tests/fixtures/fake_radiance_id.php, as the admin's
 * FakeRadianceId): every switched-on shop's outbox oldest first, at most 500 a call; acknowledged, deleted up to
 * acked_through; a batch sent again applied once; 409 gap sent again from `expected`, or stopped when the outbox can't
 * fill it; not_imported and not_set_up stop the shop and the next run goes on; an answer whose signature doesn't check
 * deletes nothing; never the demo or a shop with the switch off; counts only, never a hash or a sealed value, in its
 * output or the stand-in's log. The host key is the one tools/iam-keys.php makes in the test's own home.
 * The shop file's epoch (#354; core/RadianceIdEpoch, migrations/0056): on every batch, Radiance ID's pattern, the same
 * run after run; 409 epoch_changed answered with a full re-copy with the file's epoch, then the changes go on; a
 * restored file (its numbers went back, seen by the host or by Radiance ID's acked_through) gets a new epoch, in its
 * activity log, and Radiance ID is asked at once, so the re-copy comes even with nothing waiting.
 */
require_once dirname(__DIR__) . '/tools/new-shop.php';
require_once dirname(__DIR__) . '/tools/iam-send.php';
require_once dirname(__DIR__) . '/tools/iam-epoch.php';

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
        $this->state()->exec('DELETE FROM shops; DELETE FROM applied; DELETE FROM calls; DELETE FROM settings; DELETE FROM imports; DELETE FROM compares');
        foreach (array_merge(glob(self::$root . '/tenants/*', GLOB_ONLYDIR) ?: [], [self::$root . '/run/iam']) as $dir) {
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

    /** Radiance ID has the shop's copy: up to $last, with $epoch (null: the shop file's own) */
    private function imported(string $slug, int $last = 0, ?string $epoch = null): void
    {
        $epoch ??= (string) RadianceIdEpoch::read($this->pdo($slug));
        $this->state()->prepare('INSERT INTO shops (slug, imported, last, epoch) VALUES (?, 1, ?, ?) ON CONFLICT (slug) DO UPDATE SET imported = 1, last = excluded.last, epoch = excluded.epoch')
            ->execute([$slug, $last, $epoch]);
    }

    /** What Radiance ID keeps of a shop: [imported, last, epoch] */
    private function rid_shop(string $slug): array
    {
        $s = $this->state()->prepare('SELECT imported, last, epoch FROM shops WHERE slug = ?');
        $s->execute([$slug]);
        $row = $s->fetch();

        return $row === false ? [] : [(int) $row['imported'], (int) $row['last'], $row['epoch']];
    }

    /** @return list<array<string, mixed>> the copies Radiance ID took */
    private function imports(string $slug): array
    {
        $s = $this->state()->prepare('SELECT batch, epoch, outbox_seq, people, opened, restarted FROM imports WHERE shop = ? ORDER BY id');
        $s->execute([$slug]);

        return $s->fetchAll();
    }

    /** @return list<array{0: string, 1: ?string, 2: ?string}> each call: [path, error, epoch] */
    private function calls(): array
    {
        return array_map(static fn (array $r): array => [(string) $r['path'], $r['error'], $r['epoch']], $this->state()->query('SELECT path, error, epoch FROM calls ORDER BY id')->fetchAll());
    }

    /** A person of the shop file, with a password of their own */
    private static function person(PDO $db, int $id, string $username): void
    {
        $db->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, 'P', ?, '', '', '', '', '', '', '', '', '')")->execute([$id, (string) $id]);
        $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES (?, ?, ?, 0, 2, '', '')")->execute([$username, self::seeded(), $id]);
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

    public function test_every_batch_carries_the_shop_files_epoch_the_same_run_after_run(): void
    {
        $db = $this->shop('lmt', 3);
        $epoch = (string) RadianceIdEpoch::read($db);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $epoch, 'bin2hex(random_bytes(16)), made by migration 0056');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,64}$/D', $epoch, 'the admin\'s ShadowImport::EPOCH');
        $this->imported('lmt');
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 3 waiting, 3 sent in 1 call(s), acked through 3, 3 deleted, 0 left', $out);
        $this->assertStringNotContainsString('epoch', $out, 'nothing to say about a file the host knows');
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        $this->send();
        $this->assertSame([['/iam/shadow/changes', null, $epoch], ['/iam/shadow/changes', null, $epoch]], $this->calls(), 'the same epoch on every batch');
        $this->assertSame($epoch, RadianceIdEpoch::read($db), 'kept in the file');
        // what the host saw of the file: its epoch, the outbox's last number, Radiance ID has it; closed to others
        $seen = RadianceIdEpoch::seen_file(self::$root, 'lmt');
        $this->assertSame(['epoch' => $epoch, 'seq' => 4, 'told' => true], RadianceIdEpoch::seen(self::$root, 'lmt'));
        $this->assertSame(0600, fileperms($seen) & 0777);
        $this->assertSame(0700, fileperms(dirname($seen)) & 0777);

        // Radiance ID refuses a batch without one (what the first live copy met, #354), naming the field only
        $r = RadianceId::post('changes', (string) json_encode(['v' => 1, 'shop' => 'lmt', 'changes' => []]));
        $this->assertSame([422, 'invalid', RadianceId::FIX, 'epoch'], [$r['status'], $r['error'], $r['next'], $r['answer']['field'] ?? null]);
        $this->assertSame('invalid', RadianceId::post('changes', (string) json_encode(['v' => 1, 'shop' => 'lmt', 'epoch' => 'short', 'changes' => []]))['error']);
    }

    public function test_epoch_changed_is_answered_with_a_full_recopy_then_the_changes_go_on(): void
    {
        // Radiance ID's last copy came with another epoch (a restored file it heard of first): it refuses these changes
        $db = $this->shop('lmt', 4);
        self::person($db, 3, 'maria');
        $epoch = (string) RadianceIdEpoch::read($db);
        $this->imported('lmt', 2, str_repeat('ab', 16));
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 4 waiting, 4 sent in 3 call(s), acked through 4, 4 deleted, 0 left; re-copied with its epoch (2 people)', $out);
        $this->assertSame([['/iam/shadow/changes', 'epoch_changed', $epoch], ['/iam/shadow/import', null, $epoch], ['/iam/shadow/changes', null, $epoch]], $this->calls());
        // the copy: the file's epoch, taken whatever its outbox_seq (a new epoch), its seals opened
        $copy = $this->imports('lmt');
        $this->assertCount(1, $copy);
        $this->assertSame([$epoch, 4, 2, 2, 1], [$copy[0]['epoch'], (int) $copy[0]['outbox_seq'], (int) $copy[0]['people'], (int) $copy[0]['opened'], (int) $copy[0]['restarted']]);
        $this->assertSame([1, 4, $epoch], $this->rid_shop('lmt'));
        // the changes up to the copy's outbox_seq are in it: acknowledged, never applied one by one
        $this->assertSame([], $this->applied('lmt'));
        $this->assertSame([], self::seqs($db));
        $this->assertTrue(RadianceIdEpoch::seen(self::$root, 'lmt')['told']);

        // a re-copy that can't be made (two people share a username): stopped, nothing deleted, a person looks
        $db->exec('DROP INDEX employees__username');
        self::person($db, 4, 'MARIA');
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        $this->imported('lmt', 4, str_repeat('cd', 16));
        [$code, $out] = $this->send();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('lmt: 1 waiting, 0 sent in 1 call(s), acked through 0, 0 deleted, 1 left; stopped: epoch_changed (its re-copy: two people share a username (any case): people 3 and 4; fix the shop first; a person has to look)', $out);
        $this->assertSame([5], self::seqs($db));
        $this->assertCount(1, $this->imports('lmt'));
    }

    public function test_a_restored_shop_file_gets_a_new_epoch_and_radiance_id_a_full_recopy(): void
    {
        // the nightly backup holds the outbox at 3; two more changes after it; all five sent
        $db = $this->shop('lmt', 3);
        self::person($db, 3, 'maria');
        $db = null;
        $file = self::$root . '/tenants/lmt/pos.sqlite';
        $backup = self::$root . '/tenants/lmt/pos-backup.sqlite';
        copy($file, $backup);
        $db = $this->pdo('lmt');
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}'), (2, 'deleted', 3, '{}')");
        $old = (string) RadianceIdEpoch::read($db);
        $this->imported('lmt');
        $this->send();
        $this->assertSame([1, 5, $old], $this->rid_shop('lmt'));
        $this->assertSame(['epoch' => $old, 'seq' => 5, 'told' => true], RadianceIdEpoch::seen(self::$root, 'lmt'));

        // the backup put back as the shop file: its outbox numbers start again from 3, so its next change is a 4
        // Radiance ID already applied; without a new epoch it would be acknowledged and lost
        $db = null;
        copy($backup, $file);
        $db = $this->pdo('lmt');
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (9, 'updated', 3, '{\"name\":\"After the restore\"}')");
        $this->assertSame([1, 2, 3, 4], self::seqs($db));
        $calls = count($this->calls());
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 4 waiting, 4 sent in 3 call(s), acked through 4, 4 deleted, 0 left; a new epoch (the shop file was restored: its numbers went back, or it is not the file this host saw last); re-copied with its epoch (2 people)', $out);
        $new = (string) RadianceIdEpoch::read($db);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $new);
        $this->assertNotSame($old, $new);
        $this->assertSame(['restored'], $db->query('SELECT why FROM rpos_iam_epoch')->fetchAll(PDO::FETCH_COLUMN));
        $log = $db->query("SELECT person_id, summary, before_json, after_json, device FROM rpos_activity WHERE action = 'iam.epoch'")->fetchAll();
        $this->assertCount(1, $log, 'the new epoch is in the shop\'s activity log');
        $this->assertSame([0, 'cli'], [(int) $log[0]['person_id'], $log[0]['device']]);
        $this->assertStringContainsString('the shop file was restored', $log[0]['summary']);
        $this->assertSame(['epoch' => substr($old, 0, 8) . '…'], json_decode((string) $log[0]['before_json'], true));
        $this->assertStringNotContainsString($new, (string) $log[0]['after_json'], 'only its first 8 characters');
        $this->assertSame([['/iam/shadow/changes', 'epoch_changed', $new], ['/iam/shadow/import', null, $new], ['/iam/shadow/changes', null, $new]], array_slice($this->calls(), $calls));
        $copy = $this->imports('lmt');
        $this->assertSame([$new, 4, 1], [$copy[0]['epoch'], (int) $copy[0]['outbox_seq'], (int) $copy[0]['restarted']], 'taken though Radiance ID had applied up to 5');
        $this->assertSame([1, 4, $new], $this->rid_shop('lmt'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($this->applied('lmt'), 'seq'), 'nothing applied twice: the copy carries the file as it is');
        $this->assertSame(['epoch' => $new, 'seq' => 4, 'told' => true], RadianceIdEpoch::seen(self::$root, 'lmt'));

        // the next change numbers on in the new epoch, applied as usual
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (10, 'deleted', 3, '{}')");
        [, $out] = $this->send();
        $this->assertStringContainsString('lmt: 1 waiting, 1 sent in 1 call(s), acked through 5, 1 deleted, 0 left', $out);
        $this->assertSame($new, RadianceIdEpoch::read($db), 'made once: kept until the next restore');
        @unlink($backup);
    }

    public function test_radiance_id_ahead_of_the_file_means_a_new_epoch_too(): void
    {
        // a whole-host restore: the file and this host's memory of it went back together; Radiance ID has up to 7
        $db = $this->shop('lmt', 2);
        $old = (string) RadianceIdEpoch::read($db);
        $this->imported('lmt', 7);
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 2 waiting, 2 sent in 4 call(s), acked through 2, 2 deleted, 0 left; a new epoch (the shop file was restored: Radiance ID has changes it never numbered); re-copied with its epoch (1 person)', $out);
        $new = (string) RadianceIdEpoch::read($db);
        $this->assertNotSame($old, $new);
        $this->assertSame(['answer'], $db->query('SELECT why FROM rpos_iam_epoch')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([['/iam/shadow/changes', null, $old], ['/iam/shadow/changes', 'epoch_changed', $new], ['/iam/shadow/import', null, $new], ['/iam/shadow/changes', null, $new]], $this->calls(),
            'nothing deleted on the answer that was ahead: the re-copy carries the file');
        $this->assertSame([1, 2, $new], $this->rid_shop('lmt'));
    }

    public function test_a_new_epoch_said_on_the_host_reaches_radiance_id_with_nothing_waiting(): void
    {
        // copied and quiet: nothing waits, nothing is sent
        $db = $this->shop('lmt', 1);
        $old = (string) RadianceIdEpoch::read($db);
        $this->imported('lmt');
        $this->send();
        $calls = count($this->calls());
        $this->send();
        $this->assertCount($calls, $this->calls());

        // a person restored the file and said so (tools/iam-epoch.php --new): Radiance ID is asked at once, an empty
        // batch, and its epoch_changed brings the re-copy now, not at the shop's next account change
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $this->assertSame(0, rpos_iam_epoch_main(['iam-epoch.php', 'lmt', '--new'], $out, $err));
        rewind($out);
        $new = (string) RadianceIdEpoch::read($db);
        $this->assertSame('iam-epoch: lmt: epoch ' . substr($new, 0, 8) . '… new (said restored, it was ' . substr($old, 0, 8) . "…), outbox_seq 1; Radiance ID gets a full re-copy with it (tools/iam-send.php on epoch_changed, or tools/iam-export.php)\n",
            stream_get_contents($out));
        $this->assertSame(['by_hand'], $db->query('SELECT why FROM rpos_iam_epoch')->fetchAll(PDO::FETCH_COLUMN));
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('lmt: 0 waiting, 0 sent in 2 call(s), acked through 0, 0 deleted, 0 left; re-copied with its epoch (1 person)', $out);
        $this->assertSame([['/iam/shadow/changes', 'epoch_changed', $new], ['/iam/shadow/import', null, $new]], array_slice($this->calls(), $calls));
        $this->assertSame([1, 1, $new], $this->rid_shop('lmt'));
        // taken: quiet again
        $calls = count($this->calls());
        $this->send();
        $this->assertCount($calls, $this->calls());
    }

    public function test_a_shop_file_without_migration_0056_stops_and_says_so(): void
    {
        $db = $this->shop('lmt', 2);
        $this->imported('lmt');
        $db->exec('DROP TABLE rpos_iam_epoch');
        [$code, $out] = $this->send();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('lmt: 2 waiting, 0 sent in 0 call(s), acked through 0, 0 deleted, 2 left; stopped: no_epoch (the shop file has no migration 0056 yet: tools/migrate.php; a person has to look)', $out);
        $this->assertSame([1, 2], self::seqs($db));
        $this->assertSame([], $this->calls());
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

    /** The shop's compares queued as sign-ins queue them (core/RadianceIdCompare): [username, result, version, password] */
    private function compares(PDO $db, array $rows): void
    {
        $insert = $db->prepare('INSERT INTO rpos_iam_compare (at, username, result, hash_version, password_sealed, address) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($rows as $i => [$user, $result, $version, $password]) {
            $insert->execute([time() - 5 + $i, $user, $result, $version, RadianceId::seal($password), '203.0.113.9']);
        }
    }

    public function test_the_compares_go_after_the_changes_and_are_deleted_once_acknowledged(): void
    {
        $db = $this->shop('lmt', 3);
        $this->imported('lmt');
        $this->compares($db, [['maria', 'ok', 2, 'maria-typed-pw'], ['ghost', 'denied', null, 'ghost-typed-pw']]);
        [$code, $out] = $this->send();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('lmt: 3 waiting, 3 sent in 1 call(s), acked through 3, 3 deleted, 0 left; compares: 2 sent, 0 waiting, 0 dropped', $out);
        $this->assertSame([], $db->query('SELECT id FROM rpos_iam_compare')->fetchAll());
        $paths = array_column($this->state()->query('SELECT path FROM calls ORDER BY id')->fetchAll(), 'path');
        $this->assertSame(['/iam/shadow/changes', '/iam/shadow/compare', '/iam/shadow/compare'], $paths, 'the changes first');
        $got = $this->state()->query('SELECT username, result, hash_version, address, method, pw_sha FROM compares ORDER BY id')->fetchAll();
        $this->assertSame([['maria', 'ok', 2], ['ghost', 'denied', null]], array_map(static fn (array $r): array => [$r['username'], $r['result'], $r['hash_version'] === null ? null : (int) $r['hash_version']], $got));
        $this->assertSame(['203.0.113.9', 'password', hash('sha256', 'maria-typed-pw')], [$got[0]['address'], $got[0]['method'], $got[0]['pw_sha']]);
        // run again: nothing left, nothing sent
        $calls = count($this->calls());
        $this->send();
        $this->assertCount($calls, $this->calls());
        // never a typed password in the shop file or the stand-in's log
        clearstatcache();
        $everything = (string) file_get_contents(self::$log) . (string) file_get_contents(self::$root . '/tenants/lmt/pos.sqlite');
        $this->assertStringNotContainsString('maria-typed-pw', $everything);
        $this->assertStringNotContainsString('ghost-typed-pw', $everything);
    }

    public function test_the_compares_alone_are_sent_and_a_rate_limited_radiance_id_leaves_them(): void
    {
        $db = $this->shop('lmt', 0);
        $this->imported('lmt');
        $this->send(); // Radiance ID takes the file's epoch first (an empty batch)
        $this->compares($db, [['maria', 'ok', 2, 'pw-one']]);
        // Radiance ID rate limits: kept for the next run (one try counted)
        $this->mode('force', json_encode(['status' => 429, 'error' => 'rate_limited']));
        [, $out] = $this->send();
        $this->assertStringContainsString('compares: 0 sent, 1 waiting, 0 dropped (stopped: rate_limited)', $out);
        $this->assertSame(1, (int) $db->query('SELECT tries FROM rpos_iam_compare')->fetchColumn());
        $db->exec('UPDATE rpos_iam_compare SET claimed_at = claimed_at - 3600');
        [, $out] = $this->send();
        $this->assertStringContainsString('compares: 1 sent, 0 waiting, 0 dropped', $out);
    }

    public function test_the_compares_wait_while_the_changes_have_not_all_gone(): void
    {
        $db = $this->shop('lmt', 2);
        // Radiance ID has not copied the shop yet: the changes stop (not_imported), so the compares are not sent
        $this->compares($db, [['maria', 'ok', 2, 'pw-one']]);
        [, $out] = $this->send();
        $this->assertStringContainsString('stopped: not_imported', $out);
        $this->assertStringContainsString('1 compare(s) wait for the changes to go first', $out);
        $this->assertSame([], $this->state()->query("SELECT id FROM calls WHERE path = '/iam/shadow/compare'")->fetchAll());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_iam_compare')->fetchColumn());
    }

    // ---- P2 (#360, B1): the heartbeat, the counter and the fallbacks on every batch, the sender right after a change ----

    /** @return list<array{shop: string, outbox_seq: int, fallbacks: array<string, int>, changes: int}> the batches' extras the stand-in kept */
    private function beats(): array
    {
        $this->state()->exec('CREATE TABLE IF NOT EXISTS beats (id INTEGER PRIMARY KEY AUTOINCREMENT, shop TEXT, outbox_seq INTEGER, fallbacks TEXT, changes INTEGER, at INTEGER)');

        return array_map(static fn (array $r): array => ['shop' => (string) $r['shop'], 'outbox_seq' => (int) $r['outbox_seq'], 'fallbacks' => (array) json_decode((string) $r['fallbacks'], true), 'changes' => (int) $r['changes']],
            $this->state()->query('SELECT shop, outbox_seq, fallbacks, changes FROM beats ORDER BY id')->fetchAll());
    }

    public function test_a_heartbeat_goes_every_five_minutes_when_nothing_else_does_with_the_counter_and_the_fallbacks(): void
    {
        $this->state()->exec('DROP TABLE IF EXISTS beats');
        $db = $this->shop('lmt', 0, "RADIANCE_ID=decide\n");
        $this->imported('lmt');
        $this->send(); // the first run: Radiance ID takes the file's epoch (an empty batch, which is also a heartbeat)
        $zero = ['unreachable' => 0, 'behind' => 0, 'disagree' => 0, 'limited' => 0, 'local_no' => 0];
        $this->assertSame([['shop' => 'lmt', 'outbox_seq' => 0, 'fallbacks' => $zero, 'changes' => 0]], $this->beats());
        // a minute later: nothing to say, nothing sent
        $this->send();
        $this->assertCount(1, $this->beats());
        // a change goes at once; the counter is AUTOINCREMENT's, not MAX
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        $this->send();
        $this->assertSame(1, $this->beats()[1]['outbox_seq']);
        // five minutes after the last batch: an empty one again, with the counter as it is
        $db->exec('INSERT OR IGNORE INTO rpos_iam_decide (id) VALUES (1)');
        $db->exec('UPDATE rpos_iam_decide SET heartbeat_at = ' . (time() - RadianceIdDecide::HEARTBEAT - 1));
        $this->send();
        $this->assertSame([['shop' => 'lmt', 'outbox_seq' => 1, 'fallbacks' => $zero, 'changes' => 0]], array_slice($this->beats(), 2));
        // a Shadow shop's too (the button needs a report); never the demo or a shop that is off
        $this->shop('mars', 0, "RADIANCE_ID=shadow\n");
        $this->imported('mars');
        $this->shop('venus', 0, "RADIANCE_ID=off\n");
        $this->shop('demo', 0, "ENV=demo\nRADIANCE_ID=decide\n");
        $this->send();
        $this->assertSame(['lmt', 'lmt', 'lmt', 'mars'], array_column($this->beats(), 'shop'));
    }

    public function test_every_batch_carries_the_fallback_counts_and_what_was_acknowledged_is_taken_off(): void
    {
        $this->state()->exec('DROP TABLE IF EXISTS beats');
        $db = $this->shop('lmt', 3, "RADIANCE_ID=decide\n");
        $this->imported('lmt');
        $db->exec('INSERT OR IGNORE INTO rpos_iam_decide (id) VALUES (1)');
        $db->exec('UPDATE rpos_iam_decide SET c_unreachable = 2, c_behind = 1, c_disagree = 3, c_limited = 5, c_local_no = 4');
        [, $out] = $this->send();
        $this->assertStringContainsString('3 sent', $out);
        $this->assertSame([['shop' => 'lmt', 'outbox_seq' => 3, 'fallbacks' => ['unreachable' => 2, 'behind' => 1, 'disagree' => 3, 'limited' => 5, 'local_no' => 4], 'changes' => 3]], $this->beats());
        // acknowledged: counted once, not again
        $this->assertSame([0, 0, 0, 0, 0], array_map('intval', $db->query('SELECT c_unreachable, c_behind, c_disagree, c_limited, c_local_no FROM rpos_iam_decide')->fetch(PDO::FETCH_NUM)));
        // a batch Radiance ID did not take keeps them
        $db->exec('UPDATE rpos_iam_decide SET c_behind = 7');
        $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES (1, 'deleted', 3, '{}')");
        $this->mode('answer', 'bad_signature');
        $this->send();
        $this->assertSame(7, (int) $db->query('SELECT c_behind FROM rpos_iam_decide')->fetchColumn());
        $this->mode('answer', null);
        $this->send();
        $this->assertSame(0, (int) $db->query('SELECT c_behind FROM rpos_iam_decide')->fetchColumn());
    }

    public function test_a_shop_file_without_the_decide_tables_sends_its_batches_as_before(): void
    {
        $this->state()->exec('DROP TABLE IF EXISTS beats');
        $db = $this->shop('lmt', 2, "RADIANCE_ID=shadow\n");
        $db->exec('DROP TABLE rpos_iam_decide; DROP TABLE rpos_iam_mismatch');
        $this->imported('lmt');
        [$code, $out] = $this->send();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 sent', $out);
        $this->assertSame([], $this->beats(), 'no counter or counts: the batch of P1');
    }

    public function test_the_shop_marked_out_of_step_is_in_step_once_its_changes_all_went(): void
    {
        $db = $this->shop('lmt', 1, "RADIANCE_ID=decide\n");
        $db->exec('INSERT OR IGNORE INTO rpos_iam_decide (id, out_of_step_at, out_of_step_why) VALUES (1, 1, \'local_no\')');
        $this->send(); // not copied yet: stopped, still out of step
        $this->assertSame('local_no', $db->query('SELECT out_of_step_why FROM rpos_iam_decide')->fetchColumn());
        $this->imported('lmt');
        $this->send();
        $this->assertNull($db->query('SELECT out_of_step_at FROM rpos_iam_decide')->fetchColumn());
    }

    public function test_the_sender_runs_for_a_shop_right_after_its_change_behind_the_same_lock(): void
    {
        $db = $this->shop('lmt', 3, "RADIANCE_ID=decide\n");
        $this->imported('lmt');
        RadianceIdOutbox::use_switch(true);
        RadianceIdCompare::use_shop('lmt');
        try {
            $file = self::$root . '/tenants/lmt/pos.sqlite';
            @mkdir(self::$root . '/run', 0700, true);
            // another run is sending: left to it (the cron takes the change)
            $lock = fopen(self::$root . '/run/iam-send.lock', 'c');
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            rpos_iam_send_now('lmt', $file, self::$root);
            $this->assertSame([1, 2, 3], self::seqs($db));
            flock($lock, LOCK_UN);
            fclose($lock);
            // never the demo shop
            rpos_iam_send_now('demo', $file, self::$root);
            $this->assertSame([1, 2, 3], self::seqs($db));
            // and now: the outbox goes out
            rpos_iam_send_now('lmt', $file, self::$root);
            $this->assertSame([], self::seqs($db));
            $this->assertSame(range(1, 3), array_column($this->applied('lmt'), 'seq'));
        } finally {
            RadianceIdOutbox::use_switch(null);
            RadianceIdCompare::use_shop(null);
        }
    }

    public function test_changes_ask_for_the_send_after_the_answer_only_where_the_host_can_close_the_connection(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/core/RadianceIdOutbox.php');
        // the hooks that write the outbox end in send_soon (changed() and the self-repair resend())
        $this->assertSame(2, substr_count($source, 'self::send_soon($db);'));
        $this->assertStringContainsString('RadianceIdCompare::can_finish()', $source);
        $this->assertStringContainsString('register_shutdown_function', $source);
    }
}

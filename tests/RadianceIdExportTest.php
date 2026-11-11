<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;

/*
 * Radiance ID's first copy and POS v3's host key (radiance-pos #321; radianceph docs/IAM.md §4.6, §API 1 and 4):
 *   tools/iam-export.php <slug>: the shop file opened mode=ro and left byte for byte as it was (its mtime too), even
 *     with a writer holding changes in its WAL; one shop, never the demo; every person but super, access keys' people
 *     and anyone without a password of their own; each hash sealed; counts that match; a batch of its own; outbox_seq;
 *     the JSON only into a pipe, counts only on standard error; nothing read while Radiance ID's key isn't in the code.
 *   tools/iam-keys.php: run/keys/iam-host written once, 0600, the public half and its key id printed, never the secret.
 * Every file here is the test's own (sys_get_temp_dir), never a real shop or the real run/keys.
 */
require_once dirname(__DIR__) . '/tools/new-shop.php';
require_once dirname(__DIR__) . '/tools/iam-export.php';

final class RadianceIdExportTest extends TestCase
{
    private static string $built = '';
    private string $root = '';
    private string $intake = '';

    public static function setUpBeforeClass(): void
    {
        // one shop file built as tools/new-shop.php builds one (every migration, 0050 included), copied for each test
        self::$built = sys_get_temp_dir() . '/rpos-iam-export-built-' . bin2hex(random_bytes(4)) . '.sqlite';
        rpos_new_shop_build(self::$built, ['company' => "Botika\tNi Ana", 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'admin',
            'admin_password_hash' => password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink(self::$built . $suffix);
        }
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rpos-iam-export-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/tenants/lmt', 0700, true);
        copy(self::$built, $this->root . '/tenants/lmt/pos.sqlite');
        file_put_contents($this->root . '/tenants/lmt/.env', "BASE_URL=https://posv3.example.test/lmt/\nRADIANCE_ID=shadow\n");
        $this->intake = sodium_crypto_box_keypair();
        RadianceId::use(['intake' => base64_encode(sodium_crypto_box_publickey($this->intake))]);
        $db = $this->pdo();
        $db->exec("INSERT INTO app_config (key, value) VALUES ('timezone', 'Asia/Manila') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        $person = $db->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, ?, '', ?, '', '', '', '', '', '', '')");
        $employee = $db->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES (?, ?, ?, ?, ?, '', '')");
        foreach ([
            [3, 'Maria', 'Santos', 'maria@example.com', 'maria', password_hash('maria-pass', PASSWORD_BCRYPT, ['cost' => 4]), 0, 2],
            [4, 'Old', 'Timer', '', 'oldtimer', md5('legacy-pass'), 0, 1],
            [5, 'Wrapped', 'Timer', '', 'wrapped', password_hash(md5('wrapped-pass'), PASSWORD_BCRYPT, ['cost' => 4]), 0, 3],
            [6, 'Gone', 'Away', '', 'gone', password_hash('gone-pass', PASSWORD_BCRYPT, ['cost' => 4]), 1, 2],
            [7, 'No', 'Password', '', 'nopass', '', 0, 2],
            [8, 'Front', 'Desk', '', \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), \Radiance\AccessKey::NO_PASSWORD, 0, 2],
        ] as [$id, $first, $last, $email, $username, $hash, $deleted, $version]) {
            $person->execute([$id, $first, $last, $email]);
            $employee->execute([$username, $hash, $id, $deleted, $version]);
        }
        $db->exec("INSERT INTO rpos_person_auth (person_id, password_at, new_password_due) VALUES (2, NULL, '2026-11-10 01:00:00'), (3, '2026-11-10 10:00:00', NULL)
            ON CONFLICT (person_id) DO UPDATE SET password_at = excluded.password_at, new_password_due = excluded.new_password_due");
        // the outbox gave 1..3 and sent them (deleted): its last number is still 3
        foreach ([1, 2, 3] as $seq) {
            $db->exec("INSERT INTO rpos_iam_outbox (at, type, person_id, change_json) VALUES ($seq, 'deleted', 6, '{}')");
        }
        $db->exec('DELETE FROM rpos_iam_outbox');
        $db = null;
    }

    protected function tearDown(): void
    {
        RadianceId::forget();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function pdo(): PDO
    {
        return new PDO('sqlite:' . $this->root . '/tenants/lmt/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** @return array<string, string> person id => stored hash */
    private function hashes(): array
    {
        return array_map('strval', $this->pdo()->query('SELECT person_id, password FROM employees')->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** The files of the shop's folder: name => [sha256, mtime] */
    private function files(): array
    {
        clearstatcache();
        $out = [];
        foreach (glob($this->root . '/tenants/lmt/*') ?: [] as $file) {
            $out[basename($file)] = [hash_file('sha256', $file), filemtime($file), filesize($file)];
        }
        ksort($out);

        return $out;
    }

    public function test_the_export_carries_every_person_with_a_password_sealed(): void
    {
        $hashes = $this->hashes();
        [$export, $counts] = rpos_iam_export($this->root, 'lmt', 1794787200);
        $this->assertSame(['v', 'batch', 'shop', 'shop_name', 'exported_at', 'outbox_seq', 'people', 'counts'], array_keys($export));
        $this->assertSame([1, 'lmt', 'Botika Ni Ana', 1794787200, 3], [$export['v'], $export['shop'], $export['shop_name'], $export['exported_at'], $export['outbox_seq']],
            'outbox_seq: the last number ever given, though the outbox is empty now');
        $this->assertMatchesRegularExpression('/^lmt-20261116T000000-[0-9a-f]{8}$/D', $export['batch']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,80}$/D', $export['batch'], 'the contract\'s pattern');
        $this->assertNotSame($export['batch'], rpos_iam_export($this->root, 'lmt', 1794787200)[0]['batch'], 'a batch of its own each run');

        // super (1), the access key's person (8) and no password (7) left out; the deleted one carried, closed
        $this->assertSame([2, 3, 4, 5, 6], array_column($export['people'], 'person'));
        $this->assertSame(['people' => 5, 'hashes' => 5, 'md5' => 2], $export['counts']);
        $this->assertSame(['people' => 5, 'hashes' => 5, 'md5' => 2, 'left_out' => 3, 'outbox_seq' => 3], $counts);
        $by = array_column($export['people'], null, 'person');
        $this->assertSame(['person', 'username', 'name', 'email', 'hash_version', 'hash_sealed', 'password_at', 'new_password_due', 'deleted'], array_keys($by[3]));
        $this->assertSame(['maria', 'Maria Santos', 'maria@example.com', 2, (new DateTimeImmutable('2026-11-10 10:00:00', new DateTimeZone('Asia/Manila')))->getTimestamp(), false, false],
            [$by[3]['username'], $by[3]['name'], $by[3]['email'], $by[3]['hash_version'], $by[3]['password_at'], $by[3]['new_password_due'], $by[3]['deleted']]);
        $this->assertSame([true, null], [$by[2]['new_password_due'], $by[2]['password_at']], 'the admin asked for a new password (0049)');
        $this->assertSame([1, 3, true, null], [$by[4]['hash_version'], $by[5]['hash_version'], $by[6]['deleted'], $by[4]['email']]);
        foreach ($export['people'] as $p) {
            $this->assertSame($hashes[$p['person']], sodium_crypto_box_seal_open((string) base64_decode($p['hash_sealed'], true), $this->intake), 'person ' . $p['person']);
        }
        // never a hash in clear
        $json = (string) json_encode($export);
        foreach ($hashes as $hash) {
            if ($hash !== '' && $hash[0] !== '!') {
                $this->assertStringNotContainsString($hash, $json);
            }
        }
    }

    public function test_the_shop_file_is_left_exactly_as_it_was(): void
    {
        // a cashier's connection holds committed changes in the WAL, not yet checkpointed, while the copy is read
        $writer = $this->pdo();
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec('PRAGMA wal_autocheckpoint = 0');
        $writer->exec("UPDATE people SET first_name = 'Maria Luisa' WHERE person_id = 3");
        $before = $this->files();
        $this->assertArrayHasKey('pos.sqlite-wal', $before);
        sleep(1); // a write now would show in the mtime
        [$export] = rpos_iam_export($this->root, 'lmt', time());
        // (the -shm is SQLite's shared memory of who reads: a reader's marks may land there, as any request's do)
        $this->assertSame(array_diff_key($before, ['pos.sqlite-shm' => 1]), array_diff_key($this->files(), ['pos.sqlite-shm' => 1]), 'the shop file, its WAL and its .env: the same bytes and the same times');
        $this->assertSame('Maria Luisa Santos', array_column($export['people'], 'name', 'person')[3], 'the latest committed change is read');
        $writer = null;

        // with nothing in a WAL (the file checkpointed, no -wal or -shm yet): the shop file still untouched
        $db = $this->pdo();
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $db = null;
        $before = $this->files();
        rpos_iam_export($this->root, 'lmt', time());
        $after = $this->files();
        $this->assertSame($before['pos.sqlite'], $after['pos.sqlite']);
        // and the read-only connection refuses any write
        $ro = rpos_iam_open_ro($this->root . '/tenants/lmt/pos.sqlite');
        try {
            $ro->exec("UPDATE app_config SET value = 'x' WHERE key = 'company'");
            $this->fail('a read-only connection');
        } catch (PDOException) {
            $this->addToAssertionCount(1);
        }
        $ro = null;
        $this->assertSame($before['pos.sqlite'], $this->files()['pos.sqlite']);
    }

    public function test_one_shop_never_the_demo_and_nothing_while_not_set_up(): void
    {
        foreach (['demo' => 'never the demo shop', 'LMT' => 'not a shop slug', '../lmt' => 'not a shop slug', 'nowhere' => 'no shop file', '' => 'not a shop slug'] as $slug => $words) {
            try {
                rpos_iam_export($this->root, (string) $slug, time());
                $this->fail((string) $slug);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
        // the intake key isn't in the code: nothing read
        RadianceId::forget();
        try {
            rpos_iam_export($this->root, 'lmt', time());
            $this->fail('not set up');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not set up', $e->getMessage());
        }
        // two people sharing a username (any case) can't both be one account: refused, naming only their numbers
        RadianceId::use(['intake' => base64_encode(sodium_crypto_box_publickey($this->intake))]);
        $db = $this->pdo();
        $db->exec('DROP INDEX employees__username');
        $db->exec("UPDATE employees SET username = 'MARIA' WHERE person_id = 5");
        $db = null;
        try {
            rpos_iam_export($this->root, 'lmt', time());
            $this->fail('a shared username');
        } catch (RuntimeException $e) {
            $this->assertSame('two people share a username (any case): people 3 and 5; fix the shop first', $e->getMessage());
        }
    }

    public function test_the_tool_writes_the_json_into_a_pipe_and_counts_only_on_stderr(): void
    {
        putenv('RPOS_HOME=' . $this->root);
        try {
            $out = fopen('php://memory', 'w+');
            $err = fopen('php://memory', 'w+');
            $this->assertSame(0, rpos_iam_export_main(['iam-export.php', 'lmt'], $out, $err, false));
            rewind($out);
            rewind($err);
            $json = (string) stream_get_contents($out);
            $said = (string) stream_get_contents($err);
            $export = json_decode($json, true);
            $this->assertSame(5, $export['counts']['people'] ?? null);
            $this->assertSame("iam-export: lmt: 5 people (5 hashes, 2 md5), 3 left out (Radiance support, access keys, no password of their own), outbox_seq 3\n", $said);
            foreach (array_merge(array_values($this->hashes()), ['maria', 'Santos', $export['people'][0]['hash_sealed']]) as $secret) {
                if ($secret !== '') {
                    $this->assertStringNotContainsString($secret, $said);
                }
            }
            // the switch off: said, and the copy still made
            file_put_contents($this->root . '/tenants/lmt/.env', "BASE_URL=https://posv3.example.test/lmt/\n");
            $err = fopen('php://memory', 'w+');
            $this->assertSame(0, rpos_iam_export_main(['iam-export.php', 'lmt'], fopen('php://memory', 'w+'), $err, false));
            rewind($err);
            $this->assertStringContainsString('its RADIANCE_ID switch is off', (string) stream_get_contents($err));
            // never a screen or a file
            $file = $this->root . '/export.json';
            $handle = fopen($file, 'w');
            $err = fopen('php://memory', 'w+');
            $this->assertSame(2, rpos_iam_export_main(['iam-export.php', 'lmt'], $handle, $err));
            fclose($handle);
            $this->assertSame(0, filesize($file), 'nothing written to a file');
            $this->assertFalse(rpos_iam_export_piped(fopen('php://memory', 'w+')));
            $pipe = proc_open(['cat'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w']], $pipes);
            $this->assertTrue(rpos_iam_export_piped($pipes[0]));
            fclose($pipes[0]);
            proc_close($pipe);
        } finally {
            putenv('RPOS_HOME');
        }
    }

    /** The tool as the host runs it: with Radiance ID's keys in the code it exports into a pipe; the demo and a file are refused */
    public function test_the_command_line(): void
    {
        $run = function (array $args, bool $to_file = false): array {
            $file = $this->root . '/out-' . bin2hex(random_bytes(3));
            $p = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/tools/iam-export.php'], $args), [1 => $to_file ? ['file', $file, 'w'] : ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => $this->root, 'PATH' => (string) getenv('PATH')]);
            $out = $to_file ? '' : (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            $code = proc_close($p);

            return [$code, $to_file ? (string) file_get_contents($file) : $out, $err];
        };
        [$code, $out, $err] = $run(['lmt']);
        $this->assertSame(0, $code, $err);
        $this->assertSame('lmt', json_decode($out, true)['shop'] ?? null, 'the export, sealed to the intake key in the code');
        $this->assertStringNotContainsString('not set up', $err);
        $this->assertSame([1, '', "iam-export: demo: never the demo shop: it stays local\n"], $run(['demo']));
        $this->assertSame(2, $run([])[0]);
        $this->assertSame(2, $run(['lmt', 'pgt'])[0], 'one shop per run');
        [$code, $written, $err] = $run(['lmt'], true);
        $this->assertSame([2, ''], [$code, $written]);
        $this->assertStringContainsString('must be a pipe', $err);
    }

    public function test_the_host_key_is_made_once_closed_to_others(): void
    {
        $run = function (): array {
            // as Hostinger runs it: link() disabled (the first version used it, and left its temp files there)
            $p = proc_open([PHP_BINARY, '-d', 'disable_functions=link', dirname(__DIR__) . '/tools/iam-keys.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RPOS_HOME' => $this->root, 'PATH' => (string) getenv('PATH')]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($p), $out, $err];
        };
        [$code, $out, $err] = $run();
        $this->assertSame(0, $code, $err);
        $file = $this->root . '/run/keys/iam-host';
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms(dirname($file)) & 0777);
        $secret = base64_decode(trim((string) file_get_contents($file)), true);
        $this->assertSame(64, strlen((string) $secret));
        $public = sodium_crypto_sign_publickey_from_secretkey((string) $secret);
        $this->assertSame('public key: ' . base64_encode($public) . "\nkey id: " . substr(hash('sha256', $public), 0, 16) . "\n", $out, 'the public half and its id, nothing else');
        $this->assertStringNotContainsString(base64_encode((string) $secret), $out . $err);
        $this->assertStringNotContainsString(substr(base64_encode((string) $secret), 0, 40), $out . $err);
        $this->assertSame([], glob(dirname($file) . '/*.tmp') ?: [], 'no half-written file left');
        // what core/RadianceId reads, and signs with
        RadianceId::use(['home' => $this->root]);
        $this->assertSame($secret, RadianceId::secret());
        // never over a key that is there
        $before = hash_file('sha256', $file);
        [$code, $out, $err] = $run();
        $this->assertSame([3, ''], [$code, $out]);
        $this->assertStringContainsString('already there; nothing written', $err);
        $this->assertSame($before, hash_file('sha256', $file));
    }
}

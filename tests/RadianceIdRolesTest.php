<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;
use Radiance\RadianceIdRoles;

/*
 * Radiance ID P5a, T33 (radiance-pos #386; tools/iam-roles-send.php, core/RadianceIdRoles; radianceph docs/IAM.md §P5.4,
 * §P5.9 1 and 2) against a stand-in Radiance ID on PHP's built-in server (tests/fixtures/fake_radiance_id.php, as
 * tests/RadianceIdSendTest.php): the import body and the compare body match their fixtures field for field; no `grants` row
 * (or any row) is ever changed by the tool; the import runs only with `--import <slug>`; a failing or slow Radiance ID never
 * blocks or fails an Employees save; the demo, a staging copy, ENV=demo and a shop with the switch off send nothing.
 */
require_once dirname(__DIR__) . '/tools/new-shop.php';
require_once dirname(__DIR__) . '/tools/iam-roles-send.php';

final class RadianceIdRolesTest extends TestCase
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
        self::$root = sys_get_temp_dir() . '/rpos-iam-roles-' . bin2hex(random_bytes(4));
        mkdir(self::$root . '/tenants', 0700, true);
        self::$built = self::$root . '/built.sqlite';
        rpos_new_shop_build(self::$built, ['company' => 'Roles Test', 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'admin',
            'admin_password_hash' => password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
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
        $db->exec('CREATE TABLE roles_bodies (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT, shop TEXT, body TEXT)');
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
        RadianceId::use($this->config());
        $this->state()->exec('DELETE FROM shops; DELETE FROM calls; DELETE FROM settings; DELETE FROM roles_bodies');
        foreach (array_merge(glob(self::$root . '/tenants/*', GLOB_ONLYDIR) ?: [], [self::$root . '/run/iam', self::$root . '/STAGING']) as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        putenv('RPOS_HOME=' . self::$root);
    }

    protected function tearDown(): void
    {
        putenv('RPOS_HOME');
        RadianceId::forget();
        RadianceIdRoles::forget();
    }

    /** @return array<string, mixed> */
    private function config(?int $port = null): array
    {
        return ['url' => 'http://127.0.0.1:' . ($port ?? self::$port), 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root];
    }

    private function state(): PDO
    {
        $db = new PDO('sqlite:' . self::$state, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 10000');

        return $db;
    }

    private function pdo(string $slug): PDO
    {
        return new PDO('sqlite:' . self::$root . '/tenants/' . $slug . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /**
     * A shop with a known set of branches, permissions, people and grants (fixtures/iam_roles_import.json), and its .env
     * (the switch on unless said). Radiance support ('super') and an access key's person hold grants too: they are left out
     */
    private function shop(string $slug, string $env = "RADIANCE_ID=shadow\n"): PDO
    {
        mkdir(self::$root . '/tenants/' . $slug, 0700, true);
        copy(self::$built, self::$root . '/tenants/' . $slug . '/pos.sqlite');
        file_put_contents(self::$root . '/tenants/' . $slug . '/.env', 'BASE_URL=https://posv3.example.test/' . $slug . "/\n" . $env);
        $db = $this->pdo($slug);
        $db->exec('PRAGMA foreign_keys = OFF');
        foreach (['grants', 'permissions', 'stock_locations', 'employees'] as $table) {
            $db->exec('DELETE FROM ' . $table);
        }
        $db->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'Main', 0), (2, 'Branch B', 0), (3, 'Old branch', 1)");
        $db->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('sales', 'sales', NULL), ('items', 'items', NULL), ('employees', 'employees', NULL),
            ('sales_main', 'sales', 1), ('sales_branchb', 'sales', 2), ('items_old', 'items', 3)");
        $hash = password_hash('seeded-password', PASSWORD_BCRYPT, ['cost' => 4]);
        $insert = $db->prepare("INSERT INTO employees (person_id, username, password, hash_version, deleted, language, language_code) VALUES (?, ?, ?, 2, ?, '', '')");
        foreach ([[1, 'super', \Radiance\Support::NO_PASSWORD, 0], [11, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), \Radiance\AccessKey::NO_PASSWORD, 0], [12, 'maria', $hash, 0],
            [13, 'ben', $hash, 0], [14, 'gone', $hash, 1], [15, 'nogrants', $hash, 0]] as $row) {
            $insert->execute($row);
        }
        $db->exec('DELETE FROM people');
        $people = $db->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, 'Test', '', '', '', '', '', '', '', '', '')");
        foreach ([1, 11, 12, 13, 14, 15] as $id) {
            $people->execute([$id, 'Person' . $id]);
        }
        $grant = $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, 'home')");
        foreach ([['sales', 12], ['sales_main', 12], ['items', 13], ['sales_branchb', 13], ['items_old', 13], ['employees', 1], ['employees', 11]] as $row) {
            $grant->execute($row);
        }

        return $db;
    }

    /** Every row that access reads, as one digest: it must not move whatever the tool does */
    private function access(string $slug): string
    {
        $db = $this->pdo($slug);
        $out = [];
        foreach (['grants' => 'permission_id, person_id', 'permissions' => 'permission_id', 'stock_locations' => 'location_id', 'employees' => 'person_id'] as $table => $order) {
            $out[$table] = $db->query('SELECT * FROM ' . $table . ' ORDER BY ' . $order)->fetchAll();
        }

        return hash('sha256', json_encode($out));
    }

    private function epoch(string $slug): string
    {
        return (string) \Radiance\RadianceIdEpoch::read($this->pdo($slug));
    }

    /** @return array{0: int, 1: string, 2: string} exit code, out, err */
    private function tool(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = rpos_iam_roles_main(array_merge(['iam-roles-send.php'], $argv), $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /** @return list<array{path: string, shop: string, body: string}> what the stand-in took */
    private function bodies(): array
    {
        return $this->state()->query('SELECT path, shop, body FROM roles_bodies ORDER BY id')->fetchAll();
    }

    private function calls(): int
    {
        return (int) $this->state()->query('SELECT COUNT(*) FROM calls')->fetchColumn();
    }

    private function fixture(string $name, string $epoch): array
    {
        return json_decode(str_replace('"EPOCH"', json_encode($epoch), (string) file_get_contents(__DIR__ . '/fixtures/' . $name)), true);
    }

    public function test_the_import_body_matches_its_fixture_and_nothing_is_written(): void
    {
        $this->shop('t33');
        $before = $this->access('t33');
        [$code, $out, $err] = $this->tool(['--import', 't33']);
        $this->assertSame(0, $code, $err);
        $this->assertSame('', $err);
        $bodies = $this->bodies();
        $this->assertCount(1, $bodies);
        $this->assertSame('/iam/roles/import', $bodies[0]['path']);
        $sent = json_decode($bodies[0]['body'], true);
        $this->assertEqualsWithDelta(time(), $sent['at'], 60);
        $sent['at'] = 0;
        $this->assertSame($this->fixture('iam_roles_import.json', $this->epoch('t33')), $sent);
        // counts only on the screen, and nothing of a person, a name or a hash
        $this->assertSame("iam-roles-send: t33: import: 4 people, 5 grants, 6 permissions sent; Radiance ID mapped 6, unmapped 0, matched 4 of 4 people\n", $out);
        $this->assertStringNotContainsString('maria', $out . $bodies[0]['body']);
        $this->assertStringNotContainsString('$2y$', $bodies[0]['body']);
        $this->assertStringNotContainsString('password', $bodies[0]['body']);
        $this->assertSame($before, $this->access('t33'), 'no grants row, nor any other row, changed');
    }

    public function test_the_compare_body_matches_its_fixture_and_nothing_is_written(): void
    {
        $this->shop('t33');
        $before = $this->access('t33');
        [$code, $out, $err] = $this->tool([]);
        $this->assertSame(0, $code, $err);
        $bodies = $this->bodies();
        $this->assertCount(1, $bodies);
        $this->assertSame('/iam/roles/compare', $bodies[0]['path']);
        $this->assertSame($this->fixture('iam_roles_compare.json', $this->epoch('t33')), json_decode($bodies[0]['body'], true));
        $this->assertSame("iam-roles-send: t33: 3 people, 3 compared in 1 call(s), 0 mismatch(es)\n", $out);
        $this->assertSame($before, $this->access('t33'));
        // the nightly run again sends the same
        $this->tool([]);
        $this->assertSame($bodies[0]['body'], $this->bodies()[1]['body']);
    }

    public function test_mismatches_are_counted_never_a_lockout(): void
    {
        $this->shop('t33');
        $this->state()->prepare("INSERT INTO settings (key, value) VALUES ('roles_mismatch', '[12]')")->execute();
        $before = $this->access('t33');
        [$code, $out] = $this->tool(['t33']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 mismatch(es)', $out);
        $this->assertSame($before, $this->access('t33'));
    }

    public function test_the_fingerprint_is_the_sorted_keys_with_their_branches(): void
    {
        $locations = ['sales' => null, 'sales_main' => 1];
        $this->assertSame(hash('sha256', "posv3.sales\nposv3.sales_main@1"), RadianceIdRoles::fingerprint(['sales_main', 'sales'], $locations));
        $this->assertSame(hash('sha256', "posv3.sales\nposv3.sales_main@1"), RadianceIdRoles::fingerprint(['sales', 'sales_main'], $locations));
        $this->assertNotSame(RadianceIdRoles::fingerprint(['sales'], $locations), RadianceIdRoles::fingerprint(['sales', 'sales_main'], $locations));
        $this->assertSame(hash('sha256', ''), RadianceIdRoles::fingerprint([], $locations));
    }

    public function test_the_import_is_refused_without_the_flag(): void
    {
        $this->shop('t33');
        $before = $this->access('t33');
        // the plain run (the cron's) and a slug alone never import
        $this->tool([]);
        $this->tool(['t33']);
        $this->assertSame([], array_values(array_filter($this->bodies(), static fn (array $b): bool => $b['path'] === '/iam/roles/import')));
        // the function itself refuses when it was not asked, and reads and sends nothing
        $calls = $this->calls();
        $r = rpos_iam_roles_import('t33', self::$root . '/tenants/t33/pos.sqlite', false);
        $this->assertFalse($r['sent']);
        $this->assertStringContainsString('--import t33', (string) $r['why']);
        $this->assertSame($calls, $this->calls());
        // the flag without a shop, or with two
        [$code, , $err] = $this->tool(['--import']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('usage', $err);
        [$code] = $this->tool(['--import', 't33', 'other']);
        $this->assertSame(2, $code);
        $this->assertSame([], array_values(array_filter($this->bodies(), static fn (array $b): bool => $b['path'] === '/iam/roles/import')));
        $this->assertSame($before, $this->access('t33'));
    }

    public function test_the_demo_staging_and_a_shop_with_the_switch_off_send_nothing(): void
    {
        $this->shop('demo');
        $this->shop('copy', "RADIANCE_ID=shadow\nRPOS_STAGING=1\n");
        $this->shop('showroom', "RADIANCE_ID=shadow\nENV=demo\n");
        $this->shop('off', "RADIANCE_ID=off\n");
        $this->shop('plain', '');
        $digests = array_map(fn (string $s): string => $this->access($s), ['demo', 'copy', 'showroom', 'off', 'plain']);
        foreach ([[], ['demo'], ['--import', 'demo'], ['--import', 'copy'], ['--import', 'showroom'], ['--import', 'off'], ['--import', 'plain']] as $argv) {
            [$code, $out] = $this->tool($argv);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('nothing to send', $out);
        }
        $this->assertSame(0, $this->calls(), 'not one call to Radiance ID');
        // a hook never queues for them either
        $this->assertSame([], array_map('intval', array_keys($this->shops_for_cron())));
        $this->assertSame($digests, array_map(fn (string $s): string => $this->access($s), ['demo', 'copy', 'showroom', 'off', 'plain']));
        // the marker file of a staging host stops even a shop whose own .env says nothing of it
        $this->shop('t33');
        file_put_contents(self::$root . '/STAGING', '');
        [, $out] = $this->tool([]);
        $this->assertStringContainsString('nothing to send', $out);
        $this->assertSame(0, $this->calls());
    }

    /** @return array<string, string> */
    private function shops_for_cron(): array
    {
        return rpos_iam_roles_shops(self::$root);
    }

    public function test_the_shop_file_is_opened_read_only(): void
    {
        $this->shop('t33');
        $ro = rpos_iam_open_ro(self::$root . '/tenants/t33/pos.sqlite');
        $before = $this->access('t33');
        try {
            $ro->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('employees', 15, 'home')");
            $this->fail('the read-only connection wrote a grants row');
        } catch (PDOException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($before, $this->access('t33'));
    }

    public function test_radiance_id_down_or_untrusted_stops_the_shop_and_changes_nothing(): void
    {
        $this->shop('t33');
        $before = $this->access('t33');
        RadianceId::use($this->config(1)); // no one answers there
        [$code, $out] = $this->tool([]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('stopped: unreachable', $out);
        RadianceId::use($this->config());
        $this->state()->prepare("INSERT INTO settings (key, value) VALUES ('answer', 'bad_signature')")->execute();
        [, $out] = $this->tool([]);
        $this->assertStringContainsString('stopped: untrusted', $out);
        $this->assertSame($before, $this->access('t33'));
    }

    /**
     * The Employees save in a process of its own, with the hook on
     * @return array{0: int, 1: string}
     */
    private function save(string $slug, int $person, string $grants, ?array $config = null): array
    {
        $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/iam_roles_runner.php', self::$root, $slug, (string) $person, $grants], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['IAM_TEST_CONFIG' => json_encode($config ?? $this->config()), 'PATH' => (string) getenv('PATH')]);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($p), $out];
    }

    public function test_an_employees_save_sends_that_persons_compare_after_the_answer(): void
    {
        $this->shop('t33');
        [$code, $out] = $this->save('t33', 15, 'sales,sales_main');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("saved 15\nqueued 15\nafter\n", $out);
        $this->assertSame(['sales', 'sales_main'], array_column($this->pdo('t33')->query('SELECT permission_id FROM grants WHERE person_id = 15 ORDER BY permission_id')->fetchAll(), 'permission_id'));
        $bodies = $this->bodies();
        $this->assertCount(1, $bodies);
        $this->assertSame('/iam/roles/compare', $bodies[0]['path']);
        // only the saved person, with the fingerprint of what the save left
        $this->assertSame(['v' => 1, 'shop' => 't33', 'epoch' => $this->epoch('t33'), 'people' => [['person' => 15, 'fp' => hash('sha256', "posv3.sales\nposv3.sales_main@1")]]], json_decode($bodies[0]['body'], true));
    }

    public function test_a_failing_or_slow_send_never_blocks_or_fails_a_save(): void
    {
        $this->shop('t33');
        // Radiance ID down
        [$code, $out] = $this->save('t33', 15, 'sales', $this->config(1));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("saved 15\nqueued 15\nafter\n", $out);
        // Radiance ID answering an error
        $this->state()->prepare("INSERT INTO settings (key, value) VALUES ('force', ?)")->execute([json_encode(['status' => 500, 'error' => 'boom'])]);
        [$code, $out] = $this->save('t33', 15, 'sales,items');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("saved 15\n", $out);
        // Radiance ID slow: the compare gives up after its 3 seconds, the save was done long before
        $this->state()->exec("DELETE FROM settings; INSERT INTO settings (key, value) VALUES ('delay', '5')");
        $start = microtime(true);
        [$code, $out] = $this->save('t33', 15, 'items', $this->config() + ['timeouts' => ['roles_compare' => 1]]);
        $this->assertSame(0, $code, $out);
        $this->assertLessThan(5, microtime(true) - $start);
        // every save landed, in the shop, whatever Radiance ID did
        $this->assertSame(['items'], array_column($this->pdo('t33')->query('SELECT permission_id FROM grants WHERE person_id = 15')->fetchAll(), 'permission_id'));
        // and the nightly run puts it right
        $this->state()->exec('DELETE FROM settings');
        $this->tool([]);
        $all = $this->bodies();
        $last = end($all);
        $this->assertSame(hash('sha256', 'posv3.items'), array_column(json_decode($last['body'], true)['people'], 'fp', 'person')[15]);
    }

    public function test_the_hook_queues_nothing_for_the_demo_staging_or_a_switch_off(): void
    {
        $this->shop('demo');
        [$code, $out] = $this->save('demo', 15, 'sales');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("saved 15\nqueued \nafter\n", $out);
        $this->shop('copy', "RADIANCE_ID=shadow\nRPOS_STAGING=1\n");
        file_put_contents(self::$root . '/STAGING', '');
        [$code, $out] = $this->save('copy', 15, 'sales');
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, $this->calls());
    }
}

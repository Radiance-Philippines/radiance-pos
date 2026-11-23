<?php
use Radiance\Flow\Handlers;
use Radiance\Flow\IamRetire;
use Radiance\RadianceIdCache;

/*
 * posv3.iam.retire (core/Flow/IamRetire; owner, 2026-11-23 "ilipat ang iam retire sa flow"): the retirement, the step back and the
 * new key as a Flow job, over the same stand-in Radiance ID as tests/RadianceIdRetireTest.php. The job runs in a PROCESS of its own
 * (tests/fixtures/iam_tool_runner.php job) with a Context that records every NDJSON line. Checked: the typed params and the shop's
 * lock in the allow-list, the demo / unknown shop / wrong confirm refused before anything is touched, the integrity-checked backup
 * and the .env copy made BEFORE any change, retire / run again / back / new-key, and no hash, key or password in any line or output.
 */
require_once __DIR__ . '/IamP3Case.php';
require_once dirname(__DIR__) . '/tools/new-shop.php';

final class FlowIamRetireTest extends IamP3Case
{
    private static string $built = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$server === null) {
            return;
        }
        self::$built = self::$root . '/built-job.sqlite';
        rpos_new_shop_build(self::$built, ['company' => 'Retire Job Test', 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'admin',
            'admin_password_hash' => password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->state()->exec('DELETE FROM shops');
        foreach (array_merge(glob(self::$root . '/tenants/*', GLOB_ONLYDIR) ?: [], [self::$root . '/run/iam', self::$root . '/run/pre-retire']) as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function file(): string
    {
        return self::$root . '/tenants/lmt/pos.sqlite';
    }

    private function pdo(string $file = ''): PDO
    {
        $pdo = new PDO('sqlite:' . ($file !== '' ? $file : $this->file()), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 10000');

        return $pdo;
    }

    /** A shop at Decides with its people and a first copy in Radiance ID; its .env says $env (the job sets it) */
    private function shop(string $env = "RADIANCE_ID=decide\n"): PDO
    {
        mkdir(self::$root . '/tenants/lmt', 0700, true);
        copy(self::$built, $this->file());
        file_put_contents(self::$root . '/tenants/lmt/.env', "BASE_URL=https://posv3.example.test/lmt/\n" . $env . "OTHER=keep-me\n");
        $db = $this->pdo();
        $people = [[3, 'carla', password_hash('carla-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2], [5, 'oldtimer', md5('legacy-pw'), 1], [6, 'dora', password_hash(md5('dora-pw'), PASSWORD_BCRYPT, ['cost' => 4]), 3]];
        foreach ($people as [$id, $user, $hash, $version]) {
            $db->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, 'Test', '', ?, '', '', '', '', '', '', '')")->execute([$id, ucfirst($user), $user . '@example.test']);
            $db->prepare("INSERT INTO employees (person_id, username, password, hash_version, deleted, language, language_code) VALUES (?, ?, ?, ?, 0, '', '')")->execute([$id, $user, $hash, $version]);
        }
        $epoch = (string) $db->query('SELECT epoch FROM rpos_iam_epoch')->fetchColumn();
        $this->state()->prepare('INSERT INTO shops (slug, epoch, last, imported, cache_seq, retired_in_effect) VALUES (?, ?, 0, 1, 0, 0)')->execute([self::SLUG, $epoch]);

        return $db;
    }

    /**
     * Runs the job: its params, and what it did
     * @return array{events: list<array<string, mixed>>, result: array<string, mixed>, outputs: array<string, string>, raw: string, code: int, err: string}
     */
    private function job(array $params): array
    {
        $config = json_encode(['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
        $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/iam_tool_runner.php', 'job', self::$root, (string) ($params['shop'] ?? '')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['IAM_TEST_CONFIG' => $config, 'IAM_JOB_PARAMS' => json_encode($params), 'PATH' => (string) getenv('PATH')]);
        $raw = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($p);
        $data = json_decode($raw, true);
        $this->assertIsArray($data, 'the runner answered: ' . $raw . $err);

        return $data + ['raw' => $raw, 'code' => $code, 'err' => $err];
    }

    private function logs(array $job): array
    {
        return array_values(array_map(static fn (array $e): string => (string) $e['data'], array_filter($job['events'], static fn (array $e): bool => $e['type'] === 'log')));
    }

    private function assertNoSecrets(array $job): void
    {
        $text = $job['raw'] . $job['err'];
        foreach (['$2y$', 'carla-pw', 'legacy-pw', 'dora-pw', 'admin-password', md5('legacy-pw'), md5('dora-pw')] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
        $key = RadianceIdCache::read_key(self::$root, 'lmt');
        if ($key !== null) {
            $this->assertStringNotContainsString(bin2hex($key), $text);
            $this->assertStringNotContainsString(base64_encode($key), $text);
        }
    }

    private function params(string $mode, array $more = []): array
    {
        return $more + ['shop' => 'lmt', 'mode' => $mode, 'confirm' => 'lmt'];
    }

    private function backups(): array
    {
        return glob(self::$root . '/run/pre-retire/lmt-*') ?: [];
    }

    // ---- the allow-list ---------------------------------------------------------------------------------------------------

    public function test_the_job_is_in_the_allow_list_with_typed_params_and_one_run_per_shop(): void
    {
        $entry = Handlers::all('/home/x/radiance-pos')['posv3.iam.retire'];
        $this->assertTrue($entry['per_shop'], 'its lock is flow-posv3.iam.retire-<shop>.lock: one run per shop');
        $this->assertSame(['shop', 'mode', 'confirm'], array_keys($entry['params']));
        foreach ($entry['params'] as $name => $spec) {
            $this->assertTrue($spec['required'], $name);
        }
        $this->assertSame(Handlers::SHOP, $entry['params']['shop']['pattern']);
        $this->assertSame(Handlers::SHOP, $entry['params']['confirm']['pattern']);
        foreach (['retire', 'back', 'new-key'] as $mode) {
            $this->assertSame(1, preg_match('/' . $entry['params']['mode']['pattern'] . '/D', $mode), $mode);
        }
        foreach (['', 'Retire', 'retire ', 'delete', 'new_key', "back\n"] as $bad) {
            $this->assertSame(0, preg_match('/' . $entry['params']['mode']['pattern'] . '/D', $bad), $bad);
        }
        $this->assertNotSame('', $entry['role']);
        $this->assertSame(IamRetire::params(), $entry['params']);
    }

    // ---- the refusals touch nothing ---------------------------------------------------------------------------------------

    public function test_the_demo_an_unknown_shop_and_a_wrong_confirm_are_refused_before_anything_is_touched(): void
    {
        $this->shop();
        $env = (string) file_get_contents(self::$root . '/tenants/lmt/.env');
        $before = (string) file_get_contents($this->file());
        mkdir(self::$root . '/tenants/demo', 0700, true);
        copy(self::$built, self::$root . '/tenants/demo/pos.sqlite');
        foreach ([
            ['shop' => 'demo', 'mode' => 'retire', 'confirm' => 'demo', 'never the demo'],
            ['shop' => 'nosuch', 'mode' => 'retire', 'confirm' => 'nosuch', 'no such shop'],
            ['shop' => 'lmt', 'mode' => 'retire', 'confirm' => 'lmtx', 'confirm must'],
            ['shop' => 'lmt', 'mode' => 'retire', 'confirm' => '', 'confirm must'],
            ['shop' => 'lmt', 'mode' => 'wipe', 'confirm' => 'lmt', 'not valid'],
            ['shop' => '../lmt', 'mode' => 'back', 'confirm' => '../lmt', 'not valid'],
            ['shop' => 'lmt', 'mode' => 'new-key', 'confirm' => 'lmt', 'does not say RADIANCE_ID=retired'],
        ] as $case) {
            $why = array_pop($case);
            $job = $this->job($case);
            $this->assertFalse($job['result']['ok'], $why);
            $this->assertStringContainsString($why, $job['result']['error']);
            $this->assertTrue($job['result']['no_retry']);
            $this->assertSame([], $this->backups(), 'no backup for a refused call');
        }
        $this->assertSame($env, (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        $this->assertSame($before, (string) file_get_contents($this->file()));
        $this->assertSame([], $this->calls('/iam/shadow/import'), 'Radiance ID was not talked to');
        $this->assertFalse(is_dir(self::$root . '/run/pre-retire'));
    }

    // ---- retire -----------------------------------------------------------------------------------------------------------

    public function test_retire_backs_up_first_sets_the_env_runs_the_tool_and_returns_counts_only(): void
    {
        $this->shop();
        $job = $this->job($this->params('retire'));
        $this->assertTrue($job['result']['ok'], json_encode($job['result']) . implode("\n", $this->logs($job)));
        $this->assertNoSecrets($job);
        // the backup: one sqlite and one .env copy, 0600 in a 0700 folder, the sqlite whole and with the OLD hashes (before)
        $files = $this->backups();
        $this->assertCount(2, $files);
        $sqlite = array_values(preg_grep('/\.sqlite$/', $files))[0];
        $envCopy = array_values(preg_grep('/\.env$/', $files))[0];
        $this->assertSame('0700', substr(sprintf('%o', fileperms(self::$root . '/run/pre-retire')), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($sqlite)), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($envCopy)), -4));
        $this->assertStringContainsString('RADIANCE_ID=decide', (string) file_get_contents($envCopy), 'the .env copy is of the .env as it was');
        $copy = $this->pdo($sqlite);
        $this->assertSame(['ok'], $copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([], $copy->query("SELECT 1 FROM employees WHERE password = '" . RadianceIdCache::MARKER . "'")->fetchAll(), 'the backup is from before the markers');
        $this->assertSame(1, (int) $copy->query("SELECT COUNT(*) FROM employees WHERE password = '" . md5('legacy-pw') . "'")->fetchColumn());
        // the .env: only its RADIANCE_ID line changed
        $this->assertSame("BASE_URL=https://posv3.example.test/lmt/\nRADIANCE_ID=retired\nOTHER=keep-me\n", (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        // the backup came before the .env change and the tool's steps (the log's order)
        $logs = $this->logs($job);
        $order = static fn (string $needle): int => (int) array_key_first(array_filter($logs, static fn (string $l): bool => str_contains($l, $needle)));
        $this->assertLessThan($order('.env: RADIANCE_ID=retired'), $order('backup made and checked'));
        $this->assertLessThan($order('re-copied for retirement'), $order('.env: RADIANCE_ID=retired'));
        // the tool's count-only lines are the log
        foreach (['re-copied for retirement: 4 people, 4 hashes', 'every entry checked: 4 people', 'the markers are in for 4 people', 'marked the shop retired in effect'] as $line) {
            $this->assertNotEmpty(array_filter($logs, static fn (string $l): bool => str_contains($l, $line)), $line);
        }
        // the result: counts and the key's id, nothing else
        $r = json_decode($job['outputs']['result'], true);
        $this->assertSame(['shop' => 'lmt', 'mode' => 'retire', 'ok' => true, 'people' => 4, 'hashes' => 4,
            'cache_key_id' => RadianceIdCache::key_id((string) RadianceIdCache::read_key(self::$root, 'lmt')), 'retired' => true, 'in_effect' => true], $r);
        $this->assertSame('4', $job['outputs']['people']);
        $this->assertSame('true', $job['outputs']['in_effect']);
        $db = $this->pdo();
        $this->assertCount(4, $db->query("SELECT 1 FROM employees WHERE password = '" . RadianceIdCache::MARKER . "'")->fetchAll());
        $this->assertNotFalse($db->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn());
    }

    public function test_run_again_is_idempotent_a_new_backup_and_no_second_env_change_or_recopy(): void
    {
        $this->shop();
        $this->assertTrue($this->job($this->params('retire'))['result']['ok']);
        $db = $this->pdo();
        $at = $db->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn();
        $rows = $db->query('SELECT person_id, seq, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll();
        $env = (string) file_get_contents(self::$root . '/tenants/lmt/.env');
        $job = $this->job($this->params('retire'));
        $this->assertTrue($job['result']['ok'], json_encode($job['result']));
        $this->assertNoSecrets($job);
        $this->assertSame($env, (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        $this->assertSame('false', $job['outputs']['env_changed']);
        $this->assertCount(3, $this->backups(), 'a backup each time, an .env copy only when it changes');
        $this->assertSame($at, $this->pdo()->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame($rows, $this->pdo()->query('SELECT person_id, seq, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll());
        $this->assertCount(1, $this->state()->query('SELECT 1 FROM imports')->fetchAll(), 'no second re-copy');
        $this->assertSame(1, (int) $this->pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'iam.retired'")->fetchColumn());
        $this->assertNotEmpty(array_filter($this->logs($job), static fn (string $l): bool => str_contains($l, 'already retired')));
    }

    public function test_a_tool_refusal_is_a_readable_error_that_leaves_the_shop_as_the_tool_does(): void
    {
        $this->shop();
        $this->setting('corrupt', '3'); // Radiance ID's copy of carla's hash is not the shop's
        $job = $this->job($this->params('retire'));
        $this->assertFalse($job['result']['ok']);
        $this->assertStringContainsString('hash differs for person ids 3', $job['result']['error'] . implode("\n", $this->logs($job)));
        $this->assertNoSecrets($job);
        $this->assertCount(2, $this->backups(), 'the backup and the .env copy were made first');
        $db = $this->pdo();
        $this->assertSame([], $db->query("SELECT 1 FROM employees WHERE password = '" . RadianceIdCache::MARKER . "'")->fetchAll(), 'no marker');
        $this->assertFalse((bool) $db->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame('false', json_decode($job['outputs']['result'], true)['retired'] ? 'true' : 'false');
        // fixed at Radiance ID's side: run again, and it goes through
        $this->setting('corrupt', null);
        $this->assertTrue($this->job($this->params('retire'))['result']['ok']);
    }

    // ---- back and the new key ---------------------------------------------------------------------------------------------

    public function test_back_sets_the_env_to_decide_and_puts_every_hash_back(): void
    {
        $this->shop();
        $this->assertTrue($this->job($this->params('retire'))['result']['ok']);
        $job = $this->job($this->params('back'));
        $this->assertTrue($job['result']['ok'], json_encode($job['result']) . implode("\n", $this->logs($job)));
        $this->assertNoSecrets($job);
        $this->assertStringContainsString("RADIANCE_ID=decide\n", (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        $this->assertStringContainsString("OTHER=keep-me\n", (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        $db = $this->pdo();
        $this->assertSame([], $db->query("SELECT 1 FROM employees WHERE password = '" . RadianceIdCache::MARKER . "'")->fetchAll(), 'every person has their own hash again');
        $this->assertFalse((bool) $db->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn());
        $r = json_decode($job['outputs']['result'], true);
        $this->assertSame('back', $r['mode']);
        $this->assertSame(4, $r['people']);
        $this->assertFalse($r['retired']);
        $this->assertTrue($r['in_effect']);
        // run again: nothing to step back
        $again = $this->job($this->params('back'));
        $this->assertTrue($again['result']['ok']);
        $this->assertNotEmpty(array_filter($this->logs($again), static fn (string $l): bool => str_contains($l, 'not retired: nothing to step back')));
    }

    public function test_new_key_rotates_the_cache_key_of_a_retired_shop_and_leaves_the_env(): void
    {
        $this->shop();
        $this->assertTrue($this->job($this->params('retire'))['result']['ok']);
        $old = RadianceIdCache::key_id((string) RadianceIdCache::read_key(self::$root, 'lmt'));
        $env = (string) file_get_contents(self::$root . '/tenants/lmt/.env');
        $job = $this->job($this->params('new-key'));
        $this->assertTrue($job['result']['ok'], json_encode($job['result']) . implode("\n", $this->logs($job)));
        $this->assertNoSecrets($job);
        $new = RadianceIdCache::key_id((string) RadianceIdCache::read_key(self::$root, 'lmt'));
        $this->assertNotSame($old, $new);
        $this->assertSame($new, json_decode($job['outputs']['result'], true)['cache_key_id']);
        $this->assertSame($env, (string) file_get_contents(self::$root . '/tenants/lmt/.env'));
        $this->assertCount(4, $this->pdo()->query("SELECT 1 FROM employees WHERE password = '" . RadianceIdCache::MARKER . "'")->fetchAll(), 'still retired');
    }

    // ---- the pieces -------------------------------------------------------------------------------------------------------

    public function test_the_env_line_is_set_in_place_or_added_and_nothing_else_changes(): void
    {
        $this->assertSame("A=1\nRADIANCE_ID=retired\nB=2\n", IamRetire::withRadianceId("A=1\nRADIANCE_ID=decide\nB=2\n", 'retired'));
        $this->assertSame("A=1\r\nRADIANCE_ID=decide\r\n", IamRetire::withRadianceId("A=1\r\nexport RADIANCE_ID = retired\r\n", 'decide'));
        $this->assertSame("A=1\nRADIANCE_ID=retired\n", IamRetire::withRadianceId("A=1", 'retired'));
        $this->assertSame("# RADIANCE_ID=off\nRADIANCE_ID=retired\n", IamRetire::withRadianceId("# RADIANCE_ID=off\n", 'retired'));
    }

    public function test_the_log_blanks_anything_that_looks_like_a_hash_or_a_key(): void
    {
        $this->assertSame('x [hash] y', \Radiance\Flow\IamRetireLog::clean('x $2y$04$abcdefghijklmnopqrstuv y'));
        $this->assertSame('key [redacted]', \Radiance\Flow\IamRetireLog::clean('key ' . bin2hex(random_bytes(16))));
        $this->assertSame('every entry checked: 4 people', \Radiance\Flow\IamRetireLog::clean('every entry checked: 4 people'));
    }
}

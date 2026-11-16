<?php
use Radiance\RadianceIdCache;

/*
 * Retirement and the step back, IAM P3a (T18 and the offline part of T19; radiance-pos #366; tools/iam-retire.php, tools/iam-send.php's
 * pull and step back, tools/iam-keys.php --seal; radianceph docs/IAM.md §API (P3) 8; PR #138). The tools run as the host runs them
 * (a process of their own, tests/fixtures/iam_tool_runner.php, the shop file's own table names) against the stateful stand-in Radiance ID:
 *   - retire: the outbox drained, the re-copy "for": "retire", the key (0600 in a 0700 folder), the full pull, every entry checked, the
 *     markers in one transaction, Radiance ID told; run again it changes nothing more; counts only in its output, and no hash anywhere;
 *   - a hash that differs stops the tool before any marker; a change between steps 5 and 6 stops step 6, and the next run finishes;
 *   - the refusals of step 0 (the .env, the owner's signed step, a missing seal key, the demo);
 *   - the step back (by hand, and by the cron when the .env says less than retired, with Radiance ID down): every person signs in on
 *     the shop's own record at once; stopped when Radiance ID can't be reached AND the cache is damaged;
 *   - a new cache key (--new-key); a shop file restored from a backup is retired again from Radiance ID with nothing sent to it.
 */
require_once __DIR__ . '/IamP3Case.php';
require_once dirname(__DIR__) . '/tools/new-shop.php';

final class RadianceIdRetireTest extends IamP3Case
{
    private static string $built = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$server === null) {
            return;
        }
        self::$built = self::$root . '/built.sqlite';
        rpos_new_shop_build(self::$built, ['company' => 'Retire Test', 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'admin',
            'admin_password_hash' => password_hash('admin-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->state()->exec('DELETE FROM shops');
        foreach (array_merge(glob(self::$root . '/tenants/*', GLOB_ONLYDIR) ?: [], [self::$root . '/run/iam']) as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function pdo(string $file = ''): PDO
    {
        $pdo = new PDO('sqlite:' . ($file !== '' ? $file : $this->file()), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 10000');

        return $pdo;
    }

    private function file(): string
    {
        return self::$root . '/tenants/lmt/pos.sqlite';
    }

    /** A shop at Decides with its people (admin, carla, oldtimer md5, dora wrapped md5), its .env and a first copy in Radiance ID */
    private function shop(string $env = "RADIANCE_ID=retired\n"): PDO
    {
        mkdir(self::$root . '/tenants/lmt', 0700, true);
        copy(self::$built, $this->file());
        file_put_contents(self::$root . '/tenants/lmt/.env', "BASE_URL=https://posv3.example.test/lmt/\n" . $env);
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

    /** @return array{0: int, 1: string, 2: string} */
    private function tool(string $what, array $env = []): array
    {
        $config = json_encode(['url' => 'http://127.0.0.1:' . self::$port, 'intake' => base64_encode(sodium_crypto_box_publickey(self::$intake)),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::$answer))], 'home' => self::$root]);
        $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/iam_tool_runner.php', $what, self::$root, self::SLUG], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            $env + ['IAM_TEST_CONFIG' => $config, 'PATH' => (string) getenv('PATH')]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($p), $out, $err];
    }

    private function noPlainIn(string $text): void
    {
        foreach (['$2y$', 'carla-pw', 'legacy-pw', 'dora-pw', 'admin-password', md5('legacy-pw')] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
    }

    private function marked(PDO $db): array
    {
        return array_map('strval', $db->query("SELECT username || ':' || hash_version FROM employees WHERE password = '" . RadianceIdCache::MARKER . "' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    private function retiredAt(PDO $db): mixed
    {
        return $db->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn();
    }

    // ---- retiring ---------------------------------------------------------------------------------------------------------

    public function test_retiring_drains_recopies_pulls_checks_marks_and_tells_radiance_id_and_run_again_changes_nothing(): void
    {
        $db = $this->shop();
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $before = file_get_contents($this->file());
        $this->assertStringContainsString(md5('legacy-pw'), $before, 'the md5 is in the file before (the test would be empty otherwise)');
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(0, $code, $out . $err);
        $this->noPlainIn($out . $err);
        foreach (['re-copied for retirement: 4 people', 'every entry checked: 4 people', 'the markers are in for 4 people', 'marked the shop retired in effect'] as $line) {
            $this->assertStringContainsString($line, $out);
        }
        $db = $this->pdo();
        $this->assertSame(['admin:0', 'carla:0', 'oldtimer:0', 'dora:0'], $this->marked($db));
        $this->assertSame('!sso-only', $db->query("SELECT password FROM employees WHERE username = 'super'")->fetchColumn(), 'Radiance support is untouched');
        $this->assertNotNull($this->retiredAt($db));
        $this->assertSame(4, (int) $db->query('SELECT COUNT(*) FROM rpos_iam_cache')->fetchColumn());
        $this->assertSame(1, (int) $this->state()->query('SELECT retired_in_effect FROM shops')->fetchColumn());
        $this->assertSame([['for_what' => 'retire', 'people' => 4, 'hashes' => 4]], $this->state()->query('SELECT for_what, people, hashes FROM imports')->fetchAll());
        $this->assertGreaterThanOrEqual(3, count($this->calls('/iam/cache/pull')), 'the probe, the full pull and the told pull');
        // the key: 0600 in a 0700 folder, outside the shop folder; its id is the state's
        $key = RadianceIdCache::key_path(self::$root, 'lmt');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($key)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($key))), -4));
        $this->assertStringNotContainsString(self::$root . '/tenants', $key);
        $this->assertSame(RadianceIdCache::key_id((string) RadianceIdCache::read_key(self::$root, 'lmt')), $db->query('SELECT key_id FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'iam.retired'")->fetchColumn());
        // a copied shop file shows no hash: not the old ones, not Radiance ID's, not the cache's
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $db = null;
        $bytes = (string) file_get_contents($this->file()) . (string) @file_get_contents($this->file() . '-wal');
        $this->noPlainIn($bytes);
        $this->noPlainIn((string) file_get_contents(self::$log));
        // run again: it only checks and pulls
        $rows = $this->pdo()->query('SELECT person_id, seq, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll();
        $at = $this->retiredAt($this->pdo());
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('already retired', $out);
        $this->assertSame($rows, $this->pdo()->query('SELECT person_id, seq, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll(), 'the cache is as it was');
        $this->assertSame($at, $this->retiredAt($this->pdo()));
        $this->assertSame(1, (int) $this->pdo()->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'iam.retired'")->fetchColumn());
        $this->assertCount(1, $this->state()->query('SELECT 1 FROM imports')->fetchAll(), 'no second re-copy');
    }

    public function test_the_refusals_of_step_zero_change_nothing(): void
    {
        $this->shop("RADIANCE_ID=decide\n");
        [$code, , $err] = $this->tool('retire');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not say RADIANCE_ID=retired', $err);
        file_put_contents(self::$root . '/tenants/lmt/.env', "RADIANCE_ID=retired\n");
        // Radiance ID's signed step is not retired
        $this->setting('step', 'decide');
        [$code, , $err] = $this->tool('retire');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not retired', $err);
        $this->setting('step', null);
        // no seal key file
        rename(self::$root . '/run/keys/iam-seal', self::$root . '/run/keys/iam-seal.away');
        [$code, , $err] = $this->tool('retire');
        rename(self::$root . '/run/keys/iam-seal.away', self::$root . '/run/keys/iam-seal');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('seal key', $err);
        $this->assertSame([], $this->marked($this->pdo()));
        $this->assertNull($this->retiredAt($this->pdo()) ?: null);
        $this->assertSame(0, count($this->calls('/iam/shadow/import')));
        // the demo
        $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/iam_tool_runner.php', 'retire', self::$root, 'demo'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH')]);
        stream_get_contents($pipes[1]);
        $this->assertStringContainsString('never the demo', (string) stream_get_contents($pipes[2]));
        $this->assertSame(1, proc_close($p));
    }

    public function test_a_hash_that_differs_stops_the_tool_before_any_marker_naming_the_person(): void
    {
        $this->shop();
        $this->setting('corrupt', '3'); // Radiance ID's copy of carla's hash is not the shop's
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('hash differs for person ids 3', $err);
        $this->assertStringContainsString('no marker was written', $err);
        $db = $this->pdo();
        $this->assertSame([], $this->marked($db));
        $this->assertNull($this->retiredAt($db) ?: null);
        $this->noPlainIn($out . $err);
        // fixed at Radiance ID's side: the next run goes through
        $this->setting('corrupt', null);
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(0, $code, $out . $err);
        $this->assertCount(4, $this->marked($this->pdo()));
    }

    public function test_a_change_between_steps_five_and_six_stops_step_six_and_the_next_run_finishes(): void
    {
        $db = $this->shop();
        $this->setting('pull_outbox', $this->file()); // the shop writes an account change while the tool is between its steps
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('a change came in; run again', $err);
        $db = $this->pdo();
        $this->assertSame([], $this->marked($db), 'no marker');
        $this->assertNull($this->retiredAt($db) ?: null);
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM rpos_iam_outbox')->fetchColumn());
        $this->assertCount(4, $this->marked($this->pdo()));
    }

    // ---- the step back --------------------------------------------------------------------------------------------------------

    public function test_the_step_back_puts_every_hash_back_from_the_cache_and_everyone_signs_in_on_the_shops_record_at_once(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        // a password reset centrally while retired: the pull brings the newest hash into the cache; the step back uses it
        $this->state()->prepare('UPDATE people SET hash = ?, seq = (SELECT cache_seq + 1 FROM shops) WHERE person = 3')->execute([password_hash('carla-central', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->state()->exec('UPDATE shops SET cache_seq = cache_seq + 1');
        [$code, $out, $err] = $this->tool('back');
        $this->assertSame(0, $code, $out . $err);
        $this->noPlainIn($out . $err);
        $db = $this->pdo();
        $this->assertSame([], $this->marked($db));
        $this->assertNull($this->retiredAt($db) ?: null);
        $this->assertNotNull($db->query('SELECT back_at FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_iam_cache')->fetchColumn(), 'the cache rows emptied');
        $this->assertFileExists(RadianceIdCache::key_path(self::$root, 'lmt'), 'the key stays');
        $row = fn (string $u) => $db->query("SELECT password, hash_version FROM employees WHERE username = '$u'")->fetch();
        $carla = $row('carla');
        $this->assertSame(2, (int) $carla['hash_version']);
        $this->assertTrue(password_verify('carla-central', $carla['password']), 'the latest hash');
        $this->assertTrue(password_verify('admin-password', $row('admin')['password']));
        $oldtimer = $row('oldtimer');
        $this->assertSame(3, (int) $oldtimer['hash_version'], 'an md5 comes back wrapped (version 3), the same password');
        $this->assertTrue(\Radiance\Auth::matches($oldtimer, 'legacy-pw'));
        $this->assertTrue(\Radiance\Auth::matches($row('dora'), 'dora-pw'));
        $this->assertSame('!sso-only', $row('super')['password']);
        // Radiance ID was told (and the answer acknowledged): it is no longer retired in effect
        $this->assertSame(0, (int) $this->state()->query('SELECT retired_in_effect FROM shops')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT back_pending FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame('back', $this->state()->query('SELECT shop_step FROM pulls ORDER BY id DESC')->fetchColumn());
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM rpos_activity WHERE action = 'iam.unretired'")->fetchColumn());
        // run again: nothing more
        [$code, $out] = $this->tool('back');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('not retired', $out);
        $this->assertSame($carla['password'], $row('carla')['password']);
        // and the shop can be retired again, with the key it kept
        $this->assertSame(0, $this->tool('retire')[0]);
        $this->assertCount(4, $this->marked($this->pdo()));
    }

    public function test_the_cron_steps_back_when_the_env_says_less_than_retired_with_radiance_id_down_and_tells_it_later(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $changes = count($this->calls('/iam/shadow/changes')); // the retirement's own drain
        [$code, $out] = $this->tool('send');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('retired; pulled', $out, 'a retired shop pulls and sends no outbox');
        $this->assertCount($changes, $this->calls('/iam/shadow/changes'), 'no outbox, no heartbeat');
        // the owner sets the .env back, and Radiance ID is down: the cache feeds the hashes back, the shop decides on its own record
        file_put_contents(self::$root . '/tenants/lmt/.env', "RADIANCE_ID=decide\n");
        $this->setting('down', '1');
        [$code, $out, $err] = $this->tool('send');
        $this->assertStringContainsString('the step back ran', $out . $err);
        $db = $this->pdo();
        $this->assertSame([], $this->marked($db));
        $this->assertTrue(password_verify('carla-pw', (string) $db->query("SELECT password FROM employees WHERE username = 'carla'")->fetchColumn()));
        $this->assertSame(1, (int) $db->query('SELECT back_pending FROM rpos_iam_cache_state')->fetchColumn(), 'not told yet');
        $this->assertSame(1, (int) $this->state()->query('SELECT retired_in_effect FROM shops')->fetchColumn());
        // Radiance ID is back: the `back` pull is sent until acknowledged
        $this->setting('down', null);
        [$code, $out, $err] = $this->tool('send');
        $this->assertStringContainsString('acknowledged', $out . $err);
        $this->assertSame(0, (int) $this->pdo()->query('SELECT back_pending FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame(0, (int) $this->state()->query('SELECT retired_in_effect FROM shops')->fetchColumn());
        // a signed answer that says less than retired steps the shop back too
        file_put_contents(self::$root . '/tenants/lmt/.env', "RADIANCE_ID=retired\n");
        $this->assertSame(0, $this->tool('retire')[0]);
        $this->setting('step', 'decide');
        $this->tool('send');
        $this->assertSame([], $this->marked($this->pdo()), 'the owner\'s step went back: the cron stepped the shop back');
    }

    public function test_the_step_back_stops_when_radiance_id_is_unreachable_and_the_cache_is_damaged(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $this->setting('down', '1');
        $this->pdo()->exec("UPDATE rpos_iam_cache SET paused = 1 WHERE username = 'carla'"); // a plain column edited: the box no longer opens
        [$code, , $err] = $this->tool('back');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('stays Retired', $err);
        $db = $this->pdo();
        $this->assertNotNull($this->retiredAt($db) ?: null);
        $this->assertCount(4, $this->marked($db));
        // Radiance ID answers again: the pull repairs the damaged row, and the step back goes through
        $this->setting('down', null);
        [$code, $out, $err] = $this->tool('back');
        $this->assertSame(0, $code, $out . $err);
        $this->assertTrue(password_verify('carla-pw', (string) $this->pdo()->query("SELECT password FROM employees WHERE username = 'carla'")->fetchColumn()));
    }

    // ---- a new key, a restored file ----------------------------------------------------------------------------------------

    public function test_a_new_cache_key_pulls_everything_again_and_the_old_key_is_kept_aside(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $old = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        [$code, $out, $err] = $this->tool('retire-new-key');
        $this->assertSame(0, $code, $out . $err);
        $new = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $this->assertNotSame($old, $new);
        $this->assertCount(1, glob(RadianceIdCache::key_dir(self::$root) . '/lmt.key.old-*'));
        $this->assertSame(RadianceIdCache::key_id($new), $this->pdo()->query('SELECT key_id FROM rpos_iam_cache_state')->fetchColumn());
        // every row opens under the new key
        foreach ($this->pdo()->query('SELECT * FROM rpos_iam_cache')->fetchAll() as $row) {
            $this->assertNotNull(RadianceIdCache::open_box($new, 'lmt', $row, (string) $row['box']), $row['username']);
            $this->assertNull(RadianceIdCache::open_box($old, 'lmt', $row, (string) $row['box']));
        }
        $this->assertCount(4, $this->marked($this->pdo()));
    }

    public function test_a_new_cache_key_is_rotated_locally_in_one_transaction_while_radiance_id_is_down(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $old = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $rows = $this->pdo()->query('SELECT person_id, seq, fp FROM rpos_iam_cache ORDER BY person_id')->fetchAll();
        $this->setting('down', '1');
        $calls = count($this->calls());
        [$code, $out, $err] = $this->tool('retire-new-key');
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame($calls + 1 >= count($this->calls()), true, 'at most the best-effort pull');
        $new = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $this->assertNotSame($old, $new);
        $this->assertCount(1, glob(RadianceIdCache::key_dir(self::$root) . '/lmt.key.old-*'), 'the old key is kept');
        $db = $this->pdo();
        $this->assertSame(RadianceIdCache::key_id($new), $db->query('SELECT key_id FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertSame($rows, $db->query('SELECT person_id, seq, fp FROM rpos_iam_cache ORDER BY person_id')->fetchAll(), 'the same entries, resealed');
        foreach ($db->query('SELECT * FROM rpos_iam_cache')->fetchAll() as $row) {
            $secrets = RadianceIdCache::open_box($new, 'lmt', $row, (string) $row['box']);
            $this->assertNotNull($secrets, $row['username']);
            $this->assertNull(RadianceIdCache::open_box($old, 'lmt', $row, (string) $row['box']));
            $this->assertNotNull($secrets['hash']);
        }
    }

    public function test_a_new_key_takes_the_senders_lock_and_leaves_when_another_run_holds_it(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $old = (string) file_get_contents(RadianceIdCache::key_path(self::$root, 'lmt'));
        $rows = $this->pdo()->query('SELECT person_id, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll();
        $lock = fopen(self::$root . '/run/iam-send.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        [$code, $out, $err] = $this->tool('retire-new-key');
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('another run is sending', $out . $err);
        $this->assertSame($old, (string) file_get_contents(RadianceIdCache::key_path(self::$root, 'lmt')));
        $this->assertSame($rows, $this->pdo()->query('SELECT person_id, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll());
        $this->assertSame(0, $this->tool('retire-new-key')[0], 'and goes through when nobody holds it');
    }

    public function test_a_failed_rotation_never_leaves_the_shop_without_a_key_and_says_what_is_true(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $path = RadianceIdCache::key_path(self::$root, 'lmt');
        $old = (string) file_get_contents($path);
        $rows = $this->pdo()->query('SELECT person_id, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll();
        $idBefore = $this->pdo()->query('SELECT key_id FROM rpos_iam_cache_state')->fetchColumn();
        // the new key can't be written (its file name is taken by a folder): nothing changed
        mkdir($path . '.new');
        [$code, , $err] = $this->tool('retire-new-key');
        rmdir($path . '.new');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('new key could not be written', $err);
        // a row can't be sealed again (a trigger): the transaction rolls back, the key file is the old one, nothing is left aside
        $this->pdo()->exec("CREATE TRIGGER no_reseal BEFORE UPDATE ON rpos_iam_cache BEGIN SELECT RAISE(ABORT, 'no'); END");
        [$code, , $err] = $this->tool('retire-new-key');
        $this->pdo()->exec('DROP TRIGGER no_reseal');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('nothing changed: the old key and the old rows are as they were', $err);
        foreach ([$err] as $text) {
            $this->assertStringNotContainsString('$2y$', $text);
        }
        $this->assertSame($old, (string) file_get_contents($path), 'the key file is still the old one');
        $this->assertFileDoesNotExist($path . '.new');
        $this->assertSame([], glob($path . '.old-*') ?: [], 'nothing kept aside for a rotation that did not happen');
        $this->assertSame($rows, $this->pdo()->query('SELECT person_id, box FROM rpos_iam_cache ORDER BY person_id')->fetchAll());
        $this->assertSame($idBefore, $this->pdo()->query('SELECT key_id FROM rpos_iam_cache_state')->fetchColumn());
        // and it can be done after
        $this->assertSame(0, $this->tool('retire-new-key')[0]);
        $this->assertNotSame($old, (string) file_get_contents($path));
        $this->assertCount(1, glob($path . '.old-*'));
        $this->assertSame($old, (string) file_get_contents(glob($path . '.old-*')[0]), 'the old key kept aside');
    }

    public function test_the_step_back_gives_a_banned_person_no_hash_and_names_them(): void
    {
        // IAM Ban (#368): a cache row with `banned` 1 gets no hash back either, as a paused one
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $this->setting('banned', '[3]');
        $this->rid_set(3, ['paused' => 0]);
        $this->assertSame(0, $this->tool('send')[0]); // the pull brings the ban into the cache
        [$code, $out, $err] = $this->tool('back');
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('banned in Radiance ID: 1 person(s) get no hash back (person ids 3)', $out);
        $db = $this->pdo();
        $this->assertSame(['carla:0'], $this->marked($db), 'the banned person keeps the marker');
        $this->assertStringContainsString('1 banned (no hash back)', (string) $db->query("SELECT summary FROM rpos_activity WHERE action = 'iam.unretired'")->fetchColumn());
    }

    public function test_the_step_back_gives_a_paused_person_no_hash_and_names_them(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        $this->rid_set(3, ['paused' => 1]);
        $this->assertSame(0, $this->tool('send')[0]); // the pull brings the pause into the cache
        [$code, $out, $err] = $this->tool('back');
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('paused in Radiance ID: 1 person(s) get no hash back (person ids 3)', $out);
        $db = $this->pdo();
        $this->assertSame(['carla:0'], $this->marked($db), 'the paused person keeps the marker');
        $this->assertTrue(password_verify('admin-password', (string) $db->query("SELECT password FROM employees WHERE username = 'admin'")->fetchColumn()));
        $this->assertStringContainsString('1 paused', (string) $db->query("SELECT summary FROM rpos_activity WHERE action = 'iam.unretired'")->fetchColumn());
    }

    public function test_the_step_back_by_hand_takes_the_senders_lock_and_leaves_when_another_run_holds_it(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        @mkdir(self::$root . '/run', 0700, true);
        $lock = fopen(self::$root . '/run/iam-send.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        [$code, $out, $err] = $this->tool('back');
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('another run is sending', $out . $err);
        $this->assertCount(4, $this->marked($this->pdo()), 'nothing changed');
        $this->assertSame(0, $this->tool('back')[0]);
    }

    public function test_an_env_that_cannot_be_read_never_triggers_a_step_back(): void
    {
        $this->shop();
        $this->assertSame(0, $this->tool('retire')[0]);
        unlink(self::$root . '/tenants/lmt/.env');
        mkdir(self::$root . '/tenants/lmt/.env'); // a failed read (a directory is not a file)
        [$code, $out, $err] = $this->tool('pull');
        $this->assertStringNotContainsString('step back', $out . $err);
        $this->assertStringContainsString('retired; pulled', $out);
        $this->assertNotNull($this->pdo()->query('SELECT retired_at FROM rpos_iam_cache_state')->fetchColumn());
        $this->assertCount(4, $this->marked($this->pdo()));
    }

    public function test_a_shop_file_restored_from_a_backup_is_retired_again_from_radiance_id_with_nothing_sent_to_it(): void
    {
        $this->shop();
        $backup = self::$root . '/backup.sqlite';
        $this->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        copy($this->file(), $backup);
        $this->assertSame(0, $this->tool('retire')[0]);
        // Radiance ID's master copy moves on: carla's password changed centrally, and a new person is added there
        $this->state()->prepare('UPDATE people SET hash = ?, seq = (SELECT cache_seq + 1 FROM shops) WHERE person = 3')->execute([password_hash('carla-new-central', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->rid_person(9, 'newcomer', 'newcomer-pw');
        $imports = (int) $this->state()->query('SELECT COUNT(*) FROM imports')->fetchColumn();
        $changes = count($this->calls('/iam/shadow/changes'));
        // the backup put back, migrated (it is current), and given a new epoch as docs/RADIANCE-ID.md says
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file() . $suffix);
        }
        copy($backup, $this->file());
        $restored = $this->pdo();
        $this->assertNull($this->retiredAt($restored) ?: null, 'the backup has no retirement in it');
        $restored->exec("UPDATE rpos_iam_epoch SET epoch = '" . RadianceIdCacheTestEpoch::NEW . "', why = 'by_hand'");
        $restored->exec('DELETE FROM rpos_iam_cache');
        $restored = null;
        [$code, $out, $err] = $this->tool('retire');
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('a restored file', $out);
        $this->assertStringContainsString('person ids 9', $out, 'the people added after the backup are named');
        $db = $this->pdo();
        $this->assertCount(4, $this->marked($db));
        $this->assertSame($imports, (int) $this->state()->query('SELECT COUNT(*) FROM imports')->fetchColumn(), 'no re-copy');
        $this->assertSame($changes, count($this->calls('/iam/shadow/changes')), 'nothing of the restored file was sent');
        $this->assertSame(RadianceIdCacheTestEpoch::NEW, $this->state()->query('SELECT epoch FROM shops')->fetchColumn(), 'Radiance ID took the new epoch');
        // the file follows Radiance ID: its master copy's password is what the cache has
        $key = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $row = $db->query("SELECT * FROM rpos_iam_cache WHERE username = 'carla'")->fetch();
        $secrets = RadianceIdCache::open_box($key, 'lmt', $row, (string) $row['box']);
        $this->assertTrue(password_verify('carla-new-central', (string) $secrets['hash']));
    }
}

/** The epoch a restored file is given in the test */
final class RadianceIdCacheTestEpoch
{
    public const NEW = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
}

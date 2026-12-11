<?php
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Radiance\NewPassword;
use Radiance\Sync\Triggers;

/*
 * A shop's admin still on the password the shop was made with is asked for their own after signing in (owner, 2026-11-10;
 * a modal with "Remind me later" since 2026-11-12, #331; migrations/0049, core/NewPassword, tools/new-shop.php): the migration asks it of person 2 only when nothing shows a
 * password set since (password_at, or an Employees save that changed it), on any shop file of the line and once; a new
 * shop's admin is asked; it is never asked of Radiance support, an access key's person, someone deleted, or anyone on
 * the demo shop; any password set answers it; the words in both languages. Through the app: NewPasswordHttpTest.
 */
require_once dirname(__DIR__) . '/tools/new-shop.php';

final class NewPasswordTest extends TestCase
{
    /** the Taglish terms rule's words, never in Tagalog (as tests/SyncLanguageTest keeps them out) */
    private const BANNED = ['/\bcashiers?\b/iu', '/\binventor(y|ies)\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/\bkawani\b/iu', '/kustomer/iu'];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-new-password-mig-*', GLOB_ONLYDIR) ?: [] as $dir) {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    private function file(string $what): string
    {
        return $this->files[] = sys_get_temp_dir() . '/rpos-new-password-' . $what . '-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    /**
     * A shop file as a shop of the line has it before this release: the schema, the install's rows (super, the admin as
     * person 2), every migration up to 0048
     */
    private function shop_before(): PDO
    {
        $repo = dirname(__DIR__);
        $db = new PDO('sqlite:' . $this->file('shop'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents($repo . '/migrations/0001_schema.sql'));
        $db->exec((string) file_get_contents($repo . '/deploy/new-shop-seed.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        $before = sys_get_temp_dir() . '/rpos-new-password-mig-' . bin2hex(random_bytes(4));
        mkdir($before);
        foreach (rpos_migration_files($repo . '/migrations') as $version => $file) {
            if ($version < 49) {
                copy($file, $before . '/' . basename($file));
            }
        }
        rpos_migrate($db, $before);
        $this->assertSame(48, (int) $db->query('SELECT max(version) FROM rpos_migrations')->fetchColumn());

        return $db;
    }

    /** The latest migration's number (49 when 0049 came in) */
    private static function latest(): int
    {
        return max(array_keys(rpos_migration_files(dirname(__DIR__) . '/migrations')));
    }

    private static function migrate(PDO $db): array
    {
        return rpos_migrate($db, dirname(__DIR__) . '/migrations');
    }

    private static function due(PDO $db, int $person_id = 2): ?string
    {
        $at = $db->query('SELECT new_password_due FROM rpos_person_auth WHERE person_id = ' . $person_id)->fetchColumn();

        return $at === false || $at === null ? null : (string) $at;
    }

    /** An Employees save of person 2, as Employee_store logs it (the password never in it) */
    private static function employees_saved(PDO $db, bool $password_changed, ?string $after = null): void
    {
        $db->prepare("INSERT INTO rpos_activity (at, person_id, action, what_table, what_id, summary, before_json, after_json) VALUES ('2026-11-01 09:00:00', 2, 'employee.saved', 'employees', '2', 'admin', NULL, ?)")
            ->execute([$after ?? json_encode(['employee' => ['username' => 'admin'], 'grants' => ['home'], 'password_changed' => $password_changed])]);
    }

    public function test_0049_asks_a_fresh_admin_once(): void
    {
        $db = $this->shop_before();
        $this->assertSame(['applied 0049_new_password'], array_slice(array_map(static fn (string $l): string => (string) preg_replace('/ \(.*$/', '', $l), self::migrate($db)), 0, 1), 'then the ones after it (0050: Radiance ID\'s outbox)');
        $at = self::due($db);
        $this->assertNotNull($at, 'the install\'s admin, nothing changed since: asked');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $at);
        $this->assertNull(self::due($db, 1), 'Radiance support has no password: never asked');
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_person_auth')->fetchColumn(), 'one row, the admin\'s');

        // once: a second run applies nothing; the statement run again by hand keeps the date, and adds nothing
        $this->assertSame([], self::migrate($db));
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0049_new_password.sql');
        $insert = substr($sql, (int) strpos($sql, 'INSERT INTO'));
        $db->exec('UPDATE rpos_person_auth SET new_password_due = \'2026-01-01 00:00:00\' WHERE person_id = 2');
        $db->exec($insert);
        $this->assertSame('2026-01-01 00:00:00', self::due($db), 'an asked date is kept');
        // answered since (core/NewPassword::done, with password_at): the statement again asks nothing
        $db->exec("UPDATE rpos_person_auth SET new_password_due = NULL, password_at = '2026-11-10 10:00:00' WHERE person_id = 2");
        $db->exec($insert);
        $this->assertNull(self::due($db));
    }

    public function test_0049_reads_a_password_set_since_as_done(): void
    {
        // password_at (0046: every change since it shipped)
        $db = $this->shop_before();
        $db->exec("INSERT INTO rpos_person_auth (person_id, user_handle, password_at) VALUES (2, 'h', '2026-11-09 10:00:00')");
        self::migrate($db);
        $this->assertNull(self::due($db), 'password_at set: not asked');

        // an Employees save that changed it (the activity log)
        $db = $this->shop_before();
        self::employees_saved($db, true);
        self::migrate($db);
        $this->assertNull(self::due($db), 'the activity log shows it changed: not asked');
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_person_auth')->fetchColumn());

        // a save that left the password alone, and a row whose JSON can't be read, show nothing: asked
        $db = $this->shop_before();
        self::employees_saved($db, false);
        self::employees_saved($db, true, 'not json');
        $db->exec("INSERT INTO rpos_person_auth (person_id, user_handle) VALUES (2, 'h')");
        self::migrate($db);
        $this->assertNotNull(self::due($db), 'no change shown: asked');
        $this->assertSame('h', (string) $db->query('SELECT user_handle FROM rpos_person_auth WHERE person_id = 2')->fetchColumn(), 'the row kept, only filled');
    }

    public function test_0049_is_safe_without_the_admin(): void
    {
        // the admin deleted: nothing asked
        $db = $this->shop_before();
        $db->exec('UPDATE employees SET deleted = 1 WHERE person_id = 2');
        self::migrate($db);
        $this->assertNull(self::due($db));

        // no person 2 at all (the bare schema, as tests/MigrateTest builds it): applied, nothing asked
        $db = new PDO('sqlite:' . $this->file('bare'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        self::migrate($db);
        $this->assertSame(self::latest(), (int) $db->query('SELECT max(version) FROM rpos_migrations')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_person_auth')->fetchColumn());
    }

    public function test_0049_is_additive(): void
    {
        $sql = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(dirname(__DIR__) . '/migrations/0049_new_password.sql'));
        $statements = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))));
        $this->assertCount(2, $statements);
        $this->assertSame('ALTER TABLE "rpos_person_auth" ADD COLUMN "new_password_due" TEXT', $statements[0]);
        $this->assertStringStartsWith('INSERT INTO "rpos_person_auth"', $statements[1]);
        $this->assertStringNotContainsString('password"', $statements[1], 'never the hash: employees.password is not read');
    }

    public function test_a_new_shops_admin_is_asked(): void
    {
        // a shop made from the admin's request (tools/new-shop.php --queue / --spec): the password Radiance chose there
        $root = sys_get_temp_dir() . '/rpos-new-password-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/tenants', 0700, true);
        try {
            [$spec] = rpos_new_shop_check(['slug' => 'bagong-botika', 'company' => 'Bagong Botika', 'admin_username' => 'owner1',
                'admin_password_hash' => password_hash('a good password', PASSWORD_BCRYPT, ['cost' => 10])], $root, $root . '/public_html');
            [$ok, $steps] = rpos_new_shop($spec, $root, dirname(__DIR__), 'https://posv3.radianceph.com', static function (string $slug): void {});
            $this->assertTrue($ok, implode("\n", $steps));
            $db = new PDO('sqlite:' . $root . '/tenants/bagong-botika/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->assertNotNull(self::due($db), 'replaced at the first sign-in');
            $this->assertNull(self::due($db, 1));
            $db = null;
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }

        // a file built for a test or the demo (its builder chose the password): nothing asked, though 0049 asked the seed's
        $file = $this->file('built');
        rpos_new_shop_build($file, ['company' => 'Test', 'address' => '', 'phone' => '', 'email' => '', 'location' => '', 'admin_username' => 'manager',
            'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertNull(self::due($db));
        $this->assertSame(self::latest(), (int) $db->query('SELECT max(version) FROM rpos_migrations')->fetchColumn());
    }

    /** A test shop file with the tests' shop_ prefix (as tests/GoogleLinksTest builds one), up to 0049 */
    private function db(): Db
    {
        date_default_timezone_set('Asia/Manila');
        \Radiance\Support::forget();
        \Radiance\AccessKey::forget();
        $root = dirname(__DIR__);
        $db = Db::connect('newpassword', ['driver' => 'sqlite', 'path' => $this->file('db'), 'create' => true]);
        $tables = array_keys(require $root . '/core/schema_map.php');
        $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
        $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents($root . '/migrations/0041_device_sync.sql'))));
        foreach (['0046_passkeys.sql', '0048_google_signin.sql', '0049_new_password.sql', '0058_new_password_declined.sql'] as $migration) {
            $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/' . $migration)));
        }
        $person = static fn (string $first): array => ['first_name' => $first, 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([[1, 'super'], [2, 'olivia'], [3, 'carla'], [4, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1')], [5, 'gone']] as [$id, $user]) {
            $db->insert('people', ['person_id' => $id] + $person($user));
            $db->insert('employees', ['person_id' => $id, 'username' => $user, 'password' => password_hash($user . '-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'deleted' => $id === 5 ? 1 : 0]);
        }

        return $db;
    }

    public function test_who_is_asked_and_any_password_set_answers_it(): void
    {
        $db = $this->db();
        $this->assertFalse(NewPassword::due($db, 2), 'the migration found no person 2 yet: nothing asked');
        foreach ([1, 2, 3, 4, 5] as $id) {
            NewPassword::set($db, $id, strtotime('2026-11-10 09:00:00 UTC'));
        }
        $this->assertSame('2026-11-10 09:00:00', (string) $db->value('SELECT new_password_due FROM {rpos_person_auth} WHERE person_id = 2'), 'UTC');
        $this->assertSame([false, true, true, false, false, false], array_map(static fn (int $id): bool => NewPassword::due($db, $id), [1, 2, 3, 4, 5, 0]),
            'never Radiance support, an access key\'s person or someone deleted');

        // Profile's rules, in its words' keys; the current password must be theirs
        $this->assertSame(['current_password', 'employees_current_password_invalid', []], NewPassword::problem($db, 2, 'wrong', 'a new password', 'a new password'));
        $this->assertSame(['password', 'employees_password_minlength', []], NewPassword::problem($db, 2, 'olivia-pw', 'short', 'short'));
        $this->assertSame(['password', 'rpos_people_password_too_long', ['72']], NewPassword::problem($db, 2, 'olivia-pw', str_repeat('x', 73), str_repeat('x', 73)));
        $this->assertSame(['repeat_password', 'employees_password_must_match', []], NewPassword::problem($db, 2, 'olivia-pw', 'a new password', 'another one'));
        $this->assertSame(['password', 'employees_password_not_must_match', []], NewPassword::problem($db, 2, 'olivia-pw', 'olivia-pw', 'olivia-pw'));
        $this->assertNull(NewPassword::problem($db, 2, 'olivia-pw', 'a new password', 'a new password'));
        $this->assertNull(NewPassword::problem($db, 2, 'olivia-pw', 'a new password', null), 'the apps ask the repeat themselves');

        // saved: the password, its date, nothing asked any more, one activity line without the password
        NewPassword::save($db, 2, 'a new password', strtotime('2026-11-10 10:00:00'), 'web');
        $this->assertFalse(NewPassword::due($db, 2));
        $this->assertTrue(\Radiance\Passkeys::password_ok($db, 2, 'a new password'));
        $this->assertFalse(\Radiance\Passkeys::password_ok($db, 2, 'olivia-pw'));
        $this->assertNotNull($db->value('SELECT password_at FROM {rpos_person_auth} WHERE person_id = 2'));
        $line = $db->row("SELECT person_id, what_table, what_id, summary, before_json, after_json FROM {rpos_activity} WHERE action = 'auth.new_password'");
        $this->assertSame([2, 'employees', '2', 'olivia · in place of the password the shop was made with · web', null, null],
            [(int) $line['person_id'], $line['what_table'], $line['what_id'], $line['summary'], $line['before_json'], $line['after_json']]);

        // a second save that checked the old password meanwhile: nothing more is asked, so it writes nothing (Aikido)
        try {
            NewPassword::save($db, 2, 'a stale password', strtotime('2026-11-10 10:01:00'), 'web');
            $this->fail('a save after another password change');
        } catch (\Radiance\NewPasswordGone) {
        }
        $this->assertTrue(\Radiance\Passkeys::password_ok($db, 2, 'a new password'), 'the newer password stays');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_activity} WHERE summary LIKE :a OR summary LIKE :h OR after_json LIKE :j', ['a' => '%a new password%', 'h' => '%$2y$%', 'j' => '%$2y$%']),
            'never the password or a hash');

        // a password set another way (Profile, Employees, Google's reset: Passkeys::password_changed) answers it too
        \Radiance\Passkeys::password_changed($db, 3, time());
        $this->assertFalse(NewPassword::due($db, 3));
    }

    /** Aikido (Missing Rate Limiting): an open session can't guess its person's password without end */
    public function test_the_password_asked_again_stops_after_five_wrong_ones_in_a_quarter_hour(): void
    {
        $db = $this->db();
        $now = 1794787200;
        unset($_SESSION['rpos_password_wrong_2']);
        try {
            $this->assertFalse(\Radiance\Passkeys::password_ok($db, 2, 'wrong', $now));
            $this->assertTrue(\Radiance\Passkeys::password_ok($db, 2, 'olivia-pw', $now), 'a right one counts again from nothing');
            for ($i = 0; $i < \Radiance\Passkeys::WRONG_MAX; $i++) {
                $this->assertFalse(\Radiance\Passkeys::password_ok($db, 2, 'wrong ' . $i, $now + $i));
            }
            $this->assertFalse(\Radiance\Passkeys::password_ok($db, 2, 'olivia-pw', $now + 10), 'five wrong: not even the right one is checked');
            $this->assertTrue(\Radiance\Passkeys::password_ok($db, 2, 'olivia-pw', $now + \Radiance\Passkeys::WRONG_WINDOW + 10), 'a quarter hour on');
        } finally {
            unset($_SESSION['rpos_password_wrong_2']);
        }
    }

    public function test_declining_clears_the_ask_for_good_and_is_logged(): void
    {
        $db = $this->db();
        NewPassword::set($db, 2, time());
        $this->assertTrue(NewPassword::due($db, 2));
        $this->assertTrue(NewPassword::decline($db, 2, 1794787200, 'S24'));
        $this->assertFalse(NewPassword::due($db, 2), 'never asked at the next sign-in');
        $this->assertSame('2026-11-16 00:00:00', (string) $db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 2'));
        $this->assertSame('olivia · declined the new-password reminder · S24', (string) $db->value("SELECT summary FROM {rpos_activity} WHERE action = 'auth.new_password_declined' AND person_id = 2"));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'auth.new_password_declined'"));
        // the password is untouched
        $this->assertTrue(\Radiance\Passkeys::password_ok($db, 2, 'olivia-pw'));
        // nothing asked of the cashier: nothing to decline, nothing logged
        $this->assertFalse(NewPassword::decline($db, 3, time(), 'web'));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'auth.new_password_declined'"));
        // an admin asking again, or any password set, ends the decline
        NewPassword::set($db, 2, time());
        $this->assertNull($db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 2'));
        $this->assertTrue(NewPassword::due($db, 2));
        NewPassword::decline($db, 2, time(), 'web');
        \Radiance\Passkeys::password_changed($db, 2, time());
        $this->assertNull($db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 2'));
    }

    public function test_a_shop_file_without_0049_asks_nothing(): void
    {
        $db = Db::connect('newpassword_old', ['driver' => 'sqlite', 'path' => $this->file('old'), 'create' => true]);
        $db->pdo()->exec('CREATE TABLE "shop_rpos_person_auth" ("person_id" INTEGER PRIMARY KEY, "user_handle" TEXT UNIQUE, "password_at" TEXT)');
        NewPassword::set($db, 2, time());
        NewPassword::done($db, 2);
        $this->assertFalse(NewPassword::due($db, 2));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_person_auth}'));
    }

    #[RunInSeparateProcess]
    public function test_never_on_the_demo_shop(): void
    {
        define('ENV', 'demo');
        define('RPOS_TENANT', 'demo');
        $this->assertTrue(\Radiance\Demo::on());
        $db = $this->db();
        NewPassword::set($db, 2, time());
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_person_auth} WHERE new_password_due IS NOT NULL'));
        $this->assertFalse(NewPassword::due($db, 2), 'the demo\'s shown sign-ins never change');
    }

    public function test_the_words_in_both_languages(): void
    {
        $pairs = static function (string $code, string $file): array {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/' . $file . '_lang.php';

            return $lang;
        };
        $en = $pairs('en-US', 'rpos_new_password');
        $tl = $pairs('tl-PH', 'rpos_new_password');
        $this->assertNotEmpty($en);
        $this->assertSame(array_keys($en), array_keys($tl), 'the same keys in the same order');
        foreach ($en as $key => $line) {
            $this->assertStringStartsWith('rpos_new_password_', $key);
            preg_match_all('/%[0-9s]/', $line, $a);
            preg_match_all('/%[0-9s]/', $tl[$key], $b);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertNotSame('', trim($tl[$key]), $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$key], $key);
            }
        }
        // every line is used: the modal (#331), its plain page and the controller
        $code = '';
        foreach (['modules/login/views/new_password_modal.php', 'modules/login/views/new_password.php', 'modules/login/Login.php'] as $file) {
            $code .= (string) file_get_contents(dirname(__DIR__) . '/' . $file);
        }
        foreach (array_keys($en) as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        // "Remind me later" in the owner's words (#331), and asked, never "must"
        $this->assertSame(['Remind me later', 'Ipaalala sa susunod'], [$en['rpos_new_password_later'], $tl['rpos_new_password_later']]);
        $this->assertStringContainsString('should be replaced', $en['rpos_new_password_lead']);
        // the sync's words for a sign-in asked for a new password (#331: no refusal any more), its refusal, and the
        // activity line's name, in both
        foreach (['rpos_sync' => ['rpos_sync_new_password_due', 'rpos_sync_error_not_due'], 'rpos_activity' => ['rpos_activity_action_auth_new_password']] as $file => $keys) {
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $pairs('en-US', $file));
                $this->assertArrayHasKey($key, $pairs('tl-PH', $file));
            }
        }
    }
}

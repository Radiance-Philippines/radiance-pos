<?php
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;
use Radiance\RadianceIdOutbox;
use Radiance\Sync\Tables;
use Radiance\Sync\Triggers;

/*
 * Radiance ID's outbox (radiance-pos #321; migrations/0050, core/RadianceIdOutbox; radianceph docs/IAM.md §API 5): each
 * account change lands in the outbox in the change's own transaction, only while the shop's switch is on (and never on
 * the demo, nor for Radiance support, an access key's person or someone without a password of their own): Employees'
 * save (made, renamed, password_set, updated, and restored as made), its delete, the new password step, Google's reset,
 * new_password_due, the md5 upgrade at sign-in; a hash only ever sealed; numbers never given twice; nothing synced to a
 * device. Profile's own change through the app: RadianceIdOutboxHttpTest.
 */
require_once __DIR__ . '/../modules/people/lib/People_store.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';

final class RadianceIdOutboxTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];
    /** @var list<string> */
    private array $groups = [];
    private string $intake = '';

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        \Radiance\AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '0']);
        $this->intake = sodium_crypto_box_keypair();
    }

    protected function tearDown(): void
    {
        RadianceIdOutbox::use_switch(null);
        RadianceId::forget();
        foreach ($this->groups as $group) {
            Db::disconnect($group);
        }
        foreach ($this->files as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    private function on(): void
    {
        RadianceIdOutbox::use_switch(true);
        RadianceId::use(['intake' => base64_encode(sodium_crypto_box_publickey($this->intake))]);
    }

    private function open(string $sealed): string
    {
        $plain = sodium_crypto_box_seal_open((string) base64_decode($sealed, true), $this->intake);
        $this->assertIsString($plain, 'the seal opens with the intake key');

        return $plain;
    }

    /** A test shop file with the tests' shop_ prefix (as tests/NewPasswordTest builds one), up to 0050 */
    private function db(bool $outbox = true): Db
    {
        \Radiance\Support::forget();
        \Radiance\AccessKey::forget();
        $root = dirname(__DIR__);
        $file = $this->files[] = sys_get_temp_dir() . '/rpos-iam-outbox-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect($this->groups[] = 'iam_outbox_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require $root . '/core/schema_map.php');
        $prefixed = static fn (string $sql): string => (string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], str_replace('"rpos_', '"shop_rpos_', $sql));
        $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents($root . '/migrations/0041_device_sync.sql'))));
        foreach (array_merge(['0046_passkeys.sql', '0048_google_signin.sql', '0049_new_password.sql', '0058_new_password_declined.sql'], $outbox ? ['0050_iam_outbox.sql'] : []) as $migration) {
            $db->pdo()->exec($prefixed((string) file_get_contents($root . '/migrations/' . $migration)));
        }
        $db->insert('modules', ['name_lang_key' => 'module_home', 'desc_lang_key' => 'module_home_desc', 'sort' => 1, 'module_id' => 'home']);
        $db->insert('permissions', ['permission_id' => 'home', 'module_id' => 'home']);
        foreach ([[1, 'super', 'x'], [2, 'olivia', 'olivia-pw'], [3, 'carla', 'carla-pw'], [4, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), ''], [5, 'nopass', '']] as [$id, $user, $password]) {
            $db->insert('people', ['person_id' => $id] + self::person(ucfirst($user), 'Test'));
            $hash = match (true) {
                $id === 1 => \Radiance\Support::UNUSABLE_HASH,
                $id === 4 => \Radiance\AccessKey::UNUSABLE_HASH,
                $password === '' => '',
                default => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
            };
            $db->insert('employees', ['person_id' => $id, 'username' => $user, 'password' => $hash, 'hash_version' => 2, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        }

        return $db;
    }

    private static function person(string $first, string $last, string $email = ''): array
    {
        return ['first_name' => $first, 'last_name' => $last, 'gender' => null, 'phone_number' => '', 'email' => $email, 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
    }

    /** @return list<array{seq: int, at: int, type: string, person: int, change: array<string, mixed>}> */
    private static function outbox(Db $db, int $after = 0): array
    {
        return array_map(static fn (array $r): array => ['seq' => (int) $r['seq'], 'at' => (int) $r['at'], 'type' => (string) $r['type'], 'person' => (int) $r['person_id'], 'change' => json_decode((string) $r['change_json'], true)],
            $db->select('SELECT * FROM {rpos_iam_outbox} WHERE seq > :s ORDER BY seq', ['s' => $after]));
    }

    private static function last(Db $db): int
    {
        return (int) $db->value('SELECT COALESCE(MAX(seq), 0) FROM {rpos_iam_outbox}');
    }

    private static function hash(Db $db, int $id): string
    {
        return (string) $db->value('SELECT password FROM {employees} WHERE person_id = :p', ['p' => $id]);
    }

    public function test_nothing_is_written_unless_the_switch_and_the_keys_are_on(): void
    {
        $store = new Employee_store($db = $this->db());
        $employee = ['username' => 'newone', 'password' => password_hash('first-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language_code' => '', 'language' => ''];
        // the .env's switch
        $this->assertFalse(RadianceIdOutbox::switched_on([]));
        $this->assertFalse(RadianceIdOutbox::switched_on(['RADIANCE_ID' => 'decides']));
        $this->assertFalse(RadianceIdOutbox::switched_on(['RADIANCE_ID' => '1']));
        $this->assertTrue(RadianceIdOutbox::switched_on(['RADIANCE_ID' => 'shadow']));
        $this->assertTrue(RadianceIdOutbox::switched_on(['RADIANCE_ID' => ' Shadow ']));
        // off, as every shop is today
        $this->assertFalse(RadianceIdOutbox::on($db));
        $store->save(null, self::person('Off', 'Line'), $employee, []);
        // on, but without Radiance ID's intake key (as before iam:keys ran): never a hash unsealed, so nothing
        RadianceId::use(['intake' => '', 'answer' => []]);
        RadianceIdOutbox::use_switch(true);
        $this->assertFalse(RadianceIdOutbox::on($db));
        $store->save(null, self::person('No', 'Key'), ['username' => 'nokey1'] + $employee, []);
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        // a shop file without 0050
        $this->on();
        $old = $this->db(false);
        $this->assertFalse(RadianceIdOutbox::on($old));
        (new Employee_store($old))->save(null, self::person('Old', 'File'), $employee, []);
        $this->assertSame(1, (int) $old->value("SELECT COUNT(*) FROM {employees} WHERE username = 'newone'"), 'the change itself is saved');
    }

    public function test_each_employees_change_lands_in_its_own_transaction(): void
    {
        $this->on();
        $db = $this->db();
        $store = new Employee_store($db);
        $this->assertTrue(RadianceIdOutbox::on($db));
        $base = ['language_code' => '', 'language' => ''];

        // someone new: made, the whole person, the hash sealed
        $id = $store->save(null, self::person('Ana', 'Cruz', 'ana@example.com'), ['username' => 'ana.cruz', 'password' => password_hash('ana-first', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2] + $base, []);
        [$made] = self::outbox($db);
        $this->assertSame(['made', $id], [$made['type'], $made['person']]);
        $this->assertSame(['username', 'name', 'email', 'hash_version', 'hash_sealed', 'password_at', 'new_password_due', 'deleted'], array_keys($made['change']));
        $this->assertSame(['ana.cruz', 'Ana Cruz', 'ana@example.com', 2, false, false], [$made['change']['username'], $made['change']['name'], $made['change']['email'], $made['change']['hash_version'], $made['change']['new_password_due'], $made['change']['deleted']]);
        $this->assertSame(self::hash($db, $id), $this->open($made['change']['hash_sealed']));
        $this->assertEqualsWithDelta(time(), $made['change']['password_at'], 5, 'the password\'s date (core/Passkeys::password_changed), as Unix seconds');
        $this->assertEqualsWithDelta(time(), $made['at'], 5);

        // a save that changes nothing Radiance ID keeps (the grants, the language): nothing
        $seq = self::last($db);
        $store->save($id, self::person('Ana', 'Cruz', 'ana@example.com'), ['username' => 'ana.cruz', 'language_code' => 'tl-PH', 'language' => 'talong'], ['home' => 'both']);
        $this->assertSame([], self::outbox($db, $seq));

        // renamed
        $store->save($id, self::person('Ana', 'Cruz', 'ana@example.com'), ['username' => 'ana.c'] + $base, []);
        $this->assertSame([['renamed', ['username' => 'ana.c']]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db, $seq)));

        // the name and the email: updated
        $seq = self::last($db);
        $store->save($id, self::person('Ana Maria', 'Cruz', 'ANA.M@example.com'), ['username' => 'ana.c'] + $base, []);
        $this->assertSame([['updated', ['name' => 'Ana Maria Cruz', 'email' => 'ANA.M@example.com']]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db, $seq)));

        // a new password from Employees: password_set
        $seq = self::last($db);
        $store->save($id, self::person('Ana Maria', 'Cruz', 'ANA.M@example.com'), ['username' => 'ana.c', 'password' => password_hash('ana-second', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2] + $base, []);
        [$set] = self::outbox($db, $seq);
        $this->assertSame('password_set', $set['type']);
        $this->assertSame(['hash_version', 'hash_sealed', 'password_at', 'new_password_due'], array_keys($set['change']));
        $this->assertSame(self::hash($db, $id), $this->open($set['change']['hash_sealed']));
        $this->assertFalse($set['change']['new_password_due']);

        // all three at once: in the order Radiance ID applies them, in the one transaction (one time)
        $seq = self::last($db);
        $store->save($id, self::person('Ana', 'Santos', ''), ['username' => 'ana.santos', 'password' => password_hash('ana-third', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2] + $base, []);
        $three = self::outbox($db, $seq);
        $this->assertSame(['renamed', 'password_set', 'updated'], array_column($three, 'type'));
        $this->assertSame(['name' => 'Ana Santos', 'email' => null], $three[2]['change']);
        $this->assertCount(1, array_unique(array_column($three, 'at')));
        $this->assertSame(range($seq + 1, $seq + 3), array_column($three, 'seq'), 'numbered one by one');

        // a save that fails writes nothing: the change and its outbox rows go together
        $seq = self::last($db);
        try {
            $store->save($id, self::person('Ana', 'Failed', ''), ['username' => 'ana.failed'] + $base, ['no_such_permission' => '--']);
            $this->fail('an unknown permission is refused');
        } catch (PDOException) {
        }
        $this->assertSame([], self::outbox($db, $seq));
        $this->assertSame('ana.santos', (string) $db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $id]));

        // archived (Employees' delete): deleted; restored: made, the whole person again
        $store->delete([$id]);
        $this->assertSame([['deleted', []]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db, $seq)));
        $seq = self::last($db);
        $db->transaction(static function (Db $db) use ($id): void {
            $before = RadianceIdOutbox::snapshot($db, $id);
            $db->update('employees', ['deleted' => 0], 'person_id = :id', ['id' => $id]);
            RadianceIdOutbox::changed($db, $id, $before, time());
        });
        [$back] = self::outbox($db, $seq);
        $this->assertSame(['made', 'ana.santos', false], [$back['type'], $back['change']['username'], $back['change']['deleted']]);

        // numbers are never given twice, even once the sent ones are gone (AUTOINCREMENT; the export's outbox_seq)
        $last = self::last($db);
        $db->exec('DELETE FROM {rpos_iam_outbox}');
        $this->assertSame($last, RadianceIdOutbox::last_seq($db->pdo(), 'shop_'));
        $store->save($id, self::person('Ana', 'Again', ''), ['username' => 'ana.santos'] + $base, []);
        $this->assertSame($last + 1, self::last($db));
        $this->assertSame(0, RadianceIdOutbox::last_seq($this->db(false)->pdo(), 'shop_'), 'no outbox: 0');
    }

    public function test_every_way_a_password_is_set_lands_as_password_set(): void
    {
        $this->on();
        $db = $this->db();
        // new_password_due asked (core/NewPassword::set): updated
        \Radiance\NewPassword::set($db, 2, time());
        $this->assertSame([['updated', ['new_password_due' => true, 'new_password' => 'due']]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db)));

        // the new password step (core/NewPassword::save): password_set, nothing asked any more
        $seq = self::last($db);
        \Radiance\NewPassword::save($db, 2, 'olivia-new-pass', time(), 'web');
        [$set] = self::outbox($db, $seq);
        $this->assertSame(['password_set', 2, 2, false], [$set['type'], $set['person'], $set['change']['hash_version'], $set['change']['new_password_due']]);
        $this->assertTrue(password_verify('olivia-new-pass', $this->open($set['change']['hash_sealed'])));

        // Google's reset (core/GoogleLinks::reset_password)
        // (through her open link: a reset needs the link it came from)
        $link = \Radiance\GoogleLinks::link($db, 3, 'sub-carla', 'carla@example.com', 'web', date('Y-m-d H:i:s'))['link_id'];
        $seq = self::last($db);
        \Radiance\GoogleLinks::reset_password($db, 3, (int) $link, 'carla-from-google', time());
        [$set] = self::outbox($db, $seq);
        $this->assertSame(['password_set', 3], [$set['type'], $set['person']]);
        $this->assertTrue(password_verify('carla-from-google', $this->open($set['change']['hash_sealed'])));

        // the md5 (1) and the md5 wrapped (3) upgraded at sign-in (core/Auth::attempt): password_set, version 2
        $db->insert('people', ['person_id' => 7] + self::person('Old', 'Timer'));
        $db->insert('employees', ['person_id' => 7, 'username' => 'oldtimer', 'password' => md5('legacy-pass'), 'hash_version' => 1, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        $db->insert('people', ['person_id' => 8] + self::person('Wrapped', 'Timer'));
        $db->insert('employees', ['person_id' => 8, 'username' => 'wrapped', 'password' => password_hash(md5('wrapped-pass'), PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 3, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        $seq = self::last($db);
        $this->assertSame([\Radiance\Auth::OK, 7], \Radiance\Auth::attempt($db, 'oldtimer', 'legacy-pass'));
        $this->assertSame([\Radiance\Auth::OK, 8], \Radiance\Auth::attempt($db, 'wrapped', 'wrapped-pass'));
        $this->assertSame([\Radiance\Auth::OK, 7], \Radiance\Auth::attempt($db, 'oldtimer', 'legacy-pass'), 'once: already version 2');
        $upgrades = self::outbox($db, $seq);
        $this->assertSame([['password_set', 7, 2], ['password_set', 8, 2]], array_map(static fn (array $c): array => [$c['type'], $c['person'], $c['change']['hash_version']], $upgrades));
        $this->assertTrue(password_verify('legacy-pass', $this->open($upgrades[0]['change']['hash_sealed'])));
        $this->assertNull($upgrades[0]['change']['password_at'], 'not a new password: the date the shop knows (none)');
        // a wrong password upgrades nothing
        $this->assertSame([\Radiance\Auth::BAD_LOGIN, 0], \Radiance\Auth::attempt($db, 'wrapped', 'not-it'));
        $this->assertCount(2, self::outbox($db, $seq));
    }

    public function test_declining_the_new_password_reminder_lands_as_updated_declined(): void
    {
        // a shop in Shadow (#358; the fixed contract with Radiance ID: new_password "due" | "declined" | "none")
        $this->on();
        $db = $this->db();
        \Radiance\NewPassword::set($db, 2, time());
        $seq = self::last($db);
        $this->assertTrue(\Radiance\NewPassword::decline($db, 2, time(), 'web'));
        $this->assertSame([['updated', ['new_password_due' => false, 'new_password' => 'declined']]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db, $seq)));
        $this->assertFalse(\Radiance\NewPassword::due($db, 2));
        $this->assertSame('olivia · declined the new-password reminder · web', (string) $db->value("SELECT summary FROM {rpos_activity} WHERE action = 'auth.new_password_declined'"));
        // nothing asked now: declining again changes nothing and writes nothing
        $seq = self::last($db);
        $this->assertFalse(\Radiance\NewPassword::decline($db, 2, time(), 'web'));
        $this->assertSame([], self::outbox($db, $seq));
        // an admin asking again ends it: "due"
        \Radiance\NewPassword::set($db, 2, time());
        $this->assertSame([['updated', ['new_password_due' => true, 'new_password' => 'due']]], array_map(static fn (array $c): array => [$c['type'], $c['change']], self::outbox($db, $seq)));
        // declined, then a password set: password_set (new_password_due false), the declined mark gone
        \Radiance\NewPassword::decline($db, 2, time(), 'web');
        $seq = self::last($db);
        \Radiance\NewPassword::set($db, 2, time());
        \Radiance\NewPassword::decline($db, 2, time(), 'web');
        \Radiance\Passkeys::password_changed($db, 2, time());
        $this->assertNull($db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 2'));
        // "none" after the declined person's state is cleared by hand (a restore): declined -> none
        $db->exec("INSERT INTO {rpos_person_auth} (person_id, new_password_declined) VALUES (3, '2026-11-16 00:00:00')");
        $before = RadianceIdOutbox::snapshot($db, 3);
        $db->exec('UPDATE {rpos_person_auth} SET new_password_declined = NULL WHERE person_id = 3');
        $this->assertSame([['updated', ['new_password_due' => false, 'new_password' => 'none']]], RadianceIdOutbox::diff($before, RadianceIdOutbox::snapshot($db, 3)));
    }

    public function test_declining_writes_no_outbox_row_outside_shadow_and_on_the_demo(): void
    {
        $db = $this->db();
        \Radiance\NewPassword::set($db, 2, time());
        // the switch off (as every shop is today): the decline works, the outbox stays empty
        $this->assertFalse(RadianceIdOutbox::on($db));
        $this->assertTrue(\Radiance\NewPassword::decline($db, 2, time(), 'web'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        $this->assertFalse(\Radiance\NewPassword::due($db, 2));
        // a shop file without 0058: nothing declined, still asked
        $this->on();
        $old = $this->db();
        $old->pdo()->exec('ALTER TABLE "shop_rpos_person_auth" DROP COLUMN "new_password_declined"');
        \Radiance\RadianceIdOutbox::use_switch(true);
        \Radiance\NewPassword::set($old, 2, time());
        $this->assertFalse(\Radiance\NewPassword::decline($old, 2, time(), 'web'));
        $this->assertTrue(\Radiance\NewPassword::due($old, 2));
    }

    public function test_never_for_radiance_support_an_access_key_or_no_password_of_their_own(): void
    {
        $this->on();
        $db = $this->db();
        $store = new Employee_store($db);
        $base = ['language_code' => '', 'language' => ''];
        $this->assertNull(RadianceIdOutbox::snapshot($db, 1), 'super');
        $this->assertNull(RadianceIdOutbox::snapshot($db, 4), 'an access key\'s person');
        $this->assertNull(RadianceIdOutbox::snapshot($db, 5), 'no password of their own');
        $this->assertNull(RadianceIdOutbox::snapshot($db, 99), 'nobody');
        $this->assertNotNull(RadianceIdOutbox::snapshot($db, 2));
        $store->save(1, self::person('Radiance', 'Support'), ['username' => 'super'] + $base, ['home' => 'both']);
        $store->save(4, self::person('Front', 'Desk'), ['username' => \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1')] + $base, []);
        $store->save(5, self::person('No', 'Password'), ['username' => 'nopass'] + $base, []);
        $store->delete([1]);
        $this->assertSame([], self::outbox($db));
        // a password of their own now: made
        $store->save(5, self::person('No', 'Password'), ['username' => 'nopass', 'password' => password_hash('now-one', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2] + $base, []);
        $this->assertSame([['made', 5]], array_map(static fn (array $c): array => [$c['type'], $c['person']], self::outbox($db)));
    }

    #[RunInSeparateProcess]
    public function test_never_on_the_demo_shop(): void
    {
        define('ENV', 'demo');
        define('RPOS_TENANT', 'demo');
        $this->on();
        $db = $this->db();
        $this->assertFalse(RadianceIdOutbox::on($db));
        (new Employee_store($db))->save(null, self::person('Demo', 'Person'), ['username' => 'demo.person', 'password' => password_hash('demo-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language_code' => '', 'language' => ''], []);
        // the demo never asks for a new password, so its save writes nothing either
        try {
            \Radiance\NewPassword::save($db, 2, 'olivia-new-pass', time(), 'web');
        } catch (\Radiance\NewPasswordGone) {
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
    }

    public function test_the_changes_between_two_snapshots(): void
    {
        $this->on();
        $row = ['person_id' => 9, 'username' => 'maria', 'password' => password_hash('m', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0, 'first_name' => " Maria\t", 'last_name' => "Santos\x01", 'email' => ' maria@example.com ',
            'password_at' => '2026-11-10 10:00:00', 'new_password_due' => null];
        $p = RadianceIdOutbox::person($row, 'Asia/Manila');
        $this->assertSame(['maria', 'Maria Santos', 'maria@example.com', 2, false, false], [$p['username'], $p['name'], $p['email'], $p['hash_version'], $p['new_password_due'], $p['deleted']]);
        $this->assertSame((new DateTimeImmutable('2026-11-10 10:00:00', new DateTimeZone('Asia/Manila')))->getTimestamp(), $p['password_at'], 'the shop\'s local time');
        $this->assertTrue(RadianceIdOutbox::person(['new_password_due' => '2026-11-10 00:00:00'] + $row)['new_password_due']);
        // not mirrored
        foreach ([['username' => 'SUPER'], ['username' => '~access-key:a1a1a1a1a1a1a1a1'], ['password' => ''], ['password' => '!sso-only'], ['hash_version' => 0], ['hash_version' => '9'],
            ['username' => ''], ['username' => ' maria'], ['username' => str_repeat('m', 161)], ['username' => "ma\nria"], ['person_id' => 0]] as $change) {
            $this->assertNull(RadianceIdOutbox::person($change + $row), json_encode($change));
        }
        $this->assertSame(1, RadianceIdOutbox::person(['hash_version' => '1', 'password' => md5('x')] + $row)['hash_version'], 'the old md5 is mirrored as it is');

        $deleted = ['deleted' => true] + $p;
        $this->assertSame([], RadianceIdOutbox::diff(null, null));
        $this->assertSame([], RadianceIdOutbox::diff($p, $p));
        $this->assertSame([['deleted', []]], RadianceIdOutbox::diff($p, null), 'no longer mirrored: closed');
        $this->assertSame([], RadianceIdOutbox::diff($deleted, null), 'closed already');
        $this->assertSame([['deleted', []]], RadianceIdOutbox::diff($p, $deleted));
        $this->assertSame('made', RadianceIdOutbox::diff($deleted, $p)[0][0], 'restored');
        $this->assertSame([['updated', ['name' => 'Maria S.']]], RadianceIdOutbox::diff($deleted, ['name' => 'Maria S.'] + $deleted), 'a closed person\'s change, still closed');
        $this->assertSame([['updated', ['new_password_due' => true, 'new_password' => 'due']]], RadianceIdOutbox::diff($p, ['new_password_due' => true] + $p));
        $this->assertSame(['password_set'], array_column(RadianceIdOutbox::diff($p, ['hash_version' => 3] + $p), 0), 'the same hash under another version');
    }

    public function test_no_hash_in_the_outbox_the_activity_log_or_the_log(): void
    {
        $log = $this->files[] = sys_get_temp_dir() . '/rpos-iam-outbox-log-' . bin2hex(random_bytes(4));
        $was = ini_set('error_log', $log);
        try {
            $this->on();
            $db = $this->db();
            $store = new Employee_store($db);
            $id = $store->save(null, self::person('Seeded', 'Hash'), ['username' => 'seeded', 'password' => password_hash('seeded-password', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language_code' => '', 'language' => ''], []);
            \Radiance\NewPassword::set($db, $id, time());
            \Radiance\NewPassword::save($db, $id, 'seeded-password-2', time(), 'web');
            $store->delete([$id]);
            $hashes = [self::hash($db, $id), self::hash($db, 2), self::hash($db, 3)];
            $outbox = implode("\n", array_column($db->select('SELECT change_json FROM {rpos_iam_outbox}'), 'change_json'));
            $activity = implode("\n", array_map(static fn (array $r): string => implode(' ', $r), $db->select('SELECT summary, before_json, after_json FROM {rpos_activity}')));
            $this->assertNotSame('', $outbox);
            foreach ([$outbox, $activity, is_file($log) ? (string) file_get_contents($log) : ''] as $where) {
                $this->assertStringNotContainsString('$2y$', $where, 'never a bcrypt hash in clear');
                $this->assertStringNotContainsString('seeded-password', $where);
                foreach ($hashes as $hash) {
                    $this->assertStringNotContainsString($hash, $where);
                }
            }
        } finally {
            ini_set('error_log', (string) $was);
        }
    }

    public function test_0050_is_additive_and_never_on_a_device(): void
    {
        $sql = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(dirname(__DIR__) . '/migrations/0050_iam_outbox.sql'));
        $statements = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))));
        $this->assertCount(1, $statements);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS "rpos_iam_outbox"', $statements[0]);
        $this->assertStringContainsString('"seq" INTEGER PRIMARY KEY AUTOINCREMENT', $statements[0], 'never a number twice');
        $this->assertArrayHasKey('rpos_iam_outbox', Tables::SKIP, 'never synced');
        $this->assertFalse(Tables::synced('rpos_iam_outbox'));
        $this->assertContains('rpos_iam_outbox', Tables::COPY_EMPTY, 'emptied in a device\'s copy');
        $this->assertSame(RadianceIdOutbox::TYPES, ['made', 'renamed', 'password_set', 'updated', 'deleted']);
        // the table refuses a type Radiance ID doesn't take, and a change that isn't JSON
        $this->on();
        $db = $this->db();
        foreach ([['type' => 'passkey_added', 'change_json' => '{}'], ['type' => 'made', 'change_json' => 'not json']] as $bad) {
            try {
                $db->insert('rpos_iam_outbox', $bad + ['at' => 1, 'person_id' => 2]);
                $this->fail(json_encode($bad));
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

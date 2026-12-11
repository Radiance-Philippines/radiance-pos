<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Auth;

/** A stand-in for modules/db Db: the employees table as an array, updates recorded */
final class FakeEmployeesDb
{
    public array $rows;
    public array $updates = [];
    public int $reads = 0;

    public function __construct(array $rows) { $this->rows = $rows; }

    public function row(string $sql, array $params = []): ?array
    {
        $this->reads++;
        foreach ($this->rows as $row) {
            if ($row['username'] === $params['u'] && (int) $row['deleted'] === 0) {
                return $row;
            }
        }
        return null;
    }

    public function update(string $table, array $row, string $where, array $params): int
    {
        $this->updates[] = [$table, $row, $params];
        return 1;
    }
}

final class AuthTest extends TestCase
{
    private function db(): FakeEmployeesDb
    {
        return new FakeEmployeesDb([
            ['person_id' => 1, 'username' => 'super', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 3, 'username' => 'cashier', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 7, 'username' => 'old', 'password' => md5('legacy'), 'hash_version' => '1', 'deleted' => 0],
            ['person_id' => 9, 'username' => 'gone', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 1],
            ['person_id' => 11, 'username' => 'wrapped', 'password' => password_hash(md5('legacy'), PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '3', 'deleted' => 0],
        ]);
    }

    protected function setUp(): void
    {
        AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '0']);
    }

    /** Aikido (Improper Authentication): a deleted employee's open session ends; support and access keys have their own rules */
    public function test_a_session_of_an_employee_deleted_since_is_gone(): void
    {
        $db = new class () {
            /** @var array<int, int> person => deleted */
            public array $employees = [3 => 0, 9 => 1];

            public function value(string $sql, array $params): mixed
            {
                return ($this->employees[$params['p']] ?? 1) === 0 ? 1 : null;
            }
        };
        $this->assertFalse(Auth::session_gone($db, ['rpos_person_id' => 3]));
        $this->assertTrue(Auth::session_gone($db, ['rpos_person_id' => 9]), 'deleted');
        $this->assertTrue(Auth::session_gone($db, ['rpos_person_id' => 44]), 'not there at all');
        $this->assertFalse(Auth::session_gone($db, []), 'nobody signed in');
        $this->assertFalse(Auth::session_gone($db, ['rpos_person_id' => 9, \Radiance\AccessKey::SESSION => 'k']), 'an access key: its own rules');
        $this->assertFalse(Auth::session_gone($db, ['rpos_person_id' => 9, \Radiance\Support::SESSION => true]), 'support: its own rules');
    }

    public function test_bcrypt_password(): void
    {
        $this->assertSame([Auth::OK, 3], Auth::attempt($this->db(), 'cashier', 'secret'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($this->db(), 'cashier', 'wrong'));
    }

    public function test_super_never_signs_in_with_a_password_and_is_answered_as_a_name_not_here(): void
    {
        // #124: Radiance support signs in only from admin.radianceph.com; at the sign-in page "super" gets exactly what a
        // name that is not in the shop gets, the same words, even with its old right password (owner, 2026-10-27: "do
        // not mention those things just say user not found / normal login")
        $db = $this->db();
        foreach (['super', 'SUPER', ' Super ', "super\t"] as $name) {
            foreach (['secret', 'wrong', ''] as $password) {
                $this->assertSame(Auth::attempt($db, 'nobody-here', $password), Auth::attempt($db, $name, $password), $name . ' / ' . $password);
            }
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, $name, 'secret'), $name);
        }
        // the account a looser collation matched is answered the same way (the row's own name is super's)
        $loose = new FakeEmployeesDb([['person_id' => 1, 'username' => 'super', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0]]);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt(new class ($loose) {
            public function __construct(private FakeEmployeesDb $db) {}
            public function row(string $sql, array $params = []): ?array { return $this->db->rows[0]; }
        }, 'ſuper', 'secret'));
        // nothing on the sign-in page names it: the special message is gone in both languages
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_radiance_lang.php';
            $this->assertArrayNotHasKey('rpos_support_password_refused', $lang, $code);
        }
    }

    public function test_md5_password_is_upgraded_to_bcrypt(): void
    {
        $db = $this->db();
        $this->assertSame([Auth::OK, 7], Auth::attempt($db, 'old', 'legacy'));
        $this->assertCount(1, $db->updates);
        [$table, $row, $params] = $db->updates[0];
        $this->assertSame('employees', $table);
        $this->assertSame(2, $row['hash_version']);
        $this->assertTrue(password_verify('legacy', $row['password']));
        $this->assertSame(['id' => 7, 'was' => md5('legacy'), 'version' => 1], $params, 'only over the very hash just checked');
    }

    /** Aikido (Improper Authentication): bcrypt reads 72 bytes, so a longer legacy password stays as it is, whole */
    public function test_a_legacy_password_over_72_bytes_is_not_upgraded_to_bcrypt(): void
    {
        $long = str_repeat('a', 72) . 'the rest';
        $db = new FakeEmployeesDb([['person_id' => 7, 'username' => 'old', 'password' => md5($long), 'hash_version' => '1', 'deleted' => 0]]);
        $this->assertSame([Auth::OK, 7], Auth::attempt($db, 'old', $long));
        $this->assertSame([], $db->updates);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'old', str_repeat('a', 72)), 'its first 72 bytes are not the password');
    }

    /** The old md5 wrapped in bcrypt (owner, 2026-11-10: "Oo, i-wrap"): it signs in with the old password and is stored as password_hash */
    public function test_a_wrapped_md5_signs_in_and_is_upgraded_to_bcrypt(): void
    {
        $db = $this->db();
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'wrapped', 'wrong'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'wrapped', md5('legacy')), 'the md5 itself is not the password');
        $this->assertSame([], $db->updates);
        $this->assertSame([Auth::OK, 11], Auth::attempt($db, 'wrapped', 'legacy'));
        [$table, $row, $params] = $db->updates[0];
        $this->assertSame(['employees', 2, ['id' => 11, 'was' => $db->rows[4]['password'], 'version' => 3]], [$table, $row['hash_version'], $params]);
        $this->assertTrue(password_verify('legacy', $row['password']));
    }

    public function test_one_check_for_every_hash_version(): void
    {
        $bcrypt = password_hash('legacy', PASSWORD_BCRYPT, ['cost' => 4]);
        $wrapped = password_hash(md5('legacy'), PASSWORD_BCRYPT, ['cost' => 4]);
        $this->assertTrue(Auth::matches(['password' => $bcrypt, 'hash_version' => 2], 'legacy'));
        $this->assertTrue(Auth::matches(['password' => md5('legacy'), 'hash_version' => '1'], 'legacy'));
        $this->assertTrue(Auth::matches(['password' => $wrapped, 'hash_version' => '3'], 'legacy'));
        $this->assertFalse(Auth::matches(['password' => $wrapped, 'hash_version' => '3'], 'other'));
        $this->assertFalse(Auth::matches(['password' => $wrapped, 'hash_version' => '2'], 'legacy'), 'the version decides how it is read');
        $this->assertFalse(Auth::matches(['password' => '', 'hash_version' => '0'], ''), 'a device copy\'s blank matches nothing');
        $this->assertFalse(Auth::matches(['password' => $bcrypt, 'hash_version' => '2'], ''));
        // the password asked again (adding a passkey, the new password's step) is the same check
        $this->assertStringContainsString('return Auth::matches($row, $password);', (string) file_get_contents(__DIR__ . '/../core/Passkeys.php'));
    }

    /** A shop arriving from the old system keeps no bare md5 (core/Auth::wrap_md5, run by tools/import-mysql.php) */
    public function test_the_wrap_leaves_no_bare_md5(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE employees (person_id INTEGER PRIMARY KEY, username TEXT, password TEXT NOT NULL, hash_version INTEGER NOT NULL)');
        $bcrypt = password_hash('kept', PASSWORD_BCRYPT, ['cost' => 4]);
        $insert = $pdo->prepare('INSERT INTO employees VALUES (?, ?, ?, ?)');
        $insert->execute([2, 'admin', md5('legacy'), 1]);
        $insert->execute([3, 'ana', strtoupper(md5('other')), 1]);
        $insert->execute([4, 'none', '', 1]);
        $insert->execute([5, 'new', $bcrypt, 2]);
        $this->assertSame(2, Auth::wrap_md5($pdo));
        $rows = $pdo->query('SELECT person_id, password, hash_version FROM employees ORDER BY person_id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([3, 3, 1, 2], array_map(static fn (array $r): int => (int) $r['hash_version'], $rows));
        $this->assertTrue(Auth::matches($rows[0], 'legacy'));
        $this->assertTrue(Auth::matches($rows[1], 'other'), 'an md5 kept in capitals still matches');
        $this->assertFalse(Auth::matches($rows[0], md5('legacy')));
        $this->assertStringNotContainsString(md5('legacy'), (string) $rows[0]['password'], 'no bare md5 left');
        $this->assertSame(['', $bcrypt], [$rows[2]['password'], $rows[3]['password']], 'no password and bcrypt are left as they are');
        $this->assertSame(0, Auth::wrap_md5($pdo), 'run again: nothing more');
        // the import wraps after its row-for-row check against MySQL, before the file takes its name
        $import = (string) file_get_contents(__DIR__ . '/../tools/import-mysql.php');
        $verify = strpos($import, '$failures = rpos_import_verify(');
        $wrap = strpos($import, '$wrapped = \\Radiance\\Auth::wrap_md5($lite);');
        $rename = strpos($import, 'if (!rename($partial, $to)) {');
        $this->assertNotFalse($wrap);
        $this->assertGreaterThan($verify, $wrap);
        $this->assertLessThan($rename, $wrap);
    }

    public function test_deleted_and_unknown_employees_cannot_sign_in(): void
    {
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($this->db(), 'gone', 'secret'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($this->db(), 'nobody', 'secret'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($this->db(), '', ''));
    }

    public function test_unpaid_subscription_lets_nobody_in_with_a_password(): void
    {
        // Radiance support still gets in, with its pass (modules/sso)
        AppConfig::set_all(['application_status' => '0']);
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'old', 'legacy'));
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'super', 'secret'), 'answered as anyone');
    }

    public function test_recaptcha_is_checked_before_the_password(): void
    {
        AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '1']);
        $db = $this->db();
        $this->assertSame([Auth::BAD_CAPTCHA, 0], Auth::attempt($db, 'cashier', 'secret', fn () => false, 'x'));
        $this->assertSame(0, $db->reads, 'the employee is not even looked up when reCAPTCHA fails');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'cashier', 'secret', fn (string $r) => $r === 'ok', 'ok'));
    }

    public function test_the_timing_hash_is_made_like_a_real_password_and_matches_nothing(): void
    {
        $hash = Auth::timing_hash();
        $this->assertSame(password_get_info(password_hash('x', PASSWORD_DEFAULT))['algo'], password_get_info($hash)['algo'], 'made as real passwords are');
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT), 'at the cost real passwords have, so it takes as long');
        $this->assertSame($hash, Auth::timing_hash(), 'made once');
        foreach (['', 'password', 'admin', bin2hex(random_bytes(8))] as $guess) {
            $this->assertFalse(password_verify($guess, $hash));
        }
    }
}

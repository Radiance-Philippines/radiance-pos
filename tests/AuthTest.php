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
        ]);
    }

    protected function setUp(): void
    {
        AppConfig::set_all(['application_status' => '1', 'gcaptcha_enable' => '0']);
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

    public function test_md5_password_is_upgraded_to_bcrypt_as_ospos_does(): void
    {
        $db = $this->db();
        $this->assertSame([Auth::OK, 7], Auth::attempt($db, 'old', 'legacy'));
        $this->assertCount(1, $db->updates);
        [$table, $row, $params] = $db->updates[0];
        $this->assertSame('employees', $table);
        $this->assertSame(2, $row['hash_version']);
        $this->assertTrue(password_verify('legacy', $row['password']));
        $this->assertSame(['id' => 7], $params);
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
        AppConfig::set_all(['application_status' => '1', 'gcaptcha_enable' => '1']);
        $db = $this->db();
        $this->assertSame([Auth::BAD_CAPTCHA, 0], Auth::attempt($db, 'cashier', 'secret', fn () => false, 'x'));
        $this->assertSame(0, $db->reads, 'the employee is not even looked up when reCAPTCHA fails');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'cashier', 'secret', fn (string $r) => $r === 'ok', 'ok'));
    }
}

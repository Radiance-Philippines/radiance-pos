<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Auth;

/*
 * The subscription kill switch (C-051, C-115, Q17), as RadOSPOS Login::login_check has it: while app_config
 * application_status is not 1 nobody signs in with a password (RadOSPOS let the username "super" in; since #124 Radiance
 * support signs in only with its pass from the admin, modules/sso, which the switch never stops); everyone gets "Please
 * pay your subscription to continue using POS!" (in the employee's language here, Q17), and the switch is checked before
 * the password and the reCAPTCHA. It is a sign-in rule only: a signed-in employee keeps working and the Radiance Store
 * bridge stays open.
 */
require_once __DIR__ . '/../modules/radiance_sync/Sync_auth.php';

/** The employees table as an array (core/Auth reads one row by username) */
final class KillSwitchEmployeesDb
{
    public int $reads = 0;

    public function __construct(private array $rows)
    {
    }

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
        return 1;
    }
}

final class KillSwitchTest extends TestCase
{
    private static ?string $hash = null;

    private function db(): KillSwitchEmployeesDb
    {
        self::$hash ??= password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

        return new KillSwitchEmployeesDb([
            ['person_id' => 1, 'username' => 'super', 'password' => self::$hash, 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 2, 'username' => 'admin', 'password' => self::$hash, 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 5, 'username' => 'boss', 'password' => self::$hash, 'hash_version' => '2', 'deleted' => 0],
        ]);
    }

    private static function subscription(?string $status, array $more = []): void
    {
        AppConfig::set_all(($status === null ? [] : ['application_status' => $status]) + $more + ['gcaptcha_enable' => '0']);
    }

    public function test_unpaid_nobody_signs_in_with_a_password(): void
    {
        self::subscription('0');
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'admin', 'secret'));
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'boss', 'secret'));
        // #124: super is answered as anyone (no password sign-in at all; Radiance gets in with its pass)
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'super', 'secret'));
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'super', 'wrong'));
    }

    public function test_the_switch_comes_before_the_password_and_the_recaptcha(): void
    {
        self::subscription('0', ['gcaptcha_enable' => '1']);
        $db = $this->db();
        $asked = false;
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'admin', 'wrong', function () use (&$asked): bool {
            $asked = true;

            return true;
        }));
        $this->assertSame(0, $db->reads, 'no employee row read');
        $this->assertFalse($asked, 'reCAPTCHA not asked');
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'nobody', 'x'), 'an unknown name gets the same message');
    }

    public function test_what_counts_as_paid_is_radospos_loose_1(): void
    {
        // RadOSPOS: Appconfig->get('application_status') != 1, PHP's loose comparison
        foreach (['1', '1.0', ' 1', '01'] as $paid) {
            self::subscription($paid);
            $this->assertSame([Auth::OK, 2], Auth::attempt($this->db(), 'admin', 'secret'), "'$paid'");
        }
        foreach (['0', '', '2', 'true', 'on', '-1'] as $unpaid) {
            self::subscription($unpaid);
            $this->assertSame([Auth::UNPAID, 0], Auth::attempt($this->db(), 'admin', 'secret'), "'$unpaid'");
        }
    }

    public function test_a_shop_without_the_setting_is_not_blocked(): void
    {
        // radiance-pos (core/Auth) reads a missing application_status as 1. RadOSPOS's Appconfig->get() returns '' for
        // a missing row, and '' != 1 blocks everyone but super: every shop has the row (database/master.sql), so the two
        // only part on a shop whose row was deleted. Reported for the owner; core/Auth.php is outside this change.
        self::subscription(null);
        $this->assertSame([Auth::OK, 2], Auth::attempt($this->db(), 'admin', 'secret'));
    }

    public function test_no_password_bypasses_the_switch(): void
    {
        // C-115 is gone with #124: no username gets past the switch with a password, person 1 or "super"
        self::subscription('0');
        $db = new KillSwitchEmployeesDb([
            ['person_id' => 1, 'username' => 'owner', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 9, 'username' => 'super', 'password' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => '2', 'deleted' => 0],
        ]);
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'owner', 'secret'));
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'super', 'secret'), 'answered as anyone');
    }

    public function test_the_message_follows_the_language(): void
    {
        $read = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_radiance_lang.php';

            return $lang;
        };
        $this->assertSame('Please pay your subscription to continue using POS!', $read('en-US')['rpos_radiance_unpaid'], 'RadOSPOS Login.php word for word');
        $this->assertSame('Pakibayaran ang subscription para magamit ulit ang POS!', $read('tl-PH')['rpos_radiance_unpaid']);
        $guard = (string) file_get_contents(__DIR__ . '/../modules/guard/Guard.php');
        $this->assertStringContainsString("'rpos_radiance']", $guard, 'the guard loads the wording on every request, the sign-in page included');
    }

    public function test_it_closes_nothing_but_signing_in(): void
    {
        // the guard never looks at application_status: a signed-in employee keeps working, as in RadOSPOS
        $code = '';
        foreach (token_get_all((string) file_get_contents(__DIR__ . '/../modules/guard/Guard.php')) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $code .= is_array($token) ? $token[1] : $token;
            }
        }
        $this->assertStringNotContainsString('application_status', $code);
        // and the bridge answers whatever the subscription says
        self::subscription('0');
        $ts = 1800000000;
        $nonce = '00112233445566778899aabbccddeeff';
        $secret = str_repeat('k', 32);
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/pgt/radiance_sync/manifest', 'HTTPS' => 'on', 'HTTP_X_RADIANCE_TIMESTAMP' => (string) $ts, 'HTTP_X_RADIANCE_NONCE' => $nonce, 'HTTP_X_RADIANCE_SIGNATURE' => Sync_auth::sign($secret, 'GET', '/pgt/radiance_sync/manifest', (string) $ts, $nonce)];
        $this->assertTrue(Sync_auth::check(['RADIANCE_SYNC_ENABLED' => 'true', 'RADIANCE_SYNC_SECRET' => $secret], $server, '', $ts)['ok']);
    }
}

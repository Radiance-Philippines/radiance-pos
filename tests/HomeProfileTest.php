<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/home's Profile dialog (Home_profile: RadOSPOS Home::language and Home::save at release 8281262) and the
 * employee's own language on every page (modules/guard Guard::language_code, C-099), on the people test shop.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/home/lib/Home_profile.php';
if (!class_exists('Trongate')) {
    require_once __DIR__ . '/../engine/Trongate.php';
}
require_once __DIR__ . '/../modules/guard/Guard.php';

final class HomeProfileTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('home_profile');
        \Radiance\AppConfig::set_all(['language_code' => 'en-US', 'language' => 'english']);
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    private static function folder(string $code): bool
    {
        return is_dir(__DIR__ . '/../language/' . $code);
    }

    public function testTheSwitchOffersEnglishAndTaglishOnly(): void
    {
        $this->assertSame(['en-US:english' => 'English', 'tl-PH:talong' => 'Taglish'], Home_profile::languages(self::folder(...)));
        $this->assertSame(['en-US:english' => 'English'], Home_profile::languages(static fn (string $c): bool => $c === 'en-US'));
    }

    public function testTheShopsOwnLanguageIsStoredAsSystemLanguage(): void
    {
        // the shop is English: choosing English is "System Language" (blank), Taglish is the person's own
        $this->assertSame(['language_code' => '', 'language' => ''], Home_profile::language_columns('en-US:english', 'en-US', self::folder(...)));
        $this->assertSame(['language_code' => 'tl-PH', 'language' => 'talong'], Home_profile::language_columns('tl-PH:talong', 'en-US', self::folder(...)));
        // a Taglish shop: the other way round
        $this->assertSame(['language_code' => '', 'language' => ''], Home_profile::language_columns('tl-PH:talong', 'tl-PH', self::folder(...)));
        $this->assertSame(['language_code' => 'en-US', 'language' => 'english'], Home_profile::language_columns('en-US:english', 'tl-PH', self::folder(...)));
        // no shop language at all counts as English (DEFAULT_LANGUAGE_CODE)
        $this->assertSame(['language_code' => '', 'language' => ''], Home_profile::language_columns('en-US:english', '', self::folder(...)));
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['', 'fr-FR:french', 'tl-PH', 'tl-PH:english', 'en-US:english:x', '../../etc:passwd'] as $choice) {
            $this->assertNull(Home_profile::language_columns($choice, 'en-US', self::folder(...)), $choice);
        }
        $this->assertNull(Home_profile::language_columns('tl-PH:talong', 'en-US', static fn (string $c): bool => $c === 'en-US'));
    }

    public function testPasswordRulesInRadosposOrder(): void
    {
        $right = static fn (string $current): bool => $current === 'old-secret-1';
        $post = static fn (array $p): array => $p + ['current_password' => 'old-secret-1', 'password' => 'new-secret-1', 'repeat_password' => 'new-secret-1'];

        $this->assertNull(Home_profile::password_problem($post([]), $right));
        $this->assertSame(['current_password', 'employees_current_password_invalid', []], Home_profile::password_problem($post(['current_password' => '']), $right));
        $this->assertSame(['current_password', 'employees_current_password_invalid', []], Home_profile::password_problem($post(['current_password' => 'wrong', 'password' => 'x']), $right));
        $this->assertSame(['password', 'employees_password_minlength', []], Home_profile::password_problem($post(['password' => '1234567', 'repeat_password' => '1234567']), $right));
        $this->assertNull(Home_profile::password_problem($post(['password' => '12345678', 'repeat_password' => '12345678']), $right));
        // bytes, as RadOSPOS's strlen: 72 bytes pass, 73 do not (bcrypt reads only 72)
        $this->assertNull(Home_profile::password_problem($post(['password' => str_repeat('a', 72), 'repeat_password' => str_repeat('a', 72)]), $right));
        $this->assertSame(['password', 'rpos_people_password_too_long', ['72']], Home_profile::password_problem($post(['password' => str_repeat('a', 73), 'repeat_password' => str_repeat('a', 73)]), $right));
        $this->assertSame(['password', 'rpos_people_password_too_long', ['72']], Home_profile::password_problem($post(['password' => str_repeat('ñ', 37), 'repeat_password' => str_repeat('ñ', 37)]), $right));
        $this->assertSame(['repeat_password', 'employees_password_must_match', []], Home_profile::password_problem($post(['repeat_password' => 'new-secret-2']), $right));
        // RadOSPOS checks the repeat only when it is sent
        $only = $post([]);
        unset($only['repeat_password']);
        $this->assertNull(Home_profile::password_problem($only, $right));
        $this->assertSame(['password', 'employees_password_not_must_match', []], Home_profile::password_problem($post(['password' => 'old-secret-1', 'repeat_password' => 'old-secret-1']), $right));
        // an array where a text belongs is empty, never a warning
        $this->assertSame(['current_password', 'employees_current_password_invalid', []], Home_profile::password_problem(['current_password' => ['x'], 'password' => 'new-secret-1'], $right));
    }

    public function testTheNewPasswordIsBcryptHashVersion2(): void
    {
        $columns = Home_profile::password_columns('new-secret-1');
        $this->assertSame(2, $columns['hash_version']);
        $this->assertTrue(password_verify('new-secret-1', $columns['password']));
        $this->assertSame(PASSWORD_BCRYPT, password_get_info($columns['password'])['algo']);
        $this->db->update('employees', $columns, 'person_id = :id AND deleted = 0', ['id' => 4]);
        $row = $this->db->row('SELECT password, hash_version FROM {employees} WHERE person_id = 4');
        $this->assertTrue(password_verify('new-secret-1', $row['password']));
        $this->assertSame(2, $row['hash_version']);
        // nobody else's password moved
        $this->assertTrue(password_verify('secret-password', (string) $this->db->value('SELECT password FROM {employees} WHERE person_id = 3')));
    }

    public function testTheEmployeesOwnLanguageAppliesOnEveryPage(): void
    {
        $this->assertSame('en-US', Guard::language_code($this->db, 0));    // signed out: the shop's
        $this->assertSame('en-US', Guard::language_code($this->db, 4));    // System Language: the shop's
        $this->db->update('employees', ['language_code' => 'tl-PH', 'language' => 'talong'], 'person_id = 4');
        $this->assertSame('tl-PH', Guard::language_code($this->db, 4));
        $this->assertSame('en-US', Guard::language_code($this->db, 3));    // only that employee
        \Radiance\AppConfig::set_all(['language_code' => 'tl-PH']);
        $this->assertSame('tl-PH', Guard::language_code($this->db, 3));    // the shop's Taglish
        \Radiance\AppConfig::set_all(['language_code' => '']);
        $this->assertSame('en-US', Guard::language_code($this->db, 3));    // no shop language: English
        // a deleted employee follows the shop; a language without a folder falls back to English (Lang::use, C-098)
        $this->db->update('employees', ['deleted' => 1], 'person_id = 4');
        $this->assertSame('en-US', Guard::language_code($this->db, 4));
        $this->db->update('employees', ['deleted' => 0, 'language_code' => 'xx-XX'], 'person_id = 4');
        \Radiance\Lang::use(Guard::language_code($this->db, 4));
        $this->assertSame('en-US', \Radiance\Lang::code());
        \Radiance\Lang::use('tl-PH');
        $this->assertSame('tl-PH', \Radiance\Lang::code());
        \Radiance\Lang::use('en-US');
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Google;
use Radiance\GoogleLinks;
use Radiance\Sync\Triggers;

/*
 * core/GoogleLinks on a shop file (migrations/0048; radiance-pos-apps docs/GOOGLE-SIGNIN.md §1, §7, §8.3): one open link
 * per Google account and per person (the shop's shared Gmail can't become everyone's key), unlinked by the person, by
 * an owner, or with the employee, never deleted and its email masked then; the device tokens a Google sign-in gave end
 * with it, the others stay; a session signed in with Google ends with its link or the shop's switch; a password set
 * again through Google ends the person's other sessions and device tokens, and tells them and whoever holds Employees.
 * The activity lines never carry a whole email.
 */
require_once __DIR__ . '/fixtures/google_fake.php';

final class GoogleLinksTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-google-links-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('googlelinks', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents(__DIR__ . '/../migrations/0041_device_sync.sql'))));
        foreach (['0046_passkeys.sql', '0048_google_signin.sql'] as $migration) {
            $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $migration)));
        }
        $person = static fn (string $first, string $last): array => ['first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([[1, 'Radiance', 'Support', 'super'], [2, 'Olivia', 'Owner', 'olivia'], [3, 'Carla', 'Cruz', 'carla'], [4, 'Rose', 'Manager', 'rose']] as [$id, $first, $last, $user]) {
            $db->insert('people', ['person_id' => $id] + $person($first, $last));
            $db->insert('employees', ['person_id' => $id, 'username' => $user, 'password' => password_hash($user . '-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'deleted' => 0]);
        }
        foreach (['employees', 'sales'] as $module) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => 1, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
        }
        // the owner and Radiance support hold Employees; Carla and Rose sell
        foreach ([[1, 'employees'], [2, 'employees'], [3, 'sales'], [4, 'sales']] as [$id, $grant]) {
            $db->insert('grants', ['permission_id' => $grant, 'person_id' => $id, 'menu_group' => 'home']);
        }
        $db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at) VALUES (7, 'k', 'u', '2026-11-10 09:00:00')");
        AppConfig::set_all([Google::SWITCH => '1', 'company' => 'Test Pharmacy']);
        Google::use_config(rpos_test_google_keys());
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        Google::forget();
        $this->db = null;
        @unlink($this->file);
    }

    private function activity(string $action): array
    {
        return array_column($this->db->select('SELECT summary FROM {rpos_activity} WHERE action = :a ORDER BY activity_id', ['a' => $action]), 'summary');
    }

    public function test_one_open_link_per_account_and_per_person(): void
    {
        $at = '2026-11-10 09:00:00';
        $this->assertTrue(GoogleLinks::ready($this->db));
        $first = GoogleLinks::link($this->db, 3, 'sub-carla', 'Carla.Cruz@Gmail.com', 'web', $at);
        $this->assertTrue($first['ok']);
        $this->assertSame(['ok' => true, 'link_id' => $first['link_id']], GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', $at), 'her own again: the same link');
        $this->assertSame(['ok' => false, 'error' => 'taken'], GoogleLinks::link($this->db, 4, 'sub-carla', 'carla.cruz@gmail.com', 'web', $at), 'the shop\'s shared Gmail is no one else\'s key');
        $this->assertSame(['ok' => false, 'error' => 'has'], GoogleLinks::link($this->db, 3, 'sub-other', 'carla.other@gmail.com', 'web', $at), 'one at a time');
        $link = GoogleLinks::of($this->db, 3);
        $this->assertSame(['carla.cruz@gmail.com', 'web', $at, null], [$link['email'], $link['via'], $link['linked_at'], $link['last_used_at']]);
        $this->assertSame(3, GoogleLinks::by_sub($this->db, 'sub-carla')['person_id']);
        $this->assertSame(['carla · ca•••@gmail.com · web'], $this->activity('google.linked'), 'masked in the log, never the whole email');
        GoogleLinks::used($this->db, $first['link_id'], 'carla.new@gmail.com', '2026-11-10 10:00:00');
        $this->assertSame(['carla.new@gmail.com', '2026-11-10 10:00:00'], [GoogleLinks::of($this->db, 3)['email'], GoogleLinks::of($this->db, 3)['last_used_at']], 'Google said the email changed');
        $this->expectException(InvalidArgumentException::class);
        GoogleLinks::link($this->db, 3, 's', 'e@x.com', 'ios', $at);
    }

    public function test_unlinked_by_the_person_an_owner_or_with_the_employee_never_deleted(): void
    {
        $at = '2026-11-10 09:00:00';
        $carla = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', $at)['link_id'];
        // her tokens on a device: one a Google sign-in gave, one her password gave
        $this->db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at, method) VALUES (7, 3, 'h1', 1, 9999999999, 'google')");
        $this->db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at, method) VALUES (8, 3, 'h2', 1, 9999999999, 'password')");
        $this->assertTrue(GoogleLinks::unlink($this->db, 3, 2, 'owner', '2026-11-10 11:00:00'));
        $this->assertFalse(GoogleLinks::unlink($this->db, 3, 2, 'owner', '2026-11-10 11:00:00'), 'gone already');
        $row = $this->db->row('SELECT * FROM {rpos_person_google} WHERE link_id = :l', ['l' => $carla]);
        $this->assertSame(['2026-11-10 11:00:00', 2, 'owner', 'ca•••@gmail.com', 'sub-carla'], [$row['removed_at'], (int) $row['removed_by'], $row['removed_why'], $row['email'], $row['sub']], 'kept, the email masked, the sub for the audit trail');
        $this->assertNull(GoogleLinks::of($this->db, 3));
        $this->assertNull(GoogleLinks::by_sub($this->db, 'sub-carla'));
        $revoked = $this->db->select('SELECT device_id, revoked_at FROM {rpos_device_people} WHERE person_id = 3 ORDER BY device_id');
        $this->assertNotNull($revoked[0]['revoked_at'], 'the Google-made token ends');
        $this->assertNull($revoked[1]['revoked_at'], 'the password\'s stays');
        $this->assertSame(['carla · by olivia'], $this->activity('google.unlinked'));
        // linked again later: a new link
        $again = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', $at);
        $this->assertTrue($again['ok']);
        $this->assertNotSame($carla, $again['link_id']);
        $this->assertTrue(GoogleLinks::unlink($this->db, 3, 3, 'self', '2026-11-10 12:00:00'));
        GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', $at);
        $this->assertTrue(GoogleLinks::unlink($this->db, 3, 0, 'person_removed', '2026-11-10 13:00:00'));
        $this->assertSame(['carla · by olivia', 'carla · by themselves', 'carla · person removed'], $this->activity('google.unlinked'));
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_person_google} WHERE person_id = 3'), 'never deleted');
    }

    public function test_a_google_session_ends_with_its_link_or_the_switch(): void
    {
        $link = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', '2026-11-10 09:00:00')['link_id'];
        $session = ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => time(), GoogleLinks::SESSION => $link];
        $this->assertSame('none', GoogleLinks::check_session($this->db, []));
        $this->assertSame('ok', GoogleLinks::check_session($this->db, $session));
        $this->assertSame('ok', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => time()]), 'a password session');
        $this->assertSame('unlinked', GoogleLinks::check_session($this->db, ['rpos_person_id' => 4] + $session), 'another person\'s link');
        AppConfig::set_all([Google::SWITCH => '0']);
        $this->assertSame('off', GoogleLinks::check_session($this->db, $session), 'Radiance support turned it off');
        $this->assertSame('ok', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3]), 'a password session goes on');
        AppConfig::set_all([Google::SWITCH => '1']);
        Google::use_config(null);
        $this->assertSame('off', GoogleLinks::check_session($this->db, $session), 'no keys on the server');
        Google::use_config(rpos_test_google_keys());
        GoogleLinks::unlink($this->db, 3, 3, 'self', '2026-11-10 10:00:00');
        $this->assertSame('unlinked', GoogleLinks::check_session($this->db, $session));
        // Radiance support's sessions and an access key's are never these
        $this->assertSame('ok', GoogleLinks::check_session($this->db, $session + [\Radiance\Support::VIEW_SELF => 1]));
        $this->assertSame('ok', GoogleLinks::check_session($this->db, $session + [\Radiance\AccessKey::SESSION => 'key-1']));
        // Aikido (fail open): a link that can't be read ends a Google session; a password session goes on
        $relinked = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', '2026-11-10 11:00:00')['link_id'];
        $this->db->pdo()->exec('ALTER TABLE ' . \Db::table('rpos_person_google') . ' RENAME TO unreadable');
        $this->assertSame('off', GoogleLinks::check_session($this->db, [GoogleLinks::SESSION => $relinked] + $session));
        $this->assertSame('ok', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => time()]));
    }

    public function test_a_password_set_again_through_google_ends_the_other_sign_ins_and_is_told(): void
    {
        $link = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', '2026-11-10 09:00:00')['link_id'];
        $this->db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at, method) VALUES (7, 3, 'h1', 1, 9999999999, 'password')");
        $now = time();
        $before = ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => $now - 120];
        $this->assertSame('ok', GoogleLinks::check_session($this->db, $before));
        GoogleLinks::reset_password($this->db, 3, $link, 'a-new-password-1', $now);
        $row = $this->db->row('SELECT password, hash_version FROM {employees} WHERE person_id = 3');
        $this->assertTrue(password_verify('a-new-password-1', (string) $row['password']));
        $this->assertSame(2, (int) $row['hash_version']);
        $this->assertSame($now, GoogleLinks::sessions_after($this->db, 3));
        $this->assertSame('reset', GoogleLinks::check_session($this->db, $before), 'a session from before ends');
        $this->assertSame('reset', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3]), 'one that never said when it began, too');
        $this->assertSame('reset', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => $now]), 'one from the same second, too');
        $this->assertSame('ok', GoogleLinks::check_session($this->db, ['rpos_person_id' => 3, GoogleLinks::SIGNED_IN_AT => $now + 1, GoogleLinks::SESSION => $link]), 'the one the new password signs in goes on');
        $this->assertSame('ok', GoogleLinks::check_session($this->db, ['rpos_person_id' => 4, GoogleLinks::SIGNED_IN_AT => 0]), 'nobody else\'s');
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM {rpos_device_people} WHERE person_id = 3'), 'her device tokens end (Passkeys::password_changed)');
        $this->assertSame(['carla · after a Google sign-in (link ' . $link . ')'], $this->activity('google.password_reset'));
        $this->assertSame([3, 2], GoogleLinks::told_of_reset($this->db, 3), 'she and the owner; never Radiance support');
    }

    /** Aikido: a reset whose link was removed while its form was open sets nothing */
    public function test_a_password_is_not_set_again_through_a_link_removed_meanwhile(): void
    {
        $link = GoogleLinks::link($this->db, 3, 'sub-carla', 'carla.cruz@gmail.com', 'web', '2026-11-10 09:00:00')['link_id'];
        $before = $this->db->value('SELECT password FROM {employees} WHERE person_id = 3');
        GoogleLinks::unlink($this->db, 3, 2, 'owner', '2026-11-10 09:05:00');
        try {
            GoogleLinks::reset_password($this->db, 3, $link, 'a-new-password-1', time());
            $this->fail('the password was set');
        } catch (\Radiance\GoogleLinkGone) {
        }
        $this->assertSame($before, $this->db->value('SELECT password FROM {employees} WHERE person_id = 3'));
        $this->assertNull(GoogleLinks::sessions_after($this->db, 3));
        $this->assertSame([], $this->activity('google.password_reset'));
    }
}

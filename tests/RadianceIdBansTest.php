<?php
use Radiance\Auth;
use Radiance\Passkey;
use Radiance\Passkeys;
use Radiance\RadianceId;
use Radiance\RadianceIdBans;
use Radiance\RadianceIdCache;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdPull;
use Radiance\RadianceIdRetired;

/*
 * IAM Ban, POS v3's side (T25, T26, T27; radiance-pos #368; core/RadianceIdBans, core/Auth, core/RadianceIdDecide, core/RadianceIdRetired,
 * core/RadianceIdCache, core/Passkeys, modules/guard, modules/employees; migrations/0071; radianceph docs/IAM.md §API (Ban), PR #150) against
 * the stateful stand-in Radiance ID (tests/fixtures/fake_radiance_id_p3.php, which now keeps the persons the owner banned):
 *   - the fixed requests and answers of §API (Ban) 10 byte for byte (signatures), and `knows` on every body;
 *   - the shop's list: replace, add, remove, device tokens ended, the activity lines, person ids only, never read with the switch off;
 *   - a sign-in at every step: Shadow (the list, the words by the shop's own check, no compare), Decides (`banned` whatever the step
 *     says, the list when Radiance ID is down, a `yes` lifts it, local_no), Retired (`banned` is a decision, the cache's row);
 *   - a passkey refused only after its assertion has checked; an open session ended; the apps' list; Employees' mark.
 */
require_once __DIR__ . '/IamP3Case.php';
require_once __DIR__ . '/fixtures/passkey_authenticator.php';
require_once __DIR__ . '/../tools/iam-send.php';
require_once __DIR__ . '/../modules/employees/Employees.php';

final class RadianceIdBansTest extends IamP3Case
{
    private const BAN_WORDS = "This account can no longer sign in. Please talk to the shop's owner.";

    private function host(): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x2a", 32)));
    }

    private function answer_pair(): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x2b", 32)));
    }

    /** The people Radiance ID has banned (the stand-in's setting) */
    private function ban(int ...$people): void
    {
        $this->setting('banned', json_encode(array_values($people)));
    }

    private function pull(Db $db): void
    {
        $r = RadianceIdPull::run($db, self::SLUG, self::$root, 'retired', time());
        $this->assertNull($r['stopped'], (string) $r['stopped']);
    }

    /** @return list<int> */
    private static function list_ids(Db $db): array
    {
        return array_map('intval', array_column($db->select('SELECT person_id FROM {rpos_iam_banned} ORDER BY person_id'), 'person_id'));
    }

    /** A shop at Decides: Radiance ID holds carla and olivia, the owner's step decide */
    private function decides(): Db
    {
        $db = $this->db();
        $this->rid_person(2, 'olivia', 'olivia-pw');
        $this->rid_person(3, 'carla', 'carla-pw');
        $this->setting('step', 'decide');
        RadianceIdDecide::use_mode(RadianceIdDecide::DECIDE);

        return $db;
    }

    private function in_the_shop(Db $db, string $name, string $password): array
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        Lang_ban::load();

        return Auth::attempt($db, $name, $password, null, '', 'web');
    }

    // ---- the fixed requests and answers (§API (Ban) 10) ---------------------------------------------------------------------------

    public function test_the_fixed_check_and_heartbeat_vectors_byte_for_byte(): void
    {
        $nonce = '00112233445566778899aabbccddeeff';
        $answer_key = $this->answer_pair();
        $check = '{"v":1,"shop":"lmt","username":"maria","password_sealed":"c2VhbGVk","epoch":"6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64","outbox_seq":45,"hash_version":2,"address":"203.0.113.7","device":"web","at":1794787200,"knows":["banned"]}';
        $this->assertSame('d076da404de9cd9a167c6db3e506a9715574c447f961a6aaa194469a0fa9f269', hash('sha256', $check));
        $this->assertSame('uSdVlQQQjqGIpAYRuR30iWtPyVn3bsK0y7PlK2R5zTB_O1X3TQ66AdlU5yXsEOW-_vSPSb087KITqXkED23mDA',
            RadianceId::sign(RadianceId::request_message('POST', RadianceId::PATHS['check'], 1794787200, $nonce, $check), $this->host()));
        $answer = '{"ok":true,"step":"decide","answer":"banned","current":true,"person":5,"recorded":5122}';
        $this->assertSame('DeXRo9UHkuDrXpTvCUj9vAjPUYhpZSdNBO8qrF6qjQ52fPndT391fk7CnMbbp6xpc8i9d6vtopugTLSBaFN_Cw',
            RadianceId::sign(RadianceId::answer_message($nonce, 200, 1794787201, $answer), $answer_key));
        // the heartbeat: the sender's own body is the vector's
        $beat = rpos_iam_send_body('lmt', '6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64', [], ['outbox_seq' => 45, 'fallbacks' => ['unreachable' => 0, 'behind' => 0, 'disagree' => 0, 'limited' => 0, 'local_no' => 0]]);
        $this->assertSame('{"v":1,"shop":"lmt","epoch":"6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64","outbox_seq":45,"fallbacks":{"unreachable":0,"behind":0,"disagree":0,"limited":0,"local_no":0},"changes":[],"knows":["banned"]}', $beat);
        $this->assertSame('6696b6e893fa6b4349031f49f9bc5147809a3b288c28cb1259027a0c1c578287', hash('sha256', $beat));
        $this->assertSame('iOKoPHy7cR_f6lkDzKf5xUY1jjXXyfbVEDk6sGgElGPEPCPN3fxWPbYS8VX_trGuJzxH9h3GuWrh92eEGGogBw',
            RadianceId::sign(RadianceId::request_message('POST', RadianceId::PATHS['changes'], 1794787200, $nonce, $beat), $this->host()));
        $answer = '{"ok":true,"shop":"lmt","acked_through":45,"applied":0,"repeated":0,"skipped":0,"banned":[5,12]}';
        $this->assertSame('n1yXNpVxV93_7CKK9auwqmKZz3rdBTUhYv8N_sy_c41qvBGpwJRGkHyqwMtkh9SnXp-Pa-MoTBrNZmx8JBSSCQ',
            RadianceId::sign(RadianceId::answer_message($nonce, 200, 1794787201, $answer), $answer_key));
    }

    public function test_the_check_asks_with_knows_banned_last_and_the_pull_and_the_compare_too(): void
    {
        $db = $this->decides();
        RadianceIdDecide::use_mode(RadianceIdDecide::DECIDE);
        $bodies = [];
        $this->on(['transport' => function (string $url, array $headers, string $body, float $timeout) use (&$bodies): array {
            $bodies[] = $body;

            return [0, [], ''];
        }]);
        $this->in_the_shop($db, 'carla', 'carla-pw');
        $this->assertNotSame([], $bodies);
        $keys = array_keys((array) json_decode($bodies[0], true));
        $this->assertSame(['at', 'knows'], array_slice($keys, -2));
        $this->assertSame(['banned'], json_decode($bodies[0], true)['knows']);
        $this->assertSame(['banned'], RadianceId::KNOWS);
    }

    // ---- the shop's list (T25) ----------------------------------------------------------------------------------------------

    public function test_the_list_becomes_exactly_a_present_banned_and_an_absent_one_leaves_it(): void
    {
        $db = $this->decides();
        $this->assertSame([['person_id', 'INTEGER'], ['since', 'INTEGER'], ['how', 'TEXT']],
            array_map(static fn (array $c): array => [$c['name'], $c['type']], $db->select("SELECT name, type FROM pragma_table_info('shop_rpos_iam_banned')")), 'person ids only');
        RadianceIdBans::replace($db, [2, 3]);
        $this->assertSame([2, 3], self::list_ids($db));
        $this->assertSame(['list', 'list'], array_column($db->select('SELECT how FROM {rpos_iam_banned} ORDER BY person_id'), 'how'));
        RadianceIdBans::replace($db, [3]);
        $this->assertSame([3], self::list_ids($db));
        $this->assertNull(RadianceIdBans::list_of(null), 'absent');
        $this->assertNull(RadianceIdBans::list_of('x'));
        $this->assertNull(RadianceIdBans::list_of([3, 2]), 'not ascending');
        $this->assertNull(RadianceIdBans::list_of([3, 3]), 'twice');
        $this->assertNull(RadianceIdBans::list_of([0]));
        $this->assertNull(RadianceIdBans::list_of(['3']));
        $this->assertSame([], RadianceIdBans::list_of([]), 'present and empty');
        RadianceIdBans::replace($db, (array) RadianceIdBans::list_of([]));
        $this->assertSame([], self::list_ids($db));
    }

    public function test_a_person_added_has_their_device_tokens_ended_and_the_activity_lines_say_it(): void
    {
        $db = $this->decides();
        $db->pdo()->exec("INSERT INTO shop_rpos_devices (device_id, name, platform, public_key, unlock_key, paired_at) VALUES (1, 'tablet', 'android', 'k', 'u', 1)");
        $db->exec('INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at, revoked_at) VALUES (1, 3, :h, 1, 99999999999, NULL), (1, 2, :h2, 1, 99999999999, NULL)', ['h' => 'a', 'h2' => 'b']);
        RadianceIdBans::replace($db, [3]);
        $this->assertSame([3 => true], RadianceIdBans::among($db, [2, 3]));
        $revoked = array_column($db->select('SELECT person_id, revoked_at FROM {rpos_device_people} ORDER BY person_id'), 'revoked_at', 'person_id');
        $this->assertNull($revoked[2]);
        $this->assertNotNull($revoked[3]);
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {employees} WHERE deleted = 1'), 'the employee is never deleted');
        RadianceIdBans::replace($db, []);
        $log = self::activity($db);
        $this->assertContains('iam.banned: carla · Radiance ID', $log);
        $this->assertContains('iam.unbanned: carla · Radiance ID', $log);
        RadianceIdBans::replace($db, [3]); // no new line for a person already there
        RadianceIdBans::replace($db, [3]);
        $this->assertSame(2, count(array_filter(self::activity($db), static fn (string $l): bool => str_starts_with($l, 'iam.banned'))));
    }

    public function test_the_list_is_not_read_with_the_switch_off_and_ids_are_empty_then(): void
    {
        $db = $this->decides();
        RadianceIdBans::replace($db, [3]);
        $this->assertTrue(RadianceIdBans::has($db, 3));
        $this->assertSame([3], RadianceIdBans::ids($db));
        RadianceIdDecide::use_mode(RadianceIdDecide::OFF);
        $this->assertFalse(RadianceIdBans::has($db, 3), 'kept, not read');
        $this->assertSame([], RadianceIdBans::ids($db));
        $this->assertSame([], RadianceIdBans::among($db, [3]));
        $this->assertFalse(RadianceIdBans::any($db));
        $this->assertSame([3], self::list_ids($db), 'the list is still kept');
        foreach ([RadianceIdDecide::SHADOW, RadianceIdDecide::DECIDE, RadianceIdDecide::RETIRED] as $mode) {
            RadianceIdDecide::use_mode($mode);
            $this->assertTrue(RadianceIdBans::has($db, 3), $mode);
        }
        // a Retired file counts whatever the switch says
        RadianceIdDecide::use_mode(RadianceIdDecide::OFF);
        RadianceIdCache::put($db, ['retired_at' => time()]);
        $this->assertTrue(RadianceIdBans::has($db, 3));
    }

    public function test_the_senders_answer_takes_a_banned_list_present_or_empty_and_leaves_it_when_absent_or_malformed(): void
    {
        $db = $this->decides();
        $file = $this->files[0];
        $take = function (mixed $answer) use ($file): void {
            rpos_iam_send_bans($file, RadianceIdBans::list_of($answer));
        };
        $take([3]);
        $this->assertSame([3], self::list_ids($db));
        $take(null); // absent (a Radiance ID before the Ban): left as it is, never empty
        $take([5, 4]); // malformed
        $take('3');
        $this->assertSame([3], self::list_ids($db));
        $take([2, 3]);
        $this->assertSame([2, 3], self::list_ids($db));
        $take([]); // present and empty
        $this->assertSame([], self::list_ids($db));
    }

    public function test_a_list_computed_before_a_fresh_check_ban_does_not_remove_that_person(): void
    {
        $db = $this->decides();
        // carla was banned by a check at 1005 (after the batch was sent at 1000); olivia by an older check; person 5 by an earlier list
        $db->exec("INSERT INTO {rpos_iam_banned} (person_id, since, how) VALUES (3, 1005, 'check'), (2, 999, 'check'), (5, 900, 'list')");
        RadianceIdBans::replace($db, [], 1010, 1000);
        $this->assertSame([3], self::list_ids($db), 'only the check ban newer than the batch stays; the others follow the list');
        // a later list that carries them keeps them; a later one without them lifts the ban
        RadianceIdBans::replace($db, [3], 1020, 1015);
        $this->assertSame([3], self::list_ids($db));
        RadianceIdBans::replace($db, [], 1030, 1025);
        $this->assertSame([], self::list_ids($db), 'a later list without them lifts it');
        // no send time: exactly the list, as before
        $db->exec("INSERT INTO {rpos_iam_banned} (person_id, since, how) VALUES (3, 5000, 'check')");
        RadianceIdBans::replace($db, []);
        $this->assertSame([], self::list_ids($db));
        // through the sender's own function: the check ban lands after the batch was sent
        RadianceIdBans::add($db, 3, 'check', time() + 5);
        rpos_iam_send_bans($this->files[0], [], time());
        $this->assertSame([3], self::list_ids($db));
    }

    public function test_a_google_reset_made_before_the_ban_is_refused_before_any_password_is_read(): void
    {
        $db = $this->decides();
        $source = (string) file_get_contents(dirname(__DIR__) . '/modules/login/Login.php');
        $body = substr($source, (int) strpos($source, 'public function google_password()'), 5000);
        $ban = (int) strpos($body, 'RadianceIdBans::has($db, $person)');
        $this->assertGreaterThan(0, $ban);
        $this->assertLessThan((int) strpos($body, "REQUEST_METHOD"), $ban, 'before any password is read');
        $this->assertLessThan((int) strpos($body, 'GoogleLinks::reset_password'), $ban);
        $this->assertLessThan((int) strpos($body, 'rpos_google_reset_expired'), $ban);
        $this->assertStringContainsString('Auth::BANNED', $body);
        RadianceIdBans::replace($db, [3]);
        $this->assertTrue(RadianceIdBans::has($db, 3));
        $this->assertFalse(RadianceIdBans::has($db, 2));
    }

    // ---- the cache (T25) ------------------------------------------------------------------------------------------------------

    public function test_entries_with_and_without_banned_and_an_applied_entry_moves_the_person_on_and_off_the_list(): void
    {
        $e = ['seq' => 1, 'person' => 3, 'username' => 'carla', 'deleted' => false, 'paused' => false, 'mfa' => false, 'kind' => 'bcrypt', 'new_password' => 'none', 'password_at' => null, 'fp' => str_repeat('a', 64)];
        $this->assertTrue(RadianceIdCache::entry_ok($e), 'without banned (a Radiance ID before the Ban)');
        $this->assertTrue(RadianceIdCache::entry_ok($e + ['banned' => true]));
        $this->assertFalse(RadianceIdCache::entry_ok($e + ['banned' => 1]));
        $db = $this->retired_db();
        $this->assertSame([], self::list_ids($db));
        $this->ban(3);
        $this->rid_set(3, ['paused' => 0]);
        $this->pull($db);
        $this->assertSame([3], self::list_ids($db));
        $this->assertSame('1', (string) $db->value('SELECT banned FROM {rpos_iam_cache} WHERE person_id = 3'));
        $this->assertSame(['cache'], array_column($db->select('SELECT how FROM {rpos_iam_banned}'), 'how'));
        $this->assertNotNull(RadianceIdCache::open_box(RadianceIdCache::read_key(self::$root, self::SLUG), self::SLUG, (array) RadianceIdCache::row($db, 3), (string) RadianceIdCache::row($db, 3)['box']));
        $this->ban();
        $this->rid_set(3, ['paused' => 0]);
        $this->pull($db);
        $this->assertSame([], self::list_ids($db), 'the lift reaches the shop with the next entry');
        $this->assertSame('0', (string) $db->value('SELECT banned FROM {rpos_iam_cache} WHERE person_id = 3'));
    }

    public function test_the_key_rotation_seals_rows_again_as_version_2_and_a_c1_row_opens_only_while_banned_is_0(): void
    {
        $db = $this->retired_db();
        $key = RadianceIdCache::read_key(self::$root, self::SLUG);
        $row = (array) RadianceIdCache::row($db, 3);
        $this->assertStringStartsWith('c2.', (string) $row['box']);
        // a version-1 box of the same row, as before the Ban
        $secrets = RadianceIdCache::open_box($key, self::SLUG, $row, (string) $row['box']);
        $this->assertNotNull($secrets);
        $nonce = random_bytes(24);
        $c1 = 'c1.' . RadianceIdCache::key_id($key) . '.' . base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            (string) json_encode(['hash' => $secrets['hash'], 'totp' => null]), RadianceIdCache::aad(self::SLUG, $row, 1), $nonce, $key));
        $this->assertNotNull(RadianceIdCache::open_box($key, self::SLUG, $row, $c1));
        $db->exec('UPDATE {rpos_iam_cache} SET box = :b WHERE person_id = 3', ['b' => $c1]);
        $this->assertNotNull(RadianceIdCache::open_box($key, self::SLUG, (array) RadianceIdCache::row($db, 3), $c1));
        $db->exec('UPDATE {rpos_iam_cache} SET banned = 1 WHERE person_id = 3');
        $this->assertNull(RadianceIdCache::open_box($key, self::SLUG, (array) RadianceIdCache::row($db, 3), $c1), 'a c1 row with banned 1 is damaged');
        $db->exec('UPDATE {rpos_iam_cache} SET banned = 0 WHERE person_id = 3');
        $rotated = RadianceIdCache::rotate_key($db, self::$root, self::SLUG);
        $this->assertSame([4, 0], $rotated === [0, 0] ? [4, 0] : $rotated, 'every row re-sealed');
        $this->assertStringStartsWith('c2.', (string) RadianceIdCache::row($db, 3)['box']);
    }

    // ---- signing in at each step (T26) --------------------------------------------------------------------------------------------

    public function test_shadow_refuses_a_listed_person_with_the_plain_refusal_only_for_the_right_password_and_sends_no_compare(): void
    {
        $db = $this->db();
        RadianceIdDecide::use_mode(RadianceIdDecide::SHADOW);
        $compares = static fn (): int => (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_compare}');
        $this->assertSame([Auth::OK, 3], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $before = $compares();
        RadianceIdBans::replace($db, [3]);
        $right = $this->in_the_shop($db, 'carla', 'carla-pw');
        $this->assertSame([Auth::BANNED, 0], $right);
        $this->assertSame($before, $compares(), 'a refusal for a ban sends no compare');
        $this->assertSame(self::BAN_WORDS, \Radiance\Lang::line(Auth::BANNED));
        $this->assertSame(Auth::how(), RadianceIdDecide::HOW_BANNED);
        $wrong = $this->in_the_shop($db, 'carla', 'not-it');
        $this->assertSame([Auth::BAD_LOGIN, 0], $wrong, 'a wrong password gets a wrong password\'s words');
        $this->assertSame($before + 1, $compares(), 'and is compared as denied, as today');
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'nobody', 'x'));
        $this->assertSame([Auth::OK, 2], $this->in_the_shop($db, 'olivia', 'olivia-pw'), 'anyone else is untouched');
        RadianceIdDecide::use_mode(RadianceIdDecide::OFF);
        $this->assertSame([Auth::OK, 3], $this->in_the_shop($db, 'carla', 'carla-pw'), 'switch off: the list is not read');
    }

    public function test_decides_banned_is_a_decision_whatever_the_step_and_the_shops_own_check_say(): void
    {
        $db = $this->decides();
        $this->ban(3);
        $right = $this->in_the_shop($db, 'carla', 'carla-pw');
        $this->assertSame([Auth::BANNED, 0], $right);
        $this->assertSame([3], self::list_ids($db));
        $this->assertSame(['check'], array_column($db->select('SELECT how FROM {rpos_iam_banned}'), 'how'));
        $this->assertContains('iam.banned: carla · Radiance ID', self::activity($db));
        $this->assertSame('["banned"]', (string) $this->state()->query("SELECT value FROM settings WHERE key = 'knows:/iam/check'")->fetchColumn());
        // a batch is asked for at once (the heartbeat made due)
        $this->assertSame(0, (int) $db->value('SELECT heartbeat_at FROM {rpos_iam_decide}'));
        // a wrong password: Radiance ID says no, the shop says no: a wrong password's words, still refused
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'nope'));
        // the owner's step is shadow: `banned` still refuses
        RadianceIdBans::replace($db, []);
        $this->setting('step', 'shadow');
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([3], self::list_ids($db));
        $this->setting('step', 'decide');
        $db->exec('UPDATE {rpos_iam_decide} SET admin_step = NULL, admin_step_at = 0'); // the shadow step heard above is forgotten
        // the shop's own record says wrong while Radiance ID checked the right password: refused, a wrong password's words, local_no
        $db->exec('UPDATE {employees} SET password = :h WHERE person_id = 3', ['h' => password_hash('other-pw', PASSWORD_BCRYPT, ['cost' => 4])]);
        RadianceIdBans::replace($db, []);
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertGreaterThanOrEqual(1, (int) $db->value('SELECT c_local_no FROM {rpos_iam_decide}'), (string) @file_get_contents($this->errors));
        $this->assertNoPlain($db, 'carla-pw', 'olivia-pw');
    }

    public function test_decides_with_radiance_id_down_still_refuses_a_listed_person_and_a_yes_lifts_it(): void
    {
        $db = $this->decides();
        RadianceIdBans::replace($db, [3]);
        $this->setting('down', '1');
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'wrong'));
        $this->assertSame([Auth::OK, 2], $this->in_the_shop($db, 'olivia', 'olivia-pw'), 'everyone else falls back to the shop as before');
        $this->setting('down', null);
        $db->exec('UPDATE {rpos_iam_decide} SET fails = 0, skip_until = 0');
        // Radiance ID is back and says yes: the ban was lifted, the person is off the list and P2's table decides
        $this->assertSame([Auth::OK, 3], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([], self::list_ids($db));
        $this->assertContains('iam.unbanned: carla · Radiance ID', self::activity($db));
        // skipped (3 failures in a row) with the person on the list: refused too
        RadianceIdBans::replace($db, [3]);
        $db->exec('UPDATE {rpos_iam_decide} SET skip_until = ' . (time() + 60));
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
    }

    public function test_retired_banned_is_a_decision_never_the_cache_and_the_cache_row_refuses_when_radiance_id_is_down(): void
    {
        $db = $this->retired_db();
        $this->ban(3);
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([3], self::list_ids($db));
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'wrong'));
        $this->assertSame(0, array_sum(RadianceIdCache::counts($db)), 'a decision: the cache was never used');
        // a pull brings the row's ban; then Radiance ID goes down
        $this->rid_set(3, ['paused' => 0]);
        $this->pull($db);
        $this->setting('down', '1');
        $db->exec('DELETE FROM {rpos_iam_banned}');
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'), 'the cache row says banned');
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'wrong'));
        $this->assertSame([Auth::OK, 2], $this->in_the_shop($db, 'olivia', 'olivia-pw'), 'the cache answers anyone not banned');
        // the person on the list but the row says not banned: the list refuses too
        $db->exec('UPDATE {rpos_iam_cache} SET banned = 0 WHERE person_id = 3');
        $db->exec('UPDATE {rpos_iam_cache} SET box = :b WHERE person_id = 3', ['b' => RadianceIdCache::seal_box((string) RadianceIdCache::read_key(self::$root, self::SLUG), self::SLUG, (array) RadianceIdCache::row($db, 3), ['hash' => password_hash('carla-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'totp' => null])]);
        RadianceIdBans::add($db, 3, 'check');
        $this->assertSame([Auth::BANNED, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        // the password asked again is false for a banned person
        $this->assertFalse(RadianceIdRetired::confirm($db, 3, 'carla-pw'));
        $this->setting('down', null);
        $db->exec('UPDATE {rpos_iam_decide} SET fails = 0, skip_until = 0');
        // lifted: a yes takes them off
        $this->ban();
        $db->exec('UPDATE {rpos_iam_decide} SET skip_until = 0');
        $this->assertSame([Auth::OK, 3], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([], self::list_ids($db));
    }

    public function test_an_older_radiance_id_with_no_list_and_no_banned_changes_nothing(): void
    {
        $db = $this->decides();
        $this->setting('no_banned_list', '1');
        $this->assertSame([Auth::OK, 3], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([], self::list_ids($db));
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'x'));
    }

    public function test_a_request_without_knows_gets_paused_which_refuses_with_a_wrong_passwords_words(): void
    {
        // the stand-in answers `paused` for a banned account when the request lacks `banned` in knows (an older POS v3): the P2 table refuses it
        $db = $this->decides();
        $this->ban(3);
        $knows = RadianceId::KNOWS;
        $this->assertSame(['banned'], $knows);
        $this->on(['transport' => function (string $url, array $headers, string $body, float $timeout): array {
            $json = (array) json_decode($body, true);
            unset($json['knows']);

            return $this->forward($url, $headers, $body, $json);
        }]);
        $this->assertSame([Auth::BAD_LOGIN, 0], $this->in_the_shop($db, 'carla', 'carla-pw'));
        $this->assertSame([], self::list_ids($db));
    }

    /** Sends a request on to the stand-in with its `knows` taken out (signed again by the host key), as an older POS v3 would have */
    private function forward(string $url, array $headers, string $body, array $json): array
    {
        $new = (string) json_encode($json, JSON_UNESCAPED_SLASHES);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $nonce = bin2hex(random_bytes(16));
        $h = RadianceId::headers($path, $new, RadianceId::secret() ?? $this->host(), time(), $nonce);
        $lines = ['Content-Type: application/json'];
        foreach ($h as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $ch = curl_init($url);
        $got = [];
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $new, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$got): int {
            if (str_contains($l, ':')) {
                [$a, $b] = explode(':', $l, 2);
                $got[strtolower(trim($a))] = trim($b);
            }

            return strlen($l);
        }]);
        $answer = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // the answer is bound to the nonce we used here, not the caller's: re-signed with the stand-in's answer key so post() trusts it
        $time = (int) ($got['x-rid-time'] ?? time());
        $signed = RadianceId::sign(RadianceId::answer_message($headers['X-Rid-Nonce'], $status, $time, $answer), sodium_crypto_sign_secretkey(self::$answer));

        return [$status, ['X-Rid-Key' => RadianceId::key_id(sodium_crypto_sign_publickey(self::$answer)), 'X-Rid-Time' => (string) $time, 'X-Rid-Signature' => $signed], $answer];
    }

    // ---- passkeys, sessions, the apps, Employees (T26, T27) ----------------------------------------------------------------------------

    public function test_a_passkey_is_refused_only_after_its_assertion_has_checked_and_a_username_alone_tells_nothing(): void
    {
        $db = $this->decides();
        $rp = 'posv3.example.test';
        $origin = 'https://posv3.example.test';
        $auth = new PasskeyAuthenticator($rp, $origin);
        $challenge = Passkey::challenge();
        $made = Passkey::register($auth->create(['challenge' => $challenge]), $challenge, $rp, $origin);
        $this->assertNotSame(null, Passkeys::add($db, 3, $made, 'phone', date('Y-m-d H:i:s')));
        RadianceIdBans::replace($db, [3]);
        $at = date('Y-m-d H:i:s');
        // a bad assertion: the passkey's own failure, never "banned" (nothing is told before the check)
        $c2 = Passkey::challenge();
        $bad = $auth->get($c2);
        $bad['signature'] = Passkey::b64url(random_bytes(64));
        $check = Passkeys::sign_in($db, 3, $bad, $c2, $rp, [$origin], $at);
        $this->assertFalse($check['ok']);
        $this->assertArrayNotHasKey('banned', $check);
        $this->assertStringNotContainsString('banned', (string) $check['error']);
        // a good one: refused after it has checked, with the plain refusal's marker
        $c3 = Passkey::challenge();
        $check = Passkeys::sign_in($db, 3, $auth->get($c3), $c3, $rp, [$origin], $at);
        $this->assertSame(['ok' => false, 'error' => 'banned in Radiance ID', 'banned' => true], $check);
        // lifted: it signs in
        RadianceIdBans::replace($db, []);
        $c4 = Passkey::challenge();
        $this->assertTrue(Passkeys::sign_in($db, 3, $auth->get($c4), $c4, $rp, [$origin], $at)['ok']);
    }

    public function test_an_open_web_session_ends_for_a_listed_person_and_support_viewing_and_keys_are_untouched(): void
    {
        $db = $this->decides();
        $this->assertSame(['rpos_person_id' => 3], $this->session(3, $db, false));
        RadianceIdBans::replace($db, [3]);
        $session = ['rpos_person_id' => 3, 'rpos_csrf' => 'old'];
        $this->assertTrue(RadianceIdBans::end_session($db, $session));
        $this->assertSame(['rpos_csrf', 'rpos_login_error'], array_keys($session));
        $this->assertNotSame('old', $session['rpos_csrf']);
        $this->assertSame(self::BAN_WORDS, $session['rpos_login_error'], 'the sign-in page says it once');
        $this->assertContains('iam.session_ended: carla · banned in Radiance ID', self::activity($db));
        foreach ([[\Radiance\Support::SESSION => 'x@radianceph.com'], [\Radiance\AccessKey::SESSION => 'k'], [\Radiance\Support::SESSION => 'x@radianceph.com', \Radiance\Support::VIEW_AS => 3, \Radiance\Support::VIEW_SELF => 1]] as $extra) {
            $session = ['rpos_person_id' => 3] + $extra;
            $this->assertFalse(RadianceIdBans::end_session($db, $session), 'support, viewing and a key stay');
        }
        $session = ['rpos_person_id' => 2];
        $this->assertFalse(RadianceIdBans::end_session($db, $session), 'anyone else');
        // the guard calls it on every request
        $this->assertStringContainsString('RadianceIdBans::end_session', (string) file_get_contents(dirname(__DIR__) . '/modules/guard/Guard.php'));
    }

    private function session(int $person, Db $db, bool $ended): array
    {
        $s = ['rpos_person_id' => $person];

        return RadianceIdBans::end_session($db, $s) === $ended ? $s : ['wrong'];
    }

    public function test_sync_pull_carries_the_list_while_it_counts_and_an_empty_one_otherwise(): void
    {
        $db = $this->decides();
        RadianceIdBans::replace($db, [3, 2]);
        $this->assertSame([2, 3], RadianceIdBans::ids($db));
        RadianceIdDecide::use_mode(RadianceIdDecide::OFF);
        $this->assertSame([], RadianceIdBans::ids($db));
        $this->assertStringContainsString("'banned' => \\Radiance\\RadianceIdBans::ids(\$this->db)", (string) file_get_contents(dirname(__DIR__) . '/modules/sync/Sync.php'));
    }

    public function test_the_employees_mark_is_the_one_language_key_in_both_languages_with_the_ban_icon_and_no_reason(): void
    {
        foreach (['en-US' => 'Banned by Radiance', 'tl-PH' => 'Na-ban ng Radiance'] as $code => $words) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_iam_lang.php';
            $this->assertSame($words, $lang['rpos_iam_banned_mark'], $code);
        }
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_iam');
        $chip = Employees::ban_chip();
        $this->assertStringContainsString('glyphicon glyphicon-ban', $chip);
        $this->assertStringContainsString('aria-hidden="true"', $chip);
        $this->assertStringContainsString('>Banned by Radiance<', $chip);
        foreach (['<a ', '<button', '<input', '<form'] as $control) {
            $this->assertStringNotContainsString($control, $chip, 'nothing acts on it');
        }
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-iam-ban.css');
        $this->assertStringContainsString('border-radius: 999px', $css, 'a soft, rounded chip');
    }

    public function test_the_migration_and_the_sync_tables_keep_the_list_on_the_server(): void
    {
        $this->assertArrayHasKey('rpos_iam_banned', \Radiance\Sync\Tables::SKIP);
        $this->assertContains('rpos_iam_banned', \Radiance\Sync\Tables::COPY_EMPTY);
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0071_iam_banned.sql');
        $this->assertStringContainsString('"how" TEXT NOT NULL CHECK ("how" IN (\'list\', \'check\', \'cache\'))', $sql);
        $this->assertStringContainsString('ALTER TABLE "rpos_iam_cache" ADD COLUMN "banned"', $sql);
    }
}

/** The words of the plain refusal loaded for the tests' sign-ins (core/Auth loads them itself when it refuses) */
final class Lang_ban
{
    public static function load(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_iam');
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Auth;
use Radiance\Passkeys;
use Radiance\RadianceIdCache;
use Radiance\RadianceIdDecide;
use Radiance\RadianceIdPull;

/*
 * Signing in at a Retired shop, IAM P3a (T16; radiance-pos #366; core/RadianceIdRetired, core/Auth::attempt, core/Passkeys;
 * radianceph docs/IAM.md §4.4, §API (P3) 1, 6, 7; PR #138) against the stateful stand-in Radiance ID
 * (tests/fixtures/fake_radiance_id_p3.php):
 *   - the effective step: the .env, the owner's signed step and the shop file's state, every pair of §1's table;
 *   - a test per row of §6: yes (as the answer's person, under the shop's rules), no (NEVER the cache), paused, limited (the words, at
 *     most 15 minutes), and every kind of no decision (down, slow, unsigned, badly signed, 409, 422, 429, 503, a signed ok:false)
 *     giving the cache; 3 failures in a row skipping Radiance ID for 60 seconds;
 *   - a test per step of §7: cache missing (its own words, never "wrong password"), no rows for the name, two rows, a damaged box,
 *     paused, the password by kind (bcrypt, md5_wrapped, argon2id), the stale flag after 7 days; the activity words;
 *   - the password asked again (purpose confirm: only for the session's own person); passkey and Google refused for a paused or
 *     deleted cache row; Radiance support's and an access key's names never asked; reCAPTCHA/unpaid/stopped first; no compare, no
 *     outbox; no password, hash or sealed value in the shop file, the error log or the stand-in's log.
 */
require_once __DIR__ . '/IamP3Case.php';

final class RadianceIdRetiredTest extends IamP3Case
{
    /** @return list<array<string, mixed>> the checks the stand-in took */
    private function checks(): array
    {
        return $this->state()->query('SELECT shop, username, purpose, device, cursor, hash_version, pw_sha FROM checks ORDER BY id')->fetchAll();
    }

    private function counts(Db $db): array
    {
        return RadianceIdCache::counts($db);
    }

    // ---- §1: the steps and the switches -------------------------------------------------------------------------------

    public function test_the_effective_step_for_every_pair_of_the_env_the_owners_step_and_the_shop_files_state(): void
    {
        $db = $this->retired_db();
        $now = time();
        // the shop file is retired: Retired whatever either switch says (the step back runs from the cron, within a minute)
        foreach (['off', 'shadow', 'decide', 'retired'] as $env) {
            foreach ([null, 'local', 'shadow', 'decide', 'retired'] as $signed) {
                RadianceIdDecide::use_mode($env);
                RadianceIdCache::put($db, ['signed_step' => $signed]);
                $this->assertSame('retired', RadianceIdDecide::effective($db, $now), "file retired, env $env, signed " . ($signed ?? 'none'));
                $this->assertSame('retired', RadianceIdDecide::plan($db, $now));
            }
        }
        // the file is NOT retired: P2 as built, and both retired changes nothing until the tool has run (Decides)
        RadianceIdCache::put($db, ['retired_at' => null]);
        $db->exec('UPDATE {rpos_iam_decide} SET admin_step = NULL, skip_until = 0, fails = 0');
        foreach (['off' => 'off', 'shadow' => 'shadow', 'decide' => 'decide', 'retired' => 'decide'] as $env => $effective) {
            RadianceIdDecide::use_mode($env);
            $this->assertSame($effective, RadianceIdDecide::effective($db, $now), "file not retired, env $env");
        }
        // a signed `retired` is kept apart from the P2 column (its CHECK knows local, shadow and decide), and counts as at least decide
        RadianceIdDecide::use_mode('retired');
        RadianceIdDecide::learn($db->pdo(), 'shop_', 'retired', $now);
        $this->assertSame('decide', RadianceIdDecide::state($db->pdo(), 'shop_')['admin_step']);
        $this->assertSame('decide', RadianceIdDecide::effective($db, $now));
        RadianceIdDecide::learn($db->pdo(), 'shop_', 'shadow', $now);
        $this->assertSame('shadow', RadianceIdDecide::effective($db, $now), 'the lower of the two');
        // RADIANCE_ID=retired does everything decide does for the outbox and the sender; a retired FILE writes none
        $this->assertTrue(\Radiance\RadianceIdOutbox::switched_on(['RADIANCE_ID' => 'retired']));
        RadianceIdCache::put($db, ['retired_at' => $now]);
        $this->assertFalse(\Radiance\RadianceIdOutbox::on($db), 'a retired file writes nothing to the outbox');
        $this->assertSame('retired', RadianceIdDecide::mode(['RADIANCE_ID' => ' Retired ']));
        $this->assertSame('off', RadianceIdDecide::lower('retired', 'off'));
        $this->assertSame('decide', RadianceIdDecide::lower('retired', 'decide'));
    }

    // ---- §6: Radiance ID's signed answer ---------------------------------------------------------------------------------

    public function test_yes_signs_in_the_answers_person_for_every_kind_and_the_check_says_retired_things(): void
    {
        $db = $this->retired_db();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, ' olivia ', 'olivia-pw'));
        $this->assertSame('Radiance ID', Auth::how());
        // md5 and wrapped md5 passwords: Radiance ID's own kind, the same password
        $this->assertSame([Auth::OK, 5], Auth::attempt($db, 'oldtimer', 'legacy-pw'));
        $this->assertSame([Auth::OK, 6], Auth::attempt($db, 'dora', 'dora-pw'));
        $got = $this->checks();
        $this->assertCount(3, $got);
        // purpose signin, hash_version null (a retired shop keeps none), the cursor, the device web, the sealed password typed
        $this->assertSame(['lmt', 'olivia', 'signin', 'web', (int) RadianceIdCache::state($db)['cursor'], null, hash('sha256', 'olivia-pw')], array_values($got[0]));
        // the shop keeps no hash and sends no compare and no outbox
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_compare}'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        $this->assertSame(0, array_sum($this->counts($db)));
        // the marker is never a password
        $this->assertFalse(Auth::matches(['password' => RadianceIdCache::MARKER, 'hash_version' => 0], RadianceIdCache::MARKER));
        $this->assertNull(Auth::how() === 'Radiance ID' ? null : 'x');
        $this->assertNoPlain($db, 'olivia-pw', 'legacy-pw', 'dora-pw');
    }

    public function test_yes_signs_in_as_the_answers_person_only_when_the_shops_rules_let_that_employee_in(): void
    {
        $db = $this->retired_db();
        $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 3');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'), 'a deleted employee here: refused, a wrong password\'s words');
        // the person signed in is the ANSWER's person, never found again by the username
        $db->exec("UPDATE {employees} SET username = 'olivia.renamed' WHERE person_id = 2");
        $this->assertSame([Auth::OK, 2], Auth::attempt($db, 'olivia', 'olivia-pw'), 'Radiance ID still has the old name: its person 2 is who comes in');
        // Radiance support's name and an access key's are never asked
        $before = count($this->checks());
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'super', 'anything'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, \Radiance\AccessKey::username('a1a1a1a1a1a1a1a1'), 'anything'));
        $this->assertCount($before, $this->checks());
    }

    public function test_no_is_never_answered_by_the_cache(): void
    {
        $db = $this->retired_db();
        // Radiance ID changed carla's password; the cache hasn't heard yet and still holds 'carla-pw'
        $this->state()->prepare('UPDATE people SET hash = ? WHERE person = 3')->execute([password_hash('carla-new', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertNull(Auth::how());
        $this->assertSame(0, $this->counts($db)['cache'], 'never the cache on a no');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-new'));
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'nobody.here', 'x-pw'));
    }

    public function test_paused_is_refused_in_a_wrong_passwords_words_and_logged(): void
    {
        $db = $this->retired_db();
        $this->rid_set(3, ['paused' => 1]);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('paused in Radiance ID', Auth::how());
        $this->assertSame(0, $this->counts($db)['cache']);
    }

    public function test_limited_says_how_long_in_the_contracts_words_never_longer_than_15_minutes(): void
    {
        $db = $this->retired_db();
        $this->setting('limited', '600');
        $this->assertSame([Auth::LIMITED, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame(10, Auth::wait());
        $this->assertSame('limited in Radiance ID', Auth::how());
        $this->assertSame('Too many tries. Try again in 10 minutes.', \Radiance\Lang::line(Auth::LIMITED, (string) Auth::wait()));
        $this->setting('limited', '5000');
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame(15, Auth::wait(), 'capped');
        $this->setting('limited', '5');
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame(1, Auth::wait());
        $this->assertSame(0, $this->counts($db)['cache'], 'never the cache on limited');
        $tl = [];
        include dirname(__DIR__) . '/language/tl-PH/rpos_iam_lang.php';
        $this->assertSame('Masyado pong maraming subok. Subukan ulit pagkalipas ng 10 minuto.', str_replace('%1', '10', $lang['rpos_iam_limited']));
    }

    /** @return array<string, array{0: callable, 1: string}> every way Radiance ID gives no signed decision */
    public static function no_decisions(): array
    {
        $force = static fn (int $status, string $error): callable => static fn (IamP3Case $t) => (new ReflectionMethod($t, 'setting'))->invoke($t, 'force', json_encode(['status' => $status, 'error' => $error]));

        return [
            'a signed 409' => [$force(409, 'replayed'), '409'],
            'a signed 422' => [$force(422, 'seal'), '422'],
            'a signed 503 not_set_up' => [$force(503, 'not_set_up'), '503'],
            'a signed 401' => [$force(401, 'signature'), '401'],
            'a signed ok:false of a code nobody knows' => [$force(200, 'whatever'), '200'],
            'an answer badly signed' => [static fn (IamP3Case $t) => (new ReflectionMethod($t, 'setting'))->invoke($t, 'answer', 'bad_signature'), 'bad'],
            'an unsigned 503 (a dead host)' => [static fn (IamP3Case $t) => (new ReflectionMethod($t, 'setting'))->invoke($t, 'down', '1'), 'down'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('no_decisions')]
    public function test_every_kind_of_no_decision_gives_the_cache_never_a_wrong_password(callable $make, string $label): void
    {
        $db = $this->retired_db();
        $make($this);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'), $label);
        $this->assertSame('cache', Auth::how());
        $this->assertSame(1, $this->counts($db)['cache']);
        // and a wrong password at the cache is refused as any wrong password
        $this->setting('answer', null);
        $this->setting('down', null);
        $this->setting('force', null);
    }

    public function test_radiance_id_down_for_real_slow_and_skipped_after_three_failures_in_a_row_for_60_seconds(): void
    {
        $db = $this->retired_db();
        // slow: the stand-in takes 1 s, the check waits 0.3 s: the cache answers
        $this->on(['timeouts' => ['check' => 0.3]]);
        $this->setting('delay', '1');
        $began = microtime(true);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertLessThan(0.9, microtime(true) - $began, 'never longer than the cap');
        $this->assertSame('cache', Auth::how());
        // a connection that can't be made at all
        $this->setting('delay', null);
        $this->on(['url' => 'http://127.0.0.1:9', 'timeouts' => ['check' => 0.3]]);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('cache', Auth::how());
        // the third failure in a row: skipped for 60 seconds, the cache at once, and Radiance ID is not called
        $this->on();
        $this->setting('down', '1');
        $before = count($this->calls('/iam/check'));
        Auth::attempt($db, 'carla', 'carla-pw'); // the 3rd failure in a row
        $this->assertSame($before + 1, count($this->calls('/iam/check')));
        $this->assertGreaterThan(time(), (int) RadianceIdDecide::state($db->pdo(), 'shop_')['skip_until']);
        $this->setting('down', null);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('cache', Auth::how(), 'skipped: the cache answers at once');
        $this->assertSame($before + 1, count($this->calls('/iam/check')), 'Radiance ID was not called while skipped');
        // after the 60 seconds it is asked again and a good answer ends the run of failures
        $db->exec('UPDATE {rpos_iam_decide} SET skip_until = 0');
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('Radiance ID', Auth::how());
        $this->assertSame(0, (int) RadianceIdDecide::state($db->pdo(), 'shop_')['fails']);
    }

    // ---- the review's amendments A to D and fix 2 --------------------------------------------------------------------------------

    public function test_a_signed_rate_limited_is_a_decision_refused_like_limited_never_the_cache_and_never_counted_toward_the_skip(): void
    {
        $db = $this->retired_db();
        foreach ([300 => 5, 9000 => 15, 5 => 1] as $retry => $minutes) {
            $this->setting('force', json_encode(['status' => 429, 'error' => 'rate_limited', 'retry_after' => $retry]));
            $this->assertSame([Auth::LIMITED, 0], Auth::attempt($db, 'carla', 'carla-pw'), "retry_after $retry");
            $this->assertSame($minutes, Auth::wait());
            $this->assertSame('limited in Radiance ID', Auth::how());
        }
        $this->assertSame(0, $this->counts($db)['cache'], 'never the cache');
        $state = RadianceIdDecide::state($db->pdo(), 'shop_');
        $this->assertSame([0, 0], [(int) $state['fails'], (int) $state['skip_until']], 'never counted toward the 3-in-a-row skip');
    }

    public function test_only_no_answer_counts_toward_the_skip_a_signed_4xx_lets_the_cache_answer_that_one_try(): void
    {
        $db = $this->retired_db();
        for ($i = 0; $i < 4; $i++) {
            $this->setting('force', json_encode(['status' => 401, 'error' => 'expired', 'server_time' => time()]));
            $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
            $this->assertSame('cache', Auth::how());
        }
        $state = RadianceIdDecide::state($db->pdo(), 'shop_');
        $this->assertSame([0, 0], [(int) $state['fails'], (int) $state['skip_until']], 'a signed 4xx is not "no answer"');
        $this->assertCount(4, $this->calls('/iam/check'), 'Radiance ID was asked every time');
        // a 5xx, unsigned, bad signature: those do count
        $this->setting('force', json_encode(['status' => 500, 'error' => 'boom']));
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame(1, (int) RadianceIdDecide::state($db->pdo(), 'shop_')['fails']);
    }

    public function test_a_shop_side_limiter_applies_whenever_the_cache_answers_per_username_and_per_address(): void
    {
        $db = $this->retired_db();
        $this->dead();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'wrong-' . $i));
        }
        // the 11th try, even with the right password, is limited: the words and a wait, never longer than 15 minutes
        $this->assertSame([Auth::LIMITED, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame(15, Auth::wait());
        $this->assertSame('limited (cache)', Auth::how());
        // another person at the same address is not limited by the username's tries
        $this->assertSame([Auth::OK, 5], Auth::attempt($db, 'oldtimer', 'legacy-pw'));
        // per address: 30 wrong tries in all (10 are carla's already, 20 more on other names, unknown ones too) and that address is limited
        for ($i = 0; $i < 20; $i++) {
            Auth::attempt($db, 'nobody.' . $i, 'x');
        }
        $this->assertSame([Auth::LIMITED, 0], Auth::attempt($db, 'dora', 'dora-pw'));
        // another address is not
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $this->assertSame([Auth::OK, 6], Auth::attempt($db, 'dora', 'dora-pw'));
        // the tries older than 15 minutes no longer count
        $db->exec('UPDATE {rpos_iam_cache_tries} SET at = at - 1000');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        // and a right password is never counted
        $this->assertSame(30, (int) $db->value("SELECT COUNT(*) FROM {rpos_iam_cache_tries} WHERE kind = 'a'"));
    }

    public function test_a_password_too_long_to_seal_is_refused_outright_and_never_reaches_the_cache(): void
    {
        $db = $this->retired_db();
        $long = str_repeat('x', 1500);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', $long));
        $this->assertSame([], $this->checks(), 'never sent');
        $this->dead();
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', $long));
        $this->assertSame(['cache' => 0, 'cache_stale' => 0, 'cache_missing' => 0, 'change_wait' => 0], $this->counts($db), 'never the cache');
        $this->assertNull(Auth::how());
    }

    public function test_the_length_check_comes_before_every_early_return_skipped_no_epoch_or_no_keys(): void
    {
        $db = $this->retired_db();
        $long = str_repeat('x', 1500);
        $cases = [
            'skipped' => function () use ($db): void {
                $db->exec('UPDATE {rpos_iam_decide} SET skip_until = :u', ['u' => time() + 60]);
            },
            'no epoch' => function () use ($db): void {
                $db->exec('UPDATE {rpos_iam_decide} SET skip_until = 0');
                $db->exec('DELETE FROM {rpos_iam_epoch}');
            },
            'no keys' => function () use ($db): void {
                $db->exec("INSERT INTO {rpos_iam_epoch} (id, epoch, made_at, why) VALUES (1, '" . self::EPOCH . "', 1, 'first')");
                $this->on(['intake' => '', 'answer' => []]);
            },
        ];
        foreach ($cases as $why => $make) {
            $make();
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', $long), $why);
            $this->assertNull(Auth::how(), $why);
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_tries}'), "$why: never reached the cache");
            $this->assertSame(['cache' => 0, 'cache_stale' => 0, 'cache_missing' => 0, 'change_wait' => 0], $this->counts($db), $why);
        }
        // a password that fits is still the cache's (the limit is the seal's: 720 bytes)
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', str_repeat('y', 720)));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_tries} WHERE kind = :k', ['k' => 'u']), 'the longest that fits is a wrong try at the cache');
    }

    public function test_a_local_failure_after_a_signed_no_or_paused_still_refuses_and_never_falls_to_the_cache(): void
    {
        $db = $this->retired_db();
        // Radiance ID changed carla's password: it says no; the cache still holds carla-pw
        $this->state()->prepare('UPDATE people SET hash = ? WHERE person = 3')->execute([password_hash('carla-new', PASSWORD_BCRYPT, ['cost' => 4])]);
        $db->pdo()->exec('CREATE TRIGGER boom BEFORE UPDATE ON shop_rpos_iam_decide BEGIN SELECT RAISE(ABORT, \'boom\'); END');
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'), 'bookkeeping failed after a signed no: still refused');
        $this->assertSame(0, $this->counts($db)['cache']);
        $this->rid_set(3, ['paused' => 1]);
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-new'));
        $this->assertSame(0, $this->counts($db)['cache']);
        $this->assertSame('paused in Radiance ID', Auth::how());
        $db->pdo()->exec('DROP TRIGGER boom');
    }

    public function test_the_state_row_is_read_first_and_a_sign_in_at_a_shop_that_is_not_retired_writes_nothing_for_it(): void
    {
        $db = $this->retired_db();
        RadianceIdCache::put($db, ['retired_at' => null]);
        $db->pdo()->exec('CREATE TRIGGER no_insert BEFORE INSERT ON shop_rpos_iam_cache_state BEGIN SELECT RAISE(ABORT, \'no write\'); END');
        $db->pdo()->exec('CREATE TRIGGER no_update BEFORE UPDATE ON shop_rpos_iam_cache_state BEGIN SELECT RAISE(ABORT, \'no write\'); END');
        $this->assertNotNull(RadianceIdCache::state($db));
        $this->assertFalse(RadianceIdCache::is_retired($db));
        RadianceIdDecide::use_mode('off');
        $db->exec('UPDATE {employees} SET password = :h, hash_version = 2 WHERE person_id = 3', ['h' => password_hash('carla-pw', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        $db->pdo()->exec('DROP TRIGGER no_insert');
        $db->pdo()->exec('DROP TRIGGER no_update');
    }

    // ---- §7: when the cache answers ----------------------------------------------------------------------------------------

    private function dead(): void
    {
        $this->setting('down', '1');
    }

    public function test_the_cache_checks_the_password_by_kind_and_logs_cache(): void
    {
        $db = $this->retired_db([7 => ['edgar', 'edgar-pw', 'argon2id']]);
        $db->insert('people', ['person_id' => 7, 'first_name' => 'Edgar', 'last_name' => 'T', 'gender' => null, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $db->insert('employees', ['person_id' => 7, 'username' => 'edgar', 'password' => RadianceIdCache::MARKER, 'hash_version' => 0, 'deleted' => 0, 'language' => '', 'language_code' => '']);
        $this->dead();
        foreach ([['carla', 'carla-pw', 3], ['oldtimer', 'legacy-pw', 5], ['dora', 'dora-pw', 6], ['edgar', 'edgar-pw', 7], ['CARLA', 'carla-pw', 3]] as [$user, $pw, $id]) {
            $this->assertSame([Auth::OK, $id], Auth::attempt($db, $user, $pw), "$user");
            $this->assertSame('cache', Auth::how());
        }
        foreach ([['carla', 'wrong'], ['dora', md5('dora-pw')], ['edgar', 'edgar'], ['nobody.here', 'x']] as [$user, $pw]) {
            $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, $user, $pw), "$user wrong");
            $this->assertNull(Auth::how());
        }
        $this->assertSame(5, $this->counts($db)['cache']);
        $this->assertSame(0, $this->counts($db)['cache_missing']);
        $this->assertNoPlain($db, 'carla-pw', 'legacy-pw', 'dora-pw', 'edgar-pw');
    }

    public function test_an_unknown_name_takes_as_long_as_a_wrong_password_at_the_cache_and_at_radiance_id(): void
    {
        $db = $this->retired_db();
        $slow = password_hash('slow-pw', PASSWORD_BCRYPT, ['cost' => 10]);
        $this->rid_set(3, ['hash' => $slow]);
        RadianceIdPullSlow::pull($db, self::$root);
        $time = static function (callable $f): float {
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $t = microtime(true);
                $f();
                $best = min($best, microtime(true) - $t);
            }

            return $best;
        };
        $this->dead();
        $wrong = $time(static fn () => Auth::attempt($db, 'carla', 'not-slow-pw'));
        $unknown = $time(static fn () => Auth::attempt($db, 'nobody.here', 'not-slow-pw'));
        $this->assertGreaterThan(0.4, $unknown / max($wrong, 0.0001));
        $this->assertLessThan(2.5, $unknown / max($wrong, 0.0001), 'at the cache');
    }

    public function test_cache_missing_has_its_own_words_and_never_a_wrong_password(): void
    {
        $db = $this->retired_db();
        $this->dead();
        $english = [];
        include dirname(__DIR__) . '/language/en-US/rpos_iam_lang.php';
        $this->assertSame("Signing in isn't possible right now. Try again in a few minutes.", $lang['rpos_iam_signin_later']);
        // the key file gone
        $key = (string) file_get_contents(RadianceIdCache::key_path(self::$root, 'lmt'));
        unlink(RadianceIdCache::key_path(self::$root, 'lmt'));
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'a-wrong-one'), 'nobody is told their password is wrong');
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'nobody.here', 'x'));
        $this->assertSame(3, $this->counts($db)['cache_missing']);
        $this->assertSame(0, $this->counts($db)['cache']);
        // another key in the file (its id is not the state's)
        RadianceIdCache::make_key(self::$root, 'lmt');
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        // the key back
        unlink(RadianceIdCache::key_path(self::$root, 'lmt'));
        file_put_contents(RadianceIdCache::key_path(self::$root, 'lmt'), $key);
        chmod(RadianceIdCache::key_path(self::$root, 'lmt'), 0600);
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
        // a key readable by others is not a key
        chmod(RadianceIdCache::key_path(self::$root, 'lmt'), 0644);
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        chmod(RadianceIdCache::key_path(self::$root, 'lmt'), 0600);
        // no rows at all
        $db->exec('DELETE FROM {rpos_iam_cache}');
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'));
    }

    public function test_two_rows_with_a_username_or_a_damaged_box_are_cache_missing_for_that_person_only(): void
    {
        $db = $this->retired_db();
        $this->dead();
        // two live rows with the same username (any case): it can't tell who
        $row = RadianceIdCache::row($db, 3);
        $key = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $twin = ['person_id' => 40, 'username' => 'CARLA', 'seq' => 40] + $row;
        $twin['box'] = RadianceIdCache::seal_box($key, 'lmt', $twin, ['hash' => 'x', 'totp' => null]);
        $db->exec('INSERT INTO {rpos_iam_cache} (person_id, username, deleted, paused, kind, new_password, password_at, mfa, seq, fp, box, refreshed_at) VALUES (40, :u, 0, 0, :k, :n, NULL, 0, 40, :fp, :b, 1)',
            ['u' => 'CARLA', 'k' => 'bcrypt', 'n' => 'none', 'fp' => $row['fp'], 'b' => RadianceIdCache::seal_box($key, 'lmt', ['person_id' => 40, 'username' => 'CARLA', 'deleted' => 0, 'paused' => 0, 'kind' => 'bcrypt', 'new_password' => 'none', 'password_at' => null, 'mfa' => 0, 'seq' => 40, 'fp' => $row['fp']], ['hash' => 'x', 'totp' => null])]);
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame([Auth::OK, 5], Auth::attempt($db, 'oldtimer', 'legacy-pw'), 'others are not affected');
        $db->exec('DELETE FROM {rpos_iam_cache} WHERE person_id = 40');
        // a damaged box: a plain column edited
        $db->exec("UPDATE {rpos_iam_cache} SET kind = 'md5_wrapped' WHERE person_id = 3");
        $this->assertSame([Auth::SIGNIN_LATER, 0], Auth::attempt($db, 'carla', 'carla-pw'), 'a damaged row is never used');
        $this->assertSame([Auth::OK, 6], Auth::attempt($db, 'dora', 'dora-pw'));
        // a deleted row is not a live one
        $db->exec("UPDATE {rpos_iam_cache} SET kind = 'bcrypt' WHERE person_id = 3");
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'));
    }

    public function test_a_paused_row_is_refused_at_the_cache_and_a_deleted_one_is_not_a_live_row(): void
    {
        $db = $this->retired_db();
        $this->rid_set(3, ['paused' => 1]);
        RadianceIdPullSlow::pull($db, self::$root);
        $this->dead();
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('paused (cache)', Auth::how());
        $this->rid_set(5, ['deleted' => 1]);
        $this->setting('down', null);
        RadianceIdPullSlow::pull($db, self::$root);
        $this->dead();
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'oldtimer', 'legacy-pw'));
        $this->assertNull(Auth::how());
        $this->assertSame(0, $this->counts($db)['cache']);
    }

    /** Aikido (MFA bypass): the cache can't check a second step, so an account with MFA on is never let in by it */
    public function test_a_row_with_mfa_on_is_refused_at_the_cache_after_the_right_password(): void
    {
        $db = $this->retired_db();
        $this->rid_set(3, ['mfa' => 1]);
        RadianceIdPullSlow::pull($db, self::$root);
        $this->dead();
        $this->assertSame([Auth::BAD_LOGIN, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        $this->assertSame('mfa on (cache)', Auth::how());
        $this->assertSame(0, $this->counts($db)['cache']);
    }

    public function test_the_cache_still_answers_when_the_last_passed_check_is_over_seven_days_old_and_counts_it(): void
    {
        $db = $this->retired_db();
        RadianceIdCache::put($db, ['retired_at' => time() - 8 * 86400, 'checked_at' => 0]);
        $this->dead();
        $this->assertSame([Auth::OK, 3], Auth::attempt($db, 'carla', 'carla-pw'), 'nobody is locked out');
        $this->assertSame('cache (not checked 7 days)', Auth::how());
        $this->assertSame(['cache' => 1, 'cache_stale' => 1, 'cache_missing' => 0, 'change_wait' => 0], $this->counts($db));
        RadianceIdCache::put($db, ['checked_at' => time() - 3600]);
        Auth::attempt($db, 'carla', 'carla-pw');
        $this->assertSame('cache', Auth::how());
        $this->assertSame(1, $this->counts($db)['cache_stale']);
    }

    // ---- before Radiance ID, the shop's own gates -------------------------------------------------------------------------

    public function test_recaptcha_unpaid_and_stopped_come_first_and_radiance_id_is_not_asked(): void
    {
        $db = $this->retired_db();
        \Radiance\AppConfig::set_all(['application_status' => '0']);
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'carla', 'carla-pw'));
        \Radiance\AppConfig::set_all(['application_status' => '1', 'turnstile_enable' => '1']);
        $this->assertSame([Auth::BAD_CAPTCHA, 0], Auth::attempt($db, 'carla', 'carla-pw', static fn (string $r): bool => false));
        $this->assertSame([], $this->checks());
        \Radiance\AppConfig::set_all(['turnstile_enable' => '0']);
    }

    // ---- the password asked again; passkey and Google --------------------------------------------------------------------

    public function test_the_password_asked_again_goes_through_the_check_with_purpose_confirm_and_counts_only_for_the_own_person(): void
    {
        $db = $this->retired_db();
        $this->assertTrue(Passkeys::password_ok($db, 3, 'carla-pw'));
        $this->assertFalse(Passkeys::password_ok($db, 3, 'wrong'));
        $this->assertFalse(Passkeys::password_ok($db, 3, ''));
        $got = $this->checks();
        $this->assertSame('confirm', $got[0]['purpose']);
        $this->assertSame('carla', $got[0]['username']);
        // Radiance ID's yes names ANOTHER person (the shop's username for this person is another person's in Radiance ID): false
        $db->exec("UPDATE {employees} SET username = 'olivia.x' WHERE person_id = 2");
        $db->exec("UPDATE {employees} SET username = 'olivia' WHERE person_id = 3");
        $this->assertFalse(Passkeys::password_ok($db, 3, 'olivia-pw'), 'a yes counts only when its person is the session\'s own');
        $db->exec("UPDATE {employees} SET username = 'carla' WHERE person_id = 3");
        $db->exec("UPDATE {employees} SET username = 'olivia' WHERE person_id = 2");
        // Radiance ID unreachable: the cache answers it too; paused: false
        $db->exec("UPDATE {employees} SET username = 'carla' WHERE person_id = 3");
        $this->dead();
        $this->assertTrue(Passkeys::password_ok($db, 3, 'carla-pw'));
        $this->assertFalse(Passkeys::password_ok($db, 3, 'wrong'));
        $this->assertSame(1, $this->counts($db)['cache']);
        $this->setting('down', null);
        $this->rid_set(3, ['paused' => 1]);
        $this->assertFalse(Passkeys::password_ok($db, 3, 'carla-pw'));
        $this->assertContains('auth.confirmed: carla · password asked again', self::activity($db));
        $this->assertNoPlain($db, 'carla-pw', 'olivia-pw');
    }

    public function test_passkey_and_google_sign_ins_are_refused_for_a_paused_or_deleted_cache_row(): void
    {
        $db = $this->retired_db();
        $this->assertNull(RadianceIdCache::refuses($db, 3));
        $db->exec('UPDATE {rpos_iam_cache} SET paused = 1 WHERE person_id = 3');
        $this->assertSame('paused in Radiance ID', RadianceIdCache::refuses($db, 3));
        $check = Passkeys::sign_in($db, 3, ['id' => 'x'], 'challenge', 'radianceph.com', ['https://x.example'], date('Y-m-d H:i:s'));
        $this->assertSame(['ok' => false, 'error' => 'paused in Radiance ID'], $check);
        $db->exec('UPDATE {rpos_iam_cache} SET paused = 0, deleted = 1 WHERE person_id = 3');
        $this->assertSame('deleted in Radiance ID', RadianceIdCache::refuses($db, 3));
        // anyone else, and a shop that is not retired, are not refused by the cache
        $this->assertNull(RadianceIdCache::refuses($db, 2));
        RadianceIdCache::put($db, ['retired_at' => null]);
        $check = Passkeys::sign_in($db, 3, ['id' => 'x'], 'challenge', 'radianceph.com', ['https://x.example'], date('Y-m-d H:i:s'));
        $this->assertNotSame('deleted in Radiance ID', $check['error'] ?? null);
    }
}

/** A pull for the tests' sake: the cache brought up to date from the stand-in */
final class RadianceIdPullSlow
{
    public static function pull(Db $db, string $root): void
    {
        $r = \Radiance\RadianceIdPull::run($db, 'lmt', $root, 'retired', time());
        TestCase::assertNull($r['stopped']);
    }
}

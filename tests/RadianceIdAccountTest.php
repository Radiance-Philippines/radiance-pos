<?php
use Radiance\RadianceId;
use Radiance\RadianceIdAccount;
use Radiance\RadianceIdAccountRefused;
use Radiance\RadianceIdCache;
use Radiance\NewPassword;

/*
 * Radiance ID writes first, IAM P3a (T17; radiance-pos #366; core/RadianceIdAccount, modules/employees/lib/Employee_store,
 * core/NewPassword, core/GoogleLinks; radianceph docs/IAM.md §API (P3) 5; PR #138), against the stateful stand-in Radiance ID:
 *   - each place in §5's table that the core and the store reach (Employee_store save and delete, the new-password step, "don't ask
 *     me again", the Google reset): ok, refused, username_taken and unreachable. Nothing is written when Radiance ID did not take it
 *     (the reserved people row is deleted again, `change_wait` counted); the answer's entry is in the cache; the marker, never a hash,
 *     is in employees; nothing goes to the outbox;
 *   - a grants-only save never asks Radiance ID; a list of deletions stops at the first that can't be sent;
 *   - NO shop transaction is open while the call is held (a sale is written by another connection during it).
 */
require_once __DIR__ . '/IamP3Case.php';
require_once dirname(__DIR__) . '/modules/employees/lib/Employee_store.php';

final class RadianceIdAccountTest extends IamP3Case
{
    private function store(Db $db): Employee_store
    {
        return new Employee_store($db);
    }

    /** @return array<string, mixed> */
    private function person(string $first, string $email = ''): array
    {
        return ['first_name' => $first, 'last_name' => 'Test', 'gender' => null, 'phone_number' => '', 'email' => $email, 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
    }

    private function assertNoHashInEmployees(Db $db): void
    {
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {employees} WHERE password NOT IN (:m, :s, :k)',
            ['m' => RadianceIdCache::MARKER, 's' => \Radiance\Support::UNUSABLE_HASH, 'k' => \Radiance\AccessKey::UNUSABLE_HASH]), 'no hash in employees after any change');
    }

    public function test_a_new_employee_is_made_in_radiance_id_first_then_here_with_the_marker_and_the_entry_in_the_cache(): void
    {
        $db = $this->retired_db();
        $id = $this->store($db)->save(null, $this->person('Fina', 'fina@example.test'), ['username' => 'fina', 'password' => password_hash('fina-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''], ['home' => 'home'], 2);
        $this->assertGreaterThan(6, $id);
        $row = $db->row('SELECT username, password, hash_version FROM {employees} WHERE person_id = :p', ['p' => $id]);
        $this->assertSame(['fina', RadianceIdCache::MARKER, 0], [$row['username'], $row['password'], (int) $row['hash_version']]);
        $this->assertNoHashInEmployees($db);
        // Radiance ID made it (made, by the session's person 2, via web) and the password is its own
        $this->assertSame([['person' => $id, 'via' => 'web', 'by_person' => 2, 'types' => 'made']], array_map(static fn ($r) => array_diff_key($r, ['id' => 1, 'shop' => 1, 'at' => 1]), $this->state()->query('SELECT * FROM account_calls')->fetchAll()));
        $this->assertTrue(password_verify('fina-pw', (string) $this->state()->query("SELECT hash FROM people WHERE person = $id")->fetchColumn()));
        // the entry is in the cache, and the person signs in through Radiance ID with it
        $cached = RadianceIdCache::row($db, $id);
        $this->assertSame('fina', $cached['username']);
        $this->assertSame((int) $this->state()->query("SELECT seq FROM people WHERE person = $id")->fetchColumn(), (int) $cached['seq']);
        $this->assertSame([\Radiance\Auth::OK, $id], \Radiance\Auth::attempt($db, 'fina', 'fina-pw'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        $this->assertNotEmpty(array_filter(self::activity($db), static fn (string $l): bool => str_starts_with($l, 'employee.saved: fina (new)') && str_contains($l, 'password changed') && str_ends_with($l, 'Radiance ID')), implode(' | ', self::activity($db)));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = :p', ['p' => $id]));
        $this->assertNoPlain($db, 'fina-pw');
    }

    public function test_an_employee_saved_sends_only_what_changed_and_a_grants_only_save_never_asks_radiance_id(): void
    {
        $db = $this->retired_db();
        $store = $this->store($db);
        $db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at) VALUES (1, 3, 'h', 1, 99999999999)");
        $base = ['language' => '', 'language_code' => ''];
        $calls = count($this->calls('/iam/accounts/change'));
        // grants only: no call, even with Radiance ID dead
        $this->setting('down', '1');
        $store->save(3, $this->person('Carla', 'carla@example.test'), ['username' => 'carla'] + $base, ['home' => 'home']);
        $this->assertCount($calls, $this->calls('/iam/accounts/change'));
        $this->setting('down', null);
        // a rename and a password: renamed and password_set, in order, in ONE call
        $store->save(3, $this->person('Carla', 'carla@example.test'), ['username' => 'carla.c', 'password' => password_hash('carla-new', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2] + $base, ['home' => 'home'], null, 'android');
        $this->assertSame([['person' => 3, 'via' => 'android', 'types' => 'renamed,password_set']], array_map(static fn ($r) => ['person' => (int) $r['person'], 'via' => $r['via'], 'types' => $r['types']], $this->state()->query('SELECT * FROM account_calls')->fetchAll()));
        $this->assertSame('carla.c', RadianceIdCache::row($db, 3)['username']);
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_device_people} WHERE person_id = 3 AND revoked_at IS NOT NULL'), 'a password set ends the person\'s device tokens');
        $this->assertNoHashInEmployees($db);
        $this->assertSame([\Radiance\Auth::OK, 3], \Radiance\Auth::attempt($db, 'carla.c', 'carla-new'));
        // the name and email alone: updated
        $store->save(3, $this->person('Carla M', 'cm@example.test'), ['username' => 'carla.c'] + $base, ['home' => 'home']);
        $this->assertSame('updated', $this->state()->query('SELECT types FROM account_calls ORDER BY id DESC')->fetchColumn());
        $this->assertSame('Carla M Test', $this->state()->query('SELECT name FROM people WHERE person = 3')->fetchColumn());
    }

    public function test_refused_unreachable_and_username_taken_change_nothing_and_a_reserved_row_goes_again(): void
    {
        $db = $this->retired_db([8 => ['gina', 'gina-pw']]);
        $store = $this->store($db);
        $people = (int) $db->value('SELECT COUNT(*) FROM {people}');
        $employee = ['username' => 'hank', 'password' => password_hash('hank-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''];
        foreach (['refused' => fn () => $this->setting('force', json_encode(['status' => 409, 'error' => 'not_retired'])), 'unreachable' => fn () => $this->setting('down', '1'),
            'unsigned' => fn () => $this->setting('answer', 'bad_signature')] as $why => $make) {
            $make();
            $thrown = null;
            try {
                $store->save(null, $this->person('Hank'), $employee, ['home' => 'home']);
            } catch (RadianceIdAccountRefused $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, $why);
            $this->assertSame('later', $thrown->reason);
            $this->assertSame($people, (int) $db->value('SELECT COUNT(*) FROM {people}'), "$why: the reserved people row is deleted again");
            $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {employees} WHERE username = 'hank'"));
            $this->setting('down', null);
            $this->setting('answer', null);
            $this->setting('force', null);
        }
        $this->assertSame(3, RadianceIdCache::counts($db)['change_wait']);
        // an existing person's password: nothing changes here either
        $this->setting('down', '1');
        $hash = $db->value('SELECT password FROM {employees} WHERE person_id = 3');
        try {
            $store->save(3, $this->person('Carla'), ['username' => 'carla', 'password' => password_hash('carla-x', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''], []);
            $this->fail('should have been refused');
        } catch (RadianceIdAccountRefused) {
            $this->assertSame($hash, $db->value('SELECT password FROM {employees} WHERE person_id = 3'));
        }
        $this->setting('down', null);
        $this->assertSame([\Radiance\Auth::OK, 3], \Radiance\Auth::attempt($db, 'carla', 'carla-pw'), 'the person keeps their current password');
        $db->exec('UPDATE {rpos_iam_decide} SET skip_until = 0, fails = 0'); // three failures in a row skipped Radiance ID for a minute
        // a username another person of the shop has in Radiance ID (any case): 409 username_taken, never taken from them
        $this->rid_person(90, 'Hank.Taken', 'x-pw');
        try {
            $store->save(null, $this->person('Hank'), ['username' => 'hank.taken'] + $employee, ['home' => 'home']);
            $this->fail('should have been refused');
        } catch (RadianceIdAccountRefused $e) {
            $this->assertSame('username_taken', $e->reason);
        }
        $this->assertSame($people, (int) $db->value('SELECT COUNT(*) FROM {people}'));
        $this->assertNoHashInEmployees($db);
        $this->assertNoPlain($db, 'hank-pw', 'carla-x');
    }

    public function test_no_shop_transaction_is_open_while_the_call_is_held_and_a_sale_is_written_meanwhile(): void
    {
        $db = $this->retired_db();
        $file = $this->files[0];
        $held = ['in_transaction' => null, 'written' => false];
        $this->on(['transport' => function (string $url, array $headers, string $body, float $timeout) use ($db, $file, &$held): array {
            $held['in_transaction'] = $db->pdo()->inTransaction();
            // another connection (a sale) takes the write lock at once: it would wait, and fail, behind an open shop transaction
            $other = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $other->exec('PRAGMA busy_timeout = 100');
            $other->exec('BEGIN IMMEDIATE');
            $other->exec("INSERT INTO shop_rpos_activity (at, person_id, action, what_table, what_id, summary, ip, device) VALUES ('2026-11-16 10:00:00', 0, 'sale.completed', '', '1', 'a sale', '', 'cli')");
            $other->exec('COMMIT');
            $held['written'] = true;

            return [0, [], '']; // no answer: the change waits
        }]);
        try {
            $this->store($db)->save(3, $this->person('Carla'), ['username' => 'carla.z', 'language' => '', 'language_code' => ''], []);
            $this->fail('no answer: the change waits');
        } catch (RadianceIdAccountRefused) {
            // as it should
        }
        $this->assertFalse($held['in_transaction']);
        $this->assertTrue($held['written']);
        $this->assertSame('carla', $db->value('SELECT username FROM {employees} WHERE person_id = 3'));
    }

    public function test_a_made_whose_answer_is_lost_queues_an_undo_and_the_retry_is_never_wedged_by_username_taken(): void
    {
        $db = $this->retired_db();
        $store = $this->store($db);
        $employee = ['username' => 'ivy', 'password' => password_hash('ivy-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''];
        $people = (int) $db->value('SELECT COUNT(*) FROM {people}');
        // Radiance ID commits, the answer is lost: "try again in a minute", the reserved row released, an undo queued in the shop file
        $this->setting('lost_account', '1');
        try {
            $store->save(null, $this->person('Ivy'), $employee, ['home' => 'home']);
            $this->fail('no answer');
        } catch (RadianceIdAccountRefused $e) {
            $this->assertSame('later', $e->reason);
        }
        $this->setting('lost_account', null);
        $this->assertSame($people, (int) $db->value('SELECT COUNT(*) FROM {people}'));
        $undo = $db->select('SELECT person_id, username FROM {rpos_iam_cache_undo}');
        $this->assertCount(1, $undo);
        $lost = (int) $undo[0]['person_id'];
        $this->assertSame('ivy', $undo[0]['username']);
        $this->assertSame('ivy', $this->state()->query("SELECT username FROM people WHERE person = $lost")->fetchColumn(), 'account N sits in Radiance ID with no shop person behind it');
        // the retry (id N+1, the same username): username_taken, but an undo for that username is pending: the "try again" words
        $this->state()->exec('UPDATE shops SET cache_seq = cache_seq');
        try {
            $store->save(null, $this->person('Ivy'), $employee, ['home' => 'home']);
            $this->fail('username_taken');
        } catch (RadianceIdAccountRefused $e) {
            $this->assertSame('later', $e->reason, 'not the taken words while an undo for that name is pending');
        }
        $this->assertSame($people, (int) $db->value('SELECT COUNT(*) FROM {people}'));
        // the cron's sender sends the undo (deleted, via undo) until acknowledged; the account is closed, the row gone
        $this->db_skip_reset($db);
        $sent = RadianceIdAccount::send_undos($db, time());
        $this->assertSame(['sent' => 1, 'left' => 0], $sent);
        $this->assertSame(1, (int) $this->state()->query("SELECT deleted FROM people WHERE person = $lost")->fetchColumn());
        $this->assertSame('undo', $this->state()->query('SELECT via FROM account_calls ORDER BY id DESC')->fetchColumn());
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_undo}'));
        // the retry now goes through: username_taken ignores the closed account
        $id = $store->save(null, $this->person('Ivy'), $employee, ['home' => 'home']);
        $this->assertGreaterThan($lost, $id);
        $this->assertSame([\Radiance\Auth::OK, $id], \Radiance\Auth::attempt($db, 'ivy', 'ivy-pw'));
        $this->assertNoPlain($db, 'ivy-pw');
    }

    private function db_skip_reset(Db $db): void
    {
        $db->exec('UPDATE {rpos_iam_decide} SET skip_until = 0, fails = 0');
    }

    public function test_the_undo_is_acknowledged_by_200_or_unknown_person_kept_on_anything_else_and_a_clear_refusal_queues_none(): void
    {
        $db = $this->retired_db();
        $store = $this->store($db);
        $employee = ['username' => 'jon', 'password' => password_hash('jon-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''];
        // a clear refusal (a signed 409) or no call at all (skipped) leaves nothing to undo: Radiance ID did not take it
        $this->setting('force', json_encode(['status' => 409, 'error' => 'not_retired']));
        try {
            $store->save(null, $this->person('Jon'), $employee, ['home' => 'home']);
        } catch (RadianceIdAccountRefused) {
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_undo}'));
        // an undo for a person Radiance ID never had: 409 unknown_person acknowledges it
        $db->exec("INSERT INTO {rpos_iam_cache_undo} (person_id, username, at, tries) VALUES (9999, 'ghost', 1, 0)");
        $this->assertSame(['sent' => 1, 'left' => 0], RadianceIdAccount::send_undos($db, time()));
        // Radiance ID down: kept, tried again by the next run
        $db->exec("INSERT INTO {rpos_iam_cache_undo} (person_id, username, at, tries) VALUES (9998, 'ghost2', 1, 0)");
        $this->setting('down', '1');
        $this->assertSame(['sent' => 0, 'left' => 1], RadianceIdAccount::send_undos($db, time()));
        $this->setting('down', null);
        $this->db_skip_reset($db);
        $this->assertSame(['sent' => 1, 'left' => 0], RadianceIdAccount::send_undos($db, time()));
        // a deleted for an already-closed person counts as done (200)
        $this->rid_person(70, 'old.closed', 'x-pw', 'bcrypt', false, true);
        $db->exec("INSERT INTO {rpos_iam_cache_undo} (person_id, username, at, tries) VALUES (70, 'old.closed', 1, 0)");
        $this->assertSame(['sent' => 1, 'left' => 0], RadianceIdAccount::send_undos($db, time()));
    }

    public function test_a_file_without_the_limiter_and_undo_tables_never_throws_inside_the_stores_catch(): void
    {
        $db = $this->retired_db();
        $db->pdo()->exec('DROP TABLE shop_rpos_iam_cache_tries');
        $db->pdo()->exec('DROP TABLE shop_rpos_iam_cache_undo');
        $people = (int) $db->value('SELECT COUNT(*) FROM {people}');
        $this->setting('lost_account', '1');
        try {
            $this->store($db)->save(null, $this->person('Kai'), ['username' => 'kai', 'password' => password_hash('kai-pw', PASSWORD_BCRYPT, ['cost' => 4]), 'hash_version' => 2, 'language' => '', 'language_code' => ''], ['home' => 'home']);
            $this->fail('no answer');
        } catch (RadianceIdAccountRefused $e) {
            $this->assertSame('later', $e->reason, 'the refusal, not a PDOException');
        }
        $this->setting('lost_account', null);
        $this->assertSame($people, (int) $db->value('SELECT COUNT(*) FROM {people}'), 'no reserved people row left behind');
        $this->assertFalse(RadianceIdAccount::undo_pending($db, 'kai'));
        $this->assertSame(['sent' => 0, 'left' => 0], RadianceIdAccount::send_undos($db, time()));
        // and the cache answers a wrong try without a limiter table
        $this->setting('down', '1');
        $this->assertSame([\Radiance\Auth::BAD_LOGIN, 0], \Radiance\Auth::attempt($db, 'carla', 'wrong'));
        $this->assertSame([\Radiance\Auth::OK, 3], \Radiance\Auth::attempt($db, 'carla', 'carla-pw'));
    }

    public function test_deleting_a_list_goes_one_person_at_a_time_and_stops_at_the_first_that_cannot_be_sent(): void
    {
        $db = $this->retired_db();
        $this->state()->exec('DELETE FROM people WHERE person = 5'); // Radiance ID doesn't have it: 409 unknown_person, the change waits
        $db->exec("INSERT INTO {grants} (permission_id, person_id, menu_group) VALUES ('home', 3, 'home'), ('home', 6, 'home')");
        try {
            $this->store($db)->delete([3, 5, 6]);
            $this->fail('stopped at the first that cannot be sent');
        } catch (RadianceIdAccountRefused $e) {
            $this->assertSame(1, $e->done);
        }
        $this->assertSame([1, 0, 0], array_map(fn (int $id) => (int) $db->value('SELECT deleted FROM {employees} WHERE person_id = :p', ['p' => $id]), [3, 5, 6]));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = 3'));
        $this->assertSame(1, (int) RadianceIdCache::row($db, 3)['deleted']);
        $this->assertContains('employee.deleted: carla · Radiance ID', self::activity($db));
        // the web's words
        \Radiance\Lang::load('rpos_iam');
        $this->assertSame("The account change can't be saved right now. Nothing was changed. Try again in a minute.", \Radiance\Lang::line('rpos_iam_account_later'));
    }

    public function test_the_new_password_step_declining_and_google_reset_write_first_too(): void
    {
        $db = $this->retired_db();
        $now = time();
        $db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at) VALUES (1, 3, 'h', 1, 99999999999)");
        // asked: updated "due"
        NewPassword::set($db, 3, $now);
        $this->assertSame('due', $this->state()->query('SELECT new_password FROM people WHERE person = 3')->fetchColumn());
        $this->assertTrue(NewPassword::due($db, 3));
        // declined: updated "declined"
        $this->assertTrue(NewPassword::decline($db, 3, $now, 'web'));
        $this->assertSame('declined', $this->state()->query('SELECT new_password FROM people WHERE person = 3')->fetchColumn());
        $this->assertSame('declined', RadianceIdCache::row($db, 3)['new_password']);
        NewPassword::set($db, 3, $now);
        // refused: nothing is written, the person is still asked
        $this->setting('down', '1');
        try {
            NewPassword::save($db, 3, 'carla-after', $now, 'web');
            $this->fail('refused');
        } catch (RadianceIdAccountRefused) {
            $this->assertTrue(NewPassword::due($db, 3));
            $this->assertSame(RadianceIdCache::MARKER, $db->value('SELECT password FROM {employees} WHERE person_id = 3'));
        }
        try {
            NewPassword::decline($db, 3, $now, 'web');
            $this->fail('refused');
        } catch (RadianceIdAccountRefused) {
            $this->assertTrue(NewPassword::due($db, 3));
        }
        $this->setting('down', null);
        // saved: password_set with new_password_due false; the tokens end; the answer is asked of nothing more
        NewPassword::save($db, 3, 'carla-after', $now, 'web');
        $this->assertFalse(NewPassword::due($db, 3));
        $this->assertSame('none', $this->state()->query('SELECT new_password FROM people WHERE person = 3')->fetchColumn());
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_device_people} WHERE person_id = 3 AND revoked_at IS NOT NULL'));
        $this->assertSame([\Radiance\Auth::OK, 3], \Radiance\Auth::attempt($db, 'carla', 'carla-after'));
        // Google's reset (through her open link: a reset needs the link it came from)
        $link = (int) \Radiance\GoogleLinks::link($db, 3, 'sub-carla', 'carla@example.com', 'web', date('Y-m-d H:i:s', $now))['link_id'];
        \Radiance\GoogleLinks::reset_password($db, 3, $link, 'carla-google', $now + 5);
        $this->assertSame([\Radiance\Auth::OK, 3], \Radiance\Auth::attempt($db, 'carla', 'carla-google'));
        $this->assertNoHashInEmployees($db);
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}'));
        $this->assertNoPlain($db, 'carla-after', 'carla-google');
    }

    public function test_the_file_stepping_back_during_the_call_writes_nothing_and_skipping_waits_at_once(): void
    {
        $db = $this->retired_db();
        // the entry lands only while the file is still retired
        RadianceIdCache::put($db, ['retired_at' => null]);
        $this->expectException(RadianceIdAccountRefused::class);
        try {
            RadianceIdAccount::land($db, null, time());
        } finally {
            RadianceIdCache::put($db, ['retired_at' => time()]);
            // 3 failures in a row: skipped for 60 s, the call is not made
            $db->exec('UPDATE {rpos_iam_decide} SET skip_until = :u', ['u' => time() + 60]);
            $before = count($this->calls('/iam/accounts/change'));
            try {
                RadianceIdAccount::first($db, 3, RadianceIdAccount::plan($db, 3, ['username' => 'carla.s'], time()), null, 'web', time());
            } catch (RadianceIdAccountRefused) {
                $this->assertCount($before, $this->calls('/iam/accounts/change'));
            }
        }
    }
}

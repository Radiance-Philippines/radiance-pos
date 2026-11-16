<?php
use Radiance\RadianceId;
use Radiance\RadianceIdCache;
use Radiance\RadianceIdPull;

/*
 * The cache and the pull, IAM P3a (T15; radiance-pos #366; core/RadianceIdCache, core/RadianceIdPull; migrations/0070; radianceph
 * docs/IAM.md §API (P3) 2, 3, 4, 12; PR #138):
 *   - the contract's fixed vectors: the cache box (key 2c x 32, nonce 2d x 24; a row with ANY plain column changed doesn't open), the seal
 *     key's public half and id (seed 2e x 32), and the signatures of a fixed pull and a fixed accounts/change request and a pull answer;
 *   - the check by kind (bcrypt, md5_wrapped, argon2id, NULL), the seal round trip, a damaged row's fingerprint "" in the check list;
 *   - a page applies whole or not at all; the row rule (a higher seq, missing, damaged, full); the shop following Radiance ID: a
 *     username, a deletion, the new-password state, a newer password_at that ends the person's tokens, but NOT an Argon2id upgrade;
 *   - the pull against the stand-in: paging by `more`, the counts reported and taken off, the nightly check passing and repairing,
 *     409 cache_ahead sending the newer rows back, seal_key; no hash in the shop file, the error log or the stand-in's log.
 */
require_once __DIR__ . '/IamP3Case.php';

final class RadianceIdCacheTest extends IamP3Case
{
    private static function secret(string $seed_byte): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat(hex2bin($seed_byte), 32)));
    }

    // ---- the fixed vectors ---------------------------------------------------------------------------------------------

    public function test_the_contracts_fixed_box_and_a_row_with_any_plain_column_changed_does_not_open(): void
    {
        $key = str_repeat("\x2c", 32);
        $row = ['person_id' => 5, 'username' => 'maria', 'deleted' => 0, 'paused' => 0, 'kind' => 'bcrypt', 'new_password' => 'none', 'password_at' => 1794787200, 'mfa' => 0, 'seq' => 1204, 'fp' => str_repeat('0', 64)];
        $this->assertSame('367944b9446b712c', RadianceIdCache::key_id($key));
        // IAM Ban (§API (Ban) 10): box version 2, `banned` the thirteenth line; the P3 contract's `c1.` box still opens while banned is 0
        $box = RadianceIdCache::seal_box($key, 'lmt', $row + ['banned' => 1], ['hash' => 'not-a-real-hash', 'totp' => null], str_repeat("\x2d", 24));
        $this->assertSame('c2.367944b9446b712c.LS0tLS0tLS0tLS0tLS0tLS0tLS0tLS0tdSgqqfjhtStZT3fVn2nhwopT/6209ahcm+sHEnMAi32+40k+8I1X6slE769o7yHPlcum5HUo', $box);
        $this->assertSame(['hash' => 'not-a-real-hash', 'totp' => null], RadianceIdCache::open_box($key, 'lmt', $row + ['banned' => 1], $box));
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', $row + ['banned' => 0], $box), 'banned 0 in the associated data: it does not open');
        $c1 = 'c1.367944b9446b712c.LS0tLS0tLS0tLS0tLS0tLS0tLS0tLS0tdSgqqfjhtStZT3fVn2nhwopT/6209ahcm+sHEnMAi32+40k+8I0PabQd3lGA8wWBfPg+KBPH';
        $this->assertSame(['hash' => 'not-a-real-hash', 'totp' => null], RadianceIdCache::open_box($key, 'lmt', $row + ['banned' => 0], $c1), 'the version-1 box still opens');
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', $row + ['banned' => 1], $c1), 'a c1 row with banned 1 is damaged');
        $box = RadianceIdCache::seal_box($key, 'lmt', $row, ['hash' => 'not-a-real-hash', 'totp' => null], str_repeat("\x2d", 24));
        $this->assertSame(['hash' => 'not-a-real-hash', 'totp' => null], RadianceIdCache::open_box($key, 'lmt', $row, $box));
        // every plain column is in the associated data: any one changed, and the box no longer opens
        foreach (['person_id' => 6, 'username' => 'Maria', 'deleted' => 1, 'paused' => 1, 'kind' => 'argon2id', 'new_password' => 'due', 'password_at' => 1794787201, 'mfa' => 1, 'seq' => 1205, 'fp' => str_repeat('1', 64), 'banned' => 1] as $column => $value) {
            $this->assertNull(RadianceIdCache::open_box($key, 'lmt', [$column => $value] + $row, $box), $column);
        }
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', ['kind' => null] + $row, $box), 'kind NULL');
        $this->assertNull(RadianceIdCache::open_box($key, 'other', $row, $box), 'another shop');
        $this->assertNull(RadianceIdCache::open_box(str_repeat("\x2b", 32), 'lmt', $row, $box), 'another key');
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', $row, 'c2.367944b9446b712c.' . base64_encode(random_bytes(60))), 'a damaged box');
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', $row, 'c2.0000000000000000.' . substr($box, 21)), 'another key id');
    }

    public function test_the_seal_keys_vector_and_the_seal_round_trip_with_the_admins_kind_of_seal(): void
    {
        $pair = sodium_crypto_box_seed_keypair(str_repeat("\x2e", 32));
        $this->assertSame('Ca2UW6oTCLQZhdj/6dJITGFskhrMrgXdzsBZM2mTC0w=', base64_encode(sodium_crypto_box_publickey($pair)));
        $this->assertSame('c3e8885385b630e6', RadianceIdCache::seal_id($pair));
        // sealed as the admin's code seals an entry's secrets: sodium_crypto_box_seal to the public half
        $sealed = base64_encode(sodium_crypto_box_seal('{"hash":"$2y$04$abc","totp":null}', sodium_crypto_box_publickey($pair)));
        $this->assertSame(['hash' => '$2y$04$abc', 'totp' => null], RadianceIdCache::open_sealed($sealed, $pair));
        $this->assertNull(RadianceIdCache::open_sealed($sealed, sodium_crypto_box_keypair()), 'another seal key');
        $this->assertNull(RadianceIdCache::open_sealed(base64_encode(sodium_crypto_box_seal('not json', sodium_crypto_box_publickey($pair))), $pair));
        $this->assertNull(RadianceIdCache::open_sealed('', $pair));
        // the host's own seal key file (tools/iam-keys.php --seal): 0600, the 64-byte pair, an id of 16 hex
        $file = self::$root . '/run/keys/iam-seal';
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $own = RadianceIdCache::seal_pair(self::$root);
        $this->assertNotNull($own);
        $this->assertSame(1, preg_match('/^[0-9a-f]{16}$/D', RadianceIdCache::seal_id($own)));
        chmod($file, 0644);
        $this->assertNull(RadianceIdCache::seal_pair(self::$root), 'readable by others');
        chmod($file, 0600);
    }

    public function test_the_fixed_pull_and_change_requests_and_a_pull_answer_have_the_contracts_signatures(): void
    {
        $secret = self::secret('2a');
        $pull = '{"v":1,"shop":"lmt","epoch":"6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64","cursor":1203,"seal_key":"c3e8885385b630e6","limit":100,"shop_step":"retired","fallbacks":{"cache":0,"cache_stale":0,"cache_missing":0,"change_wait":0},"at":1794787200}';
        $this->assertSame('5d7876ccc488483f457639291ded6a4f3c36267ce933b9b312205c47035fa9c8', hash('sha256', $pull));
        $h = RadianceId::headers('/iam/cache/pull', $pull, $secret, 1794787200, '00112233445566778899aabbccddeeff');
        $this->assertSame('9RCPnlewQdVZEAhI3p6aJ1xiR8x8Z-IZhC0vG_CqNjUIvlVxQazj8VgWg0GGqYpm8uMQfzcZ3oK29xDXLHQWAg', $h['X-Rid-Signature']);
        $this->assertSame('b600306cfa76723f', $h['X-Rid-Key']);
        $answer = '{"ok":true,"step":"retired","retired":true,"cursor":1203,"more":false,"full":false,"cache_seq":1203,"entries":[]}';
        $this->assertSame('sV7fVNH65OK-7OC6CHUTP1KeuGQ0djy7Y4tV16Y8o7vnLk2v32D3FnzXp5MzRYaQ8AsZECowIqANwNfeGnubDQ',
            RadianceId::sign(RadianceId::answer_message('00112233445566778899aabbccddeeff', 200, 1794787201, $answer), self::secret('2b')));
        $change = '{"v":1,"shop":"lmt","epoch":"6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64","seal_key":"c3e8885385b630e6","person":5,"changes":[{"type":"password_set","hash_version":2,"hash_sealed":"c2VhbGVk","password_at":1794787200,"new_password_due":false}],"by":2,"via":"web","at":1794787200}';
        $this->assertSame('f4f2bf5fd3bfd070eb24141d0a2d943118b6e9941fa8407615c73b81d90e6de6', hash('sha256', $change));
        $h = RadianceId::headers('/iam/accounts/change', $change, $secret, 1794787200, '00112233445566778899aabbccddeeff');
        $this->assertSame('bjwR8jEVLgA3HJJlsPDlKlo0VVagnCWvq-q7esUOa3U0CvDPAHYi22ul9S5cOEmAbnfLEyERLLqi6jPM3CLwAA', $h['X-Rid-Signature']);
        // the endpoints and their timeouts (§API (P3) 4, 5)
        $this->assertSame(['pull' => '/iam/cache/pull', 'account' => '/iam/accounts/change'], array_intersect_key(RadianceId::PATHS, ['pull' => 1, 'account' => 1]));
        $this->assertSame([10, 5], [RadianceId::TIMEOUTS['pull'], RadianceId::TIMEOUTS['account']]);
        foreach (['retired' => 409, 'not_retired' => 409, 'username_taken' => 409, 'unknown_person' => 409, 'closed' => 409, 'epoch_changed' => 409, 'cache_ahead' => 409, 'seal_key' => 422] as $error => $status) {
            $this->assertSame($status, RadianceId::ERRORS[$error][0], $error);
        }
    }

    // ---- checking a password against an entry ---------------------------------------------------------------------------

    public function test_a_password_is_checked_by_the_kind_of_its_hash_and_no_password_is_never_right(): void
    {
        $this->assertTrue(RadianceIdCache::verify('bcrypt', password_hash('pw-1', PASSWORD_BCRYPT, ['cost' => 4]), 'pw-1'));
        $this->assertFalse(RadianceIdCache::verify('bcrypt', password_hash('pw-1', PASSWORD_BCRYPT, ['cost' => 4]), 'pw-2'));
        $this->assertTrue(RadianceIdCache::verify('md5_wrapped', password_hash(md5('pw-1'), PASSWORD_BCRYPT, ['cost' => 4]), 'pw-1'));
        $this->assertFalse(RadianceIdCache::verify('md5_wrapped', password_hash(md5('pw-1'), PASSWORD_BCRYPT, ['cost' => 4]), md5('pw-1')), 'the md5 itself is not the password');
        $argon = password_hash('pw-1', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $this->assertTrue(RadianceIdCache::verify('argon2id', $argon, 'pw-1'));
        $this->assertFalse(RadianceIdCache::verify('argon2id', $argon, 'pw-2'));
        $this->assertFalse(RadianceIdCache::verify(null, password_hash('pw-1', PASSWORD_BCRYPT, ['cost' => 4]), 'pw-1'));
        $this->assertFalse(RadianceIdCache::verify('bcrypt', null, 'pw-1'));
        $this->assertFalse(RadianceIdCache::verify('bcrypt', '', ''));
        $this->assertFalse(RadianceIdCache::verify('rot13', 'x', 'x'));
        $this->assertTrue(RadianceIdCache::can_check('argon2id'));
        $this->assertFalse(RadianceIdCache::can_check('rot13'));
    }

    // ---- a page, the row rule, following ---------------------------------------------------------------------------------

    /** @return array<string, mixed> a wire entry, its secret sealed to $pair */
    private static function entry(string $pair, int $person, string $username, int $seq, array $set = [], ?string $hash = 'x-hash'): array
    {
        $entry = $set + ['seq' => $seq, 'person' => $person, 'username' => $username, 'deleted' => false, 'paused' => false, 'kind' => 'bcrypt', 'password_at' => 1794787200, 'new_password' => 'none', 'mfa' => false];
        $entry['fp'] = hash('sha256', $username . $seq . ($entry['paused'] ? 'p' : ''));
        $entry['secret_sealed'] = base64_encode(sodium_crypto_box_seal((string) json_encode(['hash' => $hash, 'totp' => null]), sodium_crypto_box_publickey($pair)));

        return $entry;
    }

    private function cache(): array
    {
        $db = $this->db();
        $key = RadianceIdCache::make_key(self::$root, self::SLUG, true);
        $pair = sodium_crypto_box_keypair();

        return [$db, $key, $pair];
    }

    public function test_a_page_applies_whole_or_not_at_all(): void
    {
        [$db, $key, $pair] = $this->cache();
        $good = self::entry($pair, 2, 'olivia', 10);
        $broken = self::entry($pair, 3, 'carla', 11);
        $broken['secret_sealed'] = base64_encode(sodium_crypto_box_seal('{"hash":"y","totp":null}', sodium_crypto_box_publickey(sodium_crypto_box_keypair()))); // another seal key: doesn't open
        $thrown = null;
        try {
            RadianceIdCache::apply_page($db, 'lmt', $key, $pair, ['cursor' => 11, 'entries' => [$good, $broken]], 1000);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertSame(0, RadianceIdCache::rows_count($db), 'nothing of the page was taken');
        $this->assertSame(0, (int) RadianceIdCache::state($db)['cursor']);
        $this->assertStringNotContainsString('hash', $thrown->getMessage());
        // an entry that doesn't parse: the same
        $bad = $good;
        $bad['fp'] = 'short';
        $this->expectException(\RuntimeException::class);
        try {
            RadianceIdCache::apply_page($db, 'lmt', $key, $pair, ['cursor' => 10, 'entries' => [$bad]], 1000);
        } finally {
            $this->assertSame(0, RadianceIdCache::rows_count($db));
        }
    }

    public function test_the_row_rule_a_higher_seq_missing_damaged_and_full(): void
    {
        [$db, $key, $pair] = $this->cache();
        $apply = fn (array $entries, bool $full = false): array => RadianceIdCache::apply_page($db, 'lmt', $key, $pair, ['cursor' => max(array_column($entries, 'seq')), 'full' => $full, 'entries' => $entries], 1000);
        $this->assertSame(['applied' => 1, 'skipped' => 0], $apply([self::entry($pair, 2, 'olivia', 10, [], 'hash-ten')]), 'missing: taken');
        $this->assertSame(['applied' => 0, 'skipped' => 1], $apply([self::entry($pair, 2, 'olivia', 9, ['paused' => true], 'hash-nine')]), 'a lower seq is skipped');
        $this->assertSame(['applied' => 0, 'skipped' => 1], $apply([self::entry($pair, 2, 'olivia', 10, ['paused' => true], 'hash-ten-b')]), 'the same seq is skipped (a change put it there already)');
        $this->assertSame(0, (int) RadianceIdCache::row($db, 2)['paused']);
        $this->assertSame(['applied' => 1, 'skipped' => 0], $apply([self::entry($pair, 2, 'olivia', 11, ['paused' => true], 'hash-eleven')]), 'a higher seq replaces');
        $row = RadianceIdCache::row($db, 2);
        $this->assertSame(1, (int) $row['paused']);
        $this->assertSame(['hash' => 'hash-eleven', 'totp' => null], RadianceIdCache::open_box($key, 'lmt', $row, (string) $row['box']));
        // a damaged row (a plain column edited: the pause taken off) is replaced by the same seq, never used
        $db->exec('UPDATE {rpos_iam_cache} SET paused = 0 WHERE person_id = 2');
        $this->assertNull(RadianceIdCache::open_box($key, 'lmt', RadianceIdCache::row($db, 2), (string) RadianceIdCache::row($db, 2)['box']));
        $this->assertSame(['applied' => 1, 'skipped' => 0], $apply([self::entry($pair, 2, 'olivia', 11, ['paused' => true], 'hash-eleven')]), 'damaged: replaced');
        $this->assertSame(1, (int) RadianceIdCache::row($db, 2)['paused']);
        // full replaces even a lower seq
        $this->assertSame(['applied' => 1, 'skipped' => 0], $apply([self::entry($pair, 2, 'olivia', 5, [], 'hash-five')], true));
        $this->assertSame(5, (int) RadianceIdCache::row($db, 2)['seq']);
    }

    public function test_the_shop_follows_radiance_id_for_what_both_keep_but_an_argon2id_upgrade_ends_nothing(): void
    {
        [$db, $key, $pair] = $this->cache();
        RadianceIdCache::put($db, ['retired_at' => 1000]);
        $db->exec('UPDATE {employees} SET password = :m, hash_version = 0', ['m' => RadianceIdCache::MARKER]);
        $db->exec("INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at) VALUES (1, 2, 'h', 1, 99999999999), (1, 3, 'h', 1, 99999999999)");
        $db->exec("INSERT INTO {rpos_person_auth} (person_id, password_at) VALUES (2, '2026-11-01 08:00:00'), (3, '2026-11-01 08:00:00')");
        $apply = fn (array $entries): array => RadianceIdCache::apply_page($db, 'lmt', $key, $pair, ['cursor' => max(array_column($entries, 'seq')), 'entries' => $entries], 2000);
        $at = (int) strtotime('2026-11-01 08:00:00');
        // an Argon2id upgrade: a new seq, the same password_at: nothing ends
        $apply([self::entry($pair, 2, 'olivia', 20, ['kind' => 'argon2id', 'password_at' => $at])]);
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_device_people} WHERE person_id = 2 AND revoked_at IS NOT NULL'));
        // a newer password_at (a reset made centrally): the person's device tokens end, as a reset at the shop ends them
        $apply([self::entry($pair, 2, 'olivia', 21, ['password_at' => $at + 600])]);
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {rpos_device_people} WHERE person_id = 2 AND revoked_at IS NOT NULL'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_device_people} WHERE person_id = 3 AND revoked_at IS NOT NULL'), 'only that person');
        // a username: the shop follows; unless another employee here has it
        $apply([self::entry($pair, 3, 'carla.c', 22)]);
        $this->assertSame('carla.c', $db->value('SELECT username FROM {employees} WHERE person_id = 3'));
        $apply([self::entry($pair, 3, 'OLIVIA', 23)]);
        $this->assertSame('carla.c', $db->value('SELECT username FROM {employees} WHERE person_id = 3'), 'taken here (any case): left as it is');
        // the new-password state: due, declined, none
        $apply([self::entry($pair, 3, 'carla.c', 24, ['new_password' => 'due'])]);
        $this->assertNotNull($db->value('SELECT new_password_due FROM {rpos_person_auth} WHERE person_id = 3'));
        $apply([self::entry($pair, 3, 'carla.c', 25, ['new_password' => 'declined'])]);
        $this->assertNull($db->value('SELECT new_password_due FROM {rpos_person_auth} WHERE person_id = 3'));
        $this->assertNotNull($db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 3'));
        $apply([self::entry($pair, 3, 'carla.c', 26, ['new_password' => 'none'])]);
        $this->assertNull($db->value('SELECT new_password_declined FROM {rpos_person_auth} WHERE person_id = 3'));
        // a deletion: the shop's own Delete (grants removed)
        $db->exec("INSERT INTO {grants} (permission_id, person_id, menu_group) VALUES ('home', 3, 'home')");
        $apply([self::entry($pair, 3, 'carla.c', 27, ['deleted' => true, 'kind' => null], null)]);
        $this->assertSame(1, (int) $db->value('SELECT deleted FROM {employees} WHERE person_id = 3'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = 3'));
        $log = implode("\n", self::activity($db));
        $this->assertStringContainsString('iam.followed: carla.c', $log);
        $this->assertStringNotContainsString('x-hash', $log);
    }

    public function test_the_check_list_sends_a_damaged_row_with_an_empty_fingerprint(): void
    {
        [$db, $key, $pair] = $this->cache();
        RadianceIdCache::apply_page($db, 'lmt', $key, $pair, ['cursor' => 31, 'entries' => [self::entry($pair, 2, 'olivia', 30), self::entry($pair, 3, 'carla', 31)]], 1000);
        $list = RadianceIdCache::check_list($db, 'lmt', $key);
        $this->assertSame([[2, 30, hash('sha256', 'olivia30')], [3, 31, hash('sha256', 'carla31')]], $list);
        $db->exec("UPDATE {rpos_iam_cache} SET username = 'carla.x' WHERE person_id = 3");
        $this->assertSame([[2, 30, hash('sha256', 'olivia30')], [3, 31, '']], RadianceIdCache::check_list($db, 'lmt', $key));
        // due: the first run after 02:00 Manila, or over 24 hours since the last
        $day = (int) (new DateTimeImmutable('2026-11-16 02:30:00', new DateTimeZone('Asia/Manila')))->getTimestamp();
        RadianceIdCache::put($db, ['check_sent_at' => $day - 86400 + 3600]);
        $this->assertTrue(RadianceIdCache::check_due($db, $day));
        RadianceIdCache::put($db, ['check_sent_at' => $day - 600]);
        $this->assertFalse(RadianceIdCache::check_due($db, $day + 3600));
        $this->assertTrue(RadianceIdCache::check_due($db, $day + 86400 + 1), 'over 24 hours');
        $this->assertFalse(RadianceIdCache::check_due($db, (int) (new DateTimeImmutable('2026-11-16 01:00:00', new DateTimeZone('Asia/Manila')))->getTimestamp() - 3600 + 3600));
    }

    // ---- the pull against Radiance ID -----------------------------------------------------------------------------------

    public function test_a_pull_pages_by_more_reports_the_counts_and_the_nightly_check_passes_and_repairs(): void
    {
        $db = $this->retired_db();
        $before = RadianceIdCache::rows_count($db);
        $this->assertSame(4, $before);
        // 130 more people in Radiance ID: two pages (100, then 30)
        for ($i = 0; $i < 130; $i++) {
            $this->rid_person(100 + $i, 'bulk' . $i, null);
        }
        $now = time();
        RadianceIdCache::put($db, ['c_cache' => 3, 'c_change_wait' => 1]);
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now);
        $this->assertNull($r['stopped']);
        $this->assertSame(130, $r['applied']);
        $this->assertSame(2, $r['pages']);
        $this->assertSame($before + 130, RadianceIdCache::rows_count($db));
        $state = RadianceIdCache::state($db);
        $this->assertSame((int) $this->state()->query('SELECT cache_seq FROM shops')->fetchColumn(), (int) $state['cursor']);
        $this->assertSame($now, (int) $state['pulled_at']);
        // the report: the counts went on the first page and were taken off when acknowledged
        $pulls = $this->state()->query("SELECT fallbacks FROM pulls WHERE shop_step = 'retired' ORDER BY id DESC")->fetchAll();
        $this->assertSame(['cache' => 3, 'cache_stale' => 0, 'cache_missing' => 0, 'change_wait' => 1], json_decode((string) $pulls[1]['fallbacks'], true));
        $this->assertSame(['cache' => 0, 'cache_stale' => 0, 'cache_missing' => 0, 'change_wait' => 0], RadianceIdCache::counts($db));
        // the nightly check passes: checked_at set, and the rows sent were the cache's own
        $passed = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now + 5, ['check' => true]);
        $this->assertTrue($passed['passed']);
        $this->assertSame($now + 5, (int) RadianceIdCache::state($db)['checked_at']);
        $this->assertSame($before + 130, (int) $this->state()->query('SELECT check_rows FROM pulls WHERE check_rows IS NOT NULL ORDER BY id DESC')->fetchColumn());
        // a damaged row (a pause taken off by hand) does not pass; the same pull repairs it ("full")
        $this->rid_set(3, ['paused' => 1]);
        RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now + 6);
        $this->assertSame(1, (int) RadianceIdCache::row($db, 3)['paused']);
        $db->exec('UPDATE {rpos_iam_cache} SET paused = 0 WHERE person_id = 3');
        RadianceIdCache::put($db, ['checked_at' => 0]);
        $failed = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now + 7, ['check' => true]);
        $this->assertFalse($failed['passed']);
        $this->assertSame(0, (int) RadianceIdCache::state($db)['checked_at'], 'checked_at is set only on passed: true');
        $this->assertSame(1, (int) RadianceIdCache::row($db, 3)['paused'], 'repaired by the same pull');
        $this->assertNotNull(RadianceIdCache::open_box((string) RadianceIdCache::read_key(self::$root, 'lmt'), 'lmt', RadianceIdCache::row($db, 3), (string) RadianceIdCache::row($db, 3)['box']));
        $this->assertNoPlain($db, 'olivia-pw', 'carla-pw', 'legacy-pw', 'dora-pw');
    }

    public function test_a_failed_nightly_check_is_retried_check_sent_at_is_set_only_after_a_signed_answer(): void
    {
        $db = $this->retired_db();
        $now = time();
        $this->setting('down', '1');
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now, ['check' => true]);
        $this->assertSame('untrusted', $r['stopped']);
        $this->assertSame(0, (int) RadianceIdCache::state($db)['check_sent_at'], 'no signed answer: the check is still due');
        $this->assertTrue(RadianceIdCache::check_due($db, $now));
        $this->setting('down', null);
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now + 1, ['check' => true]);
        $this->assertTrue($r['passed']);
        $this->assertSame($now + 1, (int) RadianceIdCache::state($db)['check_sent_at']);
    }

    public function test_check_sent_at_is_set_only_when_the_reply_is_ok_not_after_a_signed_error(): void
    {
        $db = $this->retired_db();
        $now = time();
        foreach ([[500, 'boom'], [429, 'rate_limited'], [409, 'epoch_changed'], [503, 'not_set_up'], [422, 'seal_key']] as [$status, $error]) {
            $this->setting('force', json_encode(['status' => $status, 'error' => $error]));
            $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now, ['check' => true]);
            $this->assertNotNull($r['stopped'], $error);
            $this->assertSame(0, (int) RadianceIdCache::state($db)['check_sent_at'], "$error: the check is still due");
        }
        $this->assertTrue(RadianceIdPull::run($db, 'lmt', self::$root, 'retired', $now + 1, ['check' => true])['passed']);
        $this->assertSame($now + 1, (int) RadianceIdCache::state($db)['check_sent_at']);
    }

    public function test_cache_ahead_sends_the_newer_rows_back_as_made_through_restore_then_pulls_from_zero(): void
    {
        $db = $this->retired_db();
        // Radiance ID went back: its numbers are lower than the cache's (a row at 99 that it never saw)
        $key = (string) RadianceIdCache::read_key(self::$root, 'lmt');
        $row = RadianceIdCache::row($db, 3);
        $new = ['person_id' => 3, 'seq' => 99] + $row;
        $new['box'] = RadianceIdCache::seal_box($key, 'lmt', $new, ['hash' => password_hash('carla-restored', PASSWORD_BCRYPT, ['cost' => 4]), 'totp' => null]);
        $db->exec('UPDATE {rpos_iam_cache} SET seq = 99, box = :b WHERE person_id = 3', ['b' => $new['box']]);
        RadianceIdCache::put($db, ['cursor' => 99]);
        $db->exec("UPDATE {people} SET first_name = 'Carla', last_name = 'Cruz' WHERE person_id = 3");
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', time());
        $this->assertNull($r['stopped']);
        $this->assertSame(1, $r['restored']);
        $calls = $this->state()->query('SELECT person, via, types FROM account_calls')->fetchAll();
        $this->assertSame([['person' => 3, 'via' => 'restore', 'types' => 'made']], $calls);
        $rid = $this->state()->query('SELECT name, kind FROM people WHERE person = 3')->fetch();
        $this->assertSame('bcrypt', $rid['kind']);
        $this->assertTrue(password_verify('carla-restored', (string) $this->state()->query('SELECT hash FROM people WHERE person = 3')->fetchColumn()), 'the hash came back from the box');
        $this->assertGreaterThanOrEqual(1, (int) $this->state()->query("SELECT COUNT(*) FROM pulls WHERE cursor = 0 AND shop_step = 'retired'")->fetchColumn(), 'then a pull from 0');
        $this->assertNoPlain($db, 'carla-restored');
    }

    public function test_a_pull_that_radiance_id_refuses_stops_and_a_wrong_seal_key_is_422(): void
    {
        $db = $this->retired_db();
        $this->setting('force', json_encode(['status' => 422, 'error' => 'seal_key']));
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', time());
        $this->assertSame('seal_key', $r['stopped']);
        $this->setting('answer', 'bad_signature');
        $r = RadianceIdPull::run($db, 'lmt', self::$root, 'retired', time());
        $this->assertSame('untrusted', $r['stopped']);
        $this->setting('answer', null);
        $this->setting('down', '1');
        $this->assertSame('untrusted', RadianceIdPull::run($db, 'lmt', self::$root, 'retired', time())['stopped'], 'an unsigned 503 is untrusted');
        $this->setting('down', null);
        // a shop Radiance ID has not set to retired: 409 not_retired
        $this->state()->exec("UPDATE shops SET retired_in_effect = 0");
        $this->setting('step', 'decide');
        $this->assertSame('not_retired', RadianceIdPull::run($db, 'lmt', self::$root, 'retired', time())['stopped']);
        // that signed answer's step is remembered: the cron steps back on it
        $this->assertSame('decide', RadianceIdCache::state($db)['signed_step']);
    }
}

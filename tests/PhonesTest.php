<?php
use PHPUnit\Framework\TestCase;
use Radiance\Phones;

/*
 * The phones linked to the shop's people (#172, #194, core/Phones, migrations 0027 and 0034): a one-time code good for
 * 10 minutes and once; linking with a key made here as a phone makes its own (EC P-256); one phone per person; a phone
 * that must wait for approval waits, an approved one works; every request signed, within ±120 s, accepted once; a
 * revoked phone, or a deleted employee's, refused. On a scratch file with migrations 0027 and 0034 (prefixed, as the
 * tests' shop is).
 */
final class PhonesTest extends TestCase
{
    /** an owner or admin approving (core/Phones checks only that it is not the person themself) */
    private const ADMIN = 9;
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-phones-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('phonestest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        // the two shop tables a phone's checks read, then migration 0027 itself, prefixed as the tests' shop is
        $pdo->exec('CREATE TABLE shop_people (person_id INTEGER PRIMARY KEY AUTOINCREMENT, first_name TEXT, last_name TEXT)');
        $pdo->exec('CREATE TABLE shop_employees (person_id INTEGER PRIMARY KEY, username TEXT, deleted INTEGER NOT NULL DEFAULT 0)');
        foreach (['0027_phones.sql', '0034_phone_approval.sql'] as $migration) {
            $pdo->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $migration)));
        }
        $pdo->exec("INSERT INTO shop_people (first_name, last_name) VALUES ('Carla', 'Cruz')");
        $pdo->exec("INSERT INTO shop_employees (person_id, username) VALUES (" . (int) $pdo->lastInsertId() . ", 'carla')");
    }

    protected function tearDown(): void
    {
        $this->db = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    private function carla(): int
    {
        return (int) $this->db->value("SELECT person_id FROM {employees} WHERE username = 'carla'");
    }

    /** A phone's key: [private key, the public key as base64 DER] */
    private static function phone_key(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $pem = openssl_pkey_get_details($key)['key'];

        return [$key, preg_replace('/-----[^-]+-----|\s/', '', $pem)];
    }

    private static function sign(\OpenSSLAsymmetricKey $key, string $method, string $uri, int $time, string $body): string
    {
        openssl_sign($method . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body), $sig, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($sig);
    }

    private function linked(): array
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $code = Phones::make_link($this->db, $this->carla(), 1, $now);
        [$key, $public] = self::phone_key();
        $r = Phones::link($this->db, ['code' => $code, 'public_key' => $public, 'model' => 'Pixel 9', 'android' => '16', 'app_version' => '0.1.0'], [], $now->modify('+1 minute'));

        return [$r, $key, $code];
    }

    public function test_a_code_links_one_phone_once_within_ten_minutes(): void
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $code = Phones::make_link($this->db, $this->carla(), 1, $now);
        $this->assertMatchesRegularExpression(Phones::CODE, $code);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_phone_links} WHERE code_hash = :c', ['c' => $code]), 'kept hashed only');
        $this->assertSame('https://posv3.radianceph.com/pgt/api/v1/link?code=' . $code, Phones::link_url('https://posv3.radianceph.com/pgt/', $code));

        [, $public] = self::phone_key();
        $this->assertSame('code_expired', Phones::link($this->db, ['code' => $code, 'public_key' => $public], [], $now->modify('+11 minutes'))['error']);
        $this->assertSame('code', Phones::link($this->db, ['code' => str_repeat('A', 24), 'public_key' => $public], [], $now)['error']);
        $this->assertSame('public_key', Phones::link($this->db, ['code' => $code, 'public_key' => base64_encode('not a key')], [], $now)['error']);

        $r = Phones::link($this->db, ['code' => $code, 'public_key' => $public, 'model' => 'Pixel 9'], [], $now->modify('+2 minutes'));
        $this->assertTrue($r['ok']);
        $this->assertSame($this->carla(), $r['person_id']);
        $this->assertSame('', $r['attested'], 'no attestation chain: linked, not proven');
        $this->assertSame('no attestation', $r['reason']);
        $this->assertSame('code_used', Phones::link($this->db, ['code' => $code, 'public_key' => $public], [], $now->modify('+3 minutes'))['error']);
        $this->assertSame('Pixel 9', Phones::of($this->db, $this->carla())['model']);
    }

    /** Aikido: two requests with one QR at once: the code is claimed under the write lock, the second links nothing */
    public function test_a_code_used_while_a_link_was_checking_it_links_nothing(): void
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $code = Phones::make_link($this->db, $this->carla(), 1, $now);
        [, $mine] = self::phone_key();
        [, $theirs] = self::phone_key();
        $first = null;
        // the other request links between this one's check of the code and its write
        $race = function () use ($code, $theirs, $now, &$first): bool {
            $first = Phones::link($this->db, ['code' => $code, 'public_key' => $theirs], [], $now->modify('+1 minute'));

            return false;
        };
        $second = Phones::link($this->db, ['code' => $code, 'public_key' => $mine], [], $now->modify('+1 minute'), null, null, [Phones::PACKAGE], $race);
        $this->assertTrue($first['ok']);
        $this->assertSame(['ok' => false, 'error' => 'code_used'], $second);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_phones}'));
        $this->assertSame($first['phone_id'], (int) $this->db->value('SELECT used_by_phone FROM {rpos_phone_links}'));
    }

    public function test_one_phone_per_person(): void
    {
        [$first] = $this->linked();
        [$second] = $this->linked();
        $this->assertNotSame($first['phone_id'], $second['phone_id']);
        $this->assertSame($second['phone_id'], (int) Phones::of($this->db, $this->carla())['phone_id']);
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $first['phone_id']]));
    }

    public function test_a_signature_with_s_flipped_is_the_same_request(): void
    {
        // (r, s) and (r, n - s) both verify; the second is the first replayed (Aikido: Improper Authentication)
        [$r, $key] = $this->linked();
        $now = 1793430000;
        $uri = '/pgt/api/v1/scan';
        $body = '{"code":"4800016644115","to":"register"}';
        $der = base64_decode(self::sign($key, 'POST', $uri, $now, $body));
        $flipped = self::flip_s($der);
        $this->assertNotSame($der, $flipped);
        $public = openssl_pkey_get_public((string) $this->db->value('SELECT public_key FROM {rpos_phones} WHERE phone_id = :id', ['id' => $r['phone_id']]));
        $message = "POST\n" . $uri . "\n" . $now . "\n" . hash('sha256', $body);
        $this->assertSame(1, openssl_verify($message, $flipped, $public, OPENSSL_ALGO_SHA256), 'the other form verifies too');
        $this->assertSame(Phones::canonical_sig($der), Phones::canonical_sig($flipped));
        $headers = fn (string $sig): array => ['phone' => (string) $r['phone_id'], 'time' => (string) $now, 'sig' => base64_encode($sig)];
        $this->assertTrue(Phones::verify($this->db, 'POST', $uri, $body, $headers($der), $now + 1)['ok']);
        $this->assertSame('replay', Phones::verify($this->db, 'POST', $uri, $body, $headers($flipped), $now + 2)['error']);
    }

    /** The same ECDSA P-256 signature with s as n - s, DER-encoded again */
    private static function flip_s(string $der): string
    {
        $len = ord($der[3]);
        $r = substr($der, 4, $len);
        $s = substr($der, 4 + $len + 2, ord($der[4 + $len + 1]));
        $n = '115792089210356248762697446949407573529996955224135760342422259061068512044369';
        $s_dec = '0';
        foreach (str_split($s) as $c) {
            $s_dec = bcadd(bcmul($s_dec, '256'), (string) ord($c));
        }
        $other = bcsub(bcsub($n, '0'), $s_dec);
        $bytes = '';
        while (bccomp($other, '0') > 0) {
            $bytes = chr((int) bcmod($other, '256')) . $bytes;
            $other = bcdiv($other, '256', 0);
        }
        $int = static fn (string $v): string => "\x02" . chr(strlen(ord($v[0]) > 127 ? "\x00" . $v : $v)) . (ord($v[0]) > 127 ? "\x00" . $v : $v);
        $body = $int(ltrim($r, "\x00") === '' ? "\x00" : ltrim($r, "\x00")) . $int(ltrim($bytes, "\x00"));

        return "\x30" . chr(strlen($body)) . $body;
    }

    public function test_every_request_is_signed_in_time_and_accepted_once(): void
    {
        [$r, $key] = $this->linked();
        $now = 1793430000;
        $uri = '/pgt/api/v1/scan';
        $body = '{"code":"4800016644115","to":"register"}';
        $headers = ['phone' => (string) $r['phone_id'], 'time' => (string) $now, 'sig' => self::sign($key, 'POST', $uri, $now, $body)];
        $ok = Phones::verify($this->db, 'POST', $uri, $body, $headers, $now + 5);
        $this->assertTrue($ok['ok']);
        $this->assertSame($this->carla(), (int) $ok['phone']['person_id']);
        $this->assertSame('replay', Phones::verify($this->db, 'POST', $uri, $body, $headers, $now + 6)['error']);

        $fresh = fn (int $t, string $b = '{}', string $u = '/pgt/api/v1/me'): array => ['phone' => (string) $r['phone_id'], 'time' => (string) $t, 'sig' => self::sign($key, 'GET', $u, $t, $b)];
        $this->assertSame('clock', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', $fresh($now - 121), $now)['error']);
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{"x":1}', $fresh($now + 1), $now)['error'], 'another body');
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/kxp/api/v1/me', '{}', $fresh($now + 2), $now)['error'], 'another address');
        [$other] = self::phone_key();
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', ['phone' => (string) $r['phone_id'], 'time' => (string) $now, 'sig' => self::sign($other, 'GET', '/pgt/api/v1/me', $now, '{}')], $now)['error'], 'another key');
        $this->assertSame('unsigned', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', [], $now)['error']);
        $this->assertTrue(Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', $fresh($now + 3), $now)['ok']);
        $this->assertNotNull($this->db->value('SELECT last_seen_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $r['phone_id']]));
    }

    public function test_a_revoked_phone_or_a_deleted_employee_is_refused(): void
    {
        [$r, $key] = $this->linked();
        $now = 1793430000;
        $h = fn (int $t): array => ['phone' => (string) $r['phone_id'], 'time' => (string) $t, 'sig' => self::sign($key, 'GET', '/pgt/api/v1/me', $t, '')];
        $this->db->pdo()->exec("UPDATE shop_employees SET deleted = 1 WHERE username = 'carla'");
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now), $now)['error']);
        $this->db->pdo()->exec("UPDATE shop_employees SET deleted = 0 WHERE username = 'carla'");
        $this->assertTrue(Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now + 1), $now)['ok']);
        $this->assertTrue(Phones::revoke($this->db, $r['phone_id'], 1, new DateTimeImmutable('now')));
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now + 2), $now)['error']);
        $this->assertNull(Phones::of($this->db, $this->carla()));
    }

    /** Aikido: a Radiance ID ban ends the phone's API too, while the ban list counts */
    public function test_a_person_banned_in_radiance_id_is_refused_on_their_phone(): void
    {
        [$r, $key] = $this->linked();
        $now = 1793430000;
        $h = fn (int $t): array => ['phone' => (string) $r['phone_id'], 'time' => (string) $t, 'sig' => self::sign($key, 'GET', '/pgt/api/v1/me', $t, '')];
        $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', 'CREATE TABLE "rpos_iam_banned" ("person_id" INTEGER PRIMARY KEY, "since" INTEGER NOT NULL, "how" TEXT NOT NULL)'));
        $this->db->pdo()->exec("INSERT INTO shop_rpos_iam_banned VALUES (" . $this->carla() . ", 1, 'list')");
        \Radiance\RadianceIdBans::forget();
        $env = $GLOBALS['rpos_env'] ?? null;
        try {
            $this->assertTrue(Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now), $now)['ok'], 'the list does not count while Radiance ID is off');
            $GLOBALS['rpos_env'] = ['RADIANCE_ID' => 'decide'] + ($env ?? []);
            $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now + 1), $now)['error']);
        } finally {
            $GLOBALS['rpos_env'] = $env;
            \Radiance\RadianceIdBans::forget();
        }
    }

    public function test_a_waiting_phone_is_approved_or_rejected_by_someone_else_and_the_approved_one_stays_meanwhile(): void
    {
        [$first] = $this->linked();
        $this->assertFalse($first['waiting'], 'no rule asked to wait: approved at once (the demo seed, the tests)');
        $now = new DateTimeImmutable('2026-10-31 11:00:00');
        $waits = static fn (int $person): bool => true;
        [, $public] = self::phone_key();
        $second = Phones::link($this->db, ['code' => Phones::make_link($this->db, $this->carla(), $this->carla(), $now), 'public_key' => $public, 'model' => 'Redmi 13'], [], $now, null, null, [Phones::PACKAGE], $waits);
        $this->assertTrue($second['ok'] && $second['waiting']);
        $this->assertSame($first['phone_id'], (int) Phones::of($this->db, $this->carla())['phone_id'], 'the approved phone works while the new one waits');
        $this->assertSame($second['phone_id'], (int) Phones::waiting_of($this->db, $this->carla())['phone_id']);
        // a newer one waiting replaces the one waiting before
        [, $public] = self::phone_key();
        $third = Phones::link($this->db, ['code' => Phones::make_link($this->db, $this->carla(), $this->carla(), $now), 'public_key' => $public, 'model' => 'Pixel 9a'], [], $now->modify('+1 minute'), null, null, [Phones::PACKAGE], $waits);
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $second['phone_id']]));
        $this->assertFalse(Phones::approve($this->db, $second['phone_id'], self::ADMIN, $now), 'replaced: nothing to approve');
        $this->assertFalse(Phones::approve($this->db, $third['phone_id'], $this->carla(), $now), 'never by the person themself');
        $this->assertTrue(Phones::approve($this->db, $third['phone_id'], self::ADMIN, $now->modify('+2 minutes')));
        $this->assertSame($third['phone_id'], (int) Phones::of($this->db, $this->carla())['phone_id']);
        $this->assertNull(Phones::waiting_of($this->db, $this->carla()));
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $first['phone_id']]), 'one phone per person');
        $this->assertSame(['0', (string) self::ADMIN], array_map('strval', array_values($this->db->row('SELECT waiting, approved_by FROM {rpos_phones} WHERE phone_id = :id', ['id' => $third['phone_id']]))));
        // rejected: revoked, marked; the approved one untouched
        [, $public] = self::phone_key();
        $fourth = Phones::link($this->db, ['code' => Phones::make_link($this->db, $this->carla(), $this->carla(), $now), 'public_key' => $public], [], $now->modify('+3 minutes'), null, null, [Phones::PACKAGE], $waits);
        $this->assertTrue(Phones::reject($this->db, $fourth['phone_id'], self::ADMIN, $now->modify('+4 minutes')));
        $this->assertFalse(Phones::reject($this->db, $fourth['phone_id'], self::ADMIN, $now->modify('+5 minutes')), 'once');
        $this->assertSame('1', (string) $this->db->value('SELECT rejected FROM {rpos_phones} WHERE phone_id = :id', ['id' => $fourth['phone_id']]));
        $this->assertSame($third['phone_id'], (int) Phones::of($this->db, $this->carla())['phone_id']);
        $this->assertFalse(Phones::reject($this->db, $third['phone_id'], self::ADMIN, $now), 'an approved phone is unlinked, never rejected');
    }

    public function test_the_signers_file_keeps_the_debug_key_off_the_live_shops(): void
    {
        $this->assertSame([], array_diff(Phones::signers(true), Phones::signers(false)));
        foreach (Phones::signers(false) as $s) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $s);
        }
    }
}

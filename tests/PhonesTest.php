<?php
use PHPUnit\Framework\TestCase;
use Radiance\Phones;

/*
 * The phones linked to the shop's people (#172, core/Phones, migration 0027): a one-time code good for 10 minutes and
 * once; linking with a key made here as a phone makes its own (EC P-256); one phone per person; every request signed,
 * within ±120 s, accepted once; a revoked phone, or a deleted employee's, refused. On a scratch file with migration 0027
 * (prefixed, as the tests' shop is).
 */
final class PhonesTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-phones-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('phonestest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        // the two OSPOS tables a phone's checks read, then migration 0027 itself, prefixed as the tests' shop is
        $pdo->exec('CREATE TABLE ospos_people (person_id INTEGER PRIMARY KEY AUTOINCREMENT, first_name TEXT, last_name TEXT)');
        $pdo->exec('CREATE TABLE ospos_employees (person_id INTEGER PRIMARY KEY, username TEXT, deleted INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec(str_replace('"rpos_', '"ospos_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/0027_phones.sql')));
        $pdo->exec("INSERT INTO ospos_people (first_name, last_name) VALUES ('Carla', 'Cruz')");
        $pdo->exec("INSERT INTO ospos_employees (person_id, username) VALUES (" . (int) $pdo->lastInsertId() . ", 'carla')");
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

    public function test_one_phone_per_person(): void
    {
        [$first] = $this->linked();
        [$second] = $this->linked();
        $this->assertNotSame($first['phone_id'], $second['phone_id']);
        $this->assertSame($second['phone_id'], (int) Phones::of($this->db, $this->carla())['phone_id']);
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $first['phone_id']]));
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
        $this->assertSame('signature', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{"x":1}', $fresh($now + 1), $now)['error'], 'another body');
        $this->assertSame('signature', Phones::verify($this->db, 'GET', '/kxp/api/v1/me', '{}', $fresh($now + 2), $now)['error'], 'another address');
        [$other] = self::phone_key();
        $this->assertSame('signature', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', ['phone' => (string) $r['phone_id'], 'time' => (string) $now, 'sig' => self::sign($other, 'GET', '/pgt/api/v1/me', $now, '{}')], $now)['error'], 'another key');
        $this->assertSame('unsigned', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', [], $now)['error']);
        $this->assertTrue(Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '{}', $fresh($now + 3), $now)['ok']);
        $this->assertNotNull($this->db->value('SELECT last_seen_at FROM {rpos_phones} WHERE phone_id = :id', ['id' => $r['phone_id']]));
    }

    public function test_a_revoked_phone_or_a_deleted_employee_is_refused(): void
    {
        [$r, $key] = $this->linked();
        $now = 1793430000;
        $h = fn (int $t): array => ['phone' => (string) $r['phone_id'], 'time' => (string) $t, 'sig' => self::sign($key, 'GET', '/pgt/api/v1/me', $t, '')];
        $this->db->pdo()->exec("UPDATE ospos_employees SET deleted = 1 WHERE username = 'carla'");
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now), $now)['error']);
        $this->db->pdo()->exec("UPDATE ospos_employees SET deleted = 0 WHERE username = 'carla'");
        $this->assertTrue(Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now + 1), $now)['ok']);
        $this->assertTrue(Phones::revoke($this->db, $r['phone_id'], 1, new DateTimeImmutable('now')));
        $this->assertSame('unlinked', Phones::verify($this->db, 'GET', '/pgt/api/v1/me', '', $h($now + 2), $now)['error']);
        $this->assertNull(Phones::of($this->db, $this->carla()));
    }

    public function test_the_signers_file_keeps_the_debug_key_off_the_live_shops(): void
    {
        $this->assertSame([], array_diff(Phones::signers(true), Phones::signers(false)));
        foreach (Phones::signers(false) as $s) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $s);
        }
    }
}

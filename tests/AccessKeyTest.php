<?php
use PHPUnit\Framework\TestCase;
use Radiance\AccessKey;

/*
 * Access keys (#213, core/AccessKey) without a shop: the key's written form, its hash (the admin's
 * App\Support\Pos\AccessKey makes the same one: the vector below is in both repos' tests), the admin's file as the shop
 * reads it, every key compared, the tries per connection, attempt()'s answers in each case, the uses file the admin's
 * list reads, and the words of the time left. Over HTTP: tests/AccessKeyHttpTest.php.
 */
final class AccessKeyTest extends TestCase
{
    private string $home = '';
    private string $tenant = '';

    /** the vector both repos check: this key for the shop "demo" */
    private const VECTOR_KEY = 'RAK-22222-33333-44444-55555-66666-77777';
    private const VECTOR_HASH = 'sha256:a1f93a5980f2bf4579afee9b89c90aade2c278f0c4e26834a588c1b4389c0c4a';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-keys-' . bin2hex(random_bytes(4));
        $this->tenant = $this->home . '/tenants/demo';
        mkdir($this->tenant, 0700, true);
        mkdir($this->home . '/run/keys', 0700, true);
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_access_key');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    /** @param list<array<string, mixed>> $keys */
    private function file(array $keys, array $over = []): void
    {
        file_put_contents($this->home . '/run/keys/demo.json', json_encode($over + ['v' => 1, 'shop' => 'demo', 'keys' => $keys, 'by' => 'villenabassi@gmail.com', 'at' => gmdate('c')]));
    }

    private static function entry(string $id, string $key, int $until, bool|string $revoked = false, string $label = 'Maria Santos (Demo)'): array
    {
        return ['id' => $id, 'hash' => AccessKey::hash('demo', (string) AccessKey::canonical($key)), 'label' => $label,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $until), 'revoked' => $revoked, 'revoked_at' => null, 'revoked_by' => null,
            'created_by' => 'villenabassi@gmail.com', 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $until - 3600)];
    }

    public function test_the_key_is_read_in_any_case_with_or_without_its_dashes_and_prefix(): void
    {
        foreach (['RAK-22222-33333-44444-55555-66666-77777', 'rak-22222-33333-44444-55555-66666-77777', ' RAK 22222 33333 44444 55555 66666 77777 ',
            '222223333344444555556666677777', 'RAK222223333344444555556666677777', "rak-22222-33333\n-44444-55555-66666-77777"] as $typed) {
            $this->assertSame(self::VECTOR_KEY, AccessKey::canonical($typed), $typed);
        }
        // the look-alikes are not in a key (0 O 1 I L U), nor another length, nor anything but text
        foreach (['RAK-02222-33333-44444-55555-66666-77777', 'RAK-O2222-33333-44444-55555-66666-77777', 'RAK-12222-33333-44444-55555-66666-77777',
            'RAK-I2222-33333-44444-55555-66666-77777', 'RAK-L2222-33333-44444-55555-66666-77777', 'RAK-U2222-33333-44444-55555-66666-77777',
            'RAK-22222-33333-44444-55555-66666', 'RAK-22222-33333-44444-55555-66666-77777-8', '', str_repeat('2', 200)] as $typed) {
            $this->assertNull(AccessKey::canonical($typed), $typed);
        }
        $this->assertNull(AccessKey::canonical(null));
        $this->assertNull(AccessKey::canonical(['RAK']));
        $this->assertSame(30, strlen(AccessKey::ALPHABET));
        $this->assertGreaterThanOrEqual(128, AccessKey::GROUPS * AccessKey::GROUP * log(strlen(AccessKey::ALPHABET), 2), 'at least 128 bits');
    }

    public function test_the_hash_is_the_admins(): void
    {
        $this->assertSame('sha256:' . hash('sha256', 'rpos-access-key-v1:demo:' . self::VECTOR_KEY), AccessKey::hash('demo', self::VECTOR_KEY));
        $this->assertSame(self::VECTOR_HASH, AccessKey::hash('demo', self::VECTOR_KEY), 'the vector of the admin\'s tests (radianceph admin/tests/Feature/Pos/AccessKeysTest.php)');
        $this->assertNotSame(AccessKey::hash('demo', self::VECTOR_KEY), AccessKey::hash('lr', self::VECTOR_KEY), 'another shop, another hash');
    }

    public function test_the_admins_file_as_the_shop_reads_it(): void
    {
        $now = time();
        $good = self::entry('0123456789abcdef', self::VECTOR_KEY, $now + 3600);
        $this->file([$good, ['id' => 'NOT-AN-ID', 'hash' => $good['hash'], 'expires_at' => 'x'], ['id' => 'fedcba9876543210', 'hash' => 'md5:x', 'expires_at' => gmdate('c')],
            self::entry('1111111111111111', 'RAK-33333-33333-33333-33333-33333-33333', $now + 60, 'yes', "Line\nbreak " . str_repeat('x', 80))]);
        $keys = AccessKey::keys($this->home, 'demo');
        $this->assertSame(['0123456789abcdef', '1111111111111111'], array_column($keys, 'id'), 'broken entries left out');
        $this->assertSame($now + 3600, $keys[0]['expires_at']);
        $this->assertFalse($keys[0]['revoked']);
        $this->assertTrue($keys[1]['revoked'], 'anything but false is revoked');
        $this->assertStringNotContainsString("\n", $keys[1]['label']);
        $this->assertSame(AccessKey::LABEL_MAX, mb_strlen($keys[1]['label']));
        $this->assertSame('active', AccessKey::state($keys[0], $now));
        $this->assertSame('expired', AccessKey::state($keys[0], $now + 3600));
        $this->assertSame('revoked', AccessKey::state($keys[1], $now));
        // another shop's file, another version, a broken file, an address that is not one: nothing
        $this->file([$good], ['shop' => 'lr']);
        $this->assertSame([], AccessKey::keys($this->home, 'demo'));
        $this->file([$good], ['v' => 2]);
        $this->assertSame([], AccessKey::keys($this->home, 'demo'));
        file_put_contents($this->home . '/run/keys/demo.json', '{');
        $this->assertSame([], AccessKey::keys($this->home, 'demo'));
        $this->assertSame([], AccessKey::keys($this->home, '../demo'));
    }

    public function test_every_key_is_compared(): void
    {
        $now = time();
        $keys = [self::entry('0000000000000001', 'RAK-33333-33333-33333-33333-33333-33333', $now + 60), self::entry('0000000000000002', self::VECTOR_KEY, $now + 60)];
        $this->assertSame('0000000000000002', AccessKey::find($keys, AccessKey::hash('demo', self::VECTOR_KEY))['id']);
        $this->assertNull(AccessKey::find($keys, AccessKey::hash('demo', 'RAK-44444-44444-44444-44444-44444-44444')));
        $this->assertNull(AccessKey::find([], AccessKey::hash('demo', self::VECTOR_KEY)));
        // no early end: the compare runs over the whole list (the code says so; hash_equals is constant-time itself)
        $code = (string) file_get_contents(dirname(__DIR__) . '/core/AccessKey.php');
        preg_match('/public static function find\(.*?\n    \}/s', $code, $m);
        $this->assertStringContainsString('hash_equals', $m[0]);
        $this->assertStringNotContainsString('return $key', $m[0]);
        $this->assertStringNotContainsString('break', $m[0]);
    }

    public function test_a_try_is_counted_before_the_key_is_checked(): void
    {
        // tries sent together: each is counted as it comes in, so the sixth is refused before any key is looked at
        $dir = AccessKey::tries_dir($this->tenant);
        $now = 1_800_000_000;
        for ($i = 0; $i < AccessKey::TRIES; $i++) {
            $this->assertFalse(AccessKey::claimed($dir, '203.0.113.9', $now)[0], 'try ' . ($i + 1));
        }
        $this->assertTrue(AccessKey::claimed($dir, '203.0.113.9', $now)[0], 'the sixth at once is refused');
        // a try that signed in gives its count back
        AccessKey::released($dir, '203.0.113.9', $now);
        $this->assertFalse(AccessKey::claimed($dir, '203.0.113.9', $now + 1)[0], 'one back after a sign-in');
        $this->assertTrue(AccessKey::claimed($dir, '203.0.113.9', $now + 2)[0]);
    }

    public function test_a_few_tries_per_connection_per_hour(): void
    {
        $dir = AccessKey::tries_dir($this->tenant);
        $now = 1_800_000_000;
        for ($i = 0; $i < AccessKey::TRIES; $i++) {
            $this->assertFalse(AccessKey::limited($dir, '203.0.113.5', $now + $i)[0], 'try ' . ($i + 1));
            AccessKey::refused($dir, '203.0.113.5', $now + $i);
        }
        [$limited, $first, $wait] = AccessKey::limited($dir, '203.0.113.5', $now + 10);
        $this->assertTrue($limited);
        $this->assertTrue($first, 'said once');
        $this->assertSame(AccessKey::TRY_WINDOW - 10, $wait);
        $this->assertFalse(AccessKey::limited($dir, '203.0.113.5', $now + 11)[1], 'not said again in the hour');
        $this->assertFalse(AccessKey::limited($dir, '198.51.100.7', $now + 10)[0], 'another connection has its own');
        $this->assertFalse(AccessKey::limited($dir, '203.0.113.5', $now + AccessKey::TRY_WINDOW + 5)[0], 'an hour later');
        // the address is kept only as a hash
        foreach (glob($dir . '/*') ?: [] as $f) {
            $this->assertStringNotContainsString('203.0.113.5', basename($f) . file_get_contents($f));
        }
    }

    public function test_attempt_answers_each_case_and_counts_the_refusals(): void
    {
        $now = time();
        $this->file([
            self::entry('00000000000000a1', self::VECTOR_KEY, $now + 3600),
            self::entry('00000000000000a2', 'RAK-33333-33333-33333-33333-33333-33333', $now - 1),
            self::entry('00000000000000a3', 'RAK-44444-44444-44444-44444-44444-44444', $now + 3600, true),
        ]);
        $try = fn (string $typed, string $mode = 'ban', string $ip = '192.0.2.1'): array => AccessKey::attempt($this->home, $this->tenant, 'demo', $typed, $ip, ['mode' => $mode], $now);
        $ok = $try(strtolower(self::VECTOR_KEY));
        $this->assertTrue($ok['ok']);
        $this->assertSame('00000000000000a1', $ok['key']['id']);
        $this->assertTrue($try(self::VECTOR_KEY, 'normal', '192.0.2.9')['ok']);
        $this->assertTrue($try(self::VECTOR_KEY, 'balance', '192.0.2.9')['ok']);
        $this->assertSame('maintenance', $try(self::VECTOR_KEY, 'maintenance', '192.0.2.2')['reason']);
        $this->assertSame('expired', $try('RAK-33333-33333-33333-33333-33333-33333', 'ban', '192.0.2.3')['reason']);
        $this->assertSame('Maria Santos (Demo)', $try('RAK-33333-33333-33333-33333-33333-33333', 'ban', '192.0.2.3')['key']['label']);
        $this->assertSame('revoked', $try('RAK-44444-44444-44444-44444-44444-44444', 'ban', '192.0.2.3')['reason']);
        $this->assertSame('unknown', $try('RAK-55555-55555-55555-55555-55555-55555', 'ban', '192.0.2.3')['reason']);
        $this->assertSame('malformed', $try('not a key', 'ban', '192.0.2.3')['reason']);
        // five refusals from 192.0.2.3: the next, even the good key, is "limited" and is not counted
        $limited = $try(self::VECTOR_KEY, 'ban', '192.0.2.3');
        $this->assertSame(['ok' => false, 'reason' => 'limited'], ['ok' => $limited['ok'], 'reason' => $limited['reason']]);
        $this->assertTrue($limited['first']);
        $this->assertFalse($try(self::VECTOR_KEY, 'ban', '192.0.2.3')['first']);
        $this->assertTrue($try(self::VECTOR_KEY, 'ban', '192.0.2.1')['ok'], 'a good sign-in is not a refusal');
        $this->assertStringContainsString('Too many tries', AccessKey::refused_line($limited));
        $this->assertStringContainsString('60 minutes', AccessKey::refused_line($limited));
        // a shop file without keys: unknown
        unlink($this->home . '/run/keys/demo.json');
        $this->assertSame('unknown', $try(self::VECTOR_KEY, 'ban', '192.0.2.4')['reason']);
    }

    public function test_the_uses_file_the_admin_reads(): void
    {
        $now = 1_800_000_000;
        AccessKey::used($this->home, 'demo', '00000000000000a1', $now, true);
        AccessKey::used($this->home, 'demo', '00000000000000a1', $now + 120, false);
        AccessKey::used($this->home, 'demo', '00000000000000a1', $now + 300, true);
        AccessKey::used($this->home, 'demo', 'bad', $now, true);
        $file = $this->home . '/run/keys/demo.uses.json';
        $data = json_decode((string) file_get_contents($file), true);
        $this->assertSame(['v' => 1, 'shop' => 'demo'], array_intersect_key($data, ['v' => 1, 'shop' => 1]));
        $this->assertSame(['00000000000000a1'], array_keys($data['keys']));
        $this->assertSame([
            'uses' => 2,
            'first_used_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'last_used_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 300),
            'last_seen_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 300),
        ], $data['keys']['00000000000000a1']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        // no run/keys folder (no key was ever made): nothing written, nothing fails
        AccessKey::used($this->home . '/nowhere', 'demo', '00000000000000a1', $now, true);
        $this->assertFileDoesNotExist($this->home . '/nowhere/run/keys/demo.uses.json');
    }

    public function test_the_words_of_the_time_left(): void
    {
        $this->assertSame('2 days 3 h left', AccessKey::left(1000 + 2 * 86400 + 3 * 3600 + 59, 1000));
        $this->assertSame('5 h 12 min left', AccessKey::left(1000 + 5 * 3600 + 12 * 60, 1000));
        $this->assertSame('7 min left', AccessKey::left(1000 + 7 * 60 + 30, 1000));
        $this->assertSame('less than a minute left', AccessKey::left(1030, 1000));
        $this->assertSame('less than a minute left', AccessKey::left(900, 1000));
        $this->assertStringContainsString('expired', AccessKey::ended_line('expired'));
        $this->assertStringContainsString('turned off', AccessKey::ended_line('revoked'));
        $this->assertStringContainsString('no longer works', AccessKey::ended_line('gone'));
    }

    public function test_a_keys_username_is_reserved(): void
    {
        $this->assertSame('~access-key:0123456789abcdef', AccessKey::username('0123456789abcdef'));
        $this->assertTrue(AccessKey::is_name('~ACCESS-KEY:0123456789abcdef'));
        $this->assertTrue(AccessKey::is_name(' ~access-key:x'));
        $this->assertFalse(AccessKey::is_name('access-key'));
        $this->assertFalse(AccessKey::is_name('manager'));
        $this->assertFalse(password_verify('', AccessKey::UNUSABLE_HASH), 'no password matches');
        $this->assertNotSame(AccessKey::UNUSABLE_HASH, md5(''));
    }
}

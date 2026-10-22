<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/radiance_sync Sync_auth: who may call the Radiance Store bridge, as RadOSPOS controllers/Radiance_sync.php
 * authenticate() decides it (C-077, C-107): off = 404, HTTPS only, the allow-list, the signed headers, the clock window,
 * the signature (Store's own test vector from store-loco crates/http/src/ospos.rs), and single-use nonces in the shop
 * file's radiance_nonces table.
 */
require_once __DIR__ . '/../modules/radiance_sync/Sync_auth.php';

final class RadianceSyncAuthTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';
    private const NOW = 1800000000;

    private static function env(array $over = []): array
    {
        return array_merge(['RADIANCE_SYNC_ENABLED' => 'true', 'RADIANCE_SYNC_SECRET' => self::SECRET], $over);
    }

    /** A request signed as Store signs it */
    private static function server(array $over = [], ?string $nonce = null, ?int $ts = null, string $uri = '/pgt/radiance_sync/manifest', string $method = 'GET', string $body = ''): array
    {
        $nonce ??= '00112233445566778899aabbccddeeff';
        $ts ??= self::NOW;
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '76.13.220.183',
            'HTTP_X_RADIANCE_TIMESTAMP' => (string) $ts,
            'HTTP_X_RADIANCE_NONCE' => $nonce,
            'HTTP_X_RADIANCE_SIGNATURE' => Sync_auth::sign(self::SECRET, $method, $uri, (string) $ts, $nonce, $body),
        ];

        return array_merge($server, $over);
    }

    private static function outcome(array $result): string
    {
        return $result['ok'] ? 'ok' : $result['status'] . ' ' . $result['error'] . ' (' . $result['reason'] . ')';
    }

    public function test_the_signature_is_the_one_store_computes(): void
    {
        // store-loco ospos.rs the_signature_matches_the_php_side
        $this->assertSame(
            'c2fd0a2524fa64d6c7aa6bf39af9dd92faed97d943e2723a4d8046873f92b5ba',
            Sync_auth::sign(str_repeat('s', 32), 'GET', '/demo/public/radiance_sync/manifest', '1700000000', '00112233445566778899aabbccddeeff')
        );
    }

    public function test_a_signed_request_passes(): void
    {
        $result = Sync_auth::check(self::env(), self::server(), '', self::NOW);
        $this->assertSame(['ok' => true, 'nonce' => '00112233445566778899aabbccddeeff', 'timestamp' => self::NOW], $result);
        $query = '/pgt/radiance_sync/table?name=ospos_items&after=0&until=3103&limit=20000';
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), self::server([], null, null, $query), '', self::NOW)));
    }

    public function test_off_unless_enabled_with_a_long_secret_404(): void
    {
        $off = '404 not_found (disabled)';
        $this->assertSame($off, self::outcome(Sync_auth::check([], self::server(), '', self::NOW)));
        foreach (['TRUE', 'True', '1', 'yes', 'false', ''] as $flag) {
            $this->assertSame($off, self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_ENABLED' => $flag]), self::server(), '', self::NOW)), $flag);
        }
        $this->assertSame($off, self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_SECRET' => str_repeat('x', 31)]), self::server(), '', self::NOW)));
        $this->assertSame($off, self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_SECRET' => '']), self::server(), '', self::NOW)));
        // off comes first: even a plain-HTTP, unsigned request only learns "not found"
        $this->assertSame($off, self::outcome(Sync_auth::check(['RADIANCE_SYNC_ENABLED' => 'false'], ['REQUEST_METHOD' => 'GET'], '', self::NOW)));
        $long = str_repeat('y', 32);
        $server = self::server();
        $server['HTTP_X_RADIANCE_SIGNATURE'] = Sync_auth::sign($long, 'GET', $server['REQUEST_URI'], (string) self::NOW, $server['HTTP_X_RADIANCE_NONCE']);
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_SECRET' => $long]), $server, '', self::NOW)));
    }

    public function test_https_only_as_codeigniter_decides_it(): void
    {
        $plain = self::server(['HTTPS' => '']);
        $this->assertSame('403 forbidden (https_required)', self::outcome(Sync_auth::check(self::env(), $plain, '', self::NOW)));
        $this->assertSame('403 forbidden (https_required)', self::outcome(Sync_auth::check(self::env(), self::server(['HTTPS' => 'off']), '', self::NOW)));
        $this->assertSame('403 forbidden (https_required)', self::outcome(Sync_auth::check(self::env(), self::server(['HTTPS' => 'OFF']), '', self::NOW)));
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), $plain + ['HTTP_X_FORWARDED_PROTO' => 'HTTPS'], '', self::NOW)));
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), $plain + ['HTTP_FRONT_END_HTTPS' => 'on'], '', self::NOW)));
        $this->assertSame('403 forbidden (https_required)', self::outcome(Sync_auth::check(self::env(), $plain + ['HTTP_X_FORWARDED_PROTO' => 'http'], '', self::NOW)));
    }

    public function test_the_allow_list_compares_packed_addresses(): void
    {
        $env = self::env(['RADIANCE_SYNC_ALLOW_IPS' => ' 10.0.0.1 , 76.13.220.183,2001:db8::1 ']);
        $this->assertSame('ok', self::outcome(Sync_auth::check($env, self::server(), '', self::NOW)));
        $this->assertSame('ok', self::outcome(Sync_auth::check($env, self::server(['REMOTE_ADDR' => '::ffff:76.13.220.183']), '', self::NOW)));
        $this->assertSame('ok', self::outcome(Sync_auth::check($env, self::server(['REMOTE_ADDR' => '2001:0db8:0000:0000:0000:0000:0000:0001']), '', self::NOW)));
        $this->assertSame('403 forbidden (address_not_allowed)', self::outcome(Sync_auth::check($env, self::server(['REMOTE_ADDR' => '76.13.220.18']), '', self::NOW)));
        $this->assertSame('403 forbidden (address_not_allowed)', self::outcome(Sync_auth::check($env, self::server(['REMOTE_ADDR' => 'not-an-ip']), '', self::NOW)));
        $this->assertSame('403 forbidden (address_not_allowed)', self::outcome(Sync_auth::check($env, self::server(['REMOTE_ADDR' => '']), '', self::NOW)));
        $this->assertTrue(Sync_auth::address_allowed('::ffff:10.0.0.1', '10.0.0.1'));
        $this->assertFalse(Sync_auth::address_allowed('10.0.0.1', 'garbage,,'));
        // an empty list is no list
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_ALLOW_IPS' => '   ']), self::server(['REMOTE_ADDR' => '1.2.3.4']), '', self::NOW)));
    }

    public function test_unsigned_or_malformed_headers_401(): void
    {
        $unsigned = '401 unauthorized (unsigned)';
        foreach (['HTTP_X_RADIANCE_TIMESTAMP', 'HTTP_X_RADIANCE_NONCE', 'HTTP_X_RADIANCE_SIGNATURE'] as $missing) {
            $server = self::server();
            unset($server[$missing]);
            $this->assertSame($unsigned, self::outcome(Sync_auth::check(self::env(), $server, '', self::NOW)), $missing);
        }
        $good = self::server();
        $bad = [
            'HTTP_X_RADIANCE_TIMESTAMP' => ['', '-5', '1.5', ' 1800000000', '18e8'],
            'HTTP_X_RADIANCE_NONCE' => ['00112233445566', 'ABCDEF0123456789', str_repeat('a', 65), 'zz112233445566778899'],
            'HTTP_X_RADIANCE_SIGNATURE' => [strtoupper($good['HTTP_X_RADIANCE_SIGNATURE']), substr($good['HTTP_X_RADIANCE_SIGNATURE'], 1), $good['HTTP_X_RADIANCE_SIGNATURE'] . 'a'],
        ];
        foreach ($bad as $header => $values) {
            foreach ($values as $value) {
                $this->assertSame($unsigned, self::outcome(Sync_auth::check(self::env(), self::server([$header => $value]), '', self::NOW)), "$header=$value");
            }
        }
        $this->assertSame($unsigned, self::outcome(Sync_auth::check(self::env(), self::server(['HTTP_X_RADIANCE_NONCE' => ['x']]), '', self::NOW)));
    }

    public function test_the_clock_window_is_300_seconds_either_way(): void
    {
        foreach ([-300, -1, 0, 1, 300] as $skew) {
            $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), self::server([], null, self::NOW + $skew), '', self::NOW)), (string) $skew);
        }
        foreach ([-301, 301, -100000, 100000] as $skew) {
            $this->assertSame('401 unauthorized (stale)', self::outcome(Sync_auth::check(self::env(), self::server([], null, self::NOW + $skew), '', self::NOW)), (string) $skew);
        }
        $this->assertSame('401 unauthorized (stale)', self::outcome(Sync_auth::check(self::env(), self::server(['HTTP_X_RADIANCE_TIMESTAMP' => '99999999999999999999999']), '', self::NOW)));
    }

    public function test_the_signature_covers_method_uri_timestamp_nonce_and_body(): void
    {
        $bad = '401 unauthorized (bad_signature)';
        $signed = self::server();
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['REQUEST_URI' => '/pgt/radiance_sync/table?name=ospos_items']), '', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['REQUEST_METHOD' => 'PUT']), '', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['HTTP_X_RADIANCE_TIMESTAMP' => (string) (self::NOW + 1)]), '', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['HTTP_X_RADIANCE_NONCE' => '00112233445566778899aabbccddeef0']), '', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), $signed, 'a body', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(['RADIANCE_SYNC_SECRET' => self::SECRET . 'x']), $signed, '', self::NOW)));
        $this->assertSame($bad, self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['HTTP_X_RADIANCE_SIGNATURE' => str_repeat('0', 64)]), '', self::NOW)));
        // the method is compared in upper case, as RadOSPOS strtoupper()s it; a signed body passes with that body
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), array_merge($signed, ['REQUEST_METHOD' => 'get']), '', self::NOW)));
        $with_body = self::server([], null, null, '/pgt/radiance_sync/manifest', 'POST', '{"x":1}');
        $this->assertSame('ok', self::outcome(Sync_auth::check(self::env(), $with_body, '{"x":1}', self::NOW)));
    }

    public function test_the_signature_is_compared_in_constant_time(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../modules/radiance_sync/Sync_auth.php');
        $this->assertStringContainsString('hash_equals($expected, $signature)', $source);
        $this->assertDoesNotMatchRegularExpression('/\$signature\s*(===|==|!==|!=)/', $source);
    }

    public function test_a_nonce_is_good_once_and_old_ones_are_forgotten(): void
    {
        $file = sys_get_temp_dir() . '/rpos-sync-nonce-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('sync_nonce', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec((string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        try {
            $this->assertTrue(Sync_auth::remember_nonce($db, '00112233445566778899aabbccddeeff', self::NOW));
            $this->assertFalse(Sync_auth::remember_nonce($db, '00112233445566778899aabbccddeeff', self::NOW + 5), 'a replay is refused');
            $this->assertFalse(Sync_auth::remember_nonce($db, '00112233445566778899AABBCCDDEEFF', self::NOW + 5), 'the column is case-insensitive, as MySQL utf8_general_ci');
            $this->assertTrue(Sync_auth::remember_nonce($db, 'ffeeddccbbaa99887766554433221100', self::NOW + 10));
            $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {radiance_nonces}'));
            $this->assertSame(0, Sync_auth::forget_old_nonces($db, self::NOW + Sync_auth::NONCE_TTL));
            $this->assertSame(1, Sync_auth::forget_old_nonces($db, self::NOW + Sync_auth::NONCE_TTL + 1));
            $this->assertSame('ffeeddccbbaa99887766554433221100', $db->value('SELECT nonce FROM {radiance_nonces}'));
            // a forgotten nonce is past the clock window anyway: its request is stale
            $old = self::server([], '00112233445566778899aabbccddeeff', self::NOW);
            $this->assertSame('401 unauthorized (stale)', self::outcome(Sync_auth::check(self::env(), $old, '', self::NOW + Sync_auth::NONCE_TTL + 1)));
            $this->assertGreaterThan(2 * Sync_auth::CLOCK_SKEW, Sync_auth::NONCE_TTL);
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    public function test_the_shop_file_has_the_nonce_table_already(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql');
        $this->assertStringContainsString('CREATE TABLE "radiance_nonces"', $sql);
        $this->assertStringContainsString('"nonce" TEXT COLLATE NOCASE NOT NULL', $sql);
    }
}

<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Radiance\Cbor;
use Radiance\Passkey;

/*
 * core/Passkey and core/Cbor: WebAuthn registration and sign-in checked against a software authenticator that makes
 * what a phone (ES256), Windows Hello (RS256) and a security key (EdDSA) send: a passkey registered, then used; and
 * each refusal: another challenge, another origin, another RP id (another site), no user verification, a changed
 * signature, a counter that goes back (a cloned key), malformed CBOR.
 */
final class PasskeyTest extends TestCase
{
    private const RP = 'posv3.radianceph.com';
    private const ORIGIN = 'https://posv3.radianceph.com';

    /** The tests' CBOR writer (unsigned and negative ints, byte strings as ['b' => ...], text, arrays, maps) */
    private static function cbor(mixed $v): string
    {
        $head = static function (int $major, int $n): string {
            if ($n < 24) {
                return chr(($major << 5) | $n);
            }
            if ($n < 256) {
                return chr(($major << 5) | 24) . chr($n);
            }
            if ($n < 65536) {
                return chr(($major << 5) | 25) . pack('n', $n);
            }

            return chr(($major << 5) | 26) . pack('N', $n);
        };
        if (is_int($v)) {
            return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v);
        }
        if (is_array($v) && array_keys($v) === ['b']) {
            return $head(2, strlen($v['b'])) . $v['b'];
        }
        if (is_string($v)) {
            return $head(3, strlen($v)) . $v;
        }
        if (is_array($v) && array_is_list($v) && $v !== []) {
            return $head(4, count($v)) . implode('', array_map(self::cbor(...), $v));
        }
        $out = $head(5, count($v));
        foreach ($v as $k => $item) {
            $out .= self::cbor($k) . self::cbor($item);
        }

        return $out;
    }

    /** @return array{0: mixed, 1: array} [the private key, its COSE map] */
    private static function key(int $alg): array
    {
        if ($alg === Passkey::ES256) {
            $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $d = openssl_pkey_get_details($k)['ec'];

            return [$k, [1 => 2, 3 => -7, -1 => 1, -2 => ['b' => str_pad($d['x'], 32, "\0", STR_PAD_LEFT)], -3 => ['b' => str_pad($d['y'], 32, "\0", STR_PAD_LEFT)]]];
        }
        if ($alg === Passkey::RS256) {
            $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $d = openssl_pkey_get_details($k)['rsa'];

            return [$k, [1 => 3, 3 => -257, -1 => ['b' => $d['n']], -2 => ['b' => $d['e']]]];
        }
        $pair = sodium_crypto_sign_keypair();

        return [sodium_crypto_sign_secretkey($pair), [1 => 1, 3 => -8, -1 => 6, -2 => ['b' => sodium_crypto_sign_publickey($pair)]]];
    }

    private static function sign(mixed $key, int $alg, string $data): string
    {
        if ($alg === Passkey::EDDSA) {
            return sodium_crypto_sign_detached($data, $key);
        }
        openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);

        return $sig;
    }

    private static function client(string $type, string $challenge, string $origin = self::ORIGIN): string
    {
        return Passkey::b64url((string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false]));
    }

    /** What create() answers */
    private static function created(array $cose, string $id, string $challenge, int $flags = 0x45, string $rp = self::RP): array
    {
        $auth = hash('sha256', $rp, true) . chr($flags) . pack('N', 0) . str_repeat("\x11", 16) . pack('n', strlen($id)) . $id . self::cbor($cose);

        return ['id' => Passkey::b64url($id), 'clientDataJSON' => self::client('webauthn.create', $challenge), 'attestationObject' => Passkey::b64url(self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => ['b' => $auth]]))];
    }

    /** What get() answers */
    private static function asserted(mixed $key, int $alg, string $challenge, int $count, int $flags = 0x05, string $origin = self::ORIGIN, string $rp = self::RP): array
    {
        $auth = hash('sha256', $rp, true) . chr($flags) . pack('N', $count);
        $client = self::client('webauthn.get', $challenge, $origin);

        return ['clientDataJSON' => $client, 'authenticatorData' => Passkey::b64url($auth), 'signature' => Passkey::b64url(self::sign($key, $alg, $auth . hash('sha256', (string) Passkey::unb64url($client), true)))];
    }

    public static function algorithms(): array
    {
        return ['ES256 (phones, security keys)' => [Passkey::ES256], 'RS256 (Windows Hello)' => [Passkey::RS256], 'EdDSA' => [Passkey::EDDSA]];
    }

    #[DataProvider('algorithms')]
    public function test_a_passkey_is_registered_then_signs_in(int $alg): void
    {
        [$key, $cose] = self::key($alg);
        $id = random_bytes(32);
        $challenge = Passkey::challenge();
        $made = Passkey::register(self::created($cose, $id, $challenge), $challenge, self::RP, self::ORIGIN);
        $this->assertTrue($made['ok'], (string) $made['error']);
        $this->assertSame([Passkey::b64url($id), $alg, 0], [$made['credential_id'], $made['alg'], $made['sign_count']]);

        $challenge = Passkey::challenge();
        $used = Passkey::verify(self::asserted($key, $alg, $challenge, 1), $challenge, self::RP, self::ORIGIN, $made['public_key'], $made['alg'], 0);
        $this->assertSame(['ok' => true, 'error' => null, 'sign_count' => 1], $used);
        // a key that keeps no counter (most synced passkeys): 0 and 0 is fine
        $this->assertTrue(Passkey::verify(self::asserted($key, $alg, $challenge, 0), $challenge, self::RP, self::ORIGIN, $made['public_key'], $made['alg'], 0)['ok']);
    }

    public function test_every_refusal(): void
    {
        [$key, $cose] = self::key(Passkey::ES256);
        $id = random_bytes(32);
        $challenge = Passkey::challenge();
        $this->assertSame('challenge', Passkey::register(self::created($cose, $id, $challenge), Passkey::challenge(), self::RP, self::ORIGIN)['error']);
        $this->assertSame('origin', Passkey::register(self::created($cose, $id, $challenge), $challenge, self::RP, 'https://evil.example')['error']);
        $this->assertSame('rp', Passkey::register(self::created($cose, $id, $challenge, 0x45, 'evil.example'), $challenge, self::RP, self::ORIGIN)['error'], 'another site\'s passkey');
        $this->assertSame('user', Passkey::register(self::created($cose, $id, $challenge, 0x41), $challenge, self::RP, self::ORIGIN)['error'], 'no fingerprint, face or PIN');
        $this->assertSame('credential', Passkey::register(['id' => Passkey::b64url(random_bytes(32))] + self::created($cose, $id, $challenge), $challenge, self::RP, self::ORIGIN)['error']);
        $made = Passkey::register(self::created($cose, $id, $challenge), $challenge, self::RP, self::ORIGIN);
        $this->assertTrue($made['ok']);

        $c = Passkey::challenge();
        $good = self::asserted($key, Passkey::ES256, $c, 5);
        $this->assertSame('challenge', Passkey::verify($good, Passkey::challenge(), self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 0)['error'], 'an old answer');
        $this->assertSame('origin', Passkey::verify(self::asserted($key, Passkey::ES256, $c, 5, 0x05, 'https://evil.example'), $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 0)['error']);
        $this->assertSame('rp', Passkey::verify(self::asserted($key, Passkey::ES256, $c, 5, 0x05, self::ORIGIN, 'evil.example'), $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 0)['error']);
        $this->assertSame('user', Passkey::verify(self::asserted($key, Passkey::ES256, $c, 5, 0x01), $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 0)['error']);
        $bad = $good;
        $bad['signature'] = Passkey::b64url(self::sign(self::key(Passkey::ES256)[0], Passkey::ES256, 'something else'));
        $this->assertSame('signature', Passkey::verify($bad, $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 0)['error'], 'another key\'s signature');
        $this->assertSame('signature', Passkey::verify($good, $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::RS256, 0)['error'], 'not its algorithm');
        $this->assertSame('counter', Passkey::verify($good, $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 5)['error'], 'a counter that does not move on: a copy');
        $this->assertTrue(Passkey::verify($good, $c, self::RP, self::ORIGIN, $made['public_key'], Passkey::ES256, 4)['ok']);
    }

    /**
     * The site's Digital Asset Links (deploy/site/assetlinks.json, put at /.well-known by deploy/site.sh) name exactly the
     * Android apps whose origins the passkeys take: each package's certificate is one of APP_ORIGINS or
     * DEBUG_APP_ORIGINS (the Android session, 2026-11-10: com.radianceph.posv3 and its .debug build)
     */
    public function test_the_android_apps_in_assetlinks_are_the_origins_taken(): void
    {
        $links = json_decode((string) file_get_contents(__DIR__ . '/../deploy/site/assetlinks.json'), true);
        $this->assertIsArray($links);
        $seen = [];
        foreach ($links as $link) {
            // both relations, as Google's own example names them (Google Password Manager refused the app with only the second)
            $this->assertSame(['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'], $link['relation']);
            $this->assertSame('android_app', $link['target']['namespace']);
            foreach ($link['target']['sha256_cert_fingerprints'] as $fingerprint) {
                $hash = rtrim(strtr(base64_encode((string) hex2bin(str_replace(':', '', $fingerprint))), '+/', '-_'), '=');
                $seen[$link['target']['package_name']] = 'android:apk-key-hash:' . $hash;
            }
        }
        $this->assertSame(['com.radianceph.posv3' => Passkey::APP_ORIGINS[0], 'com.radianceph.posv3.debug' => Passkey::DEBUG_APP_ORIGINS[0]], $seen);
        $this->assertStringContainsString('"$root/.well-known/assetlinks.json"', (string) file_get_contents(__DIR__ . '/../deploy/site.sh'));
    }

    public function test_the_shops_and_the_cbor(): void
    {
        $this->assertNotSame(Passkey::user_handle('jvmpharmacy', 2), Passkey::user_handle('amaris', 2), 'the same person id in two shops: two handles');
        // one relying party for every Radiance site (radianceph#61): the origin stays the site's own
        $this->assertSame(['id' => 'radianceph.com', 'origin' => 'https://posv3.radianceph.com'], Passkey::rp('https://posv3.radianceph.com/test/'));
        $this->assertSame(['id' => 'radianceph.com', 'origin' => 'https://academy.radianceph.com'], Passkey::rp('https://Academy.RadiancePH.com/'));
        $this->assertSame(['id' => 'radianceph.com', 'origin' => 'https://radianceph.com'], Passkey::rp('https://radianceph.com/'));
        foreach (['https://evilradianceph.com/x/' => 'evilradianceph.com', 'https://radianceph.com.evil.example/x/' => 'radianceph.com.evil.example'] as $url => $own) {
            $this->assertSame($own, Passkey::rp($url)['id'], 'not under radianceph.com: its own host');
        }
        $this->assertSame(['id' => '127.0.0.1', 'origin' => 'http://127.0.0.1:8096'], Passkey::rp('http://127.0.0.1:8096/test/'));
        // {"a": 1, -2: h'7879', 3: [true, null]}
        $this->assertSame(['a' => 1, -2 => 'xy', 3 => [true, null]], Cbor::decode("\xa3\x61\x61\x01\x21\x42xy\x03\x82\xf5\xf6"));
        foreach (["\xa1\x61", "\x9f\x01\xff", "\x01\x02", "\xf9\x00\x00"] as $bad) {
            try {
                Cbor::decode($bad);
                $this->fail('accepted ' . bin2hex($bad));
            } catch (UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull(Passkey::unb64url('not base64!'));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Der;
use Radiance\KeyAttestation;

/*
 * A phone's key attestation checked on the server (#172, core/KeyAttestation, core/Der): chains made here by openssl
 * the way a phone's are (a root standing in for Google's, an intermediate, the key's certificate with the attestation
 * extension built here), then each thing the check must refuse: another challenge, a key outside the hardware, a
 * rooted or unlocked phone, another app or signature, another root, a broken chain, a revoked certificate.
 */
final class KeyAttestationTest extends TestCase
{
    private const PACKAGE = 'com.radianceph.pos';

    private string $dir = '';
    /** @var array{0: \OpenSSLAsymmetricKey, 1: \OpenSSLCertificate}|null */
    private ?array $root = null;
    private ?array $mid = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-attest-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/openssl.cnf', "[req]\ndistinguished_name = dn\n[dn]\n[ca]\nbasicConstraints = critical,CA:true\nkeyUsage = critical,keyCertSign\n[leaf]\nbasicConstraints = CA:false\n");
        $this->root = $this->ca('Test Attestation Root', null);
        $this->mid = $this->ca('Test Attestation Intermediate', $this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    // ---- DER building, for the extension ----

    private static function tlv(int $first, string $content, ?int $tag = null): string
    {
        $len = strlen($content);
        $l = $len < 0x80 ? chr($len) : ($len < 0x100 ? "\x81" . chr($len) : "\x82" . pack('n', $len));
        $t = chr($first);
        if ($tag !== null) {
            // the long form: [n] with n > 30, base 128
            $t = chr($first | 0x1f);
            $digits = '';
            for ($n = $tag; $n > 0; $n >>= 7) {
                $digits = chr(($n & 0x7f) | ($digits === '' ? 0 : 0x80)) . $digits;
            }
            $t .= $digits;
        }

        return $t . $l . $content;
    }

    private static function seq(string ...$parts): string { return self::tlv(0x30, implode('', $parts)); }
    private static function set(string ...$parts): string { return self::tlv(0x31, implode('', $parts)); }
    private static function int(int $n): string { return self::tlv(0x02, ltrim(pack('J', $n), "\x00") ?: "\x00"); }
    private static function enum(int $n): string { return self::tlv(0x0a, chr($n)); }
    private static function octets(string $s): string { return self::tlv(0x04, $s); }
    private static function boolean(bool $b): string { return self::tlv(0x01, $b ? "\xff" : "\x00"); }
    private static function ctx(int $tag, string $inner): string { return self::tlv(0xa0, $inner, $tag); }

    /** A KeyDescription as a phone's key would carry it */
    private static function description(array $o = []): string
    {
        $o += ['challenge' => 'link-code-123', 'level' => 1, 'locked' => true, 'boot' => 0, 'package' => self::PACKAGE, 'signer' => str_repeat("\xab", 32)];
        $app = self::seq(self::set(self::seq(self::octets($o['package']), self::int(3))), self::set(self::octets($o['signer'])));

        return self::seq(
            self::int(300), self::enum($o['level']), self::int(300), self::enum($o['level']),
            self::octets($o['challenge']), self::octets(''),
            self::seq(self::ctx(709, self::octets($app))),
            self::seq(self::ctx(704, self::seq(self::octets(str_repeat("\x01", 32)), self::boolean($o['locked']), self::enum($o['boot']), self::octets(str_repeat("\x02", 32)))))
        );
    }

    // ---- certificates ----

    private function key(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: \OpenSSLCertificate} */
    private function ca(string $cn, ?array $issuer): array
    {
        $key = $this->key();
        $cfg = ['config' => $this->dir . '/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'ca'];
        $csr = openssl_csr_new(['commonName' => $cn], $key, $cfg);
        $cert = openssl_csr_sign($csr, $issuer[1] ?? null, $issuer[0] ?? $key, 3650, $cfg, random_int(1, 1 << 30));

        return [$key, $cert];
    }

    /** The phone key's certificate, with the extension, signed by $issuer; [der, serial] */
    private function leaf(string $description, ?array $issuer = null, int $serial = 777): string
    {
        $issuer ??= $this->mid;
        $hex = implode(':', str_split(bin2hex($description), 2));
        file_put_contents($this->dir . '/leaf.cnf', file_get_contents($this->dir . '/openssl.cnf') . "[att]\nbasicConstraints = CA:false\n" . KeyAttestation::OID . " = DER:" . $hex . "\n");
        $key = $this->key();
        $cfg = ['config' => $this->dir . '/leaf.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'att'];
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Android Keystore Key'], $key, $cfg), $issuer[1], $issuer[0], 365, $cfg, $serial);

        return self::der($cert);
    }

    private static function der(\OpenSSLCertificate $cert): string
    {
        openssl_x509_export($cert, $pem);

        return base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
    }

    private function chain(string $leaf): array
    {
        return [$leaf, self::der($this->mid[1]), self::der($this->root[1])];
    }

    private function roots(): array
    {
        openssl_x509_export($this->root[1], $pem);

        return [$pem];
    }

    private function check(array $chain, array $over = []): array
    {
        $over += ['challenge' => 'link-code-123', 'signers' => [bin2hex(str_repeat("\xab", 32))], 'status' => null];

        return KeyAttestation::check($chain, $over['challenge'], self::PACKAGE, $over['signers'], $this->roots(), $over['status']);
    }

    // ---- the tests ----

    public function test_a_phone_key_made_in_hardware_by_our_app_is_proven(): void
    {
        $r = $this->check($this->chain($this->leaf(self::description())));
        $this->assertTrue($r['ok'], $r['reason']);
        $this->assertSame('tee', $r['level']);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $r['public_key']);
        // a StrongBox key too, and a chain without its root (the last certificate signed by it)
        $r = $this->check([$this->leaf(self::description(['level' => 2])), self::der($this->mid[1])]);
        $this->assertTrue($r['ok'], $r['reason']);
        $this->assertSame('strongbox', $r['level']);
    }

    public function test_without_googles_status_list_the_live_link_proves_nothing(): void
    {
        // the live link passes STATUS_UNREAD when the list could not be read: never proven on faith (Aikido: fail open)
        $chain = $this->chain($this->leaf(self::description()));
        $r = $this->check($chain, ['status' => KeyAttestation::STATUS_UNREAD]);
        $this->assertFalse($r['ok']);
        $this->assertSame('revocation status unavailable', $r['reason']);
        $this->assertTrue($this->check($chain, ['status' => []])['ok'], 'a list read, nothing in it revoked');
        // a list kept less than a day is used as it is
        $cache = sys_get_temp_dir() . '/rpos-attestation-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($cache, '{"1a2b":{"status":"REVOKED"}}');
        try {
            $this->assertSame(['1a2b' => ['status' => 'REVOKED']], KeyAttestation::live_status($cache, time() + 60));
        } finally {
            @unlink($cache);
        }
    }

    public function test_what_is_not_proven(): void
    {
        $cases = [
            'not made for this link' => [self::description(['challenge' => 'another-code']), []],
            'the key is not in the phone\'s hardware' => [self::description(['level' => 0]), []],
            'the phone is rooted or unlocked' => [self::description(['locked' => false]), []],
            'not our app' => [self::description(['package' => 'com.example.fake']), []],
            'not our app\'s signature' => [self::description(), ['signers' => [str_repeat('cd', 32)]]],
        ];
        foreach ($cases as $reason => [$description, $over]) {
            $r = $this->check($this->chain($this->leaf($description)), $over);
            $this->assertFalse($r['ok'], $reason);
            $this->assertSame($reason, $r['reason']);
        }
        $r = $this->check($this->chain($this->leaf(self::description(['boot' => 2]))));
        $this->assertSame('the phone is rooted or unlocked', $r['reason'], 'an unverified boot');
    }

    public function test_another_root_a_broken_chain_and_a_revoked_certificate_are_refused(): void
    {
        $other = $this->ca('Someone Else', null);
        $r = KeyAttestation::check([$this->leaf(self::description(), $other), self::der($other[1])], 'link-code-123', self::PACKAGE, [bin2hex(str_repeat("\xab", 32))], $this->roots());
        $this->assertSame('not signed by Google', $r['reason']);

        $r = $this->check([$this->leaf(self::description(), $other), self::der($this->mid[1]), self::der($this->root[1])]);
        $this->assertSame('the chain is broken at certificate 1', $r['reason']);

        $leaf = $this->leaf(self::description(), null, 0x5a3c);
        $r = $this->check($this->chain($leaf), ['status' => ['5a3c' => ['status' => 'REVOKED', 'reason' => 'KEY_COMPROMISE']]]);
        $this->assertSame('certificate 1 is revoked', $r['reason']);
        $this->assertTrue($this->check($this->chain($leaf), ['status' => ['5a3d' => ['status' => 'REVOKED']]])['ok']);

        $this->assertSame('no chain', $this->check([])['reason']);
        $this->assertSame('a certificate that cannot be read', $this->check(['not a certificate'])['reason']);
        // a chain with no attestation at all
        $plain = $this->ca('Plain', $this->mid);
        $this->assertSame('no attestation', $this->check([self::der($plain[1]), self::der($this->mid[1])])['reason']);
    }

    /** A real chain from tests/fixtures/attestation: [DER certificates, the values Google's library reads] */
    private static function real(string $name): array
    {
        $dir = __DIR__ . '/fixtures/attestation/' . $name;
        preg_match_all('/-----BEGIN CERTIFICATE-----(.*?)-----END CERTIFICATE-----/s', (string) file_get_contents($dir . '.pem'), $m);

        return [array_map(static fn (string $b): string => base64_decode(preg_replace('/\s/', '', $b)), $m[1]), json_decode((string) file_get_contents($dir . '.json'), true)];
    }

    public function test_real_pixel_chains_with_googles_own_roots(): void
    {
        foreach (['caiman_sdk36_TEE_EC_RKP' => 'tee', 'caiman_sdk36_SB_EC_RKP' => 'strongbox'] as $name => $level) {
            [$chain, $want] = self::real($name);
            $challenge = base64_decode($want['attestationChallenge']);
            $package = $want['softwareEnforced']['attestationApplicationId']['packages'][0]['name'];
            $signer = bin2hex(base64_decode($want['softwareEnforced']['attestationApplicationId']['signatures'][0]));
            $made = intdiv((int) ($want['softwareEnforced']['creationDateTime'] ?? '0'), 1000) ?: null;
            $r = KeyAttestation::check($chain, $challenge, $package, [$signer], null, null, $made);
            $this->assertTrue($r['ok'], $name . ': ' . $r['reason']);
            $this->assertSame($level, $r['level'], $name);
            $d = KeyAttestation::description(\Radiance\Der::extensions($chain[0])[KeyAttestation::OID]);
            $this->assertSame($challenge, $d['challenge'], $name);
            $this->assertSame([$package], $d['packages'], $name);
            $this->assertSame(0, $d['boot_state'], $name . ': verified boot');
            $this->assertTrue($d['locked'], $name);
            $this->assertSame('not our app', KeyAttestation::check($chain, $challenge, self::PACKAGE, [$signer], null, null, $made)['reason'], $name);
        }
        // a remotely provisioned chain lasts weeks: today it is out of its dates; the factory one stays good
        [$chain, $want] = self::real('caiman_sdk36_TEE_EC_RKP');
        $r = KeyAttestation::check($chain, base64_decode($want['attestationChallenge']), 'com.google.android.attestation', [bin2hex(base64_decode('EDk47kU35Z6O55L2VFBPuDRvxrNG0LvEQV/DOfz8jsE='))], null, null, strtotime('2026-10-31'));
        $this->assertSame('certificate 2 is out of its dates', $r['reason']);
        // the Pixel 2 was a developer's phone, unlocked (Google's library reads deviceLocked false, UNVERIFIED): refused
        // for that, also in 2030, long past its factory chain's dates (which do not count)
        [$chain, $want] = self::real('walleye_sdk27_TEE_EC_NONE');
        $this->assertFalse($want['hardwareEnforced']['rootOfTrust']['deviceLocked']);
        foreach ([null, strtotime('2030-01-01')] as $when) {
            $r = KeyAttestation::check($chain, base64_decode($want['attestationChallenge']), 'com.google.android.attestation', [bin2hex(base64_decode('EDk47kU35Z6O55L2VFBPuDRvxrNG0LvEQV/DOfz8jsE='))], null, null, $when);
            $this->assertSame('the phone is rooted or unlocked', $r['reason']);
            $this->assertSame('tee', $r['level']);
        }
    }

    public function test_googles_roots_are_kept_two_keys_five_certificates(): void
    {
        $roots = KeyAttestation::roots();
        $this->assertCount(5, $roots);
        $keys = [];
        foreach ($roots as $pem) {
            $keys[] = openssl_pkey_get_details(openssl_pkey_get_public($pem))['key'];
        }
        $this->assertCount(2, array_unique($keys), 'the RSA root re-issued with new dates, and the EC CA1');
    }

    public function test_der_reads_long_tags_and_oids(): void
    {
        $el = Der::root(self::ctx(709, self::octets('x')));
        $this->assertSame([Der::CONTEXT, true, 709], array_slice($el, 0, 3));
        $oid = "\x06\x0a\x2b\x06\x01\x04\x01\xd6\x79\x02\x01\x11";
        $this->assertSame(KeyAttestation::OID, Der::oid($oid, Der::root($oid)));
        $this->expectException(\UnexpectedValueException::class);
        Der::root("\x30\x05\x01");
    }
}

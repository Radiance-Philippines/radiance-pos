<?php
namespace Radiance;

/**
 * Whether a phone's key was made in its hardware, by our app, on a phone that is not rooted or unlocked: Android key
 * attestation, checked here on the server as Google asks
 * (https://developer.android.com/privacy-and-security/security-key-attestation), for Radiance Kasama, the phone app
 * (#172; the owner's "Phone locked to one person", the time clock's #173). docs/android/DESIGN.md section 2.
 *
 * The phone sends its key's certificate chain, leaf first. It is proven when:
 *   1. each certificate is signed by the next, and the last by one of Google's roots (core/attestation-roots.json);
 *   2. none of them is revoked or suspended (Google's status list, when it could be read);
 *   3. the attestation extension (1.3.6.1.4.1.11129.2.1.17), the one nearest the root, says: the challenge is the one
 *      we gave (the link's one-time code), the key lives in the TEE or a StrongBox, the phone booted verified and
 *      locked, and the app is ours (its package and one of our signing certificates).
 * A remotely provisioned chain (Google's "Droid CA" certificates, or one to the new EC root CA1) must also be within
 * its dates; a factory chain stays good past them, as Google says. Anything else is "not proven", with the reason; nothing here throws.
 * Unit-tested: tests/KeyAttestationTest.php (chains made by openssl with the extension built here).
 */
final class KeyAttestation
{
    public const OID = '1.3.6.1.4.1.11129.2.1.17';

    /** Google's list of revoked and suspended attestation certificates */
    public const STATUS_URL = 'https://android.googleapis.com/attestation/status';

    /** The list kept this long (seconds) before it is read again */
    public const STATUS_KEEP = 86400;

    /** What the live link passes when Google's list could not be read: no key is proven then (fail closed) */
    public const STATUS_UNREAD = ['__unread' => true];
    /** attestationSecurityLevel */
    public const LEVELS = [0 => 'software', 1 => 'tee', 2 => 'strongbox'];
    /** the AuthorizationList tags read here */
    private const ROOT_OF_TRUST = 704;

    /**
     * Google's status list (its "entries", serial => {status, reason}) for a live link: read from $cache while it is
     * younger than STATUS_KEEP, else fetched (and kept); STATUS_UNREAD when neither works. A staging copy never asks.
     * @return array<string, mixed>
     */
    public static function live_status(string $cache, ?int $now = null): array
    {
        $now ??= time();
        $kept = is_file($cache) && $now - (int) @filemtime($cache) < self::STATUS_KEEP ? json_decode((string) @file_get_contents($cache), true) : null;
        if (is_array($kept)) {
            return $kept;
        }
        $body = false;
        if (!Staging::refuse('attestation-status') && function_exists('curl_init')) {
            $ch = curl_init(self::STATUS_URL);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $body = curl_exec($ch);
            if ((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
                $body = false;
            }
        }
        $answer = is_string($body) ? json_decode($body, true) : null;
        $entries = is_array($answer) && is_array($answer['entries'] ?? null) ? $answer['entries'] : null;
        if ($entries === null) {
            return self::STATUS_UNREAD;
        }
        if (is_dir(dirname($cache)) && @file_put_contents($cache . '.tmp', (string) json_encode($entries), LOCK_EX) !== false) {
            @rename($cache . '.tmp', $cache);
        }

        return $entries;
    }
    private const APPLICATION_ID = 709;

    /**
     * @param list<string> $chain DER certificates, the phone's key first
     * @param list<string> $signers our app's signing certificates' SHA-256, lower-case hex
     * @param list<string>|null $roots PEM roots (tests); null: Google's
     * @param array<string, mixed>|null $status Google's status list (its "entries"), null when it could not be read
     * @return array{ok: bool, level: string, reason: string, public_key: string}
     */
    public static function check(array $chain, string $challenge, string $package, array $signers, ?array $roots = null, ?array $status = null, ?int $now = null): array
    {
        $now ??= time();
        $fail = static fn (string $reason, string $level = ''): array => ['ok' => false, 'level' => $level, 'reason' => $reason, 'public_key' => ''];
        if ($chain === [] || count($chain) > 10) {
            return $fail('no chain');
        }
        $certs = [];
        foreach ($chain as $der) {
            $x = @openssl_x509_read(self::pem($der));
            if ($x === false) {
                return $fail('a certificate that cannot be read');
            }
            $certs[] = $x;
        }
        // 1. signed one by one, up to a root of Google's
        for ($i = 0, $n = count($certs); $i < $n - 1; $i++) {
            $issuer = openssl_pkey_get_public($certs[$i + 1]);
            if ($issuer === false || openssl_x509_verify($certs[$i], $issuer) !== 1) {
                return $fail('the chain is broken at certificate ' . ($i + 1));
            }
        }
        $root_kind = null;
        foreach ($roots ?? self::roots() as $pem) {
            $key = openssl_pkey_get_public($pem);
            if ($key !== false && openssl_x509_verify(end($certs), $key) === 1) {
                $root_kind = openssl_pkey_get_details($key)['type'] === OPENSSL_KEYTYPE_EC ? 'ec' : 'rsa';
                break;
            }
        }
        if ($root_kind === null) {
            return $fail('not signed by Google');
        }
        // 2. revoked or suspended; a remotely provisioned chain (RKP: Google's "Droid CA" certificates, or the EC root)
        // within its dates, as its certificates last weeks; a factory chain stays good past its dates
        $infos = array_map(static fn ($x): array => openssl_x509_parse($x) ?: [], $certs);
        $rkp = $root_kind === 'ec';
        foreach ($infos as $info) {
            $rkp = $rkp || (($info['subject']['O'] ?? '') === 'Google LLC');
        }
        // a live link without Google's list proves nothing: a revoked certificate would pass unseen (Aikido: fail open)
        if (isset($status['__unread'])) {
            return $fail('revocation status unavailable');
        }
        foreach ($certs as $i => $x) {
            $info = $infos[$i];
            $serial = ltrim(strtolower((string) ($info['serialNumberHex'] ?? '')), '0');
            $entries = (array) ($status ?? []);
            if ($serial !== '' && isset($entries[$serial]) && in_array(strtoupper((string) ($entries[$serial]['status'] ?? '')), ['REVOKED', 'SUSPENDED'], true)) {
                return $fail('certificate ' . ($i + 1) . ' is ' . strtolower((string) $entries[$serial]['status']));
            }
            if ($rkp && (($info['validFrom_time_t'] ?? 0) > $now || ($info['validTo_time_t'] ?? PHP_INT_MAX) < $now)) {
                return $fail('certificate ' . ($i + 1) . ' is out of its dates');
            }
        }
        // 3. the attestation, nearest the root
        $description = null;
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            try {
                $ext = Der::extensions($chain[$i]);
            } catch (\UnexpectedValueException $e) {
                return $fail('certificate ' . ($i + 1) . ' cannot be read');
            }
            if (isset($ext[self::OID])) {
                $description = $ext[self::OID];
                break;
            }
        }
        if ($description === null) {
            return $fail('no attestation');
        }
        try {
            $d = self::description($description);
        } catch (\UnexpectedValueException $e) {
            return $fail('the attestation cannot be read');
        }
        $level = self::LEVELS[$d['level']] ?? 'unknown';
        if (!hash_equals($challenge, $d['challenge'])) {
            return $fail('not made for this link', $level);
        }
        if ($d['level'] < 1) {
            return $fail('the key is not in the phone\'s hardware', $level);
        }
        if ($d['boot_state'] !== 0 || $d['locked'] !== true) {
            return $fail('the phone is rooted or unlocked', $level);
        }
        if (!in_array($package, $d['packages'], true)) {
            return $fail('not our app', $level);
        }
        if (array_intersect(array_map('strtolower', $signers), $d['signers']) === []) {
            return $fail('not our app\'s signature', $level);
        }
        $leaf = openssl_pkey_get_details(openssl_pkey_get_public($certs[0]) ?: openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']));

        return ['ok' => true, 'level' => $level, 'reason' => '', 'public_key' => (string) ($leaf['key'] ?? '')];
    }

    /**
     * The KeyDescription's parts read here
     * @return array{level: int, challenge: string, boot_state: ?int, locked: ?bool, packages: list<string>, signers: list<string>}
     */
    public static function description(string $der): array
    {
        $parts = Der::children($der, Der::root($der));
        if (count($parts) < 8) {
            throw new \UnexpectedValueException('KeyDescription: too short');
        }
        $out = [
            'level' => Der::int($der, $parts[1]),
            'challenge' => Der::bytes($der, $parts[4]),
            'boot_state' => null,
            'locked' => null,
            'packages' => [],
            'signers' => [],
        ];
        // the root of trust from the hardware's list only; the app from either list
        foreach ([[$parts[7], true], [$parts[6], false]] as [$list, $hardware]) {
            foreach (Der::children($der, $list) as $field) {
                if ($field[0] !== Der::CONTEXT) {
                    continue;
                }
                $value = Der::children($der, $field)[0] ?? null;
                if ($value === null) {
                    continue;
                }
                if ($field[2] === self::ROOT_OF_TRUST && $hardware && $out['boot_state'] === null) {
                    $rot = Der::children($der, $value);
                    $out['locked'] = Der::bytes($der, $rot[1]) !== "\x00";
                    $out['boot_state'] = Der::int($der, $rot[2]);
                } elseif ($field[2] === self::APPLICATION_ID && $out['packages'] === []) {
                    $app = Der::bytes($der, $value);
                    $sets = Der::children($app, Der::root($app));
                    foreach (Der::children($app, $sets[0]) as $info) {
                        $out['packages'][] = Der::bytes($app, Der::children($app, $info)[0]);
                    }
                    foreach (isset($sets[1]) ? Der::children($app, $sets[1]) : [] as $digest) {
                        $out['signers'][] = bin2hex(Der::bytes($app, $digest));
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> Google's roots, PEM */
    public static function roots(): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/attestation-roots.json'), true);

        return array_values(array_filter((array) ($data['roots'] ?? []), 'is_string'));
    }

    public static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }
}

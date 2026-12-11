<?php
namespace Radiance;

/**
 * The phones linked to the shop's people (#172; the owner's "Phone locked to one person"; docs/android/DESIGN.md
 * section 2; migrations 0027, 0034): each person shows a one-time QR in their own Profile (#194; owner, 2026-11-01:
 * "dapat sa sarili nilang account sila mag lilink phone"), their phone makes a key in its hardware and links with it,
 * an owner or admin approves it ("tas yung owner / admin mag aapprove"), and every request it makes after that is
 * signed by that key.
 *
 *   make_link()   a one-time code for a person: 10 minutes, once; kept hashed
 *   link()        the phone's first request: the code, its public key and the key's attestation chain; "attested" says
 *                 how well the phone proved itself (core/KeyAttestation: "tee" / "strongbox", or "" when it could not),
 *                 which the time clock needs. With $wait saying so the phone WAITS for approval (it can do nothing
 *                 until then, and the person's approved phone keeps working); otherwise it is approved at once. One
 *                 phone per person: an approved one revokes the one before, a new one waiting replaces one waiting
 *   approve()     an owner or admin approves a waiting phone (never their own): the person's earlier phone is revoked
 *   reject()      an owner or admin turns a waiting phone down: it is revoked
 *   needs_approval()  a phone of this person waits, unless they are an owner or admin and no one else can approve it
 *   verify()      every later request: X-Rpos-Phone, X-Rpos-Time (±120 s of the server's clock) and X-Rpos-Sig, an
 *                 ECDSA-SHA256 signature of "METHOD\nURI\nTIME\nsha256(body)"; a signature is accepted once. A phone
 *                 still waiting is verified too (modules/api refuses it everything)
 *   revoke()      a phone is unlinked (by its person, or an owner or admin)
 * Unit-tested: tests/PhonesTest.php, tests/PhonesApprovalTest.php.
 */
final class Phones
{
    public const PACKAGE = 'com.radianceph.pos';
    public const LINK_MINUTES = 10;
    public const SKEW = 120;
    /** signatures are remembered this long (more than twice the skew, so none comes back in time) */
    public const SIG_KEEP = 300;
    public const CODE = '/^[A-Za-z0-9_-]{24}$/D';

    /** @return string the code (shown once, in the QR) */
    public static function make_link(object $db, int $person_id, int $made_by, \DateTimeImmutable $now): string
    {
        $code = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $db->exec('INSERT INTO {rpos_phone_links} (code_hash, person_id, made_by, made_at, expires_at) VALUES (:h, :p, :by, :at, :until)', [
            'h' => hash('sha256', $code), 'p' => $person_id, 'by' => $made_by, 'at' => $now->format('Y-m-d H:i:s'),
            'until' => $now->modify('+' . self::LINK_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
        ]);

        return $code;
    }

    /** What the QR holds: the shop's own address for linking, with the code */
    public static function link_url(string $base_url, string $code): string
    {
        return rtrim($base_url, '/') . '/api/v1/link?code=' . rawurlencode($code);
    }

    /**
     * The phone's first request
     * @param array<string, mixed> $body code, public_key (base64 DER), chain (base64 DER list, the key first), model,
     *                                   android, app_version
     * @param list<string> $signers our app's signing certificates' SHA-256
     * @param list<string> $packages the app's package names it may come from (the test build's too, off the live shops)
     * @return array{ok: bool, error?: string, phone_id?: int, person_id?: int, attested?: string, reason?: string}
     */
    public static function link(object $db, array $body, array $signers, \DateTimeImmutable $now, ?array $roots = null, ?array $status = null, array $packages = [self::PACKAGE], ?\Closure $wait = null): array
    {
        $code = is_string($body['code'] ?? null) ? $body['code'] : '';
        if (preg_match(self::CODE, $code) !== 1) {
            return ['ok' => false, 'error' => 'code'];
        }
        $row = $db->row('SELECT * FROM {rpos_phone_links} WHERE code_hash = :h', ['h' => hash('sha256', $code)]);
        if ($row === null || $row['used_at'] !== null || (string) $row['expires_at'] < $now->format('Y-m-d H:i:s')) {
            return ['ok' => false, 'error' => $row === null ? 'code' : ($row['used_at'] !== null ? 'code_used' : 'code_expired')];
        }
        $person_id = (int) $row['person_id'];
        // an access key's own employee (#213, core/AccessKey) links no phone: it would outlive the key
        if (AccessKey::is($db, $person_id)) {
            return ['ok' => false, 'error' => 'code'];
        }
        $chain = [];
        foreach (is_array($body['chain'] ?? null) ? array_slice($body['chain'], 0, 10) : [] as $b64) {
            $der = is_string($b64) ? base64_decode($b64, true) : false;
            if ($der === false || strlen($der) > 16384) {
                return ['ok' => false, 'error' => 'chain'];
            }
            $chain[] = $der;
        }
        $attested = '';
        $reason = 'no attestation';
        $public = null;
        if ($chain !== []) {
            // our app, or (off the live shops) its test build beside it
            foreach ($packages as $package) {
                $check = KeyAttestation::check($chain, $code, $package, $signers, $roots, $status, $now->getTimestamp());
                if ($check['ok'] || $check['reason'] !== 'not our app') {
                    break;
                }
            }
            $reason = $check['reason'];
            if ($check['ok']) {
                $attested = $check['level'];
                $public = $check['public_key'];
            }
        }
        if ($public === null) {
            // not proven: the key the phone says it has (it can still scan; the time clock asks for a proven one)
            $der = is_string($body['public_key'] ?? null) ? base64_decode($body['public_key'], true) : false;
            $public = $der === false ? null : self::spki_pem($der);
            if ($public === null) {
                return ['ok' => false, 'error' => 'public_key'];
            }
        }
        $text = static fn (string $k, int $max): string => mb_substr(trim((string) (is_scalar($body[$k] ?? null) ? $body[$k] : '')), 0, $max);
        $at = $now->format('Y-m-d H:i:s');
        $phone_id = 0;
        $claimed = false;
        $waiting = $wait !== null && (bool) $wait($person_id);
        $db->transaction(static function (object $db) use ($person_id, $public, $chain, $attested, $text, $at, $row, $waiting, &$phone_id, &$claimed): void {
            // the code is claimed first, under the write lock (Aikido: two requests with one QR at once): the one that
            // claims it links its phone, the other changes nothing
            $claimed = $db->exec('UPDATE {rpos_phone_links} SET used_at = :at WHERE code_hash = :h AND used_at IS NULL AND expires_at >= :at', ['at' => $at, 'h' => $row['code_hash']]) === 1;
            if (!$claimed) {
                return;
            }
            // one waiting phone per person: an earlier one still waiting is replaced; an approved one stays until this
            // one is approved (approve()), or goes now when this one needs no approval
            $db->exec('UPDATE {rpos_phones} SET revoked_at = :at, revoked_by = :by WHERE person_id = :p AND revoked_at IS NULL' . ($waiting ? ' AND waiting = 1' : ''), ['at' => $at, 'by' => (int) $row['made_by'], 'p' => $person_id]);
            $db->exec('INSERT INTO {rpos_phones} (person_id, public_key, attestation, attested, model, android, app_version, linked_at, linked_by, waiting, approved_at, approved_by)'
                . ' VALUES (:p, :k, :att, :level, :model, :android, :v, :at, :by, :waiting, :approved_at, :approved_by)', [
                    'p' => $person_id, 'k' => $public, 'att' => implode('.', array_map('base64_encode', $chain)), 'level' => $attested,
                    'model' => $text('model', 80), 'android' => $text('android', 20), 'v' => $text('app_version', 20), 'at' => $at, 'by' => (int) $row['made_by'],
                    'waiting' => $waiting ? 1 : 0, 'approved_at' => $waiting ? null : $at, 'approved_by' => $waiting ? null : (int) $row['made_by'],
                ]);
            $phone_id = (int) $db->value('SELECT MAX(phone_id) FROM {rpos_phones} WHERE person_id = :p', ['p' => $person_id]);
            $db->exec('UPDATE {rpos_phone_links} SET used_by_phone = :phone WHERE code_hash = :h', ['phone' => $phone_id, 'h' => $row['code_hash']]);
        });
        if (!$claimed) {
            return ['ok' => false, 'error' => 'code_used'];
        }

        return ['ok' => true, 'phone_id' => $phone_id, 'person_id' => $person_id, 'attested' => $attested, 'reason' => $attested === '' ? $reason : '', 'waiting' => $waiting];
    }

    /** Whoever may approve the shop's phones: the Employees permission (the owner or an admin), never Radiance support */
    public static function may_approve(object $db, int $person_id): bool
    {
        return Grants::has_module($db, $person_id, 'employees') && !Support::is($db, $person_id);
    }

    /**
     * The people who may approve this person's phone: everyone with the Employees permission but the person themself
     * (and never Radiance support)
     * @return list<int>
     */
    public static function approvers(object $db, int $person_id): array
    {
        $out = [];
        foreach ($db->select('SELECT person_id FROM {employees} WHERE deleted = 0 AND person_id <> :p ORDER BY person_id', ['p' => $person_id]) as $r) {
            if (self::may_approve($db, (int) $r['person_id'])) {
                $out[] = (int) $r['person_id'];
            }
        }

        return $out;
    }

    /**
     * Whether this person's new phone waits for approval (#194, the owner's dialog): always, unless they are an owner
     * or admin and the shop has no one else who can approve it (then it is approved at once, noted in the activity log)
     */
    public static function needs_approval(object $db, int $person_id): bool
    {
        return !(self::may_approve($db, $person_id) && self::approvers($db, $person_id) === []);
    }

    /**
     * An owner or admin approves a waiting phone: it works from now on, and the person's earlier phone is revoked (one
     * phone per person). Never their own phone (another owner or admin approves it).
     */
    public static function approve(object $db, int $phone_id, int $by, \DateTimeImmutable $now): bool
    {
        $phone = $db->row('SELECT phone_id, person_id FROM {rpos_phones} WHERE phone_id = :id AND waiting = 1 AND revoked_at IS NULL', ['id' => $phone_id]);
        if ($phone === null || (int) $phone['person_id'] === $by) {
            return false;
        }
        $at = $now->format('Y-m-d H:i:s');
        $db->transaction(static function (object $db) use ($phone, $by, $at): void {
            $db->exec('UPDATE {rpos_phones} SET revoked_at = :at, revoked_by = :by WHERE person_id = :p AND revoked_at IS NULL AND phone_id <> :id', ['at' => $at, 'by' => $by, 'p' => (int) $phone['person_id'], 'id' => (int) $phone['phone_id']]);
            $db->exec('UPDATE {rpos_phones} SET waiting = 0, approved_at = :at, approved_by = :by WHERE phone_id = :id', ['at' => $at, 'by' => $by, 'id' => (int) $phone['phone_id']]);
        });

        return true;
    }

    /** An owner or admin turns a waiting phone down: revoked, marked rejected; the person's approved phone stays */
    public static function reject(object $db, int $phone_id, int $by, \DateTimeImmutable $now): bool
    {
        if ($db->value('SELECT phone_id FROM {rpos_phones} WHERE phone_id = :id AND waiting = 1 AND revoked_at IS NULL', ['id' => $phone_id]) === null) {
            return false;
        }
        $db->exec('UPDATE {rpos_phones} SET revoked_at = :at, revoked_by = :by, rejected = 1 WHERE phone_id = :id AND waiting = 1 AND revoked_at IS NULL', ['at' => $now->format('Y-m-d H:i:s'), 'by' => $by, 'id' => $phone_id]);

        return true;
    }

    /** P-256's group order n, big-endian */
    private const P256_N = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';

    /**
     * An ECDSA P-256 signature (DER) as r and the smaller of s and n - s, 32 bytes each: both forms of one signature
     * give the same bytes, so a replay can't pass as a new request by flipping s. Anything else is returned as it is.
     */
    public static function canonical_sig(string $der): string
    {
        $at = 0;
        $int = static function () use ($der, &$at): ?string {
            if (($der[$at] ?? '') !== "\x02") {
                return null;
            }
            $len = ord($der[$at + 1] ?? "\x00");
            if ($len < 1 || $len > 33) {
                return null;
            }
            $value = substr($der, $at + 2, $len);
            $at += 2 + $len;
            $value = ltrim($value, "\x00");

            return strlen($value) > 32 ? null : str_pad($value, 32, "\x00", STR_PAD_LEFT);
        };
        if (($der[0] ?? '') !== "\x30" || ord($der[1] ?? "\x00") !== strlen($der) - 2) {
            return $der;
        }
        $at = 2;
        $r = $int();
        $s = $r === null ? null : $int();
        if ($s === null || $at !== strlen($der)) {
            return $der;
        }
        // n - s, byte by byte from the end
        $n = (string) hex2bin(self::P256_N);
        $other = '';
        $borrow = 0;
        for ($i = 31; $i >= 0; $i--) {
            $d = ord($n[$i]) - ord($s[$i]) - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $other = chr($d + 256 * $borrow) . $other;
        }

        return $r . (strcmp($s, $other) <= 0 ? $s : $other);
    }

    /** A public key no phone holds (made once a request), for unusable phones' checks */
    private static function throwaway_key(): ?\OpenSSLAsymmetricKey
    {
        static $key = false;
        if ($key === false) {
            $made = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $public = $made !== false ? (openssl_pkey_get_details($made)['key'] ?? '') : '';
            $key = $public !== '' ? (openssl_pkey_get_public($public) ?: null) : null;
        }

        return $key;
    }

    /**
     * A signed request: the phone's row (not revoked, with its person still an employee and not banned in Radiance ID:
     * Aikido, a ban ends the phone's API as it ends the person's sign-ins), or the reason it is refused
     * @return array{ok: bool, error?: string, phone?: array<string, mixed>}
     */
    public static function verify(object $db, string $method, string $uri, string $body, array $headers, int $now): array
    {
        $phone_id = (int) ($headers['phone'] ?? 0);
        $time = (string) ($headers['time'] ?? '');
        $sig = base64_decode((string) ($headers['sig'] ?? ''), true);
        if ($phone_id <= 0 || preg_match('/^\d{9,11}$/D', $time) !== 1 || $sig === false || $sig === '' || strlen($sig) > 160) {
            return ['ok' => false, 'error' => 'unsigned'];
        }
        if (abs($now - (int) $time) > self::SKEW) {
            return ['ok' => false, 'error' => 'clock'];
        }
        $phone = $db->row('SELECT p.*, e.deleted FROM {rpos_phones} p JOIN {employees} e ON e.person_id = p.person_id WHERE p.phone_id = :id', ['id' => $phone_id]);
        $usable = $phone !== null && $phone['revoked_at'] === null && (int) $phone['deleted'] === 0 && !AccessKey::is($db, (int) $phone['person_id'])
            && !RadianceIdBans::has($db, (int) $phone['person_id']);
        // an unusable phone is checked against a throwaway key, so it takes as long as a real one
        $key = $usable ? openssl_pkey_get_public((string) $phone['public_key']) : self::throwaway_key();
        $message = strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body);
        $signed = $key !== false && $key !== null && openssl_verify($message, $sig, $key, OPENSSL_ALGO_SHA256) === 1;
        if (!$usable || !$signed) {
            // one answer for an unknown, unlinked, banned or wrongly signed phone: a caller who is not signed in can't
            // tell which phone ids exist (Aikido: Exposure of Sensitive Information)
            return ['ok' => false, 'error' => 'unlinked'];
        }
        // once only
        $db->exec('DELETE FROM {rpos_phone_sigs} WHERE at < :old', ['old' => $now - self::SIG_KEEP]);
        try {
            // the signature in its one canonical form: (r, s) and (r, n - s) are the same signature (Aikido: replay)
            $db->exec('INSERT INTO {rpos_phone_sigs} (sig_hash, phone_id, at) VALUES (:h, :p, :at)', ['h' => hash('sha256', self::canonical_sig($sig)), 'p' => $phone_id, 'at' => $now]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'replay'];
        }
        $db->exec('UPDATE {rpos_phones} SET last_seen_at = :at WHERE phone_id = :id', ['at' => date('Y-m-d H:i:s', $now), 'id' => $phone_id]);

        return ['ok' => true, 'phone' => $phone];
    }

    public static function revoke(object $db, int $phone_id, int $by, \DateTimeImmutable $now): bool
    {
        $db->exec('UPDATE {rpos_phones} SET revoked_at = :at, revoked_by = :by WHERE phone_id = :id AND revoked_at IS NULL', ['at' => $now->format('Y-m-d H:i:s'), 'by' => $by, 'id' => $phone_id]);

        return (int) $db->value('SELECT COUNT(*) FROM {rpos_phones} WHERE phone_id = :id AND revoked_by = :by', ['id' => $phone_id, 'by' => $by]) > 0;
    }

    /**
     * The person's approved phone now (not revoked, not waiting), or null
     * @return array<string, mixed>|null
     */
    public static function of(object $db, int $person_id): ?array
    {
        return $db->row("SELECT phone_id, model, android, app_version, attested, linked_at, last_seen_at, push_token <> '' AS alerts FROM {rpos_phones} WHERE person_id = :p AND revoked_at IS NULL AND waiting = 0 ORDER BY phone_id DESC LIMIT 1", ['p' => $person_id]);
    }

    /**
     * The person's phone waiting for approval (#194), or null
     * @return array<string, mixed>|null
     */
    public static function waiting_of(object $db, int $person_id): ?array
    {
        return $db->row('SELECT phone_id, model, android, app_version, attested, linked_at FROM {rpos_phones} WHERE person_id = :p AND revoked_at IS NULL AND waiting = 1 ORDER BY phone_id DESC LIMIT 1', ['p' => $person_id]);
    }

    /** A public key (DER SubjectPublicKeyInfo) as PEM, if it is an EC P-256 key */
    public static function spki_pem(string $der): ?string
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return null;
        }

        return $details['key'];
    }

    /** @return list<string> our app's signing certificates (core/app-signers.json: the release key; the debug one off the live shops) */
    public static function signers(bool $live): array
    {
        $data = json_decode((string) @file_get_contents(__DIR__ . '/app-signers.json'), true);
        $out = [];
        foreach ((array) ($data['signers'] ?? []) as $s) {
            if (is_array($s) && is_string($s['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $s['sha256']) === 1 && (!$live || empty($s['debug']))) {
                $out[] = $s['sha256'];
            }
        }

        return $out;
    }
}

<?php
namespace Radiance\Sync;

use Radiance\Phones;

/**
 * The shop's paired devices (the Radiance POS apps: a Windows PC now, a phone or tablet later; radiance-pos-apps#6,
 * P2.4; docs/SYNC.md sections 2 to 4; migration 0041). As Kasama's phones (core/Phones), each request is signed by a key
 * the device made in its own hardware (EC P-256: the TPM on Windows) that never leaves it.
 *
 *   make_code()  a one-time pairing code an owner or admin makes in Office > Devices: 12 characters of Crockford's
 *                base32 (60 bits; typed on the PC, so shown as K7QM-2XRP-9WTD), 10 minutes, once; kept hashed
 *   pair()       the device's first request: the code, its public key, its name; signed with that same key (it proves
 *                the device holds it). The first pairing turns the shop's sync on (rpos_sync_self.enabled = 1); in the
 *                same transaction the sync's triggers are made, if the shop has none (Triggers::create, #330), so they
 *                are there before the device's copy is made; then run/status/<slug>.json (core/ShopStatus, #343)
 *   verify()     every later request: X-Rpos-Device, X-Rpos-Time (±120 s) and X-Rpos-Sig, a DER ECDSA-SHA256 signature
 *                of "METHOD\nREQUEST_URI\nTIME\nhex(sha256(body))\nPERSON" in strict base64, PERSON the X-Rpos-Person
 *                header exactly as sent ("" without one: always five lines, pairing too); each signed text accepted
 *                once per device (the replay guard keys on the device and the text, never on the signature's bytes: an
 *                ECDSA signature has a second valid form, s and n - s, and base64 has lenient spellings; a Range header,
 *                not signed, is part of the key, so a download resumed in the same second is not a replay)
 *   signin_*     the online sign-in's limit: 5 wrong passwords per device in 10 minutes
 *   mint_token() the online sign-in gives the person a token for this device (30 days, kept hashed): a device's
 *                changes and its pulls carry a person who signed in on it (person(), token_ok())
 *   revoke()     an owner or admin unpairs a device: it is refused from its next request, its people's tokens with it;
 *                the shop's last device unpaired turns its sync off (nothing is logged until the next pairing) and, in
 *                the same transaction, takes the sync's triggers out (Triggers::drop, #330: a shop without a device
 *                keeps none; the log and its seq stay as they are); then run/status/<slug>.json (#343)
 *   paired()     how many devices the shop has paired (not unpaired): what the triggers and the status file follow
 * Unit-tested: tests/SyncDevicesTest.php; over HTTP: tests/SyncHttpTest.php.
 */
final class Devices
{
    public const LINK_MINUTES = 10;
    public const SKEW = 120;
    public const SIG_KEEP = 300;
    public const SIGNIN_FAILS = 5;
    public const SIGNIN_WINDOW = 600;
    /** Crockford's base32: no I, L, O, U */
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const CODE_LENGTH = 12;
    public const KEY_STORES = ['tpm', 'software', 'strongbox', 'tee'];
    /** A person's token on a device lasts as their offline sign-in does (DESIGN §9) */
    public const TOKEN_DAYS = 30;
    /** An entry made up to this long after its token ran out is still taken (the device's clock and the server's) */
    public const TOKEN_SKEW = 300;
    public const PLATFORMS = ['windows', 'android'];

    /** @return string the code, ungrouped (shown once) */
    public static function make_code(object $db, int $made_by, \DateTimeImmutable $now): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, 31)];
        }
        $db->exec('INSERT INTO {rpos_device_links} (code_hash, made_by, made_at, expires_at) VALUES (:h, :by, :at, :until)', [
            'h' => hash('sha256', $code), 'by' => $made_by, 'at' => $now->format('Y-m-d H:i:s'),
            'until' => $now->modify('+' . self::LINK_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
        ]);

        return $code;
    }

    /** The code as the owner reads it: K7QM-2XRP-9WTD */
    public static function grouped(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /** A typed code as stored: any case, dashes and spaces left out, Crockford's I and L read as 1 and O as 0; null: not one */
    public static function normal(string $typed): ?string
    {
        $code = strtr(strtoupper(preg_replace('/[\s-]+/', '', $typed) ?? ''), ['I' => '1', 'L' => '1', 'O' => '0']);

        return preg_match('/^[0-9A-HJKMNP-TV-Z]{' . self::CODE_LENGTH . '}$/D', $code) === 1 ? $code : null;
    }

    /**
     * The device's first request
     * @param array<string, mixed> $body code, public_key (base64 DER SPKI, EC P-256), key_store, name, platform, app_version, schema
     * @param array{sig?: string, time?: string, device?: string} $headers
     * @return array{ok: bool, error?: string, device_id?: int, made_by?: int, unlock_key?: string}
     */
    public static function pair(object $db, string $method, string $uri, string $raw, array $body, array $headers, int $now): array
    {
        $schema = $body['schema'] ?? null;
        if (!is_int($schema) || $schema < Tables::SCHEMA) {
            return ['ok' => false, 'error' => 'schema'];
        }
        $code = self::normal(is_string($body['code'] ?? null) ? $body['code'] : '');
        if ($code === null) {
            return ['ok' => false, 'error' => 'code'];
        }
        $der = is_string($body['public_key'] ?? null) ? base64_decode($body['public_key'], true) : false;
        $public = $der === false ? null : Phones::spki_pem($der);
        if ($public === null) {
            return ['ok' => false, 'error' => 'public_key'];
        }
        // the signature, with the key in the body: the device holds it
        $check = self::signature($public, $method, $uri, $raw, $headers, $now);
        if ($check !== null) {
            return ['ok' => false, 'error' => $check];
        }
        if ((string) ($headers['device'] ?? '') !== '0') {
            return ['ok' => false, 'error' => 'unsigned'];
        }
        $at = date('Y-m-d H:i:s', $now);
        $row = $db->row('SELECT * FROM {rpos_device_links} WHERE code_hash = :h', ['h' => hash('sha256', $code)]);
        if ($row === null) {
            return ['ok' => false, 'error' => 'code'];
        }
        if ($row['used_at'] !== null) {
            return ['ok' => false, 'error' => 'code_used'];
        }
        if ((string) $row['expires_at'] < $at) {
            return ['ok' => false, 'error' => 'code_expired'];
        }
        if (!self::remember_text($db, 0, hash('sha256', $public) . "\n" . self::signed_text($method, $uri, (string) ($headers['time'] ?? ''), $raw, (string) ($headers['person'] ?? '')), $now)) {
            return ['ok' => false, 'error' => 'replay'];
        }
        $text = static fn (string $k, int $max): string => mb_substr(trim((string) (is_scalar($body[$k] ?? null) ? $body[$k] : '')), 0, $max);
        $store = in_array($body['key_store'] ?? null, self::KEY_STORES, true) ? (string) $body['key_store'] : '';
        $platform = in_array($body['platform'] ?? null, self::PLATFORMS, true) ? (string) $body['platform'] : '';
        $unlock = base64_encode(random_bytes(32));
        $device_id = 0;
        $db->transaction(static function (object $db) use ($row, $public, $store, $platform, $text, $unlock, $schema, $at, $now, &$device_id): void {
            // used once: a second device with the same code finds it used, inside this one transaction
            if ($db->exec('UPDATE {rpos_device_links} SET used_at = :at WHERE code_hash = :h AND used_at IS NULL', ['at' => $at, 'h' => $row['code_hash']]) !== 1) {
                return;
            }
            $device_id = $db->insert('rpos_devices', [
                'name' => $text('name', 80), 'platform' => $platform, 'app_version' => $text('app_version', 20), 'public_key' => $public,
                'key_store' => $store, 'unlock_key' => $unlock, 'schema' => $schema, 'paired_at' => $at, 'paired_by' => (int) $row['made_by'],
                'last_seen_at' => $at,
            ]);
            $db->exec('UPDATE {rpos_device_links} SET used_by_device = :d WHERE code_hash = :h', ['d' => $device_id, 'h' => $row['code_hash']]);
            // fingerprint unlock (migrations/0046; the owner's answer): on for a phone or a tablet, off for a PC, until
            // Office > Devices switches it
            if (in_array($platform, ['android', 'ios'], true)) {
                try {
                    $db->exec('UPDATE {rpos_devices} SET platform_unlock = 1 WHERE device_id = :d', ['d' => $device_id]);
                } catch (\PDOException) {
                    // a shop file before 0046: no switch yet
                }
            }
            // the sync's triggers first (#330: a shop without a device has none), so the device's copy, made after this
            // answer, carries them and logs the device's own changes; a shop that has them keeps them as they are
            Triggers::create($db->pdo(), Triggers::db_prefix(), $now);
            // the shop's first device turns its sync on: from now on its own changes go into the log
            $db->exec('UPDATE {rpos_sync_self} SET enabled = 1 WHERE id = 1 AND enabled = 0');
        });
        Ids::forget();
        if ($device_id === 0) {
            return ['ok' => false, 'error' => 'code_used'];
        }
        \Radiance\ShopStatus::update($db, $now);

        return ['ok' => true, 'device_id' => $device_id, 'made_by' => (int) $row['made_by'], 'unlock_key' => $unlock];
    }

    /**
     * A signed request from a paired device: its row (not revoked), or the reason it is refused (unsigned, clock,
     * unpaired, revoked, signature, replay)
     * @param array{device?: string, time?: string, sig?: string} $headers
     * @return array{ok: bool, error?: string, device?: array<string, mixed>}
     */
    public static function verify(object $db, string $method, string $uri, string $body, array $headers, int $now): array
    {
        $device_id = (string) ($headers['device'] ?? '');
        if (preg_match('/^[1-9][0-9]{0,8}$/D', $device_id) !== 1) {
            return ['ok' => false, 'error' => 'unsigned'];
        }
        $device = $db->row('SELECT * FROM {rpos_devices} WHERE device_id = :id', ['id' => (int) $device_id]);
        // the signature first: an unsigned caller learns nothing about which devices exist
        $check = self::signature($device === null ? null : (string) $device['public_key'], $method, $uri, $body, $headers, $now);
        if ($check !== null && $check !== 'signature') {
            return ['ok' => false, 'error' => $check];
        }
        if ($device === null) {
            return ['ok' => false, 'error' => 'unpaired'];
        }
        if ($check !== null) {
            return ['ok' => false, 'error' => $check];
        }
        if ($device['revoked_at'] !== null) {
            return ['ok' => false, 'error' => 'revoked'];
        }
        $range = trim((string) ($headers['range'] ?? ''));
        $text = self::signed_text($method, $uri, (string) $headers['time'], $body, (string) ($headers['person'] ?? ''));
        if (!self::remember_text($db, (int) $device_id, $text . ($range === '' ? '' : "\nrange " . $range), $now)) {
            return ['ok' => false, 'error' => 'replay'];
        }
        $db->exec('UPDATE {rpos_devices} SET last_seen_at = :at WHERE device_id = :id', ['at' => date('Y-m-d H:i:s', $now), 'id' => (int) $device_id]);

        return ['ok' => true, 'device' => $device];
    }

    /**
     * The text a device signs: METHOD, REQUEST_URI, TIME, hex(sha256(body)) and PERSON (the X-Rpos-Person header exactly
     * as sent, "" without one: the review of 2026-11-08, so the person can't be changed on the way), five lines
     */
    public static function signed_text(string $method, string $uri, int|string $time, string $body, string $person): string
    {
        return strtoupper($method) . "\n" . $uri . "\n" . $time . "\n" . hash('sha256', $body) . "\n" . $person;
    }

    /** null: good; else unsigned / clock / signature */
    private static function signature(?string $public_pem, string $method, string $uri, string $body, array $headers, int $now): ?string
    {
        $time = (string) ($headers['time'] ?? '');
        $sig = self::strict_base64((string) ($headers['sig'] ?? ''));
        if (preg_match('/^\d{9,11}$/D', $time) !== 1 || $sig === false || $sig === '' || strlen($sig) > 160) {
            return 'unsigned';
        }
        if (abs($now - (int) $time) > self::SKEW) {
            return 'clock';
        }
        $key = $public_pem === null ? false : openssl_pkey_get_public($public_pem);
        if ($key === false || openssl_verify(self::signed_text($method, $uri, $time, $body, (string) ($headers['person'] ?? '')), $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return 'signature';
        }

        return null;
    }

    /**
     * Base64 as a signature header must be written: only A-Z a-z 0-9 + /, padded to a multiple of 4, the padding at the
     * end only, and the one spelling of its bytes (no whitespace, no missing or extra padding, no stray bits); false
     * otherwise
     */
    public static function strict_base64(string $text): string|false
    {
        if ($text === '' || strlen($text) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $text) !== 1) {
            return false;
        }
        $bytes = base64_decode($text, true);
        if ($bytes === false || base64_encode($bytes) !== $text) {
            return false;
        }

        return $bytes;
    }

    /**
     * A signed text accepted once per device (the replay guard: keyed on the device and the text it signed, so neither
     * a second form of the same ECDSA signature nor another spelling of its base64 gets the same request in twice);
     * false when it was seen in the last few minutes
     */
    private static function remember_text(object $db, int $device_id, string $text, int $now): bool
    {
        $db->exec('DELETE FROM {rpos_device_sigs} WHERE at < :old', ['old' => $now - self::SIG_KEEP]);
        try {
            $db->exec('INSERT INTO {rpos_device_sigs} (sig_hash, device_id, at) VALUES (:h, :d, :at)', ['h' => hash('sha256', $device_id . "\n" . $text), 'd' => $device_id, 'at' => $now]);
        } catch (\PDOException) {
            return false;
        }

        return true;
    }

    /**
     * A person's token on this device, from their online sign-in (it replaces the one before): [token, expires_at]. The
     * token is 32 random bytes in base64url without padding; only its sha256 is kept
     * @return array{0: string, 1: int}
     */
    public static function mint_token(object $db, int $device_id, int $person_id, int $now): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = $now + self::TOKEN_DAYS * 86400;
        $db->exec('INSERT INTO {rpos_device_people} (device_id, person_id, token_hash, issued_at, expires_at, revoked_at) VALUES (:d, :p, :h, :at, :until, NULL)'
            . ' ON CONFLICT (device_id, person_id) DO UPDATE SET token_hash = excluded.token_hash, issued_at = excluded.issued_at, expires_at = excluded.expires_at, revoked_at = NULL', [
                'd' => $device_id, 'p' => $person_id, 'h' => hash('sha256', $token), 'at' => $now, 'until' => $expires,
            ]);

        return [$token, $expires];
    }

    /**
     * Whether $token is $person_id's on this device, not revoked, good at $at (unix seconds: an entry's own time, or
     * now), the person still an employee of the shop
     */
    public static function token_ok(object $db, int $device_id, int $person_id, string $token, int $at, int $skew = 0): bool
    {
        if ($person_id <= 0 || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return false;
        }
        $row = $db->row('SELECT t.token_hash, t.expires_at FROM {rpos_device_people} t JOIN {employees} e ON e.person_id = t.person_id'
            . ' WHERE t.device_id = :d AND t.person_id = :p AND t.revoked_at IS NULL AND e.deleted = 0', ['d' => $device_id, 'p' => $person_id]);

        return $row !== null && hash_equals((string) $row['token_hash'], hash('sha256', $token)) && $at <= (int) $row['expires_at'] + $skew;
    }

    /**
     * The person a pull or a copy comes from: X-Rpos-Person "<person_id>.<token>", good now on this device; null when it
     * isn't one
     */
    public static function person(object $db, int $device_id, string $header, int $now): ?int
    {
        if (preg_match('/^([1-9][0-9]{0,9})\.([A-Za-z0-9_-]{43})$/D', trim($header), $m) !== 1) {
            return null;
        }

        return self::token_ok($db, $device_id, (int) $m[1], $m[2], $now) ? (int) $m[1] : null;
    }

    /** Whether this device may try a password now (5 wrong ones in 10 minutes: it waits) */
    public static function signin_allowed(array $device, int $now): bool
    {
        return (int) $device['signin_fails'] < self::SIGNIN_FAILS || $now - (int) $device['signin_fail_at'] >= self::SIGNIN_WINDOW;
    }

    public static function signin_failed(object $db, array $device, int $now): void
    {
        $fresh = $now - (int) $device['signin_fail_at'] >= self::SIGNIN_WINDOW;
        $db->exec('UPDATE {rpos_devices} SET signin_fails = :n, signin_fail_at = :at WHERE device_id = :id', [
            'n' => $fresh ? 1 : (int) $device['signin_fails'] + 1, 'at' => $fresh ? $now : (int) $device['signin_fail_at'], 'id' => (int) $device['device_id'],
        ]);
    }

    public static function signin_passed(object $db, array $device): void
    {
        $db->exec('UPDATE {rpos_devices} SET signin_fails = 0, signin_fail_at = 0 WHERE device_id = :id', ['id' => (int) $device['device_id']]);
    }

    /**
     * An owner or admin unpairs a device: whether it was paired. Its people's tokens go with it; the shop's last device
     * unpaired turns the sync off (nothing is logged until a device pairs again) and takes the sync's triggers out (#330;
     * the PM's rule: only when no paired device remains). The log's entries and its seq are left as they are
     */
    public static function revoke(object $db, int $device_id, int $by, \DateTimeImmutable $now): bool
    {
        $done = $db->transaction(static function (object $db) use ($device_id, $by, $now): bool {
            if ($db->exec('UPDATE {rpos_devices} SET revoked_at = :at, revoked_by = :by WHERE device_id = :id AND revoked_at IS NULL', [
                'at' => $now->format('Y-m-d H:i:s'), 'by' => $by, 'id' => $device_id,
            ]) !== 1) {
                return false;
            }
            $db->exec('UPDATE {rpos_device_people} SET revoked_at = :at WHERE device_id = :id AND revoked_at IS NULL', ['at' => $now->getTimestamp(), 'id' => $device_id]);
            if (self::paired($db->pdo(), Triggers::db_prefix()) === 0) {
                $db->exec('UPDATE {rpos_sync_self} SET enabled = 0 WHERE id = 1');
                Triggers::drop($db->pdo(), Triggers::db_prefix(), $now->getTimestamp());
            }

            return true;
        });
        Ids::forget();
        if ($done) {
            \Radiance\ShopStatus::update($db, $now->getTimestamp());
            // the unpaired device no longer holds the log back: what every other device has, older than a month, goes now
            try {
                Prune::run($db, $now->getTimestamp());
            } catch (\Throwable $e) {
                error_log('radiance-pos: pruning the sync log after an unpairing failed: ' . $e->getMessage());
            }
        }

        return $done;
    }

    /**
     * How many devices the shop has paired and not unpaired (rpos_devices without revoked_at): what the sync's triggers
     * (Triggers::settle) and the admin's status file (core/ShopStatus) follow. 0 on a file without the table (before
     * migrations/0041). Kasama's phones are not devices here: nothing of theirs reads the log (core/Phones)
     */
    public static function paired(\PDO $pdo, string $prefix = ''): int
    {
        try {
            return (int) $pdo->query('SELECT COUNT(*) FROM "' . $prefix . 'rpos_devices" WHERE revoked_at IS NULL')->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /** A problem the device met, for Office > Devices (cleared by its next good push) */
    public static function problem(object $db, int $device_id, string $what, int $now): void
    {
        $db->exec('UPDATE {rpos_devices} SET last_error = :e, last_error_at = :at WHERE device_id = :id', [
            'e' => mb_substr($what, 0, 500), 'at' => date('Y-m-d H:i:s', $now), 'id' => $device_id,
        ]);
    }

    /** Whoever may pair and unpair the shop's devices: the Employees permission (the owner or an admin), never Radiance support */
    public static function may(object $db, int $person_id): bool
    {
        return Phones::may_approve($db, $person_id);
    }
}

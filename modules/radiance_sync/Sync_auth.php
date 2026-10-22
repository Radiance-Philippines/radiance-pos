<?php
/**
 * Who may call the Radiance Store bridge (RadOSPOS controllers/Radiance_sync.php authenticate(), address_allowed(),
 * remember_nonce(); C-077, C-107). Everything here except the nonce needs no database, so an unsigned caller learns
 * nothing about it, and the checks run in RadOSPOS's order:
 *  1. off (404 not_found) unless the shop's .env has RADIANCE_SYNC_ENABLED=true and a RADIANCE_SYNC_SECRET of 32+ chars;
 *  2. HTTPS only (403), as CodeIgniter's is_https() decides it (HTTPS, X-Forwarded-Proto: https, Front-End-Https);
 *  3. RADIANCE_SYNC_ALLOW_IPS, when set: the caller's address must be in it, compared as packed addresses (403);
 *  4. X-Radiance-Timestamp (digits), X-Radiance-Nonce (16-64 lowercase hex), X-Radiance-Signature (64 lowercase hex)
 *     must all be there (401), the timestamp within 300 s of the server's clock (401), and the signature equal, in
 *     constant time, to hex(HMAC-SHA256(secret, METHOD "\n" REQUEST_URI "\n" timestamp "\n" nonce "\n" hex(SHA256(body))))
 *     (401);
 *  5. once the database answers, the nonce is recorded in {radiance_nonces}; a nonce seen before is a replay (401).
 * A refusal carries the reason for the log only; the caller sees "unauthorized" (401) or "forbidden" (403). The
 * secret, the signature and the nonce are never logged.
 */
final class Sync_auth
{
    public const CLOCK_SKEW = 300;
    public const NONCE_TTL = 900;
    public const SECRET_MIN = 32;

    /**
     * @param array<string, string> $env the shop's .env
     * @param array<string, mixed> $server $_SERVER
     * @return array{ok: true, nonce: string, timestamp: int}|array{ok: false, status: int, error: string, reason: string}
     */
    public static function check(array $env, array $server, string $body, int $now): array
    {
        $enabled = ($env['RADIANCE_SYNC_ENABLED'] ?? null) === 'true';
        $secret = (string) ($env['RADIANCE_SYNC_SECRET'] ?? '');
        if (!$enabled || strlen($secret) < self::SECRET_MIN) {
            return self::fail(404, 'not_found', 'disabled');
        }

        if (!self::is_https($server)) {
            return self::refuse(403, 'https_required');
        }

        $allow = trim((string) ($env['RADIANCE_SYNC_ALLOW_IPS'] ?? ''));
        if ($allow !== '' && !self::address_allowed(self::ip_address($server), $allow)) {
            return self::refuse(403, 'address_not_allowed');
        }

        $timestamp = self::header($server, 'X-Radiance-Timestamp');
        $nonce = self::header($server, 'X-Radiance-Nonce');
        $signature = self::header($server, 'X-Radiance-Signature');
        if (!ctype_digit($timestamp) || !preg_match('/^[0-9a-f]{16,64}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return self::refuse(401, 'unsigned');
        }
        if (abs($now - (int) $timestamp) > self::CLOCK_SKEW) {
            return self::refuse(401, 'stale');
        }

        $expected = hash_hmac('sha256', self::payload($server, $timestamp, $nonce, $body), $secret);
        if (!hash_equals($expected, $signature)) {
            return self::refuse(401, 'bad_signature');
        }

        return ['ok' => true, 'nonce' => $nonce, 'timestamp' => (int) $timestamp];
    }

    /** What is signed: METHOD "\n" REQUEST_URI "\n" timestamp "\n" nonce "\n" hex(SHA256(body)) */
    public static function payload(array $server, string $timestamp, string $nonce, string $body): string
    {
        return strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) . "\n" . (string) ($server['REQUEST_URI'] ?? '') . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    /** The signature a caller sends (Store's ospos.rs sign(); tests and tools) */
    public static function sign(string $secret, string $method, string $request_uri, string $timestamp, string $nonce, string $body = ''): string
    {
        return hash_hmac('sha256', self::payload(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $request_uri], $timestamp, $nonce, $body), $secret);
    }

    /**
     * Record a nonce; false when it was seen before (the primary key refuses it), as RadOSPOS remember_nonce: about one
     * request in 50 first forgets the nonces older than NONCE_TTL (by then their timestamp is stale anyway). The only
     * write the bridge makes. A shop still on MySQL gets the table on first use, as RadOSPOS creates it.
     */
    public static function remember_nonce(Db $db, string $nonce, int $now): bool
    {
        if ($db->driver() === 'mysql') {
            $db->exec('CREATE TABLE IF NOT EXISTS {radiance_nonces} (
                `nonce` VARCHAR(64) NOT NULL,
                `seen_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`nonce`),
                KEY `seen_at` (`seen_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8');
        }
        if (random_int(1, 50) === 1) {
            self::forget_old_nonces($db, $now);
        }
        try {
            $db->exec('INSERT INTO {radiance_nonces} (nonce, seen_at) VALUES (:n, :t)', ['n' => $nonce, 't' => $now]);
        } catch (PDOException) {
            return false; // RadOSPOS: any failed insert counts as a replay
        }

        return true;
    }

    /** Forget the nonces seen more than NONCE_TTL seconds ago; returns how many */
    public static function forget_old_nonces(Db $db, int $now): int
    {
        return $db->exec('DELETE FROM {radiance_nonces} WHERE seen_at < :t', ['t' => $now - self::NONCE_TTL]);
    }

    /**
     * Whether $address is one of the comma-separated $list, compared as packed addresses so an IPv6 address matches
     * however it is written, and an IPv4-mapped IPv6 address (::ffff:a.b.c.d) matches its IPv4 form
     */
    public static function address_allowed(string $address, string $list): bool
    {
        $packed = self::packed($address);
        if ($packed === false) {
            return false;
        }
        foreach (explode(',', $list) as $entry) {
            $allowed = self::packed(trim($entry));
            if ($allowed !== false && hash_equals($allowed, $packed)) {
                return true;
            }
        }

        return false;
    }

    /** CodeIgniter's is_https() */
    public static function is_https(array $server): bool
    {
        if (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($server['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $server['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }

        return !empty($server['HTTP_FRONT_END_HTTPS']) && strtolower((string) $server['HTTP_FRONT_END_HTTPS']) !== 'off';
    }

    /** CodeIgniter's ip_address() with no proxy_ips (RadOSPOS's setting): REMOTE_ADDR, 0.0.0.0 when it is not an address */
    public static function ip_address(array $server): string
    {
        $address = (string) ($server['REMOTE_ADDR'] ?? '');

        return filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : '0.0.0.0';
    }

    private static function header(array $server, string $name): string
    {
        $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '';

        return is_string($value) ? $value : '';
    }

    private static function packed(string $address): string|false
    {
        $packed = @inet_pton($address);
        if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }

        return $packed;
    }

    /** @return array{ok: false, status: int, error: string, reason: string} */
    private static function refuse(int $status, string $reason): array
    {
        return self::fail($status, $status === 401 ? 'unauthorized' : 'forbidden', $reason);
    }

    /** @return array{ok: false, status: int, error: string, reason: string} */
    private static function fail(int $status, string $error, string $reason): array
    {
        return ['ok' => false, 'status' => $status, 'error' => $error, 'reason' => $reason];
    }
}

<?php
namespace Radiance;

/**
 * The compare after a password sign-in, Radiance ID's Shadow (radiance-pos #321 step 6; migrations/0057; radianceph
 * docs/IAM.md §4.4, §4.5 and §API 6; owner, 2026-11-10: "same username and pass pa rin sila"). The shop has decided the
 * sign-in; Radiance ID is asked the same question behind the scenes, only to compare, and decides nothing.
 *
 * - What is sent, as §API 6 and the admin's ShadowCompare check it: {v: 1, shop, username (as typed, trimmed, at most
 *   160), result "ok" or "denied" (the shop's own answer), hash_version (1, 2 or 3 as the record had it BEFORE an md5
 *   upgrade; null when there is no such person), password_sealed (the password typed, sealed to the intake key), address
 *   (an IP or null), at (Unix seconds), method "password"}. An unknown username is sent too (denied, hash_version null:
 *   the contract wants it, Radiance ID records "no_account" and takes as long as for a wrong password).
 * - Only password sign-ins (core/Auth::attempt: the web's login/submit, the apps' sync/signin and sync/new_password).
 *   A passkey, a Google sign-in, a one-time pass and an access key are verified by the shop and never sent. Nothing for
 *   a reCAPTCHA, unpaid or stopped answer (they never reach record()), for Radiance support or an access key's own name
 *   (the same people the export leaves out), for the demo shop, or for a shop whose .env isn't RADIANCE_ID=shadow.
 * - NEVER delays or breaks a sign-in. record() only seals the password at once and writes one small row in the shop
 *   file (rpos_iam_compare); it never talks to Radiance ID, and it catches everything (an error is counted in the error
 *   log, class name only, never shown). The row is sent AFTER the answer has gone out: the request closes the
 *   connection (litespeed_finish_request on Hostinger, else fastcgi_finish_request) and only then asks Radiance ID
 *   (3 s at most, core/RadianceId TIMEOUTS), with the session already released so the person's next page never waits
 *   on it. A host with neither function sends nothing from the request: tools/iam-send.php sends the queue on its next
 *   run, after the shop's account changes (so Radiance ID's copy is current when the compare is judged).
 * - The password is plain only in memory inside Auth::attempt and record(), and is sealed (base64 of
 *   sodium_crypto_box_seal, at most 1024 characters, so a password up to about 700 bytes; a longer one is not compared)
 *   before anything is written. It is never written, logged or queued unsealed, and no sealed value is ever printed.
 * - The queue is small and bounded (migrations/0057): at most MAX_ROWS (the oldest dropped), none older than MAX_AGE
 *   seconds (dropped), each tried at most MAX_TRIES times. Dropped rows are counted in the error log, never shown. A row
 *   Radiance ID acknowledged is deleted. The request sends only when the account-change outbox is empty and stops at the
 *   first failure; a compare is never sent twice at the same time (claim()).
 * - What an answer does (core/RadianceId `next`): done, the row is deleted; later (unreachable, rate_limited, expired,
 *   replayed, not_imported, not_set_up, untrusted), it stays for the next try; fix (Radiance ID calls the request wrong),
 *   it is dropped. A compare Radiance ID recorded whose answer was lost can be recorded twice (the contract has no id):
 *   the sign-in log would show it twice, with the same outcome.
 * Tests: tests/RadianceIdCompareTest.php, tests/RadianceIdCompareHttpTest.php, tests/RadianceIdSendTest.php.
 */
final class RadianceIdCompare
{
    public const TABLE = 'rpos_iam_compare';
    /** The most compares waiting in a shop file; past it the oldest are dropped */
    public const MAX_ROWS = 500;
    /** The longest a compare waits (seconds): older is dropped, since Radiance ID's copy has moved on */
    public const MAX_AGE = 3600;
    /** The most times one compare is sent (the request's own is the first) */
    public const MAX_TRIES = 3;
    /** How long a taken compare is left alone before another sender may take it (seconds) */
    public const CLAIM_SECONDS = 60;
    /** The most a sign-in's own request sends after its answer */
    public const REQUEST_ROWS = 3;
    /** The most a sender run sends for one shop */
    public const SENDER_ROWS = 200;
    /** Radiance ID's longest username (§API 6) */
    public const TEXT_MAX = 160;

    /** @var (callable(): bool)|null the tests' stand-in for "the host can close the connection and keep working" */
    private static $finisher = null;
    /** @var string|null the tests' shop slug (null: the request's RPOS_TENANT) */
    private static ?string $shop = null;
    /** @var bool a shutdown function is waiting already */
    private static bool $waiting = false;
    /** @var \WeakMap<\PDO, bool>|null per connection: the shop file has the table */
    private static ?\WeakMap $has = null;

    /**
     * For the tests: what closes the connection (a callable returning whether it did), instead of litespeed_finish_request
     * or fastcgi_finish_request; null: the host's again
     */
    public static function use_finisher(?callable $finisher): void
    {
        self::$finisher = $finisher;
        self::$waiting = false;
    }

    /** For the tests: the shop's slug instead of the request's RPOS_TENANT (null: the request's again) */
    public static function use_shop(?string $slug): void
    {
        self::$shop = $slug;
    }

    /** This request's shop: its slug (RPOS_TENANT), or null when there is none or it is not a slug */
    public static function shop(): ?string
    {
        $slug = self::$shop ?? (defined('RPOS_TENANT') ? (string) RPOS_TENANT : '');

        return preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) === 1 ? $slug : null;
    }

    /** Whether this host can close the connection and keep working (so the compare leaves after the answer) */
    public static function can_finish(): bool
    {
        return self::$finisher !== null || function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
    }

    /**
     * After the shop decided a password sign-in: queue the compare, and send it after the answer. Never throws and never
     * waits for Radiance ID. Holds the plain password in memory only, sealed before it is written
     * @param string $result Auth's answer: 'ok' or 'denied'
     * @param int|null $hash_version the record's version before any upgrade, null when there is no such person
     */
    public static function record(object $db, string $username, string $password, string $result, ?int $hash_version): void
    {
        try {
            $slug = self::shop();
            if (!RadianceIdOutbox::on($db) || $slug === null || $slug === 'demo') {
                return;
            }
            $username = trim($username);
            if (!self::username_ok($username) || $password === '' || !in_array($result, ['ok', 'denied'], true)
                || Support::is_name($username) || AccessKey::is_name($username)) {
                return;
            }
            $pdo = $db->pdo();
            $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
            if (!self::table($pdo, $prefix)) {
                return;
            }
            try {
                $sealed = RadianceId::seal($password); // at once: the plain one is not kept past this line
            } catch (\LengthException) {
                return; // too long for Radiance ID: not compared
            }
            $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $now = time();
            $pdo->prepare('INSERT INTO "' . $prefix . self::TABLE . '" (at, username, result, hash_version, password_sealed, address) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$now, $username, $result, $hash_version, $sealed, filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null]);
            $sealed = '';
            self::trim($pdo, $prefix, $now);
            self::after_response($pdo, $prefix, $slug);
        } catch (\Throwable $e) {
            // never shown, never a message (it could carry a value): only that it failed
            error_log('radiance-pos: Radiance ID compare not queued (' . get_class($e) . ')');
        }
    }

    /**
     * Sends the queue once this request's answer is out: closes the connection first, then asks Radiance ID. A host that
     * can't close the connection sends nothing here (the sender does). Once a request
     */
    private static function after_response(\PDO $pdo, string $prefix, string $slug): void
    {
        if (self::$waiting || !self::can_finish()) {
            return;
        }
        self::$waiting = true;
        register_shutdown_function(static fn () => self::after_answer($pdo, $prefix, $slug));
    }

    /**
     * What the request does once its answer is built (a shutdown function): releases the session, closes the connection,
     * and only then asks Radiance ID, when the account-change outbox is empty. Nothing at all on a host that can't close
     * the connection. Never throws
     */
    public static function after_answer(\PDO $pdo, string $prefix, string $slug): void
    {
        try {
            // the person's next page must not wait on the session's lock, nor on us
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (!self::close_connection()) {
                return;
            }
            if (PHP_SAPI !== 'cli') {
                @set_time_limit(20); // a few sends of 3 s at most
            }
            ignore_user_abort(true);
            // changes first: Radiance ID's copy has to be current when the compare is judged
            if (self::outbox_waiting($pdo, $prefix) === 0) {
                self::send($pdo, $prefix, $slug, time(), self::REQUEST_ROWS);
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID compare not sent (' . get_class($e) . ')');
        }
    }

    /** The answer sent whole and the connection closed (LiteSpeed's, else FastCGI's); false when the host has neither */
    public static function close_connection(): bool
    {
        if (self::$finisher !== null) {
            return (self::$finisher)();
        }
        if (!function_exists('litespeed_finish_request') && !function_exists('fastcgi_finish_request')) {
            return false;
        }
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        flush();
        function_exists('litespeed_finish_request') ? litespeed_finish_request() : fastcgi_finish_request();

        return true;
    }

    /**
     * Sends waiting compares, oldest first, at most $limit: each one taken (claim()) so two senders never send the same,
     * deleted when Radiance ID acknowledges it, dropped when it can never be taken, left (counted) otherwise. Stops at
     * the first answer that says "later" (Radiance ID is down or slow: the next try is the next run). Expired and
     * over-tried rows are dropped first. Never a password, a sealed value or a body in what it returns
     * @return array{sent: int, left: int, dropped: int, stopped: ?string}
     */
    public static function send(\PDO $pdo, string $prefix, string $slug, int $now, int $limit): array
    {
        $out = ['sent' => 0, 'left' => 0, 'dropped' => self::trim($pdo, $prefix, $now), 'stopped' => null];
        $table = '"' . $prefix . self::TABLE . '"';
        if (!self::table($pdo, $prefix) || !RadianceId::ready()) {
            $out['left'] = self::waiting($pdo, $prefix);
            $out['stopped'] = RadianceId::ready() ? 'no_queue' : 'not_set_up';

            return $out;
        }
        $read = $pdo->prepare('SELECT id, at, username, result, hash_version, password_sealed, address FROM ' . $table
            . ' WHERE tries < :tries AND (claimed_at IS NULL OR claimed_at < :stale) ORDER BY id LIMIT :n');
        $read->bindValue('tries', self::MAX_TRIES, \PDO::PARAM_INT);
        $read->bindValue('stale', $now - self::CLAIM_SECONDS, \PDO::PARAM_INT);
        $read->bindValue('n', max(1, $limit), \PDO::PARAM_INT);
        $read->execute();
        foreach ($read->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!self::claim($pdo, $table, (int) $row['id'], $now)) {
                continue; // another sender has it
            }
            $body = json_encode([
                'v' => 1, 'shop' => $slug, 'username' => (string) $row['username'], 'result' => (string) $row['result'],
                'hash_version' => $row['hash_version'] === null ? null : (int) $row['hash_version'],
                'password_sealed' => (string) $row['password_sealed'], 'address' => $row['address'] === null ? null : (string) $row['address'],
                'at' => (int) $row['at'], 'method' => 'password', 'knows' => RadianceId::KNOWS,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $answer = RadianceId::post('compare', $body);
            $body = '';
            if ($answer['ok']) {
                self::forget($pdo, $table, (int) $row['id']);
                $out['sent']++;
                continue;
            }
            if ($answer['next'] === RadianceId::FIX || $answer['next'] === RadianceId::EXPORT_AGAIN || $answer['next'] === RadianceId::RECOPY) {
                // Radiance ID calls this one wrong: it can never be taken
                self::forget($pdo, $table, (int) $row['id']);
                $out['dropped']++;
                $out['stopped'] = (string) ($answer['error'] ?? 'unknown');
                break;
            }
            $out['stopped'] = (string) ($answer['error'] ?? 'unknown');
            break;
        }
        $out['left'] = self::waiting($pdo, $prefix);

        return $out;
    }

    /**
     * Drops what is too old or tried enough, and the oldest past MAX_ROWS (counted in the error log, never shown)
     * @return int the rows dropped
     */
    public static function trim(\PDO $pdo, string $prefix, int $now): int
    {
        $table = '"' . $prefix . self::TABLE . '"';
        $old = $pdo->prepare('DELETE FROM ' . $table . ' WHERE at < :oldest OR (tries >= :tries AND (claimed_at IS NULL OR claimed_at < :stale))');
        $old->execute(['oldest' => $now - self::MAX_AGE, 'tries' => self::MAX_TRIES, 'stale' => $now - self::CLAIM_SECONDS]);
        $dropped = $old->rowCount();
        $over = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() - self::MAX_ROWS;
        if ($over > 0) {
            $pdo->exec('DELETE FROM ' . $table . ' WHERE id IN (SELECT id FROM ' . $table . ' ORDER BY id LIMIT ' . $over . ')');
            $dropped += $over;
        }
        if ($dropped > 0) {
            error_log('radiance-pos: Radiance ID compare queue dropped ' . $dropped . ' (too old, tried enough, or over ' . self::MAX_ROWS . ')');
        }

        return $dropped;
    }

    /** Compares waiting (sealed values never read) */
    public static function waiting(\PDO $pdo, string $prefix): int
    {
        return self::table($pdo, $prefix) ? (int) $pdo->query('SELECT COUNT(*) FROM "' . $prefix . self::TABLE . '"')->fetchColumn() : 0;
    }

    /** Whether the shop file has the queue (migration 0057), read once per connection */
    public static function table(\PDO $pdo, string $prefix = ''): bool
    {
        self::$has ??= new \WeakMap();
        if (!isset(self::$has[$pdo])) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$prefix . self::TABLE]);
            self::$has[$pdo] = (int) $stmt->fetchColumn() === 1;
        }

        return self::$has[$pdo];
    }

    /** Account changes still waiting in the outbox (0 when the shop file has none) */
    private static function outbox_waiting(\PDO $pdo, string $prefix): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$prefix . RadianceIdOutbox::TABLE]);

        return (int) $stmt->fetchColumn() === 1 ? (int) $pdo->query('SELECT COUNT(*) FROM "' . $prefix . RadianceIdOutbox::TABLE . '"')->fetchColumn() : 0;
    }

    /** Takes a compare for this sender: one try counted; false when another sender took it first */
    private static function claim(\PDO $pdo, string $table, int $id, int $now): bool
    {
        $stmt = $pdo->prepare('UPDATE ' . $table . ' SET tries = tries + 1, claimed_at = :now WHERE id = :id AND tries < :max AND (claimed_at IS NULL OR claimed_at < :stale)');
        $stmt->execute(['now' => $now, 'id' => $id, 'max' => self::MAX_TRIES, 'stale' => $now - self::CLAIM_SECONDS]);

        return $stmt->rowCount() === 1;
    }

    private static function forget(\PDO $pdo, string $table, int $id): void
    {
        $pdo->prepare('DELETE FROM ' . $table . ' WHERE id = ?')->execute([$id]);
    }

    /** A username Radiance ID takes: 1 to 160 characters, valid UTF-8, no control characters */
    private static function username_ok(string $username): bool
    {
        return $username !== '' && mb_strlen($username) <= self::TEXT_MAX && mb_check_encoding($username, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $username) !== 1;
    }
}

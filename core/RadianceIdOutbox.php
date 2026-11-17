<?php
namespace Radiance;

/**
 * The shop's outbox of account changes for Radiance ID, phase 1, Shadow (radiance-pos #321; migrations/0050;
 * radianceph docs/IAM.md §4.5 and §API 5). Radiance ID keeps a copy of the shop's people and the shop still decides
 * every sign-in; the shop writes first and Radiance ID follows, through this outbox, in order, never lost.
 *
 * - Written only while the shop's switch is on: its .env RADIANCE_ID=shadow (read as PASSKEY_DEBUG_APPS is), never on
 *   the demo shop, only in a SQLite shop file with migration 0050, and only once Radiance ID's intake key is in the code
 *   (core/RadianceId), so a hash is never written unsealed. Off, nothing here reads or writes anything.
 * - Who is mirrored is who tools/iam-export.php copies (person()): every employee except Radiance support (core/Support),
 *   an access key's person (core/AccessKey) and anyone without a password of their own; deleted ones too (closed in
 *   Radiance ID, never erased).
 * - One call around each account change, inside the caller's own transaction, so the change and its outbox rows are
 *   saved together or not at all:
 *       $before = RadianceIdOutbox::snapshot($db, $person_id);   before the change
 *       ... the change ...
 *       RadianceIdOutbox::changed($db, $person_id, $before, $now);   after it
 *   changed() compares the two (diff()) and writes what Radiance ID needs, in this order: made (someone new, someone
 *   restored, or someone who now has a password of their own: the whole person), renamed, password_set (the hash sealed),
 *   updated (name, email, new_password_due with new_password "due" | "declined" | "none", #358), deleted (or no longer mirrored). Its callers: Employee_store (save, delete),
 *   Profile's password (modules/home), core/NewPassword (save, set), core/GoogleLinks::reset_password and the md5
 *   upgrade at sign-in (core/Auth::attempt).
 * - Each row: seq (never reused), at (Unix seconds), type, person_id and change_json, what the change carries beyond
 *   those (a hash only as hash_sealed). tools/iam-send.php sends them oldest first and deletes what Radiance ID acked.
 * Never a hash or a password in a log or an exception's message; the plain hash is only held in memory to compare and
 * seal it. Tests: tests/RadianceIdOutboxTest.php.
 */
final class RadianceIdOutbox
{
    public const TABLE = 'rpos_iam_outbox';
    /** The shop's switch: its .env key, and the value that turns Shadow on */
    public const ENV = 'RADIANCE_ID';
    public const SHADOW = 'shadow';
    /** P2 (#360): `decide` implies everything shadow does (core/RadianceIdDecide) */
    public const DECIDE = 'decide';
    /** P3a (#366): `retired` implies everything decide does until the retirement tool has run (core/RadianceIdDecide) */
    public const RETIRED = 'retired';
    /** @var list<string> the change types of §API 5 */
    public const TYPES = ['made', 'renamed', 'password_set', 'updated', 'deleted'];
    /** Radiance ID's longest username and name (§API 4) */
    public const TEXT_MAX = 160;

    /** @var bool|null the tests' switch (null: the shop's .env) */
    private static ?bool $switch = null;
    /** @var \WeakMap<\PDO, array{outbox: bool, password_at: bool, new_password_due: bool, new_password_declined: bool}>|null per connection: which tables and columns it has */
    private static ?\WeakMap $schema = null;

    /** Whether the shop's settings turn Radiance ID's Shadow on: RADIANCE_ID=shadow or decide (any case, trimmed; decide does all shadow does) */
    public static function switched_on(?array $env = null): bool
    {
        if ($env === null && self::$switch !== null) {
            return self::$switch;
        }
        $env ??= $GLOBALS['rpos_env'] ?? [];
        if (Staging::on($env)) {
            return false; // RPOS_STAGING=1: Radiance ID is off, whatever the copied .env says
        }

        return in_array(strtolower(trim((string) ($env[self::ENV] ?? ''))), [self::SHADOW, self::DECIDE, self::RETIRED], true);
    }

    /** For the tests: the switch on or off whatever the .env says (null: the .env again) */
    public static function use_switch(?bool $on): void
    {
        self::$switch = $on;
        self::$schema = null;
    }

    /** Whether this shop records its account changes now (the switch, not the demo, migration 0050, the intake key) */
    public static function on(object $db): bool
    {
        if (!self::switched_on() || Demo::on() || !method_exists($db, 'driver') || $db->driver() !== 'sqlite' || RadianceId::intake() === null) {
            return false;
        }
        // P3a (§API (P3) 1): a retired file writes nothing to the outbox, whatever the .env says; its changes go to Radiance ID first
        if (RadianceIdCache::is_retired($db)) {
            return false;
        }

        return self::schema($db)['outbox'];
    }

    /**
     * The person as Radiance ID keeps them, before (or after) a change; null when there is no such employee, they are
     * not mirrored, or the outbox is off. Holds the plain hash in memory only (to compare); never log it
     * @return array<string, mixed>|null
     */
    public static function snapshot(object $db, int $person_id, bool $retired = false): ?array
    {
        if ($person_id <= 0 || (!$retired && !self::on($db))) {
            return null;
        }
        $row = self::raw($db, $person_id);

        return $row === null ? null : self::person($row, null, $retired);
    }

    /**
     * The employees row with its people row's names and email and rpos_person_auth's columns, as person() takes it (no
     * switch asked: P3a's in-memory snapshot of a retired shop uses it too). Holds the plain hash: never log it
     * @return array<string, mixed>|null
     */
    public static function raw(object $db, int $person_id): ?array
    {
        $row = $db->row('SELECT e.person_id, e.username, e.password, e.hash_version, e.deleted, p.first_name, p.last_name, p.email
            FROM {employees} e LEFT JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :p', ['p' => $person_id]);
        if ($row === null) {
            return null;
        }
        $schema = self::schema($db);
        $columns = array_keys(array_filter(['password_at' => $schema['password_at'], 'new_password_due' => $schema['new_password_due'], 'new_password_declined' => $schema['new_password_declined']]));
        if ($columns !== []) {
            $row += (array) $db->row('SELECT ' . implode(', ', $columns) . ' FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person_id]);
        }

        return $row;
    }

    /**
     * What changed for the person since $before (snapshot()), written to the outbox in the caller's transaction
     * @return int the rows written
     */
    public static function changed(object $db, int $person_id, ?array $before, int $now): int
    {
        if ($person_id <= 0 || !self::on($db)) {
            return 0;
        }
        $changes = self::diff($before, self::snapshot($db, $person_id));
        foreach ($changes as [$type, $fields]) {
            $db->insert(self::TABLE, ['at' => $now, 'type' => $type, 'person_id' => $person_id,
                'change_json' => json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        }
        if ($changes !== []) {
            self::send_soon($db);
        }

        return count($changes);
    }

    /**
     * The person's CURRENT record queued again for Radiance ID (P2's self-repair, #360): a password_set with the hash
     * sealed (a deleted one: deleted), unless a change for them already waits (it carries the latest by the order of the
     * outbox). Returns whether a row was written. Never a hash in a log
     */
    public static function resend(object $db, int $person_id, int $now): bool
    {
        if ($person_id <= 0 || !self::on($db)) {
            return false;
        }
        $person = self::snapshot($db, $person_id);
        if ($person === null) {
            return false;
        }
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
        $pdo = $db->pdo();
        $waiting = $pdo->prepare('SELECT COUNT(*) FROM "' . $prefix . self::TABLE . '" WHERE person_id = ? AND type IN (\'password_set\', \'made\', \'deleted\')');
        $waiting->execute([$person_id]);
        if ((int) $waiting->fetchColumn() > 0) {
            return false;
        }
        [$type, $fields] = $person['deleted'] ? ['deleted', []]
            : ['password_set', ['hash_version' => $person['hash_version'], 'hash_sealed' => RadianceId::seal((string) $person['hash']),
                'password_at' => $person['password_at'], 'new_password_due' => $person['new_password_due']]];
        $db->insert(self::TABLE, ['at' => $now, 'type' => $type, 'person_id' => $person_id,
            'change_json' => json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        self::send_soon($db);

        return true;
    }

    /** @var bool a send is waiting already this request */
    private static bool $soon = false;

    /**
     * After the request's answer is out, the outbox sent right away (besides the cron; B1 of #360): best effort, in the
     * background, for a host that can close the connection (core/RadianceIdCompare::can_finish); the cron's tools/iam-send.php
     * does it for any other. Once a request. Never throws, never waits for Radiance ID before the answer
     */
    public static function send_soon(object $db): void
    {
        try {
            $slug = RadianceIdCompare::shop();
            $file = (string) $db->pdo()->query("SELECT file FROM pragma_database_list WHERE name = 'main'")->fetchColumn();
            if (self::$soon || $slug === null || $slug === 'demo' || $file === '' || !RadianceIdCompare::can_finish() || !RadianceId::ready()) {
                return;
            }
            $home = RadianceId::home();
            if ($home === null) {
                return;
            }
            self::$soon = true;
            register_shutdown_function(static function () use ($slug, $file, $home): void {
                try {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();
                    }
                    if (!RadianceIdCompare::close_connection()) {
                        return;
                    }
                    if (PHP_SAPI !== 'cli') {
                        @set_time_limit(40);
                    }
                    ignore_user_abort(true);
                    if (!defined('RPOS_IAM_SEND_FROM_APP')) {
                        define('RPOS_IAM_SEND_FROM_APP', true);
                    }
                    require_once dirname(__DIR__) . '/tools/iam-send.php';
                    rpos_iam_send_now($slug, $file, $home);
                } catch (\Throwable $e) {
                    error_log('radiance-pos: Radiance ID changes not sent (' . get_class($e) . ')');
                }
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID changes not queued to send (' . get_class($e) . ')');
        }
    }

    /** For the tests: no send waiting */
    public static function forget_soon(): void
    {
        self::$soon = false;
    }

    /**
     * The changes between two snapshots, as §API 5's types with what each carries (besides seq, at and person); a hash
     * only sealed
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public static function diff(?array $before, ?array $after): array
    {
        if ($after === null) {
            // gone from the mirror (or never in it): closed, once
            return $before === null || $before['deleted'] ? [] : [['deleted', []]];
        }
        if ($before === null || ($before['deleted'] && !$after['deleted'])) {
            // someone new, back, or with a password of their own now: the whole person ("made" also brings them back)
            return [['made', self::sealed($after)]];
        }
        $out = [];
        if ($after['username'] !== $before['username']) {
            $out[] = ['renamed', ['username' => $after['username']]];
        }
        $password = !hash_equals((string) $before['hash'], (string) $after['hash']) || $after['hash_version'] !== $before['hash_version'];
        if ($password) {
            $out[] = ['password_set', ['hash_version' => $after['hash_version'], 'hash_sealed' => RadianceId::seal((string) $after['hash']),
                'password_at' => $after['password_at'], 'new_password_due' => $after['new_password_due']]];
        }
        $updated = [];
        foreach (['name', 'email'] as $field) {
            if ($after[$field] !== $before[$field]) {
                $updated[$field] = $after[$field];
            }
        }
        if (!$password && ($after['new_password_due'] !== $before['new_password_due'] || $after['new_password_declined'] !== $before['new_password_declined'])) {
            // new_password: "due" | "declined" | "none" (#358, the fixed contract with Radiance ID); new_password_due stays beside it
            $updated['new_password_due'] = $after['new_password_due'];
            $updated['new_password'] = $after['new_password_declined'] ? 'declined' : ($after['new_password_due'] ? 'due' : 'none');
        }
        if ($updated !== []) {
            $out[] = ['updated', $updated];
        }
        if ($after['deleted'] && !$before['deleted']) {
            $out[] = ['deleted', []];
        }

        return $out;
    }

    /**
     * An employees row (with its people row's first_name, last_name, email and rpos_person_auth's password_at,
     * new_password_due when there) as Radiance ID's person, or null when it is not mirrored: Radiance support, an access
     * key's person, no password of their own (empty, a marker such as "!sso-only", or no known hash version), or a
     * username Radiance ID can't keep (empty, longer than 160, or with control characters). `hash` is the plain hash:
     * seal it (sealed()) before it goes anywhere. tools/iam-export.php reads its people with this too
     * @param array<string, mixed> $row
     * @param string|null $timezone the shop's (password_at is written in its local time); null: PHP's current one
     * @return array{person: int, username: string, name: ?string, email: ?string, hash_version: int, hash: string, password_at: ?int, new_password_due: bool, deleted: bool}|null
     */
    public static function person(array $row, ?string $timezone = null, bool $retired = false): ?array
    {
        // a retired shop keeps no hash: the marker stands for it, and hash_version 0 for "version 2" (P3a, §API (P3) 5 step 2)
        if ($retired && (string) ($row['password'] ?? '') === RadianceIdCache::MARKER) {
            $row['hash_version'] = 2;
        }
        $username = (string) ($row['username'] ?? '');
        $hash = (string) ($row['password'] ?? '');
        $version = (int) ($row['hash_version'] ?? 0);
        if ((int) ($row['person_id'] ?? 0) <= 0 || Support::is_name($username) || AccessKey::is_name($username)
            || $hash === '' || ($hash[0] === '!' && !($retired && $hash === RadianceIdCache::MARKER)) || !in_array($version, [1, 2, 3], true)
            || trim($username) === '' || trim($username) !== $username || mb_strlen($username) > self::TEXT_MAX
            || !mb_check_encoding($username, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
            return null;
        }
        $name = self::text(trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')));
        $email = trim((string) ($row['email'] ?? ''));

        return [
            'person' => (int) $row['person_id'],
            'username' => $username,
            'name' => $name !== '' ? $name : null,
            'email' => $email !== '' ? mb_substr(self::text($email), 0, 254) : null,
            'hash_version' => $version,
            'hash' => $hash,
            'password_at' => self::time($row['password_at'] ?? null, $timezone),
            'new_password_due' => ($row['new_password_due'] ?? null) !== null && (string) $row['new_password_due'] !== '',
            'new_password_declined' => ($row['new_password_declined'] ?? null) !== null && (string) $row['new_password_declined'] !== '',
            'deleted' => (int) ($row['deleted'] ?? 0) !== 0,
        ];
    }

    /**
     * A person (person()) as §API 4's import row and the "made" change carry it: the hash sealed, the plain one dropped
     * @param array<string, mixed> $person
     * @return array<string, mixed>
     */
    public static function sealed(array $person, bool $with_person = false): array
    {
        $out = $with_person ? ['person' => $person['person']] : [];

        return $out + ['username' => $person['username'], 'name' => $person['name'], 'email' => $person['email'], 'hash_version' => $person['hash_version'],
            'hash_sealed' => RadianceId::seal((string) $person['hash']), 'password_at' => $person['password_at'], 'new_password_due' => $person['new_password_due'],
            'deleted' => $person['deleted']];
    }

    /**
     * The outbox's last number ever given (0: none, or no outbox): what an export's outbox_seq says. AUTOINCREMENT's own
     * counter (sqlite_sequence), so it stays right once the sent rows are deleted
     */
    public static function last_seq(\PDO $pdo, string $prefix = ''): int
    {
        $table = $prefix . self::TABLE;
        try {
            $has = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('sqlite_sequence', " . $pdo->quote($table) . ')')->fetchColumn();
            if ($has < 2) {
                return 0;
            }
            $counter = $pdo->query('SELECT seq FROM sqlite_sequence WHERE name = ' . $pdo->quote($table))->fetchColumn();
            $max = $pdo->query('SELECT MAX(seq) FROM "' . $table . '"')->fetchColumn();

            return max((int) $counter, (int) $max);
        } catch (\PDOException) {
            return 0;
        }
    }

    /** A name or an email as Radiance ID takes it: valid UTF-8, no control characters, spaces as one, at most 160 */
    private static function text(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return mb_substr($text, 0, self::TEXT_MAX);
    }

    /** password_at (the shop's local "Y-m-d H:i:s") as Unix seconds, or null */
    private static function time(mixed $at, ?string $timezone): ?int
    {
        if (!is_string($at) || $at === '') {
            return null;
        }
        try {
            $zone = new \DateTimeZone($timezone ?? date_default_timezone_get());
        } catch (\Throwable) {
            $zone = new \DateTimeZone(date_default_timezone_get());
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, $zone);

        return $time !== false && $time->getTimestamp() > 0 ? $time->getTimestamp() : null;
    }

    /**
     * Which of the outbox and rpos_person_auth's two columns the shop file has (read once per connection)
     * @return array{outbox: bool, password_at: bool, new_password_due: bool, new_password_declined: bool}
     */
    private static function schema(object $db): array
    {
        self::$schema ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$schema[$pdo])) {
            $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
            $outbox = (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => $prefix . self::TABLE]) === 1;
            $auth = array_map('strval', array_column($db->select('SELECT name FROM pragma_table_info(:t)', ['t' => $prefix . 'rpos_person_auth']), 'name'));
            self::$schema[$pdo] = ['outbox' => $outbox, 'password_at' => in_array('password_at', $auth, true), 'new_password_due' => in_array('new_password_due', $auth, true),
                'new_password_declined' => in_array('new_password_declined', $auth, true)];
        }

        return self::$schema[$pdo];
    }
}

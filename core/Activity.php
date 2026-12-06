<?php
namespace Radiance;

/**
 * The activity log, the shop's audit trail (#97; owner, 2026-10-25: "every action logged"; migration 0014,
 * rpos_activity). BIR: RMO 24-2023 IV(5)(c) an activity log "of all actions done (such as extract, push or pull, edit,
 * delete ...)", RMC 5-2021 Annex B 8 (a printable audit trail of all transactions and activities), 11(i) (protected from
 * modification), 11(s) ("Database record modification is logged").
 *
 * - log() appends one row: when, who (the signed-in person unless given), the action ("sale.voided"), the record
 *   (table and id), a one-line summary in plain words and figures, the record before / after as JSON where it matters,
 *   the address, the browser and this device's BIR machine. Every place that does something calls it with one line,
 *   inside its own transaction where it has one, so the row exists exactly when the change does.
 * - settings() logs a save of the shop's settings: only the keys that changed, old -> new, and for a secret (a
 *   password, an API key) only that it changed, never its value.
 * - The table is append-only in the file itself (migration 0014's triggers refuse any UPDATE or DELETE) and nothing
 *   here or anywhere prunes it: it is kept for good (at least 10 years, RMO 9-2021 V.6).
 * - A shop file without the table (the minutes of a release before tools/migrate.php) writes nothing and says so in
 *   the error log; the money engine's MemoryStore (the golden master) writes nothing.
 * - In Radiance support's session (#124, core/Support) every row of its person ends its summary with
 *   " · Radiance support (email)", the admin account's email, so the log says who it was, not only "super".
 * - In an access key's session (#213, core/AccessKey) every row of its person ends " · Access key: <label>".
 * Unit-tested: tests/ActivityLogTest.php.
 */
final class Activity
{
    /** a setting whose value is never written, only that it changed (Settings > System's passwords and keys) */
    public const SECRET = '/(pass|pwd|secret|api_key|apikey|token|list_id|encryption)/i';
    /** the longest summary kept */
    public const SUMMARY_MAX = 1000;
    /** the longest value of one setting shown in a summary */
    private const VALUE_MAX = 80;
    /**
     * The moment a row is written at, when not now: only tools/seed-demo.php sets it, from the command line, while it
     * lives the demo shop's past days (#164); a request never does (null: the clock)
     */
    public static ?string $at = null;

    /**
     * This device's BIR machine id (#86), asked only when a row is written: modules/guard sets it (Bir_device). Null:
     * no machine is ever named (the tests, the tools).
     * @var (\Closure(object): ?int)|null
     */
    public static ?\Closure $machine = null;

    /** @var \WeakMap<object, bool>|null per connection (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $ready = null;
    /** a file without the log was said in the error log already */
    private static bool $said = false;

    /** Whether this shop file has the activity log (migration 0014) */
    public static function ready(object $db): bool
    {
        self::$ready ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$ready[$pdo])) {
            self::$ready[$pdo] = $db->driver() === 'sqlite'
                && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_activity'), '`')]) !== null;
        }

        return self::$ready[$pdo];
    }

    /**
     * Append one row; returns its id, or null when nothing was written (no table yet, the money engine's MemoryStore).
     * $db: modules/db Db, or a core/Pos Store (its SqliteStore's file).
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function log(object $db, string $action, string $table = '', int|string|null $id = '', string $summary = '', ?array $before = null, ?array $after = null, ?int $person_id = null): ?int
    {
        if ($db instanceof Pos\Store) {
            if (!$db instanceof Pos\SqliteStore) {
                return null;
            }
            $db = $db->db();
        }
        if (!self::ready($db)) {
            if (!self::$said) {
                self::$said = true; // once a request: the file needs tools/migrate.php
                error_log('radiance-pos: activity "' . $action . '" not logged: this shop file has no rpos_activity yet (tools/migrate.php)');
            }

            return null;
        }
        $json = static fn (?array $data): ?string => $data === null ? null
            : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        $person = $person_id ?? (int) ($_SESSION['rpos_person_id'] ?? 0);
        $summary = mb_substr(self::line($summary), 0, self::SUMMARY_MAX);
        // Radiance support's session: its rows say who it was (core/Support)
        $support = Support::email();
        // an access key's session (#213, core/AccessKey): its rows say whose key it was
        $key = AccessKey::label();
        if (($support !== null || $key !== null) && $person === (int) $_SESSION['rpos_person_id']) {
            $tag = $support !== null ? Support::label($support) : AccessKey::tag((string) $key);
            $summary = $summary === '' ? $tag : mb_substr($summary, 0, self::SUMMARY_MAX - mb_strlen($tag) - 3) . ' · ' . $tag;
        }

        return $db->insert('rpos_activity', [
            'at' => self::$at ?? date('Y-m-d H:i:s'),
            'person_id' => $person,
            'action' => mb_substr($action, 0, 64),
            'what_table' => mb_substr($table, 0, 64),
            'what_id' => mb_substr((string) $id, 0, 255),
            'summary' => $summary,
            'before_json' => $json($before),
            'after_json' => $json($after),
            'ip' => PHP_SAPI === 'cli' ? '' : mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            'device' => PHP_SAPI === 'cli' ? 'cli' : mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'machine_id' => self::machine($db),
        ]);
    }

    /**
     * A save of the shop's settings (app_config): the keys whose value changed, "key: old → new", in one row; a secret
     * only as "(changed)". Nothing changed: no row.
     * @param array<string, string> $old the stored values of the keys being saved (a key not stored yet: absent)
     * @param array<string, mixed> $new the values saved
     * @param int|null $person_id who saved them, when not the signed-in person (a paired device's, #320)
     */
    public static function settings(object $db, array $old, array $new, ?int $person_id = null): ?int
    {
        $before = [];
        $after = [];
        $parts = [];
        foreach ($new as $key => $value) {
            $key = (string) $key;
            $value = $value === null ? '' : (string) $value;
            $was = array_key_exists($key, $old) ? (string) $old[$key] : null;
            if ($was === $value) {
                continue;
            }
            if (preg_match(self::SECRET, $key) === 1) {
                $before[$key] = '(secret)';
                $after[$key] = '(changed)';
                $parts[] = $key . ': (changed)';
                continue;
            }
            $before[$key] = $was;
            $after[$key] = $value;
            $parts[] = $key . ': ' . self::short($was ?? '') . ' → ' . self::short($value);
        }
        if ($parts === []) {
            return null;
        }

        return self::log($db, 'settings.saved', 'app_config', count($parts) === 1 ? (string) array_key_first($after) : '', implode('; ', $parts), $before, $after, $person_id);
    }

    /**
     * The keys of $keys whose value differs between $before and $after: [before, after] with only those keys (both []
     * when nothing changed); values compared as text
     * @param list<string> $keys
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function changed(?array $before, array $after, array $keys): array
    {
        $b = [];
        $a = [];
        foreach ($keys as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($before !== null && !array_key_exists($key, $after)) {
                continue;
            }
            if ($before === null || (string) $old !== (string) $new) {
                $b[$key] = $old;
                $a[$key] = $new;
            }
        }

        return [$b, $a];
    }

    /**
     * The shop's mode from the admin (core/ShopMode) as this request sees it: a mode different from the last one logged
     * is logged once ("seen"), so the log shows when maintenance, a ban or a balance started and ended. The session
     * remembers what it saw, so most requests ask nothing.
     * @param array{mode: string, at: ?string} $mode
     */
    public static function mode_seen(object $db, array $mode): void
    {
        $seen = $mode['mode'] . '|' . ($mode['at'] ?? '');
        if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['rpos_mode_seen'] ?? null) === $seen) {
            return;
        }
        if (!self::ready($db)) {
            return;
        }
        $last = $db->value("SELECT what_id FROM {rpos_activity} WHERE action = 'shop.mode' ORDER BY activity_id DESC LIMIT 1");
        if ($last !== null ? (string) $last !== $seen : $mode['mode'] !== 'normal') {
            self::log($db, 'shop.mode', 'shop_mode', $seen, $mode['mode'] . ($mode['at'] !== null ? ' (set ' . $mode['at'] . ')' : ''),
                $last !== null ? ['mode' => explode('|', (string) $last)[0]] : null, ['mode' => $mode['mode'], 'set_at' => $mode['at']]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['rpos_mode_seen'] = $seen;
        }
    }

    /**
     * The notes added to a sale (sale.note), oldest first: at, person_id, summary (the note), with the name
     * @return list<array<string, mixed>>
     */
    public static function notes(object $db, int $sale_id): array
    {
        if (!self::ready($db)) {
            return [];
        }

        return $db->select(
            "SELECT a.activity_id, a.at, a.person_id, a.summary, p.first_name, p.last_name FROM {rpos_activity} a LEFT JOIN {people} p ON p.person_id = a.person_id
             WHERE a.action = 'sale.note' AND a.what_table = 'sales' AND a.what_id = :id ORDER BY a.activity_id",
            ['id' => (string) $sale_id]
        );
    }

    /** How many rows of $action the record has (e.g. a void slip printed before: the next print is a REPRINT) */
    public static function count(object $db, string $action, string $table, int|string $id): int
    {
        return self::ready($db) ? (int) $db->value('SELECT COUNT(*) FROM {rpos_activity} WHERE action = :a AND what_table = :t AND what_id = :id',
            ['a' => $action, 't' => $table, 'id' => (string) $id]) : 0;
    }

    /** One line: no line breaks or control characters */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
    }

    private static function short(string $value): string
    {
        $value = self::line($value);

        return $value === '' ? '""' : (mb_strlen($value) > self::VALUE_MAX ? mb_substr($value, 0, self::VALUE_MAX) . '…' : $value);
    }

    /** This device's machine id (Guard's resolver), null when there is none or it cannot be read */
    private static function machine(object $db): ?int
    {
        if (self::$machine === null) {
            return null;
        }
        try {
            $id = (self::$machine)($db);

            return $id !== null && $id > 0 ? (int) $id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

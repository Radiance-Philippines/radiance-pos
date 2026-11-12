<?php
namespace Radiance\Sync;

/**
 * The triggers that put every change of a synced table into rpos_sync_log (radiance-pos-apps docs/SYNC.md section 6),
 * written out of the shop file's own schema: for each synced table (Tables::synced) an AFTER INSERT, AFTER UPDATE and
 * AFTER DELETE trigger, rpos_sync__<table>__i / __u / __d. Generated once into migrations/0041_device_sync.sql by
 * tools/sync-triggers.php; tests/SyncTriggersTest makes them again from the migrated schema and fails when the
 * migration's text differs, so a migration that adds a column or a table writes them again (a later migration drops and
 * re-creates the ones that change). The device's file has the same triggers (its copy carries them, core/Sync/Copy), so
 * both sides log the same way.
 *
 * Only while the shop has a paired device (#330, batch 2; migrations/0052): the triggers are most of a shop file's
 * schema (222 of them, about 300 KB on the canary shops), which SQLite parses again on every request, so a shop without
 * a device keeps none. One place makes them and one takes them out, both from the file's own schema, both in the
 * caller's transaction, and neither touches rpos_sync_log or its sqlite_sequence (the log's seq never goes back: the
 * devices' cursors, the pushes' seq checks and the pruning's floor count on it):
 *   create()  every synced table's missing triggers, written from the file's schema by table() (what the migrations
 *             wrote, byte for byte: tests/SyncTriggersTest): before a pairing's copy is made (core/Sync/Devices::pair,
 *             and Copy::make again before its snapshot)
 *   drop()    every rpos_sync__* trigger, when no paired device remains (Devices::revoke); never on the log being off
 *             alone while a device is still paired
 *   settle()  the one or the other by the paired devices (Devices::paired: rpos_devices without revoked_at):
 *             tools/migrate.php after each migration from 0052 on, so a later migration's own CREATE TRIGGER on a shop
 *             without a device is taken out again, and a shop with one has every trigger
 * Each change of the set (a trigger made or taken out) moves the trigger epoch on (rpos_sync_triggers, 0052). A device's
 * copy keeps the epoch of its snapshot (rpos_device_copies.epoch) and is never served once the shop's is past it
 * (Copy::still_whole, Copy::file; the PM's rule: a drop and a create in between leave a gap in the copy's log).
 *
 * Each entry: who and when from the view rpos_sync_stamp (rpos_sync_ctx while a batch from elsewhere is applied, else
 * this file's own node and its hybrid clock), the table, I / U / D, the key as a JSON array (the primary key's columns
 * in its order; a table without one: every column), the whole new row as a JSON object (I, U), the columns that
 * changed (U), the balance's change (Tables::DELTA). Only while rpos_sync_self.enabled = 1; an update that changes no
 * synced column writes nothing; app_config's credential rows never.
 *
 * A later migration that DROPs or RENAMEs a column of a synced table: its three triggers name every column, so SQLite
 * refuses the ALTER until they are gone. The migration first DROPs them, then ALTERs, then CREATEs them again:
 * `php tools/sync-triggers.php --tables=<table>[,<table>]` prints that DROP and CREATE (replace()) from the schema every
 * migration leaves (schema_all()); paste it around the ALTER. A table a later migration CREATEs gets its three triggers
 * in that migration (or one after it): `php tools/sync-triggers.php --tables=<table> --create` prints them. A table the
 * sync's lists name before its migration exists (Tables::LATER) gets none and is skipped cleanly. tests/SyncTriggersTest
 * checks the triggers of every synced table of the migrated schema name exactly its columns. On a shop without a device
 * such a migration's DROP finds nothing (IF EXISTS) and settle() takes its CREATE out again.
 *
 * $prefix: the prefix of the file's table names: '' on every shop file (DECISIONS.md: no prefix); the unit tests' shop
 * files carry DB_PREFIX's "shop_" (db_prefix()) on their tables, the sync's own tables and the triggers' names alike.
 */
final class Triggers
{
    /** The text that starts the generated part of the migration */
    public const MARK = "-- ---- the triggers, written by tools/sync-triggers.php from the schema (do not edit by hand) ----\n";

    /** The start of every sync trigger's name: rpos_sync__<table>__i / __u / __d */
    public const NAME = 'rpos_sync__';

    /** The triggers' own state (migrations/0052): whether the file has them, and the epoch */
    public const STATE = 'rpos_sync_triggers';

    /**
     * Every synced table's three triggers, in table name order
     * @param \PDO $pdo a file migrated through this migration's tables
     */
    public static function sql(\PDO $pdo, string $prefix = ''): string
    {
        $out = '';
        foreach (self::tables($pdo, $prefix) as $table) {
            $out .= self::table($pdo, $table, $prefix);
        }

        return $out;
    }

    /**
     * The file's synced tables, their plain names (without $prefix), in name order
     * @return list<string>
     */
    public static function tables(\PDO $pdo, string $prefix = ''): array
    {
        $names = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        $out = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if ($prefix !== '') {
                if (!str_starts_with($name, $prefix)) {
                    continue;
                }
                $name = substr($name, strlen($prefix));
            }
            if (Tables::synced($name)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** One table's three triggers */
    public static function table(\PDO $pdo, string $table, string $prefix = ''): string
    {
        $info = $pdo->query('PRAGMA table_info(' . self::q($prefix . $table) . ')')->fetchAll(\PDO::FETCH_ASSOC);
        $columns = [];
        $pk = [];
        foreach ($info as $c) {
            $name = (string) $c['name'];
            if (!Tables::column_synced($table, $name)) {
                continue;
            }
            $columns[] = $name;
            if ((int) $c['pk'] > 0) {
                $pk[(int) $c['pk']] = $name;
            }
        }
        ksort($pk);
        $pk = $pk === [] ? $columns : array_values($pk);
        $delta = Tables::DELTA[$table] ?? null;
        if ($delta !== null && !in_array($delta, $columns, true)) {
            $delta = null;
        }

        $enabled = '(SELECT "enabled" FROM ' . self::q($prefix . 'rpos_sync_self') . ' WHERE "id" = 1) = 1';
        $secret = $table === 'app_config' ? self::secret_keys() : null;
        $key = static fn (string $row): string => 'json_array(' . implode(', ', array_map(static fn (string $c): string => $row . '.' . self::q($c), $pk)) . ')';
        $data = 'json_object(' . implode(', ', array_map(static fn (string $c): string => "'" . $c . "', NEW." . self::q($c), $columns)) . ')';
        $changed = implode(' OR ', array_map(static fn (string $c): string => 'OLD.' . self::q($c) . ' IS NOT NEW.' . self::q($c), $columns));
        $cols = "rtrim(" . implode(' || ', array_map(static fn (string $c): string => 'CASE WHEN OLD.' . self::q($c) . ' IS NOT NEW.' . self::q($c) . " THEN '" . $c . ",' ELSE '' END", $columns)) . ", ',')";
        $insert = 'INSERT INTO ' . self::q($prefix . 'rpos_sync_log') . ' ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")';
        $from = ", strftime('%Y-%m-%d %H:%M:%S', 'now') FROM " . self::q($prefix . 'rpos_sync_stamp') . ";\nEND;\n";
        $stamp = 'SELECT "origin", "origin_seq", "hlc", ' . "'" . $table . "', ";

        $when_i = $enabled . ($secret !== null ? ' AND NEW."key" NOT IN (' . $secret . ')' : '');
        $when_u = $enabled . ($secret !== null ? ' AND OLD."key" NOT IN (' . $secret . ') AND NEW."key" NOT IN (' . $secret . ')' : '') . ' AND (' . $changed . ')';
        $when_d = $enabled . ($secret !== null ? ' AND OLD."key" NOT IN (' . $secret . ')' : '');
        $delta_i = $delta === null ? 'NULL' : "json_object('" . $delta . "', NEW." . self::q($delta) . ')';
        $delta_u = $delta === null ? 'NULL'
            : 'CASE WHEN OLD.' . self::q($delta) . ' IS NOT NEW.' . self::q($delta) . " THEN json_object('" . $delta . "', NEW." . self::q($delta) . ' - OLD.' . self::q($delta) . ') END';

        $name = static fn (string $op): string => self::q($prefix . self::NAME . $table . '__' . $op);
        $on = self::q($prefix . $table);

        return 'CREATE TRIGGER IF NOT EXISTS ' . $name('i') . ' AFTER INSERT ON ' . $on . "\nWHEN " . $when_i . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'I', " . $key('NEW') . ",\n" . $data . ",\nNULL, " . $delta_i . $from
            . 'CREATE TRIGGER IF NOT EXISTS ' . $name('u') . ' AFTER UPDATE ON ' . $on . "\nWHEN " . $when_u . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'U', " . $key('OLD') . ",\n" . $data . ",\n" . $cols . ",\n" . $delta_u . $from
            . 'CREATE TRIGGER IF NOT EXISTS ' . $name('d') . ' AFTER DELETE ON ' . $on . "\nWHEN " . $when_d . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'D', " . $key('OLD') . ', NULL, NULL, NULL' . $from;
    }

    // ---- only while a device is paired (#330, batch 2) ----

    /** The prefix of this request's shop tables (Db::table's DB_PREFIX): '' on every shop file, the unit tests' "shop_" */
    public static function db_prefix(): string
    {
        return defined('DB_PREFIX') ? (string) DB_PREFIX : '';
    }

    /**
     * The sync triggers the file has (their full names), in name order
     * @return list<string>
     */
    public static function present(\PDO $pdo, string $prefix = ''): array
    {
        $statement = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'trigger' AND substr(name, 1, :n) = :start ORDER BY name");
        $statement->execute(['n' => strlen($prefix . self::NAME), 'start' => $prefix . self::NAME]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The synced tables of the file's schema that lack one of their three triggers (plain names), in name order
     * @return list<string>
     */
    public static function missing(\PDO $pdo, string $prefix = ''): array
    {
        $have = array_flip(self::present($pdo, $prefix));
        $out = [];
        foreach (self::tables($pdo, $prefix) as $table) {
            foreach (['i', 'u', 'd'] as $op) {
                if (!isset($have[$prefix . self::NAME . $table . '__' . $op])) {
                    $out[] = $table;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Every synced table's missing triggers made, from the file's schema (table()); the state marked "present" and the
     * epoch moved on when anything changed. In the caller's transaction (BEGIN IMMEDIATE: Db::transaction, or the
     * migration's own); rpos_sync_log and sqlite_sequence are not touched. Whether anything changed
     */
    public static function create(\PDO $pdo, string $prefix = '', ?int $now = null): bool
    {
        $missing = self::missing($pdo, $prefix);
        foreach ($missing as $table) {
            $pdo->exec(self::table($pdo, $table, $prefix));
        }
        $state = self::state($pdo, $prefix);
        if ($missing === [] && ($state === null || $state['present'])) {
            return false;
        }
        self::mark($pdo, $prefix, true, $now);

        return true;
    }

    /**
     * Every rpos_sync__* trigger taken out; the state marked "absent" and the epoch moved on when anything changed. In the
     * caller's transaction; rpos_sync_log and sqlite_sequence are not touched (the log's entries stay, its seq goes on
     * from where it was at the next pairing). Whether anything changed
     */
    public static function drop(\PDO $pdo, string $prefix = '', ?int $now = null): bool
    {
        $present = self::present($pdo, $prefix);
        foreach ($present as $name) {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . self::q($name));
        }
        $state = self::state($pdo, $prefix);
        if ($present === [] && ($state === null || !$state['present'])) {
            return false;
        }
        self::mark($pdo, $prefix, false, $now);

        return true;
    }

    /**
     * The triggers as the paired devices want them (Devices::paired): every one while one is paired, none when none is.
     * In the caller's transaction. 'made', 'dropped', or null when nothing changed
     */
    public static function settle(\PDO $pdo, string $prefix = '', ?int $now = null): ?string
    {
        if (Devices::paired($pdo, $prefix) > 0) {
            return self::create($pdo, $prefix, $now) ? 'made' : null;
        }

        return self::drop($pdo, $prefix, $now) ? 'dropped' : null;
    }

    /** The shop's trigger epoch: 0 on a file before migrations/0052 */
    public static function epoch(\PDO $pdo, string $prefix = ''): int
    {
        return self::state($pdo, $prefix)['epoch'] ?? 0;
    }

    /** Whether the state says the file has its triggers (a file before migrations/0052: it always had them) */
    public static function marked_present(\PDO $pdo, string $prefix = ''): bool
    {
        return self::state($pdo, $prefix)['present'] ?? true;
    }

    /**
     * The state row (migrations/0052), or null on a file before it
     * @return array{epoch: int, present: bool, changed_at: int}|null
     */
    public static function state(\PDO $pdo, string $prefix = ''): ?array
    {
        try {
            $row = $pdo->query('SELECT epoch, present, changed_at FROM ' . self::q($prefix . self::STATE) . ' WHERE id = 1')->fetch(\PDO::FETCH_NUM);
        } catch (\PDOException) {
            return null;
        }

        return $row === false ? ['epoch' => 0, 'present' => true, 'changed_at' => 0] : ['epoch' => (int) $row[0], 'present' => (int) $row[1] === 1, 'changed_at' => (int) $row[2]];
    }

    /** The state after a change: present or not, the epoch one on (nothing on a file before migrations/0052) */
    private static function mark(\PDO $pdo, string $prefix, bool $present, ?int $now): void
    {
        if (self::state($pdo, $prefix) === null) {
            return;
        }
        $table = self::q($prefix . self::STATE);
        $statement = $pdo->prepare('INSERT INTO ' . $table . ' (id, epoch, present, changed_at) VALUES (1, 1, :p, :at)'
            . ' ON CONFLICT (id) DO UPDATE SET epoch = epoch + 1, present = excluded.present, changed_at = excluded.changed_at');
        $statement->execute(['p' => $present ? 1 : 0, 'at' => $now ?? time()]);
    }

    /** The migration's text with its generated part written again from $pdo's schema */
    public static function migration(string $text, \PDO $pdo): string
    {
        $at = strpos($text, self::MARK);
        $head = $at === false ? rtrim($text, "\n") . "\n\n" : substr($text, 0, $at);

        return $head . self::MARK . self::sql($pdo);
    }

    /**
     * A file (in memory) with every migration before this one and this one's head (its tables and view): the schema the
     * triggers are written from
     */
    public static function schema(string $migrations): \PDO
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (glob($migrations . '/[0-9][0-9][0-9][0-9]_*.sql') ?: [] as $file) {
            $version = (int) substr(basename($file), 0, 4);
            if ($version < Tables::TRIGGERS_MIGRATION) {
                $pdo->exec((string) file_get_contents($file));
            } elseif ($version === Tables::TRIGGERS_MIGRATION) {
                $pdo->exec(self::head((string) file_get_contents($file)));
            }
        }

        return $pdo;
    }

    /**
     * What a later migration that DROPs or RENAMEs a column of a synced table must hold around its ALTER: the table's
     * three triggers dropped (SQLite refuses to drop a column a trigger names), then made again from the schema as the
     * migrations leave it (tools/sync-triggers.php --tables=<table>,...). $drop false: only the CREATE, for a table a
     * later migration makes (tools/sync-triggers.php --tables=<table> --create)
     * @param list<string> $tables
     */
    public static function replace(\PDO $pdo, array $tables, bool $drop = true): string
    {
        $out = '';
        foreach ($tables as $table) {
            if (!Tables::synced($table)) {
                throw new \InvalidArgumentException($table . ' is not a synced table');
            }
            $statement = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $statement->execute([$table]);
            if ($statement->fetchColumn() === false) {
                throw new \InvalidArgumentException($table . ' is not a table of the schema yet: write its CREATE TABLE in the migration first');
            }
            if ($drop) {
                foreach (['i', 'u', 'd'] as $op) {
                    $out .= 'DROP TRIGGER IF EXISTS ' . self::q('rpos_sync__' . $table . '__' . $op) . ";\n";
                }
            }
            $out .= self::table($pdo, $table);
        }

        return $out;
    }

    /**
     * A file (in memory) with every migration: the ones before this one, this one's head, and every later one as it is
     * (the schema a later migration's triggers are written from: replace())
     */
    public static function schema_all(string $migrations): \PDO
    {
        $pdo = self::schema($migrations);
        foreach (glob($migrations . '/[0-9][0-9][0-9][0-9]_*.sql') ?: [] as $file) {
            if ((int) substr(basename($file), 0, 4) > Tables::TRIGGERS_MIGRATION) {
                $pdo->exec((string) file_get_contents($file));
            }
        }

        return $pdo;
    }

    /** The head of the migration: everything before the generated triggers */
    public static function head(string $text): string
    {
        $at = strpos($text, self::MARK);

        return $at === false ? $text : substr($text, 0, $at);
    }

    private static function secret_keys(): string
    {
        return implode(', ', array_map(static fn (string $k): string => "'" . $k . "'", Tables::SECRET_CONFIG_KEYS));
    }

    private static function q(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}

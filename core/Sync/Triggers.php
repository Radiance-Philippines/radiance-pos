<?php
namespace Radiance\Sync;

/**
 * The triggers that put every change of a synced table into rpos_sync_log (radiance-pos-apps docs/SYNC.md section 6),
 * written out of the shop file's own schema: for each synced table (Tables::synced) an AFTER INSERT, AFTER UPDATE and
 * AFTER DELETE trigger, rpos_sync__<table>__i / __u / __d. Generated once into migrations/0041_device_sync.sql by
 * tools/sync-triggers.php; tests/SyncTriggersTest makes them again from the migrated schema and fails when the
 * migration's text differs, so a migration that adds a column or a table writes them again (a later migration drops and
 * re-creates the ones that change). The device's file has the same triggers (the core pins the migration), so both sides
 * log the same way.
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
 * checks the triggers of every synced table of the migrated schema name exactly its columns.
 */
final class Triggers
{
    /** The text that starts the generated part of the migration */
    public const MARK = "-- ---- the triggers, written by tools/sync-triggers.php from the schema (do not edit by hand) ----\n";

    /**
     * Every synced table's three triggers, in table name order
     * @param \PDO $pdo a file migrated through this migration's tables (no prefix)
     */
    public static function sql(\PDO $pdo): string
    {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        $out = '';
        foreach ($tables as $table) {
            if (!Tables::synced((string) $table)) {
                continue;
            }
            $out .= self::table($pdo, (string) $table);
        }

        return $out;
    }

    /** One table's three triggers */
    public static function table(\PDO $pdo, string $table): string
    {
        $info = $pdo->query('PRAGMA table_info(' . self::q($table) . ')')->fetchAll(\PDO::FETCH_ASSOC);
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

        $enabled = '(SELECT "enabled" FROM "rpos_sync_self" WHERE "id" = 1) = 1';
        $secret = $table === 'app_config' ? self::secret_keys() : null;
        $key = static fn (string $row): string => 'json_array(' . implode(', ', array_map(static fn (string $c): string => $row . '.' . self::q($c), $pk)) . ')';
        $data = 'json_object(' . implode(', ', array_map(static fn (string $c): string => "'" . $c . "', NEW." . self::q($c), $columns)) . ')';
        $changed = implode(' OR ', array_map(static fn (string $c): string => 'OLD.' . self::q($c) . ' IS NOT NEW.' . self::q($c), $columns));
        $cols = "rtrim(" . implode(' || ', array_map(static fn (string $c): string => 'CASE WHEN OLD.' . self::q($c) . ' IS NOT NEW.' . self::q($c) . " THEN '" . $c . ",' ELSE '' END", $columns)) . ", ',')";
        $insert = 'INSERT INTO "rpos_sync_log" ("origin", "origin_seq", "hlc", "tbl", "op", "pk", "data", "cols", "delta", "at")';
        $from = ", strftime('%Y-%m-%d %H:%M:%S', 'now') FROM \"rpos_sync_stamp\";\nEND;\n";
        $stamp = 'SELECT "origin", "origin_seq", "hlc", ' . "'" . $table . "', ";

        $when_i = $enabled . ($secret !== null ? ' AND NEW."key" NOT IN (' . $secret . ')' : '');
        $when_u = $enabled . ($secret !== null ? ' AND OLD."key" NOT IN (' . $secret . ') AND NEW."key" NOT IN (' . $secret . ')' : '') . ' AND (' . $changed . ')';
        $when_d = $enabled . ($secret !== null ? ' AND OLD."key" NOT IN (' . $secret . ')' : '');
        $delta_i = $delta === null ? 'NULL' : "json_object('" . $delta . "', NEW." . self::q($delta) . ')';
        $delta_u = $delta === null ? 'NULL'
            : 'CASE WHEN OLD.' . self::q($delta) . ' IS NOT NEW.' . self::q($delta) . " THEN json_object('" . $delta . "', NEW." . self::q($delta) . ' - OLD.' . self::q($delta) . ') END';

        $name = static fn (string $op): string => self::q('rpos_sync__' . $table . '__' . $op);

        return 'CREATE TRIGGER IF NOT EXISTS ' . $name('i') . ' AFTER INSERT ON ' . self::q($table) . "\nWHEN " . $when_i . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'I', " . $key('NEW') . ",\n" . $data . ",\nNULL, " . $delta_i . $from
            . 'CREATE TRIGGER IF NOT EXISTS ' . $name('u') . ' AFTER UPDATE ON ' . self::q($table) . "\nWHEN " . $when_u . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'U', " . $key('OLD') . ",\n" . $data . ",\n" . $cols . ",\n" . $delta_u . $from
            . 'CREATE TRIGGER IF NOT EXISTS ' . $name('d') . ' AFTER DELETE ON ' . self::q($table) . "\nWHEN " . $when_d . "\nBEGIN\n"
            . $insert . "\n" . $stamp . "'D', " . $key('OLD') . ', NULL, NULL, NULL' . $from;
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

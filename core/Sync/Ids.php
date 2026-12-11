<?php
namespace Radiance\Sync;

/**
 * The server's own new ids while the shop's sync is on (radiance-pos-apps docs/SYNC.md section 7). Device d makes its
 * rows with ids d * 10,000,000,000 + its own count; SQLite gives a new row max(id) + 1, so once a device's row is in a
 * table SQLite would hand the browser's next sale an id inside that device's block. So while rpos_sync_self.enabled = 1
 * a new row of a synced table keyed by one AUTOINCREMENT integer gets its id in the same INSERT: one more than the
 * highest below the first block (and than the table's sqlite_sequence below it, so an id that was used is never given
 * again, as AUTOINCREMENT promises). One statement, one writer at a time: no two requests can take the same id. Sync
 * off (every shop without a paired device): the INSERT is exactly as before.
 *
 * Only AUTOINCREMENT keys: a table keyed by one integer that is another row's id (customers.person_id, which follows
 * people's; rpos_cash_shifts.cashup_id; rpos_vat_exempt_items.item_id) always gets that id from the caller.
 *
 * The last id the server gave each table is kept (rpos_sync_ids): once a device's row has pushed a table's
 * sqlite_sequence into the blocks, that is what keeps an id from being given twice. On a device's copy opened here (its
 * rpos_sync_self.node = d: the PHP tests' stand-in for a device, dev/sync-e2e.php device-sell) new ids go in d's block,
 * as the core gives them on a device.
 */
final class Ids
{
    /** @var \WeakMap<\PDO, array{0: bool, 1: int}>|null per connection: the sync is on, and this file's node (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $enabled = null;
    /** @var \WeakMap<\PDO, array<string, string|null>>|null per connection, table => its AUTOINCREMENT key column, null none */
    private static ?\WeakMap $keys = null;

    /**
     * The column the server gives an id to in this INSERT, or null (sync off, not a synced AUTOINCREMENT table, or the
     * caller gives the id)
     * @param object $db modules/db Db (SQLite)
     * @param array<string, mixed> $row
     */
    public static function column(object $db, string $table, array $row): ?string
    {
        if (!Tables::synced($table) || !self::enabled($db)) {
            return null;
        }
        $pdo = $db->pdo();
        self::$keys ??= new \WeakMap();
        $known = self::$keys[$pdo] ?? [];
        if (!array_key_exists($table, $known)) {
            $known[$table] = self::autoincrement_key($pdo, trim(\Db::table($table), '`'));
            self::$keys[$pdo] = $known;
        }
        $column = $known[$table];
        if ($column === null || (array_key_exists($column, $row) && $row[$column] !== null)) {
            return null;
        }

        return $column;
    }

    /**
     * The SQL of the id given in the INSERT (its sqlite_sequence name bound as :rpos_sequence_name): on the server (node 0)
     * below the first block; on a device's copy opened here (node d, the tests' stand-in for a device) inside d's block
     */
    public static function expression(object $db, string $table, string $column): string
    {
        $t = \Db::table($table);
        $node = self::node($db);
        if ($node > 0) {
            [$first, $last] = Tables::block($node);

            return '(SELECT coalesce(max(`' . $column . '`), ' . ($first - 1) . ') + 1 FROM ' . $t . ' WHERE `' . $column . '` BETWEEN ' . $first . ' AND ' . $last
                . ' AND :rpos_sequence_name IS NOT NULL)';
        }

        return '(SELECT max(coalesce((SELECT max(`' . $column . '`) FROM ' . $t . ' WHERE `' . $column . '` < ' . Tables::BLOCK . '), 0),'
            . ' coalesce((SELECT seq FROM sqlite_sequence WHERE name = :rpos_sequence_name AND seq < ' . Tables::BLOCK . '), 0),'
            . ' coalesce((SELECT `last` FROM ' . \Db::table('rpos_sync_ids') . ' WHERE tbl = :rpos_sequence_name), 0)) + 1)';
    }

    /**
     * For an INSERT written by hand (an INSERT ... SELECT, an upsert: what Db::insert() can't write): the id column to
     * add, the SQL that gives its id in that same statement, and the parameter that SQL binds; null when the INSERT is
     * SQLite's own (the sync off, or not a synced AUTOINCREMENT table). After it, Ids::remember() the new id (when a row
     * was written).
     * @return array{column: string, sql: string, params: array<string, string>}|null
     */
    public static function for_insert(object $db, string $table): ?array
    {
        $column = self::column($db, $table, []);
        if ($column === null) {
            return null;
        }

        return ['column' => $column, 'sql' => self::expression($db, $table, $column), 'params' => ['rpos_sequence_name' => trim(\Db::table($table), '`')]];
    }

    /** The server's last id given to a table, kept (the next is never one used before, even after that row is gone) */
    public static function remember(object $db, string $table, int $id): void
    {
        if (self::node($db) !== 0 || $id <= 0 || $id >= Tables::BLOCK) {
            return;
        }
        $db->exec('INSERT INTO {rpos_sync_ids} (tbl, last) VALUES (:t, :id) ON CONFLICT (tbl) DO UPDATE SET last = max(last, excluded.last)', [
            't' => trim(\Db::table($table), '`'), 'id' => $id,
        ]);
    }

    /**
     * Whether new ids are given here rather than by SQLite: while the sync is on, and ever after once any device has
     * paired (a row in rpos_devices, revoked or not; the review of 2026-11-08): a device's rows may still be in the
     * tables after the last one is unpaired, and SQLite's max(id) + 1 would then land inside that device's block. Only
     * the logging stops with the last unpairing. Read once per connection; no table yet: off.
     */
    public static function enabled(object $db): bool
    {
        return self::self($db)[0];
    }

    /** This file's node: 0 the server, d a device's copy */
    public static function node(object $db): int
    {
        return self::self($db)[1];
    }

    /** @return array{0: bool, 1: int} [enabled, node], read once per connection */
    private static function self(object $db): array
    {
        $pdo = $db->pdo();
        self::$enabled ??= new \WeakMap();
        $key = $pdo;
        if (!isset(self::$enabled[$key])) {
            try {
                $row = $pdo->query('SELECT enabled, node FROM ' . \Db::table('rpos_sync_self') . ' WHERE id = 1')->fetch(\PDO::FETCH_NUM);
                $ever = false;
                try {
                    $ever = $pdo->query('SELECT 1 FROM ' . \Db::table('rpos_devices') . ' LIMIT 1')->fetchColumn() !== false;
                } catch (\PDOException) {
                    // a device's copy keeps no devices: its own node decides
                }
                self::$enabled[$key] = $row === false ? [false, 0] : [(int) $row[0] === 1 || $ever, (int) $row[1]];
            } catch (\PDOException) {
                self::$enabled[$key] = [false, 0];
            }
        }

        return self::$enabled[$key];
    }

    /** The sync was turned on (the first pairing) or a test changed it: read it again */
    public static function forget(): void
    {
        self::$enabled = null;
        self::$keys = null;
    }

    /** The table's one-column INTEGER PRIMARY KEY AUTOINCREMENT, or null */
    public static function autoincrement_key(\PDO $pdo, string $real_table): ?string
    {
        $statement = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
        $statement->execute([$real_table]);
        $sql = (string) $statement->fetchColumn();
        if ($sql === '' || stripos($sql, 'AUTOINCREMENT') === false) {
            return null;
        }
        $pk = [];
        foreach ($pdo->query('PRAGMA table_info("' . str_replace('"', '""', $real_table) . '")')->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            if ((int) $c['pk'] > 0) {
                $pk[] = $c;
            }
        }
        if (count($pk) !== 1 || strtoupper((string) $pk[0]['type']) !== 'INTEGER') {
            return null;
        }

        return (string) $pk[0]['name'];
    }
}

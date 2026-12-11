<?php
namespace Radiance\Sync;

/**
 * One log entry from elsewhere applied to this shop file (radiance-pos-apps docs/SYNC.md section 8; DESIGN.md section 8),
 * the same rules the core applies on a device:
 *   I  a new row inserted with its values; a row already there with that key is merged (the balance's delta added,
 *      every other column by the latest change), except in a history table (Tables::INSERT_ONLY): refused;
 *   U  each changed column: a balance adds its delta; another column takes the value unless this file's log has a
 *      later change to that column of that row (hlc, then origin): the latest change wins, per field, and the change
 *      that lost is kept in rpos_sync_conflicts; "deleted" set to 1 always wins (a soft delete wins over an edit); a row
 *      not here is inserted from the entry's whole row;
 *   D  the row deleted.
 * The caller sets rpos_sync_ctx first (so this file's own triggers log the change as the entry's) and runs it inside its
 * transaction. A value the file refuses (a key, a lock trigger) throws: the caller undoes the batch.
 */
final class Apply
{
    /** @var \WeakMap<\PDO, array<string, array{columns: list<string>, pk: list<string>}>>|null per connection, by table (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $tables = null;

    /**
     * @param array{tbl: string, op: string, pk: string, data: string, cols: string, delta: string, hlc: int} $entry
     * @param int $origin whose entry it is (the device)
     * @return list<array{col: string, kept_hlc: int, kept_origin: int, lost_value: mixed}> the changes that lost
     */
    public static function entry(object $db, array $entry, int $origin): array
    {
        $table = $entry['tbl'];
        $shape = self::shape($db, $table);
        $pk_values = self::json($entry['pk']);
        if (!is_array($pk_values) || !array_is_list($pk_values) || count($pk_values) !== count($shape['pk'])) {
            throw new Refused('key');
        }
        $key = array_combine($shape['pk'], $pk_values);
        $data = $entry['data'] === '' ? [] : self::json($entry['data']);
        $delta = $entry['delta'] === '' ? [] : self::json($entry['delta']);
        if (!is_array($data) || !is_array($delta) || ($data !== [] && array_is_list($data)) || ($delta !== [] && array_is_list($delta))) {
            throw new Refused('body');
        }
        foreach (array_keys($data + $delta) as $column) {
            if (!in_array($column, $shape['columns'], true)) {
                throw new Refused('column', (string) $column);
            }
        }
        // Aikido: the row written is the key Push::check let through (the device's block, a sale it may change): a key
        // column in data is that key's value, else the entry is refused; an insert without it takes the key's
        foreach ($key as $column => $value) {
            if (array_key_exists($column, $data) && !self::same($data[$column], $value)) {
                throw new Refused('key', $table . ' ' . $column);
            }
        }
        // a delta only for the table's balance column (Tables::DELTA): any other value goes as itself, never added to
        foreach (array_keys($delta) as $column) {
            if ($column !== (Tables::DELTA[$table] ?? null)) {
                throw new Refused('delta', $table . ' ' . $column);
            }
        }
        $row = self::row($db, $table, $key);
        $lost = [];
        if ($entry['op'] === 'D') {
            if ($row !== null) {
                [$where, $params] = self::where($key);
                $db->exec('DELETE FROM {' . $table . '} WHERE ' . $where, $params);
            }

            return $lost;
        }
        if ($data === []) {
            throw new Refused('body');
        }
        if ($row === null) {
            self::insert($db, $table, $key + $data);

            return $lost;
        }
        // history is never written over: a new row of an insert-only table whose key is taken already is refused, not
        // merged into the row there
        if ($entry['op'] === 'I' && in_array($table, Tables::INSERT_ONLY, true)) {
            throw new Refused('insert_only', $table . ' ' . $entry['pk']);
        }
        // a document counter (Tables::COUNTER_KEYS): the larger number wins, whoever changed it last; a lower one is kept
        if ($table === 'app_config' && in_array($key['key'] ?? null, Tables::COUNTER_KEYS, true) && array_key_exists('value', $data)) {
            $mine = (string) $row['value'];
            $theirs = (string) $data['value'];
            if (self::counter($theirs) > self::counter($mine)) {
                [$where, $params] = self::where($key);
                $db->exec('UPDATE {app_config} SET `value` = :v WHERE ' . $where, ['v' => $theirs] + $params);
            } elseif ($theirs !== $mine) {
                $latest = self::latest($db, $table, $entry['pk'], 'value') ?? [0, 0];
                $lost[] = ['col' => 'value', 'kept_hlc' => $latest[0], 'kept_origin' => $latest[1], 'lost_value' => $theirs];
            }

            return $lost;
        }
        $columns = $entry['op'] === 'U'
            ? array_values(array_filter(explode(',', $entry['cols']), static fn (string $c): bool => $c !== ''))
            : array_values(array_diff(array_keys($data), $shape['pk']));
        $set = [];
        $add = [];
        foreach ($columns as $column) {
            if (!array_key_exists($column, $data) && !array_key_exists($column, $delta)) {
                throw new Refused('column', $column);
            }
            if (array_key_exists($column, $delta)) {
                $add[$column] = $delta[$column];
                continue;
            }
            $value = $data[$column];
            if ($column === 'deleted' && (int) $value === 1) {
                $set[$column] = $value;
                continue;
            }
            $latest = self::latest($db, $table, $entry['pk'], $column);
            if ($latest !== null && self::later($latest, (int) $entry['hlc'], $origin)) {
                $lost[] = ['col' => $column, 'kept_hlc' => $latest[0], 'kept_origin' => $latest[1], 'lost_value' => $value];
                continue;
            }
            $set[$column] = $value;
        }
        if ($set !== [] || $add !== []) {
            $assign = [];
            $params = [];
            $i = 0;
            foreach ($set as $column => $value) {
                $assign[] = '`' . $column . '` = :s' . $i;
                $params['s' . $i++] = self::bindable($value);
            }
            foreach ($add as $column => $value) {
                $assign[] = '`' . $column . '` = `' . $column . '` + :s' . $i;
                $params['s' . $i++] = self::bindable($value);
            }
            [$where, $key_params] = self::where($key);
            $db->exec('UPDATE {' . $table . '} SET ' . implode(', ', $assign) . ' WHERE ' . $where, $params + $key_params);
        }

        return $lost;
    }

    /** A counter's number ('' or text that is not one: -1, so any number is larger) */
    private static function counter(string $value): int
    {
        $value = trim($value);

        return ctype_digit($value) && strlen($value) <= 18 ? (int) $value : -1;
    }

    /** Whether this file's change (hlc, origin) is later than the entry's */
    public static function later(array $mine, int $hlc, int $origin): bool
    {
        return $mine[0] > $hlc || ($mine[0] === $hlc && $mine[1] > $origin);
    }

    /**
     * The latest change this file's log has of a row's column: [hlc, origin], or null (an insert or a delete of the row
     * counts as a change of every column)
     */
    public static function latest(object $db, string $table, string $pk, string $column): ?array
    {
        // the newest entry that changed it, however many changes of the row's other columns came after (Aikido: a
        // history cut at 500 entries let an older change win); the column's name is [a-z0-9_], its _ escaped for LIKE
        $e = $db->row("SELECT hlc, origin FROM {rpos_sync_log} WHERE tbl = :t AND pk = :pk
            AND (op <> 'U' OR (',' || coalesce(cols, '') || ',') LIKE :col ESCAPE '!') ORDER BY seq DESC LIMIT 1",
            ['t' => $table, 'pk' => $pk, 'col' => '%,' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $column) . ',%']);

        return $e === null ? null : [(int) $e['hlc'], (int) $e['origin']];
    }

    /** A key's value in the entry's data and in its key, as JSON gave them: the same text (5 and "5" are one key) */
    private static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null || is_array($a) || is_array($b)) {
            return $a === $b;
        }

        return (string) $a === (string) $b;
    }

    /** @return array{columns: list<string>, pk: list<string>} the table's columns and its key's (every column without one) */
    public static function shape(object $db, string $table): array
    {
        $real = trim(\Db::table($table), '`');
        self::$tables ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$tables[$pdo][$real])) {
            $columns = [];
            $pk = [];
            foreach ($db->select('PRAGMA table_info(`' . $real . '`)') as $c) {
                $columns[] = (string) $c['name'];
                if ((int) $c['pk'] > 0) {
                    $pk[(int) $c['pk']] = (string) $c['name'];
                }
            }
            if ($columns === []) {
                throw new Refused('table', $table);
            }
            ksort($pk);
            $shapes = self::$tables[$pdo] ?? [];
            $shapes[$real] = ['columns' => $columns, 'pk' => $pk === [] ? $columns : array_values($pk)];
            self::$tables[$pdo] = $shapes;
        }

        return self::$tables[$pdo][$real];
    }

    /** @param array<string, mixed> $key */
    public static function row(object $db, string $table, array $key): ?array
    {
        [$where, $params] = self::where($key);

        return $db->row('SELECT * FROM {' . $table . '} WHERE ' . $where . ' LIMIT 1', $params);
    }

    /** @param array<string, mixed> $data */
    private static function insert(object $db, string $table, array $data): void
    {
        $params = [];
        $names = [];
        $i = 0;
        foreach ($data as $column => $value) {
            $names[] = '`' . $column . '`';
            $params['v' . $i++] = self::bindable($value);
        }
        $db->exec('INSERT INTO {' . $table . '} (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_map(static fn (string $p): string => ':' . $p, array_keys($params))) . ')', $params);
    }

    /** @return array{0: string, 1: array<string, mixed>} the key's WHERE (NULL-safe: IS) */
    private static function where(array $key): array
    {
        $parts = [];
        $params = [];
        $i = 0;
        foreach ($key as $column => $value) {
            $parts[] = '`' . $column . '` IS :k' . $i;
            $params['k' . $i++] = self::bindable($value);
        }

        return [implode(' AND ', $parts), $params];
    }

    /** A JSON value as bound: a float as its shortest exact text (SQLite reads it back as the same REAL) */
    private static function bindable(mixed $value): mixed
    {
        if (is_float($value)) {
            return json_encode($value);
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_array($value)) {
            throw new Refused('body');
        }

        return $value;
    }

    private static function json(string $text): mixed
    {
        try {
            return json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Refused('body');
        }
    }
}

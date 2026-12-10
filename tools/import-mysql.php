#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/import-mysql.php: copies one shop's MySQL database into a NEW SQLite file for radiance-pos, then proves the
 * copy is exact.
 *
 *   php tools/import-mysql.php --socket /path/mysql.sock --user root --db <database> --to /path/pos.sqlite
 *   php tools/import-mysql.php --env ~/radiance-pos/tenants/<slug>/.env --to ~/radiance-pos/tenants/<slug>/pos.sqlite
 *
 * Source: --socket PATH | --host HOST[:PORT] [--port N], --user, --password, --db; or --env FILE (a shop's MySQL .env:
 *   MYSQL_HOST_NAME, MYSQL_USERNAME, MYSQL_PASSWORD, MYSQL_DB_NAME; explicit options win). --prefix (default: the .env's
 *   DB_PREFIX, else the source's own, read from it: rpos_detect_prefix).
 * Target: --to FILE; refused if it exists, unless --replace (and then never while it has a -wal/-shm file: a shop may be
 *   using it). The copy is built in FILE.partial and renamed to FILE only once every check passed.
 * --batch 200 --pause-ms 20   rows per commit and the pause after each (DECISIONS.md: SQLite, bulk writes)
 * --sample 50                 random rows per table compared column by column
 * --no-full-compare           skip comparing every row (tables without a primary key are always compared in full)
 * --preflight-only            only the checks that run before anything is written
 * --refuse-orphans            stop on rows whose parent is missing instead of carrying them (below)
 *
 * Steps. 1 preflight (nothing written yet): the source's tables and columns must fit core/schema_map.php; every foreign
 * key is checked on the source (byte for byte, as SQLite will). Rows whose parent is gone (MySQL let them in:
 * 6 of the 23 client databases have some, 2026-10-21) are listed and CARRIED AS THEY ARE: the copy runs with
 * foreign_keys OFF and the verify step requires PRAGMA foreign_key_check to find exactly those rows, no more, no fewer
 * (old data is never changed; SQLite checks keys on new writes, so no new orphan can appear). An orphan of a
 * trigger-enforced key, an ENUM value outside its list or a NULL in a NOT NULL column stops the run with the exact rows
 * listed; nothing is dropped or changed. 2 copy: the owner's PRAGMAs, migrations/0001, then
 * every table in foreign-key order, streamed (unbuffered) in primary-key order from one consistent, READ ONLY MySQL
 * snapshot; DECIMAL text -> scaled INTEGER by exact string arithmetic (never a float, never rounded); AUTOINCREMENT
 * counters set to MySQL's AUTO_INCREMENT. 3 verify on a fresh connection: row counts; for every DECIMAL column the exact
 * SUM on both sides; sampled rows and (by default) every row equal after conversion; PRAGMA foreign_key_check equal to
 * the carried orphans (the trigger-enforced key clean) and integrity_check ok; the counters.
 * Exit 0 all equal; 1 a verification difference; 2 refused (options, target, schema, orphans); 3 an error.
 * MySQL is never written: a READ ONLY session and transaction, SELECTs only.
 */

require_once __DIR__ . '/schema-from-mysql.php';
require_once __DIR__ . '/../core/Auth.php';

/** The owner's settings on every SQLite connection: [pragma, value set, value read back] */
const RPOS_SQLITE_PRAGMAS = [
    ['journal_mode', 'WAL', 'wal'],
    ['synchronous', 'FULL', '2'],
    ['busy_timeout', '5000', '5000'],
    ['foreign_keys', 'ON', '1'],
    ['wal_autocheckpoint', '1000', '1000'],
];

function rpos_out(string $line = ''): void
{
    fwrite(STDOUT, $line . "\n");
}

/** A SQLite connection with the owner's PRAGMAs, each read back */
function rpos_sqlite_open(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
    ]);
    foreach (RPOS_SQLITE_PRAGMAS as [$name, $set, $want]) {
        $pdo->exec("PRAGMA $name = $set");
        $got = (string) $pdo->query("PRAGMA $name")->fetchColumn();
        if (strtolower($got) !== $want) {
            throw new RuntimeException("PRAGMA $name is $got, not $want");
        }
    }

    return $pdo;
}

/** MySQL rows one at a time (numeric arrays of strings/nulls); the cursor is closed when done or abandoned */
function rpos_mysql_stream(PDO $pdo, string $sql, array $params = []): Generator
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    try {
        while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
            yield $row;
        }
    } finally {
        $st->closeCursor();
    }
}

function rpos_sqlite_stream(PDOStatement $st): Generator
{
    try {
        while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
            yield $row;
        }
    } finally {
        $st->closeCursor();
    }
}

/**
 * One MySQL value (its text, or null) -> [value, PDO type] for SQLite: integers as int, DECIMAL as its exact scaled
 * int, FLOAT as the text MySQL sent (SQLite reads it as REAL), BLOB as bytes, the rest as text.
 */
function rpos_sqlite_param(array $col, ?string $v): array
{
    if ($v === null) {
        return [null, PDO::PARAM_NULL];
    }
    switch ($col['type']) {
        case 'int':
            return [rpos_int_from_mysql($v), PDO::PARAM_INT];
        case 'decimal':
            return [rpos_decimal_to_scaled($v, (int) $col['scale'], (int) $col['precision']), PDO::PARAM_INT];
        case 'real':
            if (!is_numeric($v)) {
                throw new UnexpectedValueException("not a number: '$v'");
            }

            return [$v, PDO::PARAM_STR];
        case 'blob':
            return [$v, PDO::PARAM_LOB];
        default:
            return [$v, PDO::PARAM_STR];
    }
}

/** What SQLite must give back for a MySQL value (PDO SQLite returns int, float, string or null) */
function rpos_expected_value(array $col, ?string $v): mixed
{
    if ($v === null) {
        return null;
    }
    switch ($col['type']) {
        case 'int':
            return rpos_int_from_mysql($v);
        case 'decimal':
            return rpos_decimal_to_scaled($v, (int) $col['scale'], (int) $col['precision']);
        case 'real':
            return (float) $v;
        default:
            return $v;
    }
}

function rpos_show(mixed $v): string
{
    if ($v === null) {
        return 'NULL';
    }
    if (is_string($v)) {
        $s = preg_match('//u', $v) ? $v : '0x' . bin2hex(substr($v, 0, 32));

        return "'" . (strlen($s) > 60 ? substr($s, 0, 57) . '...' : $s) . "'";
    }

    return var_export($v, true);
}

/** "sale_id=12, line=3" */
function rpos_row_label(array $names, array $values): string
{
    $parts = [];
    foreach ($names as $i => $n) {
        $parts[] = $n . '=' . rpos_show($values[$i] ?? null);
    }

    return implode(', ', $parts);
}

function rpos_is_texty(array $col): bool
{
    return in_array($col['type'], ['text', 'date', 'datetime', 'time', 'blob'], true);
}

/** MySQL ORDER BY that sorts like SQLite (text by its bytes, numbers by value) */
function rpos_mysql_order(array $map, array $cols): string
{
    $parts = [];
    foreach ($cols as $c) {
        $parts[] = rpos_is_texty($map['columns'][$c]) ? 'CAST(' . rpos_qm($c) . ' AS BINARY)' : rpos_qm($c);
    }

    return implode(', ', $parts);
}

/**
 * The same order on the SQLite side: text by its bytes too (COLLATE BINARY), since a text column copied from a
 * *_ci MySQL column is declared COLLATE NOCASE and would otherwise sort 'SAMBAVILLE' after 'change_price'
 */
function rpos_sqlite_order(array $map, array $cols): string
{
    $parts = [];
    foreach ($cols as $c) {
        $parts[] = rpos_qi($c) . (rpos_is_texty($map['columns'][$c]) ? ' COLLATE BINARY' : '');
    }

    return implode(', ', $parts);
}

/* ---------------------------------------------------------------- 1. preflight */

/**
 * Which tables and columns move, checked against core/schema_map.php and the migration itself (an in-memory SQLite).
 *
 * @return array{plan: array<string, array>, errors: list<string>, notes: list<string>, null_checks: list<array>}
 */
function rpos_import_plan(array $map, array $source, string $migrationSql): array
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $mem->exec($migrationSql);
    $errors = [];
    $notes = [];
    $nullChecks = [];
    $plan = [];

    $sqliteTables = $mem->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'rpos_migrations'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff($sqliteTables, array_keys($map)) as $t) {
        $errors[] = "migration has table $t that core/schema_map.php lacks: regenerate both with tools/schema-from-mysql.php";
    }
    foreach (array_keys($source['tables']) as $t) {
        if (!isset($map[$t])) {
            $errors[] = "source table {$source['tables'][$t]['source']} is not in the schema: regenerate it with this database among --db";
        }
    }

    foreach ($map as $t => $tmap) {
        $info = [];
        foreach ($mem->query('PRAGMA table_info(' . rpos_qi($t) . ')') as $r) {
            $info[$r['name']] = $r;
        }
        if (!$info) {
            $errors[] = "table $t is in core/schema_map.php but not in the migration: regenerate both";
            continue;
        }
        if (array_keys($info) !== array_keys($tmap['columns'])) {
            $errors[] = "table $t: core/schema_map.php and the migration list different columns: regenerate both";
            continue;
        }
        $src = $source['tables'][$t] ?? null;
        if ($src === null) {
            $notes[] = "$t: not in the source, stays empty";
            $plan[$t] = ['in_source' => false, 'columns' => [], 'source' => null];
            continue;
        }
        $cols = [];
        foreach ($tmap['columns'] as $c => $m) {
            $s = $src['columns'][$c] ?? null;
            if ($s === null) {
                if ((int) $info[$c]['notnull'] === 1 && $info[$c]['dflt_value'] === null && !in_array($c, $tmap['primary'], true)) {
                    $errors[] = "$t.$c: not in the source, NOT NULL and no default in SQLite";
                } else {
                    $notes[] = "$t.$c: not in the source, gets " . ($info[$c]['dflt_value'] === null ? 'NULL' : 'DEFAULT ' . $info[$c]['dflt_value']);
                }
                continue;
            }
            if ($s['type'] !== $m['type']) {
                $errors[] = "$t.$c: source {$s['mysql']} is not the schema's {$m['mysql']}";
                continue;
            }
            if ($m['type'] === 'decimal' && ($s['scale'] !== $m['scale'] || $s['precision'] > $m['precision'])) {
                $errors[] = "$t.$c: source {$s['mysql']} does not fit the schema's {$m['mysql']} (scale {$m['scale']})";
                continue;
            }
            if ($s['nullable'] && !$m['nullable']) {
                $nullChecks[] = [$t, $c];
            }
            $cols[] = $c;
        }
        foreach (array_diff_key($src['columns'], $tmap['columns']) as $c => $s) {
            $errors[] = "source column {$src['source']}.$c is not in the schema: regenerate it with this database among --db";
        }
        if ($src['primary'] !== $tmap['primary']) {
            $errors[] = "$t: source primary key (" . implode(',', $src['primary']) . ') is not the schema\'s (' . implode(',', $tmap['primary']) . ')';
        }
        $plan[$t] = ['in_source' => true, 'columns' => $cols, 'source' => $src['source']];
    }

    return ['plan' => $plan, 'errors' => $errors, 'notes' => $notes, 'null_checks' => $nullChecks];
}

/**
 * The data SQLite would refuse, found on the source before anything is written: foreign-key orphans (compared byte for
 * byte, as SQLite compares), ENUM values outside the list, NULL where the schema says NOT NULL. Every row is listed.
 * Orphans come back apart from the rest, one entry per key, since they can be carried as they are.
 *
 * @return array{problems: list<string>, orphans: list<array{fk: string, table: string, count: int, trigger: bool, lines: list<string>}>}
 */
function rpos_import_data_checks(PDO $my, array $map, array $plan, array $nullChecks): array
{
    $problems = [];
    $orphans = [];
    foreach ($map as $t => $tmap) {
        if (!$plan[$t]['in_source']) {
            continue;
        }
        $src = rpos_qm($plan[$t]['source']);
        $idCols = $tmap['primary'] ?: $plan[$t]['columns'];

        foreach ($tmap['foreign'] as $fk) {
            if (array_diff($fk['columns'], $plan[$t]['columns'])) {
                continue;
            }
            $parent = $plan[$fk['references']];
            $cond = [];
            $match = [];
            foreach ($fk['columns'] as $i => $c) {
                $r = $fk['ref_columns'][$i];
                $cond[] = 'c.' . rpos_qm($c) . ' IS NOT NULL';
                $m = 'p.' . rpos_qm($r) . ' = c.' . rpos_qm($c);
                if (rpos_is_texty($tmap['columns'][$c])) {
                    $m .= ' AND CAST(p.' . rpos_qm($r) . ' AS BINARY) = CAST(c.' . rpos_qm($c) . ' AS BINARY)';
                }
                $match[] = $m;
            }
            $show = array_values(array_unique(array_merge($idCols, $fk['columns'])));
            $sql = 'SELECT ' . implode(', ', array_map(static fn (string $c): string => 'c.' . rpos_qm($c), $show)) . " FROM $src c WHERE " . implode(' AND ', $cond);
            if ($parent['in_source']) {
                $sql .= ' AND NOT EXISTS (SELECT 1 FROM ' . rpos_qm($parent['source']) . ' p WHERE ' . implode(' AND ', $match) . ')';
            }
            $sql .= ' ORDER BY ' . rpos_mysql_order($tmap, $idCols);
            $rows = [];
            foreach (rpos_mysql_stream($my, $sql) as $row) {
                $rows[] = $row;
            }
            if ($rows) {
                $lines = ["foreign key {$fk['name']}: " . count($rows) . " row(s) of $t whose " . implode(', ', $fk['columns']) . " has no {$fk['references']}." . implode(', ', $fk['ref_columns'])
                    . ($parent['in_source'] ? '' : ' (that table is not in the source)') . ':'];
                foreach ($rows as $row) {
                    $lines[] = '    ' . rpos_row_label($show, $row);
                }
                $orphans[] = ['fk' => $fk['name'], 'table' => $t, 'count' => count($rows), 'trigger' => $fk['enforced'] === 'trigger', 'lines' => $lines];
            }
        }

        foreach ($tmap['columns'] as $c => $m) {
            if (!isset($m['enum']) || !in_array($c, $plan[$t]['columns'], true)) {
                continue;
            }
            $in = implode(', ', array_map(static fn (string $v): string => 'CAST(' . $my->quote($v) . ' AS BINARY)', $m['enum']));
            $sql = 'SELECT ' . implode(', ', array_map('rpos_qm', array_unique(array_merge($idCols, [$c])))) . " FROM $src WHERE " . rpos_qm($c) . ' IS NOT NULL AND CAST(' . rpos_qm($c) . " AS BINARY) NOT IN ($in)";
            $rows = iterator_to_array(rpos_mysql_stream($my, $sql), false);
            if ($rows) {
                $problems[] = "$t.$c: " . count($rows) . ' row(s) with a value outside ' . implode('/', $m['enum']) . ':';
                foreach ($rows as $row) {
                    $problems[] = '    ' . rpos_row_label(array_values(array_unique(array_merge($idCols, [$c]))), $row);
                }
            }
        }
    }
    foreach ($nullChecks as [$t, $c]) {
        $idCols = $map[$t]['primary'] ?: $plan[$t]['columns'];
        $sql = 'SELECT ' . implode(', ', array_map('rpos_qm', $idCols)) . ' FROM ' . rpos_qm($plan[$t]['source']) . ' WHERE ' . rpos_qm($c) . ' IS NULL';
        $rows = iterator_to_array(rpos_mysql_stream($my, $sql), false);
        if ($rows) {
            $problems[] = "$t.$c: " . count($rows) . ' NULL(s) where the schema says NOT NULL:';
            foreach ($rows as $row) {
                $problems[] = '    ' . rpos_row_label($idCols, $row);
            }
        }
    }

    return ['problems' => $problems, 'orphans' => $orphans];
}

/* ---------------------------------------------------------------- 2. copy */

/** Rows of a table that points at itself, parents before children (they are all in memory: such tables are small) */
function rpos_order_self_referencing(array $rows, array $cols, array $selfFks): array
{
    $pos = array_flip($cols);
    $deps = array_fill(0, count($rows), []);
    foreach ($selfFks as $fk) {
        $index = [];
        foreach ($rows as $i => $row) {
            $index[implode("\0", array_map(static fn (string $c) => (string) $row[$pos[$c]], $fk['ref_columns']))][] = $i;
        }
        foreach ($rows as $i => $row) {
            $vals = array_map(static fn (string $c) => $row[$pos[$c]], $fk['columns']);
            if (in_array(null, $vals, true)) {
                continue;
            }
            foreach ($index[implode("\0", $vals)] ?? [] as $j) {
                if ($j !== $i) {
                    $deps[$i][] = $j;
                }
            }
        }
    }
    $order = [];
    $state = [];
    foreach (array_keys($rows) as $start) {
        if (isset($state[$start])) {
            continue;
        }
        $stack = [[$start, 0]];
        $state[$start] = 1;
        while ($stack) {
            [$i, $k] = $stack[count($stack) - 1];
            if ($k < count($deps[$i])) {
                $stack[count($stack) - 1][1]++;
                $j = $deps[$i][$k];
                if (!isset($state[$j])) {
                    $state[$j] = 1;
                    $stack[] = [$j, 0];
                } elseif ($state[$j] === 1) {
                    throw new UnexpectedValueException('rows reference each other in a cycle; SQLite cannot insert them one by one');
                }
            } else {
                array_pop($stack);
                $state[$i] = 2;
                $order[] = $rows[$i];
            }
        }
    }

    return $order;
}

/**
 * Copies one table in batches (BEGIN IMMEDIATE ... COMMIT every $batch rows, then a pause).
 *
 * @param array<string, int> $zeroDates counts of zero dates per table.column (kept as they are)
 */
function rpos_copy_table(PDO $my, PDO $lite, string $t, array $tmap, array $plan, int $batch, int $pauseUs, array &$zeroDates): int
{
    $cols = $plan['columns'];
    $kinds = array_map(static fn (string $c): array => $tmap['columns'][$c], $cols);
    $sql = 'SELECT ' . implode(', ', array_map('rpos_qm', $cols)) . ' FROM ' . rpos_qm($plan['source']);
    if ($tmap['primary']) {
        $sql .= ' ORDER BY ' . implode(', ', array_map('rpos_qm', $tmap['primary']));
    }
    $insert = $lite->prepare('INSERT INTO ' . rpos_qi($t) . ' (' . rpos_cols_sql($cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
    $selfFks = array_values(array_filter($tmap['foreign'], static fn (array $fk): bool => $fk['references'] === $t && !array_diff($fk['columns'], $cols)));
    $rows = rpos_mysql_stream($my, $sql);
    if ($selfFks) {
        $rows = rpos_order_self_referencing(iterator_to_array($rows, false), $cols, $selfFks);
    }
    $dateCols = [];
    foreach ($kinds as $i => $k) {
        if ($k['type'] === 'date' || $k['type'] === 'datetime') {
            $dateCols[$i] = $t . '.' . $cols[$i];
        }
    }
    $idCols = $tmap['primary'] ?: $cols;
    $idPos = array_map(static fn (string $c): int => (int) array_search($c, $cols, true), $idCols);

    $count = 0;
    $inBatch = 0;
    $lite->exec('BEGIN IMMEDIATE');
    try {
        foreach ($rows as $row) {
            try {
                foreach ($row as $i => $v) {
                    [$value, $type] = rpos_sqlite_param($kinds[$i], $v);
                    $insert->bindValue($i + 1, $value, $type);
                }
                $insert->execute();
            } catch (Throwable $e) {
                $id = rpos_row_label($idCols, array_map(static fn (int $p) => $row[$p], $idPos));
                throw new RuntimeException("$t ($id): " . $e->getMessage(), 0, $e);
            }
            foreach ($dateCols as $i => $label) {
                if ($row[$i] !== null && preg_match('/^(0000-|\d{4}-00-|\d{4}-\d\d-00)/', $row[$i])) {
                    $zeroDates[$label] = ($zeroDates[$label] ?? 0) + 1;
                }
            }
            $count++;
            if (++$inBatch >= $batch) {
                $lite->exec('COMMIT');
                if ($pauseUs > 0) {
                    usleep($pauseUs);
                }
                $lite->exec('BEGIN IMMEDIATE');
                $inBatch = 0;
            }
        }
        $lite->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $lite->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }
        throw $e;
    }

    return $count;
}

/**
 * AUTOINCREMENT counters = MySQL's AUTO_INCREMENT - 1 (or the largest id, if higher), so ids the source already gave out
 * (even of deleted rows) are never given again.
 *
 * @return array<string, int> the expected sqlite_sequence per table
 */
function rpos_copy_sequences(PDO $my, PDO $lite, array $map, array $plan, string $db): array
{
    $next = [];
    foreach (rpos_mysql_rows($my, 'SELECT TABLE_NAME AS t, AUTO_INCREMENT AS ai FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$db]) as $r) {
        $next[$r['t']] = $r['ai'] === null ? null : (int) $r['ai'];
    }
    $expected = [];
    $lite->exec('BEGIN IMMEDIATE');
    foreach ($map as $t => $tmap) {
        $col = $tmap['auto_increment'];
        if ($col === null || !$plan[$t]['in_source']) {
            continue;
        }
        $max = (int) $lite->query('SELECT COALESCE(MAX(' . rpos_qi($col) . '), 0) FROM ' . rpos_qi($t))->fetchColumn();
        $seq = max($max, ($next[$plan[$t]['source']] ?? 1) - 1);
        if ($seq <= 0) {
            continue;
        }
        $up = $lite->prepare('UPDATE sqlite_sequence SET seq = ? WHERE name = ?');
        $up->execute([$seq, $t]);
        if ($up->rowCount() === 0) {
            $lite->prepare('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)')->execute([$t, $seq]);
        }
        $expected[$t] = $seq;
    }
    $lite->exec('COMMIT');

    return $expected;
}

/* ---------------------------------------------------------------- 3. verify */

/**
 * Differences between a MySQL row (converted) and the SQLite row; DECIMALs are also checked the other way (the SQLite
 * integer written back as MySQL text must be MySQL's text).
 *
 * @return list<string>
 */
function rpos_row_differences(array $tmap, array $cols, array $mysqlRow, array $sqliteRow): array
{
    $diff = [];
    foreach ($cols as $i => $c) {
        $col = $tmap['columns'][$c];
        $want = rpos_expected_value($col, $mysqlRow[$i]);
        $got = $sqliteRow[$i] ?? null;
        if ($want !== $got) {
            $where = '';
            if (is_string($want) && is_string($got)) {
                $at = strspn($want ^ $got, "\0");
                $where = ' (lengths ' . strlen($want) . '/' . strlen($got) . ", first difference at byte $at: " . rpos_show(substr($want, $at, 20)) . ' vs ' . rpos_show(substr($got, $at, 20)) . ')';
            }
            $diff[] = "$c: MySQL " . rpos_show($mysqlRow[$i]) . ' -> expected ' . rpos_show($want) . ', SQLite has ' . rpos_show($got) . $where;
        } elseif ($col['type'] === 'decimal' && $got !== null && rpos_scaled_to_decimal($got, (int) $col['scale']) !== $mysqlRow[$i]) {
            $diff[] = "$c: SQLite $got reads back as " . rpos_scaled_to_decimal($got, (int) $col['scale']) . ', MySQL has ' . $mysqlRow[$i];
        }
    }

    return $diff;
}

/** Every row, in the same order on both sides (primary key; text by bytes). Returns [rows compared, differences] */
function rpos_compare_ordered(PDO $my, PDO $lite, string $t, array $tmap, array $plan, int $limit): array
{
    $cols = $plan['columns'];
    $pk = $tmap['primary'];
    $gm = rpos_mysql_stream($my, 'SELECT ' . implode(', ', array_map('rpos_qm', $cols)) . ' FROM ' . rpos_qm($plan['source']) . ' ORDER BY ' . rpos_mysql_order($tmap, $pk));
    $gs = rpos_sqlite_stream($lite->query('SELECT ' . rpos_cols_sql($cols) . ' FROM ' . rpos_qi($t) . ' ORDER BY ' . rpos_sqlite_order($tmap, $pk)));
    $pkPos = array_map(static fn (string $c): int => (int) array_search($c, $cols, true), $pk);
    $n = 0;
    $problems = [];
    while ($gm->valid() || $gs->valid()) {
        if ($gm->valid() !== $gs->valid()) {
            $problems[] = ($gm->valid() ? 'SQLite' : 'MySQL') . " ran out of rows after $n";
            break;
        }
        $rm = $gm->current();
        $rs = $gs->current();
        $d = rpos_row_differences($tmap, $cols, $rm, $rs);
        if ($d) {
            $problems[] = '(' . rpos_row_label($pk, array_map(static fn (int $p) => $rm[$p], $pkPos)) . ') ' . implode('; ', $d);
            if (count($problems) >= $limit) {
                $problems[] = 'stopped after ' . $limit . ' differences';
                break;
            }
        }
        $n++;
        $gm->next();
        $gs->next();
    }
    unset($gm, $gs);

    return [$n, $problems];
}

/** Every row of a table without a primary key, as a multiset (order cannot be relied on). Returns [rows, differences] */
function rpos_compare_multiset(PDO $my, PDO $lite, string $t, array $tmap, array $plan, int $limit): array
{
    $cols = $plan['columns'];
    $seen = [];
    $sample = [];
    $n = 0;
    foreach (rpos_mysql_stream($my, 'SELECT ' . implode(', ', array_map('rpos_qm', $cols)) . ' FROM ' . rpos_qm($plan['source'])) as $row) {
        $want = [];
        foreach ($cols as $i => $c) {
            $want[] = rpos_expected_value($tmap['columns'][$c], $row[$i]);
        }
        $key = hash('sha256', serialize($want));
        $seen[$key] = ($seen[$key] ?? 0) + 1;
        $sample[$key] ??= $row;
        $n++;
    }
    foreach (rpos_sqlite_stream($lite->query('SELECT ' . rpos_cols_sql($cols) . ' FROM ' . rpos_qi($t))) as $row) {
        $key = hash('sha256', serialize($row));
        $seen[$key] = ($seen[$key] ?? 0) - 1;
        $sample[$key] ??= $row;
    }
    $problems = [];
    foreach ($seen as $key => $left) {
        if ($left !== 0) {
            $problems[] = ($left > 0 ? "missing in SQLite ($left): " : 'extra in SQLite (' . -$left . '): ') . rpos_row_label($cols, $sample[$key]);
            if (count($problems) >= $limit) {
                $problems[] = 'stopped after ' . $limit . ' differences';
                break;
            }
        }
    }

    return [$n, $problems];
}

/** $sample random rows by primary key, fetched on both sides. Returns [rows compared, differences] */
function rpos_compare_sample(PDO $my, PDO $lite, string $t, array $tmap, array $plan, int $sample): array
{
    $cols = $plan['columns'];
    $pk = $tmap['primary'];
    $keys = iterator_to_array(rpos_mysql_stream($my, 'SELECT ' . implode(', ', array_map('rpos_qm', $pk)) . ' FROM ' . rpos_qm($plan['source']) . ' ORDER BY RAND() LIMIT ' . $sample), false);
    $mySql = 'SELECT ' . implode(', ', array_map('rpos_qm', $cols)) . ' FROM ' . rpos_qm($plan['source']) . ' WHERE ' . implode(' AND ', array_map(static fn (string $c): string => rpos_qm($c) . ' = ?', $pk));
    $liteSt = $lite->prepare('SELECT ' . rpos_cols_sql($cols) . ' FROM ' . rpos_qi($t) . ' WHERE ' . implode(' AND ', array_map(static fn (string $c): string => rpos_qi($c) . ' = ?', $pk)));
    $problems = [];
    foreach ($keys as $key) {
        $mysqlRows = iterator_to_array(rpos_mysql_stream($my, $mySql, $key), false);
        foreach ($pk as $i => $c) {
            [$value, $type] = rpos_sqlite_param($tmap['columns'][$c], $key[$i]);
            $liteSt->bindValue($i + 1, $value, $type);
        }
        $liteSt->execute();
        $liteRows = $liteSt->fetchAll(PDO::FETCH_NUM);
        $label = '(' . rpos_row_label($pk, $key) . ')';
        if (count($mysqlRows) !== 1 || count($liteRows) !== 1) {
            $problems[] = "$label MySQL has " . count($mysqlRows) . ' row(s), SQLite ' . count($liteRows);
            continue;
        }
        $d = rpos_row_differences($tmap, $cols, $mysqlRows[0], $liteRows[0]);
        if ($d) {
            $problems[] = "$label " . implode('; ', $d);
        }
    }

    return [count($keys), $problems];
}

/** @return int the number of failed checks (0 = the copy is exact) */
/** PRAGMA foreign_key_check rows counted per foreign key name (schema_map's names, found by the key's columns) */
function rpos_foreign_key_check_by_name(PDO $lite, array $map, array $rows): array
{
    $names = [];
    $counts = [];
    foreach ($rows as [$table, , , $id]) {
        if (!isset($names[$table])) {
            $names[$table] = [];
            $cols = [];
            foreach ($lite->query('PRAGMA foreign_key_list(' . rpos_qi((string) $table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $k) {
                $cols[(int) $k['id']][] = $k['from'];
            }
            foreach ($cols as $kid => $from) {
                foreach ($map[$table]['foreign'] ?? [] as $f) {
                    if ($f['columns'] === $from) {
                        $names[$table][$kid] = $f['name'];
                    }
                }
            }
        }
        $name = $names[$table][(int) $id] ?? "$table key #$id";
        $counts[$name] = ($counts[$name] ?? 0) + 1;
    }
    ksort($counts);

    return $counts;
}

/** ['inventory_ibfk_1' => 3210] -> "inventory_ibfk_1 3210" */
function rpos_counts_text(array $counts): string
{
    return implode(', ', array_map(static fn (string $k, int $n): string => "$k $n", array_keys($counts), $counts));
}

/**
 * $carried: the orphan rows the preflight found, per foreign key name => count; PRAGMA foreign_key_check must find
 * exactly those. null (the export, whose source is the SQLite file itself) reports what it finds without failing.
 */
function rpos_import_verify(PDO $my, PDO $lite, array $map, array $plan, array $expectedSeq, int $sample, bool $full, ?array $carried = []): int
{
    $failures = 0;
    $details = [];
    $sums = [];
    rpos_out('VERIFY');
    rpos_out(sprintf('  %-24s %9s %9s  %-8s %-9s %s', 'table', 'MySQL', 'SQLite', 'DECIMALs', 'sample', 'every row'));
    foreach ($map as $t => $tmap) {
        $p = $plan[$t];
        $liteCount = (int) $lite->query('SELECT COUNT(*) FROM ' . rpos_qi($t))->fetchColumn();
        if (!$p['in_source']) {
            $ok = $liteCount === 0;
            $failures += $ok ? 0 : 1;
            rpos_out(sprintf('  %-24s %9s %9d  %-8s %-9s %s', $t, '(absent)', $liteCount, '-', '-', $ok ? 'empty, as it should be' : 'NOT EMPTY'));
            continue;
        }
        $myCount = (int) rpos_mysql_value($my, 'SELECT COUNT(*) FROM ' . rpos_qm($p['source']));
        $countOk = $myCount === $liteCount;

        $decimals = array_values(array_filter($p['columns'], static fn (string $c): bool => $tmap['columns'][$c]['type'] === 'decimal'));
        $sumsOk = 0;
        if ($decimals) {
            $mySums = rpos_mysql_rows($my, 'SELECT ' . implode(', ', array_map(static fn (string $c): string => 'SUM(' . rpos_qm($c) . ')', $decimals)) . ' FROM ' . rpos_qm($p['source']))[0];
            $mySums = array_values($mySums);
            $liteSums = $lite->query('SELECT ' . implode(', ', array_map(static fn (string $c): string => 'SUM(' . rpos_qi($c) . ')', $decimals)) . ' FROM ' . rpos_qi($t))->fetch(PDO::FETCH_NUM);
            foreach ($decimals as $i => $c) {
                $scale = (int) $tmap['columns'][$c]['scale'];
                $m = $mySums[$i];
                $s = $liteSums[$i];
                $equal = ($m === null && $s === null)
                    || ($m !== null && is_int($s) && rpos_decimal_to_scaled_string($m, $scale) === (string) $s && rpos_scaled_to_decimal($s, $scale) === $m);
                $sumsOk += $equal ? 1 : 0;
                $sums[] = [$t . '.' . $c, $m ?? 'NULL', $s === null ? 'NULL' : (is_int($s) ? rpos_scaled_to_decimal($s, $scale) : rpos_show($s)), $equal];
                $failures += $equal ? 0 : 1;
            }
        }

        $sampleText = '-';
        if ($tmap['primary'] && $sample > 0) {
            [$n, $problems] = rpos_compare_sample($my, $lite, $t, $tmap, $p, $sample);
            $sampleText = ($n - count($problems)) . '/' . $n;
            if ($problems) {
                $failures++;
                foreach ($problems as $x) {
                    $details[] = "$t sample $x";
                }
            }
        }

        $fullText = 'skipped';
        if ($full || !$tmap['primary']) {
            [$n, $problems] = $tmap['primary'] ? rpos_compare_ordered($my, $lite, $t, $tmap, $p, 10) : rpos_compare_multiset($my, $lite, $t, $tmap, $p, 10);
            $fullText = $problems ? 'DIFFERENT (' . count($problems) . ')' : "$n equal" . ($tmap['primary'] ? '' : ' (no primary key: as a multiset)');
            if ($problems) {
                $failures++;
                foreach ($problems as $x) {
                    $details[] = "$t $x";
                }
            }
        }
        if (!$countOk) {
            $failures++;
        }
        rpos_out(sprintf('  %-24s %9d %9d%s %-8s %-9s %s', $t, $myCount, $liteCount, $countOk ? ' ' : '!', $decimals ? $sumsOk . '/' . count($decimals) : '-', $sampleText, $fullText));
    }

    rpos_out();
    rpos_out('DECIMAL SUMS (MySQL SUM(col) = SQLite SUM(col) written back at the column\'s scale)');
    foreach ($sums as [$label, $m, $s, $equal]) {
        rpos_out(sprintf('  %-40s %22s %s %-22s', $label, $m, $equal ? '=' : '!=', $s));
    }

    rpos_out();
    $fk = $lite->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
    $found = rpos_foreign_key_check_by_name($lite, $map, $fk);
    if ($carried === null) {
        rpos_out('PRAGMA foreign_key_check: ' . ($fk ? count($fk) . ' row(s) without a parent, carried from the source as they are (' . rpos_counts_text($found) . ')' : 'clean'));
    } else {
        ksort($carried);
        if ($found === $carried) {
            rpos_out('PRAGMA foreign_key_check: ' . ($fk ? count($fk) . ' carried row(s) without a parent, exactly the ones MySQL has (' . rpos_counts_text($found) . ')' : 'clean'));
        } else {
            rpos_out('PRAGMA foreign_key_check: ' . count($fk) . ' row(s) without a parent (' . rpos_counts_text($found) . '), MySQL has ' . (array_sum($carried) ?: 'none') . ($carried ? ' (' . rpos_counts_text($carried) . ')' : '') . ': DIFFERENT');
            foreach (array_slice($fk, 0, 20) as $r) {
                $details[] = "foreign_key_check: $r[0] rowid $r[1] -> $r[2] (key #$r[3])";
            }
            $failures++;
        }
    }
    foreach ($map as $t => $tmap) {
        foreach ($tmap['foreign'] as $f) {
            if ($f['enforced'] !== 'trigger') {
                continue;
            }
            $sql = 'SELECT COUNT(*) FROM ' . rpos_qi($t) . ' c WHERE ' . implode(' AND ', array_map(static fn (string $c): string => 'c.' . rpos_qi($c) . ' IS NOT NULL', $f['columns']))
                . ' AND NOT EXISTS (SELECT 1 FROM ' . rpos_qi($f['references']) . ' p WHERE ' . rpos_match_sql($f['ref_columns'], 'p', $f['columns'], 'c') . ')';
            $orphans = (int) $lite->query($sql)->fetchColumn();
            rpos_out("trigger-enforced key {$f['name']}: " . ($orphans ? "$orphans VIOLATION(S)" : 'clean'));
            $failures += $orphans ? 1 : 0;
        }
    }
    $integrity = $lite->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    $integrityOk = $integrity === ['ok'];
    rpos_out('PRAGMA integrity_check: ' . ($integrityOk ? 'ok' : implode('; ', array_slice($integrity, 0, 10))));
    $failures += $integrityOk ? 0 : 1;

    $seq = [];
    foreach ($lite->query('SELECT name, seq FROM sqlite_sequence') as [$name, $value]) {
        $seq[$name] = (int) $value;
    }
    $seqBad = [];
    foreach ($expectedSeq as $t => $want) {
        if (($seq[$t] ?? null) !== $want) {
            $seqBad[] = "$t: SQLite " . ($seq[$t] ?? 'none') . ", MySQL next id - 1 = $want";
        }
    }
    rpos_out('AUTOINCREMENT counters: ' . count($expectedSeq) . ' carried over from MySQL\'s AUTO_INCREMENT (tables that ever had a row)' . ($seqBad ? ', ' . count($seqBad) . ' WRONG' : ', all equal'));
    foreach ($seqBad as $x) {
        $details[] = $x;
    }
    $failures += $seqBad ? 1 : 0;
    $applied = (int) $lite->query('SELECT COUNT(*) FROM rpos_migrations WHERE version = 1')->fetchColumn();
    rpos_out('rpos_migrations: ' . ($applied === 1 ? '0001 recorded' : 'MISSING 0001'));
    $failures += $applied === 1 ? 0 : 1;

    if ($details) {
        rpos_out();
        rpos_out('DIFFERENCES');
        foreach ($details as $x) {
            rpos_out('  ' . $x);
        }
    }

    return $failures;
}

/* ---------------------------------------------------------------- the command */

function rpos_import_usage(): string
{
    return "usage: php tools/import-mysql.php (--socket PATH | --host HOST[:PORT] [--port N] | --env FILE) [--user U] [--password P]\n"
        . "         [--db DB] [--prefix PREFIX] --to FILE.sqlite [--replace] [--batch 200] [--pause-ms 20] [--sample 50]\n"
        . "         [--no-full-compare] [--preflight-only] [--refuse-orphans]\n";
}

function rpos_seconds(int $since): string
{
    return number_format((hrtime(true) - $since) / 1e9, 2) . ' s';
}

/** Removes a SQLite file and its -wal/-shm */
function rpos_remove_sqlite(string $path): void
{
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        if (file_exists($path . $suffix) && !unlink($path . $suffix)) {
            throw new RuntimeException("cannot remove $path$suffix");
        }
    }
}

function rpos_import_main(array $argv): int
{
    $started = hrtime(true);
    try {
        $o = rpos_cli_options($argv, ['socket', 'host', 'port', 'user', 'password', 'db', 'env', 'prefix', 'to', 'batch', 'pause-ms', 'sample', 'schema-map', 'migration'], ['replace', 'no-full-compare', 'preflight-only', 'refuse-orphans', 'help']);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n" . rpos_import_usage());

        return 2;
    }
    if (isset($o['help'])) {
        echo rpos_import_usage();

        return 0;
    }
    $root = dirname(__DIR__);
    $env = [];
    if (rpos_opt($o, 'env') !== null) {
        if (!class_exists('Radiance\\Env', false)) {
            require_once $root . '/core/Env.php';
        }
        try {
            $env = \Radiance\Env::load((string) rpos_opt($o, 'env'));
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 2;
        }
    }
    $conn = [
        'socket' => rpos_opt($o, 'socket'),
        'host' => rpos_opt($o, 'host', $env['MYSQL_HOST_NAME'] ?? null),
        'port' => rpos_opt($o, 'port'),
        'user' => rpos_opt($o, 'user', $env['MYSQL_USERNAME'] ?? null),
        'password' => rpos_opt($o, 'password', $env['MYSQL_PASSWORD'] ?? null),
        'db' => rpos_opt($o, 'db', $env['MYSQL_DB_NAME'] ?? null),
    ];
    $prefix = rpos_opt($o, 'prefix', $env['DB_PREFIX'] ?? null); // null: the source's own (rpos_detect_prefix, once connected)
    $to = rpos_opt($o, 'to');
    $batch = (int) rpos_opt($o, 'batch', '200');
    $pauseUs = (int) round((float) rpos_opt($o, 'pause-ms', '20') * 1000);
    $sample = (int) rpos_opt($o, 'sample', '50');
    $full = !isset($o['no-full-compare']);
    $mapFile = (string) rpos_opt($o, 'schema-map', $root . '/core/schema_map.php');
    $migrationFile = (string) rpos_opt($o, 'migration', $root . '/migrations/0001_schema.sql');
    if (empty($conn['db']) || $to === null || $batch < 1 || $sample < 0) {
        fwrite(STDERR, "--db (or --env) and --to are required; --batch >= 1, --sample >= 0\n" . rpos_import_usage());

        return 2;
    }
    $preflightOnly = isset($o['preflight-only']);
    if (!$preflightOnly) {
        if (file_exists($to) && !isset($o['replace'])) {
            fwrite(STDERR, "$to exists: refused (add --replace to rebuild it)\n");

            return 2;
        }
        if (file_exists($to . '-wal') || file_exists($to . '-shm')) {
            fwrite(STDERR, "$to has a -wal/-shm file: it may be open (a shop using it); refused\n");

            return 2;
        }
        if (!is_dir(dirname($to)) || !is_writable(dirname($to))) {
            fwrite(STDERR, 'cannot write in ' . dirname($to) . "\n");

            return 2;
        }
    }
    if (!is_file($mapFile) || !is_file($migrationFile)) {
        fwrite(STDERR, "missing $mapFile or $migrationFile: run tools/schema-from-mysql.php first\n");

        return 2;
    }
    $map = require $mapFile;
    $migrationSql = (string) file_get_contents($migrationFile);
    $partial = $to . '.partial';

    try {
        $my = rpos_mysql_connect($conn);
        try {
            $my->exec('SET SESSION information_schema_stats_expiry = 0'); // MySQL 8: AUTO_INCREMENT not from a cache
        } catch (PDOException $e) {
            // MariaDB has no such cache
        }
        $my->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $my->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $info = rpos_mysql_rows($my, 'SELECT VERSION() AS v, @@session.time_zone AS tz, @@system_time_zone AS stz, NOW() AS now')[0];
        $prefix ??= rpos_detect_prefix($my, (string) $conn['db']);
        $where = !empty($conn['socket']) ? 'socket ' . $conn['socket'] : 'host ' . ($conn['host'] ?? '127.0.0.1');
        rpos_out("import-mysql: {$conn['db']} ({$info['v']}, $where, prefix $prefix) -> $to");
        rpos_out("  MySQL time zone {$info['tz']} (system {$info['stz']}, now {$info['now']}): TIMESTAMP text is copied as MySQL shows it in this zone");
        rpos_out("  batches of $batch rows, " . ($pauseUs / 1000) . " ms pause; a consistent READ ONLY snapshot of the source");

        // 1. preflight
        $t1 = hrtime(true);
        $source = rpos_read_schema($my, (string) $conn['db'], $prefix);
        $checked = rpos_import_plan($map, $source, $migrationSql);
        $plan = $checked['plan'];
        foreach ($source['ignored'] as $x) {
            $checked['notes'][] = "ignored in the source: $x";
        }
        rpos_out();
        rpos_out('PREFLIGHT');
        foreach ($checked['notes'] as $x) {
            rpos_out("  note: $x");
        }
        foreach ($source['warnings'] as $x) {
            rpos_out("  warning: $x");
        }
        if ($checked['errors']) {
            foreach ($checked['errors'] as $x) {
                rpos_out("  REFUSED: $x");
            }
            rpos_out('STOPPED before writing anything.');

            return 2;
        }
        $data = rpos_import_data_checks($my, $map, $plan, $checked['null_checks']);
        $problems = $data['problems'];
        $orphans = $data['orphans'];
        // rows whose parent is gone are carried as they are, unless asked not to or a trigger (which ignores
        // foreign_keys OFF) would refuse them
        if (isset($o['refuse-orphans']) || array_filter($orphans, static fn (array $x): bool => $x['trigger'])) {
            foreach ($orphans as $x) {
                array_push($problems, ...$x['lines']);
            }
            $orphans = [];
        }
        if ($problems) {
            rpos_out('  The source has data SQLite would refuse. Nothing was dropped or changed; decide with the owner:');
            foreach ($problems as $x) {
                rpos_out('  ' . $x);
            }
            rpos_out('STOPPED before writing anything.');

            return 2;
        }
        $carried = [];
        if ($orphans) {
            rpos_out('  Rows whose parent is gone in the source: CARRIED AS THEY ARE (old data is never changed; SQLite checks keys on new writes):');
            foreach ($orphans as $x) {
                $carried[$x['fk']] = $x['count'];
                foreach ($x['lines'] as $line) {
                    rpos_out('  ' . $line);
                }
            }
        }
        rpos_out('  schema fits, ' . ($carried ? array_sum($carried) . ' row(s) without a parent carried (' . rpos_counts_text($carried) . '), every other' : 'every') . ' foreign key has its parent, ENUM and NOT NULL values fit (' . rpos_seconds($t1) . ')');
        if ($preflightOnly) {
            rpos_out('RESULT: PREFLIGHT OK (nothing written)');

            return 0;
        }

        // 2. copy
        $t2 = hrtime(true);
        rpos_remove_sqlite($partial);
        $lite = rpos_sqlite_open($partial);
        if ($carried) {
            $lite->exec('PRAGMA foreign_keys = OFF'); // this connection only: the carried rows go in as they are
        }
        $lite->exec('BEGIN IMMEDIATE');
        $lite->exec($migrationSql);
        $lite->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        $lite->exec('COMMIT');
        rpos_out();
        rpos_out('COPY');
        $zeroDates = [];
        $total = 0;
        foreach ($map as $t => $tmap) {
            if (!$plan[$t]['in_source']) {
                continue;
            }
            $tt = hrtime(true);
            $n = rpos_copy_table($my, $lite, $t, $tmap, $plan[$t], $batch, $pauseUs, $zeroDates);
            $total += $n;
            rpos_out(sprintf('  %-24s %9d rows  %s', $t, $n, rpos_seconds($tt)));
        }
        $expectedSeq = rpos_copy_sequences($my, $lite, $map, $plan, (string) $conn['db']);
        $lite->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $lite = null;
        $copyTime = rpos_seconds($t2);
        rpos_out("  $total rows in $copyTime" . ($zeroDates ? '' : '; no zero dates'));
        foreach ($zeroDates as $label => $n) {
            rpos_out("  zero date kept as MySQL had it: $label x $n");
        }

        // 3. verify, on a fresh connection
        $t3 = hrtime(true);
        rpos_out();
        $lite = rpos_sqlite_open($partial);
        $failures = rpos_import_verify($my, $lite, $map, $plan, $expectedSeq, $sample, $full, $carried);
        $lite = null;
        $my->exec('COMMIT');
        $verifyTime = rpos_seconds($t3);

        rpos_out();
        rpos_out("TIME: copy $copyTime, verify $verifyTime, total " . rpos_seconds($started));
        if ($failures > 0) {
            rpos_out("RESULT: $failures CHECK(S) FAILED. The copy stays at $partial for inspection; $to was not touched.");

            return 1;
        }
        // 4. no bare md5 kept (owner, 2026-11-10: "Oo, i-wrap"): after the row-for-row check against MySQL, every old
        // md5 password (hash_version 1) becomes bcrypt over that md5 (3); the first right sign-in stores password_hash
        // (core/Auth::wrap_md5). Only the count is said
        $lite = rpos_sqlite_open($partial);
        $wrapped = \Radiance\Auth::wrap_md5($lite);
        $lite->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $lite = null;
        rpos_out("  md5 passwords wrapped in bcrypt: $wrapped");
        if (file_exists($partial . '-wal') && filesize($partial . '-wal') > 0) {
            throw new RuntimeException("$partial-wal was not checkpointed");
        }
        foreach (['-wal', '-shm'] as $suffix) {
            if (file_exists($partial . $suffix)) {
                unlink($partial . $suffix);
            }
        }
        if (!rename($partial, $to)) {
            throw new RuntimeException("cannot rename $partial to $to");
        }
        rpos_out("RESULT: OK. Every count, DECIMAL sum, sampled row" . ($full ? ', every row' : '') . ", key and the integrity check agree. Written: $to");

        return 0;
    } catch (Throwable $e) {
        rpos_out();
        rpos_out('ERROR: ' . $e->getMessage());
        if (is_file($partial)) {
            rpos_out("The unfinished copy is at $partial; $to was not touched.");
        }

        return 3;
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_import_main($_SERVER['argv']));
}

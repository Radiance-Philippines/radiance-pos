#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/schema-from-mysql.php: writes a shop's SQLite schema (migrations/0001_schema.sql) and the column map
 * (core/schema_map.php) from a shop's MySQL database(s), reading information_schema only.
 *
 *   php tools/schema-from-mysql.php --socket /path/mysql.sock --user root --db <database>
 *   php tools/schema-from-mysql.php --host 127.0.0.1:3307 --user <user> --password <password> --db <database>,<database 2>
 *
 * --db       one database, or several (comma list or repeated): the schema is then their UNION (every table and
 *            column found in any of them); the first is the reference. A column, key or index defined differently
 *            in two databases stops the run: which definition wins is the owner's call, not this tool's.
 * --prefix   the tables' prefix, removed from every table, index and constraint name; by default read from the first
 *            database itself (rpos_detect_prefix: its table ending in "app_config")
 * --out-sql, --out-map   default migrations/0001_schema.sql and core/schema_map.php
 * --no-strict            plain tables instead of STRICT ones
 *
 * MySQL is only read: a READ ONLY session, SELECTs on information_schema.
 * The functions below (type map, exact DECIMAL <-> scaled INTEGER, MySQL connection, options) are shared with
 * tools/import-mysql.php and tested by tests/ImportTest.php; the command runs only when this file is the script.
 */

/* ---------------------------------------------------------------- options, MySQL connection */

/**
 * --name value / --name=value; $flags take no value. Values are lists (an option may repeat).
 *
 * @param list<string> $argv
 * @param list<string> $values
 * @param list<string> $flags
 * @return array<string, list<string>|true>
 */
function rpos_cli_options(array $argv, array $values, array $flags): array
{
    $out = [];
    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $arg = $argv[$i];
        if (strncmp($arg, '--', 2) !== 0) {
            throw new InvalidArgumentException("unexpected argument '$arg'");
        }
        $name = substr($arg, 2);
        $value = null;
        if (str_contains($name, '=')) {
            [$name, $value] = explode('=', $name, 2);
        }
        if (in_array($name, $flags, true)) {
            if ($value !== null) {
                throw new InvalidArgumentException("--$name takes no value");
            }
            $out[$name] = true;
            continue;
        }
        if (!in_array($name, $values, true)) {
            throw new InvalidArgumentException("unknown option --$name");
        }
        if ($value === null) {
            if ($i + 1 >= $n) {
                throw new InvalidArgumentException("--$name needs a value");
            }
            $value = $argv[++$i];
        }
        $out[$name][] = $value;
    }

    return $out;
}

/** The last value given for an option */
function rpos_opt(array $options, string $name, ?string $default = null): ?string
{
    $v = $options[$name] ?? null;

    return is_array($v) ? $v[count($v) - 1] : $default;
}

/** Every value of an option, comma lists split */
function rpos_opt_list(array $options, string $name): array
{
    $out = [];
    foreach ((array) ($options[$name] ?? []) as $v) {
        foreach (explode(',', (string) $v) as $part) {
            if (trim($part) !== '') {
                $out[] = trim($part);
            }
        }
    }

    return $out;
}

/** "db.example.com:3307" -> ['db.example.com', '3307']; a bare host keeps $port */
function rpos_split_host(string $host, ?string $port = null): array
{
    if (preg_match('/^(.+):(\d+)$/D', $host, $m) && !str_contains($m[1], ':')) {
        return [$m[1], $port ?? $m[2]];
    }

    return [$host, $port];
}

/**
 * A MySQL/MariaDB connection that only reads: READ ONLY session, utf8mb4, unbuffered (rows stream), and every value
 * as the string MySQL itself sends (text protocol), NULL as null.
 *
 * @param array{socket?: ?string, host?: ?string, port?: ?string, user?: ?string, password?: ?string, db?: ?string} $c
 */
function rpos_mysql_connect(array $c): PDO
{
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('pdo_mysql is not loaded in this PHP (locally: php -d extension=<path>/mysqlnd.so -d extension=<path>/pdo_mysql.so ...)');
    }
    if (!empty($c['socket'])) {
        $dsn = 'mysql:unix_socket=' . $c['socket'];
    } else {
        [$host, $port] = rpos_split_host((string) ($c['host'] ?? '127.0.0.1'), $c['port'] ?? null);
        $dsn = 'mysql:host=' . $host . ($port !== null && $port !== '' ? ';port=' . $port : '');
    }
    if (!empty($c['db'])) {
        $dsn .= ';dbname=' . $c['db'];
    }
    $dsn .= ';charset=utf8mb4';
    // PHP 8.5 deprecates PDO::MYSQL_ATTR_*; Pdo\Mysql exists from 8.4
    $buffered = class_exists('Pdo\\Mysql', false) ? constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
    $pdo = new PDO($dsn, (string) ($c['user'] ?? 'root'), (string) ($c['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => true,
        PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        $buffered => false,
    ]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');

    return $pdo;
}

/** @return list<array<string, ?string>> every row (the connection is unbuffered: the cursor is always closed) */
function rpos_mysql_rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();

    return $rows;
}

function rpos_mysql_value(PDO $pdo, string $sql, array $params = []): ?string
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $v = $st->fetchColumn();
    $st->closeCursor();

    return $v === false || $v === null ? null : (string) $v;
}

/** `name` for MySQL */
function rpos_qm(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/** "name" for SQLite */
function rpos_qi(string $name): string
{
    return '"' . str_replace('"', '""', $name) . '"';
}

/** 'text' for SQLite */
function rpos_qs(string $text): string
{
    return "'" . str_replace("'", "''", $text) . "'";
}

/* ---------------------------------------------------------------- exact DECIMAL <-> scaled INTEGER */

/**
 * A MySQL DECIMAL as text -> the same number times 10^$scale, as a digit string of any length, exactly.
 * '12.50' (2) -> '1250', '12' (2) -> '1200', '-0.50' (2) -> '-50', '-0.00' -> '0'. Only plain decimal notation
 * is accepted (what MySQL sends: no exponent, sign or spaces). Decimals beyond $scale are refused unless they are
 * zeros ('12.500' at scale 2 is exactly 1250): nothing is ever rounded.
 */
function rpos_decimal_to_scaled_string(string $value, int $scale): string
{
    if ($scale < 0) {
        throw new InvalidArgumentException('scale must be 0 or more');
    }
    if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', $value, $m)) {
        throw new InvalidArgumentException("not a decimal number: '$value'");
    }
    $sign = $m[1];
    $frac = $m[3] ?? '';
    if (strlen($frac) > $scale) {
        if (trim(substr($frac, $scale), '0') !== '') {
            throw new RangeException("'$value' has more than $scale decimal" . ($scale === 1 ? '' : 's') . ' (it is never rounded)');
        }
        $frac = substr($frac, 0, $scale);
    }
    $digits = ltrim($m[2] . str_pad($frac, $scale, '0'), '0');
    if ($digits === '') {
        return '0';
    }

    return $sign . $digits;
}

/**
 * As rpos_decimal_to_scaled_string(), as a PHP int: refused if it does not fit 64 bits or, given $precision,
 * a MySQL DECIMAL($precision,$scale).
 */
function rpos_decimal_to_scaled(string $value, int $scale, ?int $precision = null): int
{
    $s = rpos_decimal_to_scaled_string($value, $scale);
    $magnitude = ltrim($s, '-');
    if ($precision !== null && strlen($magnitude) > $precision) {
        throw new RangeException("'$value' does not fit DECIMAL($precision,$scale)");
    }
    if (strlen($magnitude) > 19 || (strlen($magnitude) === 19 && strcmp($magnitude, '9223372036854775807') > 0)) {
        throw new RangeException("'$value' at scale $scale is too large for a 64-bit integer");
    }

    return (int) $s;
}

/** A scaled integer -> MySQL's DECIMAL text: 1250 (2) -> '12.50', -50 (2) -> '-0.50', 0 (3) -> '0.000' */
function rpos_scaled_to_decimal(int|string $scaled, int $scale): string
{
    if ($scale < 0) {
        throw new InvalidArgumentException('scale must be 0 or more');
    }
    $s = is_int($scaled) ? (string) $scaled : $scaled;
    if (!preg_match('/^(-?)(\d+)$/D', $s, $m)) {
        throw new InvalidArgumentException("not an integer: '$s'");
    }
    $sign = $m[1];
    $digits = ltrim($m[2], '0');
    if ($digits === '') {
        $sign = '';
        $digits = '0';
    }
    if ($scale === 0) {
        return $sign . $digits;
    }
    $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);

    return $sign . substr($digits, 0, -$scale) . '.' . substr($digits, -$scale);
}

/** A MySQL integer as text -> int, refused (never wrapped) outside 64 bits */
function rpos_int_from_mysql(string $value): int
{
    if (!preg_match('/^(-?)(\d+)$/D', $value, $m)) {
        throw new InvalidArgumentException("not an integer: '$value'");
    }
    $magnitude = ltrim($m[2], '0');
    if ($magnitude === '') {
        return 0;
    }
    $limit = $m[1] === '-' ? '9223372036854775808' : '9223372036854775807';
    if (strlen($magnitude) > 19 || (strlen($magnitude) === 19 && strcmp($magnitude, $limit) > 0)) {
        throw new RangeException("'$value' is outside a 64-bit integer");
    }

    return (int) $value;
}

/* ---------------------------------------------------------------- MySQL type -> SQLite */

/**
 * information_schema.COLUMNS.COLUMN_TYPE -> how radiance-pos stores it.
 * 'type' is int|decimal|real|text|date|datetime|time|blob; 'sqlite' the column type; decimals carry
 * 'scale'/'precision' (DECIMAL(p,s) is an INTEGER = value x 10^s, so p may not pass 18); ENUM carries 'enum',
 * SET 'set'; unsigned/zerofill integers say so.
 *
 * @return array<string, mixed>
 */
function rpos_map_mysql_type(string $columnType): array
{
    $t = strtolower(trim($columnType));
    if (preg_match('/^(?:tinyint|smallint|mediumint|int|integer|bigint|year)(?:\(\d+\))?((?: unsigned| zerofill)*)$/D', $t, $m)) {
        $out = ['type' => 'int', 'sqlite' => 'INTEGER'];
        if (str_contains($m[1], 'unsigned')) {
            $out['unsigned'] = true;
        }
        if (str_contains($m[1], 'zerofill')) {
            $out['zerofill'] = true;
        }

        return $out;
    }
    if (preg_match('/^(?:decimal|numeric|dec|fixed)(?:\((\d+)(?:,(\d+))?\))?((?: unsigned| zerofill)*)$/D', $t, $m)) {
        $precision = ($m[1] ?? '') !== '' ? (int) $m[1] : 10;
        $scale = ($m[2] ?? '') !== '' ? (int) $m[2] : 0;
        if ($precision > 18) {
            throw new RangeException("$columnType: more than 18 digits does not fit a 64-bit INTEGER once scaled");
        }
        $out = ['type' => 'decimal', 'sqlite' => 'INTEGER', 'scale' => $scale, 'precision' => $precision];
        if (str_contains($m[3] ?? '', 'unsigned')) {
            $out['unsigned'] = true;
        }

        return $out;
    }
    if (preg_match('/^(?:float|double|double precision|real)(?:\(\d+(?:,\d+)?\))?(?: unsigned| zerofill)*$/D', $t)) {
        return ['type' => 'real', 'sqlite' => 'REAL'];
    }
    if (preg_match('/^(?:char|varchar)\(\d+\)$/D', $t) || in_array($t, ['tinytext', 'text', 'mediumtext', 'longtext', 'json'], true)) {
        return ['type' => 'text', 'sqlite' => 'TEXT'];
    }
    if (preg_match('/^(enum|set)\((.*)\)$/sD', trim($columnType), $m)) {
        return ['type' => 'text', 'sqlite' => 'TEXT', strtolower($m[1]) => rpos_parse_enum_values($m[2])];
    }
    if ($t === 'date') {
        return ['type' => 'date', 'sqlite' => 'TEXT'];
    }
    if (preg_match('/^(?:datetime|timestamp)(?:\(\d\))?$/D', $t)) {
        return ['type' => 'datetime', 'sqlite' => 'TEXT'];
    }
    if (preg_match('/^time(?:\(\d\))?$/D', $t)) {
        return ['type' => 'time', 'sqlite' => 'TEXT'];
    }
    if (preg_match('/^(?:binary|varbinary)\(\d+\)$/D', $t) || in_array($t, ['tinyblob', 'blob', 'mediumblob', 'longblob'], true)) {
        return ['type' => 'blob', 'sqlite' => 'BLOB'];
    }

    throw new UnexpectedValueException("MySQL type '$columnType' has no mapping (radiance-pos refuses to guess)");
}

/** "'A','B','it''s'" -> ['A', 'B', "it's"] */
function rpos_parse_enum_values(string $list): array
{
    $values = [];
    $i = 0;
    $n = strlen($list);
    while ($i < $n) {
        if ($list[$i] === ',' || $list[$i] === ' ') {
            $i++;
            continue;
        }
        if ($list[$i] !== "'") {
            throw new UnexpectedValueException("cannot read the ENUM/SET list ($list)");
        }
        $i++;
        $v = '';
        while (true) {
            if ($i >= $n) {
                throw new UnexpectedValueException("unterminated value in the ENUM/SET list ($list)");
            }
            $ch = $list[$i];
            if ($ch === "'" && ($list[$i + 1] ?? '') === "'") {
                $v .= "'";
                $i += 2;
            } elseif ($ch === "'") {
                $i++;
                break;
            } elseif ($ch === '\\' && $i + 1 < $n) {
                $v .= $list[$i + 1];
                $i += 2;
            } else {
                $v .= $ch;
                $i++;
            }
        }
        $values[] = $v;
    }

    return $values;
}

/**
 * The SQLite DEFAULT for a column from information_schema.COLUMNS.COLUMN_DEFAULT. MariaDB (10.2.7+) quotes
 * literals, writes NULL for DEFAULT NULL and leaves expressions bare; MySQL gives the bare literal and flags
 * expressions DEFAULT_GENERATED in EXTRA. DECIMAL defaults are scaled like the values ('0.00' -> 0,
 * '1.000' -> 1000). current_timestamp() -> CURRENT_TIMESTAMP (UTC in SQLite). Null: no DEFAULT clause.
 *
 * @param array<string, mixed> $type from rpos_map_mysql_type()
 */
function rpos_default_sql(?string $raw, string $extra, array $type, bool $mariadb): ?string
{
    if ($raw === null) {
        return null;
    }
    $literal = null;
    $expression = null;
    if ($mariadb) {
        if ($raw === 'NULL') {
            return null;
        }
        if (preg_match("/^'(.*)'$/sD", $raw, $m)) {
            $literal = str_replace("''", "'", $m[1]);
        } elseif (preg_match('/^-?\d+(?:\.\d+)?(?:e[-+]?\d+)?$/iD', $raw)) {
            $literal = $raw;
        } else {
            $expression = $raw;
        }
    } elseif (stripos($extra, 'DEFAULT_GENERATED') !== false) {
        $expression = $raw;
    } else {
        $literal = $raw;
    }

    if ($expression !== null) {
        $e = strtolower(preg_replace('/\s+/', '', $expression));
        if ($type['type'] === 'datetime' && preg_match('/^(?:current_timestamp|now|localtime|localtimestamp)(?:\(\d*\))?$/D', $e)) {
            return 'CURRENT_TIMESTAMP';
        }
        if ($type['type'] === 'date' && preg_match('/^(?:curdate|current_date)(?:\(\))?$/D', $e)) {
            return 'CURRENT_DATE';
        }
        throw new UnexpectedValueException("default expression '$expression' has no SQLite translation");
    }

    switch ($type['type']) {
        case 'int':
            if (!preg_match('/^-?\d+$/D', $literal)) {
                throw new UnexpectedValueException("integer default '$literal'");
            }

            return (string) rpos_int_from_mysql($literal);
        case 'decimal':
            return rpos_decimal_to_scaled_string($literal, (int) $type['scale']);
        case 'real':
            if (!is_numeric($literal)) {
                throw new UnexpectedValueException("number default '$literal'");
            }

            return $literal;
        case 'blob':
            return "X'" . bin2hex($literal) . "'";
        default:
            if (isset($type['enum']) && !in_array($literal, $type['enum'], true)) {
                throw new UnexpectedValueException("default '$literal' is not one of the ENUM values");
            }

            return rpos_qs($literal);
    }
}

/* ---------------------------------------------------------------- reading a schema */

function rpos_is_mariadb(PDO $pdo): bool
{
    return stripos((string) rpos_mysql_value($pdo, 'SELECT VERSION()'), 'mariadb') !== false;
}

/** With the prefix shop_: 'shop_sales_ibfk_1' -> 'sales_ibfk_1', 'fk_shop_x' -> 'fk_x' */
function rpos_strip_prefix(string $name, string $prefix): string
{
    if ($prefix === '') {
        return $name;
    }

    return preg_replace('/(^|_)' . preg_quote($prefix, '/') . '/', '$1', $name, 1);
}

/**
 * A database's table prefix, read from the database itself: every shop database has one settings table, named
 * "<prefix>app_config"; the prefix is its name less "app_config" ('' for a plain "app_config"). None, or several
 * prefixes: refused (give --prefix).
 */
function rpos_detect_prefix(PDO $pdo, string $db): string
{
    $names = array_column(rpos_mysql_rows($pdo, "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE ?", [$db, '%app_config']), 'name');

    return rpos_prefix_from_tables($db, array_map('strval', $names));
}

/** @param list<string> $names the database's table names (rpos_detect_prefix) */
function rpos_prefix_from_tables(string $db, array $names): string
{
    $prefixes = [];
    foreach ($names as $name) {
        if (str_ends_with($name, 'app_config')) {
            $prefixes[] = substr($name, 0, -strlen('app_config'));
        }
    }
    if (count($prefixes) !== 1) {
        throw new DomainException($prefixes === []
            ? "$db has no app_config table: not a shop database (or give --prefix)"
            : "$db has more than one app_config table (" . implode(', ', array_map(static fn (string $p): string => $p . 'app_config', $prefixes)) . '): give --prefix');
    }

    return $prefixes[0];
}

/**
 * One database's prefixed tables: columns (mapped), primary key, indexes, foreign keys, AUTO_INCREMENT column.
 *
 * @return array{db: string, server: string, tables: array<string, array>, ignored: list<string>, warnings: list<string>}
 */
function rpos_read_schema(PDO $pdo, string $db, string $prefix): array
{
    $server = (string) rpos_mysql_value($pdo, 'SELECT VERSION()');
    $mariadb = stripos($server, 'mariadb') !== false;
    $tables = [];
    $ignored = [];
    $warnings = [];
    $bySource = [];

    foreach (rpos_mysql_rows($pdo, 'SELECT TABLE_NAME AS t, TABLE_TYPE AS kind, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$db]) as $r) {
        if ($r['kind'] !== 'BASE TABLE') {
            $ignored[] = $r['t'] . ' (' . strtolower((string) $r['kind']) . ')';
            continue;
        }
        if ($prefix !== '' && (strncmp($r['t'], $prefix, strlen($prefix)) !== 0 || $r['t'] === $prefix)) {
            $ignored[] = $r['t'] . " (no $prefix prefix)";
            continue;
        }
        $name = substr($r['t'], strlen($prefix));
        if (!preg_match('/^[a-z0-9_]+$/D', $name)) {
            throw new UnexpectedValueException("table {$r['t']}: radiance-pos table names are a-z, 0-9 and _ only");
        }
        $tables[$name] = ['name' => $name, 'source' => $r['t'], 'engine' => (string) $r['engine'], 'columns' => [], 'primary' => [], 'indexes' => [], 'foreign' => [], 'auto_increment' => null];
        $bySource[$r['t']] = $name;
    }
    if (!$tables) {
        throw new RuntimeException("database $db has no {$prefix}tables");
    }

    $sql = 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, COLUMN_TYPE AS ct, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS def, EXTRA AS extra, COLLATION_NAME AS coll
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION';
    foreach (rpos_mysql_rows($pdo, $sql, [$db]) as $r) {
        $t = $bySource[$r['t']] ?? null;
        if ($t === null) {
            continue;
        }
        $where = "{$r['t']}.{$r['c']}";
        $extra = strtolower((string) $r['extra']);
        if (preg_match('/\b(virtual|persistent|stored)\b/', $extra) || (str_contains($extra, 'generated') && !str_contains($extra, 'default_generated'))) {
            throw new UnexpectedValueException("$where is a generated column ($extra): not supported");
        }
        try {
            $type = rpos_map_mysql_type((string) $r['ct']);
            $default = rpos_default_sql($r['def'], (string) $r['extra'], $type, $mariadb);
        } catch (Throwable $e) {
            throw new UnexpectedValueException("$where: " . $e->getMessage(), 0, $e);
        }
        $tables[$t]['columns'][$r['c']] = ['name' => $r['c'], 'mysql' => (string) $r['ct']] + $type + [
            'nullable' => $r['nullable'] === 'YES',
            'default' => $default,
            'auto_increment' => str_contains($extra, 'auto_increment'),
            'on_update_now' => str_contains($extra, 'on update'),
            // MySQL's *_ci collations compare text without case: "Admin" signs in as "admin", a barcode typed in
            // lower case finds the item, ORDER BY name ignores case. COLLATE NOCASE keeps that (ASCII letters).
            'nocase' => $type['sqlite'] === 'TEXT' && str_ends_with(strtolower((string) $r['coll']), '_ci'),
        ];
        if (str_contains($extra, 'on update') && $type['type'] !== 'datetime') {
            throw new UnexpectedValueException("$where: ON UPDATE on a non-date column");
        }
    }

    $sql = 'SELECT TABLE_NAME AS t, INDEX_NAME AS i, NON_UNIQUE AS nu, SEQ_IN_INDEX AS seq, COLUMN_NAME AS c, SUB_PART AS sub, INDEX_TYPE AS it
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX';
    $indexes = [];
    foreach (rpos_mysql_rows($pdo, $sql, [$db]) as $r) {
        $t = $bySource[$r['t']] ?? null;
        if ($t === null) {
            continue;
        }
        $indexes[$t][$r['i']]['unique'] = $r['nu'] === '0';
        $indexes[$t][$r['i']]['type'] = (string) $r['it'];
        $indexes[$t][$r['i']]['columns'][] = (string) $r['c'];
        if ($r['sub'] !== null) {
            $warnings[] = "{$r['t']}.{$r['i']} indexes the first {$r['sub']} characters of {$r['c']}: SQLite indexes the whole column";
        }
    }
    foreach ($indexes as $t => $list) {
        foreach ($list as $iname => $ix) {
            if ($iname === 'PRIMARY') {
                $tables[$t]['primary'] = $ix['columns'];
                continue;
            }
            if (in_array(strtoupper($ix['type']), ['FULLTEXT', 'SPATIAL'], true)) {
                $warnings[] = "{$tables[$t]['source']}.$iname is a {$ix['type']} index: not created in SQLite";
                continue;
            }
            $tables[$t]['indexes'][rpos_strip_prefix($iname, $prefix)] = ['unique' => $ix['unique'], 'columns' => $ix['columns']];
        }
    }

    $sql = 'SELECT k.TABLE_NAME AS t, k.CONSTRAINT_NAME AS n, k.COLUMN_NAME AS c, k.REFERENCED_TABLE_SCHEMA AS rs,
                   k.REFERENCED_TABLE_NAME AS rt, k.REFERENCED_COLUMN_NAME AS rc, r.UPDATE_RULE AS upd, r.DELETE_RULE AS del
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION';
    foreach (rpos_mysql_rows($pdo, $sql, [$db]) as $r) {
        $t = $bySource[$r['t']] ?? null;
        if ($t === null) {
            continue;
        }
        if ($r['rs'] !== $db || !isset($bySource[$r['rt']])) {
            throw new UnexpectedValueException("foreign key {$r['n']} on {$r['t']} points outside this database's {$prefix}tables ({$r['rs']}.{$r['rt']})");
        }
        $name = rpos_strip_prefix((string) $r['n'], $prefix);
        $fk = $tables[$t]['foreign'][$name] ?? ['name' => $name, 'columns' => [], 'references' => $bySource[$r['rt']], 'ref_columns' => [], 'on_delete' => (string) $r['del'], 'on_update' => (string) $r['upd']];
        $fk['columns'][] = (string) $r['c'];
        $fk['ref_columns'][] = (string) $r['rc'];
        $tables[$t]['foreign'][$name] = $fk;
    }

    foreach ($tables as $t => $table) {
        foreach ($table['columns'] as $c => $col) {
            if ($col['auto_increment']) {
                if ($table['primary'] !== [$c] || $col['type'] !== 'int') {
                    throw new UnexpectedValueException("{$table['source']}.$c is AUTO_INCREMENT but not the table's single integer primary key: SQLite has no equivalent");
                }
                $tables[$t]['auto_increment'] = $c;
            }
        }
        if (!$table['columns']) {
            throw new UnexpectedValueException("{$table['source']} has no columns");
        }
    }

    foreach (rpos_mysql_rows($pdo, 'SELECT TRIGGER_NAME AS n, EVENT_OBJECT_TABLE AS t FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?', [$db]) as $r) {
        $warnings[] = "MySQL trigger {$r['n']} on {$r['t']} is not translated";
    }
    try {
        foreach (rpos_mysql_rows($pdo, 'SELECT CONSTRAINT_NAME AS n, CHECK_CLAUSE AS c FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?', [$db]) as $r) {
            $warnings[] = "MySQL CHECK {$r['n']} ({$r['c']}) is not translated";
        }
    } catch (PDOException $e) {
        // servers before CHECK_CONSTRAINTS existed have none
    }

    return ['db' => $db, 'server' => $server, 'tables' => $tables, 'ignored' => $ignored, 'warnings' => $warnings];
}

/** What must be equal for two databases' column to be "the same column" (display widths do not count) */
function rpos_column_signature(array $col): string
{
    unset($col['mysql'], $col['name']);
    ksort($col);

    return json_encode($col);
}

/**
 * The union of several databases' schemas: a table or column present in any of them is kept (columns new to the
 * reference go after its own); the same column, primary key, index or foreign key defined two ways is an error.
 *
 * @param list<array> $schemas from rpos_read_schema(), the reference first
 * @return array{tables: array<string, array>, notes: list<string>, present: array<string, list<string>>}
 */
function rpos_union_schemas(array $schemas): array
{
    $tables = [];
    $notes = [];
    $present = [];
    $conflicts = [];
    $allDbs = array_map(static fn (array $s): string => $s['db'], $schemas);

    foreach ($schemas as $i => $schema) {
        $db = $schema['db'];
        foreach ($schema['tables'] as $name => $table) {
            $present[$name][] = $db;
            if (!isset($tables[$name])) {
                $tables[$name] = $table;
                if ($i > 0) {
                    $notes[] = "table $name comes from $db (not in " . implode(', ', array_slice($allDbs, 0, $i)) . ')';
                }
                continue;
            }
            $merged = &$tables[$name];
            foreach ($table['columns'] as $c => $col) {
                if (!isset($merged['columns'][$c])) {
                    $merged['columns'][$c] = $col;
                    $notes[] = "column $name.$c comes from $db";
                } elseif (rpos_column_signature($merged['columns'][$c]) !== rpos_column_signature($col)) {
                    $conflicts[] = "column $name.$c: {$merged['columns'][$c]['mysql']} " . rpos_column_signature($merged['columns'][$c]) . " vs $db {$col['mysql']} " . rpos_column_signature($col);
                }
            }
            foreach (array_diff_key($merged['columns'], $table['columns']) as $c => $col) {
                $notes[] = "column $name.$c is not in $db";
            }
            if ($merged['primary'] !== $table['primary']) {
                $conflicts[] = "primary key of $name: (" . implode(',', $merged['primary']) . ") vs $db (" . implode(',', $table['primary']) . ')';
            }
            foreach (['indexes' => 'index', 'foreign' => 'foreign key'] as $key => $label) {
                foreach ($table[$key] as $n => $def) {
                    if (!isset($merged[$key][$n])) {
                        $merged[$key][$n] = $def;
                        $notes[] = "$label $name.$n comes from $db";
                    } elseif (json_encode($merged[$key][$n]) !== json_encode($def)) {
                        $conflicts[] = "$label $name.$n: " . json_encode($merged[$key][$n]) . " vs $db " . json_encode($def);
                    }
                }
                foreach (array_diff_key($merged[$key], $table[$key]) as $n => $def) {
                    $notes[] = "$label $name.$n is not in $db";
                }
            }
            unset($merged);
        }
    }
    foreach ($tables as $name => $table) {
        $missing = array_diff($allDbs, $present[$name]);
        if ($missing && count($schemas) > 1) {
            $notes[] = "table $name is not in " . implode(', ', $missing);
        }
    }
    if ($conflicts) {
        throw new UnexpectedValueException("the databases define these differently (the owner decides which one is right):\n  " . implode("\n  ", $conflicts));
    }

    return ['tables' => $tables, 'notes' => array_values(array_unique($notes)), 'present' => $present];
}

/** Table names, every table after the tables its foreign keys point to (self-references aside), ties A-Z */
function rpos_order_tables(array $tables): array
{
    $deps = [];
    foreach ($tables as $name => $table) {
        $deps[$name] = [];
        foreach ($table['foreign'] as $fk) {
            if (!isset($tables[$fk['references']])) {
                throw new UnexpectedValueException("foreign key $name.{$fk['name']} points to a missing table {$fk['references']}");
            }
            if ($fk['references'] !== $name) {
                $deps[$name][$fk['references']] = true;
            }
        }
    }
    $order = [];
    $done = [];
    while (count($order) < count($tables)) {
        $ready = [];
        foreach ($deps as $name => $needs) {
            if (!isset($done[$name]) && !array_diff_key($needs, $done)) {
                $ready[] = $name;
            }
        }
        if (!$ready) {
            throw new UnexpectedValueException('these tables\' foreign keys form a cycle: ' . implode(', ', array_diff(array_keys($tables), $order)));
        }
        sort($ready, SORT_STRING);
        $order[] = $ready[0];
        $done[$ready[0]] = true;
    }

    return $order;
}

/** SQLite can only point a foreign key at a primary key or a unique index on exactly those columns */
function rpos_parent_key_is_unique(array $parent, array $refColumns): bool
{
    $want = $refColumns;
    sort($want);
    $keys = [$parent['primary']];
    foreach ($parent['indexes'] as $ix) {
        if ($ix['unique']) {
            $keys[] = $ix['columns'];
        }
    }
    foreach ($keys as $cols) {
        sort($cols);
        if ($cols === $want) {
            return true;
        }
    }

    return false;
}

/**
 * Marks each foreign key 'sqlite' (a FOREIGN KEY clause) or 'trigger': MySQL (InnoDB) allows a key that points at
 * a non-unique column, SQLite does not, so those are enforced by triggers with InnoDB's RESTRICT behaviour.
 */
function rpos_classify_foreign_keys(array $tables): array
{
    foreach ($tables as $name => $table) {
        foreach ($table['foreign'] as $n => $fk) {
            $unique = rpos_parent_key_is_unique($tables[$fk['references']], $fk['ref_columns']);
            if (!$unique) {
                foreach (['on_delete', 'on_update'] as $rule) {
                    if (!in_array($fk[$rule], ['RESTRICT', 'NO ACTION'], true)) {
                        throw new UnexpectedValueException("foreign key $name.$n points at non-unique columns with " . strtoupper(str_replace('_', ' ', $rule)) . " {$fk[$rule]}: no faithful SQLite translation");
                    }
                }
            }
            $tables[$name]['foreign'][$n]['enforced'] = $unique ? 'sqlite' : 'trigger';
        }
    }

    return $tables;
}

/* ---------------------------------------------------------------- writing the SQL and the map */

function rpos_column_comment(array $col): string
{
    $c = $col['mysql'];
    if ($col['type'] === 'decimal') {
        $c .= $col['scale'] > 0 ? ': value x ' . '1' . str_repeat('0', $col['scale']) : ': whole number';
    }
    if ($col['auto_increment']) {
        $c .= ' auto_increment';
    }
    if ($col['on_update_now']) {
        $c .= ', on update current_timestamp(): trigger below';
    }

    return $c;
}

function rpos_column_sql(array $col, bool $inlinePrimary): string
{
    $sql = rpos_qi($col['name']) . ' ' . $col['sqlite'] . (!empty($col['nocase']) ? ' COLLATE NOCASE' : '');
    if ($inlinePrimary) {
        $sql .= ' NOT NULL PRIMARY KEY' . ($col['auto_increment'] ? ' AUTOINCREMENT' : '');
    } elseif (!$col['nullable']) {
        $sql .= ' NOT NULL';
    }
    if ($col['default'] !== null) {
        $sql .= ' DEFAULT ' . $col['default'];
    }
    if (isset($col['enum'])) {
        $sql .= ' CHECK (' . rpos_qi($col['name']) . ' IN (' . implode(', ', array_map('rpos_qs', $col['enum'])) . '))';
    }

    return $sql;
}

function rpos_cols_sql(array $cols): string
{
    return implode(', ', array_map('rpos_qi', $cols));
}

/** WHERE parts "<a>.x = <b>.y AND ..." */
function rpos_match_sql(array $left, string $leftAlias, array $right, string $rightAlias): string
{
    $parts = [];
    foreach ($left as $i => $c) {
        $parts[] = ($leftAlias === '' ? '' : $leftAlias . '.') . rpos_qi($c) . ' = ' . $rightAlias . '.' . rpos_qi($right[$i]);
    }

    return implode(' AND ', $parts);
}

/** The four triggers that enforce a foreign key whose parent columns are not unique (InnoDB RESTRICT) */
function rpos_fk_trigger_sql(string $child, array $fk): string
{
    $name = $fk['name'];
    $parent = $fk['references'];
    $raise = "BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: $name'); END;";
    $notNull = implode(' AND ', array_map(static fn (string $c): string => 'NEW.' . rpos_qi($c) . ' IS NOT NULL', $fk['columns']));
    $parentHas = 'SELECT 1 FROM ' . rpos_qi($parent) . ' WHERE ' . rpos_match_sql($fk['ref_columns'], '', $fk['columns'], 'NEW');
    $childHas = 'SELECT 1 FROM ' . rpos_qi($child) . ' WHERE ' . rpos_match_sql($fk['columns'], '', $fk['ref_columns'], 'OLD');
    $changed = implode(' OR ', array_map(static fn (string $c): string => 'NEW.' . rpos_qi($c) . ' IS NOT OLD.' . rpos_qi($c), $fk['ref_columns']));

    return implode("\n", [
        'CREATE TRIGGER ' . rpos_qi($name . '__insert') . ' BEFORE INSERT ON ' . rpos_qi($child) . " FOR EACH ROW\n    WHEN $notNull AND NOT EXISTS ($parentHas)\n    $raise",
        'CREATE TRIGGER ' . rpos_qi($name . '__update') . ' BEFORE UPDATE OF ' . rpos_cols_sql($fk['columns']) . ' ON ' . rpos_qi($child) . " FOR EACH ROW\n    WHEN $notNull AND NOT EXISTS ($parentHas)\n    $raise",
        'CREATE TRIGGER ' . rpos_qi($name . '__parent_delete') . ' BEFORE DELETE ON ' . rpos_qi($parent) . " FOR EACH ROW\n    WHEN EXISTS ($childHas)\n    $raise",
        'CREATE TRIGGER ' . rpos_qi($name . '__parent_update') . ' BEFORE UPDATE OF ' . rpos_cols_sql($fk['ref_columns']) . ' ON ' . rpos_qi($parent) . " FOR EACH ROW\n    WHEN ($changed) AND EXISTS ($childHas)\n    $raise",
    ]);
}

/** MySQL's ON UPDATE current_timestamp(): set when another column changed and this one was not set */
function rpos_on_update_trigger_sql(array $table, string $column): string
{
    $others = [];
    foreach ($table['columns'] as $c => $col) {
        if (!$col['on_update_now']) {
            $others[] = 'NEW.' . rpos_qi($c) . ' IS NOT OLD.' . rpos_qi($c);
        }
    }

    return 'CREATE TRIGGER ' . rpos_qi($table['name'] . '__' . $column . '__on_update') . ' AFTER UPDATE ON ' . rpos_qi($table['name']) . " FOR EACH ROW\n"
        . '    WHEN NEW.' . rpos_qi($column) . ' IS OLD.' . rpos_qi($column) . ' AND (' . implode(' OR ', $others) . ")\n"
        . '    BEGIN UPDATE ' . rpos_qi($table['name']) . ' SET ' . rpos_qi($column) . ' = CURRENT_TIMESTAMP WHERE rowid = NEW.rowid; END;';
}

/** "3 shop databases": how many the schema was read from (their names stay out of the files) */
function rpos_databases_text(array $dbs): string
{
    return count($dbs) === 1 ? 'one shop database' : count($dbs) . ' shop databases';
}

/** migrations/0001_schema.sql */
function rpos_render_sql(array $tables, array $order, array $meta): string
{
    $strict = $meta['strict'] ? ' STRICT' : '';
    $out = [];
    $out[] = '-- radiance-pos migration 0001: a shop\'s tables, in SQLite.';
    $out[] = '-- Generated by tools/schema-from-mysql.php from ' . rpos_databases_text($meta['dbs']) . ' (' . $meta['server'] . '), their table prefix removed.';
    $out[] = '-- Do not edit: regenerate. core/schema_map.php is written with it.';
    $out[] = '--';
    $out[] = '-- Every connection first sets: PRAGMA journal_mode = WAL; PRAGMA synchronous = FULL; PRAGMA busy_timeout = 5000;';
    $out[] = '--   PRAGMA foreign_keys = ON; PRAGMA wal_autocheckpoint = 1000;';
    $out[] = '-- Types: MySQL integers -> INTEGER. DECIMAL(p,s) -> INTEGER holding the value x 10^s exactly (money s=2: centavos;';
    $out[] = '--   quantities s=3: thousandths; percents s=4; scales in core/schema_map.php). FLOAT/DOUBLE -> REAL.';
    $out[] = '--   CHAR/VARCHAR/TEXT/ENUM/SET -> TEXT (ENUM with a CHECK of its values). DATE/DATETIME/TIMESTAMP/TIME -> TEXT as MySQL';
    $out[] = '--   writes them (\'YYYY-MM-DD HH:MM:SS\', zero dates kept as they are). BLOB -> BLOB.';
    if ($meta['strict']) {
        $out[] = '-- Tables are STRICT: a value of the wrong type (e.g. 12.5 in a centavo column) is refused, never converted.';
    }
    $out[] = '-- DEFAULT CURRENT_TIMESTAMP is UTC in SQLite (MySQL used its server\'s time zone): write times explicitly.';
    $out[] = '-- Foreign keys are the source database\'s own, with its ON DELETE / ON UPDATE rules. One that points at a non-unique column';
    $out[] = '--   (allowed by InnoDB, not by SQLite) is enforced by triggers instead, with InnoDB\'s RESTRICT behaviour.';
    $out[] = '';
    $out[] = '-- Applied migrations (radiance-pos\'s own; "migrations" below is the source database\'s own table)';
    $out[] = 'CREATE TABLE "rpos_migrations" (';
    $out[] = '    "version" INTEGER PRIMARY KEY,';
    $out[] = '    "name" TEXT NOT NULL,';
    $out[] = '    "applied_at" TEXT NOT NULL  -- UTC, YYYY-MM-DD HH:MM:SS';
    $out[] = ')' . $strict . ';';

    foreach ($order as $name) {
        $table = $tables[$name];
        $out[] = '';
        $out[] = "-- $name";
        if (!$table['primary']) {
            $out[] = '-- (no primary key in the source)';
        }
        foreach ($table['foreign'] as $fk) {
            if ($fk['enforced'] === 'trigger') {
                $out[] = "-- FOREIGN KEY {$fk['name']} (" . implode(', ', $fk['columns']) . ") REFERENCES {$fk['references']} (" . implode(', ', $fk['ref_columns']) . ") ON DELETE {$fk['on_delete']} ON UPDATE {$fk['on_update']}:";
                $out[] = "--   {$fk['references']}." . implode(', ', $fk['ref_columns']) . ' is not unique, so triggers below enforce it.';
            }
        }
        $inline = count($table['primary']) === 1 && $table['columns'][$table['primary'][0]]['sqlite'] === 'INTEGER' ? $table['primary'][0] : null;
        $items = [];
        foreach ($table['columns'] as $c => $col) {
            $items[] = [rpos_column_sql($col, $c === $inline), rpos_column_comment($col)];
        }
        if ($table['primary'] && $inline === null) {
            $items[] = ['PRIMARY KEY (' . rpos_cols_sql($table['primary']) . ')', null];
        }
        foreach ($table['foreign'] as $fk) {
            if ($fk['enforced'] === 'sqlite') {
                $items[] = ['CONSTRAINT ' . rpos_qi($fk['name']) . ' FOREIGN KEY (' . rpos_cols_sql($fk['columns']) . ') REFERENCES ' . rpos_qi($fk['references'])
                    . ' (' . rpos_cols_sql($fk['ref_columns']) . ") ON DELETE {$fk['on_delete']} ON UPDATE {$fk['on_update']}", null];
            }
        }
        $out[] = 'CREATE TABLE ' . rpos_qi($name) . ' (';
        $last = count($items) - 1;
        foreach ($items as $i => [$sql, $comment]) {
            $line = '    ' . $sql . ($i < $last ? ',' : '');
            $out[] = $comment === null ? $line : str_pad($line, 60) . '  -- ' . $comment;
        }
        $out[] = ')' . $strict . ';';
        foreach ($table['indexes'] as $iname => $ix) {
            $out[] = 'CREATE ' . ($ix['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . rpos_qi($name . '__' . $iname) . ' ON ' . rpos_qi($name) . ' (' . rpos_cols_sql($ix['columns']) . ');';
        }
        foreach ($table['columns'] as $c => $col) {
            if ($col['on_update_now']) {
                $out[] = rpos_on_update_trigger_sql($table, $c);
            }
        }
        foreach ($table['foreign'] as $fk) {
            if ($fk['enforced'] === 'trigger') {
                $out[] = rpos_fk_trigger_sql($name, $fk);
            }
        }
    }

    return implode("\n", $out) . "\n";
}

/** A short PHP literal: scalars, lists and small arrays on one line */
function rpos_php_literal(mixed $v): string
{
    if (is_array($v)) {
        if ($v === []) {
            return '[]';
        }
        $parts = [];
        $list = array_is_list($v);
        foreach ($v as $k => $item) {
            $parts[] = ($list ? '' : var_export($k, true) . ' => ') . rpos_php_literal($item);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    return $v === null ? 'null' : var_export($v, true);
}

/** core/schema_map.php */
function rpos_render_map(array $tables, array $order, array $meta): string
{
    $out = [];
    $out[] = '<?php';
    $out[] = '/*';
    $out[] = ' * A shop\'s SQLite tables (no prefix), in foreign-key order: generated by tools/schema-from-mysql.php with';
    $out[] = ' * migrations/0001_schema.sql from ' . rpos_databases_text($meta['dbs']) . '. Do not edit: regenerate.';
    $out[] = ' *';
    $out[] = ' * columns: type int|decimal|text|datetime|date|time|real|blob; nullable; mysql = the MySQL column type.';
    $out[] = ' *   decimal: the INTEGER holds value x 10^scale exactly (scale 2: centavos, 3: thousandths, 4: ten-thousandths);';
    $out[] = ' *   precision = MySQL\'s total digits. enum: the allowed values (a CHECK in SQLite).';
    $out[] = ' * primary: the primary key ([] = none in the source). auto_increment: the AUTOINCREMENT column or null.';
    $out[] = ' * foreign: the source\'s foreign keys; enforced sqlite = a FOREIGN KEY clause, trigger = triggers (non-unique parent).';
    $out[] = ' */';
    $out[] = 'return [';
    foreach ($order as $name) {
        $table = $tables[$name];
        $out[] = '    ' . var_export($name, true) . ' => [';
        $out[] = "        'columns' => [";
        foreach ($table['columns'] as $c => $col) {
            $entry = ['type' => $col['type']];
            if ($col['type'] === 'decimal') {
                $entry['scale'] = $col['scale'];
                $entry['precision'] = $col['precision'];
            }
            $entry['nullable'] = $col['nullable'];
            foreach (['enum', 'set', 'unsigned'] as $k) {
                if (isset($col[$k])) {
                    $entry[$k] = $col[$k];
                }
            }
            if (!empty($col['nocase'])) {
                $entry['nocase'] = true;
            }
            $entry['mysql'] = $col['mysql'];
            $out[] = '            ' . var_export($c, true) . ' => ' . rpos_php_literal($entry) . ',';
        }
        $out[] = '        ],';
        $out[] = "        'primary' => " . rpos_php_literal($table['primary']) . ',';
        $out[] = "        'auto_increment' => " . rpos_php_literal($table['auto_increment']) . ',';
        if (!$table['foreign']) {
            $out[] = "        'foreign' => [],";
        } else {
            $out[] = "        'foreign' => [";
            foreach ($table['foreign'] as $fk) {
                $out[] = '            ' . rpos_php_literal([
                    'name' => $fk['name'], 'columns' => $fk['columns'], 'references' => $fk['references'], 'ref_columns' => $fk['ref_columns'],
                    'on_delete' => $fk['on_delete'], 'on_update' => $fk['on_update'], 'enforced' => $fk['enforced'],
                ]) . ',';
            }
            $out[] = '        ],';
        }
        $out[] = '    ],';
    }
    $out[] = '];';

    return implode("\n", $out) . "\n";
}

/** Writes through a temporary file, so a reader never sees half a file */
function rpos_write_file(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("cannot create $dir");
    }
    $tmp = $path . '.tmp' . getmypid();
    if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("cannot write $path");
    }
}

/**
 * Reads, unions, orders and classifies: everything both outputs need.
 *
 * @return array{tables: array, order: list<string>, notes: list<string>, warnings: list<string>, ignored: list<string>, server: string, present: array}
 */
function rpos_build_schema(PDO $pdo, array $dbs, string $prefix): array
{
    $schemas = [];
    $warnings = [];
    $ignored = [];
    foreach ($dbs as $db) {
        $s = rpos_read_schema($pdo, $db, $prefix);
        $schemas[] = $s;
        foreach ($s['warnings'] as $w) {
            $warnings[] = "$db: $w";
        }
        foreach ($s['ignored'] as $w) {
            $ignored[] = "$db: $w";
        }
    }
    $union = rpos_union_schemas($schemas);
    $tables = rpos_classify_foreign_keys($union['tables']);

    return [
        'tables' => $tables,
        'order' => rpos_order_tables($tables),
        'notes' => $union['notes'],
        'warnings' => array_values(array_unique($warnings)),
        'ignored' => $ignored,
        'server' => $schemas[0]['server'],
        'present' => $union['present'],
    ];
}

function rpos_schema_usage(): string
{
    return "usage: php tools/schema-from-mysql.php (--socket PATH | --host HOST[:PORT] [--port N]) [--user U] [--password P]\n"
        . "         --db DB[,DB2...] [--prefix PREFIX] [--out-sql FILE] [--out-map FILE] [--no-strict]\n";
}

function rpos_schema_main(array $argv): int
{
    try {
        $o = rpos_cli_options($argv, ['socket', 'host', 'port', 'user', 'password', 'db', 'prefix', 'out-sql', 'out-map'], ['no-strict', 'help']);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n" . rpos_schema_usage());

        return 2;
    }
    if (isset($o['help'])) {
        echo rpos_schema_usage();

        return 0;
    }
    $dbs = rpos_opt_list($o, 'db');
    if (!$dbs) {
        fwrite(STDERR, "--db is required\n" . rpos_schema_usage());

        return 2;
    }
    $root = dirname(__DIR__);
    $prefix = rpos_opt($o, 'prefix');
    $outSql = rpos_opt($o, 'out-sql', $root . '/migrations/0001_schema.sql');
    $outMap = rpos_opt($o, 'out-map', $root . '/core/schema_map.php');

    try {
        $pdo = rpos_mysql_connect(['socket' => rpos_opt($o, 'socket'), 'host' => rpos_opt($o, 'host'), 'port' => rpos_opt($o, 'port'), 'user' => rpos_opt($o, 'user'), 'password' => rpos_opt($o, 'password')]);
        // no --prefix: every database's own, and they must agree (one schema, one prefix)
        if ($prefix === null) {
            $found = array_unique(array_map(static fn (string $db): string => rpos_detect_prefix($pdo, $db), $dbs));
            if (count($found) > 1) {
                throw new DomainException('the databases use different table prefixes (' . implode(', ', array_map(static fn (string $p): string => '"' . $p . '"', $found)) . '): give --prefix');
            }
            $prefix = reset($found);
        }
        $s = rpos_build_schema($pdo, $dbs, $prefix);
        $meta = ['dbs' => $dbs, 'server' => $s['server'], 'prefix' => $prefix, 'strict' => !isset($o['no-strict'])];
        rpos_write_file($outSql, rpos_render_sql($s['tables'], $s['order'], $meta));
        rpos_write_file($outMap, rpos_render_map($s['tables'], $s['order'], $meta));
    } catch (Throwable $e) {
        fwrite(STDERR, 'schema-from-mysql: ' . $e->getMessage() . "\n");

        return $e instanceof PDOException ? 3 : 2;
    }

    $tables = $s['tables'];
    $list = static function (callable $pick) use ($tables, $s): array {
        $found = [];
        foreach ($s['order'] as $name) {
            foreach ($tables[$name]['columns'] as $c => $col) {
                if ($pick($col)) {
                    $found[] = "$name.$c ({$col['mysql']})";
                }
            }
        }

        return $found;
    };
    $scales = [];
    foreach ($list(static fn (array $c): bool => $c['type'] === 'decimal') as $item) {
        preg_match('/decimal\((\d+),(\d+)\)/', $item, $m);
        $scales[$m[2]] = ($scales[$m[2]] ?? 0) + 1;
    }
    ksort($scales);
    $noPk = array_values(array_filter($s['order'], static fn (string $t): bool => $tables[$t]['primary'] === []));
    $triggerFks = [];
    $fkCount = 0;
    foreach ($s['order'] as $name) {
        foreach ($tables[$name]['foreign'] as $fk) {
            $fkCount++;
            if ($fk['enforced'] === 'trigger') {
                $triggerFks[] = "$name.{$fk['name']} (" . implode(',', $fk['columns']) . ") -> {$fk['references']}(" . implode(',', $fk['ref_columns']) . ')';
            }
        }
    }
    $p = static function (string $label, array $items): void {
        echo str_pad($label, 22) . ($items ? implode(', ', $items) : '-') . "\n";
    };
    echo 'schema-from-mysql: ' . implode(', ', $dbs) . " on {$s['server']}, prefix $prefix\n";
    echo "  wrote $outSql\n  wrote $outMap\n";
    $p('tables', [count($tables) . ' (+ rpos_migrations), in foreign-key order']);
    $p('foreign keys', [(string) $fkCount]);
    $p('DECIMAL by scale', array_map(static fn ($k, $v): string => "s=$k: $v columns", array_keys($scales), $scales));
    $p('FLOAT/DOUBLE (REAL)', $list(static fn (array $c): bool => $c['type'] === 'real'));
    $p('ENUM (CHECK)', $list(static fn (array $c): bool => isset($c['enum'])));
    $p('SET', $list(static fn (array $c): bool => isset($c['set'])));
    $p('BLOB', $list(static fn (array $c): bool => $c['type'] === 'blob'));
    $p('ON UPDATE (trigger)', $list(static fn (array $c): bool => $c['on_update_now']));
    $p('no primary key', $noPk);
    $p('FK by trigger', $triggerFks);
    $p('union notes', $s['notes']);
    $p('warnings', $s['warnings']);
    $p('ignored', $s['ignored']);

    return 0;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_schema_main($_SERVER['argv']));
}

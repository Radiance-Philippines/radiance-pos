<?php
/**
 * radiance-pos's database access (replaces Trongate's modules/db/Db.php; the autoloader finds this one).
 *
 * Why a fork (VENDOR.md): Trongate's Db has no transactions, runs a SHOW TABLES before every call, and builds
 * INSERT column lists straight from array keys. Here:
 * - tables are written {sales}, {items}, ... and get the shop's prefix (DB_PREFIX, 'ospos_' while old OSPOS
 *   shares the database), so the code never names ospos_;
 * - every value is a bound parameter; column names in insert()/update() must be real columns of the table
 *   (checked against SHOW COLUMNS once per table per request), so a posted array can never pick columns;
 * - transaction() wraps money and stock writes; rows to change are read with SELECT ... FOR UPDATE inside it;
 * - one persistent connection per PHP worker: Hostinger caps new MySQL connections per second per account.
 */
class Db
{
    /** @var array<string, PDO> */
    private static array $connections = [];
    /** @var array<string, array<int, string>> */
    private static array $columns = [];

    private string $group;

    public function __construct(?string $module_name = null, ?string $db_group = null)
    {
        $this->group = $db_group ?? 'default';
    }

    public function pdo(): PDO
    {
        if (!isset(self::$connections[$this->group])) {
            $config = $GLOBALS['databases'][$this->group] ?? null;
            if (!is_array($config) || empty($config['database'])) {
                throw new RuntimeException('radiance-pos: no database settings for "' . $this->group . '"');
            }
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'] ?? '3306', $config['database']);
            self::$connections[$this->group] = new PDO($dsn, $config['user'], $config['password'], [
                PDO::ATTR_PERSISTENT => true,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }

        return self::$connections[$this->group];
    }

    /** `ospos_sales` for "sales": the shop's prefix, quoted */
    public static function table(string $name): string
    {
        if (!preg_match('/^[a-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('radiance-pos: bad table name ' . $name);
        }

        return '`' . DB_PREFIX . $name . '`';
    }

    /** SQL with {table} names resolved */
    public static function sql(string $sql): string
    {
        return preg_replace_callback('/\{([a-z0-9_]+)\}/', static fn (array $m): string => self::table($m[1]), $sql);
    }

    /** @return array<int, array<string, mixed>> */
    public function select(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function row(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** Rows changed */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** Insert one row; returns the new auto-increment id (0 when the table has none) */
    public function insert(string $table, array $row): int
    {
        $this->check_columns($table, array_keys($row));
        $columns = array_keys($row);
        $sql = 'INSERT INTO ' . self::table($table) . ' (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)) . ')';
        $this->run_raw($sql, $row);

        return (int) $this->pdo()->lastInsertId();
    }

    /** Update the rows matching $where (SQL with :named parameters); returns rows changed */
    public function update(string $table, array $row, string $where, array $where_params = []): int
    {
        if ($row === []) {
            return 0;
        }
        if (trim($where) === '') {
            throw new InvalidArgumentException('radiance-pos: update without a WHERE');
        }
        $this->check_columns($table, array_keys($row));
        $set = [];
        $params = $where_params;
        foreach ($row as $column => $value) {
            $set[] = '`' . $column . '` = :set_' . $column;
            $params['set_' . $column] = $value;
        }

        return $this->run_raw('UPDATE ' . self::table($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . self::sql($where), $params)->rowCount();
    }

    /**
     * Run $work inside one transaction: all of it is saved, or none of it. Nested calls join the outer
     * transaction. $work receives this Db and returns its result.
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            return $work($this);
        }
        $pdo->beginTransaction();
        try {
            $result = $work($this);
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<int, string> $columns */
    private function check_columns(string $table, array $columns): void
    {
        if (!isset(self::$columns[$table])) {
            self::$columns[$table] = array_column($this->run_raw('SHOW COLUMNS FROM ' . self::table($table), [])->fetchAll(), 'Field');
        }
        foreach ($columns as $column) {
            if (!is_string($column) || !in_array($column, self::$columns[$table], true)) {
                throw new InvalidArgumentException('radiance-pos: ' . $table . ' has no column ' . (is_string($column) ? $column : '#' . $column));
            }
        }
    }

    private function run(string $sql, array $params): PDOStatement
    {
        return $this->run_raw(self::sql($sql), $params);
    }

    private function run_raw(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $name => $value) {
            $key = is_int($name) ? $name + 1 : ':' . ltrim((string) $name, ':');
            $type = is_int($value) ? PDO::PARAM_INT : (is_bool($value) ? PDO::PARAM_BOOL : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
            $statement->bindValue($key, $value, $type);
        }
        $statement->execute();

        return $statement;
    }
}

<?php
/**
 * radiance-pos's database access (replaces Trongate's modules/db/Db.php; the autoloader finds this one).
 *
 * Each shop is one SQLite file (DECISIONS.md: SQLite), opened with the owner's settings on every connection:
 * journal_mode = WAL, synchronous = FULL, busy_timeout = 5000, foreign_keys = ON, wal_autocheckpoint = 1000.
 * MySQL remains only for a shop not yet copied over (DB_DRIVER=mysql) and as the source of tools/import-mysql.php.
 *
 * Why a fork (VENDOR.md): Trongate's Db has no transactions, runs a SHOW TABLES before every call, and builds
 * INSERT column lists straight from array keys. Here:
 * - tables are written {sales}, {items}, ... and resolved by Db::sql() (a shop's SQLite file has no prefix);
 * - every value is a bound parameter; column names in insert()/update() must be real columns of the table
 *   (checked once per table per request), so a posted array can never pick columns;
 * - transaction() takes the write lock first (SQLite BEGIN IMMEDIATE), so a sale never fails half-way on a lock
 *   upgrade; in_batches() is the only way bulk writes are done: about 200 rows per commit, then a short pause, so
 *   a cashier's sale never waits behind an import (measured: 4.2-4.8 s without the pause, 60 ms with it);
 * - money columns hold whole centavos (INTEGER) and quantities thousandths: core/ does the arithmetic on integers;
 * - memo() keeps a read for the request until anything is written through the connection (#330: grants, wallets,
 *   app_config switches were read up to 14 times a page).
 */
class Db
{
    /** The owner's SQLite settings, applied to every connection, in this order */
    public const SQLITE_PRAGMAS = [
        'journal_mode = WAL',
        'synchronous = FULL',
        'busy_timeout = 5000',
        'foreign_keys = ON',
        'wal_autocheckpoint = 1000',
    ];

    /** SQLITE_MMAP_MB's largest value (SQLite's own build caps mmap_size at 2 GB) */
    public const MMAP_MAX_MB = 2047;

    /** Bulk writes: rows per transaction, then a pause (ms) that lets a waiting cashier in */
    public const BATCH_ROWS = 200;
    public const BATCH_PAUSE_MS = 20;

    /** @var array<string, PDO> */
    private static array $connections = [];
    /** @var array<string, int> open transaction depth per connection */
    private static array $depth = [];
    /** @var array<string, array<int, string>> */
    private static array $columns = [];
    /** @var array<string, int> per connection: the statements this request that may have written (memo()) */
    private static array $writes = [];
    /** @var array<string, array<string, array{0: int, 1: mixed}>> per connection: memo()'s answers, each with $writes when read */
    private static array $memos = [];

    private string $group;

    public function __construct(?string $module_name = null, ?string $db_group = null)
    {
        $this->group = $db_group ?? 'default';
    }

    /** A connection to an explicit settings array (tests, tools); kept for the request like the shop's own */
    public static function connect(string $group, array $config): self
    {
        $GLOBALS['databases'][$group] = $config;
        unset(self::$connections[$group], self::$depth[$group], self::$memos[$group], self::$writes[$group]);

        return new self(null, $group);
    }

    /**
     * A connection connect() made, closed: its PDO dropped (SQLite's file, -wal and -shm handles go with it). Tests remove
     * their shop files with it; without it a full run held every file open and ran out of handles (ulimit -n 1024)
     */
    public static function disconnect(string $group): void
    {
        unset(self::$connections[$group], self::$depth[$group], self::$columns[$group], self::$memos[$group], self::$writes[$group], $GLOBALS['databases'][$group]);
    }

    /**
     * $read($db)'s answer, kept for this request on this connection (#330 LOW-7: a page asked the same grant, the wallets
     * and the same app_config key up to 14 times): asked again, the kept answer, until anything is written through this
     * connection (every statement but a SELECT, and a transaction's begin, commit or roll-back), so a write in the same
     * request is always seen by the next read. Inside a transaction it is read every time (a number another cashier just
     * took must be seen). A write made around this class (on pdo() itself) must call forget().
     * @template T
     * @param callable(self): T $read
     * @return T
     */
    public function memo(string $key, callable $read): mixed
    {
        if ((self::$depth[$this->group] ?? 0) > 0 || $this->pdo()->inTransaction()) {
            return $read($this);
        }
        $writes = self::$writes[$this->group] ?? 0;
        $kept = self::$memos[$this->group][$key] ?? null;
        if ($kept !== null && $kept[0] === $writes) {
            return $kept[1];
        }
        $value = $read($this);
        self::$memos[$this->group][$key] = [$writes, $value];

        return $value;
    }

    /** memo() on $db when it is a Db, else $read($db) as it is (another store's object, a test's) */
    public static function kept(object $db, string $key, callable $read): mixed
    {
        return $db instanceof self ? $db->memo($key, $read) : $read($db);
    }

    /** Every memo() answer of this connection forgotten: after a write made on pdo() itself */
    public function forget(): void
    {
        self::$writes[$this->group] = (self::$writes[$this->group] ?? 0) + 1;
        unset(self::$memos[$this->group]);
    }

    public function driver(): string
    {
        return $this->config()['driver'] ?? 'sqlite';
    }

    public function pdo(): PDO
    {
        if (!isset(self::$connections[$this->group])) {
            $config = $this->config();
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];
            if (($config['driver'] ?? 'sqlite') === 'mysql') {
                $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'] ?? '3306', $config['database']);
                // Hostinger caps NEW MySQL connections per second: one persistent connection per PHP worker
                $pdo = new PDO($dsn, $config['user'], $config['password'], $options + [PDO::ATTR_PERSISTENT => true, PDO::ATTR_EMULATE_PREPARES => false]);
            } else {
                $path = (string) ($config['path'] ?? '');
                if ($path === '' || (!is_file($path) && empty($config['create']))) {
                    throw new RuntimeException('radiance-pos: no database file for "' . $this->group . '"' . ($path !== '' ? ' at ' . $path : ''));
                }
                // opening a SQLite file costs ~0.06 ms on the host: no persistent connections
                if (!empty($config['readonly'])) {
                    // a reader that never writes (the live stream, modules/events): it can never take the write lock
                    $pdo = new PDO('sqlite:' . $path, null, null, $options + [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
                    $pdo->exec('PRAGMA busy_timeout = 5000');
                    $pdo->exec('PRAGMA query_only = ON');
                } else {
                    $pdo = new PDO('sqlite:' . $path, null, null, $options);
                    foreach (self::SQLITE_PRAGMAS as $pragma) {
                        $pdo->exec('PRAGMA ' . $pragma);
                    }
                    // the shop's own choice (#117, its .env SQLITE_MMAP_MB): off unless set to a sensible size
                    $mmap = self::mmap_bytes($config['mmap_mb'] ?? null);
                    if ($mmap > 0) {
                        $pdo->exec('PRAGMA mmap_size = ' . $mmap);
                    }
                }
            }
            self::$connections[$this->group] = $pdo;
            self::$depth[$this->group] = 0;
        }

        return self::$connections[$this->group];
    }

    /**
     * SQLITE_MMAP_MB as bytes for PRAGMA mmap_size (#117): a whole number of MB from 1 to MMAP_MAX_MB; anything else
     * (unset, empty, 0, negative, a fraction, text, too large) is 0: memory-mapped reads stay off, as they always were.
     * SQLite reads only the main file through the map (the WAL is read as before) and, if the system refuses the map
     * (a virtual-memory limit), reads the file the ordinary way: the setting can only change speed, never the data.
     */
    public static function mmap_bytes(mixed $mb): int
    {
        if (is_int($mb)) {
            $mb = (string) $mb;
        }
        if (!is_string($mb) || !preg_match('/^[0-9]{1,4}$/', trim($mb))) {
            return 0;
        }
        $mb = (int) trim($mb);

        return $mb >= 1 && $mb <= self::MMAP_MAX_MB ? $mb * 1048576 : 0;
    }

    /** `sales` for "sales" (a SQLite shop file has no prefix; DB_PREFIX only for a shop still on MySQL) */
    public static function table(string $name): string
    {
        if (!preg_match('/^[a-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('radiance-pos: bad table name ' . $name);
        }

        return '`' . (defined('DB_PREFIX') ? DB_PREFIX : '') . $name . '`';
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

    /**
     * Insert one row; returns the new row id (0 when the table has none). While the shop's sync with its paired devices
     * is on (radiance-pos-apps#6, core/Sync/Ids), a synced table's AUTOINCREMENT id is given in the same statement, below
     * the devices' blocks; otherwise the INSERT is SQLite's own, as always.
     */
    public function insert(string $table, array $row): int
    {
        $this->check_columns($table, array_keys($row));
        $id = $this->driver() === 'sqlite' ? \Radiance\Sync\Ids::column($this, $table, $row) : null;
        if ($id !== null) {
            unset($row[$id]);
        }
        $columns = array_keys($row);
        $values = array_map(static fn (string $c): string => ':' . $c, $columns);
        if ($id !== null) {
            $columns[] = $id;
            $values[] = \Radiance\Sync\Ids::expression($this, $table, $id);
            $row['rpos_sequence_name'] = trim(self::table($table), '`');
        }
        $sql = 'INSERT INTO ' . self::table($table) . ' (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', $values) . ')';
        $this->run_raw($sql, $row);
        $new = (int) $this->pdo()->lastInsertId();
        if ($id !== null) {
            \Radiance\Sync\Ids::remember($this, $table, $new);
        }

        return $new;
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
     * Run $work inside one transaction: all of it is saved, or none of it. The write lock is taken first (SQLite
     * BEGIN IMMEDIATE; it waits up to busy_timeout for another writer), so nothing fails half-way on a lock upgrade.
     * Nested calls join the outer transaction. $work receives this Db and returns its result.
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
        if (self::$depth[$this->group] > 0) {
            return $work($this);
        }
        $this->begin();
        self::$depth[$this->group] = 1;
        try {
            $result = $work($this);
            $this->commit();

            return $result;
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        } finally {
            self::$depth[$this->group] = 0;
        }
    }

    /**
     * Bulk writes (imports, bulk edits, sync, copies): $write($db, $row) for each row, committed every BATCH_ROWS
     * rows with a BATCH_PAUSE_MS pause between commits, so a cashier waiting for the lock gets in. Returns rows done.
     */
    public function in_batches(iterable $rows, callable $write, int $size = self::BATCH_ROWS, int $pause_ms = self::BATCH_PAUSE_MS): int
    {
        if (self::$depth[$this->group] ?? 0) {
            throw new LogicException('radiance-pos: in_batches() must not run inside a transaction');
        }
        $this->pdo();
        $done = 0;
        $open = false;
        try {
            foreach ($rows as $row) {
                if (!$open) {
                    $this->begin();
                    self::$depth[$this->group] = 1;
                    $open = true;
                }
                $write($this, $row);
                $done++;
                if ($done % $size === 0) {
                    $this->commit();
                    self::$depth[$this->group] = 0;
                    $open = false;
                    if ($pause_ms > 0) {
                        usleep($pause_ms * 1000);
                    }
                }
            }
            if ($open) {
                $this->commit();
                self::$depth[$this->group] = 0;
            }
        } catch (Throwable $e) {
            if ($open) {
                $this->rollback();
                self::$depth[$this->group] = 0;
            }
            throw $e;
        }

        return $done;
    }

    private function begin(): void
    {
        self::$writes[$this->group] = (self::$writes[$this->group] ?? 0) + 1;
        if ($this->driver() === 'mysql') {
            $this->pdo()->beginTransaction();
        } else {
            $this->pdo()->exec('BEGIN IMMEDIATE');
        }
    }

    private function commit(): void
    {
        self::$writes[$this->group] = (self::$writes[$this->group] ?? 0) + 1;
        if ($this->driver() === 'mysql') {
            $this->pdo()->commit();
        } else {
            $this->pdo()->exec('COMMIT');
        }
    }

    private function rollback(): void
    {
        self::$writes[$this->group] = (self::$writes[$this->group] ?? 0) + 1;
        try {
            if ($this->driver() === 'mysql') {
                if ($this->pdo()->inTransaction()) {
                    $this->pdo()->rollBack();
                }
            } else {
                $this->pdo()->exec('ROLLBACK');
            }
        } catch (PDOException $e) {
            // already rolled back (SQLite ends a transaction itself on some errors)
        }
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $config = $GLOBALS['databases'][$this->group] ?? null;
        if (!is_array($config)) {
            throw new RuntimeException('radiance-pos: no database settings for "' . $this->group . '"');
        }

        return $config;
    }

    /** @param array<int, string> $columns */
    private function check_columns(string $table, array $columns): void
    {
        $key = $this->group . ':' . $table;
        if (!isset(self::$columns[$key])) {
            self::$columns[$key] = $this->driver() === 'mysql'
                ? array_column($this->run_raw('SHOW COLUMNS FROM ' . self::table($table), [])->fetchAll(), 'Field')
                : array_column($this->run_raw('PRAGMA table_info(' . self::table($table) . ')', [])->fetchAll(), 'name');
        }
        foreach ($columns as $column) {
            if (!is_string($column) || !in_array($column, self::$columns[$key], true)) {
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
        // anything but a SELECT may write (memo()): INSERT, UPDATE, DELETE, a WITH ... and the schema's own statements
        if (strncasecmp(ltrim($sql), 'SELECT', 6) !== 0) {
            self::$writes[$this->group] = (self::$writes[$this->group] ?? 0) + 1;
        }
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

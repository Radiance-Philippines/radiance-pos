<?php
/**
 * What the Radiance Store bridge sends (RadOSPOS controllers/Radiance_sync.php manifest() and table(); C-077): the
 * shop's tables exactly as RadOSPOS exports them from MySQL, so Store's importer (store-loco crates/http/src/ospos.rs
 * + crates/import) reads a radiance-pos shop unchanged:
 * - tables are named with OSPOS's prefix (ospos_sales: the importer only reads entries named "_table_ospos_x.csv"),
 *   whatever the shop file calls them;
 * - a page is phpMyAdmin-style CSV: the header row first, every value quoted ("" inside), NULL bare, an empty string as
 *   nothing; a DECIMAL column (a scaled INTEGER in the shop file, core/schema_map.php) goes out as MySQL's DECIMAL text
 *   with the column's scale (1250 at scale 2 -> "12.50"), by integer arithmetic (core/Money::to_decimal), never a float;
 *   FLOAT columns as MySQL prints them;
 * - paging as RadOSPOS: a paged table is cut on its integer key column and a page always holds whole groups of it, so a
 *   composite key (sale_id, item_id, line) is never split; "until" (the manifest's high-water mark) makes the fetch a
 *   stable snapshot. Inside a key group the rows keep InnoDB's order (the rest of the primary key); a table read in one
 *   page keeps the order the shop's rows were copied in (MySQL's primary key order);
 * - password hashes (employees.password, hash_version) and the app_config credentials are never sent.
 * Reads only: on SQLite the connection is switched to query_only after the nonce is recorded, and every read runs in one
 * transaction (one consistent snapshot, as RadOSPOS's READ ONLY REPEATABLE READ transaction).
 */
final class Sync_export
{
    public const PAGE_DEFAULT = 5000;
    public const PAGE_MAX = 20000;
    public const SINGLE_PAGE_MAX = 50000;

    /** RadOSPOS application/config/config.php; the shop's app_config application_version row wins, as in OSPOS */
    public const OSPOS_APPLICATION_VERSION = '3.3.6';

    /**
     * Exportable tables => the integer column a page is cut on (null = the whole table in one page), RadOSPOS's list
     * @var array<string, string|null>
     */
    public const TABLES = [
        'app_config' => null,
        'attribute_definitions' => 'definition_id',
        'attribute_links' => null,
        'attribute_values' => null,
        'cash_up' => 'cashup_id',
        'customers' => 'person_id',
        'customers_packages' => 'package_id',
        'customers_points' => 'id',
        'dinner_tables' => null,
        'employees' => 'person_id',
        'expense_categories' => null,
        'expenses' => 'expense_id',
        'giftcards' => 'giftcard_id',
        'grants' => null,
        'inventory' => 'trans_id',
        'item_kit_items' => 'item_kit_id',
        'item_kits' => 'item_kit_id',
        'item_quantities' => 'item_id',
        'items' => 'item_id',
        'items_taxes' => 'item_id',
        'migrations' => null,
        'modules' => null,
        'people' => 'person_id',
        'permissions' => null,
        'receivings' => 'receiving_id',
        'receivings_items' => 'receiving_id',
        'sales' => 'sale_id',
        'sales_items' => 'sale_id',
        'sales_items_taxes' => 'sale_id',
        'sales_payments' => 'sale_id',
        'sales_reward_points' => 'sale_id',
        'sales_taxes' => 'sale_id',
        'stock_locations' => null,
        'suppliers' => 'person_id',
        'tax_categories' => null,
        'tax_codes' => null,
        'tax_jurisdictions' => null,
        'tax_rates' => null,
    ];

    /**
     * Columns that never leave the server: the password hashes, and radiance-pos's own column on OSPOS's employees (a
     * person's Sales register view, migrations/0030, #188), so the table goes out in OSPOS's own shape
     */
    public const REDACTED_COLUMNS = ['employees' => ['password', 'hash_version', 'register_view']];

    /** app_config rows that hold credentials */
    public const SECRET_CONFIG_KEYS = [
        'smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid',
        'gcaptcha_secret_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key',
    ];

    private Db $db;
    private bool $sqlite;
    /** @var array<string, array<string, array<string, mixed>>>|null */
    private static ?array $schema = null;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->sqlite = $db->driver() !== 'mysql';
    }

    /** The prefix tables are named with: OSPOS's (ospos_), or a MySQL shop's own DB_PREFIX */
    public static function prefix(): string
    {
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';

        return $prefix !== '' ? $prefix : 'ospos_';
    }

    /** From here on this connection cannot write (SQLite); called once the nonce is recorded */
    public function lock_read_only(): void
    {
        if ($this->sqlite) {
            $this->db->pdo()->exec('PRAGMA query_only = ON');
        }
    }

    /**
     * What there is to fetch: each exportable table with its row count and, for a paged table, the highest value of its
     * page column (RadOSPOS manifest(), the same keys in the same order)
     * @return array<string, mixed>
     */
    public function manifest(string $tenant, string $database, int $now): array
    {
        $this->begin();
        try {
            $tables = [];
            foreach (self::TABLES as $table => $key) {
                if (!$this->table_exists($table)) {
                    continue;
                }
                $entry = ['name' => self::prefix() . $table, 'key' => $key];
                if ($key !== null && in_array($key, $this->columns($table), true)) {
                    $row = $this->db->row("SELECT COUNT(*) AS n, MAX(`$key`) AS hi FROM {" . $table . '}');
                    $entry['rows'] = (int) $row['n'];
                    $entry['until'] = $row['hi'] === null ? 0 : (int) $row['hi'];
                } else {
                    $entry['key'] = null;
                    $entry['rows'] = (int) $this->db->value('SELECT COUNT(*) FROM {' . $table . '}');
                }
                $tables[] = $entry;
            }
            $schema_version = null;
            if ($this->table_exists('migrations')) {
                $version = $this->db->value('SELECT MAX(version) FROM {migrations}');
                $schema_version = $version === null ? null : (string) $version; // MySQL sends BIGINT as text
            }
            $config = $this->config(['application_version', 'company']);
        } finally {
            $this->commit();
        }

        return [
            'source' => 'ospos',
            'tenant' => $tenant,
            'database' => $database,
            'application_version' => $config['application_version'] ?? self::OSPOS_APPLICATION_VERSION,
            'schema_version' => $schema_version,
            'company' => $config['company'] ?? null,
            'server_time' => $now,
            'page_max' => self::PAGE_MAX,
            'tables' => $tables,
        ];
    }

    /**
     * One page of a table (RadOSPOS table()). $query is the request's query string (name, after, until, limit).
     * Refusals: ['status' => 404|413, 'error' => ...]. Otherwise ['status' => 200, 'table', 'next', 'done', 'lines'],
     * where lines yields the CSV lines (header first), each ending "\n", read inside one read transaction that ends
     * when the lines run out.
     * @return array<string, mixed>
     */
    public function page(array $query): array
    {
        $name = is_string($query['name'] ?? null) ? $query['name'] : '';
        $prefix = self::prefix();
        $table = strpos($name, $prefix) === 0 ? substr($name, strlen($prefix)) : $name;
        if (!array_key_exists($table, self::TABLES) || !$this->table_exists($table)) {
            return ['status' => 404, 'error' => 'unknown_table'];
        }

        $columns = $this->columns($table);
        $key = self::TABLES[$table];
        if ($key !== null && !in_array($key, $columns, true)) {
            $key = null;
        }

        $this->begin();
        try {
            if ($key === null) {
                $count = (int) $this->db->value('SELECT COUNT(*) FROM {' . $table . '}');
                if ($count > self::SINGLE_PAGE_MAX) {
                    $this->commit();

                    return ['status' => 413, 'error' => 'table_too_large'];
                }
                // InnoDB reads a whole table in primary key order; the shop file's rows were copied in that order
                $sql = 'SELECT * FROM {' . $table . '}' . ($this->sqlite ? ' ORDER BY rowid' : '');
                $params = [];
                $next = 0;
                $done = true;
            } else {
                $after = (int) ($query['after'] ?? 0);
                $until = (int) ($query['until'] ?? 0);
                $limit = min(max((int) ($query['limit'] ?? 0) ?: self::PAGE_DEFAULT, 1), self::PAGE_MAX);

                // the page ends on the value of the page column at row `limit`, taking that whole group
                $boundary = $this->db->value(
                    "SELECT `$key` FROM {" . $table . "} WHERE `$key` > :after AND `$key` <= :until ORDER BY `$key` LIMIT 1 OFFSET " . ($limit - 1),
                    ['after' => $after, 'until' => $until]
                );
                $done = $boundary === null || (int) $boundary >= $until;
                $next = $done ? $until : (int) $boundary;
                $sql = 'SELECT * FROM {' . $table . "} WHERE `$key` > :after AND `$key` <= :next ORDER BY " . $this->order($table, $key);
                $params = ['after' => $after, 'next' => $next];
            }
        } catch (Throwable $e) {
            $this->commit();
            throw $e;
        }

        $fields = array_values(array_diff($columns, self::REDACTED_COLUMNS[$table] ?? []));

        return [
            'status' => 200,
            'table' => $prefix . $table,
            'next' => $next,
            'done' => $done,
            'lines' => $this->lines($table, $fields, $sql, $params),
        ];
    }

    /** One CSV value as phpMyAdmin writes it */
    public static function csv_value(?string $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($value === '') {
            return '';
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * A value as MySQL's text protocol gives it to RadOSPOS: a DECIMAL column's scaled integer back to its exact text,
     * a FLOAT as MySQL prints it, everything else as stored
     * @param array<string, mixed>|null $column core/schema_map.php's column
     */
    public static function text(mixed $value, ?array $column): ?string
    {
        if ($value === null) {
            return null;
        }
        $type = $column['type'] ?? 'text';
        if ($type === 'decimal' && is_int($value)) {
            return \Radiance\Money::to_decimal($value, (int) $column['scale']);
        }
        if (is_float($value)) {
            return self::float_text($value);
        }

        return (string) $value;
    }

    /**
     * A FLOAT as MySQL prints it: at most 6 significant digits (FLT_DIG), no trailing zeros, an exponent only for large
     * or tiny values ("1e20"). The shop file holds the value parsed from that very text, so it prints back the same.
     */
    public static function float_text(float $value): string
    {
        $text = sprintf('%.6G', $value);
        if (preg_match('/^(-?[0-9.]+)E([+-])([0-9]+)$/', $text, $m)) {
            $mantissa = str_contains($m[1], '.') ? rtrim(rtrim($m[1], '0'), '.') : $m[1];

            return $mantissa . 'e' . ($m[2] === '-' ? '-' : '') . ltrim($m[3], '0');
        }

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** @return Generator<int, string> */
    private function lines(string $table, array $fields, string $sql, array $params): Generator
    {
        try {
            yield implode(',', array_map([self::class, 'csv_value'], $fields)) . "\n";
            $map = self::schema()[$table]['columns'] ?? [];
            $types = [];
            foreach ($fields as $field) {
                $types[$field] = $this->sqlite ? ($map[$field] ?? null) : null;
            }
            $statement = $this->db->pdo()->prepare(Db::sql($sql));
            foreach ($params as $name => $value) {
                $statement->bindValue(':' . $name, $value, PDO::PARAM_INT);
            }
            $statement->execute();
            $secret = $table === 'app_config' ? array_flip(self::SECRET_CONFIG_KEYS) : [];
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($secret !== [] && isset($secret[(string) $row['key']])) {
                    continue;
                }
                $line = [];
                foreach ($types as $field => $column) {
                    $line[] = self::csv_value(self::text($row[$field], $column));
                }
                yield implode(',', $line) . "\n";
            }
            $statement->closeCursor();
        } finally {
            $this->commit();
        }
    }

    /** ORDER BY for a paged table: the key, then (SQLite) the rest of the primary key, as InnoDB keeps them */
    private function order(string $table, string $key): string
    {
        $order = ["`$key`"];
        if ($this->sqlite) {
            foreach (self::schema()[$table]['primary'] ?? [] as $column) {
                if ($column !== $key) {
                    $order[] = "`$column`";
                }
            }
        }

        return implode(', ', $order);
    }

    /** @param array<int, string> $keys @return array<string, string> */
    private function config(array $keys): array
    {
        if (!$this->table_exists('app_config')) {
            return [];
        }
        $out = [];
        foreach ($keys as $key) {
            $value = $this->db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => $key]);
            if ($value !== null) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    private function table_exists(string $table): bool
    {
        $name = (defined('DB_PREFIX') ? DB_PREFIX : '') . $table;
        $sql = $this->sqlite
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :n"
            : 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :n';

        return (int) $this->db->value($sql, ['n' => $name]) > 0;
    }

    /** @return array<int, string> the table's columns in their order (what SELECT * gives) */
    private function columns(string $table): array
    {
        if ($this->sqlite) {
            return array_map('strval', array_column($this->db->select('PRAGMA table_info(' . Db::table($table) . ')'), 'name'));
        }

        return array_map('strval', array_column($this->db->select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :n ORDER BY ORDINAL_POSITION',
            ['n' => (defined('DB_PREFIX') ? DB_PREFIX : '') . $table]
        ), 'name'));
    }

    private function begin(): void
    {
        if ($this->sqlite) {
            $this->db->pdo()->exec('BEGIN');
        } else {
            $this->db->pdo()->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->pdo()->exec('START TRANSACTION READ ONLY');
        }
    }

    private function commit(): void
    {
        try {
            $this->db->pdo()->exec('COMMIT');
        } catch (PDOException) {
            // no transaction open
        }
    }

    /** @return array<string, array<string, mixed>> */
    private static function schema(): array
    {
        return self::$schema ??= require dirname(__DIR__, 2) . '/core/schema_map.php';
    }
}

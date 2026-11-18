<?php
namespace Radiance\Pos;

/**
 * The money engine's Store over the shop's own SQLite file (modules/db Db): the same reads, with the same quirks,
 * as MemoryStore (which the golden master proves), and the writes as one transaction.
 *
 * Rows come back as the file stores them (core/schema_map.php): decimals are scaled integers (centavos,
 * thousandths, ten-thousandths), and are written the same way through Schema::store(), which rounds to the
 * column and refuses a value beyond it (the whole sale is then undone, as MySQL strict mode did).
 *
 * Text is matched the way the shops' MySQL collation did and MemoryStore does: case-insensitive (the columns are
 * COLLATE NOCASE) and trailing spaces ignored. The lookup still uses the column's index: a LIKE 'text%' prefix
 * range, then RTRIM(column) = text.
 *
 * Transactions: the outermost one is Db::transaction() (BEGIN IMMEDIATE: the write lock first, so a sale never
 * fails half-way on a lock upgrade, and two cashiers' document numbers are taken one after the other); one inside
 * it is a SAVEPOINT, so an inner part that fails (SaveRows refusing a value) is undone on its own, as MemoryStore
 * undoes it, while the outer work goes on. A constraint the file refuses (a duplicate invoice number, a foreign
 * key) becomes a StoreError, which SaveRows turns into "not saved" (-1).
 */
final class SqliteStore implements Store
{
    /** open store transactions (1 = the BEGIN IMMEDIATE, more = savepoints inside it) */
    private int $depth = 0;
    private int $savepoint = 0;

    /** @param object $db modules/db Db on the shop's SQLite file */
    public function __construct(private object $db)
    {
    }

    public function db(): object
    {
        return $this->db;
    }

    // ---- reads ----

    public function config(): array
    {
        // read every time inside a transaction (a sale's: a number another cashier just took must be seen); outside one,
        // once a request until anything is written (#330: \Db::memo())
        return \Db::kept($this->db, 'app_config', static function (object $db): array {
            $config = [];
            foreach ($db->select('SELECT `key`, `value` FROM {app_config} ORDER BY rowid') as $row) {
                $config[(string) $row['key']] = (string) $row['value'];
            }

            return $config;
        });
    }

    public function find_item(string $id_or_number, bool $include_deleted): ?array
    {
        // the first item by id whose number is the text or (digits) whose id it is: as two lookups (the item_number
        // index, the primary key) put together, so a barcode scan never reads the whole items table. "+deleted": the
        // flag is a filter, never the index to go by (items__deleted holds nearly every item; without ANALYZE SQLite
        // takes any equality as selective and walked it with a sort: 1.3 ms a scan at 11,500 items, 0.05 ms now)
        $by_id = ctype_digit($id_or_number) && $id_or_number[0] !== '0' ? (int) $id_or_number : null;
        $params = [];
        $deleted = $include_deleted ? '' : ' AND +deleted = 0';
        $sql = 'SELECT * FROM {items} WHERE ' . $this->same('item_number', $id_or_number, $params) . $deleted;
        if ($by_id !== null) {
            $sql .= ' UNION SELECT * FROM {items} WHERE item_id = :by_id' . $deleted;
            $params['by_id'] = $by_id;
        }

        return $this->db->row($sql . ' ORDER BY item_id LIMIT 1', $params);
    }

    public function item(int $item_id): ?array
    {
        return $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $item_id]);
    }

    public function receivable_item_id(string $id_or_number, bool $include_deleted): ?int
    {
        // "+deleted": the item_number index finds the item, the flag only filters (find_item)
        $deleted = $include_deleted ? '' : ' AND +deleted = 0';
        if (ctype_digit($id_or_number) && $id_or_number[0] !== '0') {
            if ((int) $this->db->value('SELECT COUNT(*) FROM {items} WHERE item_id = :id' . $deleted, ['id' => (int) $id_or_number]) === 1) {
                return (int) $id_or_number;
            }
        }
        $params = [];
        $matches = $this->db->select('SELECT item_id FROM {items} WHERE ' . $this->same('item_number', $id_or_number, $params) . $deleted . ' ORDER BY rowid LIMIT 2', $params);

        return count($matches) === 1 ? (int) $matches[0]['item_id'] : null;
    }

    public function item_taxes(int $item_id): array
    {
        $rows = $this->db->select('SELECT item_id, name, percent FROM {items_taxes} WHERE item_id = :id ORDER BY rowid', ['id' => $item_id]);
        usort($rows, fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']) ?: $a['percent'] <=> $b['percent']);

        return array_map(fn ($row) => ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'percent' => Schema::num('items_taxes', 'percent', $row['percent'])], $rows);
    }

    public function stock(int $item_id, int $location_id): Num
    {
        $quantity = $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :item AND location_id = :location', ['item' => $item_id, 'location' => $location_id]);

        return $quantity === null ? Num::zero() : Schema::num('item_quantities', 'quantity', $quantity);
    }

    public function kit(string $id_or_number): ?array
    {
        $matches = $this->kits_matching($id_or_number, 2);
        if (count($matches) !== 1) {
            return null;
        }
        $kit = $matches[0];
        $kit['kit_item_id'] = $this->item((int) $kit['item_id']) !== null ? (int) $kit['item_id'] : null;
        $kit['kit_discount'] = Schema::num('item_kits', 'kit_discount', $kit['kit_discount']);

        return $kit;
    }

    public function kit_exists(string $kit_id): bool
    {
        return ctype_digit($kit_id) && $this->db->value('SELECT 1 FROM {item_kits} WHERE item_kit_id = :id', ['id' => (int) $kit_id]) !== null;
    }

    public function kit_number_exists(string $number): bool
    {
        $params = [];

        return $this->db->value('SELECT 1 FROM {item_kits} WHERE ' . $this->same('item_kit_number', $number, $params) . ' LIMIT 1', $params) !== null;
    }

    public function kit_items(string $id_or_number): array
    {
        $kit_ids = array_map(fn ($row) => (int) $row['item_kit_id'], $this->kits_matching($id_or_number));
        if ($kit_ids === []) {
            return [];
        }
        $in = implode(', ', array_map('intval', $kit_ids));
        $rows = $this->db->select(
            'SELECT k.item_kit_id, k.item_id, k.quantity, k.kit_sequence, i.item_type, i.stock_type
             FROM {item_kit_items} k JOIN {items} i ON i.item_id = k.item_id
             WHERE k.item_kit_id IN (' . $in . ') ORDER BY k.rowid'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['item_kit_id' => (int) $row['item_kit_id'], 'item_id' => (int) $row['item_id'], 'quantity' => Schema::num('item_kit_items', 'quantity', $row['quantity']), 'kit_sequence' => (int) $row['kit_sequence'], 'item_type' => (int) $row['item_type'], 'stock_type' => (int) $row['stock_type']];
        }
        usort($out, fn ($a, $b) => $a['kit_sequence'] <=> $b['kit_sequence']);

        return $out;
    }

    public function customer(int|string|null $person_id): ?array
    {
        if ($person_id === null || $person_id === '' || !is_numeric($person_id)) {
            return null;
        }

        return $this->db->row('SELECT c.*, p.* FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.person_id = :id', ['id' => (int) $person_id]);
    }

    public function supplier(int|string|null $person_id): ?array
    {
        if ($person_id === null || $person_id === '' || !is_numeric($person_id)) {
            return null;
        }

        return $this->db->row('SELECT s.*, p.* FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.person_id = :id', ['id' => (int) $person_id]);
    }

    public function giftcard(string $number): ?array
    {
        $params = [];
        $matches = $this->db->select('SELECT * FROM {giftcards} WHERE ' . $this->same('giftcard_number', $number, $params) . ' AND deleted = 0 ORDER BY rowid LIMIT 2', $params);

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function package(int|string|null $package_id): ?array
    {
        if ($package_id === null || $package_id === '') {
            return null;
        }

        return $this->db->row('SELECT * FROM {customers_packages} WHERE package_id = :id', ['id' => (int) $package_id]);
    }

    public function tax_rates(int|string $tax_code_id, int|string $tax_category_id): array
    {
        // MemoryStore compares the ids as text: "01" is not 1
        if ((string) (int) $tax_code_id !== (string) $tax_code_id || (string) (int) $tax_category_id !== (string) $tax_category_id) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT r.tax_rate_id, r.rate_tax_code_id, r.rate_tax_category_id, r.rate_jurisdiction_id, r.tax_rate, r.tax_rounding_code,
                    c.tax_code, cat.tax_category, cat.tax_group_sequence AS category_sequence,
                    j.jurisdiction_id AS j_id, j.tax_type, j.cascade_sequence, j.jurisdiction_name, j.tax_group, j.tax_group_sequence AS jurisdiction_sequence
             FROM {tax_rates} r
             LEFT JOIN {tax_codes} c ON c.tax_code_id = r.rate_tax_code_id
             LEFT JOIN {tax_categories} cat ON cat.tax_category_id = r.rate_tax_category_id
             LEFT JOIN {tax_jurisdictions} j ON j.jurisdiction_id = r.rate_jurisdiction_id
             WHERE r.rate_tax_code_id = :code AND r.rate_tax_category_id = :category ORDER BY r.rowid',
            ['code' => (int) $tax_code_id, 'category' => (int) $tax_category_id]
        );
        $out = [];
        foreach ($rows as $rate) {
            $has_jurisdiction = $rate['j_id'] !== null;
            $out[] = [
                'tax_rate_id' => (int) $rate['tax_rate_id'],
                'rate_tax_code_id' => (int) $rate['rate_tax_code_id'],
                'tax_code' => $rate['tax_code'],
                'tax_type' => $has_jurisdiction ? (int) $rate['tax_type'] : null,
                'cascade_sequence' => $has_jurisdiction ? (int) $rate['cascade_sequence'] : null,
                'rate_tax_category_id' => (int) $rate['rate_tax_category_id'],
                'tax_category' => $rate['tax_category'],
                'rate_jurisdiction_id' => (int) $rate['rate_jurisdiction_id'],
                'jurisdiction_name' => $rate['jurisdiction_name'],
                'tax_group' => $rate['tax_group'],
                'tax_rate' => Schema::num('tax_rates', 'tax_rate', $rate['tax_rate']),
                'tax_rounding_code' => (int) $rate['tax_rounding_code'],
                'tax_group_sequence' => $rate['category_sequence'] === null || !$has_jurisdiction ? null : (int) $rate['category_sequence'] + (int) $rate['jurisdiction_sequence'],
            ];
        }
        usort($out, fn ($a, $b) => ($a['cascade_sequence'] <=> $b['cascade_sequence'])
            ?: strcasecmp((string) $a['tax_group'], (string) $b['tax_group'])
            ?: strcasecmp((string) $a['jurisdiction_name'], (string) $b['jurisdiction_name'])
            ?: ($a['tax_group_sequence'] <=> $b['tax_group_sequence']));

        return $out;
    }

    public function tax_code_for(string $city, string $state): ?int
    {
        foreach ([[$city, $state], ['', $state]] as [$c, $s]) {
            $params = [];
            $where = $this->same('city', $c, $params, 'c') . ' AND ' . $this->same('state', $s, $params, 's') . ' AND deleted = 0';
            $matches = $this->db->select('SELECT tax_code_id FROM {tax_codes} WHERE ' . $where . ' ORDER BY rowid LIMIT 2', $params);
            if (count($matches) === 1) {
                return (int) $matches[0]['tax_code_id'];
            }
        }

        return null;
    }

    public function rows(string $table, array $where = []): array
    {
        Schema::table($table);
        $params = [];

        return $this->db->select('SELECT * FROM {' . $table . '} WHERE ' . $this->where($table, $where, $params) . ' ORDER BY rowid', $params);
    }

    public function count_sales(string $what, string $year = ''): int
    {
        // a year as a sale_time range, so the sale_time index is used
        $range = ['from' => sprintf('%04d-01-01 00:00:00', (int) $year), 'to' => sprintf('%04d-01-01 00:00:00', (int) $year + 1)];
        [$sql, $params] = match ($what) {
            'invoices' => ['invoice_number IS NOT NULL', []],
            'suspended_invoices' => ['invoice_number IS NOT NULL AND sale_status = :status', ['status' => SaveRows::SUSPENDED]],
            'invoices_in_year' => ['invoice_number IS NOT NULL AND sale_time >= :from AND sale_time < :to', $range],
            'quotes_in_year' => ['quote_number IS NOT NULL AND sale_time >= :from AND sale_time < :to', $range],
        };

        return (int) $this->db->value('SELECT COUNT(*) FROM {sales} WHERE ' . $sql, $params);
    }

    public function customer_paid(int $customer_id): ?Num
    {
        // the same rows as MemoryStore's loop, added up in SQL: whole centavos, so the sum is exact (the customer's
        // sales by sales__customer_id, their payments by sales_payments__payment_sale)
        $cents = $this->db->value(
            'SELECT SUM(p.payment_amount - p.cash_refund) FROM {sales} s JOIN {sales_payments} p ON p.sale_id = s.sale_id
             WHERE s.customer_id = :customer AND s.sale_status = :completed AND EXISTS (SELECT 1 FROM {sales_items} i WHERE i.sale_id = s.sale_id)',
            ['customer' => $customer_id, 'completed' => SaveRows::COMPLETED]
        );

        return $cents === null ? null : Schema::num('sales_payments', 'payment_amount', (int) $cents);
    }

    // ---- writes ----

    public function insert(string $table, array $row): int
    {
        $def = Schema::table($table);
        $stored = [];
        foreach ($row as $column => $value) {
            if (!isset($def['columns'][$column])) {
                throw new StoreError("radiance-pos: unknown column '$column' in $table");
            }
            $stored[$column] = Schema::store($table, $column, $value);
        }
        $auto = $def['auto_increment'];
        if ($auto !== null && array_key_exists($auto, $stored) && ($stored[$auto] === null || $stored[$auto] === 0)) {
            unset($stored[$auto]); // MySQL: 0 or NULL in an AUTO_INCREMENT column takes the next id
        }
        $id = $this->guard(fn () => $this->db->insert($table, $stored));

        return $auto === null ? 0 : (int) $id;
    }

    public function update(string $table, array $where, array $set): void
    {
        if ($set === []) {
            return;
        }
        $def = Schema::table($table);
        $params = [];
        $assign = [];
        $i = 0;
        foreach ($set as $column => $value) {
            if (!isset($def['columns'][$column])) {
                throw new StoreError("radiance-pos: unknown column '$column' in $table");
            }
            $name = 'set' . $i++;
            $assign[] = '`' . $column . '` = :' . $name;
            $params[$name] = Schema::store($table, $column, $value);
        }
        $sql = 'UPDATE {' . $table . '} SET ' . implode(', ', $assign) . ' WHERE ' . $this->where($table, $where, $params);
        $this->guard(fn () => $this->db->exec($sql, $params));
    }

    public function delete(string $table, array $where): void
    {
        Schema::table($table);
        $params = [];
        $sql = 'DELETE FROM {' . $table . '} WHERE ' . $this->where($table, $where, $params);
        $this->guard(fn () => $this->db->exec($sql, $params));
    }

    public function transaction(callable $work): mixed
    {
        $pdo = $this->db->pdo();
        if ($this->depth === 0 && !$pdo->inTransaction()) {
            $this->depth = 1;
            try {
                return $this->db->transaction(fn () => $work());
            } finally {
                $this->depth = 0;
            }
        }
        $name = 'rpos_sp' . ++$this->savepoint;
        $pdo->exec('SAVEPOINT ' . $name);
        $this->depth++;
        try {
            $result = $work();
            $pdo->exec('RELEASE SAVEPOINT ' . $name);

            return $result;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
            $pdo->exec('RELEASE SAVEPOINT ' . $name);
            throw $e;
        } finally {
            $this->depth--;
        }
    }

    // ---- the special-discount buyers (migrations/0009) ----

    public function discount_buyer(int $sale_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_discount_buyers} WHERE sale_id = :id', ['id' => $sale_id]);
    }

    public function remembered_buyer_id(int $person_id): ?array
    {
        return $this->db->row('SELECT code, id_number FROM {rpos_discount_buyer_ids} WHERE person_id = :id', ['id' => $person_id]);
    }

    public function save_discount_buyer(int $sale_id, int $customer_id, array $buyer, string $now): void
    {
        $row = ['sale_id' => $sale_id, 'code' => (string) $buyer['code'], 'id_number' => (string) $buyer['id_number'], 'name' => (string) $buyer['name'],
            'tin' => (string) ($buyer['tin'] ?? ''), 'child_name' => (string) ($buyer['child_name'] ?? ''), 'child_birth_date' => (string) ($buyer['child_birth_date'] ?? ''), 'recorded_at' => $now];
        // a sale completed again (deleted, restored, completed) keeps one record: the one it was completed with last
        $this->guard(fn () => $this->db->exec(
            'INSERT INTO {rpos_discount_buyers} (sale_id, code, id_number, name, tin, child_name, child_birth_date, recorded_at)
             VALUES (:sale_id, :code, :id_number, :name, :tin, :child_name, :child_birth_date, :recorded_at)
             ON CONFLICT (sale_id) DO UPDATE SET code = excluded.code, id_number = excluded.id_number, name = excluded.name, tin = excluded.tin,
                child_name = excluded.child_name, child_birth_date = excluded.child_birth_date, recorded_at = excluded.recorded_at, corrected_at = NULL, corrected_by = NULL',
            $row
        ));
        if ($this->customer($customer_id) !== null) {
            $this->guard(fn () => $this->db->exec(
                'INSERT INTO {rpos_discount_buyer_ids} (person_id, code, id_number, updated_at) VALUES (:person, :code, :id_number, :now)
                 ON CONFLICT (person_id) DO UPDATE SET code = excluded.code, id_number = excluded.id_number, updated_at = excluded.updated_at',
                ['person' => $customer_id, 'code' => $row['code'], 'id_number' => $row['id_number'], 'now' => $now]
            ));
        }
    }

    // ---- which goods the special discounts cover (migrations/0015) ----

    /** @var array<int, bool> per connection: the shop file has migration 0015's tables */
    private static array $coverage_ready = [];

    /**
     * Whether this shop file has the coverage tables (migration 0015). A file without them (the minutes of a release
     * before tools/migrate.php runs) has no marks: every item covered, every sale as before.
     */
    public static function coverage_ready(object $db): bool
    {
        $key = spl_object_id($db->pdo());
        if (!isset(self::$coverage_ready[$key])) {
            self::$coverage_ready[$key] = $db->driver() === 'sqlite'
                && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_sale_coverage'), '`')]) !== null;
        }

        return self::$coverage_ready[$key];
    }

    public function discount_coverage(int $item_id, string $code): array
    {
        $category = Coverage::category((string) ($this->db->value('SELECT category FROM {items} WHERE item_id = :id', ['id' => $item_id]) ?? ''));
        if (!self::coverage_ready($this->db)) {
            return Coverage::resolve(null, null) + ['category' => $category];
        }
        $own = $this->db->value('SELECT covered FROM {rpos_item_coverage} WHERE item_id = :id AND code = :code', ['id' => $item_id, 'code' => $code]);
        $by_category = $own !== null ? null
            : $this->db->value('SELECT covered FROM {rpos_category_coverage} WHERE category = :category AND code = :code', ['category' => $category, 'code' => $code]);

        return Coverage::resolve($own === null ? null : (int) $own === 1, $by_category === null ? null : (int) $by_category === 1) + ['category' => $category];
    }

    public function sale_coverage(int $sale_id): array
    {
        if (!self::coverage_ready($this->db)) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT item_id, code, covered, vat_exempt FROM {rpos_sale_coverage} WHERE sale_id = :id ORDER BY item_id', ['id' => $sale_id]) as $row) {
            $out[(int) $row['item_id']] = ['code' => (string) $row['code'], 'covered' => (int) $row['covered'] === 1, 'vat_exempt' => (int) $row['vat_exempt'] === 1];
        }

        return $out;
    }

    public function save_sale_coverage(int $sale_id, array $rows): void
    {
        if (!self::coverage_ready($this->db)) {
            if ($rows !== []) {
                // no marks without the tables, so every line is covered and there is nothing to keep: never reached
                error_log('radiance-pos: sale ' . $sale_id . ' keeps no coverage: this shop file has no rpos_sale_coverage yet (tools/migrate.php)');
            }

            return;
        }
        $this->guard(function () use ($sale_id, $rows): void {
            $this->db->exec('DELETE FROM {rpos_sale_coverage} WHERE sale_id = :id', ['id' => $sale_id]);
            foreach ($rows as $item_id => $row) {
                $this->db->exec(
                    'INSERT INTO {rpos_sale_coverage} (sale_id, item_id, code, covered, vat_exempt) VALUES (:sale, :item, :code, :covered, :exempt)',
                    ['sale' => $sale_id, 'item' => (int) $item_id, 'code' => (string) $row['code'], 'covered' => $row['covered'] ? 1 : 0, 'exempt' => $row['vat_exempt'] ? 1 : 0]
                );
            }
        });
    }

    public function table_order(int $sale_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_table_orders} WHERE sale_id = :id', ['id' => $sale_id]);
    }

    public function active_table_order(int $table_id, int $bill_no = 1): ?array
    {
        return $this->db->row("SELECT * FROM {rpos_table_orders} WHERE dinner_table_id = :t AND bill_no = :b AND state IN ('open', 'bill_asked')", ['t' => $table_id, 'b' => $bill_no]);
    }

    public function active_table_orders(): array
    {
        return $this->db->select("SELECT * FROM {rpos_table_orders} WHERE state IN ('open', 'bill_asked') ORDER BY order_id");
    }

    public function save_table_order(int $sale_id, int $table_id, int $by, string $now): void
    {
        if ($this->table_order($sale_id) !== null) {
            return;
        }
        $busy = $this->active_table_order($table_id);
        if ($busy !== null) {
            throw new StoreError('radiance-pos: table ' . $table_id . ' already has an open order (sale ' . $busy['sale_id'] . ')');
        }
        $this->guard(fn () => $this->db->insert('rpos_table_orders', ['sale_id' => $sale_id, 'dinner_table_id' => $table_id, 'bill_no' => 1,
            'opened_by' => $by, 'opened_at' => $now, 'channel' => 'table', 'reference' => '', 'state' => 'open']));
    }

    public function end_table_order(int $sale_id, string $state): void
    {
        if ($state !== 'closed' && $state !== 'canceled') {
            throw new StoreError('radiance-pos: an order ends closed or canceled');
        }
        $this->guard(fn () => $this->db->exec("UPDATE {rpos_table_orders} SET state = :s WHERE sale_id = :id AND state IN ('open', 'bill_asked')", ['s' => $state, 'id' => $sale_id]));
    }

    // ---- helpers ----

    /** The kits whose id (as text) or number is this text, in table order */
    private function kits_matching(string $id_or_number, ?int $limit = null): array
    {
        $params = [];
        $where = $this->same('item_kit_number', $id_or_number, $params);
        if ((string) (int) $id_or_number === $id_or_number) {
            $where = '(item_kit_id = :kit_id OR ' . $where . ')';
            $params['kit_id'] = (int) $id_or_number;
        }

        return $this->db->select('SELECT * FROM {item_kits} WHERE ' . $where . ' ORDER BY rowid' . ($limit === null ? '' : ' LIMIT ' . $limit), $params);
    }

    /**
     * MySQL equality on a text column (MemoryStore::same): case-insensitive, trailing spaces ignored, NULL equals
     * nothing. The index answers the LIKE prefix; RTRIM() then drops the rows that only start with the text.
     */
    private function same(string $column, ?string $value, array &$params, string $name = 'v'): string
    {
        if ($value === null) {
            return '0';
        }
        $text = rtrim($value, ' ');
        $name .= count($params);
        $params[$name] = $text;
        $prefix = $this->db->pdo()->quote(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%');

        return '(`' . $column . '` LIKE ' . $prefix . " ESCAPE '!' AND RTRIM(`" . $column . "`, ' ') = :" . $name . ' COLLATE NOCASE)';
    }

    /** MemoryStore::matches() as SQL: every column => value of $where (text as same(), NULL as IS NULL) */
    private function where(string $table, array $where, array &$params): string
    {
        if ($where === []) {
            return '1';
        }
        $parts = [];
        foreach ($where as $column => $value) {
            $def = Schema::column($table, $column);
            if ($value === null) {
                $parts[] = '`' . $column . '` IS NULL';
            } elseif ($def['type'] === 'text') {
                $parts[] = $this->same($column, (string) $value, $params, 'w');
            } else {
                $name = 'w' . count($params);
                $params[$name] = Schema::store($table, $column, $value);
                $parts[] = '`' . $column . '` = :' . $name;
            }
        }

        return implode(' AND ', $parts);
    }

    /** A row the file refuses (a constraint) is a value the engine may not save: StoreError, logged */
    private function guard(callable $write): mixed
    {
        try {
            return $write();
        } catch (\PDOException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($state === '23000' || str_starts_with($state, '23') || stripos($e->getMessage(), 'constraint') !== false) {
                error_log('radiance-pos: refused by the shop file: ' . $e->getMessage());
                throw new StoreError('radiance-pos: ' . $e->getMessage(), 0, $e);
            }
            throw $e;
        }
    }
}

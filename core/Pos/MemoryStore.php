<?php
namespace Radiance\Pos;

/**
 * A shop held in arrays, shaped like its tables (Schema): what the golden replay and the unit tests run the engine
 * on. Rows keep insertion order; ids are handed out like an AUTO_INCREMENT that a rolled back transaction does not
 * give back. Text compares the way the shops' MySQL collation did: case-insensitive, trailing spaces ignored.
 */
final class MemoryStore implements Store
{
    /** @var array<string, list<array>> */
    private array $tables = [];
    /** @var array<string, int> */
    private array $next_id = [];

    /** @param array<string, list<array>> $tables rows as stored (scaled integers), e.g. a seeded shop */
    public function __construct(array $tables = [])
    {
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $this->insert_stored($table, $row);
            }
        }
    }

    /** Seed a row given as PHP values (decimals as text or Num), like insert() */
    public function seed(string $table, array $row): int
    {
        return $this->insert($table, $row);
    }

    // ---- reads ----

    public function config(): array
    {
        $config = [];
        foreach ($this->tables['app_config'] ?? [] as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }

        return $config;
    }

    public function find_item(string $id_or_number, bool $include_deleted): ?array
    {
        $by_id = ctype_digit($id_or_number) && $id_or_number[0] !== '0' ? (int) $id_or_number : null;
        foreach ($this->sorted('items', ['item_id']) as $row) {
            if (!$include_deleted && (int) $row['deleted'] !== 0) {
                continue;
            }
            if (self::same($row['item_number'], $id_or_number) || ($by_id !== null && (int) $row['item_id'] === $by_id)) {
                return $row;
            }
        }

        return null;
    }

    public function item(int $item_id): ?array
    {
        return $this->first('items', ['item_id' => $item_id]);
    }

    public function receivable_item_id(string $id_or_number, bool $include_deleted): ?int
    {
        if (ctype_digit($id_or_number) && $id_or_number[0] !== '0') {
            $where = ['item_id' => (int) $id_or_number] + ($include_deleted ? [] : ['deleted' => 0]);
            if (count($this->rows('items', $where)) === 1) {
                return (int) $id_or_number;
            }
        }
        $matches = array_values(array_filter($this->tables['items'] ?? [], fn ($row) => self::same($row['item_number'], $id_or_number) && ($include_deleted || (int) $row['deleted'] === 0)));

        return count($matches) === 1 ? (int) $matches[0]['item_id'] : null;
    }

    public function item_taxes(int $item_id): array
    {
        $rows = $this->rows('items_taxes', ['item_id' => $item_id]);
        usort($rows, fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']) ?: $a['percent'] <=> $b['percent']);

        return array_map(fn ($row) => ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'percent' => Schema::num('items_taxes', 'percent', $row['percent'])], $rows);
    }

    public function stock(int $item_id, int $location_id): Num
    {
        $row = $this->first('item_quantities', ['item_id' => $item_id, 'location_id' => $location_id]);

        return $row === null ? Num::zero() : Schema::num('item_quantities', 'quantity', $row['quantity']);
    }

    public function kit(string $id_or_number): ?array
    {
        $matches = array_values(array_filter($this->tables['item_kits'] ?? [], fn ($row) => (string) $row['item_kit_id'] === $id_or_number || self::same($row['item_kit_number'], $id_or_number)));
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
        return $this->first('item_kits', ['item_kit_id' => (int) $kit_id]) !== null && ctype_digit($kit_id);
    }

    public function kit_number_exists(string $number): bool
    {
        foreach ($this->tables['item_kits'] ?? [] as $row) {
            if (self::same($row['item_kit_number'], $number)) {
                return true;
            }
        }

        return false;
    }

    public function kit_items(string $id_or_number): array
    {
        $kit_ids = [];
        foreach ($this->tables['item_kits'] ?? [] as $row) {
            if ((string) $row['item_kit_id'] === $id_or_number || self::same($row['item_kit_number'], $id_or_number)) {
                $kit_ids[] = (int) $row['item_kit_id'];
            }
        }
        $out = [];
        foreach ($this->tables['item_kit_items'] ?? [] as $row) {
            $item = $this->item((int) $row['item_id']);
            if ($item === null || !in_array((int) $row['item_kit_id'], $kit_ids, true)) {
                continue;
            }
            $out[] = ['item_kit_id' => (int) $row['item_kit_id'], 'item_id' => (int) $row['item_id'], 'quantity' => Schema::num('item_kit_items', 'quantity', $row['quantity']), 'kit_sequence' => (int) $row['kit_sequence'], 'item_type' => (int) $item['item_type'], 'stock_type' => (int) $item['stock_type']];
        }
        usort($out, fn ($a, $b) => $a['kit_sequence'] <=> $b['kit_sequence']);

        return $out;
    }

    public function customer(int|string|null $person_id): ?array
    {
        if ($person_id === null || $person_id === '' || !is_numeric($person_id)) {
            return null;
        }
        $customer = $this->first('customers', ['person_id' => (int) $person_id]);
        $person = $this->first('people', ['person_id' => (int) $person_id]);

        return $customer === null || $person === null ? null : $person + $customer;
    }

    public function supplier(int|string|null $person_id): ?array
    {
        if ($person_id === null || $person_id === '' || !is_numeric($person_id)) {
            return null;
        }
        $supplier = $this->first('suppliers', ['person_id' => (int) $person_id]);
        $person = $this->first('people', ['person_id' => (int) $person_id]);

        return $supplier === null || $person === null ? null : $person + $supplier;
    }

    public function giftcard(string $number): ?array
    {
        $matches = array_values(array_filter($this->tables['giftcards'] ?? [], fn ($row) => self::same($row['giftcard_number'], $number) && (int) $row['deleted'] === 0));

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function package(int|string|null $package_id): ?array
    {
        return $package_id === null || $package_id === '' ? null : $this->first('customers_packages', ['package_id' => (int) $package_id]);
    }

    public function tax_rates(int|string $tax_code_id, int|string $tax_category_id): array
    {
        $out = [];
        foreach ($this->tables['tax_rates'] ?? [] as $rate) {
            if ((string) $rate['rate_tax_code_id'] !== (string) $tax_code_id || (string) $rate['rate_tax_category_id'] !== (string) $tax_category_id) {
                continue;
            }
            $code = $this->first('tax_codes', ['tax_code_id' => (int) $rate['rate_tax_code_id']]);
            $category = $this->first('tax_categories', ['tax_category_id' => (int) $rate['rate_tax_category_id']]);
            $jurisdiction = $this->first('tax_jurisdictions', ['jurisdiction_id' => (int) $rate['rate_jurisdiction_id']]);
            $out[] = [
                'tax_rate_id' => (int) $rate['tax_rate_id'],
                'rate_tax_code_id' => (int) $rate['rate_tax_code_id'],
                'tax_code' => $code['tax_code'] ?? null,
                'tax_type' => $jurisdiction === null ? null : (int) $jurisdiction['tax_type'],
                'cascade_sequence' => $jurisdiction === null ? null : (int) $jurisdiction['cascade_sequence'],
                'rate_tax_category_id' => (int) $rate['rate_tax_category_id'],
                'tax_category' => $category['tax_category'] ?? null,
                'rate_jurisdiction_id' => (int) $rate['rate_jurisdiction_id'],
                'jurisdiction_name' => $jurisdiction['jurisdiction_name'] ?? null,
                'tax_group' => $jurisdiction['tax_group'] ?? null,
                'tax_rate' => Schema::num('tax_rates', 'tax_rate', $rate['tax_rate']),
                'tax_rounding_code' => (int) $rate['tax_rounding_code'],
                'tax_group_sequence' => $category === null || $jurisdiction === null ? null : (int) $category['tax_group_sequence'] + (int) $jurisdiction['tax_group_sequence'],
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
            $matches = array_values(array_filter($this->tables['tax_codes'] ?? [], fn ($row) => self::same($row['city'], $c) && self::same($row['state'], $s) && (int) $row['deleted'] === 0));
            if (count($matches) === 1) {
                return (int) $matches[0]['tax_code_id'];
            }
        }

        return null;
    }

    public function rows(string $table, array $where = []): array
    {
        $out = [];
        foreach ($this->tables[$table] ?? [] as $row) {
            if (self::matches($table, $row, $where)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public function count_sales(string $what, string $year = ''): int
    {
        $match = match ($what) {
            'invoices' => static fn (array $s): bool => $s['invoice_number'] !== null,
            'suspended_invoices' => static fn (array $s): bool => $s['invoice_number'] !== null && (int) $s['sale_status'] === SaveRows::SUSPENDED,
            'invoices_in_year' => static fn (array $s): bool => $s['invoice_number'] !== null && substr((string) $s['sale_time'], 0, 4) === $year,
            'quotes_in_year' => static fn (array $s): bool => $s['quote_number'] !== null && substr((string) $s['sale_time'], 0, 4) === $year,
        };

        return count(array_filter($this->tables['sales'] ?? [], $match));
    }

    public function customer_paid(int $customer_id): ?Num
    {
        $total = null;
        foreach ($this->rows('sales', ['customer_id' => $customer_id, 'sale_status' => SaveRows::COMPLETED]) as $sale) {
            if ($this->rows('sales_items', ['sale_id' => (int) $sale['sale_id']]) === []) {
                continue;
            }
            foreach ($this->rows('sales_payments', ['sale_id' => (int) $sale['sale_id']]) as $p) {
                $total = Num::bc_add($total ?? Num::zero(), Num::bc_sub(Schema::num('sales_payments', 'payment_amount', $p['payment_amount']), Schema::num('sales_payments', 'cash_refund', $p['cash_refund']), 2), 2);
            }
        }

        return $total;
    }

    // ---- writes ----

    public function insert(string $table, array $row): int
    {
        $def = Schema::table($table);
        $stored = [];
        foreach ($def['columns'] as $column => $col) {
            if (array_key_exists($column, $row)) {
                $stored[$column] = Schema::store($table, $column, $row[$column]);
            }
        }
        foreach (array_keys($row) as $column) {
            if (!isset($def['columns'][$column])) {
                throw new StoreError("radiance-pos: unknown column '$column' in $table");
            }
        }

        return $this->insert_stored($table, $stored);
    }

    public function update(string $table, array $where, array $set): void
    {
        $stored = [];
        foreach ($set as $column => $value) {
            $stored[$column] = Schema::store($table, $column, $value);
        }
        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if (self::matches($table, $row, $where)) {
                $this->tables[$table][$i] = array_merge($row, $stored);
            }
        }
    }

    public function delete(string $table, array $where): void
    {
        $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? [], fn ($row) => !self::matches($table, $row, $where)));
    }

    public function transaction(callable $work): mixed
    {
        $before = $this->tables;
        try {
            return $work();
        } catch (\Throwable $e) {
            $this->tables = $before;
            throw $e;
        }
    }

    // ---- the special-discount buyers (migrations/0009): kept with the tables, so a rolled back sale loses them too ----

    public function discount_buyer(int $sale_id): ?array
    {
        return $this->tables['rpos_discount_buyers'][$sale_id] ?? null;
    }

    public function remembered_buyer_id(int $person_id): ?array
    {
        return $this->tables['rpos_discount_buyer_ids'][$person_id] ?? null;
    }

    public function save_discount_buyer(int $sale_id, int $customer_id, array $buyer, string $now): void
    {
        $code = (string) $buyer['code'];
        $id_number = (string) $buyer['id_number'];
        // the file's CHECKs: one of the four codes, an ID number
        if (DiscountBuyer::code($code) !== $code || $code === '' || $id_number === '') {
            throw new StoreError('radiance-pos: a special-discount buyer needs a code and an ID number');
        }
        $this->tables['rpos_discount_buyers'][$sale_id] = ['sale_id' => $sale_id, 'code' => $code, 'id_number' => $id_number, 'name' => (string) $buyer['name'],
            'tin' => (string) ($buyer['tin'] ?? ''), 'child_name' => (string) ($buyer['child_name'] ?? ''), 'child_birth_date' => (string) ($buyer['child_birth_date'] ?? ''),
            'recorded_at' => $now, 'corrected_at' => null, 'corrected_by' => null];
        if ($this->customer($customer_id) !== null) {
            $this->tables['rpos_discount_buyer_ids'][$customer_id] = ['code' => $code, 'id_number' => $id_number];
        }
    }

    // ---- which goods the special discounts cover (migrations/0015): kept with the tables, like the buyers ----

    /** A category's mark for $code (the tests' Items > Categories); null takes it away (covered again) */
    public function mark_category(string $category, string $code, ?bool $covered): void
    {
        $key = mb_strtolower(Coverage::category($category));
        if ($covered === null) {
            unset($this->tables['rpos_category_coverage'][$key][$code]);
        } else {
            $this->tables['rpos_category_coverage'][$key][$code] = $covered;
        }
    }

    /** An item's own mark for $code (the tests' item form); null: the item follows its category again */
    public function mark_item(int $item_id, string $code, ?bool $covered): void
    {
        if ($covered === null) {
            unset($this->tables['rpos_item_coverage'][$item_id][$code]);
        } else {
            $this->tables['rpos_item_coverage'][$item_id][$code] = $covered;
        }
    }

    public function discount_coverage(int $item_id, string $code): array
    {
        $item = $this->item($item_id);
        $category = Coverage::category($item['category'] ?? '');
        $resolved = Coverage::resolve(
            $this->tables['rpos_item_coverage'][$item_id][$code] ?? null,
            $this->tables['rpos_category_coverage'][mb_strtolower($category)][$code] ?? null
        );

        return $resolved + ['category' => $category];
    }

    public function sale_coverage(int $sale_id): array
    {
        return $this->tables['rpos_sale_coverage'][$sale_id] ?? [];
    }

    public function save_sale_coverage(int $sale_id, array $rows): void
    {
        unset($this->tables['rpos_sale_coverage'][$sale_id]);
        foreach ($rows as $item_id => $row) {
            if (!Coverage::code((string) $row['code'])) {
                throw new StoreError('radiance-pos: a sale\'s coverage needs one of the special-discount codes');
            }
            $this->tables['rpos_sale_coverage'][$sale_id][(int) $item_id] = ['code' => (string) $row['code'], 'covered' => (bool) $row['covered'], 'vat_exempt' => (bool) $row['vat_exempt']];
        }
    }

    public function table_order(int $sale_id): ?array
    {
        foreach ($this->tables['rpos_table_orders'] ?? [] as $row) {
            if ($row['sale_id'] === $sale_id) {
                return $row;
            }
        }

        return null;
    }

    public function active_table_order(int $table_id, int $bill_no = 1): ?array
    {
        foreach ($this->active_table_orders() as $row) {
            if ($row['dinner_table_id'] === $table_id && $row['bill_no'] === $bill_no) {
                return $row;
            }
        }

        return null;
    }

    public function active_table_orders(): array
    {
        return array_values(array_filter($this->tables['rpos_table_orders'] ?? [], static fn (array $r): bool => in_array($r['state'], ['open', 'bill_asked'], true)));
    }

    public function save_table_order(int $sale_id, int $table_id, int $by, string $now): void
    {
        if ($this->table_order($sale_id) !== null) {
            return;
        }
        if ($this->active_table_order($table_id) !== null) {
            throw new StoreError('radiance-pos: table ' . $table_id . ' already has an open order');
        }
        $id = count($this->tables['rpos_table_orders'] ?? []) + 1;
        $this->tables['rpos_table_orders'][$id] = ['order_id' => $id, 'sale_id' => $sale_id, 'dinner_table_id' => $table_id, 'bill_no' => 1,
            'opened_by' => $by, 'opened_at' => $now, 'channel' => 'table', 'reference' => '', 'state' => 'open'];
    }

    public function end_table_order(int $sale_id, string $state): void
    {
        foreach ($this->tables['rpos_table_orders'] ?? [] as $id => $row) {
            if ($row['sale_id'] === $sale_id && in_array($row['state'], ['open', 'bill_asked'], true)) {
                $this->tables['rpos_table_orders'][$id]['state'] = $state;
            }
        }
    }

    /** Every row of every table, as stored */
    public function dump(): array
    {
        return $this->tables;
    }

    // ---- helpers ----

    private function insert_stored(string $table, array $row): int
    {
        $def = Schema::table($table);
        $auto = $def['auto_increment'];
        $id = 0;
        if ($auto !== null) {
            $next = $this->next_id[$table] ?? 1;
            if (!isset($row[$auto]) || $row[$auto] === 0) {
                $row[$auto] = $next;
            }
            $id = (int) $row[$auto];
            $this->next_id[$table] = max($next, $id + 1);
        }
        foreach ($def['columns'] as $column => $col) {
            if (!array_key_exists($column, $row)) {
                $row[$column] = self::default_value($col);
            }
        }
        $this->tables[$table][] = $row;

        return $id;
    }

    private static function default_value(array $col): int|string|null
    {
        if ($col['nullable']) {
            return null;
        }

        return match ($col['type']) {
            'int', 'decimal' => 0,
            'real' => 0,
            'datetime' => '{NOW}',
            default => '',
        };
    }

    private function first(string $table, array $where): ?array
    {
        $rows = $this->rows($table, $where);

        return $rows[0] ?? null;
    }

    private function sorted(string $table, array $keys): array
    {
        $rows = $this->tables[$table] ?? [];
        usort($rows, function ($a, $b) use ($keys) {
            foreach ($keys as $k) {
                $c = $a[$k] <=> $b[$k];
                if ($c !== 0) {
                    return $c;
                }
            }

            return 0;
        });

        return $rows;
    }

    private static function matches(string $table, array $row, array $where): bool
    {
        foreach ($where as $column => $value) {
            $stored = $row[$column] ?? null;
            $def = Schema::column($table, $column);
            if ($value === null || $stored === null) {
                if ($value !== $stored) {
                    return false;
                }
                continue;
            }
            if ($def['type'] === 'text') {
                if (!self::same($stored, (string) $value)) {
                    return false;
                }
            } elseif ($stored != Schema::store($table, $column, $value)) {
                return false;
            }
        }

        return true;
    }

    /** MySQL utf8_general_ci equality: case-insensitive, trailing spaces ignored; NULL equals nothing */
    public static function same(mixed $stored, ?string $value): bool
    {
        if ($stored === null || $value === null) {
            return false;
        }

        return strcasecmp(rtrim((string) $stored, ' '), rtrim($value, ' ')) === 0;
    }
}

<?php
/**
 * The Taxes screen's reads and writes (RadOSPOS models/Tax.php, Tax_code.php, Tax_category.php,
 * Tax_jurisdiction.php) on the shop's file. Each save is one Db::transaction() (the write lock first): all of a tab
 * is saved, or none of it.
 *
 * Fixed on purpose (data integrity, DECISIONS.md "fixed outright"):
 * - a tax code row is saved by its id, so renaming a code keeps its tax rates, its customers and the shop's default
 *   (Tax_code::save_tax_codes keyed the rows by the code's text: a renamed code was soft-deleted and a new id
 *   inserted, leaving the rates on a hidden code whose rate form could then no longer be saved). A NEW row whose code
 *   is a removed code's brings that code back, as OSPOS did;
 * - a tax code, category or jurisdiction that is in use is not removed (OSPOS soft-deleted it: the item, customer and
 *   rate forms then lost it from their lists, and the next save of such an item dropped its tax category, so its VAT):
 *   a code used by a tax rate, a customer or the default tax code; a category used by a tax rate, an item or the
 *   default tax category; a jurisdiction used by a tax rate or the default tax jurisdiction;
 * - a second tax rate for the same code, category and jurisdiction is refused (both were charged).
 */
final class Tax_store
{
    public function __construct(private object $db)
    {
    }

    // ------------------------------------------------------------------ reads

    /** Tax_code::get_all(): the codes not removed, by name */
    public function codes(): array
    {
        return $this->db->select('SELECT tax_code_id, tax_code, tax_code_name, city, state FROM {tax_codes} WHERE deleted = 0 ORDER BY tax_code_name ASC, tax_code_id ASC');
    }

    /** Tax_category::get_all(): by group sequence, then name */
    public function categories(): array
    {
        return $this->db->select('SELECT tax_category_id, tax_category, tax_group_sequence FROM {tax_categories} WHERE deleted = 0 ORDER BY tax_group_sequence ASC, tax_category ASC, tax_category_id ASC');
    }

    /** Tax_jurisdiction::get_all(): by name */
    public function jurisdictions(): array
    {
        return $this->db->select('SELECT jurisdiction_id, jurisdiction_name, tax_group, tax_type, reporting_authority, tax_group_sequence, cascade_sequence FROM {tax_jurisdictions} WHERE deleted = 0 ORDER BY jurisdiction_name ASC, jurisdiction_id ASC');
    }

    /** Every stored tax group (removed rows too: the column is unique) => its jurisdiction */
    public function tax_groups(): array
    {
        $groups = [];
        foreach ($this->db->select('SELECT jurisdiction_id, tax_group FROM {tax_jurisdictions} ORDER BY jurisdiction_id') as $row) {
            $groups[Tax_rules::key((string) $row['tax_group'])] = (int) $row['jurisdiction_id'];
        }

        return $groups;
    }

    /** Tax::get_info(): one rate with its code, category and jurisdiction (LEFT JOINs, removed ones too) */
    public function rate(int $tax_rate_id): ?array
    {
        return $this->db->row(
            'SELECT r.tax_rate_id, r.rate_tax_code_id, c.tax_code, c.tax_code_name, r.rate_jurisdiction_id, j.jurisdiction_name,
                    r.rate_tax_category_id, cat.tax_category, r.tax_rate, r.tax_rounding_code
             FROM {tax_rates} r
             LEFT JOIN {tax_codes} c ON c.tax_code_id = r.rate_tax_code_id
             LEFT JOIN {tax_categories} cat ON cat.tax_category_id = r.rate_tax_category_id
             LEFT JOIN {tax_jurisdictions} j ON j.jurisdiction_id = r.rate_jurisdiction_id
             WHERE r.tax_rate_id = :id',
            ['id' => $tax_rate_id]
        );
    }

    // ------------------------------------------------------------------ the three tabs

    /**
     * Tax_code::save_tax_codes: every posted row saved, every code not posted removed (deleted = 1).
     * @param list<array{id: int|null, tax_code: string, tax_code_name: string, city: string, state: string}> $rows
     * @return array<int, string> id => code of the codes in use that would have been removed (nothing was saved then)
     */
    public function save_codes(array $rows): array
    {
        return $this->db->transaction(function ($db) use ($rows): array {
            $all = $db->select('SELECT tax_code_id, tax_code, deleted FROM {tax_codes} ORDER BY tax_code_id');
            $by_id = array_column($all, null, 'tax_code_id');
            // the rows that keep their id first, then the new ones: a new row whose code is a code no posted row keeps
            // takes that code's row (Tax_code::exists() found it among every row, removed ones too, and saved over it)
            $kept = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null && isset($by_id[$row['id']])) {
                    $kept[] = $row['id'];
                }
            }
            $plan = [];
            foreach ($rows as $row) {
                $id = $row['id'] !== null && isset($by_id[$row['id']]) ? $row['id'] : null;
                if ($id === null) {
                    foreach ($all as $stored) {
                        if (Tax_rules::key((string) $stored['tax_code']) === Tax_rules::key($row['tax_code']) && !in_array((int) $stored['tax_code_id'], $kept, true)) {
                            $id = (int) $stored['tax_code_id'];
                            $kept[] = $id;
                            break;
                        }
                    }
                }
                $plan[] = [$id, $row];
            }
            $removed = [];
            foreach ($all as $stored) {
                if ((int) $stored['deleted'] === 0 && !in_array((int) $stored['tax_code_id'], $kept, true)) {
                    $removed[(int) $stored['tax_code_id']] = (string) $stored['tax_code'];
                }
            }
            $in_use = array_intersect_key($removed, array_flip($this->codes_in_use(array_keys($removed))));
            if ($in_use !== []) {
                return $in_use;
            }
            foreach ($plan as [$id, $row]) {
                $values = ['tax_code' => $row['tax_code'], 'tax_code_name' => $row['tax_code_name'], 'city' => $row['city'], 'state' => $row['state'], 'deleted' => 0];
                if ($id !== null) {
                    $db->update('tax_codes', $values, 'tax_code_id = :id', ['id' => $id]);
                } else {
                    $db->insert('tax_codes', $values);
                }
            }
            foreach (array_keys($removed) as $id) {
                $db->update('tax_codes', ['deleted' => 1], 'tax_code_id = :id', ['id' => $id]);
            }

            return [];
        });
    }

    /**
     * Tax_category::save_categories: by id (a new row is inserted), the categories not posted removed
     * @param list<array{id: int|null, tax_category: string, tax_group_sequence: int}> $rows
     * @return array<int, string> id => name of the categories in use that would have been removed (nothing was saved then)
     */
    public function save_categories(array $rows): array
    {
        return $this->db->transaction(function ($db) use ($rows): array {
            $active = array_column($db->select('SELECT tax_category_id, tax_category FROM {tax_categories} WHERE deleted = 0'), 'tax_category', 'tax_category_id');
            $exists = array_flip(array_map('intval', array_column($db->select('SELECT tax_category_id FROM {tax_categories}'), 'tax_category_id')));
            $kept = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null && isset($exists[$row['id']])) {
                    $kept[] = $row['id'];
                }
            }
            $removed = array_diff_key($active, array_flip($kept));
            $in_use = array_intersect_key($removed, array_flip($this->categories_in_use(array_map('intval', array_keys($removed)))));
            if ($in_use !== []) {
                return array_map('strval', $in_use);
            }
            foreach ($rows as $row) {
                $values = ['tax_category' => $row['tax_category'], 'tax_group_sequence' => $row['tax_group_sequence'], 'deleted' => 0];
                if ($row['id'] !== null && isset($exists[$row['id']])) {
                    $db->update('tax_categories', $values, 'tax_category_id = :id', ['id' => $row['id']]);
                } else {
                    $db->insert('tax_categories', $values);
                }
            }
            foreach (array_keys($removed) as $id) {
                $db->update('tax_categories', ['deleted' => 1], 'tax_category_id = :id', ['id' => (int) $id]);
            }

            return [];
        });
    }

    /**
     * Tax_jurisdiction::save_jurisdictions: by id, the jurisdictions not posted removed
     * @param list<array{id: int|null, jurisdiction_name: string, tax_group: string, tax_type: int, reporting_authority: string, tax_group_sequence: int, cascade_sequence: int}> $rows
     * @return array<int, string> id => name of the jurisdictions in use that would have been removed (nothing was saved then)
     */
    public function save_jurisdictions(array $rows): array
    {
        return $this->db->transaction(function ($db) use ($rows): array {
            $active = array_column($db->select('SELECT jurisdiction_id, jurisdiction_name FROM {tax_jurisdictions} WHERE deleted = 0'), 'jurisdiction_name', 'jurisdiction_id');
            $exists = array_flip(array_map('intval', array_column($db->select('SELECT jurisdiction_id FROM {tax_jurisdictions}'), 'jurisdiction_id')));
            $kept = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null && isset($exists[$row['id']])) {
                    $kept[] = $row['id'];
                }
            }
            $removed = array_diff_key($active, array_flip($kept));
            $in_use = array_intersect_key($removed, array_flip($this->jurisdictions_in_use(array_map('intval', array_keys($removed)))));
            if ($in_use !== []) {
                return array_map('strval', $in_use);
            }
            foreach (array_keys($removed) as $id) {
                $db->update('tax_jurisdictions', ['deleted' => 1], 'jurisdiction_id = :id', ['id' => (int) $id]);
            }
            foreach ($rows as $row) {
                $values = [
                    'jurisdiction_name' => $row['jurisdiction_name'],
                    'tax_group' => $row['tax_group'],
                    'tax_type' => $row['tax_type'],
                    'reporting_authority' => $row['reporting_authority'],
                    'tax_group_sequence' => $row['tax_group_sequence'],
                    'cascade_sequence' => $row['cascade_sequence'],
                    'deleted' => 0,
                ];
                if ($row['id'] !== null && isset($exists[$row['id']])) {
                    $db->update('tax_jurisdictions', $values, 'jurisdiction_id = :id', ['id' => $row['id']]);
                } else {
                    $db->insert('tax_jurisdictions', $values);
                }
            }

            return [];
        });
    }

    // ------------------------------------------------------------------ tax rates

    /**
     * Tax::save: insert (no id, or an id that is not there) or update one rate
     * @param array{rate_tax_code_id: int, rate_tax_category_id: int, rate_jurisdiction_id: int, tax_rate: int, tax_rounding_code: int} $rate
     * @return int|null the rate's id, or null when the same code, category and jurisdiction already have a rate
     */
    public function save_rate(?int $tax_rate_id, array $rate): ?int
    {
        return $this->db->transaction(function ($db) use ($tax_rate_id, $rate): ?int {
            $exists = $tax_rate_id !== null && $db->value('SELECT 1 FROM {tax_rates} WHERE tax_rate_id = :id', ['id' => $tax_rate_id]) !== null;
            $twin = $db->value(
                'SELECT tax_rate_id FROM {tax_rates} WHERE rate_tax_code_id = :code AND rate_tax_category_id = :category AND rate_jurisdiction_id = :jurisdiction' . ($exists ? ' AND tax_rate_id != :id' : '') . ' LIMIT 1',
                ['code' => $rate['rate_tax_code_id'], 'category' => $rate['rate_tax_category_id'], 'jurisdiction' => $rate['rate_jurisdiction_id']] + ($exists ? ['id' => $tax_rate_id] : [])
            );
            if ($twin !== null) {
                return null;
            }
            if ($exists) {
                $db->update('tax_rates', $rate, 'tax_rate_id = :id', ['id' => $tax_rate_id]);

                return $tax_rate_id;
            }

            return $db->insert('tax_rates', $rate);
        });
    }

    /** Tax::delete_list: the rates are deleted (rows, as OSPOS) */
    public function delete_rates(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return 0;
        }

        return $this->db->transaction(fn ($db): int => $db->exec('DELETE FROM {tax_rates} WHERE tax_rate_id IN (' . implode(',', $ids) . ')'));
    }

    // ------------------------------------------------------------------ what is in use

    /** @param list<int> $ids @return list<int> */
    public function codes_in_use(array $ids): array
    {
        return $this->in_use($ids, [
            'SELECT DISTINCT rate_tax_code_id FROM {tax_rates} WHERE rate_tax_code_id IN (%s)',
            'SELECT DISTINCT sales_tax_code_id FROM {customers} WHERE deleted = 0 AND sales_tax_code_id IN (%s)',
        ], 'default_tax_code');
    }

    /** @param list<int> $ids @return list<int> */
    public function categories_in_use(array $ids): array
    {
        return $this->in_use($ids, [
            'SELECT DISTINCT rate_tax_category_id FROM {tax_rates} WHERE rate_tax_category_id IN (%s)',
            'SELECT DISTINCT tax_category_id FROM {items} WHERE deleted = 0 AND tax_category_id IN (%s)',
        ], 'default_tax_category');
    }

    /** @param list<int> $ids @return list<int> */
    public function jurisdictions_in_use(array $ids): array
    {
        return $this->in_use($ids, ['SELECT DISTINCT rate_jurisdiction_id FROM {tax_rates} WHERE rate_jurisdiction_id IN (%s)'], 'default_tax_jurisdiction');
    }

    /** @param list<int> $ids @param list<string> $queries @return list<int> */
    private function in_use(array $ids, array $queries, string $default_key): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $used = [];
        $in = implode(',', $ids);
        foreach ($queries as $sql) {
            foreach ($this->db->select(sprintf($sql, $in)) as $row) {
                $used[] = (int) array_values($row)[0];
            }
        }
        $default = $this->db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => $default_key]);
        if (is_string($default) && ctype_digit($default) && in_array((int) $default, $ids, true)) {
            $used[] = (int) $default;
        }

        return array_values(array_unique($used));
    }
}

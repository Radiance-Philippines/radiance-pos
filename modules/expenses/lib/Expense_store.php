<?php
require_once __DIR__ . '/Office_rules.php';

/**
 * The expense reads and writes on the shop's file, each write one Db::transaction().
 * Deleting marks the expenses deleted (the Deleted filter lists them; the form's Deleted box brings one back).
 */
final class Expense_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * Expense::get_info(): the expense (deleted or not) with its supplier's company, category and employee names, and
     * its branch (location_id, #211: null for the whole shop)
     */
    public function expense(int $expense_id): ?array
    {
        return $this->db->row(
            'SELECT e.*, s.company_name AS supplier_name, c.category_name, p.first_name, p.last_name
             FROM {expenses} e
             LEFT JOIN {suppliers} s ON s.person_id = e.supplier_id
             LEFT JOIN {expense_categories} c ON c.expense_category_id = e.expense_category_id
             LEFT JOIN {people} p ON p.person_id = e.employee_id
             WHERE e.expense_id = :id',
            ['id' => $expense_id]
        );
    }

    /**
     * Expense_category::get_all(0, 0, true): the categories not deleted, by name; $keep (the expense's own) stays in
     * the list even when deleted
     * @return array<int, string> id => name
     */
    public function categories(?int $keep = null): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT expense_category_id, category_name FROM {expense_categories} WHERE deleted = 0' . ($keep !== null ? ' OR expense_category_id = :keep' : '') . ' ORDER BY category_name, expense_category_id',
            $keep !== null ? ['keep' => $keep] : []
        ) as $row) {
            $out[(int) $row['expense_category_id']] = (string) $row['category_name'];
        }

        return $out;
    }

    /**
     * The branches an expense may be for (#211): the stock locations not archived, by id; $keep (the expense's own)
     * stays in the list even when archived, named "(archived)", so saving never moves it
     * @return array<int, string> id => name
     */
    public function branches(?int $keep = null): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT location_id, location_name, deleted FROM {stock_locations} WHERE deleted = 0' . ($keep !== null ? ' OR location_id = :keep' : '') . ' ORDER BY location_id',
            $keep !== null ? ['keep' => $keep] : []
        ) as $row) {
            $name = (string) $row['location_name'];
            $out[(int) $row['location_id']] = (int) $row['deleted'] !== 0 ? \Radiance\Lang::line('rpos_expenses_branch_archived', $name) : $name;
        }

        return $out;
    }

    /** A branch the form may choose (#211): a stock location not archived */
    public function branch(int $location_id): bool
    {
        return $this->db->value('SELECT 1 FROM {stock_locations} WHERE location_id = :id AND deleted = 0', ['id' => $location_id]) !== null;
    }

    /**
     * The branch a person is working at (#211: a new expense's Branch starts with it), as Cash count and the register
     * know it (#165): of the branches they sell from (not archived, by id) the one their register sells from this
     * session ($chosen, rpos_sale_location), else their first; null when they sell from none (the expense starts
     * shop-wide)
     */
    public function working_branch(int $person_id, int $chosen): ?int
    {
        $mine = array_map('intval', array_column($this->db->select(
            "SELECT s.location_id FROM {stock_locations} s JOIN {permissions} p ON p.location_id = s.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id WHERE g.person_id = :person AND p.module_id = 'sales' AND s.deleted = 0 ORDER BY s.location_id",
            ['person' => $person_id]
        ), 'location_id'));
        if ($mine === []) {
            return null;
        }

        return in_array($chosen, $mine, true) ? $chosen : $mine[0];
    }

    /** A category the form may choose (not deleted) */
    public function category(int $id): ?array
    {
        return $this->db->row('SELECT * FROM {expense_categories} WHERE expense_category_id = :id AND deleted = 0', ['id' => $id]);
    }

    /** A supplier the form may choose (not deleted, as the suggestions list them) */
    public function supplier(int $person_id): ?array
    {
        return $this->db->row('SELECT s.person_id, s.company_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.person_id = :id AND s.deleted = 0', ['id' => $person_id]);
    }

    /** An employee the form may choose (not deleted, as Employee::get_all lists them) */
    public function employee(int $person_id): ?array
    {
        return $this->db->row('SELECT person_id FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $person_id]);
    }

    /**
     * Supplier::get_search_suggestions($term, unique = true), as suppliers/suggest answered the expense form:
     * companies, then agencies, then names; at most 25
     * @return list<array{value: int, label: string}>
     */
    public function supplier_suggestions(string $term): array
    {
        $params = ['t' => Office_rules::like($term)];
        $rows = [];
        foreach ($this->db->select("SELECT s.person_id, s.company_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.company_name LIKE :t ESCAPE '!' ORDER BY s.company_name, s.person_id", $params) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => (string) $r['company_name']];
        }
        foreach ($this->db->select("SELECT DISTINCT s.person_id, s.agency_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND s.agency_name LIKE :t ESCAPE '!' AND s.agency_name IS NOT NULL ORDER BY s.agency_name, s.person_id", $params) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => (string) $r['agency_name']];
        }
        foreach ($this->db->select("SELECT s.person_id, p.first_name, p.last_name FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!' OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!') ORDER BY p.last_name, s.person_id", $params) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => $r['first_name'] . ' ' . $r['last_name']];
        }

        return array_slice($rows, 0, 25);
    }

    /**
     * Expense::save(): a new expense ($expense_id null, or not an expense) or the changed one
     * @return int the expense's id
     */
    public function save(?int $expense_id, array $expense): int
    {
        return $this->db->transaction(function (object $db) use ($expense_id, $expense): int {
            if ($expense_id !== null && $this->expense($expense_id) !== null) {
                $db->update('expenses', $expense, 'expense_id = :id', ['id' => $expense_id]);

                return $expense_id;
            }

            return $db->insert('expenses', $expense);
        });
    }

    /** Expense::delete_list(): the ticked expenses marked deleted, in one transaction */
    public function delete(array $expense_ids): int
    {
        if ($expense_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($expense_ids): int {
            $done = 0;
            foreach ($expense_ids as $id) {
                $done += $changed = $db->exec('UPDATE {expenses} SET deleted = 1 WHERE expense_id = :id AND deleted = 0', ['id' => (int) $id]);
                if ($changed > 0) {
                    \Radiance\Activity::log($db, 'expense.deleted', 'expenses', (int) $id, '#' . (int) $id, null, ['deleted' => 1]);
                }
            }

            return $done;
        });
    }

    /** The ticked archived expenses back to Active (the list's Restore), in one transaction: how many */
    public function restore(array $expense_ids): int
    {
        if ($expense_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($expense_ids): int {
            $done = 0;
            foreach ($expense_ids as $id) {
                $done += $changed = $db->exec('UPDATE {expenses} SET deleted = 0 WHERE expense_id = :id AND deleted = 1', ['id' => (int) $id]);
                if ($changed > 0) {
                    \Radiance\Activity::log($db, 'expense.restored', 'expenses', (int) $id, '#' . (int) $id, null, ['deleted' => 0]);
                }
            }

            return $done;
        });
    }
}

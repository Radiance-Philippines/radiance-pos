<?php
require_once dirname(__DIR__, 2) . '/expenses/lib/Office_rules.php';

/**
 * Expense categories (RadOSPOS controllers/Expenses_categories.php, models/Expense_category.php): the form's checks
 * and the writes, each one Db::transaction().
 * - Category Name: required (category_name_required), at most 255 characters, and not a name another category has,
 *   deleted ones included (the unique key covers them, without regard to case; RadOSPOS failed on the key with
 *   "Error adding/updating Expense Category"). Category Description: optional, at most 255 characters.
 * - Delete marks the category deleted, as RadOSPOS does, also while expenses use it: the expenses keep pointing at it
 *   (the key still holds), the expense list and reports still show its name, and the expense form keeps it as that
 *   expense's category (modules/expenses; RadOSPOS dropped it from the dropdown, so saving such an expense quietly
 *   moved it to the first category in the list).
 */
final class Expense_category_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Expense_category::get_info(): the category, not deleted, or null */
    public function category(int $expense_category_id): ?array
    {
        return $this->db->row('SELECT * FROM {expense_categories} WHERE expense_category_id = :id AND deleted = 0', ['id' => $expense_category_id]);
    }

    /** Another category (deleted ones too) has this name */
    public function name_taken(string $name, ?int $expense_category_id): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {expense_categories} WHERE category_name = :n' . ($expense_category_id !== null ? ' AND expense_category_id != :id' : ''),
            ['n' => $name] + ($expense_category_id !== null ? ['id' => $expense_category_id] : [])
        ) > 0;
    }

    /**
     * The form's fields checked
     * @param callable(string): bool $name_taken
     * @return array{category: array{category_name: string, category_description: string}, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, callable $name_taken): array
    {
        $errors = [];
        $name = Office_rules::text($post, 'category_name');
        $description = Office_rules::text($post, 'category_description');
        if (trim($name) === '') {
            $errors['category_name'] = ['category_name_required', []];
        } elseif (Office_rules::too_long($name)) {
            $errors['category_name'] = Office_rules::too_long_error('expenses_categories_name');
        } elseif ($name_taken($name)) {
            $errors['category_name'] = ['rpos_office_category_name_taken', [$name]];
        }
        if (Office_rules::too_long($description)) {
            $errors['category_description'] = Office_rules::too_long_error('expenses_categories_description');
        }

        return ['category' => ['category_name' => $name, 'category_description' => $description], 'errors' => $errors];
    }

    /**
     * Expense_category::save(): a new category ($expense_category_id null, or not a category) or the changed one
     * @return int the category's id
     */
    public function save(?int $expense_category_id, array $category): int
    {
        return $this->db->transaction(function (object $db) use ($expense_category_id, $category): int {
            if ($expense_category_id !== null && $this->category($expense_category_id) !== null) {
                $db->update('expense_categories', $category, 'expense_category_id = :id', ['id' => $expense_category_id]);

                return $expense_category_id;
            }

            return $db->insert('expense_categories', $category + ['deleted' => 0]);
        });
    }

    /** Expense_category::delete_list(): the ticked categories marked deleted, in one transaction */
    public function delete(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($ids): int {
            $done = 0;
            foreach ($ids as $id) {
                $done += $db->exec('UPDATE {expense_categories} SET deleted = 1 WHERE expense_category_id = :id AND deleted = 0', ['id' => (int) $id]);
            }

            return $done;
        });
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/expenses and modules/expenses_categories on a real SQLite shop file (tests/TaxesStoreTest.php's shop): the
 * category checks and writes, the expense writes, and the list's SQL (rows, date range, filters, search on the
 * amount, the Total row, the payments summary) run through Table_query as the screen runs it. The branch (#211): the
 * branches offered, the one a person works at, saved with the expense, the list's column and filter.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/expenses/lib/Expenses_list.php';
require_once __DIR__ . '/../modules/expenses/lib/Expense_rules.php';
require_once __DIR__ . '/../modules/expenses/lib/Expense_store.php';
require_once __DIR__ . '/../modules/expenses_categories/lib/Expense_category_store.php';

final class ExpensesStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Expense_store $store;
    private Expense_category_store $categories;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'sales', 'expenses_categories', 'expenses', 'rpos_office'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('expenses_store');
        rpos_test_live_tables($this->db);
        $this->store = new Expense_store($this->db);
        $this->categories = new Expense_category_store($this->db);
        date_default_timezone_set('Asia/Manila');
        $this->db->transaction(function (Db $db): void {
            $db->insert('people', ['person_id' => 4, 'first_name' => 'Mercury', 'last_name' => 'Drugs', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('suppliers', ['person_id' => 4, 'company_name' => 'MERCURY DRUGS', 'agency_name' => 'MERCURY', 'category' => 1, 'deleted' => 0]);
            $db->insert('people', ['person_id' => 2, 'first_name' => 'Johanna', 'last_name' => 'Maquirang', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            $db->insert('employees', ['username' => 'johanna', 'password' => 'x', 'person_id' => 2, 'deleted' => 0, 'hash_version' => 2]);
        });
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function category(string $name, string $description = ''): int
    {
        $parsed = Expense_category_store::parse(['category_name' => $name, 'category_description' => $description], fn (string $n): bool => $this->categories->name_taken($n, null));
        $this->assertSame([], $parsed['errors']);

        return $this->categories->save(null, $parsed['category']);
    }

    private function expense(string $date, int $amount, string $type, int $category, array $over = []): int
    {
        return $this->store->save(null, $over + ['date' => $date, 'amount' => $amount, 'tax_amount' => 0, 'payment_type' => $type, 'expense_category_id' => $category,
            'description' => '', 'employee_id' => 1, 'deleted' => 0, 'supplier_tax_code' => '', 'supplier_id' => null]);
    }

    /** The list's rows as the screen asks for them */
    private function rows(array $get, array $filters): array
    {
        $query = new Table_query(Expenses_list::spec($filters));
        $state = $query->state($get, 25);
        [$sql, $params] = $query->rows_sql($state);

        return $this->db->select($sql, $params);
    }

    private static function filters(string $from, string $to, array $ticks = [], string $status = 'active'): array
    {
        return ['start_date' => $from, 'end_date' => $to, 'flags' => array_merge(array_fill_keys(array_keys(Expenses_list::FILTERS), false), array_fill_keys($ticks, true)), 'status' => $status];
    }

    public function test_each_office_screen_needs_a_permission_of_its_own_module(): void
    {
        $this->db->transaction(function (Db $db): void {
            foreach (['expenses' => 108, 'expenses_categories' => 109, 'giftcards' => 90, 'cashups' => 110] as $module => $sort) {
                $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort, 'module_id' => $module]);
                $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
            }
            $db->insert('grants', ['permission_id' => 'expenses_categories', 'person_id' => 2, 'menu_group' => 'office']);
            $db->insert('grants', ['permission_id' => 'expenses', 'person_id' => 1, 'menu_group' => 'home']);
        });
        // the categories grant alone does not open Expenses (Grants::has_module now matches the permission's module)
        $this->assertFalse(\Radiance\Grants::has_module($this->db, 2, 'expenses'));
        $this->assertFalse(Office_rules::granted($this->db, 2, 'expenses'));
        $this->assertTrue(Office_rules::granted($this->db, 2, 'expenses_categories'));
        // the Expenses grant alone opens Expenses, not the categories
        $this->assertTrue(Office_rules::granted($this->db, 1, 'expenses'));
        $this->assertFalse(Office_rules::granted($this->db, 1, 'expenses_categories'));
        $this->assertFalse(Office_rules::granted($this->db, 1, 'giftcards'));
        $this->assertFalse(Office_rules::granted($this->db, 99, 'cashups'));
    }

    public function test_categories_are_saved_checked_and_deleted_softly(): void
    {
        $id = $this->category('Utilities', 'Kuryente at tubig <b>&</b>');
        $this->assertSame(['expense_category_id' => 1, 'category_name' => 'Utilities', 'category_description' => 'Kuryente at tubig <b>&</b>', 'deleted' => 0], $this->db->row('SELECT * FROM {expense_categories}'));

        // the name is unique without regard to case, deleted categories included (the unique key covers them)
        $taken = fn (string $n): bool => $this->categories->name_taken($n, null);
        $this->assertSame(['rpos_office_category_name_taken', ['UTILITIES']], Expense_category_store::parse(['category_name' => 'UTILITIES'], $taken)['errors']['category_name']);
        $this->assertSame(['category_name_required', []], Expense_category_store::parse(['category_name' => ' '], $taken)['errors']['category_name']);
        $this->assertArrayHasKey('category_description', Expense_category_store::parse(['category_name' => 'X', 'category_description' => str_repeat('x', 256)], $taken)['errors']);
        $this->assertFalse($this->categories->name_taken('Utilities', $id), 'its own name');

        // renaming keeps the id
        $this->assertSame($id, $this->categories->save($id, ['category_name' => 'Utility bills', 'category_description' => '']));
        $this->assertSame('Utility bills', $this->db->value('SELECT category_name FROM {expense_categories} WHERE expense_category_id = 1'));

        // a category in use is deleted softly: the expense still points at it, and its form keeps it
        $expense = $this->expense('2026-10-22 09:00:00', 1000, 'Cash', $id);
        $this->assertSame(1, $this->categories->delete([$id, 999]));
        $this->assertNull($this->categories->category($id));
        $this->assertTrue($this->categories->name_taken('utility bills', null));
        $this->assertSame([], $this->store->categories(), 'gone from a new expense\'s list');
        $this->assertSame([1 => 'Utility bills'], $this->store->categories($id), 'still the category of the expense that has it');
        $this->assertSame('Utility bills', $this->store->expense($expense)['category_name']);
        $this->assertSame([], $this->db->select('PRAGMA foreign_key_check'));
    }

    public function test_expenses_are_saved_updated_deleted_and_restored(): void
    {
        $cat = $this->category('Supplies');
        $id = $this->store->save(null, ['date' => '2026-10-22 14:26:49', 'amount' => 125050, 'tax_amount' => 13400, 'payment_type' => 'Cash', 'expense_category_id' => $cat,
            'description' => 'Meralco', 'employee_id' => 1, 'deleted' => 0, 'supplier_tax_code' => 'TIN-1', 'supplier_id' => 4]);
        $row = $this->store->expense($id);
        $this->assertSame(['MERCURY DRUGS', 'Supplies', 'Test', 125050, 13400], [$row['supplier_name'], $row['category_name'], $row['first_name'], (int) $row['amount'], (int) $row['tax_amount']]);

        $columns = array_flip(['date', 'amount', 'tax_amount', 'payment_type', 'expense_category_id', 'description', 'employee_id', 'deleted', 'supplier_tax_code', 'supplier_id']);
        $this->store->save($id, ['amount' => 99000, 'employee_id' => 2, 'supplier_id' => null] + array_intersect_key($row, $columns));
        $this->assertSame([99000, 2, null], array_values($this->db->row('SELECT amount, employee_id, supplier_id FROM {expenses} WHERE expense_id = :id', ['id' => $id])));

        $this->assertSame(1, $this->store->delete([$id]));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {expenses}'));
        $this->assertNotNull($this->store->expense($id), 'a deleted expense still opens, so its Deleted box can bring it back');

        $this->assertNull($this->store->supplier(99));
        $this->assertNotNull($this->store->supplier(4));
        $this->assertNotNull($this->store->employee(2));
        $this->assertNull($this->store->employee(4), 'a supplier is not an employee');
        $this->assertSame(['MERCURY DRUGS', 'MERCURY', 'Mercury Drugs'], array_column($this->store->supplier_suggestions('merc'), 'label'));
    }

    public function test_the_list_the_total_row_and_the_payments_summary(): void
    {
        $cat = $this->category('Utilities');
        $this->expense('2026-10-21 23:59:59', 100, 'Cash', $cat);
        $a = $this->expense('2026-10-22 00:00:00', 125050, 'Cash', $cat, ['tax_amount' => 13400, 'supplier_id' => 4]);
        $b = $this->expense('2026-10-22 13:00:00', 9900, 'GCash', $cat);
        $c = $this->expense('2026-10-22 23:59:59', 50000, 'Credit Card', $cat);
        $d = $this->expense('2026-10-22 10:00:00', 7000, 'Cash', $cat, ['deleted' => 1]);
        $this->expense('2026-10-23 00:00:00', 100, 'Cash', $cat);
        $day = self::filters('2026-10-22', '2026-10-22');

        $rows = $this->rows([], $day);
        $this->assertSame([$a, $b, $c], array_map('intval', array_column($rows, 'expense_id')), 'the day, not deleted, by id');
        $this->assertSame(['MERCURY DRUGS', null, null], array_column($rows, 'supplier_name'));
        $this->assertSame(['amount' => 184950, 'tax_amount' => 13400], Expenses_list::page_totals($rows));

        // Archived lists the deleted ones instead (owner, 2026-11-08: Active / Archived / All, no Deleted box)
        $this->assertSame([$d], array_map('intval', array_column($this->rows([], self::filters('2026-10-22', '2026-10-22', [], 'archived')), 'expense_id')));
        // Cash also finds GCash (a LIKE); Credit Card only the card
        $this->assertSame([$a, $b], array_map('intval', array_column($this->rows([], self::filters('2026-10-22', '2026-10-22', ['only_cash'])), 'expense_id')));
        $this->assertSame([$c], array_map('intval', array_column($this->rows([], self::filters('2026-10-22', '2026-10-22', ['only_credit'])), 'expense_id')));
        $this->assertSame([], $this->rows([], self::filters('2026-10-22', '2026-10-22', ['only_cash', 'only_credit'])), 'ticks together must all match');
        // the search: the amount as MySQL writes it, the payment type, the employee
        $this->assertSame([$a], array_map('intval', array_column($this->rows(['search' => '1250.5'], $day), 'expense_id')));
        $this->assertSame([$b], array_map('intval', array_column($this->rows(['search' => 'gcash'], $day), 'expense_id')));
        $this->assertCount(3, $this->rows(['search' => 'Test Cashier'], $day));
        // sorting by Created By works (by a column the query has)
        $this->assertCount(3, $this->rows(['sort' => 'created_by', 'order' => 'desc'], $day));
        $this->assertSame([$a, $c, $b], array_map('intval', array_column($this->rows(['sort' => 'amount', 'order' => 'desc'], $day), 'expense_id')));

        // the summary: per payment type, not the deleted one, the ticks but not the search
        [$sql, $params] = Expenses_list::summary_sql($day);
        $this->assertSame([['Cash', 1, 125050], ['Credit Card', 1, 50000], ['GCash', 1, 9900]], array_map(static fn (array $r): array => [$r['payment_type'], (int) $r['count'], (int) $r['amount']], $this->db->select($sql, $params)));
        [$sql, $params] = Expenses_list::summary_sql(self::filters('2026-10-21', '2026-10-23', ['only_cash']));
        $this->assertSame([['Cash', 3, 125250], ['GCash', 1, 9900]], array_map(static fn (array $r): array => [$r['payment_type'], (int) $r['count'], (int) $r['amount']], $this->db->select($sql, $params)));
    }

    public function test_an_expense_is_for_a_branch_or_the_whole_shop(): void
    {
        // #211: the shop's branches (1 "stock"), 2 Mandalagan, 3 archived
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Mandalagan', 'deleted' => 0]);
        $this->db->insert('stock_locations', ['location_id' => 3, 'location_name' => 'Bacolod', 'deleted' => 1]);
        $this->assertSame([1 => 'stock', 2 => 'Mandalagan'], $this->store->branches());
        $this->assertSame([1 => 'stock', 2 => 'Mandalagan', 3 => 'Bacolod (archived)'], $this->store->branches(3), 'an expense\'s own stays, named archived');
        $this->assertTrue($this->store->branch(2));
        $this->assertFalse($this->store->branch(3));
        $this->assertFalse($this->store->branch(9));

        // the branch a person works at: of the branches they sell from, the register's this session, else the first
        $this->assertNull($this->store->working_branch(2, 0), 'Johanna sells from none: shop-wide');
        $this->db->transaction(function (Db $db): void {
            if ((int) $db->value("SELECT COUNT(*) FROM {modules} WHERE module_id = 'sales'") === 0) {
                $db->insert('modules', ['name_lang_key' => 'module_sales', 'desc_lang_key' => 'module_sales_desc', 'sort' => 70, 'module_id' => 'sales']);
            }
            foreach ([1, 2, 3] as $l) {
                $db->insert('permissions', ['permission_id' => 'sales_test_' . $l, 'module_id' => 'sales', 'location_id' => $l]);
                $db->insert('grants', ['permission_id' => 'sales_test_' . $l, 'person_id' => 2, 'menu_group' => 'home']);
            }
        });
        $this->assertSame(1, $this->store->working_branch(2, 0));
        $this->assertSame(2, $this->store->working_branch(2, 2), 'the register sells from Mandalagan');
        $this->assertSame(1, $this->store->working_branch(2, 3), 'an archived branch: the first');
        $this->assertSame(1, $this->store->working_branch(2, 7), 'not theirs: the first');

        // saved with it; the list shows it and filters by it, the payments summary follows
        $cat = $this->category('Supplies');
        $lacson = $this->expense('2026-10-22 09:00:00', 1000, 'Cash', $cat, ['location_id' => 1]);
        $mandalagan = $this->expense('2026-10-22 10:00:00', 2000, 'GCash', $cat, ['location_id' => 2]);
        $shop = $this->expense('2026-10-22 11:00:00', 4000, 'Cash', $cat);
        $old = $this->expense('2026-10-22 12:00:00', 8000, 'Cash', $cat, ['location_id' => 3]);
        $this->assertSame(2, (int) $this->store->expense($mandalagan)['location_id']);
        $this->assertNull($this->store->expense($shop)['location_id'], 'none: the whole shop\'s');
        $by = static fn (array $rows): array => array_map(static fn (array $r): array => [(int) $r['expense_id'], $r['location_id'] === null ? null : (int) $r['location_id'], $r['location_name'], (int) $r['location_deleted']], $rows);
        $day = self::filters('2026-10-22', '2026-10-22');
        $this->assertSame([[$lacson, 1, 'stock', 0], [$mandalagan, 2, 'Mandalagan', 0], [$shop, null, null, 0], [$old, 3, 'Bacolod', 1]], $by($this->rows([], $day)));
        $this->assertSame([$mandalagan], array_map('intval', array_column($this->rows([], ['location' => '2'] + $day), 'expense_id')));
        $this->assertSame([$shop], array_map('intval', array_column($this->rows([], ['location' => 'shop'] + $day), 'expense_id')));
        $this->assertCount(4, $this->rows([], ['location' => ''] + $day), 'every branch');
        $this->assertSame([$lacson, $mandalagan, $old, $shop], array_map('intval', array_column($this->rows(['sort' => 'location_name', 'order' => 'desc'], $day), 'expense_id')), 'sorted by the branch\'s name, shop-wide last');
        [$sql, $params] = Expenses_list::summary_sql(['location' => '1'] + $day);
        $this->assertSame([['Cash', 1, 1000]], array_map(static fn (array $r): array => [$r['payment_type'], (int) $r['count'], (int) $r['amount']], $this->db->select($sql, $params)));
    }
}

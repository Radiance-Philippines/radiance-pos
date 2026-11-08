<?php
use PHPUnit\Framework\TestCase;

/*
 * No "Deleted" box on a record's form; a soft delete instead (owner, 2026-11-08, via the PM: "yung mga deleted na
 * checkbox pa tanggal paki gaya ng soft deletes mechanism"; his table standard): the Items, Cash counts and Expenses
 * lists show Active (the default), Archived or All (Table_list::status); Delete moves the ticked rows to Archived and
 * Restore brings them back; nothing is deleted for good; the deleted column is the same column as always.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/items/Item_rules.php';
require_once __DIR__ . '/../modules/items/Item_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_rules.php';
require_once __DIR__ . '/../modules/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/../modules/expenses/lib/Expense_store.php';

final class ArchiveRestoreTest extends TestCase
{
    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'items', 'cashups', 'expenses', 'rpos_table', 'rpos_office', 'rpos_cashups'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('archive_restore');
        rpos_test_live_tables($this->db);
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private function deleted(string $table, string $key, int $id): int
    {
        return (int) $this->db->value("SELECT deleted FROM {{$table}} WHERE $key = :id", ['id' => $id]);
    }

    public function test_the_status_a_list_shows(): void
    {
        $this->assertSame('active', Table_list::status([]));
        $this->assertSame('archived', Table_list::status(['status' => 'archived']));
        $this->assertSame('all', Table_list::status(['status' => 'all']));
        $this->assertSame('active', Table_list::status(['status' => 'deleted']), 'anything else: Active');
        $this->assertSame('items.deleted = 0', Table_list::status_where('active', 'items.deleted'));
        $this->assertSame('items.deleted = 1', Table_list::status_where('archived', 'items.deleted'));
        $this->assertNull(Table_list::status_where('all', 'items.deleted'));
        $html = Table_list::status_control('archived');
        $this->assertSame(3, substr_count($html, 'name="status"'));
        $this->assertStringContainsString('value="archived" checked', $html);
        foreach (['>Active<', '>Archived<', '>All<'] as $word) {
            $this->assertStringContainsString($word, $html);
        }
    }

    public function test_items_cash_counts_and_expenses_are_archived_and_restored_never_deleted(): void
    {
        // an item
        $item = (int) $this->db->insert('items', ['name' => 'BIOGESIC', 'category' => 'MED', 'description' => '', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $items = new Item_store($this->db, 1);
        $items->delete([$item], 'Deleted');
        $this->assertSame(1, $this->deleted('items', 'item_id', $item), 'Delete: archived');
        $this->assertSame(1, $items->restore([$item]));
        $this->assertSame(0, $this->deleted('items', 'item_id', $item), 'Restore: active again, the same row');

        // a cash count
        $cashups = new Cashup_store($this->db);
        $shift = $cashups->open_for(1, 100000, '2026-11-08 08:00:00');
        $cashups->delete([$shift]);
        $this->assertSame(1, $this->deleted('cash_up', 'cashup_id', $shift));
        $this->assertSame(1, $cashups->restore([$shift]));
        $this->assertSame(0, $this->deleted('cash_up', 'cashup_id', $shift));
        $this->assertSame(0, $cashups->restore([$shift]), 'an active one: nothing to restore');

        // an expense
        $category = (int) $this->db->insert('expense_categories', ['category_name' => 'Rent', 'category_description' => '', 'deleted' => 0]);
        $expense = (int) $this->db->insert('expenses', ['date' => '2026-11-08 09:00:00', 'amount' => 50000, 'payment_type' => 'Cash', 'expense_category_id' => $category, 'description' => '', 'employee_id' => 1, 'deleted' => 0]);
        $expenses = new Expense_store($this->db);
        $this->assertSame(1, $expenses->delete([$expense]));
        $this->assertSame(1, $this->deleted('expenses', 'expense_id', $expense));
        $this->assertSame(1, $expenses->restore([$expense]));
        $this->assertSame(0, $this->deleted('expenses', 'expense_id', $expense));

        // every step is in the activity log
        $actions = array_column($this->db->select("SELECT action FROM {rpos_activity} WHERE action IN ('item.deleted', 'item.restored', 'cashup.deleted', 'cashup.restored', 'expense.deleted', 'expense.restored') ORDER BY activity_id"), 'action');
        $this->assertSame(['item.deleted', 'item.restored', 'cashup.deleted', 'cashup.restored', 'expense.deleted', 'expense.restored'], $actions);
    }

    public function test_no_form_has_a_deleted_box_and_every_list_has_the_status_and_restore(): void
    {
        foreach (['items', 'cashups', 'expenses'] as $module) {
            $form = (string) file_get_contents(dirname(__DIR__) . "/modules/$module/views/form.php");
            $this->assertDoesNotMatchRegularExpression('/name="(is_)?deleted"|\$check\(\'is_deleted\'/', $form, "$module: no Deleted box");
            $toolbar = (string) file_get_contents(dirname(__DIR__) . "/modules/$module/views/toolbar.php");
            foreach (['Table_list::status_control(', 'data-rpos-archive', 'data-rpos-restore', "rpos_url('$module/restore')", "rpos_t('rpos_table_confirm_archive')"] as $needle) {
                $this->assertStringContainsString($needle, $toolbar, "$module: $needle");
            }
        }
        foreach (['Items_list' => 'modules/items/Items_list.php', 'Cashups_list' => 'modules/cashups/lib/Cashups_list.php', 'Expenses_list' => 'modules/expenses/lib/Expenses_list.php'] as $class => $file) {
            require_once dirname(__DIR__) . '/' . $file;
            $this->assertArrayNotHasKey('is_deleted', $class::FILTERS, "$class: no Deleted in [Select]");
        }
    }
}

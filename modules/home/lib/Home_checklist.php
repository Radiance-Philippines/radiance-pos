<?php
require_once dirname(__DIR__, 2) . '/reports/bir/Bir_machines.php';
require_once dirname(__DIR__, 2) . '/reports/bir/Bir_device.php';
require_once dirname(__DIR__, 2) . '/expenses/lib/Expense_schedules.php';

/**
 * The owner's setup checklist on Home (#158; found by the read-only sweep #151, the owner's dialog 2026-10-28: all four
 * CTA groups): for the owner or an admin (the Settings grant) only, what the shop still has to set up, each line with
 * its count and the button to where it is done; a line goes as soon as its thing is done, the card when all are.
 *   - items with no supplier (orders to suppliers, the late stock-in check);
 *   - suppliers with no email (an order cannot be emailed to them);
 *   - this PC is not one of the shop's BIR machines (only where the shop has machines);
 *   - the special discounts never checked (which categories SC / PWD / NAAC / SP cover; until then every one is);
 *   - no expense category (an expense needs one, #150);
 *   - recurring expenses due and not recorded or skipped yet (#167, lib/Expense_schedules);
 *   - people who may sell but have no branch to sell from (the register refuses them, #154).
 */
final class Home_checklist
{
    /** app_config: the owner said the special discounts' categories are right as they are (items/categories) */
    public const COVER_REVIEWED = 'rpos_cover_reviewed';

    /**
     * @param bool $system the system user: the line only it can act on (a cashier's branch, in Employees > Permissions:
     *                     core/Support::SYSTEM_ONLY) is its alone; "Use on this device" stays the owner's too
     * @return list<array{line: string, count: int, url: string, button: string, icon: string}> language keys, each line's count, its button's icon (#179)
     */
    public static function lines(object $db, bool $system = true): array
    {
        $lines = [];
        $count = static function (string $sql) use ($db): int {
            try {
                return (int) $db->value($sql);
            } catch (Throwable $e) {
                return 0;
            }
        };
        $items = $count('SELECT COUNT(*) FROM {items} WHERE deleted = 0 AND stock_type = 0 AND supplier_id IS NULL');
        if ($items > 0) {
            $lines[] = ['line' => 'rpos_home_check_items_supplier', 'count' => $items, 'url' => rpos_url('items'), 'button' => 'rpos_home_check_items_supplier_go', 'icon' => 'tag'];
        }
        $suppliers = $count("SELECT COUNT(*) FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 AND COALESCE(TRIM(p.email), '') = ''");
        if ($suppliers > 0) {
            $lines[] = ['line' => 'rpos_home_check_suppliers_email', 'count' => $suppliers, 'url' => rpos_url('suppliers'), 'button' => 'rpos_home_check_suppliers_email_go', 'icon' => 'truck'];
        }
        if (Bir_machines::ready($db) && $count('SELECT COUNT(*) FROM {rpos_machines} WHERE deleted = 0') > 0 && Bir_device::machine($db) === null) {
            $lines[] = ['line' => 'rpos_home_check_bir_device', 'count' => 1, 'url' => rpos_url('config/tab/tax'), 'button' => 'rpos_home_check_bir_device_go', 'icon' => 'monitor-check'];
        }
        $marked = $count('SELECT (SELECT COUNT(*) FROM {rpos_category_coverage}) + (SELECT COUNT(*) FROM {rpos_item_coverage})');
        if ($marked === 0 && !\Radiance\AppConfig::enabled(self::COVER_REVIEWED)) {
            $lines[] = ['line' => 'rpos_home_check_special_discounts', 'count' => 1, 'url' => rpos_url('items/categories'), 'button' => 'rpos_home_check_special_discounts_go', 'icon' => 'badge-percent'];
        }
        // the expenses' lines: while the admin has Expenses on for the shop (#326, core/Features)
        $expenses = \Radiance\Features::on('expenses');
        if ($expenses && $count('SELECT COUNT(*) FROM {expense_categories} WHERE deleted = 0') === 0) {
            $lines[] = ['line' => 'rpos_home_check_expense_category', 'count' => 1, 'url' => rpos_url('expenses_categories'), 'button' => 'rpos_home_check_expense_category_go', 'icon' => 'folder-plus'];
        }
        $due = $expenses ? count((new Expense_schedules($db))->due(date('Y-m-d'))) : 0;
        if ($due > 0) {
            $lines[] = ['line' => 'rpos_home_check_expenses_due', 'count' => $due, 'url' => rpos_url('expenses'), 'button' => 'rpos_home_check_expenses_due_go', 'icon' => 'wallet'];
        }
        $no_branch = $count("SELECT COUNT(*) FROM {employees} e WHERE e.deleted = 0" . \Radiance\Support::not_sql($db, 'e.person_id') . "
            AND EXISTS (SELECT 1 FROM {grants} g WHERE g.person_id = e.person_id AND g.permission_id = 'sales')
            AND NOT EXISTS (SELECT 1 FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id
                            JOIN {stock_locations} s ON s.location_id = p.location_id AND s.deleted = 0
                            WHERE g.person_id = e.person_id AND p.module_id = 'sales' AND p.location_id IS NOT NULL)");
        if ($system && $no_branch > 0) {
            $lines[] = ['line' => 'rpos_home_check_no_branch', 'count' => $no_branch, 'url' => rpos_url('employees'), 'button' => 'rpos_home_check_no_branch_go', 'icon' => 'id-card'];
        }

        return $lines;
    }
}

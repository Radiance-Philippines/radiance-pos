<?php
/* Unit tests run without a shop: core/ only, plus modules/db for its SQL helpers (no connection is opened). */
define('DB_PREFIX', 'shop_');
require __DIR__ . '/../core/autoload.php';
require __DIR__ . '/../modules/db/Db.php';

/**
 * migrations/0003 to 0007, 0009, 0010, 0013 to 0018 and 0020 (live updates, staff chat, its files and mentions, its people
 * mentioned, the suppliers' BIR details, orders to suppliers, the special-discount buyers, the BIR machines, the cash
 * counted by denomination, the void reasons, the activity log and the locks of a completed sale, which goods the special
 * discounts cover, the VAT-exempt suggestions answered, who is online in the chat, the cash count's shifts, the BIR
 * history kept per closed day) on a test shop file, with the tests' shop_ prefix (also on the shop tables a migration
 * refers to: a key, a trigger)
 */
/**
 * migrations/0012 ("See the whole shop's sales", #96) on a test shop file with the tests' shop_ prefix, once its
 * employees and grants are in (as tools/migrate.php meets a shop that has them): the shop's managers are given it
 */
function rpos_test_shop_sales_migration(object $db): void
{
    $tables = ['"permissions"', '"grants"', '"modules"', '"employees"'];
    $sql = str_replace($tables, array_map(static fn (string $t): string => '"shop_' . substr($t, 1), $tables), (string) file_get_contents(__DIR__ . '/../migrations/0012_sales_all.sql'));
    $db->pdo()->exec($sql);
}

/**
 * A test's fixture written into a completed sale as if it had been rung so (another cashier, an invoice number from
 * before): the sale locks of migrations/0014 (#97) are lifted for $change only, then put back as they were
 */
function rpos_test_unlocked(object $db, callable $change): void
{
    $pdo = $db instanceof PDO ? $db : $db->pdo();
    $locks = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%\\_\\_locked\\_%' ESCAPE '\\'")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (array_keys($locks) as $name) {
        $pdo->exec('DROP TRIGGER "' . $name . '"');
    }
    try {
        $change();
    } finally {
        foreach ($locks as $sql) {
            $pdo->exec($sql);
        }
    }
}

/**
 * migrations/0019 (the Operations heatmap's grant, #112) on a test shop file with the tests' shop_ prefix, after 0012:
 * whoever holds Transactions and "See the whole shop's sales" is given it
 */
function rpos_test_operations_migration(object $db): void
{
    $tables = ['"permissions"', '"grants"', '"modules"', '"employees"'];
    $sql = str_replace($tables, array_map(static fn (string $t): string => '"shop_' . substr($t, 1), $tables), (string) file_get_contents(__DIR__ . '/../migrations/0019_operations_report.sql'));
    $db->pdo()->exec($sql);
}

function rpos_test_live_tables(object $db): void
{
    $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
    foreach (['0003_live_messaging.sql', '0004_chat_files_mentions.sql', '0005_chat_people.sql', '0006_bir_suppliers.sql', '0007_supplier_orders.sql', '0009_discount_buyers.sql', '0010_machines.sql', '0013_cash_counts.sql', '0014_void_reasons.sql', '0015_discount_coverage.sql', '0016_vat_exempt_suggestions.sql', '0017_presence.sql', '0018_cash_shifts.sql', '0020_bir_days.sql', '0022_supplier_papers.sql', '0023_certification.sql', '0024_cash_count_branch.sql', '0025_cash_count_gcash.sql', '0026_recurring_expenses.sql', '0027_phones.sql', '0028_time_clock.sql', '0029_push.sql', '0030_register_view.sql', '0031_receiving_drafts.sql', '0032_receiving_draft_pages.sql', '0033_receivings_edit.sql', '0034_phone_approval.sql', '0035_receiving_dr_links.sql', '0036_clock_wifi.sql', '0037_notice_targets.sql', '0038_expense_branches.sql', '0039_ewallets.sql', '0040_tutorial_progress.sql', '0042_cash_moves.sql', '0045_kits.sql', '0051_item_scan_photos.sql', '0054_sale_returns.sql', '0074_table_areas.sql', '0075_table_orders.sql'] as $file) {
        $sql = str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $file));
        // a later migration's own sync triggers (0045's, tools/sync-triggers.php) need the sync's tables (0041), which
        // these test shops don't have: the tables and rows only
        $triggers = strpos($sql, "\nCREATE TRIGGER IF NOT EXISTS \"shop_rpos_sync__");
        if ($triggers !== false) {
            $sql = substr($sql, 0, $triggers);
        }
        $sql = (string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], $sql);
        $db->pdo()->exec($sql);
    }
}

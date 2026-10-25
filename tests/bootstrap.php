<?php
/* Unit tests run without a shop: core/ only, plus modules/db for its SQL helpers (no connection is opened). */
define('DB_PREFIX', 'ospos_');
require __DIR__ . '/../core/autoload.php';
require __DIR__ . '/../modules/db/Db.php';

/**
 * migrations/0003 to 0007, 0009, 0010, 0013 and 0015 (live updates, staff chat, its files and mentions, its people mentioned,
 * the suppliers' BIR details, orders to suppliers, the special-discount buyers, the BIR machines, the cash counted by
 * denomination, which goods the special discounts cover) on a test shop file, with
 * the tests' ospos_ prefix (also on the OSPOS table a migration's key refers to)
 */
/**
 * migrations/0012 ("See the whole shop's sales", #96) on a test shop file with the tests' ospos_ prefix, once its
 * employees and grants are in (as tools/migrate.php meets a shop that has them): the shop's managers are given it
 */
function rpos_test_shop_sales_migration(object $db): void
{
    $tables = ['"permissions"', '"grants"', '"modules"', '"employees"'];
    $sql = str_replace($tables, array_map(static fn (string $t): string => '"ospos_' . substr($t, 1), $tables), (string) file_get_contents(__DIR__ . '/../migrations/0012_sales_all.sql'));
    $db->pdo()->exec($sql);
}

/**
 * migrations/0018 (the Operations heatmap's grant, #112) on a test shop file with the tests' ospos_ prefix, after 0012:
 * whoever holds Transactions and "See the whole shop's sales" is given it
 */
function rpos_test_operations_migration(object $db): void
{
    $tables = ['"permissions"', '"grants"', '"modules"', '"employees"'];
    $sql = str_replace($tables, array_map(static fn (string $t): string => '"ospos_' . substr($t, 1), $tables), (string) file_get_contents(__DIR__ . '/../migrations/0018_operations_report.sql'));
    $db->pdo()->exec($sql);
}

function rpos_test_live_tables(object $db): void
{
    foreach (['0003_live_messaging.sql', '0004_chat_files_mentions.sql', '0005_chat_people.sql', '0006_bir_suppliers.sql', '0007_supplier_orders.sql', '0009_discount_buyers.sql', '0010_machines.sql', '0013_cash_counts.sql', '0015_discount_coverage.sql'] as $file) {
        $sql = str_replace(['"rpos_', 'REFERENCES "sales"'], ['"ospos_rpos_', 'REFERENCES "ospos_sales"'], (string) file_get_contents(__DIR__ . '/../migrations/' . $file));
        $db->pdo()->exec($sql);
    }
}

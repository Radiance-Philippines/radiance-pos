<?php
/* Unit tests run without a shop: core/ only, plus modules/db for its SQL helpers (no connection is opened). */
define('DB_PREFIX', 'ospos_');
require __DIR__ . '/../core/autoload.php';
require __DIR__ . '/../modules/db/Db.php';

/**
 * migrations/0003 to 0007, 0009, 0010, 0013 and 0014 (live updates, staff chat, its files and mentions, its people mentioned, the
 * suppliers' BIR details, orders to suppliers, the special-discount buyers, the BIR machines, the cash counted by denomination,
 * the void reasons, the activity log and the locks of a completed sale) on a test shop file, with the tests' ospos_ prefix
 * (also on the OSPOS tables a migration refers to: a key, a trigger)
 */
function rpos_test_live_tables(object $db): void
{
    $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
    foreach (['0003_live_messaging.sql', '0004_chat_files_mentions.sql', '0005_chat_people.sql', '0006_bir_suppliers.sql', '0007_supplier_orders.sql', '0009_discount_buyers.sql', '0010_machines.sql', '0013_cash_counts.sql', '0014_void_reasons.sql'] as $file) {
        $sql = str_replace('"rpos_', '"ospos_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $file));
        $sql = (string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], $sql);
        $db->pdo()->exec($sql);
    }
}

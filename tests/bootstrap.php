<?php
/* Unit tests run without a shop: core/ only, plus modules/db for its SQL helpers (no connection is opened). */
define('DB_PREFIX', 'ospos_');
require __DIR__ . '/../core/autoload.php';
require __DIR__ . '/../modules/db/Db.php';

/** migrations/0003 (live updates and staff chat) on a test shop file, with the tests' ospos_ prefix */
function rpos_test_live_tables(object $db): void
{
    $db->pdo()->exec(str_replace('"rpos_', '"ospos_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/0003_live_messaging.sql')));
}

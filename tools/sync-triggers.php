#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/sync-triggers.php: write migrations/0041_device_sync.sql's triggers again from the schema (radiance-pos-apps#6,
 * P2.4; core/Sync/Triggers, core/Sync/Tables). Run it after a migration adds a table or a column, or after the sync's
 * table list changes; tests/SyncTriggersTest fails until the migration's triggers match.
 *
 *   php tools/sync-triggers.php [--check]          --check: exit 1 when the file would change, write nothing
 *   php tools/sync-triggers.php --tables=a,b       print (write nothing) the DROP and CREATE of those tables' triggers,
 *                                                  from the schema every migration leaves
 *   php tools/sync-triggers.php --tables=a --create   print only the CREATE (a table a later migration makes)
 *
 * A later migration that DROPs or RENAMEs a column of a synced table must DROP that table's three rpos_sync__<table>__*
 * triggers before its ALTER (they name every column: SQLite refuses the ALTER otherwise) and CREATE them again after:
 * write the ALTER in the new migration, then run this with --tables=<table> and paste what it prints around it (the
 * DROP lines before the ALTER, the CREATE after). A table a later migration CREATEs gets its three triggers in that
 * migration (or one after it): write its CREATE TABLE, then run this with --tables=<table> --create and paste what it
 * prints after it; tests/SyncTriggersTest checks every synced table of the migrated schema has exactly its triggers.
 * Since migrations/0052 (#330) a shop has the triggers only while a device is paired: tools/migrate.php settles them
 * after every migration (core/Sync/Triggers::settle), so such a migration's CREATE is taken out again on a shop without
 * a device, and a pairing makes them all from the shop's schema (Triggers::create: the same text as this tool's).
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../core/autoload.php';

$migrations = dirname(__DIR__) . '/migrations';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--tables=')) {
        $tables = array_values(array_filter(array_map('trim', explode(',', substr($arg, strlen('--tables=')))), static fn (string $t): bool => $t !== ''));
        echo \Radiance\Sync\Triggers::replace(\Radiance\Sync\Triggers::schema_all($migrations), $tables, !in_array('--create', $argv, true));
        exit(0);
    }
}
$file = $migrations . '/0041_device_sync.sql';
$text = (string) file_get_contents($file);
$next = \Radiance\Sync\Triggers::migration($text, \Radiance\Sync\Triggers::schema($migrations));
if (in_array('--check', $argv, true)) {
    echo $next === $text ? "up to date\n" : "the triggers differ: run php tools/sync-triggers.php\n";
    exit($next === $text ? 0 : 1);
}
file_put_contents($file, $next);
echo 'written: ' . substr_count($next, 'CREATE TRIGGER') . " triggers\n";

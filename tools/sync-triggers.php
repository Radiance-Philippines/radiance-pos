#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/sync-triggers.php: write migrations/0041_device_sync.sql's triggers again from the schema (radiance-pos-apps#6,
 * P2.4; core/Sync/Triggers, core/Sync/Tables). Run it after a migration adds a table or a column, or after the sync's
 * table list changes; tests/SyncTriggersTest fails until the migration's triggers match.
 *
 *   php tools/sync-triggers.php [--check]      --check: exit 1 when the file would change, write nothing
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../core/autoload.php';

$file = dirname(__DIR__) . '/migrations/0041_device_sync.sql';
$text = (string) file_get_contents($file);
$next = \Radiance\Sync\Triggers::migration($text, \Radiance\Sync\Triggers::schema(dirname(__DIR__) . '/migrations'));
if (in_array('--check', $argv, true)) {
    echo $next === $text ? "up to date\n" : "the triggers differ: run php tools/sync-triggers.php\n";
    exit($next === $text ? 0 : 1);
}
file_put_contents($file, $next);
echo 'written: ' . substr_count($next, 'CREATE TRIGGER') . " triggers\n";

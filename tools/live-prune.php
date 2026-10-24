#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/live-prune.php: the nightly clean-up of a shop's live updates (core/Events, #28): the events older than
 * Events::KEEP_DAYS days go, in batches (Db::in_batches' rule: a cashier's sale never waits long). Event ids are never
 * reused (AUTOINCREMENT), so a browser that comes back later simply finds nothing older.
 *   php tools/live-prune.php <pos.sqlite>          deploy/snapshot-all.sh runs it for every shop after its snapshot
 * Exit 0 done (or no events table yet), 1 an error.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$file = $argv[1] ?? '';
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "usage: php tools/live-prune.php <pos.sqlite>\n");
    exit(1);
}
try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (['journal_mode = WAL', 'synchronous = FULL', 'busy_timeout = 5000', 'foreign_keys = ON', 'wal_autocheckpoint = 1000'] as $pragma) {
        $db->exec("PRAGMA $pragma");
    }
    if ((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_events'")->fetchColumn() === 0) {
        echo "no events table\n";
        exit(0);
    }
    require_once dirname(__DIR__) . '/core/Events.php';
    $before = date('Y-m-d H:i:s', time() - Radiance\Events::KEEP_DAYS * 86400);
    $gone = 0;
    $delete = $db->prepare('DELETE FROM rpos_events WHERE event_id IN (SELECT event_id FROM rpos_events WHERE created_at < ? ORDER BY event_id LIMIT 500)');
    do {
        $db->exec('BEGIN IMMEDIATE');
        $delete->execute([$before]);
        $n = $delete->rowCount();
        $db->exec('COMMIT');
        $gone += $n;
        if ($n > 0) {
            usleep(20000);
        }
    } while ($n > 0);
    echo "events pruned: $gone\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'live-prune: ' . $e->getMessage() . "\n");
    exit(1);
}

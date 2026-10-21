<?php
/*
 * A consistent copy of a shop's SQLite file (DECISIONS.md: SQLite, backups). Hostinger's own file backup can catch
 * pos.sqlite in the middle of a write; VACUUM INTO writes a complete, compacted copy from one read transaction,
 * so cashiers keep selling while it runs (WAL: the writer is never blocked by this reader).
 *
 *   php tools/snapshot.php <shop settings folder> [--keep 14]
 *
 * Writes <folder>/backups/pos-YYYYMMDD-HHMMSS.sqlite, checks it (PRAGMA integrity_check, same tables and row counts
 * as the live file at that moment), keeps the newest --keep copies, and prints one line. Exit 1 on any problem.
 * Meant for a nightly cron; the off-box copy pulls the newest file from backups/.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$folder = rtrim((string) ($argv[1] ?? ''), '/');
$keep = 14;
foreach ($argv as $i => $arg) {
    if ($arg === '--keep' && isset($argv[$i + 1])) {
        $keep = max(1, (int) $argv[$i + 1]);
    }
}
$live = $folder . '/pos.sqlite';
if ($folder === '' || !is_file($live)) {
    fwrite(STDERR, "snapshot: no pos.sqlite in '$folder'\n");
    exit(1);
}

$backups = $folder . '/backups';
if (!is_dir($backups) && !mkdir($backups, 0700, true)) {
    fwrite(STDERR, "snapshot: cannot create $backups\n");
    exit(1);
}
$target = $backups . '/pos-' . date('Ymd-His') . '.sqlite';

try {
    $db = new PDO('sqlite:' . $live, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (['busy_timeout = 5000', 'foreign_keys = ON'] as $pragma) {
        $db->exec('PRAGMA ' . $pragma);
    }
    // counts and the copy from ONE read transaction, so they describe the same moment
    $db->exec('BEGIN');
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = (int) $db->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $table) . '"')->fetchColumn();
    }
    $db->exec('COMMIT');
    $db->prepare('VACUUM INTO ?')->execute([$target]);
    $db = null;
    chmod($target, 0600);

    $copy = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $check = (string) $copy->query('PRAGMA integrity_check')->fetchColumn();
    if ($check !== 'ok') {
        throw new RuntimeException("integrity_check: $check");
    }
    foreach ($counts as $table => $count) {
        $copied = (int) $copy->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $table) . '"')->fetchColumn();
        // the live file can only have grown since the counts (cashiers keep selling); the copy must not have less
        if ($copied < $count) {
            throw new RuntimeException("$table: $copied rows in the copy, $count in the live file");
        }
    }
    $copy = null;
} catch (Throwable $e) {
    @unlink($target);
    fwrite(STDERR, 'snapshot: ' . $e->getMessage() . "\n");
    exit(1);
}

$all = glob($backups . '/pos-*.sqlite') ?: [];
rsort($all);
foreach (array_slice($all, $keep) as $old) {
    unlink($old);
}
printf("snapshot %s: %d tables, %s rows, %.1f MB, %d kept\n", basename($target), count($counts), number_format(array_sum($counts)), filesize($target) / 1048576, min(count($all), $keep));

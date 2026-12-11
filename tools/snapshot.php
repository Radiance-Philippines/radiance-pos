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
 * A backup the admin asked to keep (admin.radianceph.com, run/backups/keep/<slug>.json; #98) is never one the rolling
 * window drops; the window is still the newest --keep of the others. Then the shop's list for the admin is written
 * (core/Backups: run/backups/<slug>.json and index.json), how the run went included, a failed one too.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/Backups.php';

/** The shop's list for the admin, after a run; a list that cannot be written never fails the backup itself */
function rpos_snapshot_listing(string $folder, int $keep, array $last_run, array $fresh = []): void
{
    $home = dirname($folder, 2);
    $slug = basename($folder);
    if (preg_match(Radiance\Backups::SLUG, $slug) !== 1 || basename(dirname($folder)) !== 'tenants') {
        return;
    }
    try {
        Radiance\Backups::write($home, Radiance\Backups::listing($home, $slug, $keep, Radiance\Backups::read($home, $slug), $fresh, $last_run));
    } catch (Throwable $e) {
        fwrite(STDERR, 'snapshot: the list for the admin: ' . $e->getMessage() . "\n");
    }
}

$folder = rtrim((string) ($argv[1] ?? ''), '/');
$keep = Radiance\Backups::KEEP;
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
    $check_start = hrtime(true);
    $check = (string) $copy->query('PRAGMA integrity_check')->fetchColumn();
    $check_ms = (int) round((hrtime(true) - $check_start) / 1e6);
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
    rpos_snapshot_listing($folder, $keep, ['at' => gmdate('c'), 'ok' => false, 'file' => null, 'message' => mb_substr($e->getMessage(), 0, 300)]);
    exit(1);
}

// the rolling window: the newest --keep copies, not counting the ones the admin keeps (they stay as they are)
$all = Radiance\Backups::files($folder);
$kept = Radiance\Backups::kept(dirname($folder, 2), basename($folder));
// removed under the shop's keep lock, the keep list read again first: a backup the admin keeps meanwhile stays
$dropped = Radiance\Backups::roll_off(dirname($folder, 2), basename($folder), Radiance\Backups::rolled_off($all, $kept, $keep));
$kept = Radiance\Backups::kept(dirname($folder, 2), basename($folder));
$held = count(array_intersect($all, array_keys($kept)));
$line = sprintf("snapshot %s: %d tables, %s rows, %.1f MB, %d kept%s", basename($target), count($counts), number_format(array_sum($counts)), filesize($target) / 1048576,
    count($all) - count($dropped) - $held, $held > 0 ? ' + ' . $held . ' kept by the admin' : '');
rpos_snapshot_listing($folder, $keep, ['at' => gmdate('c'), 'ok' => true, 'file' => basename($target), 'message' => $line],
    [basename($target) => ['result' => 'ok', 'kind' => 'integrity_check', 'at' => gmdate('c'), 'ms' => $check_ms]]);
echo $line, "\n";

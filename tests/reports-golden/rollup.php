<?php
/*
 * Roll-up proof (phase 2, owner: "daily + monthly roll up"): on a COPY of a shop's SQLite file (never the original),
 * apply migrations/0002_report_rollups.sql, build the roll-ups, and check that every run of the matrix gives
 * byte-identical JSON with the roll-ups and with --no-rollup; then edit the copy (move a sale to another day, change
 * a payment, delete a sale), check again while the edited days are dirty (read live), rebuild, check again.
 *
 *   php tests/reports-golden/rollup.php --dataset=pgt [--db=pos.sqlite] [--bin=rpos-report] [--filter=text]
 *       [--work=dir] [--keep] [--threads=2] [--skip-edits]
 *
 * Prints the build time and the runs compared; the headline (2 years of summary sales) is timed live and rolled up.
 */
$opts = getopt('', array('dataset:', 'db:', 'bin:', 'filter:', 'work:', 'keep', 'threads:', 'skip-edits'));
$dataset = $opts['dataset'] ?? '';
if (!preg_match('/^[a-z0-9_]+$/', $dataset)) {
    fwrite(STDERR, "usage: rollup.php --dataset=pgt [--db=pos.sqlite] [--bin=rpos-report] [--filter=text] [--work=dir]\n");
    exit(2);
}
$home = getenv('HOME');
$root = dirname(__DIR__, 2);
$fix_root = getenv('FIXTURES') ?: $home . '/.local/share/radiance-pos-bench/report-fixtures';
$default_db = array('pgt' => $fix_root . '/pgt.sqlite', 'hss' => $home . '/.local/share/radiance-pos-bench/hss/pos.sqlite');
$src = $opts['db'] ?? ($default_db[$dataset] ?? '');
$bin = $opts['bin'] ?? $root . '/reports/target/release/rpos-report';
$threads = (int) ($opts['threads'] ?? 2);
$work = $opts['work'] ?? $fix_root . '/rollup-work';
$matrix = json_decode((string) file_get_contents(__DIR__ . '/matrix/' . $dataset . '.json'), true);
if (!is_file($src) || !is_executable($bin) || !is_array($matrix)) {
    fwrite(STDERR, "rollup.php: need the dataset file ($src), the engine ($bin) and the matrix\n");
    exit(2);
}
@mkdir($work, 0700, true);
$db = $work . '/' . $dataset . '.sqlite';
foreach (array('', '-wal', '-shm') as $sfx) {
    @unlink($db . $sfx);
}
// a consistent copy (VACUUM INTO reads one snapshot of the original, read-only)
$ro = new PDO('sqlite:' . $src, null, null, array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY));
$ro->exec('VACUUM INTO ' . $ro->quote($db));
$ro = null;
$pdo = new PDO('sqlite:' . $db);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
$pdo->exec((string) file_get_contents($root . '/migrations/0002_report_rollups.sql'));
// applying it twice is harmless (IF NOT EXISTS / OR IGNORE)
$pdo->exec((string) file_get_contents($root . '/migrations/0002_report_rollups.sql'));
$today = substr($matrix['now'], 0, 10);

function sh(string $cmd): string
{
    return (string) shell_exec($cmd . ' 2>&1');
}

function build(string $bin, string $db, string $today): array
{
    $t = microtime(true);
    $out = sh('nice -n 10 ' . escapeshellarg($bin) . ' rollup --db ' . escapeshellarg($db) . ' --today ' . escapeshellarg($today));
    $j = json_decode($out, true);
    if (!is_array($j) || !isset($j['days_built'])) {
        fwrite(STDERR, "rollup build failed: $out\n");
        exit(1);
    }
    $j['wall_ms'] = round((microtime(true) - $t) * 1000);
    return $j;
}

function answer(string $bin, string $db, array $run, int $threads, bool $rollup): array
{
    $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($run['report']) . ' --db ' . escapeshellarg($db) . ' --params '
        . escapeshellarg(json_encode($run['params'])) . ' --threads ' . $threads . ($rollup ? '' : ' --no-rollup');
    $out = trim(sh($cmd));
    $ms = preg_match('/"timing_ms":([0-9.]+)\}$/', $out, $m) ? (float) $m[1] : null;
    return array(preg_replace('/,"timing_ms":[0-9.]+\}$/', '}', $out), $ms);
}

/** Every run (of a filter) with and without the roll-ups: the differences */
function check(string $bin, string $db, array $runs, int $threads, string $label): int
{
    $diff = 0;
    $n = 0;
    foreach ($runs as $run) {
        $n++;
        [$a] = answer($bin, $db, $run, $threads, true);
        [$b] = answer($bin, $db, $run, $threads, false);
        if ($a !== $b || strpos($a, '{"error"') === 0 && strpos($b, '{"error"') !== 0) {
            $diff++;
            if ($diff <= 10) {
                echo "  DIFFERENT ($label): {$run['id']}\n";
            }
        }
    }
    echo "$label: $n runs, " . ($diff === 0 ? 'all byte-identical with and without roll-ups' : "$diff DIFFERENT") . "\n";
    return $diff;
}

$runs = array_values(array_filter($matrix['runs'], fn ($r) => !isset($opts['filter']) || strpos($r['id'], $opts['filter']) !== false));
$last = (int) substr($matrix['now'], 0, 4);
$two = array('start_date' => ($last - 2) . '-01-01', 'end_date' => ($last - 1) . '-12-31', 'sale_type' => 'complete', 'location_id' => 'all');
$runs[] = array('id' => 'summary_sales.two_years', 'report' => 'summary_sales', 'params' => $two);
$runs[] = array('id' => 'summary_items.two_years', 'report' => 'summary_items', 'params' => $two);

$b1 = build($bin, $db, $today);
printf("%s: roll-ups built in %.1f s: %d days, %d months\n", $dataset, $b1['wall_ms'] / 1000, $b1['days_built'], $b1['months_built']);
$b2 = build($bin, $db, $today);
printf("%s: a second build (nothing changed) in %.2f s: %d days, %d months\n", $dataset, $b2['wall_ms'] / 1000, $b2['days_built'], $b2['months_built']);
$fail = check($bin, $db, $runs, $threads, "$dataset built");

// the headline: two years of summary sales, live and rolled up
foreach (array('summary_sales', 'summary_items') as $r) {
    $run = array('report' => $r, 'params' => $two);
    $live = $roll = INF;
    for ($i = 0; $i < 3; $i++) {
        $live = min($live, answer($bin, $db, $run, $threads, false)[1]);
        $roll = min($roll, answer($bin, $db, $run, $threads, true)[1]);
    }
    printf("  %s %s..%s: live %.0f ms, rolled up %.0f ms\n", $r, $two['start_date'], $two['end_date'], $live, $roll);
}

if (!isset($opts['skip-edits'])) {
    // edits on the copy: a sale moved to another month, a payment changed, a sale deleted
    $q = fn ($sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $month = substr($matrix['ranges']['month'][0], 0, 7);
    $year = substr($matrix['ranges']['year'][0], 0, 4);
    $moved = $q("SELECT sale_id, sale_time FROM sales WHERE sale_time LIKE '$month-%' AND sale_status = 0 ORDER BY sale_id LIMIT 1")[0];
    $target = ($year) . '-02-11 10:11:12';
    $pdo->prepare('UPDATE sales SET sale_time = ? WHERE sale_id = ?')->execute(array($target, $moved['sale_id']));
    $paid = $q("SELECT payment_id, sale_id FROM sales_payments p WHERE EXISTS (SELECT 1 FROM sales s WHERE s.sale_id = p.sale_id AND s.sale_time LIKE '$year-03-%') ORDER BY payment_id LIMIT 1")[0];
    $pdo->prepare("UPDATE sales_payments SET payment_amount = payment_amount + 1234, payment_type = 'GCash' WHERE payment_id = ?")->execute(array($paid['payment_id']));
    $gone = $q("SELECT sale_id FROM sales WHERE sale_time LIKE '$year-04-%' ORDER BY sale_id LIMIT 1")[0]['sale_id'];
    $pdo->beginTransaction();
    foreach (array('sales_items_taxes', 'sales_items', 'sales_payments', 'sales_taxes', 'sales_reward_points', 'customers_points', 'attribute_links') as $t) {
        $pdo->prepare("DELETE FROM $t WHERE sale_id = ?")->execute(array($gone));
    }
    $pdo->prepare('DELETE FROM sales WHERE sale_id = ?')->execute(array($gone));
    $pdo->commit();
    $dirty = $q('SELECT day, n FROM rollup_dirty ORDER BY day');
    echo "edits: sale {$moved['sale_id']} moved {$moved['sale_time']} -> $target, payment {$paid['payment_id']} changed, sale $gone deleted; dirty days: "
        . implode(', ', array_map(fn ($d) => $d['day'], $dirty)) . "\n";
    // after the edits only the reports that read roll-ups can differ (detailed, specific and inventory reports never do)
    $runs = array_values(array_filter($runs, fn ($r) => preg_match('/^(graphical_)?summary_/', $r['report'])));
    $fail += check($bin, $db, $runs, $threads, "$dataset edited, dirty (read live)");
    $b3 = build($bin, $db, $today);
    printf("%s: rebuilt after the edits in %.2f s: %d days, %d months\n", $dataset, $b3['wall_ms'] / 1000, $b3['days_built'], $b3['months_built']);
    $left = (int) $pdo->query("SELECT COUNT(*) FROM rollup_dirty WHERE day < '$today'")->fetchColumn();
    echo "  dirty closed days left: $left\n";
    $fail += check($bin, $db, $runs, $threads, "$dataset edited, rebuilt");
}
$pdo = null;
if (!isset($opts['keep'])) {
    foreach (array('', '-wal', '-shm') as $sfx) {
        @unlink($db . $sfx);
    }
}
exit($fail === 0 ? 0 : 1);

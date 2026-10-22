<?php
/*
 * Sharding proof: every run of a matrix gives byte-identical JSON with --threads 1 and with --threads 2 and 3
 * (timing_ms left out, it is the only field allowed to differ).
 *
 *   php tests/reports-golden/threads.php --dataset=hss [--db=pos.sqlite] [--bin=rpos-report] [--filter=text]
 *       [--threads=2,3] [--extra=two_years] [--options="--no-rollup"]
 *
 * --extra=two_years adds the owner's headline case (summary and detailed sales over the two full calendar years
 * before the dataset's last year). Prints the runs compared, the differences, and the time per thread count.
 */
$opts = getopt('', array('dataset:', 'db:', 'bin:', 'filter:', 'threads:', 'extra:', 'options:'));
$dataset = $opts['dataset'] ?? '';
if (!preg_match('/^[a-z0-9_]+$/', $dataset)) {
    fwrite(STDERR, "usage: threads.php --dataset=hss [--db=pos.sqlite] [--bin=rpos-report] [--filter=text] [--threads=2,3]\n");
    exit(2);
}
$home = getenv('HOME');
$root = dirname(__DIR__, 2);
$fix_root = getenv('FIXTURES') ?: $home . '/.local/share/radiance-pos-bench/report-fixtures';
$default_db = array('pgt' => $fix_root . '/pgt.sqlite', 'hss' => $home . '/.local/share/radiance-pos-bench/hss/pos.sqlite');
$db = $opts['db'] ?? ($default_db[$dataset] ?? '');
$bin = $opts['bin'] ?? null;
foreach ($bin ? array($bin) : array($root . '/bin/rpos-report', $root . '/reports/target/release/rpos-report', $root . '/reports/target/debug/rpos-report') as $b) {
    if (is_executable($b)) {
        $bin = $b;
        break;
    }
}
$counts = array_map('intval', explode(',', $opts['threads'] ?? '2,3'));
$extra_opts = $opts['options'] ?? '';
$matrix = json_decode((string) file_get_contents(__DIR__ . '/matrix/' . $dataset . '.json'), true);
$runs = $matrix['runs'];
if (($opts['extra'] ?? '') === 'two_years') {
    $last = (int) substr($matrix['now'], 0, 4);
    $y0 = $last - 2;
    $y1 = $last - 1;
    foreach (array('summary_sales', 'detailed_sales') as $r) {
        $runs[] = array('id' => "$r.two_years.complete.all", 'report' => $r, 'params' => array('start_date' => "$y0-01-01",
            'end_date' => "$y1-12-31", 'sale_type' => 'complete', 'location_id' => 'all', 'now' => $matrix['now']));
    }
}

function run_engine(string $bin, string $report, array $params, string $db, int $threads, string $extra): array
{
    $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($report) . ' --db ' . escapeshellarg($db) . ' --params '
        . escapeshellarg(json_encode($params)) . ' --threads ' . $threads . ($extra !== '' ? ' ' . $extra : '') . ' 2>&1';
    $t = microtime(true);
    $out = (string) shell_exec($cmd);
    $ms = (microtime(true) - $t) * 1000;
    $decoded = json_decode($out, true);
    $engine_ms = is_array($decoded) ? ($decoded['timing_ms'] ?? null) : null;
    // the answer without its timing, byte for byte
    $body = preg_replace('/,"timing_ms":[0-9.]+\}\s*$/', '}', trim($out));
    return array($body, $ms, $engine_ms);
}

$diff = 0;
$n = 0;
$time = array();
foreach ($runs as $run) {
    if (isset($opts['filter']) && strpos($run['id'], $opts['filter']) === false) {
        continue;
    }
    $n++;
    [$one, $ms1, $e1] = run_engine($bin, $run['report'], $run['params'], $db, 1, $extra_opts);
    $time[$run['id']][1] = $e1;
    foreach ($counts as $t) {
        [$other, $ms, $e] = run_engine($bin, $run['report'], $run['params'], $db, $t, $extra_opts);
        $time[$run['id']][$t] = $e;
        if ($other !== $one) {
            $diff++;
            echo "DIFFERENT with --threads $t: {$run['id']} (" . strlen($one) . ' vs ' . strlen($other) . " bytes)\n";
        }
    }
}
echo "$dataset: $n runs, threads 1 vs " . implode(', ', $counts) . ": " . ($diff === 0 ? 'all byte-identical' : "$diff DIFFERENT") . "\n";
foreach ($time as $id => $t) {
    if (strpos($id, 'year.complete.all') !== false || strpos($id, 'two_years') !== false) {
        printf("  %-48s %s\n", $id, implode('  ', array_map(fn ($k, $v) => "$k thr " . ($v === null ? '-' : sprintf('%.0f ms', $v)), array_keys($t), $t)));
    }
}
exit($diff === 0 ? 0 : 1);

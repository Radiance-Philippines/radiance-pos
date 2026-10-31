<?php
/*
 * The reference app's time against rpos-report's for the same report and inputs: the reference app's from the recorded fixture (the
 * Reports controller method, and its model calls), rpos-report's measured here with 1, 2 and 3 threads (best of
 * --repeat runs, the engine's own timing_ms and the wall time of the process).
 *
 *   php tests/reports-golden/timing.php --dataset=hss [--filter=.year.complete.all | --ids=a,b,c] [--db=...] [--bin=...]
 *       [--repeat=3] [--markdown] [--rollup-db=<a copy with roll-ups built>]
 *
 * --rollup-db adds a column: the same run with 2 threads on a copy of the file whose roll-ups are built
 * (tests/reports-golden/rollup.php --keep makes one).
 */
$opts = getopt('', array('dataset:', 'db:', 'bin:', 'filter:', 'ids:', 'repeat:', 'markdown', 'fixtures:', 'rollup-db:'));
$dataset = $opts['dataset'] ?? '';
$home = getenv('HOME');
$root = dirname(__DIR__, 2);
$fix_root = $opts['fixtures'] ?? (getenv('FIXTURES') ?: $home . '/.local/share/radiance-pos-bench/report-fixtures');
$default_db = array('pgt' => $fix_root . '/pgt.sqlite', 'hss' => $home . '/.local/share/radiance-pos-bench/hss/pos.sqlite',
    'hss2y' => $home . '/.local/share/radiance-pos-bench/hss/pos.sqlite');
$db = $opts['db'] ?? ($default_db[$dataset] ?? '');
$bin = $opts['bin'] ?? $root . '/reports/target/release/rpos-report';
$filter = $opts['filter'] ?? '.year.complete.all';
$repeat = max(1, (int) ($opts['repeat'] ?? 3));
$matrix = json_decode((string) file_get_contents(__DIR__ . '/matrix/' . $dataset . '.json'), true);
if (!is_array($matrix) || !is_executable($bin) || !is_file($db)) {
    fwrite(STDERR, "timing.php: need the matrix, the engine and the database\n");
    exit(2);
}

$rows = array();
$ids = isset($opts['ids']) ? explode(',', $opts['ids']) : null;
$rollup_db = $opts['rollup-db'] ?? null;
$time_one = function (string $db, array $run, int $t, string $extra) use ($bin, $repeat): array {
    $best = INF;
    $best_wall = INF;
    $out = '';
    for ($i = 0; $i < $repeat; $i++) {
        $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($run['report']) . ' --db ' . escapeshellarg($db)
            . ' --params ' . escapeshellarg(json_encode($run['params'])) . ' --threads ' . $t . $extra . ' 2>/dev/null';
        $t0 = microtime(true);
        $out = (string) shell_exec($cmd);
        $wall = (microtime(true) - $t0) * 1000;
        if (preg_match('/"timing_ms":([0-9.]+)\}\s*$/', $out, $m)) {
            $best = min($best, (float) $m[1]);
            $best_wall = min($best_wall, $wall);
        }
    }
    return array($best, $best_wall, $out);
};
foreach ($matrix['runs'] as $run) {
    if ($ids !== null ? !in_array($run['id'], $ids, true) : strpos($run['id'], $filter) === false) {
        continue;
    }
    $file = $fix_root . '/' . $dataset . '/' . $run['id'] . '.json.gz';
    $fx = is_file($file) ? json_decode(gzdecode((string) file_get_contents($file)), true) : null;
    $ref_failed = $fx === null || !empty($fx['db_errors']) || empty($fx['views']);
    $r = array('id' => $run['id'], 'ref' => $ref_failed ? null : ($fx['timing']['controller_ms'] ?? null),
        'ref_model' => $ref_failed ? null : ($fx['timing']['model_ms'] ?? null), 'rows' => null);
    foreach (array(1, 2, 3) as $t) {
        [$best, $best_wall, $out] = $time_one($db, $run, $t, ' --no-rollup');
        $r["t$t"] = $best;
        $r["w$t"] = $best_wall;
        $r['bytes'] = strlen($out);
    }
    if ($rollup_db !== null) {
        [$best, $best_wall] = $time_one($rollup_db, $run, 2, '');
        $r['tr'] = $best;
        $r['wr'] = $best_wall;
    }
    $rows[] = $r;
}
$fmt = fn ($v) => $v === null ? 'failed' : ($v >= 10000 ? sprintf('%.1f s', $v / 1000) : sprintf('%.0f ms', $v));
if (isset($opts['markdown'])) {
    echo "| run | the reference app (controller / model) | live, 1 thread | 2 threads | 3 threads |" . ($rollup_db !== null ? ' rolled up, 2 threads |' : '') . " answer |\n";
    echo "|---|---:|---:|---:|---:|" . ($rollup_db !== null ? '---:|' : '') . "---:|\n";
    foreach ($rows as $r) {
        printf("| %s | %s / %s | %s (%s) | %s (%s) | %s (%s) |%s %.1f MB |\n", $r['id'], $fmt($r['ref']), $fmt($r['ref_model']),
            $fmt($r['t1']), $fmt($r['w1']), $fmt($r['t2']), $fmt($r['w2']), $fmt($r['t3']), $fmt($r['w3']),
            $rollup_db !== null ? sprintf(' %s (%s) |', $fmt($r['tr']), $fmt($r['wr'])) : '', ($r['bytes'] ?? 0) / 1e6);
    }
} else {
    foreach ($rows as $r) {
        printf("%-52s the reference app %10s  rust 1t %9s  2t %9s  3t %9s\n", $r['id'], $fmt($r['ref']), $fmt($r['t1']), $fmt($r['t2']), $fmt($r['t3']));
    }
}

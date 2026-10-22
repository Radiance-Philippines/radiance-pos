<?php
/*
 * OSPOS's time against rpos-report's for the same report and inputs: OSPOS's from the recorded fixture (the
 * Reports controller method, and its model calls), rpos-report's measured here with 1, 2 and 3 threads (best of
 * --repeat runs, the engine's own timing_ms and the wall time of the process).
 *
 *   php tests/reports-golden/timing.php --dataset=hss [--filter=.year.complete.all] [--db=...] [--bin=...] [--repeat=3]
 *       [--markdown]
 */
$opts = getopt('', array('dataset:', 'db:', 'bin:', 'filter:', 'repeat:', 'markdown', 'fixtures:'));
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
foreach ($matrix['runs'] as $run) {
    if (strpos($run['id'], $filter) === false) {
        continue;
    }
    $file = $fix_root . '/' . $dataset . '/' . $run['id'] . '.json.gz';
    $fx = is_file($file) ? json_decode(gzdecode((string) file_get_contents($file)), true) : null;
    $ospos_failed = $fx === null || !empty($fx['db_errors']) || empty($fx['views']);
    $r = array('id' => $run['id'], 'ospos' => $ospos_failed ? null : ($fx['timing']['controller_ms'] ?? null),
        'ospos_model' => $ospos_failed ? null : ($fx['timing']['model_ms'] ?? null), 'rows' => null);
    foreach (array(1, 2, 3) as $t) {
        $best = INF;
        $best_wall = INF;
        for ($i = 0; $i < $repeat; $i++) {
            $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($run['report']) . ' --db ' . escapeshellarg($db)
                . ' --params ' . escapeshellarg(json_encode($run['params'])) . ' --threads ' . $t . ' 2>/dev/null';
            $t0 = microtime(true);
            $out = (string) shell_exec($cmd);
            $wall = (microtime(true) - $t0) * 1000;
            if (preg_match('/"timing_ms":([0-9.]+)\}\s*$/', $out, $m)) {
                $best = min($best, (float) $m[1]);
                $best_wall = min($best_wall, $wall);
                if ($r['rows'] === null) {
                    $r['rows'] = substr_count($out, '},{') + 1;
                    $r['bytes'] = strlen($out);
                }
            }
        }
        $r["t$t"] = $best;
        $r["w$t"] = $best_wall;
    }
    $rows[] = $r;
}
$fmt = fn ($v) => $v === null ? 'failed' : ($v >= 10000 ? sprintf('%.1f s', $v / 1000) : sprintf('%.0f ms', $v));
if (isset($opts['markdown'])) {
    echo "| run | OSPOS (controller / model) | rpos-report 1 thread | 2 threads | 3 threads | answer |\n";
    echo "|---|---:|---:|---:|---:|---:|\n";
    foreach ($rows as $r) {
        printf("| %s | %s / %s | %s (%s) | %s (%s) | %s (%s) | %.1f MB |\n", $r['id'], $fmt($r['ospos']), $fmt($r['ospos_model']),
            $fmt($r['t1']), $fmt($r['w1']), $fmt($r['t2']), $fmt($r['w2']), $fmt($r['t3']), $fmt($r['w3']), ($r['bytes'] ?? 0) / 1e6);
    }
} else {
    foreach ($rows as $r) {
        printf("%-52s OSPOS %10s  rust 1t %9s  2t %9s  3t %9s\n", $r['id'], $fmt($r['ospos']), $fmt($r['t1']), $fmt($r['t2']), $fmt($r['t3']));
    }
}

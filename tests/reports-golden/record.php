<?php
/*
 * Report golden master, step 2: records what the real reference app report code returns for every run of a matrix.
 *
 *   $PHP74 tests/reports-golden/record.php --dataset=pgt [--db=<the shop copy>] [--filter=text] [--skip=a,b]
 *       [--workers=N] [--force]
 *
 * Each run is one PHP 7.4 process (harness/boot.php): a fresh CodeIgniter and a fresh connection, as one browser
 * request; the shop is read through the SELECT-only account made by setup.sh. Fixtures (REAL CLIENT DATA: names,
 * amounts) are written OUTSIDE git, to $FIXTURES/<dataset>/<run id>.json.gz, with an index.json of every run's
 * status and the reference app's time. A run whose fixture exists is skipped unless --force.
 * Settings (environment): RG_ROOT (/tmp/claude-1000/rg), FIXTURES (~/.local/share/radiance-pos-bench/report-fixtures),
 * PHP74 (required), RG_PERSON (the employee the reports run as, default 1; must hold every report grant), RG_MEMORY (PHP
 * memory_limit per run, 1G). --db reads another database than the one the matrix was made from.
 */
$opts = getopt('', array('dataset:', 'db:', 'filter:', 'skip:', 'workers:', 'force', 'matrix:'));
$dataset = isset($opts['dataset']) ? $opts['dataset'] : '';
if (!preg_match('/^[a-z0-9_]+$/', $dataset) || (isset($opts['db']) && !preg_match('/^[a-z0-9_]+$/', (string) $opts['db']))) {
    fwrite(STDERR, "usage: record.php --dataset=pgt [--db=<the shop copy>] [--filter=text] [--workers=N] [--force]\n");
    exit(2);
}
$home = getenv('HOME');
$rg_root = getenv('RG_ROOT') ?: '/tmp/claude-1000/rg';
$fixtures = (getenv('FIXTURES') ?: $home . '/.local/share/radiance-pos-bench/report-fixtures') . '/' . $dataset;
$php74 = (string) getenv('PHP74');
$person = (int) (getenv('RG_PERSON') ?: 1);
$workers = isset($opts['workers']) ? max(1, (int) $opts['workers']) : 3;
$matrix_file = isset($opts['matrix']) ? $opts['matrix'] : __DIR__ . '/matrix/' . $dataset . '.json';
$matrix = json_decode(file_get_contents($matrix_file), true);
if (!is_array($matrix) || !is_dir($rg_root . '/app') || $php74 === '') {
    fwrite(STDERR, "record.php: no matrix ($matrix_file), no scratch reference app ($rg_root/app) or no PHP74: run setup.sh, set PHP74\n");
    exit(2);
}
@mkdir($fixtures, 0700, true);
@mkdir($rg_root . '/runs/' . $dataset, 0700, true);

/** Does the run id contain one of these texts? */
function rg_any_in($id, $texts)
{
    foreach ($texts as $t) {
        if ($t !== '' && strpos($id, $t) !== false) {
            return true;
        }
    }
    return false;
}

/** The controller's arguments for a run, in the order of the Reports method's parameters. */
function rg_args($report, $p)
{
    $base = preg_replace('/^graphical_/', '', $report);
    $d = array(isset($p['start_date']) ? $p['start_date'] : null, isset($p['end_date']) ? $p['end_date'] : null);
    switch ($base) {
        case 'summary_expenses_categories':
            return array_merge($d, array($p['sale_type']));
        case 'summary_discounts':
            return array_merge($d, array($p['sale_type'], (string) $p['location_id'], (string) $p['discount_type']));
        case 'summary_payments':
            return $report === 'summary_payments' ? $d : array_merge($d, array($p['sale_type'], (string) $p['location_id']));
        case 'summary_dashboards':
            return $d;
        case 'specific_customer':
            return array_merge($d, array((string) $p['customer_id'], $p['sale_type'], $p['payment_type']));
        case 'specific_employee':
            return array_merge($d, array((string) $p['employee_id'], $p['sale_type']));
        case 'specific_discount':
            return array_merge($d, array((string) $p['discount'], $p['sale_type'], (string) $p['discount_type']));
        case 'specific_supplier':
            return array_merge($d, array((string) $p['supplier_id'], $p['sale_type']));
        case 'detailed_receivings':
            return array_merge($d, array($p['receiving_type'], (string) $p['location_id']));
        case 'inventory_low':
            return array();
        case 'inventory_summary':
        case 'inventory_rating':
            return array((string) $p['location_id'], $p['item_count']);
    }
    return array_merge($d, array($p['sale_type'], (string) $p['location_id']));
}

$queue = array();
foreach ($matrix['runs'] as $run) {
    if (isset($opts['filter']) && strpos($run['id'], $opts['filter']) === false) {
        continue;
    }
    if (isset($opts['skip']) && rg_any_in($run['id'], explode(',', $opts['skip']))) {
        continue;
    }
    $out = $fixtures . '/' . $run['id'] . '.json.gz';
    if (!isset($opts['force']) && is_file($out)) {
        continue;
    }
    $req = array(
        'app' => $rg_root . '/app',
        'db' => isset($opts['db']) ? (string) $opts['db'] : $matrix['db'],
        'person_id' => $person,
        'dataset' => $dataset,
        'id' => $run['id'],
        'report' => $run['report'],
        'params' => $run['params'],
        'args' => rg_args($run['report'], $run['params']),
        'now' => isset($run['params']['now']) ? $run['params']['now'] : $matrix['now'],
        'config' => isset($run['params']['config']) ? $run['params']['config'] : array(),
        'mysql_session' => isset($run['mysql_session']) ? $run['mysql_session'] : array(),
        'out' => $out,
    );
    $req_file = $rg_root . '/runs/' . $dataset . '/' . $run['id'] . '.req.json';
    file_put_contents($req_file, json_encode($req, JSON_UNESCAPED_SLASHES));
    $queue[] = array('id' => $run['id'], 'req' => $req_file, 'out' => $out);
}

$total = count($queue);
echo "$dataset: $total runs to record, $workers at a time\n";
$running = array();
$done = 0;
$failed = array();
$started = microtime(true);
while ($queue || $running) {
    while ($queue && count($running) < $workers) {
        $job = array_shift($queue);
        $cmd = escapeshellarg($php74) . ' -d memory_limit=' . (getenv('RG_MEMORY') ?: '1G') . ' ' . escapeshellarg(__DIR__ . '/harness/boot.php');
        $env = array('RG_REQ' => $job['req'], 'PATH' => getenv('PATH'), 'HOME' => $home);
        $log = $rg_root . '/runs/' . $dataset . '/' . $job['id'] . '.log';
        $proc = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $log, 'w'), 2 => array('file', $log, 'a')), $pipes, $rg_root, $env);
        $running[] = array('proc' => $proc, 'job' => $job, 't' => microtime(true));
    }
    foreach ($running as $k => $r) {
        $status = proc_get_status($r['proc']);
        if ($status['running']) {
            continue;
        }
        proc_close($r['proc']);
        unset($running[$k]);
        $done++;
        $ok = is_file($r['job']['out']);
        if (!$ok) {
            $failed[] = $r['job']['id'];
        }
        if ($done % 25 === 0 || !$ok || $done === $total) {
            printf("  %d/%d %s %s (%.1f s)\n", $done, $total, $ok ? 'ok' : 'NO FIXTURE', $r['job']['id'], microtime(true) - $r['t']);
        }
    }
    usleep(20000);
}

// index of every fixture of the dataset: status and the reference app's time (a year of detailed sales is a big fixture)
ini_set('memory_limit', '4G');
$index = array();
foreach ($matrix['runs'] as $run) {
    $file = $fixtures . '/' . $run['id'] . '.json.gz';
    if (!is_file($file)) {
        continue;
    }
    $f = json_decode(gzdecode(file_get_contents($file)), true);
    $index[$run['id']] = array(
        'report' => $run['report'],
        'fatal' => is_array($f) ? $f['fatal'] : 'unreadable fixture',
        'db_errors' => isset($f['db_errors']) ? count($f['db_errors']) : null,
        'php_messages' => isset($f['php_messages']) ? count($f['php_messages']) : null,
        'controller_ms' => isset($f['timing']['controller_ms']) ? $f['timing']['controller_ms'] : null,
        'model_ms' => isset($f['timing']['model_ms']) ? $f['timing']['model_ms'] : null,
    );
    unset($f);
}
file_put_contents($fixtures . '/index.json', json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
printf("%s: recorded %d, failed %d, %.1f s; index %s\n", $dataset, $done - count($failed), count($failed), microtime(true) - $started, $fixtures . '/index.json');
foreach ($failed as $id) {
    echo "  failed: $id (log $rg_root/runs/$dataset/$id.log)\n";
}
exit($failed ? 1 : 0);

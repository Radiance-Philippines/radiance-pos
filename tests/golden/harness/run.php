<?php
/*
 * Golden master runner: plays every scenario against the scratch reference app (setup.sh) and records what it produced.
 *
 *   php7.4 tests/golden/harness/run.php [--filter=text] [--workers=4] [--check] [--out=dir]
 *
 *   --filter   only scenarios whose id contains the text
 *   --workers  parallel runners (one throwaway database each, golden_w1..N, made by setup.sh)
 *   --check    replay and compare with the committed fixtures instead of writing them (exit 1 on a difference)
 *   --out      write fixtures elsewhere (default tests/golden/fixtures)
 *   --scenarios read scenarios from another folder (default tests/golden/scenarios)
 *
 * For each scenario: the runner database is reset from golden_base, the baseline shop settings and the scenario's
 * own data are written to it, then every step is sent as one request (boot.php, a fresh PHP 7.4 process) to the
 * harness controllers, which run the reference app's own Sales / Receivings actions. The fixture holds, per step, the
 * request the browser would have sent and the page data the reference app produced; at the end, every row it wrote.
 * Environment: GM_ROOT (default /tmp/claude-1000/gm), PHP74 and GM_SOCKET (required); the shop copy's table prefix
 * comes from setup.sh (GM_ROOT/PREFIX).
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('HARNESS', __DIR__);
define('GOLDEN', dirname(__DIR__));
define('GM_ROOT', getenv('GM_ROOT') ?: '/tmp/claude-1000/gm');
foreach (array('PHP74', 'GM_SOCKET') as $setting) {
    if ((string) getenv($setting) === '') {
        fwrite(STDERR, "set $setting (as for setup.sh)\n");
        exit(2);
    }
    define($setting, getenv($setting));
}
define('BASE_DB', 'golden_base');
define('GM_PREFIX', trim((string) @file_get_contents(GM_ROOT . '/PREFIX')));

require HARNESS . '/lib/runner.php';

$opts = array('filter' => '', 'workers' => null, 'worker' => null, 'of' => null, 'check' => false, 'out' => GOLDEN . '/fixtures', 'list' => null, 'scenarios' => GOLDEN . '/scenarios');
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--check') {
        $opts['check'] = true;
    } elseif (preg_match('/^--(filter|workers|worker|of|out|list|scenarios)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, "unknown option $arg\n");
        exit(2);
    }
}

if (!is_file(GM_ROOT . '/app/GOLDEN_SOURCE.json') || GM_PREFIX === '') {
    fwrite(STDERR, 'No scratch reference app in ' . GM_ROOT . ": run tests/golden/harness/setup.sh first\n");
    exit(2);
}

if ($opts['worker'] !== null) {
    exit(gm_worker((int) $opts['worker'], (int) $opts['of'], json_decode(file_get_contents($opts['list']), true), $opts));
}

$files = glob($opts['scenarios'] . '/*.json');
sort($files);
$selected = array();
foreach ($files as $file) {
    if ($opts['filter'] === '' || strpos(basename($file, '.json'), $opts['filter']) !== false) {
        $selected[] = $file;
    }
}
$available = (int) trim((string) @file_get_contents(GM_ROOT . '/WORKERS')) ?: 1;
$workers = max(1, min($opts['workers'] !== null ? (int) $opts['workers'] : $available, $available, count($selected)));
if (!$opts['check'] && !is_dir($opts['out'])) {
    mkdir($opts['out'], 0777, true);
}
$list = GM_ROOT . '/runs/list.json';
@mkdir(GM_ROOT . '/runs', 0777, true);
file_put_contents($list, json_encode($selected));

$started = microtime(true);
$procs = array();
for ($k = 1; $k <= $workers; $k++) {
    $cmd = array(PHP74, __FILE__, "--worker=$k", "--of=$workers", "--list=$list", '--out=' . $opts['out']);
    if ($opts['check']) {
        $cmd[] = '--check';
    }
    $procs[$k] = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('file', GM_ROOT . "/runs/w$k.stderr", 'w')), $pipes);
    $procs[$k] = array($procs[$k], $pipes[1]);
}
$summary = array('ok' => 0, 'diff' => 0, 'fail' => 0);
foreach ($procs as $k => $p) {
    while (($line = fgets($p[1])) !== false) {
        echo $line;
        if (preg_match('/^(ok|diff|fail) /', $line, $m)) {
            $summary[$m[1]]++;
        }
    }
    fclose($p[1]);
    proc_close($p[0]);
}
printf("%d scenarios: %d ok, %d differ, %d failed (%.1fs, %d runners)\n", count($selected), $summary['ok'], $summary['diff'], $summary['fail'], microtime(true) - $started, $workers);
exit(($summary['diff'] || $summary['fail']) ? 1 : 0);

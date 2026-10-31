<?php
/*
 * Report golden master: one report request to the scratch reference app, run from the command line under PHP 7.4.
 *
 *   RG_REQ=/path/request.json php7.4 boot.php
 *
 * request.json: {"app": "<scratch app>", "db": "<the shop copy>", "person_id": 1, "report": "summary_sales",
 *                "args": ["2025-01-01", "2025-01-31", "complete", "all"], "now": "2026-10-21 12:00:00",
 *                "out": "<fixture file .json.gz>", "id": "...", "dataset": "pgt"}
 *
 * One request is one process: a fresh CodeIgniter and a fresh database connection (so the reference app's temporary tables start
 * empty, as in a browser request). The route names the harness controller (Rg_reports, which extends the real
 * Reports controller); the report templates are replaced by recorders (views/). Under the command line CodeIgniter
 * keeps no session store, so the signed-in employee is only $_SESSION['person_id'] (read, never written).
 */
$req = json_decode(file_get_contents(getenv('RG_REQ')), true);
if (!is_array($req)) {
    fwrite(STDERR, "boot.php: unreadable request\n");
    exit(2);
}

require __DIR__ . '/lib.php';

$GLOBALS['rg'] = array('harness' => __DIR__, 'req' => $req, 'views' => array(), 'calls' => array(),
    'php_messages' => array(), 'db_errors' => array(), 'queries' => 0);
register_shutdown_function('rg_shutdown');

/*
 * CodeIgniter's log_message() (system/core/Common.php, declared only if missing): the same, plus the harness keeps
 * the database errors the reference app hides (db_debug is off, so a failed query only reaches the log).
 */
function log_message($level, $message)
{
    static $_log;
    if ($level === 'error' && strpos($message, 'Query error:') === 0) {
        $GLOBALS['rg']['db_errors'][] = $message;
    }
    if ($_log === null) {
        $_log[0] =& load_class('Log', 'core');
    }
    $_log[0]->write_log($level, $message);
}

$_SESSION = array('person_id' => (int) $req['person_id'], 'menu_group' => 'office');
$_POST = array();
$_GET = array();
$_COOKIE = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/rg_reports/run';
$_SERVER['HTTP_HOST'] = 'reports-golden.local';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['argv'] = array('index.php', 'rg_reports', 'run');
$_SERVER['argc'] = 3;
// phpdotenv is immutable: a value already present wins over the scratch copy's .env
$_ENV['MYSQL_DB_NAME'] = $_SERVER['MYSQL_DB_NAME'] = $req['db'];

require $req['app'] . '/public/index.php';

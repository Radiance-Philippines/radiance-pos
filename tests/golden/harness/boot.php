<?php
/*
 * Golden master: one browser request to the scratch reference app, run from the command line under PHP 7.4.
 *
 *   GM_REQ=/path/request.json php7.4 boot.php
 *
 * request.json: {"app": "<scratch app>", "db": "golden_w1", "route": "golden_sales/edit_item/1",
 *                "method": "POST", "post": {...}, "session_in": "<file>|null", "session_out": "<file>|null",
 *                "out": "<result file>"}
 *
 * The session is carried between requests in a file (PHP serialize keeps types, as the reference app's session store does), so
 * every cashier action is its own process with a fresh CodeIgniter, database connection and form validation, the
 * way the browser drives the reference app. Nothing here changes the reference app: the route names a harness controller that extends the
 * real one (harness/reference/), the page templates are replaced by recorders (harness/views/).
 */
$req = json_decode(file_get_contents(getenv('GM_REQ')), true);
if (!is_array($req)) {
    fwrite(STDERR, "boot.php: unreadable request\n");
    exit(2);
}

require __DIR__ . '/lib/golden.php';

$GLOBALS['golden'] = array('harness' => __DIR__, 'req' => $req, 'views' => array(), 'php_messages' => array(), 'db_errors' => array());
register_shutdown_function('golden_shutdown');

/*
 * CodeIgniter's log_message() (system/core/Common.php, declared only if missing): the same, plus the harness keeps
 * the database errors the reference app hides (db_debug is off, so a failed query only reaches the log).
 */
function log_message($level, $message)
{
    static $_log;
    if ($level === 'error' && strpos($message, 'Query error:') === 0) {
        $GLOBALS['golden']['db_errors'][] = preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', '{NOW}', $message);
    }
    if ($_log === null) {
        $_log[0] =& load_class('Log', 'core');
    }
    $_log[0]->write_log($level, $message);
}

$_SESSION = array();
if (!empty($req['session_in']) && is_file($req['session_in'])) {
    $_SESSION = unserialize(file_get_contents($req['session_in']));
}
$_POST = isset($req['post']) ? $req['post'] : array();
$_GET = array();
$_COOKIE = array();
$_SERVER['REQUEST_METHOD'] = isset($req['method']) ? $req['method'] : 'GET';
$_SERVER['REQUEST_URI'] = '/' . $req['route'];
$_SERVER['HTTP_HOST'] = 'golden.local';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['argv'] = array_merge(array('index.php'), explode('/', $req['route']));
$_SERVER['argc'] = count($_SERVER['argv']);
// phpdotenv is immutable: a value already present wins over the scratch copy's .env
$_ENV['MYSQL_DB_NAME'] = $_SERVER['MYSQL_DB_NAME'] = $req['db'];

require $req['app'] . '/public/index.php';

<?php
/*
 * Report golden master, the reference side: loaded by boot.php into the scratch reference app process (PHP 7.4) before
 * CodeIgniter starts. The harness controller (Rg_reports) runs the real Reports controller method; this file only
 * watches:
 *   - Rg_model_proxy stands in for the report model the method loads and records what each call returned (exactly
 *     the values the controller received: MySQL's strings, PHP's floats) and how long it took;
 *   - the stub views in views/reports/ replace the report templates and hand the data the controller passed to
 *     them to rg_capture() (nothing is rendered), plus the summary figures as the template prints them.
 * Must stay PHP 7.4 compatible and lint on PHP 8.5.
 */

/** Every report template the controller loaded, with the data it passed (the reference app's own variables). */
function rg_capture($view, $vars)
{
    $keep = array('title', 'subtitle', 'headers', 'data', 'summary_data', 'details_data', 'details_data_rewards',
        'overall_summary_data', 'editable', 'chart_type', 'labels_1', 'series_data_1', 'summary_data_1', 'yaxis_title',
        'xaxis_title', 'show_currency');
    $out = array();
    foreach ($keep as $key) {
        if (array_key_exists($key, $vars)) {
            $out[$key] = $vars[$key];
        }
    }
    $GLOBALS['rg']['views'][] = array('view' => $view, 'vars' => $out);
}

/** Records PHP notices and warnings (CodeIgniter's production mode hides them); the reference app's own handler still runs. */
function rg_error_handler($severity, $message, $file, $line)
{
    $root = defined('FCPATH') ? dirname(rtrim(FCPATH, '/')) . '/' : '';
    $where = ($root !== '' && strpos($file, $root) === 0) ? substr($file, strlen($root)) : basename($file);
    if (strpos($file, '/tests/reports-golden/') === false) {
        $GLOBALS['rg']['php_messages'][$where . ':' . $line . ' ' . $message] = true;
    }
    if (isset($GLOBALS['rg']['previous_error_handler']) && is_callable($GLOBALS['rg']['previous_error_handler'])) {
        return call_user_func($GLOBALS['rg']['previous_error_handler'], $severity, $message, $file, $line);
    }
    return false;
}

/** Called by the harness controller's constructor, after the reference app's own constructor ran. */
function rg_attach($controller)
{
    $controller->load->add_package_path($GLOBALS['rg']['harness'] . '/');
    $GLOBALS['rg']['previous_error_handler'] = set_error_handler('rg_error_handler');
}

/**
 * A report model, watched: every method call is forwarded to the real model; the arguments, the returned value
 * and the time it took are recorded. The controller cannot tell the difference (it only calls methods).
 */
class Rg_model_proxy
{
    private $inner;

    public function __construct($inner)
    {
        $this->inner = $inner;
    }

    public function __call($method, $args)
    {
        $start = microtime(true);
        $result = call_user_func_array(array($this->inner, $method), $args);
        $ms = (microtime(true) - $start) * 1000;
        $record = array('method' => $method, 'args' => $args, 'ms' => round($ms, 3));
        if ($method !== 'getDataColumns') {
            $record['result'] = $result;
        }
        $GLOBALS['rg']['calls'][] = $record;
        return $result;
    }
}

/** json_encode that keeps PHP's types (1.0 stays a float) and never fails on a stray byte. */
function rg_json($value)
{
    return json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Writes the request's fixture (gzip JSON); boot.php registers this at shutdown, so a fatal error is kept too. */
function rg_shutdown()
{
    $g = $GLOBALS['rg'];
    $req = $g['req'];
    $error = error_get_last();
    $fatal = null;
    if ($error !== null && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        $fatal = $error['message'] . ' at ' . basename($error['file']) . ':' . $error['line'];
    }
    $fixture = array(
        'recorded_from' => isset($g['source']) ? $g['source'] : null,
        'dataset' => isset($req['dataset']) ? $req['dataset'] : null,
        'id' => isset($req['id']) ? $req['id'] : null,
        'report' => $req['report'],
        'params' => isset($req['params']) ? $req['params'] : null,
        'args' => $req['args'],
        'now' => isset($req['now']) ? $req['now'] : null,
        'config' => isset($g['config']) ? $g['config'] : null,
        'calls' => $g['calls'],
        'views' => $g['views'],
        'display' => isset($g['display']) ? $g['display'] : null,
        'timing' => isset($g['timing']) ? $g['timing'] : null,
        'php_messages' => array_keys($g['php_messages']),
        'db_errors' => $g['db_errors'],
        'fatal' => $fatal,
    );
    $json = rg_json($fixture);
    if ($json === false) {
        $json = rg_json(array('id' => $fixture['id'], 'fatal' => 'json_encode failed: ' . json_last_error_msg()));
    }
    file_put_contents($req['out'] . '.tmp', gzencode($json, 6));
    rename($req['out'] . '.tmp', $req['out']);
}

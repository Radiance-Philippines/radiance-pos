<?php
/*
 * One shop on radiance-pos. Its folder (deploy/tenant.sh) holds a short index.php:
 *   define('RPOS_TENANT', '<slug>'); define('RPOS_TENANT_DIR', '<home>/radiance-pos/tenants/<slug>');
 *   $rpos_line = '<home>/radiance-pos/core/current';
 *   require <home>/radiance-pos/core/releases/<the release the line's link points at>/public/boot.php
 *   (the link read on every request, #330: tools/shop-index.php; the index.php before it required
 *   core/<line>/public/boot.php, which a PHP worker could keep on the old release for ~2 minutes after a switch)
 * Its settings (.env), sessions, cache and logs live in RPOS_TENANT_DIR, outside public_html.
 * Here, before Trongate starts the session: the shop's own session cookie (name rpos_<slug>, path /<slug>/,
 * HttpOnly, Secure on https, SameSite=Lax) and its own session files, so two shops open in one browser never share
 * or end each other's sign-in, then Trongate runs from this public/ folder.
 */
if (!defined('RPOS_TENANT') || !preg_match('/^[a-z0-9_-]+$/', RPOS_TENANT) || !defined('RPOS_TENANT_DIR') || !is_file(RPOS_TENANT_DIR . '/.env')) {
    http_response_code(500);
    exit('radiance-pos: this shop is not set up.');
}

$rpos_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// HTTPS only from now on for this browser (HSTS): the host's edge already sends plain HTTP to HTTPS (301); this keeps the
// browser from trying HTTP at all, so no first request goes out in the clear (Aikido: plaintext transport)
if ($rpos_https && PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Strict-Transport-Security: max-age=31536000');
}
$rpos_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
foreach (['sessions', 'cache', 'logs'] as $rpos_dir) {
    if (!is_dir(RPOS_TENANT_DIR . '/' . $rpos_dir)) {
        @mkdir(RPOS_TENANT_DIR . '/' . $rpos_dir, 0700, true);
    }
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '7200');
// the old session files cleared 1 request in 100 (#330 LOW-6: the host's own 1 in 1000 let a shop's sessions folder
// grow; every cookie-less sign-in page makes one). One pass reads every file's time: 500 files 3 ms on ribs02 (12 ms
// when half are old and removed), 0.03 ms a request on average; a folder grown for weeks is cleared once (10,000
// files: 0.23 s for that one request)
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '100');
session_name('rpos_' . preg_replace('/[^a-z0-9]/', '', RPOS_TENANT));
session_set_cookie_params(['lifetime' => 0, 'path' => $rpos_path, 'secure' => $rpos_https, 'httponly' => true, 'samesite' => 'Lax']);
session_save_path(RPOS_TENANT_DIR . '/sessions');
ini_set('log_errors', '1');
ini_set('error_log', RPOS_TENANT_DIR . '/logs/php-errors.log');
ini_set('display_errors', '0');

// A dialog's address opened as a page (a tap before the page's scripts were ready, a new tab, a refresh, a bookmark)
// answers with the bare form the dialog shows. A browser that NAVIGATED there (Sec-Fetch-Mode: navigate; HTMX and
// fetch() never do) is sent instead to the page behind it, the one it came from or else the module's own page, with
// ?rpos_open=<the dialog's address>, and ts/rpos-dialog.ts opens the same dialog over it (owner, 2026-10-24:
// "when a url for example notice i refresh it the modal doesn't open so as the ui").
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') === 'navigate' && empty($_SERVER['HTTP_HX_REQUEST'])) {
    ob_start(static function (string $out) use ($rpos_path): string {
        return rpos_dialog_as_page($out, $rpos_path, (string) ($_SERVER['REQUEST_URI'] ?? ''), (string) ($_SERVER['HTTP_REFERER'] ?? ''), http_response_code() ?: 200, headers_list());
    });
}

/**
 * The page to send a navigated-to dialog address to, or the response as it is. Only a 200 HTML answer that is not a
 * whole page (no doctype / <html>) and not a download counts as a dialog's form.
 * @param list<string> $headers
 */
function rpos_dialog_as_page(string $out, string $base, string $uri, string $referer, int $status, array $headers): string
{
    $head = strtolower(ltrim(substr($out, 0, 300)));
    if ($status !== 200 || $out === '' || str_starts_with($head, '<!doctype') || str_starts_with($head, '<html')) {
        return $out;
    }
    foreach ($headers as $line) {
        $line = strtolower($line);
        if (str_starts_with($line, 'location:') || str_starts_with($line, 'content-disposition:')
            || (str_starts_with($line, 'content-type:') && !str_contains($line, 'text/html'))) {
            return $out;
        }
    }
    $path = (string) parse_url($uri, PHP_URL_PATH);
    if (!str_starts_with($path, $base)) {
        return $out;
    }
    $open = substr($path, strlen($base)) . (($query = parse_url($uri, PHP_URL_QUERY)) ? '?' . $query : '');
    // behind it: the shop page it was opened from (not this same address, not another dialog's), else its module's page
    $behind = $base . explode('/', $open)[0];
    $from = parse_url($referer);
    if (is_array($from) && ($from['host'] ?? '') === ($_SERVER['HTTP_HOST'] ?? '') && str_starts_with((string) ($from['path'] ?? ''), $base)
        && (string) $from['path'] !== $path) {
        parse_str((string) ($from['query'] ?? ''), $params);
        unset($params['rpos_open']);
        $behind = (string) $from['path'] . ($params ? '?' . http_build_query($params) : '');
    }
    $target = $behind . (str_contains($behind, '?') ? '&' : '?') . 'rpos_open=' . rawurlencode($open);
    $url = htmlspecialchars($target, ENT_QUOTES);

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
        . '<meta http-equiv="refresh" content="0; url=' . $url . '"><title></title></head><body>'
        . '<script>location.replace(' . json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ');</script>'
        . '<a href="' . $url . '">' . $url . '</a></body></html>';
}

chdir(__DIR__);
require __DIR__ . '/index.php';

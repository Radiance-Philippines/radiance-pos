<?php
/*
 * One shop on radiance-pos. Its folder (deploy/tenant.sh) holds a 4-line index.php:
 *   define('RPOS_TENANT', '<slug>'); define('RPOS_TENANT_DIR', '<home>/radiance-pos/tenants/<slug>');
 *   require '<home>/radiance-pos/core/current/public/boot.php';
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
$rpos_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
foreach (['sessions', 'cache', 'logs'] as $rpos_dir) {
    if (!is_dir(RPOS_TENANT_DIR . '/' . $rpos_dir)) {
        @mkdir(RPOS_TENANT_DIR . '/' . $rpos_dir, 0700, true);
    }
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '7200');
session_name('rpos_' . preg_replace('/[^a-z0-9]/', '', RPOS_TENANT));
session_set_cookie_params(['lifetime' => 0, 'path' => $rpos_path, 'secure' => $rpos_https, 'httponly' => true, 'samesite' => 'Lax']);
session_save_path(RPOS_TENANT_DIR . '/sessions');
ini_set('log_errors', '1');
ini_set('error_log', RPOS_TENANT_DIR . '/logs/php-errors.log');
ini_set('display_errors', '0');

chdir(__DIR__);
require __DIR__ . '/index.php';

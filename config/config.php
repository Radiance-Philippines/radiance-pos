<?php
/*
 * radiance-pos settings. Nothing here is per shop: a shop's folder (deploy/tenant.sh) defines RPOS_TENANT and
 * RPOS_TENANT_DIR, and its tenants/<slug>/.env holds its address and database. Without a tenant (tests, a
 * local run) the settings come from .env.local at the repository root.
 */
require_once __DIR__ . '/../core/autoload.php';

$rpos_env = \Radiance\Env::load(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/.env' : __DIR__ . '/../.env.local');
$GLOBALS['rpos_env'] = $rpos_env;

if (empty($rpos_env['BASE_URL'])) {
    throw new RuntimeException('radiance-pos: BASE_URL is missing from the shop settings');
}

define('BASE_URL', rtrim($rpos_env['BASE_URL'], '/') . '/');
// Trongate's 'dev' mode logs anyone in and runs SQL files from module folders: never allowed here
define('ENV', strtolower($rpos_env['ENV'] ?? 'live') === 'dev' ? 'live' : strtolower($rpos_env['ENV'] ?? 'live'));
define('DEFAULT_MODULE', 'home');
define('DEFAULT_METHOD', 'index');
define('MODULE_ASSETS_TRIGGER', '_module');
define('ERROR_404', 'templates/error_404');
// The table prefix (owner, 2026-10-21: no ospos_ in the code). A shop's SQLite file has none; ospos_ only for
// a shop still read from its OSPOS MySQL database (config/database.php)
$rpos_is_mysql = strtolower((string) ($rpos_env['DB_DRIVER'] ?? (empty($rpos_env['MYSQL_DB_NAME']) ? 'sqlite' : 'mysql'))) === 'mysql';
// a SQLite file never has one, whatever an old .env says (staging kept DB_PREFIX=ospos_ from its MySQL days
// and every query asked for ospos_app_config)
define('DB_PREFIX', $rpos_is_mysql ? ($rpos_env['DB_PREFIX'] ?? 'ospos_') : '');
// Runs before every request (modules/guard): security headers, CSRF, sign-in; then (modules/setup) a new shop's
// setup for its admin, only where the shop's own switch rpos_setup_wizard is on (#91)
define('INTERCEPTORS', ['guard' => 'check', 'setup' => 'check']);
// Radiance POS V3 (owner, 2026-10-24: "this radiance pos version is V3"); the footer and the tab title show "V3"
define('RPOS_VERSION', '3.0.0');

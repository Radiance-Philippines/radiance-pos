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
// The table prefix of the shop's database (owner, 2026-10-21: code without ospos_; the prefix is a setting
// while old OSPOS still reads the same database; it becomes '' once a shop's tables are renamed)
define('DB_PREFIX', $rpos_env['DB_PREFIX'] ?? 'ospos_');
// Runs before every request (modules/guard): security headers, CSRF, sign-in
define('INTERCEPTORS', ['guard' => 'check']);
define('RPOS_VERSION', '0.1.0');

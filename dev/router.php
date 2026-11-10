<?php
/*
 * Local run, shaped like Hostinger: http://127.0.0.1:8096/<slug>/... is the shop <slug> (dev/tenants/<slug>/.env);
 * a file that exists in public/ is served as it is, everything else runs public/boot.php as that shop.
 *   php -S 127.0.0.1:8096 dev/router.php
 */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// the site root's release state, as Hostinger serves public_html/rpos-update/state.json (#129, tools/update-notice.php):
// locally dev/site/rpos-update/state.json (php tools/update-notice.php dev/site updating <release> <shop>)
if ($uri === '/rpos-update/state.json') {
    $state = __DIR__ . '/site/rpos-update/state.json';
    if (!is_file($state)) {
        http_response_code(404);
        return true;
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    readfile($state);
    return true;
}
// the DR reader's models and runtime (#144), as Hostinger serves public_html/rpos-ocr/<version>/ for every shop:
// locally dev/site/rpos-ocr/ (tools/ocr/README.md)
if (preg_match('#^/rpos-ocr/([a-z0-9-]+)/([A-Za-z0-9_.-]+)$#', $uri, $o) === 1) {
    $file = __DIR__ . '/site/rpos-ocr/' . $o[1] . '/' . $o[2];
    if ($o[2][0] === '.' || !is_file($file)) {
        http_response_code(404);
        return true;
    }
    $types = ['mjs' => 'text/javascript', 'wasm' => 'application/wasm', 'txt' => 'text/plain; charset=utf-8'];
    header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($file);
    return true;
}
// Google's one redirect (core/Google, deploy/site/oauth-google.php), as Hostinger serves public_html/oauth/google/: a shop
// here is dev/tenants/<slug>/.env
if ($uri === '/oauth/google' || $uri === '/oauth/google/') {
    $GLOBALS['rpos_oauth_shop'] = static fn (string $slug): bool => is_file(__DIR__ . '/tenants/' . $slug . '/.env');
    require dirname(__DIR__) . '/deploy/site/oauth-google.php';
    return true;
}
if (!preg_match('#^/([a-z0-9_-]+)(/.*)?$#', $uri, $m)) {
    http_response_code(404);
    echo 'Open /<shop>/ (dev/tenants/<shop>/.env)';
    return true;
}
$slug = $m[1];
$rest = $m[2] ?? '/';
$public = dirname(__DIR__) . '/public';
$file = realpath($public . $rest);
if ($rest !== '/' && $file !== false && is_file($file) && strpos($file, $public) === 0 && substr($file, -4) !== '.php') {
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'mp4' => 'video/mp4'];
    header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($file);
    return true;
}
// the shop's uploads (logo, item pictures), as Hostinger serves public_html/<slug>/uploads
$uploads = realpath(__DIR__ . '/tenants/' . $slug . '/uploads');
if ($uploads !== false && strpos($rest, '/uploads/') === 0) {
    $file = realpath($uploads . substr($rest, strlen('/uploads')));
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    $ext = strtolower(pathinfo((string) $file, PATHINFO_EXTENSION));
    if ($file !== false && is_file($file) && strpos($file, $uploads . '/') === 0 && isset($types[$ext])) {
        header('Content-Type: ' . $types[$ext]);
        readfile($file);
    } else {
        http_response_code(404);
    }
    return true;
}
define('RPOS_TENANT', $slug);
define('RPOS_TENANT_DIR', __DIR__ . '/tenants/' . $slug);
// Radiance support's pass, locally (#124): the dev key of tools/dev-support-pass.php (never in git), trusted only by
// this built-in server (core/SupportPass::public_key); the host's shops trust config/support_sso.php alone
if (is_file(RPOS_TENANT_DIR . '/support-sso-dev.pub')) {
    define('RPOS_DEV_SUPPORT_PUBLIC_KEY', trim((string) file_get_contents(RPOS_TENANT_DIR . '/support-sso-dev.pub')));
}
$_SERVER['SCRIPT_NAME'] = '/' . $slug . '/index.php';
require dirname(__DIR__) . '/public/boot.php';
return true;

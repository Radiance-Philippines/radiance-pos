<?php
/**
 * Runs before every request (config INTERCEPTORS), ahead of Trongate's dispatch:
 * - security headers;
 * - CSRF: every POST/PUT/PATCH/DELETE must carry this session's token, as the csrf_token field or the
 *   X-CSRF-Token header (HTMX sends it from the <meta name="csrf-token"> in the layout). Trongate only checks
 *   CSRF inside validation->run(), so a handler that forgot it would be open; here nothing is.
 * - sign-in: everything except the sign-in page needs a signed-in OSPOS employee; an HTMX request gets
 *   HX-Redirect instead of a page;
 * - the shop's settings (AppConfig) and language (Lang) are loaded once for the request.
 */
class Guard extends Trongate
{
    /** Modules reachable without signing in */
    private const OPEN = ['login'];

    public function check(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

        // a module's css/js file: the very test engine/Core.php makes (the path only), so nothing else skips this guard
        if (strpos((string) parse_url(ASSUMED_URL, PHP_URL_PATH), MODULE_ASSETS_TRIGGER) !== false) {
            return;
        }

        if (empty($_SESSION['rpos_csrf'])) {
            $_SESSION['rpos_csrf'] = bin2hex(random_bytes(32));
        }

        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) {
            $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
            if (!is_string($sent) || !hash_equals($_SESSION['rpos_csrf'], $sent)) {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'This form has expired. Reload the page and try again.';
                exit;
            }
        }

        $db = new Db();
        \Radiance\AppConfig::load($db);
        \Radiance\Lang::use(\Radiance\AppConfig::get('language_code', 'en-US'));
        foreach (['common', 'module', 'login', 'radiance'] as $file) {
            \Radiance\Lang::load($file);
        }
        date_default_timezone_set(\Radiance\AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');

        // the module as Core dispatches it: Trongate's segments keep the query string (login?next=… is "login")
        $module = strtolower(explode('?', (string) (SEGMENTS[1] ?? DEFAULT_MODULE))[0]);
        if ($module === '') {
            $module = DEFAULT_MODULE;
        }
        if (in_array($module, self::OPEN, true) || !empty($_SESSION['rpos_person_id'])) {
            return;
        }

        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . BASE_URL . 'login');
            http_response_code(401);
            exit;
        }
        redirect(BASE_URL . 'login');
        exit;
    }
}

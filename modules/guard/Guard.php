<?php
/**
 * Runs before every request (config INTERCEPTORS), ahead of Trongate's dispatch:
 * - security headers;
 * - CSRF: every POST/PUT/PATCH/DELETE must carry this session's token, as the csrf_token field or the
 *   X-CSRF-Token header (HTMX sends it from the <meta name="csrf-token"> in the layout). Trongate only checks
 *   CSRF inside validation->run(), so a handler that forgot it would be open; here nothing is.
 * - sign-in: everything except the sign-in page needs a signed-in OSPOS employee; an HTMX request gets
 *   HX-Redirect instead of a page;
 * - the shop's settings (AppConfig) and the language (Lang: the signed-in employee's own, else the shop's, C-099) are
 *   loaded once for the request.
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
        \Radiance\Lang::use(self::language_code($db, (int) ($_SESSION['rpos_person_id'] ?? 0)));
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

    /**
     * The language of this request (RadOSPOS current_language_code + hooks/load_config.php, C-099): the signed-in
     * employee's own (employees.language_code, read on every request, so a change in Profile or in the employee
     * form applies on the next page), blank = the shop's (app_config language_code); Lang::use() then falls back to
     * en-US when that language has no folder (C-098). Signing in is a request like any other: the page after it is
     * already in the employee's language.
     */
    public static function language_code(object $db, int $person_id): string
    {
        $shop = \Radiance\AppConfig::get('language_code', 'en-US') ?: 'en-US';
        if ($person_id <= 0) {
            return $shop;
        }
        $own = trim((string) $db->value('SELECT language_code FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $person_id]));

        return $own !== '' ? $own : $shop;
    }
}

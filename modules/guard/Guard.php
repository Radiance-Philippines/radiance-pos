<?php
/**
 * Runs before every request (config INTERCEPTORS), ahead of Trongate's dispatch:
 * - security headers;
 * - the Radiance Store bridge (modules/radiance_sync) goes straight through: its signature is its only key, checked
 *   before any database work, and it keeps no session (open even on a read-only shop). A POST to it still needs the CSRF token first;
 * - CSRF: every POST/PUT/PATCH/DELETE must carry this session's token, as the csrf_token field or the
 *   X-CSRF-Token header (HTMX sends it from the <meta name="csrf-token"> in the layout). Trongate only checks
 *   CSRF inside validation->run(), so a handler that forgot it would be open; here nothing is.
 * - linked mode (C-076): while the shop's .env says RADIANCE_LINKED=true, Radiance
 *   Store manages the catalogue and the receivings, so every receivings action and the item / item kit writes are
 *   refused (403) before the module runs; selling continues. modules/templates hides Receivings and shows the banner;
 * - sign-in: everything except the sign-in page needs a signed-in employee; an HTMX request gets
 *   HX-Redirect instead of a page;
 * - the shop's settings (AppConfig) and the language (Lang: the signed-in employee's own, else the shop's, C-099) are
 *   loaded once for the request.
 * - Radiance support (#124, core/Support): its session, started only by a pass from the admin (modules/sso, open
 *   without signing in), ends after 2 hours without a request or 8 hours in all (the chat's heartbeat and the live
 *   stream do not count as requests); a "super" session without the pass's flag is ended;
 * - the shop's mode from admin.radianceph.com (core/ShopMode): maintenance and a ban close every page but for Radiance
 *   support; a balance shows its bar (modules/templates) and, past its due date, refuses new sign-ins (core/Auth).
 * - an access key's session (#213, core/AccessKey): checked against the admin's keys file on every request (gone,
 *   revoked or past its end: signed out at once, the reason on the next page); its holder works on through a ban, while
 *   maintenance stops them as everyone.
 * - IAM Ban (#368, core/RadianceIdBans): a person on the shop's list of banned people (the owner banned them in Radiance ID) has their
 *   open session ended at their next request, the activity line iam.session_ended, and the sign-in page says why once.
 * - a feature the admin has off for the shop (#326, core/Features): its addresses answer "This shop's POS v3 doesn't
 *   have …" (403) to whoever is signed in, before its module runs; nothing of it is touched.
 * - a shop's admin still on the password the shop was made with (core/NewPassword) is never held here: every page opens,
 *   and the layout asks for a new one in a modal with "Remind me later" (#331; owner, 2026-11-12, changing the forced
 *   step of #297).
 * The subscription kill switch (C-051) is a sign-in rule (core/Auth: while application_status is not 1 nobody signs in
 * with a password; Radiance support still gets in with its pass): it closes nothing else, so a signed-in
 * employee keeps working and the bridge stays open.
 * End of life (C-073..C-075): radiance-pos is the staying shops' app, never read-only and without the banner (Q20).
 */
class Guard extends Trongate
{
    /**
     * Modules reachable without signing in: the sign-in page, Radiance support's pass (modules/sso, #124), and the time
     * clock's page (modules/clock, #173), which shows its QR only on the PC the owner set and asks for a sign-in to set one
     */
    private const OPEN = ['login', 'sso', 'clock'];

    /**
     * Modules radiance-pos does not have: off every menu, their addresses answer 404. The shops' modules,
     * permissions and grants rows stay as they are (a copy back to MySQL is unchanged).
     * - messages (SMS texting): owner, 2026-10-24: "pls delete the mga mensahe ayun na nga yung chat eh",
     *   "remove the texting module" (it never sent anything: both gateways were switched off)
     */
    public const RETIRED = ['messages'];

    /** The bridge: no CSRF, no sign-in, no session, no database before its signature is checked */
    private const BRIDGE = 'radiance_sync';

    /**
     * Radiance Kasama, the phone app (#172, modules/api): no session, no CSRF, no sign-in here; every request but linking is
     * signed by the phone's own key and checked there first (core/Phones), and the shop's mode and linked mode are
     * applied there as here
     */
    private const API = 'api';

    /**
     * The Radiance POS apps' sync (radiance-pos-apps#6, modules/sync): as Kasama's API, no session, no CSRF, no sign-in
     * here; every request but pairing is signed by the device's own key and checked there first (core/Sync/Devices), and
     * the shop's mode and linked mode are applied there
     */
    private const SYNC = 'sync';

    /**
     * Linked mode's locked actions: module => '*' (every action) or its refused actions. remove_logo (the
     * item picture) is part of items/save in radiance-pos; kept in the list all the same. The orders to
     * suppliers (modules/orders, #77) are part of receiving, so Radiance Store has them too while linked.
     */
    public const LINKED_LOCKS = [
        'receivings' => '*',
        'receiving_drafts' => '*',   // Upload DR and its approval move stock like a receiving (#195)
        'orders' => '*',
        'items' => ['save', 'delete', 'bulk_update', 'save_inventory', 'import_csv_file', 'remove_logo', 'vat_exempt_save', 'vat_exempt_bulk_save'],
        'item_kits' => ['save', 'delete'],
    ];

    public function check(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        // the release that answers (#129, core/Release): a page from before a release sees it on its next HTMX request
        header('X-Rpos-Release: ' . \Radiance\Release::id());

        // a module's css/js file: the very test engine/Core.php makes (the path only), so nothing else skips this guard
        if (strpos((string) parse_url(ASSUMED_URL, PHP_URL_PATH), MODULE_ASSETS_TRIGGER) !== false) {
            return;
        }

        // the module and method as Core dispatches them: Trongate's segments keep the query string (login?next=… is "login")
        [$module, $method] = self::route();
        if (in_array(strtolower($module), self::RETIRED, true)) {
            http_response_code(404);
            exit;
        }
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if ($module === self::BRIDGE && !$post) {
            return;
        }
        if ($module === self::API || $module === self::SYNC) {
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
        // a POST reaches the bridge only with this session's token
        if ($module === self::BRIDGE) {
            return;
        }

        $db = new Db();
        \Radiance\AppConfig::load($db);
        \Radiance\Lang::use(self::language_code($db, (int) ($_SESSION['rpos_person_id'] ?? 0)));
        // error: the refusals a controller says before its page is drawn ("Wala kang permission na buksan ang module na …")
        foreach (['common', 'module', 'login', 'radiance', 'error', 'rpos_radiance'] as $file) {
            \Radiance\Lang::load($file);
        }
        // the closed page's, the sign-in page's and the bar's words for access keys (#213)
        \Radiance\Lang::load('rpos_access_key');
        date_default_timezone_set(\Radiance\AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        // the activity log (#97): each row names this device's BIR machine (asked only when a row is written), and a
        // change of the shop's mode from the admin is logged the first time a request sees it
        \Radiance\Activity::$machine = static function (object $db): ?int {
            require_once dirname(__DIR__) . '/reports/bir/Bir_device.php';

            return (($m = Bir_device::machine($db)) !== null) ? (int) $m['machine_id'] : null;
        };
        \Radiance\Activity::mode_seen($db, \Radiance\ShopMode::current());

        // Radiance support's session (#124, core/Support): 2 hours idle, 8 in all; a "super" session without the pass's
        // flag (a password sign-in from before) is ended. The heartbeat and the live streams do not move its clock on.
        $touch = $module !== 'live' && !($module === 'chat' && $method === 'presence');
        $support = \Radiance\Support::check_session($db, $_SESSION, time(), $touch);
        if ($support !== 'none' && $support !== 'ok') {
            // Radiance support's own person, also while it was viewing as an employee (#130)
            $was = (int) ($_SESSION[\Radiance\Support::VIEW_SELF] ?? $_SESSION['rpos_person_id']);
            \Radiance\Activity::log($db, 'support.signed_out', 'employees', (string) $was, $support, null, null, $was);
            $_SESSION = ['rpos_csrf' => bin2hex(random_bytes(32))];
            session_regenerate_id(true);
        }

        // an access key's session (#213, core/AccessKey): the key is read again on every request; gone, revoked or past its
        // end, the holder is signed out at once and the next page says why (the sign-in page, or the closed page)
        $key = defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR')
            ? \Radiance\AccessKey::check_session($db, $_SESSION, \Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT, time())
            : (isset($_SESSION[\Radiance\AccessKey::SESSION]) ? 'gone' : 'none');
        if ($key !== 'none' && $key !== 'ok') {
            $was = (int) $_SESSION['rpos_person_id'];
            \Radiance\Activity::log($db, 'access_key.ended', 'employees', (string) $was, $key, null,
                ['key' => is_string($_SESSION[\Radiance\AccessKey::SESSION] ?? null) ? $_SESSION[\Radiance\AccessKey::SESSION] : null, 'reason' => $key], $was);
            $_SESSION = ['rpos_csrf' => bin2hex(random_bytes(32)), \Radiance\AccessKey::NOTICE => ['type' => 'warning', 'text' => \Radiance\AccessKey::ended_line($key), 'open' => false]];
            session_regenerate_id(true);
        }

        // Google (migrations/0048, core/GoogleLinks): a session signed in with Google ends with its link or the shop's
        // switch, and a password set again through Google ends the person's sessions from before; the sign-in page says why
        $google = \Radiance\GoogleLinks::check_session($db, $_SESSION);
        if ($google !== 'none' && $google !== 'ok') {
            $was = (int) $_SESSION['rpos_person_id'];
            \Radiance\Activity::log($db, 'google.session_ended', 'employees', (string) $was, $google, null, null, $was);
            \Radiance\Lang::load('rpos_google');
            $_SESSION = ['rpos_csrf' => bin2hex(random_bytes(32)), 'rpos_login_error' => \Radiance\Lang::line('rpos_google_ended_' . $google)];
            session_regenerate_id(true);
        }

        // IAM Ban (#368, core/RadianceIdBans): a person the owner banned in Radiance ID has their open session ended at their next request,
        // whatever way they signed in; the sign-in page shows the plain refusal once. Never Radiance support, support viewing as someone or an
        // access key's session; one primary-key read, only while the shop's list counts
        if (!empty($_SESSION['rpos_person_id']) && \Radiance\RadianceIdBans::end_session($db, $_SESSION)) {
            session_regenerate_id(true);
        }

        // an employee deleted while signed in is signed out at their next request (core/Auth::session_gone)
        if (\Radiance\Auth::session_gone($db, $_SESSION)) {
            $was = (int) $_SESSION['rpos_person_id'];
            \Radiance\Activity::log($db, 'auth.session_ended', 'employees', (string) $was, 'employee deleted', null, null, $was);
            $_SESSION = ['rpos_csrf' => bin2hex(random_bytes(32)), 'rpos_login_error' => \Radiance\Lang::line(\Radiance\Auth::GONE)];
            session_regenerate_id(true);
        }

        // Radiance support viewing the shop as an employee (#130; owner, 2026-10-27, dialog: "See only, no changes"): Itigil
        // (sso/stop_view) goes through to modules/sso, which ends it; Bumalik sa admin (sso/leave) and signing out end it
        // here first, so whatever they log is Radiance support's; any other change is refused; and the shop file is
        // read-only for the rest of the request (SQLite query_only: per request, no connection is kept), so nothing is
        // ever recorded under that person
        if (\Radiance\Support::viewing($_SESSION) > 0) {
            if ($post && $module === 'sso' && $method === 'stop_view') {
                // modules/sso ends it, and logs whom it was
            } elseif ($post && (($module === 'sso' && $method === 'leave') || ($module === 'login' && $method === 'logout'))) {
                \Radiance\Support::view_end($_SESSION);
            } elseif (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) {
                self::refuse_viewing();
            } else {
                $db->pdo()->exec('PRAGMA query_only = ON');
            }
        }

        // linked mode comes before sign-in
        $refusal = self::linked_refusal($GLOBALS['rpos_env'] ?? [], $module, $method);
        if ($refusal !== null) {
            self::refuse_linked($refusal);
        }

        // the shop's mode from the admin (core/ShopMode; owner, 2026-10-25): maintenance and a ban close every page but
        // for Radiance support, who gets in with its pass from the admin (modules/sso, #124); a ban signs out who is
        // signed in. An access key's holder (#213) works on through a ban; maintenance stops them as everyone (their
        // session kept, as everyone's is)
        $stop = \Radiance\ShopMode::stop(\Radiance\ShopMode::current());
        $key_in = $stop === 'ban' && \Radiance\AccessKey::signed_in($db);
        if ($stop !== null && !\Radiance\Support::signed_in($db) && \Radiance\Support::viewing($_SESSION) === 0 && !$key_in) {
            if ($stop === 'ban' && !empty($_SESSION['rpos_person_id'])) {
                $_SESSION = ['rpos_csrf' => $_SESSION['rpos_csrf']];
                session_regenerate_id(true);
            }
            $signed_in = !empty($_SESSION['rpos_person_id']);
            $through = $module === 'sso' || ($module === 'login' && $post && ($method === 'logout' || !$signed_in));
            if (!$through) {
                self::stop_page($stop);
            }
        }

        // a feature the admin has off for the shop (#326, core/Features::ROUTES): its addresses answer "not in this shop"
        // before the module runs, as a module without its grant is refused; signed out, the sign-in comes first (and the
        // time clock's own page stays its off page, core/TimeClock::on)
        if (!empty($_SESSION['rpos_person_id'])) {
            $feature = \Radiance\Features::route_off($module, $method) ?? \Radiance\Plan::route_off($module, $method);
            if ($feature !== null) {
                $this->refuse_feature($feature);
            }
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
     * The answer to an address of a feature the admin has off for the shop (#326): 403 and "This shop's POS v3 doesn't
     * have …", as feature_response() says it
     */
    private function refuse_feature(string $feature): never
    {
        $response = self::feature_response($feature, $_SERVER);
        http_response_code($response['status']);
        header('Cache-Control: no-store');
        foreach ($response['headers'] as $header) {
            header($header);
        }
        if ($response['body'] !== null) {
            echo $response['body'];
            exit;
        }
        // a whole page: the shop's layout (its menu, without the feature) and the words, with the way back Home; no
        // tutorials offered on it (the feature's own are hidden, another page's would not be about this one)
        $this->templates->radiance(['title' => \Radiance\Features::name($feature), 'view_module' => 'templates', 'view_file' => 'feature_off',
            'rpos_feature' => $feature, 'rpos_tutorials_here' => true]);
        exit;
    }

    /**
     * What a feature that's off answers (#326): JSON {"success": false, "error": "feature_off", "feature": <id>,
     * "message"} to an HTMX, AJAX or POST request (an HTMX one also gets the message as a toast and keeps its page, as
     * linked mode answers), a whole page otherwise (body null: the layout's views/feature_off.php)
     * @return array{status: int, headers: list<string>, body: ?string}
     */
    public static function feature_response(string $feature, array $server): array
    {
        $message = \Radiance\Features::refusal($feature);
        $htmx = !empty($server['HTTP_HX_REQUEST']);
        $ajax = strtolower((string) ($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ($htmx || $ajax || ($server['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            $headers = ['Content-Type: application/json; charset=utf-8'];
            if ($htmx) {
                $headers[] = 'HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'warning', 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP);
                $headers[] = 'HX-Reswap: none';
            }

            return ['status' => 403, 'headers' => $headers,
                'body' => (string) json_encode(['success' => false, 'error' => 'feature_off', 'feature' => $feature, 'message' => $message], JSON_UNESCAPED_UNICODE)];
        }

        return ['status' => 403, 'headers' => [], 'body' => null];
    }

    /** A change while viewing as an employee (#130): refused, said as a toast to HTMX, the page left as it is */
    private static function refuse_viewing(): never
    {
        http_response_code(403);
        header('Cache-Control: no-store');
        $text = \Radiance\Lang::line('rpos_support_view_refused');
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Reswap: none');
            header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'warning', 'message' => $text]], JSON_HEX_TAG | JSON_HEX_AMP));
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        exit;
    }

    /** The maintenance or closed page (modules/templates/views/shop_stop.php); an HTMX request reloads into it */
    private static function stop_page(string $stop): never
    {
        http_response_code($stop === 'ban' ? 403 : 503);
        header('Cache-Control: no-store');
        if ($stop === 'maintenance') {
            header('Retry-After: 300');
        }
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Refresh: true');
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        $company = \Radiance\AppConfig::get('company');
        // a closed shop's page offers "Have an access key?" (#213), opened with the reason after a refused key or a key's
        // session that ended; maintenance's page stays as it was (the notice waits for the sign-in page)
        $access_key = null;
        if ($stop === 'ban') {
            $notice = $_SESSION[\Radiance\AccessKey::NOTICE] ?? null;
            unset($_SESSION[\Radiance\AccessKey::NOTICE]);
            $access_key = is_array($notice) && is_string($notice['text'] ?? null) ? $notice : [];
        }
        require dirname(__DIR__) . '/templates/views/shop_stop.php';
        exit;
    }

    /**
     * The language of this request (C-099): the signed-in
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

    // ------------------------------------------------------------------ linked mode (C-076)

    /** Linked mode: the shop's .env says RADIANCE_LINKED=true (exactly) */
    public static function linked(?array $env = null): bool
    {
        $env ??= $GLOBALS['rpos_env'] ?? [];

        return ($env['RADIANCE_LINKED'] ?? null) === 'true';
    }

    /** A whole module managed in Radiance Store, so it leaves the menu */
    public static function locked_module(string $module_id, ?array $env = null): bool
    {
        return self::linked($env) && (self::LINKED_LOCKS[strtolower($module_id)] ?? null) === '*';
    }

    /**
     * The menu (or the home / office grid) without the retired modules (RETIRED) and the ones linked mode takes away
     * @param array<int, array<string, mixed>> $modules rows with module_id
     * @return array<int, array<string, mixed>>
     */
    public static function menu_without_locked(array $modules, ?array $env = null): array
    {
        $modules = array_values(array_filter($modules, static fn ($m): bool => !in_array(strtolower((string) ($m['module_id'] ?? '')), self::RETIRED, true)));
        if (!self::linked($env)) {
            return $modules;
        }

        return array_values(array_filter($modules, static fn ($m): bool => !self::locked_module((string) ($m['module_id'] ?? ''), $env)));
    }

    /**
     * The refusal's language key when linked mode refuses $module/$method, else null:
     * receivings for any receivings or orders action, products for the item and item kit writes
     */
    public static function linked_refusal(array $env, string $module, string $method): ?string
    {
        if (!self::linked($env)) {
            return null;
        }
        $module = strtolower($module);
        $method = strtolower($method);
        $locked = self::LINKED_LOCKS[$module] ?? null;
        if ($locked === null || ($locked !== '*' && !in_array($method, $locked, true))) {
            return null;
        }

        return in_array($module, ['receivings', 'orders'], true) ? 'rpos_radiance_linked_receivings' : 'rpos_radiance_linked_products';
    }

    /**
     * The 403 linked mode answers: JSON {"success":false,"message":...} to an HTMX, AJAX
     * or POST request (an HTMX one also gets the message as a toast and keeps its page), a short page otherwise
     * @return array{status: int, headers: array<int, string>, body: string}
     */
    public static function linked_response(string $key, array $server): array
    {
        $message = \Radiance\Lang::line($key);
        $htmx = !empty($server['HTTP_HX_REQUEST']);
        $ajax = strtolower((string) ($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ($htmx || $ajax || ($server['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $headers = ['Content-Type: application/json'];
            if ($htmx) {
                $headers[] = 'HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'danger', 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP);
                $headers[] = 'HX-Reswap: none';
            }

            return ['status' => 403, 'headers' => $headers, 'body' => (string) json_encode(['success' => false, 'message' => $message])];
        }

        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $body = '<!DOCTYPE html><html lang="' . $e(\Radiance\Lang::code()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $e(\Radiance\Lang::line('rpos_radiance_linked_title')) . '</title></head>'
            . '<body style="font-family:sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;line-height:1.5">'
            . '<h1 style="font-size:1.25rem">' . $e($message) . '</h1>'
            . '<p>' . $e(\Radiance\Lang::line('rpos_radiance_linked_selling')) . '</p>'
            . '<p><a href="' . $e(rtrim(BASE_URL, '/') . '/sales') . '">' . $e(\Radiance\Lang::line('rpos_radiance_linked_back')) . '</a></p></body></html>';

        return ['status' => 403, 'headers' => ['Content-Type: text/html; charset=utf-8'], 'body' => $body];
    }

    private static function refuse_linked(string $key): never
    {
        [$module, $method] = self::route();
        error_log('Radiance link refused ' . $module . '/' . $method);
        $response = self::linked_response($key, $_SERVER);
        http_response_code($response['status']);
        foreach ($response['headers'] as $header) {
            header($header);
        }
        echo $response['body'];
        exit;
    }

    /** @return array{0: string, 1: string} this request's module and method */
    private static function route(): array
    {
        return self::clean_route(SEGMENTS, DEFAULT_MODULE, DEFAULT_METHOD);
    }

    /**
     * The module and method Core dispatches for $segments, cleaned exactly as engine/Core.php serve_controller() cleans
     * them (lowercase, no query string, the module reduced to a-z 0-9 - _), so "Receivings." cannot reach Receivings
     * past linked mode
     * @param array<int, string> $segments SEGMENTS: [shop, module, method, ...]
     * @return array{0: string, 1: string}
     */
    public static function clean_route(array $segments, string $default_module = 'home', string $default_method = 'index'): array
    {
        $module = (string) preg_replace('/[^a-z0-9-_]/', '', strtolower(explode('?', (string) ($segments[1] ?? ''))[0]));
        $method = strtolower(explode('?', (string) ($segments[2] ?? ''))[0]);

        return [$module !== '' ? $module : $default_module, $method !== '' ? $method : $default_method];
    }
}

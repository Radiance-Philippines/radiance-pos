<?php
/**
 * Signing in and out with the shop's employees (core/Auth.php has the rules).
 *   GET  login          the sign-in page (radianceph.com's news beside one portrait card)
 *   POST login/submit   username + password (+ reCAPTCHA when the shop turned it on); refused, it goes back to the
 *                       sign-in page with the message once and both fields empty, as after any failed
 *                       sign-in (its form posts to login itself). "super" is always refused (#124): Radiance support
 *                       signs in from admin.radianceph.com (modules/sso)
 *   POST login/logout   signs out (a POST with the CSRF token, never a link)
 *   GET  login/pay_qr   the payment QR of an unpaid balance (core/ShopMode)
 *   POST login/key      an access key from the admin (#213, core/AccessKey), typed under "Have an access key?" on this
 *                       page or on the closed page: a good one signs its holder in as the key's label with the owner's
 *                       rights (also while the shop is closed); refused, back to the page it came from with the reason
 *                       once. The key goes in the form's body only, never an address, and is never logged.
 */
class Login extends Trongate
{
    /** the refusal shown once by the next sign-in page */
    private const FLASH = 'rpos_login_error';

    public function index(): void
    {
        if (!empty($_SESSION['rpos_person_id'])) {
            redirect(BASE_URL);
        }
        $error = isset($_SESSION[self::FLASH]) && is_string($_SESSION[self::FLASH]) ? $_SESSION[self::FLASH] : '';
        unset($_SESSION[self::FLASH]);
        $this->page(['error' => $error]);
    }

    public function submit(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL . 'login');
        }
        $username = (string) ($_POST['username'] ?? '');
        $db = new Db();
        [$result, $person_id] = \Radiance\Auth::attempt(
            $db,
            $username,
            (string) ($_POST['password'] ?? ''),
            fn (string $response): bool => $this->recaptcha($response),
            (string) ($_POST['g-recaptcha-response'] ?? '')
        );
        // the activity log (#97): every sign-in, and every refused one with the username typed (never the password)
        \Radiance\Activity::log($db, $result === \Radiance\Auth::OK ? 'auth.sign_in' : 'auth.failed', 'employees', $result === \Radiance\Auth::OK ? (string) $person_id : '', mb_substr(trim($username), 0, 64) . ($result === \Radiance\Auth::OK ? '' : ' · ' . (is_string($result) ? $result : 'refused')), null, null, $result === \Radiance\Auth::OK ? (int) $person_id : 0);
        if ($result !== \Radiance\Auth::OK) {
            $_SESSION[self::FLASH] = match ($result) {
                \Radiance\Auth::UNPAID => \Radiance\Lang::line('rpos_radiance_unpaid'),
                \Radiance\Auth::STOPPED => \Radiance\Lang::line('rpos_mode_signin_stopped'),
                default => \Radiance\Lang::line($result),
            };
            redirect(BASE_URL . 'login');
        }
        $this->signed_in($person_id);
        redirect(BASE_URL);
    }

    /**
     * POST login/passkey_options {username} (JSON): what the browser's navigator.credentials.get() is given to sign that
     * person in with a passkey (the owner's dialog: "Username, then fingerprint"): only their passkeys in this shop. A
     * username the shop doesn't have, or someone without a passkey, gets the same shape of answer (core/Passkeys::decoys)
     */
    public function passkey_options(): void
    {
        \Radiance\Lang::load('rpos_passkey');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->passkey_json(405, ['ok' => false]);

            return;
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $username = is_array($body) && is_string($body['username'] ?? null) ? trim($body['username']) : '';
        if ($username === '') {
            $this->passkey_json(422, ['ok' => false, 'message' => \Radiance\Lang::line('rpos_passkey_need_username')]);

            return;
        }
        $closed = \Radiance\Auth::gate();
        if ($closed !== null) {
            $this->passkey_json(403, ['ok' => false, 'message' => \Radiance\Lang::line($closed === \Radiance\Auth::UNPAID ? 'rpos_radiance_unpaid' : 'rpos_mode_signin_stopped')]);

            return;
        }
        $db = new Db();
        $person_id = \Radiance\Auth::person($db, $username);
        $ids = $person_id > 0 ? \Radiance\Passkeys::ids($db, $person_id) : [];
        $challenge = \Radiance\Passkey::challenge();
        $_SESSION['rpos_passkey_signin'] = ['challenge' => $challenge, 'person_id' => $person_id, 'username' => mb_substr($username, 0, 64), 'until' => time() + \Radiance\Passkey::CHALLENGE_SECONDS];
        $rp = \Radiance\Passkey::rp(BASE_URL);
        $this->passkey_json(200, ['ok' => true, 'options' => \Radiance\Passkey::request_options($rp['id'], $challenge,
            $ids !== [] ? $ids : \Radiance\Passkeys::decoys(defined('RPOS_TENANT') ? RPOS_TENANT : '', $username))]);
    }

    /**
     * POST login/passkey {credential: get()'s answer} (JSON): signed in as the person passkey_options named, when it is
     * one of their passkeys and the shop takes sign-ins (core/Auth::gate); in the activity log as a sign-in, the passkey
     * named (or a refused one). Answers {ok, redirect} or {ok: false, message}
     */
    public function passkey(): void
    {
        \Radiance\Lang::load('rpos_passkey');
        $asked = $_SESSION['rpos_passkey_signin'] ?? null;
        unset($_SESSION['rpos_passkey_signin']); // one try a challenge
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !is_array($asked) || (int) ($asked['until'] ?? 0) < time() || !is_array($body) || !is_array($body['credential'] ?? null)) {
            $this->passkey_json(422, ['ok' => false, 'message' => \Radiance\Lang::line('rpos_passkey_signin_failed')]);

            return;
        }
        $db = new Db();
        $username = (string) $asked['username'];
        $closed = \Radiance\Auth::gate();
        $rp = \Radiance\Passkey::rp(BASE_URL);
        // the person again: deleted or removed since the challenge, they no longer sign in
        $person_id = (int) $asked['person_id'] > 0 && \Radiance\Auth::person($db, $username) === (int) $asked['person_id'] ? (int) $asked['person_id'] : 0;
        $check = $closed === null
            ? \Radiance\Passkeys::sign_in($db, $person_id, $body['credential'], (string) $asked['challenge'], $rp['id'], [$rp['origin']], date('Y-m-d H:i:s'))
              // (the web's own origin only: an app signs in through sync/passkey)
            : ['ok' => false, 'error' => $closed];
        \Radiance\Activity::log($db, $check['ok'] ? 'auth.sign_in' : 'auth.failed', 'employees', $check['ok'] ? (string) $person_id : '',
            $username . ' · passkey' . ($check['ok'] ? ': ' . $check['name'] : ' · ' . (string) $check['error']), null, null, $check['ok'] ? $person_id : 0);
        if (!$check['ok']) {
            $message = match ($closed) {
                \Radiance\Auth::UNPAID => \Radiance\Lang::line('rpos_radiance_unpaid'),
                \Radiance\Auth::STOPPED => \Radiance\Lang::line('rpos_mode_signin_stopped'),
                default => \Radiance\Lang::line('rpos_passkey_signin_failed'),
            };
            $this->passkey_json(401, ['ok' => false, 'message' => $message]);

            return;
        }
        $this->signed_in($person_id);
        $this->passkey_json(200, ['ok' => true, 'redirect' => BASE_URL]);
    }

    /**
     * GET login/pass?t=<token>: a one-time pass from the app (core/WebPass, sync/office/web-pass): signed in as the
     * person signed in on that paired device, on the page the app asked for, once and within 60 seconds, while the shop
     * takes sign-ins and the person still signs in here; in the activity log as a sign-in "from the app". Anything else:
     * the sign-in page, saying the link is used or too old
     */
    public function pass(): void
    {
        $db = new Db();
        $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
        $pass = \Radiance\WebPass::take($db, $token, time());
        $username = $pass !== null ? (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $pass['person_id']]) ?? '') : '';
        if ($pass === null || \Radiance\Auth::gate() !== null || \Radiance\Auth::person($db, $username) !== $pass['person_id']) {
            \Radiance\Lang::load('login');
            $_SESSION[self::FLASH] = \Radiance\Lang::line('login_web_pass_expired');
            redirect(BASE_URL . 'login');

            return;
        }
        $device = (string) ($db->value('SELECT name FROM {rpos_devices} WHERE device_id = :d', ['d' => $pass['device_id']]) ?? '');
        \Radiance\Activity::log($db, 'auth.sign_in', 'employees', (string) $pass['person_id'], trim($username . ' · from the app: ' . $device, ' :'), null, null, $pass['person_id']);
        $this->signed_in($pass['person_id']);
        redirect(BASE_URL . $pass['page']);
    }

    /** Signed in: a new session id (an id seen before signing in is worthless), its CSRF token, Home's menu, Sinag's start */
    private function signed_in(int $person_id): void
    {
        session_regenerate_id(true);
        $_SESSION['rpos_person_id'] = $person_id;
        $_SESSION['rpos_menu_group'] = 'home';
        $_SESSION['rpos_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['rpos_start'] = 1; // Sinag's start on the first page (#222)
    }

    private function passkey_json(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    }

    /**
     * POST login/key (#213): an access key. Open without signing in (modules/guard OPEN), and through a closed shop's
     * page (a sign-in POST); maintenance refuses it as it refuses everyone (core/AccessKey::attempt).
     */
    public function key(): void
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL . 'login');
        }
        if (!empty($_SESSION['rpos_person_id'])) {
            redirect(BASE_URL);
        }
        $db = new Db();
        $now = time();
        $ip = mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            $result = ['ok' => false, 'reason' => 'no_shop', 'key' => null];
        } else {
            $result = \Radiance\AccessKey::attempt(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT_DIR, RPOS_TENANT, $_POST['access_key'] ?? null, $ip, \Radiance\ShopMode::current(), $now);
        }
        unset($_POST['access_key']);
        if (!$result['ok']) {
            // the reason (and the key's label when it was one) in the log, by no one; never the key itself
            if ($result['reason'] !== 'limited' || !empty($result['first'])) {
                $key = $result['key'];
                \Radiance\Activity::log($db, $result['reason'] === 'limited' ? 'access_key.limited' : 'access_key.failed', 'access_keys', $key['id'] ?? '',
                    $result['reason'] . ($key !== null ? ' · ' . $key['label'] : ''), null, null, 0);
            }
            $_SESSION[\Radiance\AccessKey::NOTICE] = ['type' => 'danger', 'text' => \Radiance\AccessKey::refused_line($result), 'open' => true];
            redirect(BASE_URL . 'login');
        }
        $key = $result['key'];
        try {
            $person_id = \Radiance\AccessKey::person($db, $key, $now);
        } catch (\Throwable $e) {
            error_log('radiance-pos: an access key\'s employee could not be made: ' . $e->getMessage());
            $_SESSION[\Radiance\AccessKey::NOTICE] = ['type' => 'danger', 'text' => \Radiance\Lang::line('rpos_access_key_failed'), 'open' => true];
            redirect(BASE_URL . 'login');
        }
        \Radiance\AccessKey::start($person_id, $key, $now);
        \Radiance\AccessKey::used(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT, $key['id'], $now, true);
        // the summary gets " · Access key: <label>" from the session (core/Activity)
        \Radiance\Activity::log($db, 'access_key.signed_in', 'employees', (string) $person_id, 'until ' . date('Y-m-d H:i', $key['expires_at']), null,
            ['key' => $key['id'], 'label' => $key['label'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $key['expires_at']), 'made_by' => $key['created_by'], 'mode' => \Radiance\ShopMode::current()['mode']], $person_id);
        $_SESSION['rpos_start'] = 1; // Sinag's start on the first page (#222)
        redirect(BASE_URL);
    }

    public function logout(): void
    {
        if (!empty($_SESSION['rpos_person_id'])) {
            \Radiance\Activity::log(new Db(), 'auth.sign_out', 'employees', (string) (int) $_SESSION['rpos_person_id']);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?: 'Lax']);
        }
        session_destroy();
        redirect(BASE_URL . 'login');
    }

    /**
     * GET login/pay_qr: the payment QR of the shop's unpaid balance (core/ShopMode), from the file the admin keeps
     * outside the website; open without signing in, as the sign-in page shows it too
     */
    public function pay_qr(): void
    {
        $mode = \Radiance\ShopMode::current();
        $file = defined('RPOS_TENANT_DIR') && $mode['mode'] === 'balance' ? \Radiance\ShopMode::qr_path(\Radiance\ShopMode::home(RPOS_TENANT_DIR), $mode) : null;
        if ($file === null) {
            http_response_code(404);
            exit;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext]);
        header('Cache-Control: private, max-age=300');
        header('Content-Length: ' . (string) filesize($file));
        readfile($file);
        exit;
    }

    /** reCAPTCHA v2; private, so no URL reaches it */
    private function recaptcha(string $response): bool
    {
        if ($response === '' || !function_exists('curl_init')) {
            return false;
        }
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['secret' => \Radiance\AppConfig::get('gcaptcha_secret_key'), 'response' => $response, 'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        $status = json_decode((string) curl_exec($ch), true);

        return !empty($status['success']);
    }

    private function page(array $data = []): void
    {
        // "Have an access key?" (#213): opened, with the reason, after a refused key or a key's session that ended
        $notice = $_SESSION[\Radiance\AccessKey::NOTICE] ?? null;
        unset($_SESSION[\Radiance\AccessKey::NOTICE]);
        $data['access_key'] = is_array($notice) && is_string($notice['text'] ?? null) ? $notice : null;
        \Radiance\Lang::load('rpos_access_key');
        \Radiance\Lang::load('rpos_passkey');
        $data['news'] =\Radiance\News::posts(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : APPPATH . 'storage/cache');
        $data['logo'] = \Radiance\AppConfig::get('company_logo');
        // the time clock on this PC (#202): the branch the register was opened at here (or the PC the owner set), its QR
        // under the form, its own card, the news kept (#208), while no one is signed in; nothing when it cannot be worked
        // out
        try {
            $data['clock'] = \Radiance\TimeClock::this_pc(new Db(), $_COOKIE);
        } catch (\Throwable $e) {
            error_log('radiance-pos: the sign-in page\'s time clock: ' . $e->getMessage());
            $data['clock'] = null;
        }
        if ($data['clock'] !== null) {
            \Radiance\Lang::load('rpos_clock');
        }
        // Sinag's update notice (#129) on this page too (modules/templates: Templates::update_meta)
        require_once dirname(__DIR__) . '/templates/Templates.php';
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/signin.php';
    }
}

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
        session_regenerate_id(true); // a new session id once signed in: an id seen before signing in is worthless
        $_SESSION['rpos_person_id'] = $person_id;
        $_SESSION['rpos_menu_group'] = 'home';
        $_SESSION['rpos_csrf'] = bin2hex(random_bytes(32));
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

    /**
     * Whether the sign-in card shows "✓ BIR Compliant" (#100): only the earned badge, never what is missing (the page is
     * public); false when it cannot be worked out
     */
    private static function bir_compliant(): bool
    {
        try {
            require_once dirname(__DIR__) . '/config/lib/Store.php';

            return \RposConfig\Checks::badge_view(\RposConfig\Store::bir_badge(new Db()), false, true) !== null;
        } catch (\Throwable $e) {
            error_log('radiance-pos: the BIR badge could not be worked out: ' . $e->getMessage());

            return false;
        }
    }

    private function page(array $data = []): void
    {
        $data['news'] = \Radiance\News::posts(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : APPPATH . 'storage/cache');
        $data['logo'] = \Radiance\AppConfig::get('company_logo');
        $data['bir_compliant'] = self::bir_compliant();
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

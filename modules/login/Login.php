<?php
/**
 * Signing in and out with the shop's OSPOS employees (core/Auth.php has the rules).
 *   GET  login          the sign-in page (RadOSPOS views/login.php: radianceph.com's news beside one portrait card)
 *   POST login/submit   username + password (+ reCAPTCHA when the shop turned it on)
 *   POST login/logout   signs out (a POST with the CSRF token, never a link)
 */
class Login extends Trongate
{
    public function index(): void
    {
        if (!empty($_SESSION['rpos_person_id'])) {
            redirect(BASE_URL);
        }
        $this->page();
    }

    public function submit(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL . 'login');
        }
        $username = (string) ($_POST['username'] ?? '');
        [$result, $person_id] = \Radiance\Auth::attempt(
            new Db(),
            $username,
            (string) ($_POST['password'] ?? ''),
            fn (string $response): bool => $this->recaptcha($response),
            (string) ($_POST['g-recaptcha-response'] ?? '')
        );
        if ($result !== \Radiance\Auth::OK) {
            http_response_code(422);
            $message = $result === \Radiance\Auth::UNPAID ? 'Please pay your subscription to continue using POS!' : \Radiance\Lang::line($result);
            $this->page(['error' => $message, 'username' => $username]);

            return;
        }
        session_regenerate_id(true); // a new session id once signed in: an id seen before signing in is worthless
        $_SESSION['rpos_person_id'] = $person_id;
        $_SESSION['rpos_menu_group'] = 'home';
        $_SESSION['rpos_csrf'] = bin2hex(random_bytes(32));
        redirect(BASE_URL);
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?: 'Lax']);
        }
        session_destroy();
        redirect(BASE_URL . 'login');
    }

    /** reCAPTCHA v2 (Login::gcaptcha_check in RadOSPOS); private, so no URL reaches it */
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
        $data['news'] = \Radiance\News::posts(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : APPPATH . 'storage/cache');
        $data['logo'] = \Radiance\AppConfig::get('company_logo');
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/signin.php';
    }
}

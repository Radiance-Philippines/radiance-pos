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
 *   GET  login/google   (?for=reset) "Sign in with Google" (core/Google; migrations/0048): only while the shop takes it
 *                       (Google::on) and in a browser its person marked as their own device in Profile (the owner's
 *                       answer: own devices only); the round in the session, then Google (303)
 *   GET  login/google_return  Google's answer, through the site root's /oauth/google: a sign-in (the account's link
 *                       gives the person, core/Auth's rules), a link from Profile (home/google_link), or a new password
 *                       (?for=reset; the owner's answer: "a forgotten password can be set after a fresh Google sign-in")
 *   GET|POST login/google_password  the new password after a Google sign-in (?for=reset), within 5 minutes, once: the
 *                       person's other sign-ins end, they and the owner are told (a notice), then they are signed in
 *   GET|POST login/new_password  a shop's admin still on the password the shop was made with sets a new one
 *                       (core/NewPassword): every sign-in above marks the session, and the layout asks in a modal after
 *                       signing in (#331; owner, 2026-11-12: "makakalogin paren sila tapos modal lang ... and remind me
 *                       later"), whose Save posts here; this is also a plain page of its own. Nothing is ever held for it
 *   POST login/new_password_decline  the modal's "Don't ask me again" (#358): never asked again, logged
 *                       (core/NewPassword::decline); JSON for the modal's script, else back to its page with the toast
 *   POST login/new_password_later  the modal's "Remind me later": the mark gone for this session only, the modal back at
 *                       the next sign-in while the shop file still asks (rpos_person_auth.new_password_due)
 */
class Login extends Trongate
{
    /** the refusal shown once by the next sign-in page */
    private const FLASH = 'rpos_login_error';
    /** a Google round (core/Google::start), one use */
    private const GOOGLE = 'rpos_google';
    /** a new password after a Google sign-in: person_id, link_id, until */
    private const GOOGLE_RESET = 'rpos_google_reset';
    /** how long the new password's page waits after the Google sign-in (seconds) */
    private const GOOGLE_RESET_SECONDS = 300;
    /** A toast on the next whole page (modules/templates) */
    public const PAGE_TOAST = 'rpos_page_toast';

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
        \Radiance\Activity::log($db, $result === \Radiance\Auth::OK ? 'auth.sign_in' : 'auth.failed', 'employees', $result === \Radiance\Auth::OK ? (string) $person_id : '', mb_substr(trim($username), 0, 64) . ($result === \Radiance\Auth::OK ? '' : ' · ' . (is_string($result) ? $result : 'refused')) . ((string) \Radiance\Auth::how() !== '' ? ' · password · ' . \Radiance\Auth::how() : ''), null, null, $result === \Radiance\Auth::OK ? (int) $person_id : 0);
        if ($result !== \Radiance\Auth::OK) {
            $_SESSION[self::FLASH] = match ($result) {
                \Radiance\Auth::UNPAID => \Radiance\Lang::line('rpos_radiance_unpaid'),
                \Radiance\Auth::STOPPED => \Radiance\Lang::line('rpos_mode_signin_stopped'),
                \Radiance\Auth::LIMITED => \Radiance\Lang::line(\Radiance\Auth::LIMITED, (string) \Radiance\Auth::wait()),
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
            if (!empty($check['banned'])) {
                \Radiance\Lang::load('rpos_iam'); // IAM Ban (#368): the passkey checked, the person is banned: the plain refusal
            }
            $message = match (true) {
                $closed === \Radiance\Auth::UNPAID => \Radiance\Lang::line('rpos_radiance_unpaid'),
                $closed === \Radiance\Auth::STOPPED => \Radiance\Lang::line('rpos_mode_signin_stopped'),
                !empty($check['banned']) => \Radiance\Lang::line(\Radiance\Auth::BANNED),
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
        // IAM Ban (#368): the pass has checked; a person on the shop's list of banned people is refused with the plain refusal
        if (\Radiance\RadianceIdBans::has($db, $pass['person_id'])) {
            \Radiance\Lang::load('rpos_iam');
            \Radiance\Activity::log($db, 'auth.failed', 'employees', '', mb_substr($username, 0, 64) . ' · from the app · ' . \Radiance\RadianceIdDecide::HOW_BANNED, null, null, 0);
            $_SESSION[self::FLASH] = \Radiance\Lang::line(\Radiance\Auth::BANNED);
            redirect(BASE_URL . 'login');

            return;
        }
        $device = (string) ($db->value('SELECT name FROM {rpos_devices} WHERE device_id = :d', ['d' => $pass['device_id']]) ?? '');
        \Radiance\Activity::log($db, 'auth.sign_in', 'employees', (string) $pass['person_id'], trim($username . ' · from the app: ' . $device, ' :'), null, null, $pass['person_id']);
        $this->signed_in($pass['person_id']);
        redirect(BASE_URL . $pass['page']);
    }

    // ------------------------------------------------------------------ Google (migrations/0048, core/Google)

    /** GET login/google (?for=reset): a Google round started, then Google (303) */
    public function google(): void
    {
        header('Cache-Control: no-store');
        \Radiance\Lang::load('rpos_google');
        if (!empty($_SESSION['rpos_person_id'])) {
            redirect(BASE_URL);
        }
        $db = new Db();
        $now = time();
        $closed = \Radiance\Auth::gate();
        $refused = match (true) {
            !defined('RPOS_TENANT') || !\Radiance\Google::on($db) => 'rpos_google_off',
            !\Radiance\Google::own_device($_COOKIE) => 'rpos_google_not_own',
            $closed === \Radiance\Auth::UNPAID => 'rpos_radiance_unpaid',
            $closed === \Radiance\Auth::STOPPED => 'rpos_mode_signin_stopped',
            !\Radiance\Google::take('ip:' . self::ip(), 'round', \Radiance\Google::ROUNDS, \Radiance\Google::ROUND_WINDOW, $now) => 'rpos_google_wait',
            default => null,
        };
        if ($refused !== null) {
            $_SESSION[self::FLASH] = \Radiance\Lang::line($refused);
            redirect(BASE_URL . 'login');
        }
        $start = \Radiance\Google::start(RPOS_TENANT, ($_GET['for'] ?? '') === 'reset' ? 'reset' : 'signin', 0, BASE_URL, $now);
        $_SESSION[self::GOOGLE] = $start['round'];
        self::to_google($start['url']);
    }

    /** Google's address, answered as a 303 (no referrer, never kept) */
    public static function to_google(string $url): never
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $url, true, 303);
        exit;
    }

    /**
     * GET login/google_return: Google's answer. The round's state compared and dropped (one try); the code traded and the
     * id_token checked (core/Google::verify); then the round's purpose: a sign-in, a link (the same person still signed
     * in), or a new password (its page). Every refusal in the activity log (google.refused; an account no one here has
     * as sub#<hash>, never its email) and counted: 5 in 10 minutes from one address and it waits
     */
    public function google_return(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        \Radiance\Lang::load('rpos_google');
        $db = new Db();
        $now = time();
        $ip = 'ip:' . self::ip();
        $round = $_SESSION[self::GOOGLE] ?? null;
        unset($_SESSION[self::GOOGLE]);
        $purpose = is_array($round) && in_array($round['purpose'] ?? null, \Radiance\Google::PURPOSES, true) ? (string) $round['purpose'] : 'signin';
        $person = is_array($round) ? (int) ($round['person_id'] ?? 0) : 0;
        $fail = function (string $key, string $why, array $args = []) use ($db, $ip, $now, $purpose, &$person): never {
            \Radiance\Google::take($ip, 'refused', PHP_INT_MAX, \Radiance\Google::REFUSED_WINDOW, $now);
            \Radiance\Activity::log($db, 'google.refused', 'employees', $person > 0 ? (string) $person : '', $purpose . ' · ' . $why, null, null, $person > 0 ? $person : 0);
            $this->google_back($purpose, $person, 'danger', \Radiance\Lang::line($key, ...$args));
        };
        if (\Radiance\Google::used_up($ip, 'refused', \Radiance\Google::REFUSED, \Radiance\Google::REFUSED_WINDOW, $now)) {
            $this->google_back($purpose, $person, 'danger', \Radiance\Lang::line('rpos_google_wait'));
        }
        $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
        if (!is_array($round) || (int) ($round['until'] ?? 0) < $now || !is_string($round['state'] ?? null) || $state === '' || !hash_equals($round['state'], $state)) {
            $fail('rpos_google_failed', 'state');
        }
        if (isset($_GET['error'])) {
            // the person said no on Google's page (access_denied), or Google refused the round
            $this->google_back($purpose, $person, 'warning', \Radiance\Lang::line($_GET['error'] === 'access_denied' ? 'rpos_google_cancelled' : 'rpos_google_failed'));
        }
        if (!\Radiance\Google::on($db)) {
            $fail('rpos_google_off', 'switch off');
        }
        $config = (array) \Radiance\Google::config();
        $token = \Radiance\Google::exchange(is_string($_GET['code'] ?? null) ? $_GET['code'] : '', (string) $round['verifier'], BASE_URL);
        if ($token === null) {
            $fail('rpos_google_failed', 'the code was refused');
        }
        $web = (string) $config['web']['client_id'];
        $check = \Radiance\Google::verify($token, $web, [$web], (string) $round['nonce'], $now);
        if (!$check['ok']) {
            $fail('rpos_google_failed', 'check: ' . $check['error']);
        }
        $sub = (string) $check['sub'];
        $email = (string) $check['email'];
        $at = date('Y-m-d H:i:s', $now);
        if ($purpose === 'link') {
            // the same person, still signed in, links it (Profile: home/google_link asked their password again)
            if ($person <= 0 || (int) ($_SESSION['rpos_person_id'] ?? 0) !== $person) {
                $fail('rpos_google_link_signed_out', 'link · signed out');
            }
            $linked = \Radiance\GoogleLinks::link($db, $person, $sub, $email, 'web', $at);
            if (!$linked['ok']) {
                $fail($linked['error'] === 'taken' ? 'rpos_google_taken' : 'rpos_google_has', $linked['error'] === 'taken' ? 'taken · ' . \Radiance\Google::refused_sub($sub) : 'has one already');
            }
            $this->google_back('link', $person, 'success', \Radiance\Lang::line('rpos_google_linked'));
        }
        $link = \Radiance\GoogleLinks::by_sub($db, $sub);
        if ($link === null) {
            $fail('rpos_google_not_linked', 'not linked · ' . \Radiance\Google::refused_sub($sub), [\Radiance\AppConfig::get('company')]);
        }
        $person = $link['person_id'];
        $username = \Radiance\GoogleLinks::username($db, $person);
        $closed = \Radiance\Auth::gate();
        if ($closed !== null) {
            $fail($closed === \Radiance\Auth::UNPAID ? 'rpos_radiance_unpaid' : 'rpos_mode_signin_stopped', $username . ' · the shop takes no sign-in');
        }
        // core/Auth's rules: not deleted, not Radiance support, not an access key's person
        if (\Radiance\Auth::person($db, $username) !== $person) {
            $fail('rpos_google_may_not', $username . ' · may not sign in');
        }
        // P3a (#366): at a Retired shop a person whose cache row says paused or deleted is refused (the same words as any refusal)
        $paused = \Radiance\RadianceIdCache::is_retired($db) ? \Radiance\RadianceIdCache::refuses($db, $person) : null;
        if ($paused !== null) {
            $fail('rpos_google_may_not', $username . ' · Google · ' . $paused);
        }
        // IAM Ban (#368): Google's answer named the person; a person on the shop's list of banned people is refused with the plain refusal
        if (\Radiance\RadianceIdBans::has($db, $person)) {
            \Radiance\Lang::load('rpos_iam');
            $fail(\Radiance\Auth::BANNED, $username . ' · Google · ' . \Radiance\RadianceIdDecide::HOW_BANNED);
        }
        \Radiance\GoogleLinks::used($db, $link['link_id'], $email, $at);
        if ($purpose === 'reset') {
            $_SESSION[self::GOOGLE_RESET] = ['person_id' => $person, 'link_id' => $link['link_id'], 'until' => $now + self::GOOGLE_RESET_SECONDS];
            redirect(BASE_URL . 'login/google_password');
        }
        \Radiance\Activity::log($db, 'auth.sign_in', 'employees', (string) $person, $username . ' · Google', null, null, $person);
        $this->signed_in($person, $link['link_id']);
        redirect(BASE_URL);
    }

    /**
     * GET|POST login/google_password: the new password after a Google sign-in for a forgotten one (5 minutes, once). Under
     * the password's own rules (8 to 72 bytes, typed twice, not the one it was); saved, the person's other sign-ins end
     * (core/GoogleLinks::reset_password), they and whoever holds Employees are told, and they are signed in
     */
    public function google_password(): void
    {
        header('Cache-Control: no-store');
        foreach (['rpos_google', 'employees', 'rpos_people', 'rpos_demo'] as $file) {
            \Radiance\Lang::load($file);
        }
        $db = new Db();
        $now = time();
        $reset = $_SESSION[self::GOOGLE_RESET] ?? null;
        $person = is_array($reset) ? (int) ($reset['person_id'] ?? 0) : 0;
        $link = $person > 0 ? \Radiance\GoogleLinks::by_id($db, (int) ($reset['link_id'] ?? 0)) : null;
        $username = $person > 0 ? \Radiance\GoogleLinks::username($db, $person) : '';
        // IAM Ban (#368): a reset made before the ban (Google had proved who it is) can no longer set a password or sign in: the plain refusal
        if (is_array($reset) && $person > 0 && \Radiance\RadianceIdBans::has($db, $person)) {
            unset($_SESSION[self::GOOGLE_RESET]);
            \Radiance\Lang::load('rpos_iam');
            \Radiance\Activity::log($db, 'auth.failed', 'employees', '', mb_substr($username, 0, 64) . ' · Google, a new password · ' . \Radiance\RadianceIdDecide::HOW_BANNED, null, null, 0);
            $_SESSION[self::FLASH] = \Radiance\Lang::line(\Radiance\Auth::BANNED);
            redirect(BASE_URL . 'login');
        }
        // still the same person, still linked, still allowed in, still in time
        if (!is_array($reset) || (int) ($reset['until'] ?? 0) < $now || $link === null || $link['person_id'] !== $person || !\Radiance\Google::on($db)
            || \Radiance\Auth::gate() !== null || \Radiance\Auth::person($db, $username) !== $person) {
            unset($_SESSION[self::GOOGLE_RESET]);
            $_SESSION[self::FLASH] = \Radiance\Lang::line('rpos_google_reset_expired');
            redirect(BASE_URL . 'login');
        }
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            require_once dirname(__DIR__) . '/home/lib/Home_profile.php';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $repeat = is_string($_POST['repeat_password'] ?? null) ? $_POST['repeat_password'] : '';
            $error = match (true) {
                strlen($password) < Home_profile::PASSWORD_MIN_BYTES => \Radiance\Lang::line('employees_password_minlength'),
                strlen($password) > Home_profile::PASSWORD_MAX_BYTES => \Radiance\Lang::line('rpos_people_password_too_long', (string) Home_profile::PASSWORD_MAX_BYTES),
                $repeat !== $password => \Radiance\Lang::line('employees_password_must_match'),
                \Radiance\Passkeys::password_ok($db, $person, $password) => \Radiance\Lang::line('employees_password_not_must_match'),
                \Radiance\Demo::is_signin($username) => \Radiance\Demo::line('rpos_demo_signin_locked'),
                default => '',
            };
            unset($_POST['password'], $_POST['repeat_password']);
            if ($error === '') {
                try {
                    \Radiance\GoogleLinks::reset_password($db, $person, $link['link_id'], $password, $now);
                } catch (\Radiance\RadianceIdAccountRefused) {
                    // P3a (#366): a Retired shop, Radiance ID didn't take it: nothing was changed, the page again with the words
                    \Radiance\Lang::load('rpos_iam');
                    $error = \Radiance\Lang::line('rpos_iam_account_later');
                } catch (\Radiance\GoogleLinkGone) {
                    // the link was removed while the form was open: nothing was changed, and no sign-in
                    unset($_SESSION[self::GOOGLE_RESET]);
                    $_SESSION[self::FLASH] = \Radiance\Lang::line('rpos_google_reset_expired');
                    redirect(BASE_URL . 'login');
                }
            }
            if ($error === '') {
                unset($_SESSION[self::GOOGLE_RESET]);
                $this->google_reset_notice($db, $person, $now);
                \Radiance\Activity::log($db, 'auth.sign_in', 'employees', (string) $person, $username . ' · Google, a new password', null, null, $person);
                $this->signed_in($person, $link['link_id']);
                // after the reset's own second, so this session is not one of those it ended (core/GoogleLinks::check_session)
                $_SESSION[\Radiance\GoogleLinks::SIGNED_IN_AT] = $now + 1;
                $_SESSION[self::PAGE_TOAST] = ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_google_reset_done')];
                redirect(BASE_URL);
            }
        }
        $row = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :p', ['p' => $person]);
        $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $data = ['name' => $name !== '' ? $name : $username, 'error' => $error, 'logo' => \Radiance\AppConfig::get('company_logo'), 'company' => \Radiance\AppConfig::get('company')];
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/google_password.php';
    }

    /**
     * GET|POST login/new_password: a new password for a shop's admin still on the one the shop was made with
     * (core/NewPassword; owner, 2026-11-10: "yung default pass ng admin date sa bawat instance bigyan sila ng force
     * update password"; asked, never forced, since 2026-11-12, #331). The current password, then the new one twice, under
     * Profile's rules and in its words. A wrong current password changes nothing and is logged as a refused sign-in; it
     * never locks anyone out. Saved: the person's device tokens end, the activity line, a new session id, the mark gone,
     * a toast. From the layout's modal (from=modal): saved or not, back to the page it was on, where a problem shows in
     * the modal again; else this page, the sign-in page's card, with signing out under it. Not asked (or set since, in
     * another browser): Home
     */
    public function new_password(): void
    {
        header('Cache-Control: no-store');
        $person = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($person <= 0) {
            redirect(BASE_URL . 'login');
        }
        $db = new Db();
        // the page opens while the shop file asks, after "Remind me later" too (the modal's mark is this session's only)
        if (!\Radiance\NewPassword::due($db, $person)) {
            unset($_SESSION[\Radiance\NewPassword::SESSION]);
            redirect(BASE_URL);
        }
        $modal = ($_POST['from'] ?? '') === 'modal';
        foreach (['rpos_new_password', 'employees', 'rpos_people'] as $file) {
            \Radiance\Lang::load($file);
        }
        $username = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person]) ?? '');
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $typed = static fn (string $field): string => is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
            [$current, $password, $repeat] = [$typed('current_password'), $typed('password'), $typed('repeat_password')];
            unset($_POST['current_password'], $_POST['password'], $_POST['repeat_password']);
            $problem = \Radiance\NewPassword::problem($db, $person, $current, $password, $repeat);
            if ($problem === null) {
                try {
                    \Radiance\NewPassword::save($db, $person, $password, time(), 'web');
                } catch (\Radiance\RadianceIdAccountRefused) {
                    // P3a (#366): a Retired shop, Radiance ID didn't take it: nothing was changed (the contract's words)
                    \Radiance\Lang::load('rpos_iam');
                    $problem = ['', 'rpos_iam_account_later', []];
                } catch (\Throwable $e) {
                    error_log('radiance-pos login/new_password: ' . get_class($e));
                    $problem = ['', 'employees_unsuccessful_change_password', []];
                }
            } elseif ($problem[0] === 'current_password') {
                // as a refused sign-in is logged (the username, never what was typed)
                \Radiance\Activity::log($db, 'auth.failed', 'employees', (string) $person, $username . ' · new password: the current one was wrong', null, null, $person);
            }
            if ($problem === null) {
                // a new id for the session that now has its own password; the mark gone, Home (or the modal's page)
                session_regenerate_id(true);
                unset($_SESSION[\Radiance\NewPassword::SESSION], $_SESSION[\Radiance\NewPassword::ERROR]);
                $_SESSION[self::PAGE_TOAST] = ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_new_password_done')];
                redirect($modal ? self::back() : BASE_URL);
            }
            $error = \Radiance\Lang::line($problem[1], ...$problem[2]);
            if ($modal) {
                // the modal again on its page, with what to fix (modules/templates); the mark back if it was put off
                $_SESSION[\Radiance\NewPassword::SESSION] = 1;
                $_SESSION[\Radiance\NewPassword::ERROR] = $error;
                redirect(self::back());
            }
        }
        $row = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :p', ['p' => $person]);
        $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $data = ['name' => $name !== '' ? $name : $username, 'error' => $error, 'logo' => \Radiance\AppConfig::get('company_logo'), 'company' => \Radiance\AppConfig::get('company')];
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/new_password.php';
    }

    /**
     * POST login/new_password_later: the new password's modal put off, "Remind me later" (#331; owner, 2026-11-12): the
     * session's mark gone, so no page shows the modal again until the next sign-in; the shop file still asks
     * (rpos_person_auth.new_password_due), and login/new_password and Profile still set it. The modal's script asks for
     * JSON ({ok, message}: the toast); a plain form comes back to its page with the toast
     */
    public function new_password_later(): void
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL);
        }
        if ((int) ($_SESSION['rpos_person_id'] ?? 0) <= 0) {
            redirect(BASE_URL . 'login');
        }
        unset($_SESSION[\Radiance\NewPassword::SESSION], $_SESSION[\Radiance\NewPassword::ERROR]);
        \Radiance\Lang::load('rpos_new_password');
        $message = \Radiance\Lang::line('rpos_new_password_later_done');
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

            return;
        }
        $_SESSION[self::PAGE_TOAST] = ['type' => 'info', 'message' => $message];
        redirect(self::back());
    }

    /**
     * POST login/new_password_decline: "Don't ask me again" (#358; owner, 2026-11-16: "diba dapat sa modal may dont ask me
     * again option"): new_password_due emptied for good (the password unchanged), the activity line, and the session's mark
     * gone. Same answers as new_password_later. Someone not asked (any more) only has the mark taken off
     */
    public function new_password_decline(): void
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            redirect(BASE_URL);
        }
        $person = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($person <= 0) {
            redirect(BASE_URL . 'login');
        }
        \Radiance\Lang::load('rpos_new_password');
        try {
            \Radiance\NewPassword::decline(new Db(), $person, time(), 'web');
        } catch (\Throwable $e) {
            error_log('radiance-pos login/new_password_decline: ' . get_class($e));
            \Radiance\Lang::load('rpos_iam');
            $_SESSION[self::PAGE_TOAST] = ['type' => 'error', 'message' => $e instanceof \Radiance\RadianceIdAccountRefused ? \Radiance\Lang::line('rpos_iam_account_later') : \Radiance\Lang::line('rpos_new_password_decline_failed')];
            redirect(self::back());
        }
        unset($_SESSION[\Radiance\NewPassword::SESSION], $_SESSION[\Radiance\NewPassword::ERROR]);
        $message = \Radiance\Lang::line('rpos_new_password_decline_done');
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

            return;
        }
        $_SESSION[self::PAGE_TOAST] = ['type' => 'info', 'message' => $message];
        redirect(self::back());
    }

    /**
     * The page the new password's modal was on (its form's "back": the address after the shop's own, modules/templates):
     * only a plain address inside this shop and never the sign-in pages; anything else is Home
     */
    private static function back(): string
    {
        $back = is_string($_POST['back'] ?? null) ? ltrim($_POST['back'], '/') : '';

        return preg_match('~^[A-Za-z0-9_\-]+(?:/[A-Za-z0-9_\-]+)*$~', $back) === 1 && preg_match('~^(login|sso)(/|$)~i', $back) !== 1
            ? BASE_URL . $back : BASE_URL;
    }

    /** After a Google round: a link back to Home with a toast, anything else to the sign-in page with the message once */
    private function google_back(string $purpose, int $person, string $type, string $message): never
    {
        if ($purpose === 'link' && $person > 0 && (int) ($_SESSION['rpos_person_id'] ?? 0) === $person) {
            $_SESSION[self::PAGE_TOAST] = ['type' => $type, 'message' => $message];
            redirect(BASE_URL);
            exit;
        }
        $_SESSION[self::FLASH] = $message;
        redirect(BASE_URL . 'login');
        exit;
    }

    /** The person and whoever holds Employees told of a password set again through Google (a WARNING notice, kept) */
    private function google_reset_notice(Db $db, int $person, int $now): void
    {
        try {
            require_once dirname(__DIR__) . '/notices/lib/Notice_store.php';
            $row = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :p', ['p' => $person]);
            $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            $name = $name !== '' ? $name : \Radiance\GoogleLinks::username($db, $person);
            $when = date(\Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A'), $now);
            (new Notice_store($db))->save(null, [
                'category' => 'WARNING',
                'title' => htmlspecialchars(\Radiance\Lang::line('rpos_google_reset_notice_title'), ENT_QUOTES),
                'message' => htmlspecialchars(\Radiance\Lang::line('rpos_google_reset_notice_message', $name, $when), ENT_QUOTES),
                'stock_location' => Notice_store::ALL,
            ], \Radiance\GoogleLinks::told_of_reset($db, $person), $person, date('Y-m-d H:i:s', $now));
        } catch (\Throwable $e) {
            error_log('radiance-pos: the notice of a password set again through Google: ' . $e->getMessage());
        }
    }

    /** The address a request came from, as the access keys count it */
    private static function ip(): string
    {
        return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    }

    /**
     * Signed in: a new session id (an id seen before signing in is worthless), its CSRF token, Home's menu, Sinag's
     * start, when (a password set again through Google ends the sessions from before, modules/guard), the Google link a
     * Google sign-in came with (the session ends with it), and the mark of a shop's admin still on the password the shop
     * was made with (core/NewPassword: the layout's modal asks for a new one, #331; every page still opens)
     */
    private function signed_in(int $person_id, ?int $google_link = null): void
    {
        session_regenerate_id(true);
        $_SESSION['rpos_person_id'] = $person_id;
        $_SESSION['rpos_menu_group'] = 'home';
        $_SESSION['rpos_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['rpos_start'] = 1; // Sinag's start on the first page (#222)
        $_SESSION[\Radiance\GoogleLinks::SIGNED_IN_AT] = time();
        unset($_SESSION[\Radiance\GoogleLinks::SESSION], $_SESSION[self::GOOGLE], $_SESSION[self::GOOGLE_RESET]);
        if ($google_link !== null) {
            $_SESSION[\Radiance\GoogleLinks::SESSION] = $google_link;
        }
        unset($_SESSION[\Radiance\NewPassword::SESSION]);
        if (\Radiance\NewPassword::due(new Db(), $person_id)) {
            $_SESSION[\Radiance\NewPassword::SESSION] = 1;
        }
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
        if ($response === '' || \Radiance\Staging::refuse('recaptcha') || !function_exists('curl_init')) {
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
        // "Sign in with Google" (core/Google): while the shop takes it, in a browser its person marked as their own device
        \Radiance\Lang::load('rpos_google');
        try {
            $data['google'] = \Radiance\Google::on(new Db()) && \Radiance\Google::own_device($_COOKIE);
        } catch (\Throwable $e) {
            $data['google'] = false;
        }
        $data['news'] =\Radiance\News::posts(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : APPPATH . 'storage/cache');
        $data['logo'] = \Radiance\AppConfig::get('company_logo');
        // the time clock on this PC (#202, #430): only the PC the owner or an admin set; its QR under the form, its own
        // card, the news kept (#208), while no one is signed in; nothing when it cannot be worked out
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

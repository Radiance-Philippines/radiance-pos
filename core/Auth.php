<?php
namespace Radiance;

/**
 * Signing in with OSPOS's own employees ({employees}), the same rules as RadOSPOS Employee::login and
 * Login::login_check:
 * - the username must belong to an employee who is not deleted;
 * - hash_version 2 is password_verify (bcrypt); hash_version 1 is the old md5, and a correct md5 password is
 *   upgraded to password_hash on the spot (hash_version 2), as OSPOS does;
 * - while the subscription is off (app_config application_status != 1) only "super" may sign in; so too while the
 *   admin has the shop on maintenance, closed, or on a balance past its due date (core/ShopMode).
 * Fixed here (security): reCAPTCHA, when the shop turns it on, is checked BEFORE the password is accepted;
 * OSPOS signed the person in first, so a failed reCAPTCHA still left a session.
 */
final class Auth
{
    public const OK = 'ok';
    public const BAD_LOGIN = 'login_invalid_username_and_password';
    public const UNPAID = 'unpaid';
    public const BAD_CAPTCHA = 'login_invalid_gcaptcha';
    /** the shop is on maintenance or closed from the admin (core/ShopMode): only "super" */
    public const STOPPED = 'stopped';

    /**
     * @param object $db modules/db Db
     * @param callable|null $captcha fn(string $response): bool, called only when the shop turned reCAPTCHA on
     * @return array{0: string, 1: int} [result, person_id]
     */
    public static function attempt(object $db, string $username, string $password, ?callable $captcha = null, string $captcha_response = ''): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return [self::BAD_LOGIN, 0];
        }
        if (AppConfig::get('application_status', '1') != '1' && $username !== 'super') {
            return [self::UNPAID, 0];
        }
        // the admin's switches (core/ShopMode): maintenance and a ban let only "super" in; so does a balance past its due
        $mode = ShopMode::current();
        if ($username !== 'super' && ShopMode::stop($mode) !== null) {
            return [self::STOPPED, 0];
        }
        if ($username !== 'super' && ShopMode::overdue($mode, date('Y-m-d'))) {
            return [self::UNPAID, 0];
        }
        if (AppConfig::enabled('gcaptcha_enable') && ($captcha === null || !$captcha($captcha_response))) {
            return [self::BAD_CAPTCHA, 0];
        }

        $row = $db->row('SELECT person_id, password, hash_version FROM {employees} WHERE username = :u AND deleted = 0 LIMIT 1', ['u' => $username]);
        if ($row === null) {
            password_verify($password, '$2y$10$gFUzOYCfwK9urqBb4aF4YeKWTGe9kDvUaJeVvzpUo45xb.dv7mJWy'); // a real bcrypt hash of a random value: an unknown name takes as long as a wrong password

            return [self::BAD_LOGIN, 0];
        }

        $person_id = (int) $row['person_id'];
        if ((string) $row['hash_version'] === '2') {
            return password_verify($password, (string) $row['password']) ? [self::OK, $person_id] : [self::BAD_LOGIN, 0];
        }
        if ((string) $row['hash_version'] === '1' && hash_equals((string) $row['password'], md5($password))) {
            $db->update('employees', ['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2], 'person_id = :id', ['id' => $person_id]);

            return [self::OK, $person_id];
        }

        return [self::BAD_LOGIN, 0];
    }
}

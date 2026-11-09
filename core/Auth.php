<?php
namespace Radiance;

/**
 * Signing in with the shop's own employees ({employees}):
 * - the username must belong to an employee who is not deleted;
 * - hash_version 2 is password_verify (bcrypt); hash_version 1 is the old md5, and a correct md5 password is
 *   upgraded to password_hash on the spot (hash_version 2);
 * - while the subscription is off (app_config application_status != 1) nobody signs in here; so too while the admin
 *   has the shop on maintenance, closed, or on a balance past its due date (core/ShopMode). Radiance support gets in
 *   through its pass from the admin (modules/sso), which these switches never stop.
 * - Radiance support ("super", core/Support) never signs in with a password (#124; owner, 2026-10-26: "super seperate
 *   account from their db"), and the sign-in page answers it exactly as a name that is not in the shop, in the same
 *   words and the same time, under any spelling (owner, 2026-10-27: "do not mention those things just say user not
 *   found / normal login"). So is an access key's own employee (#213, core/AccessKey): only its key signs it in.
 * Security: reCAPTCHA, when the shop turns it on, is checked BEFORE the password is accepted, so a failed
 * reCAPTCHA never leaves a session.
 */
final class Auth
{
    public const OK = 'ok';
    public const BAD_LOGIN = 'login_invalid_username_and_password';
    public const UNPAID = 'unpaid';
    public const BAD_CAPTCHA = 'login_invalid_gcaptcha';
    /** the shop is on maintenance or closed from the admin (core/ShopMode): only Radiance support, from the admin */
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
        $closed = self::gate();
        if ($closed !== null) {
            return [$closed, 0];
        }
        if (AppConfig::enabled('gcaptcha_enable') && ($captcha === null || !$captcha($captcha_response))) {
            return [self::BAD_CAPTCHA, 0];
        }

        $row = self::row($db, $username);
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

    /**
     * Whether the shop takes a sign-in now: null, or why not (UNPAID: the subscription off or a balance past its due;
     * STOPPED: maintenance or a ban, core/ShopMode). A passkey's sign-in (core/Passkeys) asks it as the password does
     */
    public static function gate(): ?string
    {
        if (AppConfig::get('application_status', '1') != '1') {
            return self::UNPAID;
        }
        // the admin's switches (core/ShopMode): maintenance and a ban let nobody sign in here; nor does a balance past its due
        $mode = ShopMode::current();
        if (ShopMode::stop($mode) !== null) {
            return self::STOPPED;
        }
        if (ShopMode::overdue($mode, date('Y-m-d'))) {
            return self::UNPAID;
        }

        return null;
    }

    /** The person a typed username names who signs in by themselves (a passkey's too): 0 for anyone else */
    public static function person(object $db, string $username): int
    {
        $row = self::row($db, trim($username));

        return $row !== null ? (int) $row['person_id'] : 0;
    }

    /**
     * The employee a username names who may sign in here, null for anyone else: not deleted, not Radiance support
     * (#124: only its pass from the admin), not an access key's own employee (#213: only its key)
     * @return array<string, mixed>|null
     */
    private static function row(object $db, string $username): ?array
    {
        if ($username === '') {
            return null;
        }
        $row = $db->row('SELECT person_id, username, password, hash_version FROM {employees} WHERE username = :u AND deleted = 0 LIMIT 1', ['u' => $username]);
        // "super" (Radiance support, #124) has no password and is answered exactly as a name that is not here: the same
        // words and the same time (owner, 2026-10-27: "do not mention those things just say user not found / normal
        // login"); it signs in only with a pass from the admin (modules/sso)
        if ($row !== null && (Support::is_name($username) || Support::is_name((string) ($row['username'] ?? '')))) {
            $row = null;
        }
        // an access key's own employee (#213, core/AccessKey) has no password either: only its key signs it in
        if ($row !== null && (AccessKey::is_name($username) || AccessKey::is_name((string) ($row['username'] ?? '')))) {
            $row = null;
        }

        return $row;
    }
}

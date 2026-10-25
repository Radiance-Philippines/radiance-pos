<?php
require_once __DIR__ . '/Bir_machines.php';
require_once dirname(__DIR__, 2) . '/config/lib/Crypt.php';

/**
 * Which BIR machine this device is (#86): Settings > Tax > Machines, "Use on this device", sets a cookie that names
 * the machine, for this shop only (its own name and path, as the session cookie: public/boot.php), HttpOnly, for 400
 * days (the longest a browser keeps one: Chrome cuts any longer one to that), renewed each time the register opens on
 * the device, so a register in use never loses it. Its value is "<machine id>.<device token>.<signature>":
 *   - the device token is the machine's own (rpos_machines.device_token, 128 random bits, made anew each time a device
 *     is set): one device per machine, and setting another device ends the first one's;
 *   - the signature is an HMAC-SHA256 of the shop, the machine and the token, with a key derived (HKDF, its own
 *     label) from the shop's ENCRYPTION_KEY in its .env (the secret the System tab's passwords are kept with,
 *     RposConfig\Crypt), so a cashier can neither make one nor turn it into another machine's.
 * A cookie that fails any of this is no machine: the register then sells as a device without one. A shop whose .env
 * has no ENCRYPTION_KEY cannot set a device (said on the Settings page); nothing is ever signed with a made-up key.
 */
final class Bir_device
{
    public const DAYS = 400;
    private const LABEL = 'radiance-pos BIR machine device';

    /** The cookie's name: the shop's own (rpos_machine_<slug>, as the session's rpos_<slug>) */
    public static function cookie_name(): string
    {
        return 'rpos_machine_' . preg_replace('/[^a-z0-9]/', '', defined('RPOS_TENANT') ? (string) RPOS_TENANT : '');
    }

    /** The signing key from the shop's ENCRYPTION_KEY, '' when the shop has none */
    public static function key(?string $encryption_key = null): string
    {
        $secret = $encryption_key ?? \RposConfig\Crypt::key();

        return $secret === '' ? '' : hash_hkdf('sha256', $secret, 32, self::LABEL);
    }

    private static function shop(): string
    {
        return defined('RPOS_TENANT') ? (string) RPOS_TENANT : '';
    }

    /** The cookie's value for this machine and token */
    public static function value(int $machine_id, string $token, string $key, string $shop): string
    {
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $shop . '|' . $machine_id . '|' . $token, $key, true)), '+/', '-_'), '=');

        return $machine_id . '.' . $token . '.' . $mac;
    }

    /**
     * [machine id, token] of a cookie value signed with $key for $shop, or null (a value someone made or changed)
     * @return array{0: int, 1: string}|null
     */
    public static function read(?string $value, string $key, string $shop): ?array
    {
        if ($key === '' || !is_string($value) || !preg_match('/^([1-9][0-9]{0,9})\.([0-9a-f]{32})\.([A-Za-z0-9_-]{43})$/', $value, $m)) {
            return null;
        }

        return hash_equals(self::value((int) $m[1], $m[2], $key, $shop), $value) ? [(int) $m[1], $m[2]] : null;
    }

    /** This device's machine (not removed, still this device's), or null */
    public static function machine(object $db): ?array
    {
        $cookie = $_COOKIE[self::cookie_name()] ?? null;
        if (!is_string($cookie) || !Bir_machines::ready($db)) {
            return null;
        }
        $read = self::read($cookie, self::key(), self::shop());

        return $read === null ? null : (new Bir_machines($db))->by_token($read[0], $read[1]);
    }

    /** The register opened on this device: its machine's cookie is sent again with a new 400 days */
    public static function renew(object $db): void
    {
        $value = $_COOKIE[self::cookie_name()] ?? null;
        if (is_string($value) && !headers_sent() && self::machine($db) !== null) {
            setcookie(self::cookie_name(), $value, self::options(time() + self::DAYS * 86400));
        }
    }

    /** "Use on this device": false when the shop has no ENCRYPTION_KEY or the machine is gone */
    public static function set(object $db, int $machine_id, int $by, string $now): bool
    {
        $key = self::key();
        if ($key === '') {
            return false;
        }
        $token = (new Bir_machines($db))->pair($machine_id, $by, $now);
        if ($token === null) {
            return false;
        }
        $value = self::value($machine_id, $token, $key, self::shop());
        $_COOKIE[self::cookie_name()] = $value;
        if (!headers_sent()) {
            setcookie(self::cookie_name(), $value, self::options(time() + self::DAYS * 86400));
        }

        return true;
    }

    /** "Stop using": this device is no machine any more, and its machine has no device */
    public static function clear(object $db, string $now): void
    {
        $machine = self::machine($db);
        if ($machine !== null) {
            (new Bir_machines($db))->unpair((int) $machine['machine_id'], $now);
        }
        unset($_COOKIE[self::cookie_name()]);
        if (!headers_sent()) {
            setcookie(self::cookie_name(), '', self::options(time() - 86400));
        }
    }

    /** The session cookie's path and Secure flag (public/boot.php), HttpOnly, SameSite=Lax */
    private static function options(int $expires): array
    {
        $session = session_get_cookie_params();

        return ['expires' => $expires, 'path' => (string) ($session['path'] ?: '/'), 'secure' => (bool) $session['secure'], 'httponly' => true, 'samesite' => 'Lax'];
    }
}

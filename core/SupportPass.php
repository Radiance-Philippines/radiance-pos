<?php
namespace Radiance;

/**
 * The pass admin.radianceph.com gives Radiance support to sign in to one shop (#124; the admin's
 * App\Support\Pos\SupportPass makes it, modules/sso takes it):
 *
 *   <payload>.<signature>   both base64url without padding
 *   payload    JSON {"v":1,"aud":"rpos-support","shop":<slug>,"email":..,"name":..,"iat":<unix>,"exp":<unix>,
 *              "nonce":<32 lowercase hex, 128 random bits>}
 *   signature  Ed25519 (libsodium crypto_sign_detached) of "rpos-support-v1." . <payload as sent>
 *
 * Accepted only when the signature is the admin's key's (PUBLIC KEY: config/support_sso.php, code, never a shop's
 * database or .env), the pass is for this shop, it was made at most LIFETIME seconds before it ends and it has not
 * ended (both within SKEW seconds, the two clocks may differ), and its nonce was never seen by this shop
 * (remember_nonce(): one file per nonce under the shop's own folder, made with O_EXCL, so two requests with the same
 * pass cannot both pass). Every refusal has a reason for the log and nothing else; the page says only that it failed.
 * Unit-tested: tests/SupportSsoTest.php.
 */
final class SupportPass
{
    public const VERSION = 1;
    public const AUDIENCE = 'rpos-support';
    /** what is signed: this, then the payload exactly as sent */
    public const CONTEXT = 'rpos-support-v1.';
    /** the admin makes passes of 60 seconds; a longer one is refused whoever signed it */
    public const LIFETIME = 60;
    /** the shop's clock and the admin's may differ by this much */
    public const SKEW = 30;
    /** a nonce is kept this long (well past any pass's end), then forgotten */
    public const NONCE_KEEP = 3600;
    /** the longest pass read */
    public const MAX_LENGTH = 2048;

    /**
     * libsodium's functions, from the PHP extension or, when the host's PHP doesn't load it, from the pure-PHP
     * paragonie/sodium_compat in core/lib (VENDOR.md). Hostinger's PHP 8.5 dropped the extension on 2026-10-30 and every
     * pass was refused as not_configured (#178); this way a host setting can't switch Radiance support off again.
     */
    public static function sodium(): void
    {
        static $noted = false;
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            if (!$noted) {
                $noted = true;
                error_log('radiance-pos: this PHP has no sodium extension; Radiance support passes are checked with sodium_compat (core/lib)');
            }
            require_once __DIR__ . '/lib/sodium_compat/autoload.php';
        }
    }

    /** The public key of config/support_sso.php (base64 of 32 bytes); '' when it is not set */
    public static function public_key(): string
    {
        // a local run only (php -S, dev/router.php): the dev key of tools/dev-support-pass.php; never on the host,
        // where PHP is not the built-in server
        if (PHP_SAPI === 'cli-server' && defined('RPOS_DEV_SUPPORT_PUBLIC_KEY')) {
            return (string) RPOS_DEV_SUPPORT_PUBLIC_KEY;
        }
        $key = require dirname(__DIR__) . '/config/support_sso.php';

        return is_string($key) ? trim($key) : '';
    }

    public static function b64url_encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64url_decode(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * Check a pass for $shop at $now: ['ok' => true, 'claims' => [email, name, iat, exp, nonce]] or ['ok' => false,
     * 'reason' => ...] (no_sodium: neither the extension nor sodium_compat; not_configured, malformed, bad_signature, wrong_version, wrong_shop, bad_claims, too_long,
     * not_yet, expired). The nonce is not recorded here (remember_nonce()).
     * @return array{ok: true, claims: array{email: string, name: string, iat: int, exp: int, nonce: string}}|array{ok: false, reason: string}
     */
    public static function verify(mixed $pass, string $public_key, string $shop, int $now): array
    {
        $no = static fn (string $reason): array => ['ok' => false, 'reason' => $reason];
        self::sodium();
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return $no('no_sodium');
        }
        $key = base64_decode($public_key, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $no('not_configured');
        }
        if (!is_string($pass) || $pass === '' || strlen($pass) > self::MAX_LENGTH || substr_count($pass, '.') !== 1) {
            return $no('malformed');
        }
        [$body, $sig_text] = explode('.', $pass);
        $sig = self::b64url_decode($sig_text);
        $json = self::b64url_decode($body);
        if ($body === '' || $sig === null || $json === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return $no('malformed');
        }
        if (!sodium_crypto_sign_verify_detached($sig, self::CONTEXT . $body, $key)) {
            return $no('bad_signature');
        }
        $claims = json_decode($json, true);
        if (!is_array($claims) || ($claims['v'] ?? null) !== self::VERSION || ($claims['aud'] ?? null) !== self::AUDIENCE) {
            return $no('wrong_version');
        }
        if (!is_string($claims['shop'] ?? null) || !hash_equals($shop, $claims['shop'])) {
            return $no('wrong_shop');
        }
        $email = $claims['email'] ?? null;
        $name = $claims['name'] ?? null;
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $nonce = $claims['nonce'] ?? null;
        if (!is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !is_string($name) || mb_strlen($name) > 100 || !is_int($iat) || !is_int($exp)
            || !is_string($nonce) || preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1) {
            return $no('bad_claims');
        }
        if ($exp <= $iat || $exp - $iat > self::LIFETIME) {
            return $no('too_long');
        }
        if ($iat > $now + self::SKEW) {
            return $no('not_yet');
        }
        if ($now > $exp + self::SKEW) {
            return $no('expired');
        }

        return ['ok' => true, 'claims' => ['email' => strtolower($email), 'name' => trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name)), 'iat' => $iat, 'exp' => $exp, 'nonce' => $nonce]];
    }

    /**
     * Make a pass as the admin does (App\Support\Pos\SupportPass there): for the tests and tools/dev-support-pass.php,
     * which hold their own key. The shops never have a private key.
     * @param string $secret_key base64 of the 64-byte Ed25519 secret key
     */
    public static function mint(string $secret_key, string $shop, string $email, string $name, int $now, int $lifetime = self::LIFETIME, ?string $nonce = null): string
    {
        $payload = json_encode(['v' => self::VERSION, 'aud' => self::AUDIENCE, 'shop' => $shop, 'email' => $email, 'name' => $name,
            'iat' => $now, 'exp' => $now + $lifetime, 'nonce' => $nonce ?? bin2hex(random_bytes(16))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $body = self::b64url_encode($payload);
        self::sodium();

        return $body . '.' . self::b64url_encode(sodium_crypto_sign_detached(self::CONTEXT . $body, (string) base64_decode($secret_key, true)));
    }

    /**
     * Record a pass's nonce in $dir (the shop's own support-nonces folder): true the first time, false when it was seen
     * before (or cannot be recorded: refused rather than let twice). Nonces older than NONCE_KEEP are forgotten first.
     */
    public static function remember_nonce(string $dir, string $nonce, int $now): bool
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1) {
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        foreach (glob($dir . '/*.used') ?: [] as $file) {
            $at = @filemtime($file);
            if ($at !== false && $at < $now - self::NONCE_KEEP) {
                @unlink($file);
            }
        }
        $handle = @fopen($dir . '/' . $nonce . '.used', 'x');
        if ($handle === false) {
            return false;
        }
        fwrite($handle, (string) $now);
        fclose($handle);
        @touch($dir . '/' . $nonce . '.used', $now);

        return true;
    }

    /** A shop's nonce folder: <tenant dir>/support-nonces */
    public static function nonce_dir(string $tenant_dir): string
    {
        return rtrim($tenant_dir, '/') . '/support-nonces';
    }
}

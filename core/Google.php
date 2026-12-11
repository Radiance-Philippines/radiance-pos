<?php
namespace Radiance;

/**
 * Signing in with Google (migrations/0048; radiance-pos-apps docs/GOOGLE-SIGNIN.md §3, 9959a92; owner, 2026-11-09:
 * "planuhin ang google sign in", and his answers): one verifier for the web and, later, the apps (W2, sync/google).
 *
 * - The keys: run/keys/google-oauth.json in the radiance-pos home (beside the admin's access keys file, outside every
 *   shop and release; docs/GOOGLE-SETUP.md has its shape). Without it nothing of Google shows anywhere (configured()).
 * - on(): the keys, the shop's switch (app_config google_signin: on unless Radiance support turned it off in Settings >
 *   Integrations), never the demo (core/Demo), and a shop file with 0048.
 * - start(): one round, kept in the session by the caller: state "<slug>.<32 random bytes>" (the root bouncer,
 *   deploy/site/oauth-google.php, reads the slug from it), a nonce, the PKCE verifier (S256), the purpose (signin,
 *   link, reset) and its person; Google's address with prompt=select_account (the chooser always shows), no login_hint
 *   nor hd.
 * - exchange(): the code traded at Google's token endpoint (the secret, the verifier, the root redirect).
 * - verify(): the id_token, §3.3: RS256 only, by a key of Google's JWKS (cached in the shop's cache/ for its max-age;
 *   an unknown kid fetched again at most once a minute); iss, aud, azp, exp, iat (60 s skew, at most 10 minutes old),
 *   the round's nonce, email_verified, sub. PHP's openssl, no library.
 * - The web's limits (§7): 10 rounds per address per shop in 10 minutes, 5 refused returns per address in 10 minutes,
 *   5 links per person in an hour; kept as hashes in the shop's google-tries/ folder.
 * Never logged: a token, a code, an unknown account's email (refused_sub() names one by 8 hex of its hash).
 * A local run only (ENV=local, php -S): the keys file may point the endpoints at a stand-in on this machine
 * (local_endpoints: http://127.0.0.1 or http://localhost only; the tests' fake Google). Never on the host.
 */
final class Google
{
    public const AUTH_URI = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';
    public const JWKS_URI = 'https://www.googleapis.com/oauth2/v3/certs';
    /** @var list<string> */
    public const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];
    /** The shop's switch (app_config): on unless it is '0' */
    public const SWITCH = 'google_signin';
    public const KEYS_FILE = 'google-oauth.json';
    /** A round's life in the session (seconds) */
    public const ROUND_SECONDS = 600;
    /** The clocks' slack for exp and iat (seconds) */
    public const SKEW = 60;
    /** An id_token issued longer ago than this is refused (seconds) */
    public const TOKEN_AGE = 600;
    /** An unknown kid fetches Google's keys again at most this often (seconds) */
    public const JWKS_REFETCH = 60;
    public const ROUNDS = 10;
    public const ROUND_WINDOW = 600;
    public const REFUSED = 5;
    public const REFUSED_WINDOW = 600;
    public const LINKS = 5;
    public const LINK_WINDOW = 3600;
    /** The purposes of a web round */
    public const PURPOSES = ['signin', 'link', 'reset'];

    /** @var array<string, mixed>|null|false the keys read (false: not read yet in this request) */
    private static array|null|false $config = false;

    /**
     * Tests only: the HTTP calls answered here instead of on the network, fn(string $method, string $url, array $form):
     * array{status: int, headers: array<string, string>, body: string}
     * @var callable|null
     */
    public static $http = null;

    /** Tests only: the keys as given (null: none), instead of the file */
    public static function use_config(?array $config): void
    {
        self::$config = $config === null ? null : self::checked($config);
    }

    /** The keys read again on the next call (tests) */
    public static function forget(): void
    {
        self::$config = false;
    }

    /**
     * Where the keys file is: run/keys/google-oauth.json in the radiance-pos home; null without a shop. A local run only
     * (ENV=local): the shop's .env may name another one (GOOGLE_KEYS: the tests' own)
     */
    public static function keys_path(): ?string
    {
        if (!defined('RPOS_TENANT_DIR')) {
            return null;
        }
        $local = defined('ENV') && ENV === 'local' ? ($GLOBALS['rpos_env']['GOOGLE_KEYS'] ?? null) : null;
        if (is_string($local) && $local !== '') {
            return $local;
        }

        return AccessKey::dir(ShopMode::home(RPOS_TENANT_DIR)) . '/' . self::KEYS_FILE;
    }

    /**
     * The keys: the web client (id, secret), the apps' clients (W2), the redirect and the endpoints; null when the file
     * is missing, broken or has no web client
     * @return array{web: array{client_id: string, client_secret: string}, android: list<string>, android_debug: list<string>, desktop: ?array{client_id: string, client_secret: string}, redirect_uri: ?string, endpoints: array{auth: string, token: string, jwks: string}}|null
     */
    public static function config(): ?array
    {
        if (self::$config !== false) {
            return self::$config;
        }
        $path = self::keys_path();
        $data = $path !== null && is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return self::$config = is_array($data) ? self::checked($data) : null;
    }

    /** Whether the keys file is there and good */
    public static function configured(): bool
    {
        return self::config() !== null;
    }

    /** Whether this shop takes Google sign-ins now: the keys, its switch, never the demo, a shop file with 0048 */
    public static function on(object $db): bool
    {
        return self::configured() && !Demo::on() && self::switched_on() && GoogleLinks::ready($db);
    }

    /** The shop's switch alone (Settings > Integrations): on unless Radiance support turned it off */
    public static function switched_on(): bool
    {
        return AppConfig::get(self::SWITCH, '1') !== '0';
    }

    /** Google's redirect: the keys file's, else the site root's /oauth/google on this shop's host */
    public static function redirect_uri(string $base_url): string
    {
        $c = self::config();
        if ($c !== null && $c['redirect_uri'] !== null) {
            return $c['redirect_uri'];
        }
        $p = parse_url($base_url);

        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . '/oauth/google';
    }

    /**
     * A round started: Google's address, and what the session keeps for its return (one use, ROUND_SECONDS)
     * @return array{url: string, round: array{state: string, nonce: string, verifier: string, purpose: string, person_id: int, until: int}}
     */
    public static function start(string $slug, string $purpose, int $person_id, string $base_url, int $now): array
    {
        $c = self::config();
        if ($c === null || !in_array($purpose, self::PURPOSES, true) || preg_match('/^[a-z0-9_-]{1,40}$/D', $slug) !== 1) {
            throw new \RuntimeException('Google sign-in is not set up');
        }
        $state = $slug . '.' . self::b64url(random_bytes(32));
        $nonce = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(32));
        $query = [
            'client_id' => $c['web']['client_id'],
            'redirect_uri' => self::redirect_uri($base_url),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::pkce($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ];

        return [
            'url' => $c['endpoints']['auth'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'round' => ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'purpose' => $purpose, 'person_id' => $person_id, 'until' => $now + self::ROUND_SECONDS],
        ];
    }

    /** RFC 7636 S256: base64url(SHA-256(verifier)) */
    public static function pkce(string $verifier): string
    {
        return self::b64url(hash('sha256', $verifier, true));
    }

    /** The code traded at Google's token endpoint: its id_token, or null (refused, unreachable, no token) */
    public static function exchange(string $code, string $verifier, string $base_url): ?string
    {
        $c = self::config();
        if ($c === null || $code === '' || strlen($code) > 2048 || $verifier === '') {
            return null;
        }
        $r = self::http('POST', $c['endpoints']['token'], [
            'code' => $code,
            'client_id' => $c['web']['client_id'],
            'client_secret' => $c['web']['client_secret'],
            'redirect_uri' => self::redirect_uri($base_url),
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]);
        if ($r['status'] !== 200) {
            return null;
        }
        $j = json_decode($r['body'], true);

        return is_array($j) && is_string($j['id_token'] ?? null) && $j['id_token'] !== '' ? $j['id_token'] : null;
    }

    /**
     * An id_token checked (§3.3); its sub and email when good
     * @param string $aud the client it must be for (the web client)
     * @param list<string> $azps the authorized parties taken (the web: the web client; W2's Android: its clients)
     * @return array{ok: bool, error: ?string, sub?: string, email?: string}
     */
    public static function verify(string $jwt, string $aud, array $azps, string $nonce, int $now, ?string $cache_dir = null): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || strlen($jwt) > 8192) {
            return self::no('format');
        }
        $head = json_decode((string) self::unb64url($parts[0]), true);
        $claims = json_decode((string) self::unb64url($parts[1]), true);
        $sig = self::unb64url($parts[2]);
        if (!is_array($head) || !is_array($claims) || $sig === null || $sig === '') {
            return self::no('format');
        }
        if (($head['alg'] ?? null) !== 'RS256') {
            return self::no('alg');
        }
        $kid = $head['kid'] ?? null;
        $pem = is_string($kid) && $kid !== '' && strlen($kid) <= 128 ? self::key($kid, $now, $cache_dir) : null;
        if ($pem === null) {
            return self::no('key');
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false || (openssl_pkey_get_details($key)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || openssl_verify($parts[0] . '.' . $parts[1], $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return self::no('signature');
        }
        if (!in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            return self::no('iss');
        }
        $audience = $claims['aud'] ?? null;
        if (!(is_string($audience) && hash_equals($aud, $audience)) && !(is_array($audience) && in_array($aud, $audience, true))) {
            return self::no('aud');
        }
        $azp = $claims['azp'] ?? null;
        if ($azp !== null ? !(is_string($azp) && in_array($azp, $azps, true)) : !is_string($audience)) {
            return self::no('azp');
        }
        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) || $now > $exp + self::SKEW) {
            return self::no('exp');
        }
        $iat = $claims['iat'] ?? null;
        if (!is_int($iat) || $iat > $now + self::SKEW || $iat < $now - self::TOKEN_AGE) {
            return self::no('iat');
        }
        if ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            return self::no('nonce');
        }
        $verified = $claims['email_verified'] ?? null;
        $email = $claims['email'] ?? null;
        if (($verified !== true && $verified !== 'true') || !is_string($email) || strlen($email) > 254 || substr_count($email, '@') !== 1) {
            return self::no('email');
        }
        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $sub) !== 1) {
            return self::no('sub');
        }

        return ['ok' => true, 'error' => null, 'sub' => $sub, 'email' => mb_strtolower($email)];
    }

    /** How long a browser stays marked as its person's own device (days) */
    public const OWN_DAYS = 365;

    /**
     * The cookie of a browser its person marked as their own device in Profile (the owner's answer: own devices only;
     * the web can't see devices), one per shop: "Sign in with Google" shows only there
     */
    public static function own_cookie(): string
    {
        return 'rpos_own_' . preg_replace('/[^a-z0-9]/', '', defined('RPOS_TENANT') ? RPOS_TENANT : 'local');
    }

    /**
     * The own-device cookie's value: a random mark signed with the shop's key (as Bir_device's), so a browser can't
     * mark itself by writing the cookie (Aikido: Reliance on Cookies Without Integrity); '' when the shop has no key.
     * $encryption_key: the shop's ENCRYPTION_KEY (null: this shop's)
     */
    public static function own_value(?string $encryption_key = null): string
    {
        $key = self::own_key($encryption_key);

        return $key === '' ? '' : self::own_sign(bin2hex(random_bytes(16)), $key);
    }

    /** Whether this browser is marked as its person's own device: the cookie as own_value() signed it for this shop */
    public static function own_device(array $cookies, ?string $encryption_key = null): bool
    {
        $key = self::own_key($encryption_key);
        $value = $cookies[self::own_cookie()] ?? null;
        if ($key === '' || !is_string($value) || !preg_match('/^([0-9a-f]{32})\.[A-Za-z0-9_-]{43}$/', $value, $m)) {
            return false;
        }

        return hash_equals(self::own_sign($m[1], $key), $value);
    }

    private static function own_sign(string $mark, string $key): string
    {
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', self::own_cookie() . '|' . $mark, $key, true)), '+/', '-_'), '=');

        return $mark . '.' . $mac;
    }

    /** The own-device signing key from the shop's ENCRYPTION_KEY, '' when the shop has none */
    private static function own_key(?string $encryption_key): string
    {
        if ($encryption_key === null) {
            require_once dirname(__DIR__) . '/modules/config/lib/Crypt.php';
            $encryption_key = \RposConfig\Crypt::key();
        }
        $secret = $encryption_key;

        return $secret === '' ? '' : hash_hkdf('sha256', $secret, 32, 'radiance-pos own device');
    }

    /** An email as owners and admins see it: "ma•••@gmail.com" */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '•••';
        }
        $local = substr($email, 0, $at);

        return mb_substr($local, 0, mb_strlen($local) > 2 ? 2 : 1) . '•••' . substr($email, $at);
    }

    /** An unknown account in the log: "sub#<8 hex of its SHA-256>", never its email */
    public static function refused_sub(string $sub): string
    {
        return 'sub#' . substr(hash('sha256', $sub), 0, 8);
    }

    // ------------------------------------------------------------------ the web's limits (§7)

    /** The shop's folder of tries: <tenant dir>/google-tries */
    public static function tries_dir(): string
    {
        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir()) . '/google-tries';
    }

    /**
     * One more $kind for $who taken, unless $max were taken in $window already: whether it was. Kept as the hash of
     * $who ("ip:<address>", "person:<id>"); a folder that cannot be used refuses (closed rather than open)
     */
    public static function take(string $who, string $kind, int $max, int $window, int $now): bool
    {
        return self::tries($who, static function (array &$t) use ($kind, $max, $window, $now): bool {
            $seen = array_values(array_filter($t[$kind] ?? [], static fn ($at): bool => is_int($at) && $at > $now - $window));
            if (count($seen) >= $max) {
                $t[$kind] = $seen;

                return false;
            }
            $seen[] = $now;
            $t[$kind] = $seen;

            return true;
        });
    }

    /** Whether $who already used its $max of $kind in $window (nothing taken) */
    public static function used_up(string $who, string $kind, int $max, int $window, int $now): bool
    {
        return self::tries($who, static function (array &$t) use ($kind, $max, $window, $now): bool {
            return count(array_filter($t[$kind] ?? [], static fn ($at): bool => is_int($at) && $at > $now - $window)) >= $max;
        }, true);
    }

    /** @param callable(array<string, list<int>>): bool $work */
    private static function tries(string $who, callable $work, bool $failed = false): bool
    {
        $dir = self::tries_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return $failed;
        }
        if (random_int(1, 20) === 1) {
            foreach (glob($dir . '/*.json') ?: [] as $old) {
                $at = @filemtime($old);
                if ($at !== false && $at < time() - 86400) {
                    @unlink($old);
                }
            }
        }
        $handle = @fopen($dir . '/' . hash('sha256', 'rpos-google|' . $who) . '.json', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return $failed;
        }
        try {
            $data = json_decode((string) stream_get_contents($handle), true);
            $t = is_array($data) ? array_map(static fn ($v): array => is_array($v) ? array_values($v) : [], $data) : [];
            $result = $work($t);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($t));
            fflush($handle);

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    // ------------------------------------------------------------------ Google's keys

    /** The PEM of Google's key $kid: the cached keys while fresh, else fetched again (an unknown kid at most once a minute) */
    private static function key(string $kid, int $now, ?string $cache_dir): ?string
    {
        $file = ($cache_dir ?? (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : sys_get_temp_dir())) . '/google-jwks.json';
        $cache = json_decode((string) @file_get_contents($file), true);
        $cache = is_array($cache) && is_array($cache['keys'] ?? null) ? $cache : ['keys' => [], 'expires_at' => 0, 'fetched_at' => 0];
        $fresh = (int) ($cache['expires_at'] ?? 0) > $now;
        if ($fresh && is_string($cache['keys'][$kid] ?? null)) {
            return $cache['keys'][$kid];
        }
        // past its max-age, or a kid it doesn't know (Google turned its keys): fetched again, at most once a minute
        if ((int) ($cache['fetched_at'] ?? 0) <= $now - self::JWKS_REFETCH || (!$fresh && isset($cache['keys'][$kid]))) {
            $got = self::fetch_keys($now);
            if ($got !== null) {
                $cache = $got;
                if (is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true)) {
                    $tmp = $file . '.' . bin2hex(random_bytes(4));
                    if (@file_put_contents($tmp, (string) json_encode($cache)) !== false) {
                        @rename($tmp, $file);
                    } else {
                        @unlink($tmp);
                    }
                }
            }
        }

        return is_string($cache['keys'][$kid] ?? null) ? $cache['keys'][$kid] : null;
    }

    /** @return array{keys: array<string, string>, expires_at: int, fetched_at: int}|null Google's keys as PEMs */
    private static function fetch_keys(int $now): ?array
    {
        $c = self::config();
        $r = self::http('GET', $c !== null ? $c['endpoints']['jwks'] : self::JWKS_URI, []);
        $j = $r['status'] === 200 ? json_decode($r['body'], true) : null;
        if (!is_array($j) || !is_array($j['keys'] ?? null)) {
            return null;
        }
        $keys = [];
        foreach ($j['keys'] as $k) {
            if (!is_array($k) || ($k['kty'] ?? null) !== 'RSA' || (isset($k['alg']) && $k['alg'] !== 'RS256') || (isset($k['use']) && $k['use'] !== 'sig')
                || !is_string($k['kid'] ?? null) || !is_string($k['n'] ?? null) || !is_string($k['e'] ?? null)) {
                continue;
            }
            $n = self::unb64url($k['n']);
            $e = self::unb64url($k['e']);
            if ($n === null || $e === null || strlen(ltrim($n, "\x00")) < 256) {
                continue;
            }
            $keys[$k['kid']] = self::rsa_pem($n, $e);
        }
        $age = preg_match('/max-age=(\d{1,9})/', (string) ($r['headers']['cache-control'] ?? ''), $m) === 1 ? (int) $m[1] : 3600;

        return ['keys' => $keys, 'expires_at' => $now + max(60, min(86400, $age)), 'fetched_at' => $now];
    }

    /** An RSA public key (modulus, exponent) as a PEM SubjectPublicKeyInfo */
    public static function rsa_pem(string $n, string $e): string
    {
        $rsa = self::der(0x30, self::der_int($n) . self::der_int($e));
        $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\x00" . $rsa));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    // ------------------------------------------------------------------ the keys file

    /** @return array<string, mixed>|null */
    private static function checked(array $data): ?array
    {
        $web = $data['web'] ?? null;
        if (!is_array($web) || !self::client_id_ok($web['client_id'] ?? null) || !is_string($web['client_secret'] ?? null) || trim($web['client_secret']) === '') {
            return null;
        }
        $ids = static fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], [self::class, 'client_id_ok']));
        $desktop = $data['desktop'] ?? null;
        $redirect = $data['redirect_uri'] ?? null;
        $endpoints = ['auth' => self::AUTH_URI, 'token' => self::TOKEN_URI, 'jwks' => self::JWKS_URI];
        // a local run only (php -S): the tests' stand-in Google on this machine; never on the host
        if (defined('ENV') && ENV === 'local' && is_array($data['local_endpoints'] ?? null)) {
            foreach (array_keys($endpoints) as $name) {
                $url = $data['local_endpoints'][$name] ?? null;
                if (is_string($url) && preg_match('#^http://(127\.0\.0\.1|localhost)(:\d{1,5})?/#', $url) === 1) {
                    $endpoints[$name] = $url;
                }
            }
        }

        return [
            'web' => ['client_id' => (string) $web['client_id'], 'client_secret' => (string) $web['client_secret']],
            'android' => $ids($data['android']['client_ids'] ?? []),
            'android_debug' => $ids($data['android']['debug_client_ids'] ?? []),
            'desktop' => is_array($desktop) && self::client_id_ok($desktop['client_id'] ?? null) && is_string($desktop['client_secret'] ?? null)
                ? ['client_id' => (string) $desktop['client_id'], 'client_secret' => (string) $desktop['client_secret']] : null,
            'redirect_uri' => is_string($redirect) && preg_match('#^https://[a-z0-9.-]+(:\d{1,5})?/oauth/google$#D', $redirect) === 1 ? $redirect : null,
            'endpoints' => $endpoints,
        ];
    }

    /** A Google OAuth client id: "<digits>-<letters and digits>.apps.googleusercontent.com" */
    public static function client_id_ok(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9]{6,20}-[a-z0-9]{8,64}\.apps\.googleusercontent\.com$/D', $id) === 1;
    }

    // ------------------------------------------------------------------ small things

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function http(string $method, string $url, array $form): array
    {
        if (self::$http !== null) {
            return (self::$http)($method, $url, $form);
        }
        if (Staging::refuse('google ' . $url) || !function_exists('curl_init')) {
            return ['status' => 0, 'headers' => [], 'body' => ''];
        }
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$headers): int {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $headers[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form, '', '&'));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ['status' => is_string($body) ? $status : 0, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
    }

    /** @return array{ok: false, error: string} */
    private static function no(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64url(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $raw === false ? null : $raw;
    }

    private static function der(int $tag, string $body): string
    {
        $n = strlen($body);
        $length = $n < 0x80 ? chr($n) : chr(0x80 | strlen(ltrim(pack('N', $n), "\x00"))) . ltrim(pack('N', $n), "\x00");

        return chr($tag) . $length . $body;
    }

    private static function der_int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }
}

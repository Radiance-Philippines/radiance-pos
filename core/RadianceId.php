<?php
namespace Radiance;

/**
 * Radiance ID's client: POS v3's side of the machine calls to id.radianceph.com in phase 1, Shadow (radiance-pos #321;
 * radianceph docs/IAM.md §4.5, §4.6 and §API, branch iam-p1; owner, 2026-11-10: "yung radiance id na nga yung papalit
 * sa local account nila eh", "same username and pass pa rin sila"). In Shadow the shop still decides every sign-in:
 * nothing here is ever asked before a person gets in.
 *
 * - Signing (§API 3): every request carries X-Rid-Key (the host key's id), X-Rid-Time (Unix seconds), X-Rid-Nonce (32
 *   lowercase hex, new each time) and X-Rid-Signature, base64url without padding of the Ed25519 signature (libsodium,
 *   detached) of
 *     "rid-request-v1" \n "POST" \n <path> \n <time> \n <nonce> \n <hex SHA-256 of the exact body sent>
 *   with POS v3's host key (run/keys/iam-host of the radiance-pos home, 0600, made once by tools/iam-keys.php).
 * - Every answer is signed back with Radiance ID's answer key, over
 *     "rid-answer-v1" \n <our request's nonce> \n <HTTP status> \n <the answer's X-Rid-Time> \n <hex SHA-256 of its body>
 *   and an answer is trusted only when that checks with one of ANSWER_KEYS and is bound to our own nonce. An answer
 *   that isn't trusted is as good as none: nothing is done on it (`untrusted`, try again later).
 * - Sealing (§API 2): every hash and password sent is base64(sodium_crypto_box_seal(<plain>, <intake key>)), standard
 *   base64 with padding, at most 1024 characters. Only Radiance ID's intake key opens it.
 * - Timeouts: compare 3 seconds, import and changes 30 (TIMEOUTS). POST JSON, never a redirect followed.
 * - Every §7 error is mapped to what the caller does (ERRORS, `next`): done, later, gap, not_imported, export_again,
 *   recopy, fix.
 *
 * Radiance ID's public keys (the intake key, X25519, and the answer key, Ed25519) live here in the code, never in a
 * shop's .env or database. They are made by `php artisan iam:keys` on the admin's host, which hasn't run yet: until
 * INTAKE_KEY and ANSWER_KEYS are filled in (a commit, after the owner's dialog), every call answers not_set_up and
 * nothing is sealed or sent. Changing a key: add the new public half to ANSWER_KEYS beside the old one, switch, then
 * remove the old one. A key's id is the first 16 lowercase hex characters of the SHA-256 of its 32-byte public half.
 *
 * Never a request body, a sealed value, a hash or a password in a log, an exception's message, an answer or a file.
 * Tests: tests/RadianceIdTest.php (the doc's test vector byte for byte), tests/RadianceIdSendTest.php.
 */
final class RadianceId
{
    public const URL = 'https://id.radianceph.com';

    /**
     * Radiance ID's intake key, X25519 public half (base64 of 32 bytes; key id 5137b58a45e76d8a), made by
     * `php artisan iam:keys` on the admin's host 2026-11-11 19:31 UTC; put here after the owner's dialog (2026-11-12)
     */
    public const INTAKE_KEY = 'JY91+zjuM01gM7zO7BtQlqQrd+0nfI1SCp59cVQExQc=';

    /** @var list<string> Radiance ID's answer keys, Ed25519 public halves (base64 of 32 bytes; key id 0573a6eaaddb3461) */
    public const ANSWER_KEYS = ['xxRZxdSfdX/PHNxNdLooRfgQED6rcsc8MGJk4FkbjvA='];

    /** POS v3's host key: the secret half's file in run/keys of the radiance-pos home (no ".json", as academy-pass) */
    public const KEY_FILE = 'iam-host';

    /** @var array<string, string> the endpoints */
    public const PATHS = ['import' => '/iam/shadow/import', 'changes' => '/iam/shadow/changes', 'compare' => '/iam/shadow/compare', 'check' => '/iam/check',
        'pull' => '/iam/cache/pull', 'account' => '/iam/accounts/change',
        // P5a (§P5.9 1, 2; radiance-pos #386): the shop's roles and grants, read only
        'roles_import' => '/iam/roles/import', 'roles_compare' => '/iam/roles/compare'];

    /**
     * @var array<string, int> seconds per endpoint: a compare is forgotten after 3 (the shop has decided already); a check
     * (P2, radiance-pos #360: Radiance ID decides the password) is never waited for longer than 3, the HARD cap on what
     * Radiance ID being down or slow can add to a sign-in (the shop's own record then decides)
     */
    public const TIMEOUTS = ['import' => 30, 'changes' => 30, 'compare' => 3, 'check' => 3, 'pull' => 10, 'account' => 5, 'roles_import' => 30, 'roles_compare' => 3];

    /**
     * What POS v3 understands beyond the first contract, sent as `knows` on EVERY request body (§API (Ban) 4; at most 8 words of
     * ^[a-z_]{1,16}$). `banned`: a banned person is answered `banned` (and a cache entry carries `banned`); a request without it is answered
     * `paused`. Radiance ID ignores a word it doesn't know and never refuses a request for it
     */
    public const KNOWS = ['banned'];

    public const REQUEST = 'rid-request-v1';
    public const ANSWER = 'rid-answer-v1';

    /** The longest sealed value Radiance ID reads (§API 2) */
    public const MAX_SEALED = 1024;

    /** The longest plain value that can be sealed (sealed: 48 bytes more, base64, at most MAX_SEALED characters) */
    public const MAX_PLAIN = 720;

    /** The longest answer read */
    public const MAX_ANSWER = 65536;

    /** libsodium's sizes (as numbers: its constants exist only once the extension or sodium_compat is loaded) */
    private const PUBLIC_BYTES = 32;
    private const SECRET_BYTES = 64;
    private const SIGNATURE_BYTES = 64;

    /** What the caller does with an answer (`next`) */
    public const DONE = 'done';
    /** nothing happened that counts: try again on the next run (a compare is just dropped) */
    public const LATER = 'later';
    /** the changes skipped ahead: send again from the answer's `expected` */
    public const GAP = 'gap';
    /** the shop's first copy isn't in yet: nothing to do until it is (tools/iam-export.php, after the owner's dialog) */
    public const NOT_IMPORTED = 'not_imported';
    /** this export can't be taken: export again */
    public const EXPORT_AGAIN = 'export_again';
    /** the request itself is wrong (the signer, a field, the keys' configuration): a person has to look */
    public const FIX = 'fix';
    /**
     * Radiance ID needs a full re-copy of the shop (§API 5 and 7): its changes come from another epoch than its last copy
     * (a restored shop file, core/RadianceIdEpoch), or a gap the outbox can't fill. tools/iam-send.php sends the re-copy
     * for epoch_changed itself (a shop copied before: never a first copy) and leaves a gap to a person
     */
    public const RECOPY = 'recopy';

    /**
     * §API 7: each error Radiance ID answers => [its HTTP status, what POS v3 does]. Besides these, the client's own:
     * not_set_up before any request (the keys aren't in place here), unreachable (no answer in time, or no curl),
     * untrusted (an answer whose signature doesn't check, or not JSON) and unknown (a code not in this table)
     * @var array<string, array{0: int, 1: string}>
     */
    public const ERRORS = [
        'malformed' => [400, self::FIX],
        'unsigned' => [401, self::FIX],
        'unknown_key' => [401, self::FIX],
        'signature' => [401, self::FIX],
        'expired' => [401, self::LATER],
        'replayed' => [409, self::LATER],
        'batch_reused' => [409, self::EXPORT_AGAIN],
        'stale' => [409, self::EXPORT_AGAIN],
        'gap' => [409, self::GAP],
        'not_imported' => [409, self::NOT_IMPORTED],
        'epoch_changed' => [409, self::RECOPY],
        'too_large' => [413, self::FIX],
        'invalid' => [422, self::FIX],
        'counts_differ' => [422, self::EXPORT_AGAIN],
        'seal' => [422, self::FIX],
        'demo' => [422, self::FIX],
        'unknown_type' => [422, self::FIX],
        'out_of_order' => [422, self::FIX],
        // P3a (§API (P3) 11): what a retired shop meets besides the above. The caller reads `error` itself for these
        'retired' => [409, self::LATER],
        'not_retired' => [409, self::LATER],
        'username_taken' => [409, self::FIX],
        'unknown_person' => [409, self::LATER],
        'closed' => [409, self::LATER],
        'cache_ahead' => [409, self::LATER],
        'seal_key' => [422, self::FIX],
        // P5a (§P5.9 1): the import refused by name, never retried until a person has looked
        'unmapped' => [409, self::FIX],
        'inexact' => [409, self::FIX],
        'rate_limited' => [429, self::LATER],
        'not_set_up' => [503, self::LATER],
    ];

    /** @var array<string, mixed>|null the tests' own keys and address (use()) */
    private static ?array $given = null;
    /** @var string|null|false the host key's secret half, read once (false: not read yet) */
    private static string|null|false $secret = false;

    /**
     * For the tests and the tools' tests: Radiance ID's address and keys instead of the code's and the key file's.
     * Keys: url, intake (base64 public), answer (list of base64 public), secret (the host key's 64 raw bytes), home (the
     * radiance-pos home whose run/keys/iam-host is read), transport (fn(string $url, array $headers, string $body, int
     * $timeout): array{0: int, 1: array<string, string>, 2: string}), timeouts (endpoint => seconds, to shorten a wait in a
     * test). null: the code's again
     * @param array<string, mixed>|null $given
     */
    public static function use(?array $given): void
    {
        self::$given = $given;
        self::$secret = false;
    }

    public static function forget(): void
    {
        self::use(null);
    }

    /** A key's id: the first 16 lowercase hex of the SHA-256 of its 32-byte public half */
    public static function key_id(string $public): string
    {
        return substr(hash('sha256', $public), 0, 16);
    }

    /** What a request's signature covers (§API 3) */
    public static function request_message(string $method, string $path, int $time, string $nonce, string $body): string
    {
        return implode("\n", [self::REQUEST, strtoupper($method), $path, (string) $time, $nonce, hash('sha256', $body)]);
    }

    /** What an answer's signature covers (§API 3): bound to the request's nonce */
    public static function answer_message(string $nonce, int $status, int $time, string $body): string
    {
        return implode("\n", [self::ANSWER, $nonce, (string) $status, (string) $time, hash('sha256', $body)]);
    }

    /** base64url without padding of the detached Ed25519 signature */
    public static function sign(string $message, string $secret): string
    {
        SupportPass::sodium();

        return self::b64url(sodium_crypto_sign_detached($message, $secret));
    }

    public static function verify(string $signature, string $message, string $public): bool
    {
        SupportPass::sodium();
        $bytes = self::b64url_decode($signature);
        if ($bytes === null || strlen($bytes) !== self::SIGNATURE_BYTES || strlen($public) !== self::PUBLIC_BYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($bytes, $message, $public);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The four signing headers of a request (§API 3)
     * @return array<string, string>
     */
    public static function headers(string $path, string $body, string $secret, int $time, string $nonce): array
    {
        SupportPass::sodium();

        return [
            'X-Rid-Key' => self::key_id(sodium_crypto_sign_publickey_from_secretkey($secret)),
            'X-Rid-Time' => (string) $time,
            'X-Rid-Nonce' => $nonce,
            'X-Rid-Signature' => self::sign(self::request_message('POST', $path, $time, $nonce, $body), $secret),
        ];
    }

    /**
     * A test shop's own setting for Radiance ID (P3a's HTTP tests): RADIANCE_ID_TEST_URL, RADIANCE_ID_TEST_ANSWER (an answer key's
     * public half, base64) or RADIANCE_ID_TEST_HOME (the radiance-pos home whose run/keys has the host and seal keys), honoured
     * only by PHP's built-in server with ENV=local (dev/router.php, the HTTP tests; never the host, where PHP is not the built-in
     * server), as RADIANCE_ID_TEST_INTAKE is
     */
    private static function test_setting(string $name): ?string
    {
        if (PHP_SAPI !== 'cli-server' || !defined('ENV') || ENV !== 'local') {
            return null;
        }
        $value = $GLOBALS['rpos_env'][$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Radiance ID's intake key (32 bytes), or null while it isn't in the code. A local test shop only (PHP's built-in
     * server and ENV=local: dev/router.php, the HTTP tests; never the host, where PHP is not the built-in server) may
     * name a test key in its .env (RADIANCE_ID_TEST_INTAKE), as AcademyPass takes ACADEMY_KEY
     */
    public static function intake(): ?string
    {
        if (!isset(self::$given['intake']) && PHP_SAPI === 'cli-server' && defined('ENV') && ENV === 'local'
            && is_string($GLOBALS['rpos_env']['RADIANCE_ID_TEST_INTAKE'] ?? null) && $GLOBALS['rpos_env']['RADIANCE_ID_TEST_INTAKE'] !== '') {
            return self::decode_key($GLOBALS['rpos_env']['RADIANCE_ID_TEST_INTAKE'], self::PUBLIC_BYTES);
        }

        return self::decode_key((string) (self::$given['intake'] ?? self::INTAKE_KEY), self::PUBLIC_BYTES);
    }

    /**
     * Radiance ID's answer keys: key id => public half (32 bytes); none while they aren't in the code
     * @return array<string, string>
     */
    public static function answer_keys(): array
    {
        $out = [];
        $test = self::test_setting('RADIANCE_ID_TEST_ANSWER');
        foreach ((array) (self::$given['answer'] ?? ($test !== null ? [$test] : self::ANSWER_KEYS)) as $text) {
            $key = self::decode_key((string) $text, self::PUBLIC_BYTES);
            if ($key !== null) {
                $out[self::key_id($key)] = $key;
            }
        }

        return $out;
    }

    /**
     * The radiance-pos home (whose run/keys holds the host key): a shop's (RPOS_TENANT_DIR), else RPOS_HOME or
     * ~/radiance-pos (the tools)
     */
    public static function home(): ?string
    {
        if (is_string(self::$given['home'] ?? null)) {
            return self::$given['home'];
        }
        $test = self::test_setting('RADIANCE_ID_TEST_HOME');
        if ($test !== null) {
            return $test;
        }
        if (defined('RPOS_TENANT_DIR')) {
            return ShopMode::home((string) RPOS_TENANT_DIR);
        }
        $home = getenv('RPOS_HOME');
        if (is_string($home) && $home !== '') {
            return $home;
        }
        $user = getenv('HOME');

        return is_string($user) && $user !== '' ? rtrim($user, '/') . '/radiance-pos' : null;
    }

    /** The host key's file: run/keys/iam-host of the radiance-pos home */
    public static function key_path(?string $home = null): ?string
    {
        $home ??= self::home();

        return $home !== null ? AccessKey::dir($home) . '/' . self::KEY_FILE : null;
    }

    /** POS v3's host key, its secret half (64 bytes), or null: no file, not one key, or readable by others */
    public static function secret(): ?string
    {
        if (is_string(self::$given['secret'] ?? null)) {
            return strlen(self::$given['secret']) === self::SECRET_BYTES ? self::$given['secret'] : null;
        }
        if (self::$secret !== false) {
            return self::$secret;
        }
        SupportPass::sodium();
        $path = self::key_path();
        self::$secret = $path !== null && is_file($path) ? AcademyPass::parse_secret((string) @file_get_contents($path), (int) @fileperms($path)) : null;

        return self::$secret;
    }

    /** Whether every call can be made: the intake and answer keys in the code, and the host key in its file */
    public static function ready(): bool
    {
        return self::intake() !== null && self::answer_keys() !== [] && self::secret() !== null;
    }

    /**
     * A hash or a password sealed to the intake key (§API 2). Only call it once intake() is there: without the key, or
     * for a value too long for Radiance ID, it throws (the message never holds the value)
     */
    public static function seal(string $plain): string
    {
        $key = self::intake();
        if ($key === null) {
            throw new \RuntimeException('radiance-pos: Radiance ID is not set up (no intake key)');
        }
        SupportPass::sodium();
        $sealed = base64_encode(sodium_crypto_box_seal($plain, $key));
        if (strlen($sealed) > self::MAX_SEALED) {
            throw new \LengthException('radiance-pos: a value too long to seal for Radiance ID');
        }

        return $sealed;
    }

    /**
     * POST a body to one of Radiance ID's endpoints, signed, and its answer checked. Never logs, returns or throws the
     * body. `answer` is the trusted answer's JSON (counts, acked_through, expected, ...), [] otherwise
     * @param string $endpoint import, changes, compare, check, pull, account, roles_import or roles_compare
     * @return array{ok: bool, status: int, error: ?string, next: string, answer: array<string, mixed>, retry_after?: ?int}
     */
    public static function post(string $endpoint, string $body, ?int $now = null): array
    {
        if (!isset(self::PATHS[$endpoint])) {
            throw new \InvalidArgumentException('radiance-pos: not a Radiance ID endpoint: ' . $endpoint);
        }
        $secret = self::secret();
        $answer_keys = self::answer_keys();
        if (self::intake() === null || $answer_keys === [] || $secret === null) {
            return self::result(0, 'not_set_up', []);
        }
        $path = self::PATHS[$endpoint];
        $nonce = bin2hex(random_bytes(16));
        $headers = self::headers($path, $body, $secret, $now ?? time(), $nonce);
        $url = rtrim((string) (self::$given['url'] ?? self::test_setting('RADIANCE_ID_TEST_URL') ?? self::URL), '/') . $path;
        $transport = self::$given['transport'] ?? self::curl(...);
        [$status, $answer_headers, $answer_body] = $transport($url, $headers, $body, (float) (self::$given['timeouts'][$endpoint] ?? self::TIMEOUTS[$endpoint]));
        if ($status <= 0) {
            return self::result(0, 'unreachable', []);
        }
        $answer_headers = array_change_key_case($answer_headers, CASE_LOWER);
        if (!self::trusted($answer_headers, (string) $answer_body, $nonce, (int) $status, $answer_keys)) {
            return self::result((int) $status, 'untrusted', []);
        }
        $data = json_decode((string) $answer_body, true, 16);
        if (!is_array($data) || array_is_list($data)) {
            return self::result((int) $status, 'untrusted', []);
        }
        if ((int) $status === 200 && ($data['ok'] ?? null) === true) {
            return self::result(200, null, $data);
        }
        $error = is_string($data['error'] ?? null) && isset(self::ERRORS[$data['error']]) ? $data['error'] : 'unknown';
        $result = self::result((int) $status, $error, $data);
        // a trusted answer's Retry-After (seconds), for a 429 whose body doesn't say: the caller reads it with `retry_after`
        $after = $answer_headers['retry-after'] ?? null;
        $result['retry_after'] = is_string($after) && preg_match('/^\d{1,6}$/D', $after) === 1 ? (int) $after : null;

        return $result;
    }

    /**
     * Whether an answer is Radiance ID's, for our request: one of the answer keys signed it over our own nonce, its
     * status, its time and its body
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $keys key id => public half
     */
    public static function trusted(array $headers, string $body, string $nonce, int $status, array $keys): bool
    {
        $key_id = (string) ($headers['x-rid-key'] ?? '');
        $time = (string) ($headers['x-rid-time'] ?? '');
        $signature = (string) ($headers['x-rid-signature'] ?? '');
        if (!isset($keys[$key_id]) || preg_match('/^\d{1,12}$/D', $time) !== 1 || $signature === '') {
            return false;
        }

        return self::verify($signature, self::answer_message($nonce, $status, (int) $time, $body), $keys[$key_id]);
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{ok: bool, status: int, error: ?string, next: string, answer: array<string, mixed>}
     */
    private static function result(int $status, ?string $error, array $answer): array
    {
        $next = match (true) {
            $error === null => self::DONE,
            isset(self::ERRORS[$error]) => self::ERRORS[$error][1],
            $error === 'unknown' => $status >= 500 ? self::LATER : self::FIX,
            default => self::LATER, // not_set_up here, unreachable, untrusted
        };

        return ['ok' => $error === null, 'status' => $status, 'error' => $error, 'next' => $next, 'answer' => $error === 'untrusted' ? [] : $answer];
    }

    /**
     * The request, over HTTPS (curl): [status (0: no answer), headers, body]. Its errors are never logged here: curl's
     * own message names the address only, and the caller says "unreachable"
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private static function curl(string $url, array $headers, string $body, float $timeout): array
    {
        if (Staging::refuse('radiance-id ' . $url) || !function_exists('curl_init')) {
            return [0, [], ''];
        }
        $lines = ['Content-Type: application/json', 'Accept: application/json', 'Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $got = [];
        $answer = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$got): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $got[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$answer): int {
                if (strlen($answer) + strlen($chunk) > self::MAX_ANSWER) {
                    return 0; // too long for an answer: stop reading (curl then fails: unreachable)
                }
                $answer .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return $ok === false ? [0, [], ''] : [$status, $got, $answer];
    }

    /** A public key from its base64 (standard, padded), exactly $bytes long, or null */
    private static function decode_key(string $text, int $bytes): ?string
    {
        $raw = $text !== '' ? base64_decode(trim($text), true) : false;

        return is_string($raw) && strlen($raw) === $bytes ? $raw : null;
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64url_decode(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $bytes === false ? null : $bytes;
    }
}

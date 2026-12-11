<?php
namespace Radiance\Flow;

/**
 * The account's Radiance Flow file (<home>/radiance-pos/run/flow.json), in the style of run/live-hub.json:
 *   {"url": "https://live.radianceph.com:8443", "token": "<app token>", "runner_secret": "<HTTPS runner secret>",
 *    "allow_ips": ["203.0.113.7", "2001:db8::/32"], "handlers": {"posv3.snapshot": {"enabled": false}}, "php": "/opt/alt/php85/usr/bin/php"}
 *
 * No file, or a file that is not right: Flow is off (null) and nothing in the shop changes.
 * "dispatch_on_write": true (default off) lets the POS tell Flow, as soon as the response is out, when it changes what the
 * admin mirrors (core/Flow/Notify); taking it out or setting it false stops that at once.
 * "handlers" holds overrides of the allow-list's entries (Handlers::all): "enabled": false takes one out. "php" is
 * the CLI binary the handlers run (a web request's own PHP_BINARY can be lsphp, which cannot run a script).
 */
final class Config
{
    /**
     * @param list<string> $allow_ips addresses or CIDR ranges the store VPS calls from
     * @param array<string, array<string, mixed>> $handlers
     */
    public function __construct(
        public readonly string $url,
        public readonly string $token,
        public readonly string $runner_secret,
        public readonly array $allow_ips,
        public readonly array $handlers = [],
        public readonly string $php = '',
        public readonly string $home = '',
        public readonly bool $dispatch_on_write = false
    ) {
    }

    /** The file of an account home (<home>/run/flow.json) */
    public static function file(string $home): string
    {
        return rtrim($home, '/') . '/run/flow.json';
    }

    /** The config of an account home, or null when Flow is off there */
    public static function load(string $home): ?self
    {
        $file = self::file($home);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? self::fromArray($data, $home) : null;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, string $home = ''): ?self
    {
        $url = rtrim((string) ($data['url'] ?? ''), '/');
        $token = (string) ($data['token'] ?? '');
        $secret = (string) ($data['runner_secret'] ?? '');
        // the app token goes with every call: HTTPS, or plain HTTP to this machine only (\Radiance\SecureUrl)
        if (!preg_match('#^https?://[a-z0-9.:\[\]-]+(/[A-Za-z0-9._~/-]*)?$#i', $url) || !\Radiance\SecureUrl::ok($url) || $token === '' || strlen($secret) < 16) {
            return null;
        }
        $ips = [];
        foreach (is_array($data['allow_ips'] ?? null) ? $data['allow_ips'] : [] as $ip) {
            if (is_string($ip) && trim($ip) !== '') {
                // Aikido: a malformed entry (a prefix not a whole number within the address's bits) turns Flow off,
                // never into an open range
                if (!self::rule_ok(trim($ip))) {
                    return null;
                }
                $ips[] = trim($ip);
            }
        }
        $handlers = [];
        foreach (is_array($data['handlers'] ?? null) ? $data['handlers'] : [] as $name => $override) {
            if (is_string($name) && is_array($override)) {
                $handlers[$name] = $override;
            }
        }

        return new self($url, $token, $secret, $ips, $handlers, (string) ($data['php'] ?? ''), $home, ($data['dispatch_on_write'] ?? false) === true);
    }

    public function client(): Client
    {
        return new Client($this->url, $this->token);
    }

    /** An address, or an address and a prefix of 0 to its bits (32 or 128) written as a plain whole number */
    public static function rule_ok(string $rule): bool
    {
        $slash = strpos($rule, '/');
        $net = @inet_pton($slash === false ? $rule : substr($rule, 0, $slash));
        if ($net === false) {
            return false;
        }

        return $slash === false || (preg_match('/^\d{1,3}$/D', substr($rule, $slash + 1)) === 1 && (int) substr($rule, $slash + 1) <= strlen($net) * 8);
    }

    /** $ip is one of the allowed addresses or inside an allowed range (an empty list allows nobody) */
    public function allows(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($this->allow_ips as $rule) {
            if (!self::rule_ok($rule)) {
                continue;
            }
            $slash = strpos($rule, '/');
            $net = @inet_pton($slash === false ? $rule : substr($rule, 0, $slash));
            if ($net === false || strlen($net) !== strlen($bin)) {
                continue;
            }
            $bits = $slash === false ? strlen($net) * 8 : (int) substr($rule, $slash + 1);
            $bits = max(0, min(strlen($net) * 8, $bits));
            $full = intdiv($bits, 8);
            if (strncmp($bin, $net, $full) !== 0) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$full]) ^ ord($net[$full])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }
}

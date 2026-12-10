<?php
namespace Radiance;

/**
 * The settings Radiance Flow deploys onto the host (#393: every setting and secret from one place, nothing configured by
 * hand), layered over each shop's {app_config}. The POS only reads; Flow writes both files atomically at mode 0600:
 *   <home>/run/config/posv3.json            defaults for every shop
 *   <home>/run/config/shops/<slug>.json     one shop's overrides (slug ^[a-z0-9_-]{1,64}$)
 * <home> is the radiance-pos home (RadianceId::home(): the shop's RPOS_TENANT_DIR parent, else RPOS_HOME), the slug is
 * RPOS_TENANT. Both live under run/, never under public/.
 *
 * Format: a JSON object {"version": 1, ...flat snake_case keys}. Today's keys (the Email settings; Sales_mail sends with
 * them):
 *   smtp_host (string), smtp_port (int 1-65535), smtp_crypto ("ssl" | "tls" | "none"), smtp_user, smtp_pass,
 *   smtp_from (the sender's address), smtp_from_name (optional, the sender's name)
 * A file that supplies smtp_host makes the shop's protocol SMTP.
 *
 * Layering, key by key: app_config < posv3.json < shops/<slug>.json. A missing file changes nothing. A file that is not
 * a JSON object, or has another version, is ignored whole; an unknown key, or a value of the wrong kind (an empty one
 * too: it does not blank a lower layer), is ignored; each says so in ONE log line per file and file version (a marker
 * under run/cache keeps it from being said again on every request). The log never carries a value, only the file's name
 * and the keys.
 *
 * Secrets (SECRET_KEYS): never put into AppConfig, never printed, never logged; read with secret() by the one place that
 * uses them (Sales_mail). The Settings screen only learns THAT they are set (locks()).
 * Another setting joins by adding its key to KEYS (and to MAP when it is an app_config key).
 */
final class DeployedConfig
{
    public const VERSION = 1;
    public const MAX_BYTES = 65536;
    public const SLUG = '/^[a-z0-9_-]{1,64}$/D';
    /** keys whose value must never be shown, exported or logged */
    public const SECRET_KEYS = ['smtp_pass'];
    /** file key => type */
    private const KEYS = [
        'smtp_host' => 'string', 'smtp_port' => 'port', 'smtp_crypto' => 'crypto', 'smtp_user' => 'string',
        'smtp_pass' => 'string', 'smtp_from' => 'email', 'smtp_from_name' => 'string',
    ];
    /** file keys that are an app_config key of the same name (a secret never is: app_config keeps it encrypted) */
    private const MAP = ['smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user'];

    /** @var array<string, array{0: string, 1: array<string, string|int>}> path => [signature, accepted values] */
    private static array $parsed = [];
    /** @var array<string, string|int>|null the merged accepted values of this request */
    private static ?array $merged = null;
    /** @var array{home: ?string, slug: ?string}|null a home and shop given by a test */
    private static ?array $given = null;
    /** @var callable|null fn(string $line): void, in place of error_log (tests) */
    private static $sink = null;
    /** @var array<string, true> */
    private static array $said = [];

    /** For tests: another home and shop (null, null: none) and a log sink; forgets what was read */
    public static function use(?string $home, ?string $slug, ?callable $sink = null): void
    {
        self::$given = ['home' => $home, 'slug' => $slug];
        self::$sink = $sink;
        self::forget(true);
    }

    /** Back to the real home and shop */
    public static function reset(): void
    {
        self::$given = null;
        self::$sink = null;
        self::forget(true);
    }

    /** The merged values are worked out again on next use (a new AppConfig::load, a test); $files: the files read again too */
    public static function forget(bool $files = false): void
    {
        self::$merged = null;
        if ($files) {
            self::$parsed = [];
            self::$said = [];
        }
    }

    /** @return list<string> the files in layer order, lowest first */
    public static function files(): array
    {
        $home = self::$given !== null ? self::$given['home'] : RadianceId::home();
        if ($home === null || $home === '') {
            return [];
        }
        $slug = self::$given !== null ? self::$given['slug'] : (defined('RPOS_TENANT') ? (string) constant('RPOS_TENANT') : null);
        $files = [rtrim($home, '/') . '/run/config/posv3.json'];
        if ($slug !== null && preg_match(self::SLUG, $slug) === 1) {
            $files[] = rtrim($home, '/') . '/run/config/shops/' . $slug . '.json';
        }

        return $files;
    }

    /** @return array<string, string|int> the accepted file keys, the shop's file winning key by key (private: it holds the secrets) */
    private static function all(): array
    {
        if (self::$merged === null) {
            $merged = [];
            foreach (self::files() as $file) {
                $merged = array_merge($merged, self::read($file));
            }
            self::$merged = $merged;
        }

        return self::$merged;
    }

    /** A file's accepted value, or null (never a secret's: use secret()) */
    public static function get(string $key): string|int|null
    {
        return in_array($key, self::SECRET_KEYS, true) ? null : (self::all()[$key] ?? null);
    }

    /** A secret the file supplies, null when it supplies none. Only for the code that sends with it. */
    public static function secret(string $key): ?string
    {
        $value = in_array($key, self::SECRET_KEYS, true) ? (self::all()[$key] ?? null) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * What the file says in app_config's own keys and form (smtp_crypto "none" is ''), a secret never, the protocol
     * SMTP when the file supplies a host
     * @return array<string, string>
     */
    public static function app_config(): array
    {
        $all = self::all();
        $out = [];
        foreach (self::MAP as $key) {
            if (isset($all[$key])) {
                $out[$key] = $key === 'smtp_crypto' && $all[$key] === 'none' ? '' : (string) $all[$key];
            }
        }
        if (isset($all['smtp_host'])) {
            $out['protocol'] = 'smtp';
        }

        return $out;
    }

    /**
     * The app_config keys the file covers: key => true. Includes the secrets (smtp_pass), so the Settings screen can grey
     * its field and a save can leave it alone, without ever learning the value.
     * @return array<string, true>
     */
    public static function locks(): array
    {
        $locks = array_fill_keys(array_keys(self::app_config()), true);
        foreach (self::SECRET_KEYS as $key) {
            if (isset(self::all()[$key])) {
                $locks[$key] = true;
            }
        }

        return $locks;
    }

    /** @return array<string, string|int> the accepted values of a file, [] when it is not there or not usable */
    private static function read(string $file): array
    {
        $stat = @stat($file);
        if ($stat === false || !is_file($file)) {
            return [];
        }
        $signature = $stat['mtime'] . ':' . $stat['size'];
        if ((self::$parsed[$file][0] ?? null) === $signature) {
            return self::$parsed[$file][1];
        }
        $values = self::parse($file, $signature, (int) $stat['size']);
        self::$parsed[$file] = [$signature, $values];

        return $values;
    }

    /** @return array<string, string|int> */
    private static function parse(string $file, string $signature, int $size): array
    {
        $name = basename(dirname($file)) === 'shops' ? 'shops/' . basename($file) : basename($file);
        if ($size > self::MAX_BYTES) {
            self::say($file, $signature, $name . ' ignored: larger than ' . self::MAX_BYTES . ' bytes');

            return [];
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            return []; // unreadable (permissions): nothing changes, as with no file
        }
        $data = json_decode($text, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            self::say($file, $signature, $name . ' ignored: not a JSON object');

            return [];
        }
        $version = $data['version'] ?? null;
        if ($version !== self::VERSION) {
            self::say($file, $signature, $name . ' ignored: unsupported version ' . (is_int($version) ? (string) $version : 'value'));

            return [];
        }
        $out = [];
        $problems = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if ($key === 'version') {
                continue;
            }
            if (!isset(self::KEYS[$key])) {
                $problems[] = 'unknown key ' . self::key_name($key);
                continue;
            }
            $accepted = self::check(self::KEYS[$key], $value);
            if ($accepted === null) {
                $problems[] = 'invalid value for ' . $key;
                continue;
            }
            $out[$key] = $accepted;
        }
        if ($problems !== []) {
            self::say($file, $signature, $name . ' partly ignored: ' . implode(', ', $problems));
        }

        return $out;
    }

    /** @return list<string> the file keys a writer may give (the writer, posv3.config.apply, refuses any other) */
    public static function key_names(): array
    {
        return array_keys(self::KEYS);
    }

    /**
     * What the reader would accept for a key given as text (a writer's parameter, #411), by the very rules read() applies:
     * the value in its file form (smtp_port an int, smtp_from trimmed), null when the key is unknown or the value refused.
     */
    public static function accept(string $key, string $raw): string|int|null
    {
        $type = self::KEYS[$key] ?? null;
        if ($type === null) {
            return null;
        }
        if ($type === 'port') {
            return preg_match('/^[0-9]{1,5}$/D', $raw) === 1 ? self::check($type, (int) $raw) : null;
        }

        return self::check($type, $raw);
    }

    private static function check(string $type, mixed $value): string|int|null
    {
        switch ($type) {
            case 'port':
                return is_int($value) && $value >= 1 && $value <= 65535 ? $value : null;
            case 'crypto':
                return is_string($value) && in_array($value, ['ssl', 'tls', 'none'], true) ? $value : null;
            case 'email':
                return is_string($value) && !preg_match('/[\r\n]/', $value) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false ? trim($value) : null;
            default:
                // never empty, no line breaks (nothing can add a mail header or break a log line)
                return is_string($value) && trim($value) !== '' && !preg_match('/[\r\n\0]/', $value) && mb_strlen($value) <= 500 ? $value : null;
        }
    }

    /** A key's name for the log: short, printable ASCII only (a file's key is never a value, but never trust it) */
    private static function key_name(string $key): string
    {
        return '"' . substr((string) preg_replace('/[^A-Za-z0-9_.\-]/', '?', $key), 0, 40) . '"';
    }

    /** One log line per file and version, and not again on the next request (a marker under run/cache) */
    private static function say(string $file, string $signature, string $line): void
    {
        $id = hash('sha256', $file . '|' . $signature);
        if (isset(self::$said[$id])) {
            return;
        }
        self::$said[$id] = true;
        $dir = self::marker_dir($file);
        if ($dir !== null) {
            $path = $dir . '/dcfg-' . hash('sha256', $file);
            if (@file_get_contents($path) === $signature) {
                return;
            }
            @file_put_contents($path, $signature);
        }
        $line = 'radiance-pos deployed config: ' . $line;
        if (self::$sink !== null) {
            (self::$sink)($line);

            return;
        }
        error_log($line);
    }

    /** <home>/run/cache, made when it can be; null when not (then the line is said once per process) */
    private static function marker_dir(string $file): ?string
    {
        $dir = dirname($file, basename(dirname($file)) === 'shops' ? 4 : 3) . '/run/cache';

        return (is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir) ? $dir : null;
    }
}

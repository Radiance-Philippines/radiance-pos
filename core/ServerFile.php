<?php
namespace Radiance;

/**
 * A shop's server file (tenants/<slug>/.env) as admin.radianceph.com shows and changes it (owner, 2026-10-25: Edit
 * config = "Both": the shop's Settings, plus the server file behind an extra confirmation, Radiance only; #98).
 * The admin never reads the file: tools/shop-config.php exports what this says and applies what the admin asks.
 * - Shown: every key in the file's order. A secret (ENCRYPTION_KEY, passwords, tokens, the bridge's secret, the dev
 *   sign-in, and any key not named here) is shown only as set or not set, never its value.
 * - Changed: only the keys of EDITABLE, each to a value of its own kind (DECISIONS.md "Backups and Settings from the
 *   admin" says why each is there and why the others are not). ENV is never anything but "live" (ENV=dev signs anyone
 *   in). A change carries the shop's address typed again; one that would break the shop (BASE_URL not the shop's
 *   https address on a radianceph.com website) is refused, and nothing of a refused request is written.
 * Plain PHP: text in, text out; tools/shop-config.php keeps a copy of the file before writing it. Unit-tested
 * (tests/ServerFileTest.php).
 */
final class ServerFile
{
    /** The keys the admin may change: key => [kind, the values a choice takes] */
    public const EDITABLE = [
        'ENV' => ['choice', ['live']],
        'BASE_URL' => ['address', []],
        'LIVE_HUB' => ['choice', ['on', 'off']],
        'RADIANCE_LINKED' => ['choice', ['true', 'false']],
        'RADIANCE_SYNC_ENABLED' => ['choice', ['true', 'false']],
        'RADIANCE_SYNC_ALLOW_IPS' => ['addresses', []],
    ];

    /** Keys shown with their value, never changed from the admin: a wrong one stops the shop or loses its mail */
    public const SHOWN = ['DB_DRIVER', 'DB_PATH', 'DB_PREFIX', 'MYSQL_HOST_NAME', 'MYSQL_USERNAME', 'MYSQL_DB_NAME', 'LIVE_STREAMS', 'RPOS_MAIL_CAPTURE', 'CI_ENV', 'DB_PERSISTENT'];

    /** What each key is, for the admin (language lines rpos_admin_env_about_*) */
    public const ABOUT = [
        'ENV' => 'rpos_admin_env_about_env',
        'BASE_URL' => 'rpos_admin_env_about_base_url',
        'LIVE_HUB' => 'rpos_admin_env_about_live_hub',
        'RADIANCE_LINKED' => 'rpos_admin_env_about_radiance_linked',
        'RADIANCE_SYNC_ENABLED' => 'rpos_admin_env_about_radiance_sync_enabled',
        'RADIANCE_SYNC_ALLOW_IPS' => 'rpos_admin_env_about_radiance_sync_allow_ips',
        'DB_DRIVER' => 'rpos_admin_env_about_db',
        'DB_PATH' => 'rpos_admin_env_about_db',
        'DB_PREFIX' => 'rpos_admin_env_about_db',
        'MYSQL_HOST_NAME' => 'rpos_admin_env_about_db',
        'MYSQL_USERNAME' => 'rpos_admin_env_about_db',
        'MYSQL_DB_NAME' => 'rpos_admin_env_about_db',
        'LIVE_STREAMS' => 'rpos_admin_env_about_live_streams',
        'RPOS_MAIL_CAPTURE' => 'rpos_admin_env_about_mail_capture',
    ];

    /** The websites a shop is served from: the account's radianceph.com sites (posv3., stay.) */
    public const HOST = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+radianceph\.com$/D';

    /** A value the file holds as it is, unquoted: no space, quote, #, $, backslash or control character */
    private const PLAIN = '/^[A-Za-z0-9._:\/,@%+=-]*$/D';

    /** Whether a key's value is never shown: anything not named as shown or changeable */
    public static function secret(string $key): bool
    {
        return !isset(self::EDITABLE[$key]) && !in_array($key, self::SHOWN, true);
    }

    /**
     * The keys of the file, in its order (a key written twice once, where it first is, with its last value: what the
     * shop reads, Env::parse)
     * @return array<string, string>
     */
    public static function values(string $text): array
    {
        $order = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $one = Env::parse($line);
            foreach (array_keys($one) as $key) {
                $order[$key] ??= true;
            }
        }
        $values = Env::parse($text);

        return array_intersect_key(array_replace($order, $values), $values);
    }

    /**
     * What the admin shows: every key with its value or, for a secret, whether it is set; the changeable ones with
     * what they take
     * @return list<array<string, mixed>>
     */
    public static function export(string $text): array
    {
        $out = [];
        $values = self::values($text);
        foreach ($values as $key => $value) {
            $out[] = self::entry($key, $value);
        }
        // a changeable key the file lacks can be added
        foreach (self::EDITABLE as $key => $rule) {
            if (!array_key_exists($key, $values)) {
                $out[] = self::entry($key, null);
            }
        }

        return $out;
    }

    /**
     * A change asked for, on $text: [the new text, the changes (key, old, new), the refusals (key => message)].
     * $changes: key => the new value; $seen: key => the value the asker was shown (null: not in the file); $confirm:
     * the shop's address as the asker typed it; $hosts: the websites that serve the shop's folder (null: any of the
     * account's). Refused as a whole on any refusal.
     * @param list<string>|null $hosts
     * @return array{text: string, changes: list<array{key: string, old: ?string, new: string}>, errors: array<string, string>}
     */
    public static function apply(string $text, array $changes, array $seen, string $confirm, string $slug, ?array $hosts = null): array
    {
        $errors = [];
        if ($confirm !== $slug) {
            $errors['confirm'] = Lang::line('rpos_admin_env_confirm', $slug);
        }
        $current = self::values($text);
        $clean = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::EDITABLE[$key])) {
                $errors[$key] = Lang::line(self::secret($key) ? 'rpos_admin_env_secret' : 'rpos_admin_env_not_editable', $key);
                continue;
            }
            if (!is_string($value)) {
                $errors[$key] = Lang::line('rpos_admin_env_bad_value', $key);
                continue;
            }
            if (array_key_exists($key, $seen) && ($seen[$key] === null ? null : (string) $seen[$key]) !== ($current[$key] ?? null)) {
                $errors[$key] = Lang::line('rpos_admin_changed_since', $key, $current[$key] ?? Lang::line('rpos_admin_env_missing'));
                continue;
            }
            $checked = self::check($key, trim($value), $slug, $hosts);
            if ($checked['error'] !== null) {
                $errors[$key] = $checked['error'];
                continue;
            }
            $clean[$key] = $checked['value'];
        }
        if ($changes === []) {
            $errors['changes'] = Lang::line('rpos_admin_nothing');
        }
        if ($errors !== []) {
            return ['text' => $text, 'changes' => [], 'errors' => $errors];
        }
        $done = [];
        foreach ($clean as $key => $value) {
            if (($current[$key] ?? null) === $value) {
                continue;
            }
            $text = self::set($text, $key, $value);
            $done[] = ['key' => $key, 'old' => $current[$key] ?? null, 'new' => $value];
        }
        // what the shop will read: the new values, and never an ENV but live from a change made here
        $after = Env::parse($text);
        foreach ($done as $change) {
            if (($after[$change['key']] ?? null) !== $change['new']) {
                return ['text' => $text, 'changes' => [], 'errors' => [$change['key'] => Lang::line('rpos_admin_env_bad_value', $change['key'])]];
            }
        }

        return ['text' => $text, 'changes' => $done, 'errors' => []];
    }

    /**
     * A value for a changeable key, checked: [the value as written (trimmed, the list of addresses tidied), the
     * refusal or null]
     * @param list<string>|null $hosts the websites that serve the shop's folder (null: any of the account's)
     * @return array{value: string, error: ?string}
     */
    public static function check(string $key, string $value, string $slug, ?array $hosts = null): array
    {
        [$kind, $choices] = self::EDITABLE[$key];
        if (mb_strlen($value) > 300 || preg_match(self::PLAIN, $value) !== 1) {
            // a list of addresses may be typed with spaces after the commas
            if ($kind !== 'addresses' || preg_match('/^[0-9A-Fa-f.:,\s]*$/D', $value) !== 1) {
                return ['value' => $value, 'error' => Lang::line('rpos_admin_env_bad_value', $key)];
            }
        }
        switch ($kind) {
            case 'choice':
                // the demo shop alone may be ENV=demo (#169, core/Demo)
                if ($key === 'ENV' && $value === 'demo' && $slug === 'demo') {
                    return ['value' => $value, 'error' => null];
                }
                if (!in_array($value, $choices, true)) {
                    return ['value' => $value, 'error' => $key === 'ENV' ? Lang::line('rpos_admin_env_live_only') : Lang::line('rpos_admin_env_choice', $key, implode(' / ', $choices))];
                }

                return ['value' => $value, 'error' => null];
            case 'address':
                return self::address($value, $slug, $hosts);
            default:
                $list = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $ip): bool => $ip !== ''));
                foreach ($list as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                        return ['value' => $value, 'error' => Lang::line('rpos_admin_env_ips')];
                    }
                }

                return ['value' => implode(',', $list), 'error' => null];
        }
    }

    /**
     * BASE_URL: the shop's own address, https on one of the account's radianceph.com websites, ending in /<slug>/
     * (every link, redirect and cookie of the shop is made from it; anything else breaks them), on a website that has
     * the shop's folder when $hosts says which do
     * @param list<string>|null $hosts
     * @return array{value: string, error: ?string}
     */
    private static function address(string $value, string $slug, ?array $hosts): array
    {
        $bad = ['value' => $value, 'error' => Lang::line('rpos_admin_env_base_url', $slug)];
        $parts = parse_url($value);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || str_contains($value, '?') || str_contains($value, '#')) {
            return $bad;
        }
        $host = strtolower($parts['host']);
        if ($host !== $parts['host'] || preg_match(self::HOST, $host) !== 1 || rtrim($parts['path'] ?? '', '/') !== '/' . $slug) {
            return $bad;
        }
        if ($hosts !== null && !in_array($host, $hosts, true)) {
            return ['value' => $value, 'error' => Lang::line('rpos_admin_env_base_url_host', $host, $slug, $hosts !== [] ? implode(', ', $hosts) : '-')];
        }

        return ['value' => 'https://' . $host . '/' . $slug . '/', 'error' => null];
    }

    /** $text with $key set to $value: every line of the key rewritten (the shop reads the last), or one line added */
    private static function set(string $text, string $key, string $value): string
    {
        $pattern = '/^([ \t]*(?:export[ \t]+)?)' . preg_quote($key, '/') . '[ \t]*=.*$/m';
        if (preg_match($pattern, $text) === 1) {
            return (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1] . $key . '=' . $value, $text);
        }

        return rtrim($text, "\r\n") . "\n" . $key . '=' . $value . "\n";
    }

    /** One key as the admin shows it */
    private static function entry(string $key, ?string $value): array
    {
        $secret = self::secret($key);
        $editable = isset(self::EDITABLE[$key]);

        return [
            'key' => $key,
            'value' => $secret ? null : $value,
            'present' => $value !== null,
            'set' => $value !== null && $value !== '',
            'secret' => $secret,
            'editable' => $editable,
            'kind' => $editable ? self::EDITABLE[$key][0] : null,
            'choices' => $editable && self::EDITABLE[$key][0] === 'choice' ? self::EDITABLE[$key][1] : null,
            'about' => Lang::line(self::ABOUT[$key] ?? ($secret ? 'rpos_admin_env_about_secret' : 'rpos_admin_env_about_other')),
        ];
    }
}

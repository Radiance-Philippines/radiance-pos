<?php
namespace Radiance;

/**
 * Radiance Academy's one-use pass (radianceph docs/ACADEMY.md, "API: what POS v3 web builds for Phase 1"; the reverse of
 * SupportPass): GET academy/go?to=<place> sends a person signed in here to https://academy.radianceph.com/pass?p=<pass>,
 * where the Academy signs them in as themselves, in their language, seeing only the modules they hold.
 *
 * The pass: base64url(payload) "." base64url(Ed25519 signature over "rpos-academy-v1." . base64url(payload)), both
 * without padding. The payload: {v, aud, shop, shop_name, person, name, lang, grants, flags, branches, support, demo,
 * to, iat, exp = iat + 60, nonce}, exactly as json_encode writes it (slashes and letters as they are). The Academy
 * keeps each nonce once and refuses an older or longer pass.
 *
 * The key: the secret half (64 bytes, base64) in run/keys/academy-pass of the radiance-pos home (0600; never in a shop
 * folder, a release, the repository or a log), made once by tools/academy-keys.php; its public half goes in radianceph
 * admin/config/academy.php. Until the file is there, nothing here shows: the Help button, Sinag's strip, the footer and
 * "Get certified" stay on this site's own pages, and academy/go answers with them too (on()). Never on the demo shop
 * (the owner's ruling 6), and never for Radiance support viewing as someone.
 */
final class AcademyPass
{
    public const PREFIX = 'rpos-academy-v1.';
    public const SECONDS = 60;
    public const URL = 'https://academy.radianceph.com/pass?p=';
    /** The key file's name in run/keys (no ".json": a shop's access keys are run/keys/<slug>.json) */
    public const KEY_FILE = 'academy-pass';

    /** @var string|null|false the secret read once a request (false: not read yet) */
    private static string|null|false $secret = false;

    /**
     * The key file: run/keys/academy-pass in the radiance-pos home; null without a shop. A local run only (ENV=local):
     * the shop's .env may name another one (ACADEMY_KEY: the tests' own)
     */
    public static function key_path(): ?string
    {
        $local = defined('ENV') && ENV === 'local' ? ($GLOBALS['rpos_env']['ACADEMY_KEY'] ?? null) : null;
        if (is_string($local) && $local !== '') {
            return $local;
        }
        if (!defined('RPOS_TENANT_DIR')) {
            return null;
        }

        return AccessKey::dir(ShopMode::home(RPOS_TENANT_DIR)) . '/' . self::KEY_FILE;
    }

    /** The secret half (64 bytes), or null: no file, not one key, or readable by others */
    public static function secret(): ?string
    {
        if (self::$secret !== false) {
            return self::$secret;
        }
        $path = self::key_path();
        self::$secret = $path !== null && is_file($path) ? self::parse_secret((string) @file_get_contents($path), (int) @fileperms($path)) : null;

        return self::$secret;
    }

    /** A key file's text as a secret: one base64 line of 64 bytes, its file closed to everyone but its owner */
    public static function parse_secret(string $text, int $perms): ?string
    {
        if (($perms & 0o077) !== 0 || !function_exists('sodium_crypto_sign_detached')) {
            return null;
        }
        $raw = base64_decode(trim($text), true);

        return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $raw : null;
    }

    /** For the tests: a secret to use instead of the file (null: the file again) */
    public static function use_secret(?string $secret): void
    {
        self::$secret = $secret;
    }

    public static function forget(): void
    {
        self::$secret = false;
    }

    /** Whether the Academy's links show: the key is here and this is not the demo shop */
    public static function on(): bool
    {
        return !Demo::on() && self::secret() !== null;
    }

    /**
     * A place in the Academy (the contract's `to`): home, help, help/<module>, help/q/<id>, tutorials, tutorials/<id>
     * (?step=<n>), certified, certified/<role>, me, training; anything else is home
     */
    public static function place(string $to): string
    {
        $to = trim($to);
        $ok = in_array($to, ['home', 'help', 'tutorials', 'certified', 'me', 'training'], true)
            || preg_match('#^help/[a-z0-9_]{1,40}$#D', $to) === 1
            || preg_match('#^help/q/[a-z0-9_-]{1,64}$#D', $to) === 1
            || preg_match('#^tutorials/[a-z0-9-]{1,40}(\?step=\d{1,3})?$#D', $to) === 1
            || preg_match('#^certified/[a-z_]{1,32}$#D', $to) === 1;

        return $ok ? $to : 'home';
    }

    /** POS v3's own page for a place, while the Academy is off (academy/go then sends there) */
    public static function local(string $to): string
    {
        $to = self::place($to);
        if (preg_match('#^tutorials/([a-z0-9-]+)#', $to, $m) === 1) {
            return 'tutorials/show/' . $m[1];
        }

        return match (true) {
            str_starts_with($to, 'help') => 'help',
            $to === 'tutorials' => 'tutorials',
            str_starts_with($to, 'certified') => 'certification',
            $to === 'me' => 'home/profile',
            default => '',
        };
    }

    /**
     * The payload for a person signed in here (the contract's fields, in its order)
     * @param 'self'|null $support Radiance support's own sign-in, or null for everyone else
     * @return array<string, mixed>
     */
    public static function payload(object $db, string $shop, int $person_id, string $to, int $now, ?string $support): array
    {
        $person = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :p', ['p' => $person_id]) ?? [];
        $name = mb_substr(trim((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? '')), 0, 120);
        $modules = $db->select(
            // as Grants::has_module: an archived branch's permission opens nothing
            'SELECT DISTINCT p.module_id AS m FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id LEFT JOIN {stock_locations} l ON l.location_id = p.location_id
             WHERE g.person_id = :person AND (p.location_id IS NULL OR l.deleted = 0) ORDER BY p.module_id',
            ['person' => $person_id]
        );
        // a module of a feature the admin has off for the shop (#326, core/Features) is not theirs there either
        $grants = array_values(array_filter(array_map(static fn (array $r): string => (string) $r['m'], $modules), static fn (string $m): bool => preg_match('/^[a-z0-9_]{1,32}$/D', $m) === 1 && Features::module_on($m)));
        $branches = null;
        if (Grants::has_module($db, $person_id, 'config')) {
            $branches = array_map(static fn (array $r): array => ['id' => (int) $r['location_id'], 'name' => (string) $r['location_name']],
                $db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id'));
        }

        return [
            'v' => 1,
            'aud' => 'rpos-academy',
            'shop' => $shop,
            'shop_name' => mb_substr(trim((string) AppConfig::get('company', '')), 0, 160),
            'person' => $person_id,
            'name' => $name !== '' ? $name : '-',
            'lang' => str_starts_with(Lang::code(), 'tl') ? 'tl' : 'en',
            'grants' => $grants,
            'flags' => [
                'branches' => (int) $db->value('SELECT COUNT(*) FROM {stock_locations} WHERE deleted = 0'),
                'invoices' => AppConfig::enabled('invoice_enable'),
                'time_clock' => TimeClock::on($db),
            ],
            'branches' => $branches,
            'support' => $support,
            'demo' => Demo::on(),
            'to' => self::place($to),
            'iat' => $now,
            'exp' => $now + self::SECONDS,
            'nonce' => bin2hex(random_bytes(16)),
        ];
    }

    /** academy/go for a place (the links that open the Academy, in a new tab while it is on) */
    public static function href(string $to): string
    {
        return \rpos_url('academy/go') . '?' . http_build_query(['to' => self::place($to)]);
    }

    /** A link that opens the Academy at a place in a new tab (the Academy refuses frames: no slide-over yet) */
    public static function link(string $to, string $inner, string $class = ''): string
    {
        Lang::load('rpos_academy');

        return '<a' . ($class !== '' ? ' class="' . \rpos_e($class) . '"' : '') . ' href="' . \rpos_e(self::href($to)) . '" target="_blank" rel="noopener" title="'
            . \rpos_e(Lang::line('rpos_academy_new_tab')) . '" data-rpos-academy>' . $inner . '</a>';
    }

    /** The pass for a payload, signed with a secret (64 bytes) */
    public static function sign(array $payload, string $secret): string
    {
        $encoded = self::b64url((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $encoded . '.' . self::b64url(sodium_crypto_sign_detached(self::PREFIX . $encoded, $secret));
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

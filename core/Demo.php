<?php
namespace Radiance;

/**
 * The demo shop (#169; owner, 2026-10-29: "demo must have a env settings / like production/local/demo ... show the
 * username and passsowrd in the login screen. its a demo site. its expected ... a demo user session changes updates
 * will be wiped after an hour"). Owner's dialog: the four role sign-ins (Owner, Manager, Inventory, Cashier) shown, the
 * owner's own admin made the public Owner (the demo keeps no private password), back to the seeded shop every hour,
 * and every guard: no mail leaves, the shown sign-ins never change, no file is uploaded, no backup is downloaded.
 *
 * ENV=demo in tenants/demo/.env, honoured only for the shop called demo (a client's .env can never turn it on).
 *   DEMO_SIGNIN    the sign-ins shown: username:role, comma separated ("admin:owner,rose:manager,mark:inventory,ana:cashier")
 *   DEMO_PASSWORD  their one password (set on them by tools/seed-demo.php --reset)
 * The hourly reset (tools/seed-demo.php --reset, deploy/demo-seed-cron.sh at :RESET_MINUTE) puts the seeded shop back,
 * lived on to that minute; while it swaps the file the shop answers 503 for a moment (RESETTING, config/config.php).
 */
final class Demo
{
    /** the minute of every hour the demo is reset at (the host's cron) */
    public const RESET_MINUTE = 7;
    /** the file in the shop's folder while the reset swaps the shop file */
    public const RESETTING = 'demo-resetting';
    /** a role shown on the sign-in screen => its language line */
    public const ROLES = ['owner' => 'rpos_demo_role_owner', 'manager' => 'rpos_demo_role_manager', 'inventory' => 'rpos_demo_role_inventory', 'cashier' => 'rpos_demo_role_cashier'];

    /** Whether this is the demo shop: ENV=demo, and the shop called demo */
    public static function on(): bool
    {
        return defined('ENV') && ENV === 'demo' && defined('RPOS_TENANT') && RPOS_TENANT === 'demo';
    }

    /**
     * The sign-ins the login screen shows (DEMO_SIGNIN), in its order
     * @return list<array{username: string, role: string}>
     */
    public static function signins(?array $env = null): array
    {
        $env ??= $GLOBALS['rpos_env'] ?? [];
        $out = [];
        foreach (explode(',', (string) ($env['DEMO_SIGNIN'] ?? '')) as $pair) {
            [$username, $role] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            if ($username !== '' && isset(self::ROLES[$role])) {
                $out[] = ['username' => $username, 'role' => $role];
            }
        }

        return $out;
    }

    /** The shown sign-ins' one password (DEMO_PASSWORD) */
    public static function password(?array $env = null): string
    {
        $env ??= $GLOBALS['rpos_env'] ?? [];

        return trim((string) ($env['DEMO_PASSWORD'] ?? ''));
    }

    /** Whether $username is one of the shown sign-ins (on the demo shop only): its username and password never change */
    public static function is_signin(string $username): bool
    {
        if (!self::on()) {
            return false;
        }
        foreach (self::signins() as $signin) {
            if (strcasecmp($signin['username'], trim($username)) === 0) {
                return true;
            }
        }

        return false;
    }

    /** The next reset after $now (a timestamp): the coming :RESET_MINUTE */
    public static function next_reset(int $now): int
    {
        $at = strtotime(date('Y-m-d H:', $now) . sprintf('%02d', self::RESET_MINUTE) . ':00') ?: $now;

        return $at > $now ? $at : $at + 3600;
    }

    /** One of the demo's lines (language/*\/rpos_demo_lang.php) */
    public static function line(string $key, string ...$args): string
    {
        Lang::load('rpos_demo');

        return Lang::line($key, ...$args);
    }
}

<?php
namespace Radiance;

/**
 * The staging copy (RPOS_STAGING=1 in the shop's .env; docs: radiance-flow docs/POSV3-STAGING.md, radiance-flow#16).
 * A staging shop is a sanitized copy of a real one: nothing may leave it. Every code path that opens a connection to
 * the outside (HTTP, SMTP, mail()) asks refuse() first and returns as if the other side did not answer.
 */
final class Staging
{
    /**
     * Staging when the shop's .env says RPOS_STAGING=1, or (fail closed, for a tool that has no env loaded) when the
     * marker file <RPOS_HOME>/STAGING exists: deploy/staging-deploy.sh makes it, a paying shop's home never has it
     */
    public static function on(?array $env = null, ?string $home = null): bool
    {
        $env ??= (array) ($GLOBALS['rpos_env'] ?? []);
        if (in_array(strtolower(trim((string) ($env['RPOS_STAGING'] ?? ''))), ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        return self::marked($home);
    }

    /** The marker file <home>/STAGING is there; $home null: every home this process could be in (see homes()) */
    public static function marked(?string $home = null): bool
    {
        foreach (self::homes($home) as $dir) {
            if (is_file(rtrim($dir, '/') . '/STAGING')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The radiance-pos homes to look in, as the rest of core names it (RadianceId::home): a shop's folder two levels up
     * (RPOS_TENANT_DIR), RPOS_HOME, ~/radiance-pos
     * @return list<string>
     */
    private static function homes(?string $home): array
    {
        if ($home !== null) {
            return [$home];
        }
        $homes = [];
        if (defined('RPOS_TENANT_DIR')) {
            $homes[] = dirname((string) RPOS_TENANT_DIR, 2);
        }
        $given = getenv('RPOS_HOME');
        if (is_string($given) && $given !== '') {
            $homes[] = $given;
        }
        $user = getenv('HOME');
        if (is_string($user) && $user !== '') {
            $homes[] = rtrim($user, '/') . '/radiance-pos';
        }

        return $homes;
    }

    /** true (and a log line) when this is staging: the caller must not go out */
    public static function refuse(string $what): bool
    {
        if (!self::on()) {
            return false;
        }
        error_log('radiance-pos staging: refused outbound ' . $what);

        return true;
    }
}

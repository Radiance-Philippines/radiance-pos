<?php
namespace Radiance;

/**
 * The staging copy (RPOS_STAGING=1 in the shop's .env; docs: radiance-flow docs/POSV3-STAGING.md, radiance-flow#16).
 * A staging shop is a sanitized copy of a real one: nothing may leave it. Every code path that opens a connection to
 * the outside (HTTP, SMTP, mail()) asks refuse() first and returns as if the other side did not answer.
 */
final class Staging
{
    public static function on(?array $env = null): bool
    {
        $env ??= (array) ($GLOBALS['rpos_env'] ?? []);

        return in_array(strtolower(trim((string) ($env['RPOS_STAGING'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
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

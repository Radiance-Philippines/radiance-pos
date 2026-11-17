<?php
namespace Radiance\Hooks;

/**
 * The cheap limit in front of a webhook address (#382): at most LIMIT_PER_MINUTE calls a minute from one address, per shop, counted
 * BEFORE any database work or body read, whatever the call turns out to be (an unknown id, a wrong signature, a replay: all count).
 * APCu when the host has it (apc.enabled, and apc.enable_cli in the CLI), else a small counter file per address and minute under
 * the shop's own folder (<tenant dir>/cache/hooks-ip/), read and written under a lock. Answers 429 past the limit.
 */
final class IpLimit
{
    public const LIMIT_PER_MINUTE = 120;

    /** The calls a minute from one address: 120, or the shop's .env HOOKS_IP_LIMIT (a busy shop behind one gateway can raise it) */
    public static function limit(): int
    {
        $own = (string) ($GLOBALS['rpos_env']['HOOKS_IP_LIMIT'] ?? '');

        return ctype_digit($own) && (int) $own > 0 ? (int) $own : self::LIMIT_PER_MINUTE;
    }

    /** Whether APCu can be used here */
    public static function apcu_ready(): bool
    {
        return function_exists('apcu_add') && function_exists('apcu_inc') && filter_var(ini_get(PHP_SAPI === 'cli' ? 'apc.enable_cli' : 'apc.enabled'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Counts this call and says whether it is over the limit
     * @param string $backend 'auto', 'apcu' or 'file' (the tests use both)
     */
    public static function over(string $shop, string $ip, ?int $now = null, string $dir = '', string $backend = 'auto'): bool
    {
        $now ??= time();
        $minute = intdiv($now, 60);
        $key = 'rpos-hooks-ip:' . $shop . ':' . hash('sha256', $ip) . ':' . $minute;
        if ($backend === 'apcu' || ($backend === 'auto' && self::apcu_ready())) {
            apcu_add($key, 0, 120);

            return (int) apcu_inc($key) > self::limit();
        }
        if ($dir === '' && defined('RPOS_TENANT_DIR')) {
            $dir = (string) RPOS_TENANT_DIR . '/cache/hooks-ip';
        }
        if ($dir === '') {
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        $file = $dir . '/' . substr(hash('sha256', $shop . $ip), 0, 32) . '-' . $minute;
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return false;
        }
        flock($fh, LOCK_EX);
        $n = (int) stream_get_contents($fh) + 1;
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, (string) $n);
        flock($fh, LOCK_UN);
        fclose($fh);
        // one call in 50 clears the files of earlier minutes
        if (random_int(1, 50) === 1) {
            foreach (glob($dir . '/*-*') ?: [] as $old) {
                if ((int) substr((string) strrchr($old, '-'), 1) < $minute - 1) {
                    @unlink($old);
                }
            }
        }

        return $n > self::limit();
    }
}

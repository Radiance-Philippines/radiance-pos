<?php
namespace Radiance\Flow;

/**
 * The leases already used (PROTOCOL §2), in a JSON object lease => when it was used, under flock
 * (run/flow-leases.json); a lease is accepted once. Each is kept until its signed request can no longer be sent again
 * (Run::SKEW each way, and a minute more), however many come meanwhile: a count limit let a flood of new leases push an
 * old one out while its request was still good (Aikido: Improper Authentication).
 */
final class Leases
{
    /** @return bool true the first time $lease is seen; false when it was used before */
    public static function use(string $file, string $lease, int $now, int $keep_seconds): bool
    {
        $fh = fopen($file, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return false;
        }
        try {
            $read = json_decode((string) stream_get_contents($fh), true);
            $used = [];
            foreach (is_array($read) ? $read : [] as $k => $v) {
                // the old list (lease strings) counts as used now: kept for a full window
                [$id, $at] = is_int($k) ? [$v, $now] : [(string) $k, $v];
                if (is_string($id) && is_int($at) && $at > $now - $keep_seconds) {
                    $used[$id] = $at;
                }
            }
            if (isset($used[$lease])) {
                return false;
            }
            $used[$lease] = $now;
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, (string) json_encode($used, JSON_FORCE_OBJECT));
            fflush($fh);

            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}

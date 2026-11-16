<?php
namespace Radiance\Flow;

/** The leases already used (PROTOCOL §2): the last 500, in a JSON list under flock (run/flow-leases.json); a lease is accepted once */
final class Leases
{
    public const KEEP = 500;

    /** @return bool true the first time $lease is seen; false when it was used before */
    public static function use(string $file, string $lease, int $keep = self::KEEP): bool
    {
        $fh = fopen($file, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return false;
        }
        try {
            $list = json_decode((string) stream_get_contents($fh), true);
            $list = is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
            if (in_array($lease, $list, true)) {
                return false;
            }
            $list[] = $lease;
            $list = array_slice($list, -$keep);
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, (string) json_encode($list));
            fflush($fh);

            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}

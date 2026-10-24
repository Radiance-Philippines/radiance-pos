<?php
/**
 * The account's live-stream slots (#29, #33): an open stream holds one PHP worker on the shared Hostinger plan
 * (Cloud Professional: 200 entry processes for every site of the account), so no more than a fixed number of streams
 * are open at once, across every shop. A slot is a lock on one of N files in one folder of the account; the lock goes
 * when the stream's process ends, however it ends (finished, browser gone, killed), so a slot is never lost.
 * No slot free: the stream answers busy and that browser polls every 15 s instead (Live_stream).
 * Unit-tested: tests/LiveTest.php.
 */
final class Live_slots
{
    /**
     * streams open at once for the whole account unless LIVE_STREAMS says otherwise. Kept low until measured: every
     * shop is one website (posv3), and how many PHP workers one website gets is not published (the account has 200
     * entry processes), so the streams can never crowd out a cashier's requests; past them, browsers poll every 15 s
     */
    public const DEFAULT = 12;

    /** @return resource|null the held slot (keep it until the stream ends), null when every slot is in use */
    public static function take(string $dir, int $slots)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log('radiance-pos live: no slot folder ' . $dir);

            return null;
        }
        $order = range(0, max(1, $slots) - 1);
        shuffle($order);
        foreach ($order as $i) {
            $handle = @fopen($dir . '/slot-' . $i, 'c');
            if ($handle === false) {
                continue;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            fclose($handle);
        }

        return null;
    }

    /** The account's slot folder: <home>/radiance-pos/run/live beside tenants/ (dev: dev/run/live) */
    public static function dir(string $tenant_dir): string
    {
        return dirname($tenant_dir, 2) . '/run/live';
    }
}

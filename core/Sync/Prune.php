<?php
namespace Radiance\Sync;

/**
 * The sync's log kept from growing for ever (radiance-pos-apps docs/SYNC.md section 11; the review of 2026-11-08): the
 * entries every paired device has pulled past (rpos_devices.cursor of each device not revoked) and that no kept copy
 * still needs (its cursor: a device setting up pulls after it), and older than DAYS, are taken out of rpos_sync_log.
 * Only that table's rows: never a file. With no device paired, the entries older than DAYS. At most once an hour per
 * shop (rpos_sync_marks 'log_pruned'), after a pull or a push; in batches, so a cashier waiting for the lock gets in.
 *
 * What it costs: an entry gone is no longer there for "the latest change wins" to compare with; a device offline longer
 * than DAYS whose old change of a field arrives after the server's later change was pruned would win. The 3-day alert
 * (DESIGN §7) comes long before.
 *
 * A device that never syncs never holds the log back (the review of 2026-11-08): one revoked, or whose last pull (else
 * its pairing) is older than IDLE_DAYS, is left out of the floor. The highest entry taken out is kept (rpos_sync_marks
 * 'log_pruned_seq'): such a device pulling later from a cursor below it has missed entries and is answered 410 too_old
 * (it needs a new copy: the Office's Devices page says so). The same pass cleans the copies' leftovers of a copy cut off
 * (Copy::clean_leftovers), and an unpairing prunes at once (Devices::revoke).
 */
final class Prune
{
    public const DAYS = 30;
    public const EVERY = 3600;
    public const BATCH = 2000;
    /** A device that hasn't pulled for this long (or since its pairing) no longer holds the log back */
    public const IDLE_DAYS = 90;

    /** The log pruned when it is due (once an hour): the entries taken out (0 when not due) */
    public static function maybe(object $db, int $now): int
    {
        $last = (int) ($db->value("SELECT at FROM {rpos_sync_marks} WHERE name = 'log_pruned'") ?? 0);
        if ($now - $last < self::EVERY) {
            return 0;
        }
        $db->exec("INSERT INTO {rpos_sync_marks} (name, at) VALUES ('log_pruned', :at) ON CONFLICT (name) DO UPDATE SET at = excluded.at", ['at' => $now]);
        try {
            Copy::clean_leftovers(Copy::folder(), $now);
        } catch (\Throwable $e) {
            error_log('radiance-pos: cleaning the copies\' leftovers failed: ' . $e->getMessage());
        }

        return self::run($db, $now);
    }

    /** The highest entry taken out of the log so far (0: none) */
    public static function pruned_seq(object $db): int
    {
        return (int) ($db->value("SELECT at FROM {rpos_sync_marks} WHERE name = 'log_pruned_seq'") ?? 0);
    }

    /** The entries every device has and no copy needs, older than DAYS, taken out: how many */
    public static function run(object $db, int $now): int
    {
        $floor = self::floor($db, $now);
        $params = ['cut' => gmdate('Y-m-d H:i:s', $now - self::DAYS * 86400)];
        $where = 'at < :cut';
        if ($floor !== null) {
            $where .= ' AND seq <= :floor';
            $params['floor'] = $floor;
        }
        $done = 0;
        do {
            $top = $db->value('SELECT max(seq) FROM (SELECT seq FROM {rpos_sync_log} WHERE ' . $where . ' ORDER BY seq LIMIT ' . self::BATCH . ')', $params);
            if ($top !== null) {
                $db->exec("INSERT INTO {rpos_sync_marks} (name, at) VALUES ('log_pruned_seq', :s) ON CONFLICT (name) DO UPDATE SET at = max(at, excluded.at)", ['s' => (int) $top]);
            }
            $n = $db->exec('DELETE FROM {rpos_sync_log} WHERE seq IN (SELECT seq FROM {rpos_sync_log} WHERE ' . $where . ' ORDER BY seq LIMIT ' . self::BATCH . ')', $params);
            $done += $n;
            if ($n === self::BATCH) {
                usleep(\Db::BATCH_PAUSE_MS * 1000);
            }
        } while ($n === self::BATCH);

        return $done;
    }

    /**
     * The last entry every active device (not revoked, pulled or paired in the last IDLE_DAYS) has pulled past and no
     * kept copy of theirs still needs; null when none is active (nothing holds the log back but its age)
     */
    public static function floor(object $db, ?int $now = null): ?int
    {
        $idle = date('Y-m-d H:i:s', ($now ?? time()) - self::IDLE_DAYS * 86400);
        $active = 'revoked_at IS NULL AND coalesce(last_pull_at, paired_at) >= :idle';
        $devices = $db->value('SELECT min(cursor) FROM {rpos_devices} WHERE ' . $active, ['idle' => $idle]);
        $copies = $db->value('SELECT min(c.cursor) FROM {rpos_device_copies} c WHERE c.device_id IN (SELECT device_id FROM {rpos_devices} WHERE ' . $active . ')', ['idle' => $idle]);
        $floors = array_map('intval', array_values(array_filter([$devices, $copies], static fn (mixed $v): bool => $v !== null)));

        return $floors === [] ? null : min($floors);
    }
}

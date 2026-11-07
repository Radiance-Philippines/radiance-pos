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
 */
final class Prune
{
    public const DAYS = 30;
    public const EVERY = 3600;
    public const BATCH = 2000;

    /** The log pruned when it is due (once an hour): the entries taken out (0 when not due) */
    public static function maybe(object $db, int $now): int
    {
        $last = (int) ($db->value("SELECT at FROM {rpos_sync_marks} WHERE name = 'log_pruned'") ?? 0);
        if ($now - $last < self::EVERY) {
            return 0;
        }
        $db->exec("INSERT INTO {rpos_sync_marks} (name, at) VALUES ('log_pruned', :at) ON CONFLICT (name) DO UPDATE SET at = excluded.at", ['at' => $now]);

        return self::run($db, $now);
    }

    /** The entries every device has and no copy needs, older than DAYS, taken out: how many */
    public static function run(object $db, int $now): int
    {
        $floor = self::floor($db);
        $params = ['cut' => gmdate('Y-m-d H:i:s', $now - self::DAYS * 86400)];
        $where = 'at < :cut';
        if ($floor !== null) {
            $where .= ' AND seq <= :floor';
            $params['floor'] = $floor;
        }
        $done = 0;
        do {
            $n = $db->exec('DELETE FROM {rpos_sync_log} WHERE seq IN (SELECT seq FROM {rpos_sync_log} WHERE ' . $where . ' ORDER BY seq LIMIT ' . self::BATCH . ')', $params);
            $done += $n;
            if ($n === self::BATCH) {
                usleep(\Db::BATCH_PAUSE_MS * 1000);
            }
        } while ($n === self::BATCH);

        return $done;
    }

    /**
     * The last entry every device not revoked has pulled past and no kept copy of theirs still needs; null when no device
     * is paired (nothing holds the log back but its age)
     */
    public static function floor(object $db): ?int
    {
        $devices = $db->value('SELECT min(cursor) FROM {rpos_devices} WHERE revoked_at IS NULL');
        $copies = $db->value('SELECT min(c.cursor) FROM {rpos_device_copies} c JOIN {rpos_devices} d ON d.device_id = c.device_id WHERE d.revoked_at IS NULL');
        $floors = array_map('intval', array_values(array_filter([$devices, $copies], static fn (mixed $v): bool => $v !== null)));

        return $floors === [] ? null : min($floors);
    }
}

<?php
namespace Radiance\Sync;

/**
 * What a device pulls (GET <slug>/sync/pull?after=<cursor>&limit=<n>; radiance-pos-apps docs/SYNC.md section 8): the
 * shop's log after the device's cursor, in order, without the device's own entries (it has them). The cursor moves past
 * every entry looked at, its own included, so a device's own changes never hold it back. Each field as the log keeps it
 * (pk, data, cols and delta as the JSON text the triggers wrote, "" for none), so the device applies and logs exactly
 * what the server did. The device row keeps the cursor and the time (Office > Devices).
 * A page holding an entry of a table whose shape is newer than the device's file (Tables::SHAPE_SINCE against
 * device_schema(); PM, 2026-11-10) is not sent: the device is answered 410 too_old, reason "schema", sends what it has
 * not sent and takes a new copy (the server's whole schema).
 */
final class Pull
{
    public const LIMIT = 500;
    public const MAX = 1000;

    /**
     * Whether a device pulling after $after missed entries the pruning took out (Prune: a device idle past IDLE_DAYS no
     * longer holds the log back): it is answered 410 too_old and needs a new copy (the review of 2026-11-08)
     */
    public static function too_old(object $db, int $after): bool
    {
        return $after < Prune::pruned_seq($db);
    }

    /** @return array{ops: list<array<string, mixed>>, cursor: int, more: bool}|array{gap: array{table: string, needs: int, schema: int, seq: int}} */
    public static function page(object $db, int $device_id, int $after, int $limit, int $now, int $schema = PHP_INT_MAX): array
    {
        $limit = max(1, min(self::MAX, $limit));
        $rows = $db->select('SELECT seq, origin, origin_seq, hlc, tbl, op, pk, data, cols, delta FROM {rpos_sync_log} WHERE seq > :after ORDER BY seq LIMIT ' . ($limit + 1), ['after' => $after]);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $ops = [];
        $cursor = $after;
        // an entry whose shape is newer than the device's file (Tables::SHAPE_SINCE): nothing sent, its cursor stays
        foreach ($rows as $r) {
            $needs = Tables::SHAPE_SINCE[(string) $r['tbl']] ?? 0;
            if ((int) $r['origin'] !== $device_id && $needs > $schema) {
                return ['gap' => ['table' => (string) $r['tbl'], 'needs' => $needs, 'schema' => $schema, 'seq' => (int) $r['seq']]];
            }
        }
        foreach ($rows as $r) {
            $cursor = (int) $r['seq'];
            if ((int) $r['origin'] === $device_id) {
                continue;
            }
            $ops[] = [
                'seq' => (int) $r['seq'], 'origin' => (int) $r['origin'], 'origin_seq' => $r['origin_seq'] === null ? 0 : (int) $r['origin_seq'],
                'hlc' => (int) $r['hlc'], 'tbl' => (string) $r['tbl'], 'op' => (string) $r['op'], 'pk' => (string) $r['pk'],
                'data' => (string) ($r['data'] ?? ''), 'cols' => (string) ($r['cols'] ?? ''), 'delta' => (string) ($r['delta'] ?? ''),
            ];
        }
        $db->exec('UPDATE {rpos_devices} SET cursor = :c, last_pull_at = :at WHERE device_id = :id', ['c' => $cursor, 'at' => date('Y-m-d H:i:s', $now), 'id' => $device_id]);

        return ['ops' => $ops, 'cursor' => $cursor, 'more' => $more];
    }

    /**
     * The schema of a device's file: what its app pins (paired with, then raised by its pushes and hellos) or the
     * schema of the latest copy made for it, whichever is newer (a copy carries the server's whole schema)
     */
    public static function device_schema(object $db, array $device): int
    {
        $copy = (int) ($db->value('SELECT schema FROM {rpos_device_copies} WHERE device_id = :d ORDER BY made_at DESC LIMIT 1', ['d' => (int) $device['device_id']]) ?? 0);

        return max((int) ($device['schema'] ?? 0), $copy);
    }

    /** The device's app reports a newer schema (an update that pins more migrations): kept, never lowered */
    public static function raise_schema(object $db, int $device_id, int $schema): void
    {
        $db->exec('UPDATE {rpos_devices} SET schema = :s WHERE device_id = :id AND schema < :s', ['s' => $schema, 'id' => $device_id]);
    }
}

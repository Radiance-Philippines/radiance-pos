<?php
/**
 * Office > Devices' list (#273), for the page (modules/devices) and for a paired device (modules/sync: GET
 * sync/office/devices): the shop's devices, the paired ones first (newest first), then the unpaired, each with who
 * paired it, its last sync ("stale" after STALE_DAYS: DESIGN §7) and the sales POS v3's own engine worked out
 * differently. A device is told only shared() of each: never a key, the unlock key or the sync state.
 */
final class Device_list
{
    /** Days without a sync after which the list says so in red (DESIGN §7: the owner is told after 3 days) */
    public const STALE_DAYS = 3;

    /** What a paired device is told of the shop's devices */
    public const SHARED = ['device_id', 'name', 'platform', 'app_version', 'key_store', 'schema', 'paired_at', 'paired_by', 'paired_by_name', 'last_seen_at',
        'synced_at', 'stale', 'last_error', 'last_error_at', 'mismatches', 'checked', 'revoked_at', 'platform_unlock'];

    /**
     * A device's switch (radiance-pos-apps docs/PASSKEYS.md §4; the owner's answer: on for phones and tablets, off for PCs):
     * may its people unlock it with their fingerprint or face when offline. Turned off, the device drops every unlock at
     * its next sync. In the activity log (device.platform_unlock). Null when there is no such device (or it is unpaired)
     */
    public static function set_unlock(object $db, int $device_id, bool $on, int $by): ?string
    {
        $name = $db->value('SELECT name FROM {rpos_devices} WHERE device_id = :id AND revoked_at IS NULL', ['id' => $device_id]);
        if ($name === null) {
            return null;
        }
        $db->transaction(static function (object $db) use ($device_id, $on, $by, $name): void {
            $db->update('rpos_devices', ['platform_unlock' => $on ? 1 : 0], 'device_id = :id', ['id' => $device_id]);
            \Radiance\Activity::log($db, 'device.platform_unlock', 'rpos_devices', (string) $device_id, (string) $name . ' · ' . ($on ? 'on' : 'off'), null, null, $by);
        });

        return (string) $name;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(object $db, int $now): array
    {
        $rows = $db->select('SELECT d.*, p.first_name, p.last_name,
                (SELECT COUNT(*) FROM {rpos_sync_sale_checks} c WHERE c.device_id = d.device_id AND c.status <> \'ok\') AS mismatches,
                (SELECT COUNT(*) FROM {rpos_sync_sale_checks} c WHERE c.device_id = d.device_id) AS checked
            FROM {rpos_devices} d LEFT JOIN {people} p ON p.person_id = d.paired_by
            ORDER BY d.revoked_at IS NOT NULL, d.device_id DESC');
        $out = [];
        foreach ($rows as $r) {
            $synced = max((string) ($r['last_push_at'] ?? ''), (string) ($r['last_pull_at'] ?? ''));
            $since = $synced !== '' ? $synced : (string) $r['paired_at'];
            $out[] = $r + [
                'paired_by_name' => trim((string) ($r['first_name'] ?? '') . ' ' . (string) ($r['last_name'] ?? '')),
                'synced_at' => $synced === '' ? null : $synced,
                'stale' => $r['revoked_at'] === null && $now - (int) strtotime($since) > self::STALE_DAYS * 86400,
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $rows rows() @return list<array<string, mixed>> what a device is told */
    public static function shared(array $rows): array
    {
        $ints = ['device_id', 'schema', 'paired_by', 'mismatches', 'checked'];

        return array_map(static function (array $r) use ($ints): array {
            // every field, in SHARED's order (a stable shape for the apps)
            $one = [];
            foreach (self::SHARED as $k) {
                $one[$k] = $r[$k] ?? null;
            }
            foreach ($ints as $k) {
                if ($one[$k] !== null) {
                    $one[$k] = (int) $one[$k];
                }
            }
            $one['stale'] = (bool) $one['stale'];
            $one['platform_unlock'] = (int) ($one['platform_unlock'] ?? 0) === 1;

            return $one;
        }, $rows);
    }

    /**
     * The devices' copies of the shop on its disk when they reached the cap: [MB used, MB allowed]; null below it
     * @return array{0: int, 1: int}|null
     */
    public static function copies_full(): ?array
    {
        $folder = \Radiance\Sync\Copy::folder();
        $bytes = \Radiance\Sync\Copy::disk_bytes($folder);

        return $bytes >= \Radiance\Sync\Copy::CAP_BYTES ? [intdiv($bytes, 1048576), intdiv(\Radiance\Sync\Copy::CAP_BYTES, 1048576)] : null;
    }
}

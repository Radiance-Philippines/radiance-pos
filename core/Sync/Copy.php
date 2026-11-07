<?php
namespace Radiance\Sync;

/**
 * A device's copy of the shop, its first download (radiance-pos-apps#6, P2.5; docs/SYNC.md section 5; DESIGN.md §9 and
 * Q1: "everything to sell and everything open, plus the last 90 days").
 *
 * make(): VACUUM INTO a file beside the shop's (one consistent snapshot, the shop never locked for long), then in that
 * file, with its triggers set aside and put back after (so trimming it neither logs nor trips the locks of a completed
 * sale): the server-only rows emptied (Tables::COPY_EMPTY: pairing, phones, sessions, push, the live and chat tables,
 * the time clock, the log itself), the password hashes and the credentials blanked (employees.password and
 * hash_version, Tables::SECRET_CONFIG_KEYS, a browser PC's BIR machine token), the history older than 90 days dropped
 * (sales and their rows, except a sale still suspended; stock moves; the activity log; receivings and their rows: the
 * BIR machines' own rows, the voids and the e-wallets' entries are kept whole), the sync left on with node 0 (the device
 * sets its own), the log's last seq read first (the copy's cursor: the device pulls after it), then VACUUM and gzip. The
 * gzip's sha256 and size go in the manifest. What stays (the owner's answers, 2026-11-08): the plain copy is deleted at
 * once, however make() ends (it is the shop unencrypted), and so is a gzip left half-written; each device's latest gzip
 * stays here for its download; the ones before are MOVED to the shop's backups/device-copies/ ("device-<d>-<copy>.sqlite.gz"),
 * never deleted (the nightly snapshots' window counts only its own pos-*.sqlite and never touches them); a move that
 * fails leaves the old gzip where it was.
 *
 * send(): the copy, from a byte on (Range: bytes=N-, answered 206): a download cut off resumes where it stopped.
 */
final class Copy
{
    public const HISTORY_DAYS = 90;
    /** @var list<string> tables trimmed with their sale */
    public const SALE_ROWS = ['attribute_links', 'customers_points', 'rpos_discount_buyers', 'rpos_sale_coverage', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_reward_points', 'sales_taxes'];
    /** @var list<string> tables trimmed with their receiving */
    public const RECEIVING_ROWS = ['attribute_links', 'receivings_items', 'rpos_order_received', 'rpos_receiving_dr_links'];

    /**
     * The device's copy made: its manifest
     * @param string $folder where the copies live (the shop's own folder, never public)
     * @return array{copy_id: string, bytes: int, sha256: string, cursor: int, schema: int, made_at: string}
     */
    public static function make(object $db, string $folder, int $device_id, int $now): array
    {
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException('the copies folder could not be made');
        }
        $copy_id = bin2hex(random_bytes(12));
        $plain = $folder . '/' . $copy_id . '.sqlite';
        $gz = $folder . '/' . $copy_id . '.sqlite.gz';
        try {
            $db->pdo()->exec("VACUUM INTO '" . str_replace("'", "''", $plain) . "'");
            [$cursor, $schema] = self::trim($plain, date('Y-m-d H:i:s', $now - self::HISTORY_DAYS * 86400));
            self::gzip($plain, $gz . '.part');
            rename($gz . '.part', $gz);
        } finally {
            // the plain copy (the shop unencrypted, a temporary file of this request) is deleted at once, as is a gzip
            // left half-written (owner, 2026-11-08): only a whole gzip is kept
            foreach ([$plain, $plain . '-journal', $plain . '-wal', $plain . '-shm', $gz . '.part'] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
        $manifest = [
            'copy_id' => $copy_id, 'bytes' => (int) filesize($gz), 'sha256' => (string) hash_file('sha256', $gz), 'cursor' => $cursor, 'schema' => $schema,
            'made_at' => date('Y-m-d H:i:s', $now),
        ];
        $before = $db->select('SELECT copy_id, file FROM {rpos_device_copies} WHERE device_id = :d', ['d' => $device_id]);
        $db->transaction(static function (object $db) use ($device_id, $manifest, $gz): void {
            $db->exec('DELETE FROM {rpos_device_copies} WHERE device_id = :d', ['d' => $device_id]);
            $db->exec('INSERT INTO {rpos_device_copies} (copy_id, device_id, made_at, file, bytes, sha256, cursor, schema) VALUES (:id, :d, :at, :f, :b, :h, :c, :s)', [
                'id' => $manifest['copy_id'], 'd' => $device_id, 'at' => $manifest['made_at'], 'f' => basename($gz), 'b' => $manifest['bytes'],
                'h' => $manifest['sha256'], 'c' => $manifest['cursor'], 's' => $manifest['schema'],
            ]);
        });
        // the copies before: the device downloads only its latest; the ones before are kept in the shop's backups/
        // (owner, 2026-11-08: moved, never deleted)
        foreach ($before as $old) {
            $file = $folder . '/' . basename((string) $old['file']);
            if ((string) $old['copy_id'] !== $copy_id && preg_match('/^[0-9a-f]{24}\.sqlite\.gz$/D', basename($file)) === 1 && is_file($file)) {
                self::aside($folder, $device_id, $file);
            }
        }

        return $manifest;
    }

    /** Where a device's older copies are kept: the shop's backups/, beside its nightly snapshots */
    public const BACKUPS = 'device-copies';

    /**
     * A device's older copy moved to the shop's backups/device-copies/ as "device-<d>-<copy>.sqlite.gz" (never deleted);
     * the path it went to, or null when it could not be moved (it then stays where it was)
     */
    public static function aside(string $folder, int $device_id, string $file): ?string
    {
        $dir = dirname($folder) . '/backups/' . self::BACKUPS;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $target = $dir . '/device-' . $device_id . '-' . basename($file);
        if (file_exists($target)) {
            return null;
        }

        return @rename($file, $target) ? $target : null;
    }

    /**
     * The plain copy trimmed in place; [cursor, schema]
     */
    public static function trim(string $file, string $cutoff): array
    {
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA journal_mode = DELETE');
        $tables = array_flip($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN));
        $cursor = isset($tables['rpos_sync_log']) ? (int) $pdo->query('SELECT coalesce(max(seq), 0) FROM rpos_sync_log')->fetchColumn() : 0;
        $schema = isset($tables['rpos_migrations']) ? (int) $pdo->query('SELECT coalesce(max(version), 0) FROM rpos_migrations')->fetchColumn() : 0;
        $triggers = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND sql IS NOT NULL ORDER BY rowid")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $pdo->exec('BEGIN IMMEDIATE');
        foreach (array_keys($triggers) as $name) {
            $pdo->exec('DROP TRIGGER "' . str_replace('"', '""', (string) $name) . '"');
        }
        foreach (Tables::COPY_EMPTY as $table) {
            if (isset($tables[$table])) {
                $pdo->exec('DELETE FROM "' . $table . '"');
            }
        }
        if (isset($tables['employees'])) {
            $pdo->exec("UPDATE employees SET password = '', hash_version = 0");
        }
        if (isset($tables['app_config'])) {
            $in = implode(', ', array_map(static fn (string $k): string => "'" . $k . "'", Tables::SECRET_CONFIG_KEYS));
            $pdo->exec('DELETE FROM app_config WHERE "key" IN (' . $in . ')');
        }
        if (isset($tables['rpos_machines'])) {
            $pdo->exec('UPDATE rpos_machines SET device_token = NULL');
        }
        // the sales older than 90 days (not one still suspended) with their rows
        if (isset($tables['sales'])) {
            $pdo->exec('CREATE TEMP TABLE old_sales (sale_id INTEGER PRIMARY KEY)');
            $pdo->prepare('INSERT INTO old_sales SELECT sale_id FROM sales WHERE sale_time < ? AND sale_status <> 1')->execute([$cutoff]);
            foreach (self::SALE_ROWS as $table) {
                if (isset($tables[$table])) {
                    $pdo->exec('DELETE FROM "' . $table . '" WHERE sale_id IN (SELECT sale_id FROM old_sales)');
                }
            }
            $pdo->exec('DELETE FROM sales WHERE sale_id IN (SELECT sale_id FROM old_sales)');
        }
        if (isset($tables['receivings'])) {
            $pdo->exec('CREATE TEMP TABLE old_receivings (receiving_id INTEGER PRIMARY KEY)');
            $pdo->prepare('INSERT INTO old_receivings SELECT receiving_id FROM receivings WHERE receiving_time < ?')->execute([$cutoff]);
            foreach (self::RECEIVING_ROWS as $table) {
                if (isset($tables[$table])) {
                    $pdo->exec('DELETE FROM "' . $table . '" WHERE receiving_id IN (SELECT receiving_id FROM old_receivings)');
                }
            }
            $pdo->exec('DELETE FROM receivings WHERE receiving_id IN (SELECT receiving_id FROM old_receivings)');
        }
        foreach (['inventory' => 'trans_date', 'rpos_activity' => 'at'] as $table => $column) {
            if (isset($tables[$table])) {
                $pdo->prepare('DELETE FROM "' . $table . '" WHERE "' . $column . '" < ?')->execute([$cutoff]);
            }
        }
        if (isset($tables['rpos_sync_self'])) {
            $pdo->exec('UPDATE rpos_sync_self SET enabled = 1, node = 0 WHERE id = 1');
        }
        foreach ($triggers as $sql) {
            $pdo->exec((string) $sql);
        }
        $pdo->exec('COMMIT');
        $pdo->exec('VACUUM');
        $pdo = null;

        return [$cursor, $schema];
    }

    private static function gzip(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');
        if ($in === false || $out === false) {
            throw new \RuntimeException('the copy could not be packed');
        }
        while (!feof($in)) {
            $chunk = fread($in, 1048576);
            if ($chunk === false) {
                throw new \RuntimeException('the copy could not be read');
            }
            gzwrite($out, $chunk);
        }
        fclose($in);
        gzclose($out);
    }

    /** The copy's file for a device, or null (not its copy, or gone) */
    public static function file(object $db, string $folder, int $device_id, string $copy_id): ?array
    {
        if (preg_match('/^[0-9a-f]{24}$/D', $copy_id) !== 1) {
            return null;
        }
        $row = $db->row('SELECT * FROM {rpos_device_copies} WHERE copy_id = :id AND device_id = :d', ['id' => $copy_id, 'd' => $device_id]);
        if ($row === null) {
            return null;
        }
        $file = $folder . '/' . basename((string) $row['file']);

        return is_file($file) ? $row + ['path' => $file] : null;
    }

    /**
     * Which bytes to send for a Range header: [status, first, last] (200 the whole file; 206 from a byte; 416 past its end)
     * @return array{0: int, 1: int, 2: int}
     */
    public static function range(?string $header, int $size): array
    {
        if ($header === null || trim($header) === '') {
            return [200, 0, $size - 1];
        }
        if (preg_match('/^bytes=(\d{1,15})-(\d{0,15})$/D', trim($header), $m) !== 1) {
            return [200, 0, $size - 1];
        }
        $first = (int) $m[1];
        $last = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($first >= $size || $first > $last) {
            return [416, 0, -1];
        }

        return [206, $first, $last];
    }
}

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
 * request(): what POST sync/copy does (the review of 2026-11-08: a looping app must never fill the shop's disk): this
 * device's latest copy again while it is younger than REUSE and still whole (still_whole: no migration since, the log
 * not pruned past its cursor; no new VACUUM); else a new one, at most one per device in
 * DEVICE_EVERY and SHOP_PER_HOUR in an hour for the shop (429 'wait'), and none while the shop's copies on disk (its
 * copies here and in backups/device-copies) reach CAP_BYTES (507 'copies_full': the device is told, Office > Devices
 * shows the owner; nothing is ever deleted to make room).
 * make() first deletes what a PHP killed mid-copy left behind (a plain copy and its journal, a half-written gzip, older
 * than STALE): the plain one is the shop unencrypted (the owner's ruling); a whole gzip is never touched.
 *
 * send(): the copy, from a byte on (Range: bytes=N-, answered 206): a download cut off resumes where it stopped.
 *
 * Made after the answer (PM, 2026-11-10: the live /test, 14 branches, got a 504 after about 56 s from the host's CDN, so
 * a Windows device could not pair): an app that sends "Prefer: respond-async" gets 202 {copy_id, state "building",
 * retry_after} at once, the copy is made after the answer is sent (build()), and the app asks POST sync/copy again
 * every retry_after seconds: 202 while it is made, then the usual 200 manifest. While it is made, its marker
 * "<copy_id>.building" ({device_id, at}) is in the folder; a copy that fails leaves "<copy_id>.failed" instead, answered
 * once as 500 'copy' (the device row keeps the problem); a marker older than STALE is a build PHP killed, a failure too.
 * No table holds any of it (no migration: a device's schema stays). An app without the header is answered as before.
 */
final class Copy
{
    public const HISTORY_DAYS = 90;
    /** A device's latest copy is answered again while it is younger than this (seconds) */
    public const REUSE = 3 * 3600;
    /** A device makes at most one new copy in this long (seconds) */
    public const DEVICE_EVERY = 600;
    /** A shop makes at most this many new copies in an hour */
    public const SHOP_PER_HOUR = 10;
    /** The most the shop's device copies may take on its disk (sync-copies and backups/device-copies), in bytes */
    public const CAP_BYTES = 1073741824;
    /** A plain copy or a half-written gzip older than this (seconds) is what a killed copy left behind */
    public const STALE = 900;
    /** How long an app waits before it asks again while its copy is made (seconds) */
    public const RETRY_AFTER = 5;
    /**
     * The tables that hold sign-in secrets (tokens, links, signatures, cached Radiance ID hashes, sessions), emptied in
     * any copy of the shop that leaves the server (all of them in Tables::COPY_EMPTY too)
     */
    public const CREDENTIAL_TABLES = [
        'radiance_nonces', 'rpos_clock_devices', 'rpos_device_links', 'rpos_device_sigs', 'rpos_devices', 'rpos_google_challenges',
        'rpos_iam_cache', 'rpos_iam_cache_tries', 'rpos_iam_cache_undo', 'rpos_iam_outbox', 'rpos_person_google', 'rpos_phone_links',
        'rpos_phone_sigs', 'rpos_phones', 'rpos_push_queue', 'sessions',
    ];

    /** The shop's own folder for the devices' copies (outside public_html) */
    public static function folder(): string
    {
        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir()) . '/sync-copies';
    }

    /**
     * POST sync/copy: [200, manifest] (this device's latest copy again, or a new one), [429, 'wait'] or [507,
     * 'copies_full']. $async (the app sent "Prefer: respond-async"): a new copy is not made here but answered [202,
     * pending, copy_id] for build() after the answer; while it is made, [202, pending] again; one that failed, [500,
     * 'copy'] once. Without $async, a copy being made for this device is [429, 'wait'].
     * @return array{0: int, 1: array<string, mixed>|string, 2?: string}
     */
    public static function request(object $db, string $folder, int $device_id, int $now, bool $async = false): array
    {
        $latest = self::latest($db, $folder, $device_id);
        if ($latest !== null && $now - (int) strtotime((string) $latest['made_at']) < self::REUSE && self::still_whole($db, $latest)) {
            return [200, self::manifest($latest)];
        }
        $building = self::building($folder, $device_id, $now);
        if ($building !== null) {
            return $async ? [202, self::pending($building['copy_id'], $building['at'])] : [429, 'wait'];
        }
        if (self::take_failure($folder, $device_id)) {
            return [500, 'copy'];
        }
        $db->exec('DELETE FROM {rpos_device_copy_makes} WHERE at < :old', ['old' => $now - 86400]);
        if ((int) $db->value('SELECT COUNT(*) FROM {rpos_device_copy_makes} WHERE device_id = :d AND at > :since', ['d' => $device_id, 'since' => $now - self::DEVICE_EVERY]) > 0
            || (int) $db->value('SELECT COUNT(*) FROM {rpos_device_copy_makes} WHERE at > :since', ['since' => $now - 3600]) >= self::SHOP_PER_HOUR) {
            return [429, 'wait'];
        }
        if (self::disk_bytes($folder) >= self::CAP_BYTES) {
            return [507, 'copies_full'];
        }
        $db->exec('INSERT INTO {rpos_device_copy_makes} (device_id, at) VALUES (:d, :at)', ['d' => $device_id, 'at' => $now]);
        if (!$async) {
            return [200, self::make($db, $folder, $device_id, $now)];
        }
        $copy_id = bin2hex(random_bytes(12));
        self::marker($folder, $copy_id . '.building', ['device_id' => $device_id, 'at' => $now]);

        return [202, self::pending($copy_id, $now), $copy_id];
    }

    /**
     * The copy request() answered 202 for, made now (after the answer was sent): its manifest. Whatever ends it, its
     * ".building" marker goes; a failure leaves "<copy_id>.failed" for the next ask and is thrown on
     */
    public static function build(object $db, string $folder, int $device_id, string $copy_id, int $now): array
    {
        try {
            return self::make($db, $folder, $device_id, $now, $copy_id);
        } catch (\Throwable $e) {
            self::marker($folder, $copy_id . '.failed', ['device_id' => $device_id, 'at' => $now, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e;
        } finally {
            @unlink($folder . '/' . $copy_id . '.building');
        }
    }

    /** What an app is told while its copy is made */
    private static function pending(string $copy_id, int $since): array
    {
        return ['copy_id' => $copy_id, 'state' => 'building', 'since' => date('Y-m-d H:i:s', $since), 'retry_after' => self::RETRY_AFTER];
    }

    /**
     * This device's copy being made: [copy_id, at], or null. A marker older than STALE is a build PHP killed: it becomes
     * a failure (answered once)
     * @return array{copy_id: string, at: int}|null
     */
    public static function building(string $folder, int $device_id, int $now): ?array
    {
        foreach (glob($folder . '/*.building') ?: [] as $file) {
            $copy_id = basename($file, '.building');
            $mark = self::read_marker($file);
            if (preg_match('/^[0-9a-f]{24}$/D', $copy_id) !== 1 || $mark === null || $mark['device_id'] !== $device_id) {
                continue;
            }
            if ($mark['at'] < $now - self::STALE) {
                self::marker($folder, $copy_id . '.failed', ['device_id' => $device_id, 'at' => $now, 'error' => 'the copy was not finished in ' . intdiv(self::STALE, 60) . ' minutes']);
                @unlink($file);
                continue;
            }

            return ['copy_id' => $copy_id, 'at' => $mark['at']];
        }

        return null;
    }

    /** Whether this device's last copy failed (its ".failed" marker taken: said once) */
    private static function take_failure(string $folder, int $device_id): bool
    {
        $failed = false;
        foreach (glob($folder . '/*.failed') ?: [] as $file) {
            $mark = self::read_marker($file);
            if ($mark !== null && $mark['device_id'] === $device_id && @unlink($file)) {
                $failed = true;
            }
        }

        return $failed;
    }

    /** A marker written whole (a temporary name, then renamed) */
    private static function marker(string $folder, string $name, array $data): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException('the copies folder could not be made');
        }
        $tmp = $folder . '/' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, (string) json_encode($data)) === false || !rename($tmp, $folder . '/' . $name)) {
            @unlink($tmp);
            throw new \RuntimeException('the copy\'s marker could not be written');
        }
    }

    /** @return array{device_id: int, at: int}|null */
    private static function read_marker(string $file): ?array
    {
        $mark = json_decode((string) @file_get_contents($file), true);

        return is_array($mark) && is_int($mark['device_id'] ?? null) && is_int($mark['at'] ?? null) ? ['device_id' => $mark['device_id'], 'at' => $mark['at']] : null;
    }

    /**
     * Whether a recent copy still serves its device (PM, 2026-11-10, after a 410 too_old: an older copy than it needs was
     * answered again): no migration since it was made (a pull of a table newer than it would be refused again) and the
     * log not pruned past its cursor (its pull would be too_old again); else a new one is made
     */
    public static function still_whole(object $db, array $copy): bool
    {
        return (int) $copy['schema'] >= self::server_schema($db) && !Pull::too_old($db, (int) $copy['cursor']);
    }

    /** The shop's own schema: its last migration, read as trim() reads a copy's */
    public static function server_schema(object $db): int
    {
        $pdo = $db->pdo();
        if ($pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_migrations'")->fetchColumn() == 0) {
            return 0;
        }

        return (int) $pdo->query('SELECT coalesce(max(version), 0) FROM rpos_migrations')->fetchColumn();
    }

    /** What the shop's device copies take on its disk: the latest ones here and the older ones in backups/device-copies */
    public static function disk_bytes(string $folder): int
    {
        $bytes = 0;
        foreach (array_merge(glob($folder . '/*.sqlite.gz') ?: [], glob(dirname($folder) . '/backups/' . self::BACKUPS . '/*.sqlite.gz') ?: []) as $file) {
            $bytes += (int) @filesize($file);
        }

        return $bytes;
    }

    /** Whether the shop's device copies reached the cap (Office > Devices tells the owner) */
    public static function full(string $folder): bool
    {
        return self::disk_bytes($folder) >= self::CAP_BYTES;
    }

    /** This device's latest copy, its row and path, when its file is there; else null */
    public static function latest(object $db, string $folder, int $device_id): ?array
    {
        $row = $db->row('SELECT * FROM {rpos_device_copies} WHERE device_id = :d ORDER BY made_at DESC LIMIT 1', ['d' => $device_id]);
        if ($row === null) {
            return null;
        }
        $file = $folder . '/' . basename((string) $row['file']);

        return is_file($file) ? $row + ['path' => $file] : null;
    }

    /** A copy's manifest from its row */
    private static function manifest(array $row): array
    {
        return [
            'copy_id' => (string) $row['copy_id'], 'bytes' => (int) $row['bytes'], 'sha256' => (string) $row['sha256'], 'cursor' => (int) $row['cursor'],
            'schema' => (int) $row['schema'], 'made_at' => (string) $row['made_at'],
        ];
    }

    /**
     * What a copy killed mid-way left in the folder: a plain copy (and its journal) or a half-written gzip older than
     * STALE, deleted (the plain one is the shop unencrypted: the owner's ruling); a whole gzip is never touched. How many
     */
    public static function clean_leftovers(string $folder, int $now): int
    {
        $n = 0;
        foreach (glob($folder . '/*') ?: [] as $file) {
            $name = basename($file);
            if (preg_match('/^[0-9a-f]{24}\.sqlite(-journal|-wal|-shm)?$/D', $name) !== 1 && preg_match('/^[0-9a-f]{24}\.sqlite\.gz\.part$/D', $name) !== 1) {
                continue;
            }
            if (is_file($file) && (int) @filemtime($file) < $now - self::STALE && @unlink($file)) {
                $n++;
            }
        }

        return $n;
    }
    /** @var list<string> tables trimmed with their sale */
    public const SALE_ROWS = ['attribute_links', 'customers_points', 'rpos_discount_buyers', 'rpos_sale_coverage', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_reward_points', 'sales_taxes'];
    /** @var list<string> tables trimmed with their receiving */
    public const RECEIVING_ROWS = ['attribute_links', 'receivings_items', 'rpos_order_received', 'rpos_receiving_dr_links'];

    /**
     * The device's copy made: its manifest
     * @param string $folder where the copies live (the shop's own folder, never public)
     * @param string|null $copy_id the one request() answered 202 with; else a new one
     * @return array{copy_id: string, bytes: int, sha256: string, cursor: int, schema: int, made_at: string}
     */
    public static function make(object $db, string $folder, int $device_id, int $now, ?string $copy_id = null): array
    {
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException('the copies folder could not be made');
        }
        self::clean_leftovers($folder, $now);
        $copy_id ??= bin2hex(random_bytes(12));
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
     * The settings' "Back up the shop's data" download (Config::backup_db), a VACUUM INTO copy, without its sign-in
     * secrets (Aikido: the whole file, password hashes and sealed settings, to anyone with Settings): what
     * credentials_out() takes, its triggers set aside meanwhile. The shop's restorable backups are the nightly
     * snapshots on the server, never this file.
     */
    public static function backup_copy(string $file, string $prefix): void
    {
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA journal_mode = DELETE');
        $tables = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            if (str_starts_with((string) $name, $prefix)) {
                $tables[substr((string) $name, strlen($prefix))] = true;
            }
        }
        $triggers = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND sql IS NOT NULL ORDER BY rowid")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $pdo->exec('BEGIN IMMEDIATE');
        foreach (array_keys($triggers) as $name) {
            $pdo->exec('DROP TRIGGER "' . str_replace('"', '""', (string) $name) . '"');
        }
        self::credentials_out($pdo, $tables, $prefix);
        foreach ($triggers as $sql) {
            $pdo->exec((string) $sql);
        }
        $pdo->exec('COMMIT');
        $pdo->exec('VACUUM');
    }

    /**
     * In a copy of the shop (its triggers set aside): the password hashes and the credentials blanked (employees.password
     * and hash_version, Tables::SECRET_CONFIG_KEYS, a browser PC's BIR machine token) and CREDENTIAL_TABLES emptied
     * @param array<string, mixed> $tables the copy's tables (without $prefix) as keys
     */
    private static function credentials_out(\PDO $pdo, array $tables, string $prefix): void
    {
        $name = static fn (string $table): string => '"' . $prefix . $table . '"';
        foreach (self::CREDENTIAL_TABLES as $table) {
            if (isset($tables[$table])) {
                $pdo->exec('DELETE FROM ' . $name($table));
            }
        }
        if (isset($tables['employees'])) {
            $pdo->exec('UPDATE ' . $name('employees') . " SET password = '', hash_version = 0");
        }
        if (isset($tables['app_config'])) {
            $in = implode(', ', array_map(static fn (string $k): string => "'" . $k . "'", Tables::SECRET_CONFIG_KEYS));
            $pdo->exec('DELETE FROM ' . $name('app_config') . ' WHERE "key" IN (' . $in . ')');
        }
        if (isset($tables['rpos_machines'])) {
            $pdo->exec('UPDATE ' . $name('rpos_machines') . ' SET device_token = NULL');
        }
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
        self::credentials_out($pdo, $tables, '');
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

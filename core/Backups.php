<?php
namespace Radiance;

/**
 * A shop's nightly backups, listed for admin.radianceph.com (owner, 2026-10-25: "allow backup here", Backup = "Daily
 * automatic + list": show and manage the nightly backups, no on-demand button; #98).
 *
 * tools/snapshot.php makes them as it always has (deploy/snapshot-all.sh, nightly: tenants/<slug>/backups/
 * pos-YYYYMMDD-HHMMSS.sqlite, integrity checked, the newest --keep 14 kept: the rolling window) and then writes this
 * list into run/backups/ on the host; tools/backups.php writes it again between nights (the admin's cron), never
 * making or removing a file. The admin only reads the list, and may ask to KEEP a backup beyond the rolling window
 * (run/backups/keep/<slug>.json, which tools/snapshot.php honours before it lets the window drop the oldest). A kept
 * backup also gets a second name in backups/kept/ (hold(): a hard link, no second copy on the disk), so a nightly run
 * that does not know the keep list (the paying shops' line runs an older tools/snapshot.php; owner, 2026-10-25: the
 * admin's tools run from the demo line, "b") never takes its last copy. Nothing here deletes a backup (owner: never
 * delete database files): rolled_off() only says which files the window drops, and hold() takes off only a second
 * name, or, for a backup the admin stopped keeping, the held copy once a night has passed since (as the admin says:
 * "Leaves tonight").
 *
 * The files (each written whole, 0600, in run/backups 0700):
 * - run/backups/<slug>.json: {"slug", "at", "retention": {"keep": 14, "schedule": "18:00 UTC"}, "last_run": {"at",
 *   "ok", "file", "message"} | null, "backups": [{"file", "at", "bytes", "check": {"result": "ok" | what is wrong,
 *   "kind": "integrity_check" | "quick_check", "at", "ms"}, "kept": bool, "kept_by", "kept_at", "rolling": bool,
 *   "next_to_go": bool}], newest first};
 * - run/backups/index.json: {"at", "shops": [{"slug", "count", "kept", "newest_at", "newest_bytes", "newest_check",
 *   "last_run_ok", "at"}]};
 * - run/backups/keep/<slug>.json (written by the admin): {"slug", "keep": {"<file>": {"by", "at"}}, "by", "at"}.
 * - run/backups/keep/<slug>.lock: the shop's keep lock (flock, exclusive): roll_off() and hold() take it, and a writer
 *   of the keep list takes it too, so a backup is never removed between its keeping and its holding.
 */
final class Backups
{
    /** The rolling window: the newest copies tools/snapshot.php keeps (deploy/snapshot-all.sh passes --keep 14) */
    public const KEEP = 14;

    /** deploy/snapshot-all.sh's Hostinger cron (DECISIONS.md "SQLite": 18:00 UTC = 02:00 Manila) */
    public const SCHEDULE = '18:00 UTC';

    /** A backup's name, as tools/snapshot.php writes it */
    public const NAME = '/^pos-\d{8}-\d{6}\.sqlite$/D';

    /** A shop's address (tenants/<slug>) */
    public const SLUG = '/^[a-z0-9_-]+$/D';

    /**
     * The backups in a shop's folder, newest first (by name: the time they were made)
     * @return list<string>
     */
    public static function files(string $tenant_dir): array
    {
        $names = [];
        foreach (glob($tenant_dir . '/backups/pos-*.sqlite') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::NAME, $name) === 1 && is_file($path)) {
                $names[] = $name;
            }
        }
        rsort($names, SORT_STRING);

        return $names;
    }

    /** The folder in backups/ that holds the kept backups' second names (hold()) */
    public const HELD = 'kept';

    /**
     * The backups held in backups/kept/ (hold()), newest first
     * @return list<string>
     */
    public static function held(string $tenant_dir): array
    {
        $names = [];
        foreach (glob($tenant_dir . '/backups/' . self::HELD . '/pos-*.sqlite') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::NAME, $name) === 1 && is_file($path)) {
                $names[] = $name;
            }
        }
        rsort($names, SORT_STRING);

        return $names;
    }

    /**
     * Each kept backup given its second name in backups/kept/ (a hard link; a copy where the disk cannot link), and the
     * second name taken off a backup no longer kept: at once while the backup itself is still in backups/ (the same
     * file, nothing lost), else (the held name is its last copy) only once a nightly backup was made after the admin
     * stopped keeping it.
     * @return array{held: list<string>, released: list<string>}
     */
    public static function hold(string $home, string $slug): array
    {
        $out = ['held' => [], 'released' => []];
        if (preg_match(self::SLUG, $slug) !== 1) {
            return $out;
        }

        return self::locked($home, $slug, fn (): array => self::hold_now($home, $slug, $out));
    }

    /**
     * The rolling window's files removed, each only after the keep list is read again under the shop's keep lock (Aikido:
     * a backup kept by the admin after the window was worked out was removed all the same). Returns the files removed.
     * @param list<string> $dropped what rolled_off() said
     * @return list<string>
     */
    public static function roll_off(string $home, string $slug, array $dropped): array
    {
        if (preg_match(self::SLUG, $slug) !== 1) {
            return [];
        }

        return self::locked($home, $slug, static function () use ($home, $slug, $dropped): array {
            $removed = [];
            $kept = self::kept($home, $slug);
            foreach ($dropped as $file) {
                $path = $home . '/tenants/' . $slug . '/backups/' . $file;
                if (preg_match(self::NAME, $file) === 1 && !isset($kept[$file]) && is_file($path) && @unlink($path)) {
                    $removed[] = $file;
                }
            }

            return $removed;
        });
    }

    /** $work run holding the shop's keep lock (run/backups/keep/<slug>.lock; without the folder, as it is) */
    private static function locked(string $home, string $slug, \Closure $work): array
    {
        $lock = is_dir($home . '/run/backups/keep') ? @fopen($home . '/run/backups/keep/' . $slug . '.lock', 'c') : false;
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            return $work();
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @param array{held: list<string>, released: list<string>} $out */
    private static function hold_now(string $home, string $slug, array $out): array
    {
        $dir = $home . '/tenants/' . $slug . '/backups';
        $kept = self::kept($home, $slug);
        if ($kept !== [] && !is_dir($dir . '/' . self::HELD) && !@mkdir($dir . '/' . self::HELD, 0700) && !is_dir($dir . '/' . self::HELD)) {
            throw new \RuntimeException('could not make backups/' . self::HELD);
        }
        foreach (array_keys($kept) as $file) {
            $held = $dir . '/' . self::HELD . '/' . $file;
            if (is_file($held) || !is_file($dir . '/' . $file)) {
                continue;
            }
            if (!@link($dir . '/' . $file, $held) && !self::copy($dir . '/' . $file, $held)) {
                throw new \RuntimeException('could not hold ' . $file);
            }
            $out['held'][] = $file;
        }
        $keep_file = $home . '/run/backups/keep/' . $slug . '.json';
        $unkept_at = is_file($keep_file) ? (int) filemtime($keep_file) : 0;
        $tops = self::files($home . '/tenants/' . $slug);
        $newest = $tops !== [] ? (int) @filemtime($dir . '/' . $tops[0]) : 0;
        foreach (self::held($home . '/tenants/' . $slug) as $file) {
            if (isset($kept[$file])) {
                continue;
            }
            $held = $dir . '/' . self::HELD . '/' . $file;
            $same = is_file($dir . '/' . $file) && @fileinode($dir . '/' . $file) === @fileinode($held);
            // a separate copy (the disk could not link) is the same backup too when its size matches
            $same = $same || (is_file($dir . '/' . $file) && @filesize($dir . '/' . $file) === @filesize($held));
            if (($same || ($newest > $unkept_at && $unkept_at > 0)) && @unlink($held)) {
                $out['released'][] = $file;
            }
        }

        return $out;
    }

    /**
     * The backups the admin asked to keep beyond the rolling window (run/backups/keep/<slug>.json): file => who, when.
     * A missing or broken file keeps nothing; a name that is not a backup's is ignored.
     * @return array<string, array{by: ?string, at: ?string}>
     */
    public static function kept(string $home, string $slug): array
    {
        if (preg_match(self::SLUG, $slug) !== 1) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($home . '/run/backups/keep/' . $slug . '.json'), true);
        $out = [];
        foreach (is_array($data['keep'] ?? null) ? $data['keep'] : [] as $file => $who) {
            if (is_string($file) && preg_match(self::NAME, $file) === 1) {
                $who = is_array($who) ? $who : [];
                $out[$file] = ['by' => is_string($who['by'] ?? null) ? $who['by'] : null, 'at' => is_string($who['at'] ?? null) ? $who['at'] : null];
            }
        }

        return $out;
    }

    /**
     * The files the rolling window drops: the ones not kept, past the newest $keep of the ones not kept. A kept backup
     * is never among them, and the window itself is the same as before (the newest $keep of the rolling copies).
     * @param list<string> $files newest first
     * @param array<string, mixed> $kept file => anything
     * @return list<string>
     */
    public static function rolled_off(array $files, array $kept, int $keep): array
    {
        $rolling = array_values(array_filter($files, static fn (string $f): bool => !isset($kept[$f])));

        return array_slice($rolling, max(1, $keep));
    }

    /**
     * PRAGMA quick_check of a copy, opened read-only (nothing is written next to it)
     * @return array{result: string, kind: string, at: string, ms: int}
     */
    public static function check(string $path): array
    {
        $start = hrtime(true);
        try {
            $db = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA busy_timeout = 2000');
            $lines = $db->query('PRAGMA quick_check')->fetchAll(\PDO::FETCH_COLUMN);
            $db = null;
            $result = $lines === ['ok'] ? 'ok' : mb_substr(implode('; ', array_map('strval', $lines)), 0, 300);
        } catch (\Throwable $e) {
            $result = 'could not be read: ' . mb_substr($e->getMessage(), 0, 200);
        }

        return ['result' => $result, 'kind' => 'quick_check', 'at' => gmdate('c'), 'ms' => (int) round((hrtime(true) - $start) / 1e6)];
    }

    /**
     * What the admin shows for a shop: every backup with its time, size, check and whether it is kept or rolling.
     * A check already made of the same file (same name, size and time, in $previous or $fresh) is reused; any other
     * file is checked now.
     * @param array<string, mixed>|null $previous the shop's list as last written (run/backups/<slug>.json)
     * @param array<string, array<string, mixed>> $fresh file => a check just made (tools/snapshot.php's own)
     * @param array<string, mixed>|null $last_run how the last nightly run went; null keeps $previous's
     * @return array<string, mixed>
     */
    public static function listing(string $home, string $slug, int $keep, ?array $previous = null, array $fresh = [], ?array $last_run = null): array
    {
        $dir = $home . '/tenants/' . $slug;
        $kept = self::kept($home, $slug);
        $known = [];
        foreach (is_array($previous['backups'] ?? null) ? $previous['backups'] : [] as $b) {
            if (is_array($b) && is_string($b['file'] ?? null) && is_array($b['check'] ?? null)) {
                $known[$b['file']] = $b;
            }
        }
        $tops = self::files($dir);
        $held = self::held($dir);
        // a held backup whose name in backups/ the window already took is listed from backups/kept/
        $files = array_values(array_unique(array_merge($tops, $held)));
        rsort($files, SORT_STRING);
        $rolling = array_values(array_filter($tops, static fn (string $f): bool => !isset($kept[$f])));
        $window = array_slice($rolling, 0, max(1, $keep));
        // the oldest copy in a full window is the one the next night's backup pushes out
        $next = count($window) >= max(1, $keep) ? end($window) : null;
        $backups = [];
        foreach ($files as $file) {
            $path = in_array($file, $tops, true) ? $dir . '/backups/' . $file : $dir . '/backups/' . self::HELD . '/' . $file;
            $bytes = (int) @filesize($path);
            $at = gmdate('c', (int) @filemtime($path));
            $check = $fresh[$file] ?? null;
            if ($check === null && isset($known[$file]) && (int) ($known[$file]['bytes'] ?? -1) === $bytes && ($known[$file]['at'] ?? null) === $at) {
                $check = $known[$file]['check'];
            }
            $check ??= self::check($path);
            $backups[] = [
                'file' => $file,
                'at' => $at,
                'bytes' => $bytes,
                'check' => $check,
                'kept' => isset($kept[$file]),
                'kept_by' => $kept[$file]['by'] ?? null,
                'kept_at' => $kept[$file]['at'] ?? null,
                'rolling' => in_array($file, $window, true),
                'next_to_go' => $file === $next,
                'held' => in_array($file, $held, true),
            ];
        }

        return [
            'slug' => $slug,
            'at' => gmdate('c'),
            'retention' => ['keep' => max(1, $keep), 'schedule' => self::SCHEDULE],
            'last_run' => $last_run ?? (is_array($previous['last_run'] ?? null) ? $previous['last_run'] : null),
            'backups' => $backups,
        ];
    }

    /** The shop's list as last written, or null */
    public static function read(string $home, string $slug): ?array
    {
        if (preg_match(self::SLUG, $slug) !== 1) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($home . '/run/backups/' . $slug . '.json'), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Write a shop's list and its line in index.json (the shops no longer in tenants/ leave the index). The index is
     * updated under a lock: tools/snapshot.php (nightly) and tools/backups.php (the admin's cron) may meet.
     * @param array<string, mixed> $listing listing()
     */
    public static function write(string $home, array $listing): void
    {
        $dir = $home . '/run/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('could not make run/backups');
        }
        self::put($dir . '/' . $listing['slug'] . '.json', (string) json_encode($listing, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $lock = fopen($dir . '/.index.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $index = json_decode((string) @file_get_contents($dir . '/index.json'), true);
            $lines = [];
            foreach (is_array($index['shops'] ?? null) ? $index['shops'] : [] as $line) {
                if (is_array($line) && is_string($line['slug'] ?? null) && is_file($home . '/tenants/' . $line['slug'] . '/pos.sqlite')) {
                    $lines[$line['slug']] = $line;
                }
            }
            $lines[$listing['slug']] = self::line($listing);
            ksort($lines);
            self::put($dir . '/index.json', (string) json_encode(['at' => gmdate('c'), 'shops' => array_values($lines)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * A shop's line in index.json
     * @param array<string, mixed> $listing
     * @return array<string, mixed>
     */
    public static function line(array $listing): array
    {
        $newest = $listing['backups'][0] ?? null;

        return [
            'slug' => $listing['slug'],
            'count' => count($listing['backups']),
            'kept' => count(array_filter($listing['backups'], static fn (array $b): bool => $b['kept'])),
            'newest_at' => $newest['at'] ?? null,
            'newest_bytes' => $newest['bytes'] ?? null,
            'newest_check' => $newest['check']['result'] ?? null,
            'bad' => count(array_filter($listing['backups'], static fn (array $b): bool => ($b['check']['result'] ?? '') !== 'ok')),
            'last_run_ok' => is_array($listing['last_run'] ?? null) ? (bool) ($listing['last_run']['ok'] ?? false) : null,
            'at' => $listing['at'],
        ];
    }

    /** A whole copy of a backup, for this account only (where the disk cannot make a second name) */
    private static function copy(string $from, string $to): bool
    {
        $tmp = $to . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($from, $tmp) || !@chmod($tmp, 0600) || !@rename($tmp, $to)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** Write a file whole (a reader never sees half of it), for this account only */
    private static function put(string $file, string $body): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $body) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('could not write ' . basename($file));
        }
    }
}

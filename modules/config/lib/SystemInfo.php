<?php
namespace RposConfig;

/**
 * Settings > Setup & Conf > System Info (RadOSPOS views/configs/system_info.php, register C-068), for a radiance-pos
 * shop: the versions, the PHP extensions radiance-pos uses, the browser / server lines, the shop's SQLite file, and
 * the shop's own folders and files checked against the permissions that fit the host. Labels only, never a full path,
 * never a setting's value.
 *
 * The permission rules (Hostinger, RadOSPOS d909607, deploy/tenant.sh, tools/snapshot.php):
 *   uploads            755: the web server shows the logo from it (sign-in, receipts), nobody else may write
 *   uploads/item_pics  750 (755 passes): nobody else may write; radiance-pos sends the pictures itself (items/pic)
 *   logs               750: not group-writable, no access for others
 *   backups, sessions, cache   700: only the shop (nightly snapshots, sign-ins, the cache)
 *   pos.sqlite, .env   600: no access for others (as RadOSPOS's rule for import_customers.csv)
 * Each failure says which permission to set; a missing one says it is missing.
 */
final class SystemInfo
{
    /** The extensions radiance-pos calls (RadOSPOS listed GD, BC Math, INTL, OpenSSL, MBString, Curl; radiance-pos has no bcmath call) */
    public const EXTENSIONS = ['GD' => 'gd', 'INTL' => 'intl', 'OpenSSL' => 'openssl', 'MBString' => 'mbstring', 'Curl' => 'curl', 'PDO SQLite' => 'pdo_sqlite', 'Fileinfo' => 'fileinfo', 'Ctype' => 'ctype'];

    /** rule => [mode test, advice key] */
    private const RULES = [
        'web' => 'rpos_sysinfo_advice_uploads',
        'no_write' => 'rpos_sysinfo_advice_item_pics',
        'logs' => 'rpos_sysinfo_advice_logs',
        'private' => 'rpos_sysinfo_advice_private',
        'file' => 'rpos_sysinfo_advice_file',
    ];

    /** system_info.php get_browser_name() */
    public static function browser(string $agent): string
    {
        if (strpos($agent, 'Opera') || strpos($agent, 'OPR/')) {
            return 'Opera';
        } elseif (strpos($agent, 'Edge')) {
            return 'Edge';
        } elseif (strpos($agent, 'Chrome')) {
            return 'Chrome';
        } elseif (strpos($agent, 'Safari')) {
            return 'Safari';
        } elseif (strpos($agent, 'Firefox')) {
            return 'Firefox';
        } elseif (strpos($agent, 'MSIE') || strpos($agent, 'Trident/7')) {
            return 'Internet Explorer';
        }

        return 'Other';
    }

    /** Whether $mode (the permission bits) is safe under $rule */
    public static function safe(string $rule, int $mode): bool
    {
        return match ($rule) {
            'web' => ($mode & 0022) === 0 && ($mode & 0005) === 0005,
            'no_write' => ($mode & 0022) === 0,
            'logs' => ($mode & 0027) === 0,
            'private' => ($mode & 0077) === 0,
            'file' => ($mode & 0007) === 0,
        };
    }

    /**
     * The shop's folders and files: [label, path, need (writable|readable), rule]
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function places(string $tenant_dir, string $uploads_dir, string $item_pics_dir, ?string $database_file): array
    {
        $places = [
            ['uploads', $uploads_dir, 'writable', 'web'],
            ['uploads/item_pics', $item_pics_dir, 'writable', 'no_write'],
            ['logs', $tenant_dir . '/logs', 'writable', 'logs'],
            ['backups', $tenant_dir . '/backups', 'writable', 'private'],
            ['sessions', $tenant_dir . '/sessions', 'writable', 'private'],
            ['cache', $tenant_dir . '/cache', 'writable', 'private'],
        ];
        if ($database_file !== null) {
            $places[] = [basename($database_file), $database_file, 'writable', 'file'];
        }
        $places[] = ['.env', $tenant_dir . '/.env', 'readable', 'file'];

        return $places;
    }

    /**
     * RadOSPOS's checks: each place's mode (null = missing), writable / readable, the security check, and the problem
     * (advice key, or "missing") when it fails
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $places
     * @return list<array{label: string, mode: ?int, need: string, ok: bool, secure: bool, problem: ?string}>
     */
    public static function checks(array $places): array
    {
        $checks = [];
        foreach ($places as [$label, $path, $need, $rule]) {
            clearstatcache(true, $path);
            $mode = file_exists($path) ? fileperms($path) & 0777 : null;
            $ok = $need === 'writable' ? is_writable($path) : is_readable($path);
            $secure = $mode !== null && self::safe($rule, $mode);
            $checks[] = [
                'label' => $label,
                'mode' => $mode,
                'need' => $need,
                'ok' => $ok,
                'secure' => $secure,
                'problem' => $secure ? null : ($mode === null ? 'rpos_sysinfo_is_missing' : self::RULES[$rule]),
            ];
        }

        return $checks;
    }

    /**
     * The shop's SQLite file: version, file name, size (and its -wal), the connection's settings against DECISIONS.md
     * (journal_mode WAL, synchronous FULL, foreign_keys ON, busy_timeout 5000)
     * @param object $db modules/db Db
     */
    public static function database(object $db): array
    {
        $pdo = $db->pdo();
        $value = static fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();
        $file = null;
        foreach ($pdo->query('PRAGMA database_list')->fetchAll() as $row) {
            if (($row['name'] ?? '') === 'main' && ($row['file'] ?? '') !== '') {
                $file = (string) $row['file'];
            }
        }
        $synchronous = ['0' => 'OFF', '1' => 'NORMAL', '2' => 'FULL', '3' => 'EXTRA'][$value('PRAGMA synchronous')] ?? '?';
        $settings = [
            'journal_mode' => strtoupper($value('PRAGMA journal_mode')),
            'synchronous' => $synchronous,
            'foreign_keys' => $value('PRAGMA foreign_keys') === '1' ? 'ON' : 'OFF',
            'busy_timeout' => $value('PRAGMA busy_timeout'),
        ];

        return [
            'version' => $value('SELECT sqlite_version()'),
            'file' => $file,
            'size' => $file !== null && is_file($file) ? (int) filesize($file) : null,
            'wal_size' => $file !== null && is_file($file . '-wal') ? (int) filesize($file . '-wal') : null,
            'settings' => $settings,
            'settings_ok' => $settings === ['journal_mode' => 'WAL', 'synchronous' => 'FULL', 'foreign_keys' => 'ON', 'busy_timeout' => '5000'],
        ];
    }

    /**
     * PRAGMA quick_check(1): "ok", or the first problem found, and how long it took (it reads the whole file, so the
     * page asks for it after it has shown: config/system_quick_check)
     * @param object $db modules/db Db
     * @return array{result: string, ms: int}
     */
    public static function quick_check(object $db): array
    {
        $started = hrtime(true);
        $result = (string) $db->pdo()->query('PRAGMA quick_check(1)')->fetchColumn();

        return ['result' => $result, 'ms' => (int) round((hrtime(true) - $started) / 1e6)];
    }

    /** 1536 -> "1.5 KB", 47_400_000 -> "45.2 MB" */
    public static function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : number_format($value, 1)) . ' ' . $units[$unit];
    }

    /** radiance-pos's own version and, on a deployed release, the build (public/build.txt: "<sha> <time>") */
    public static function build(string $public_dir): ?string
    {
        $file = $public_dir . '/build.txt';
        if (!is_file($file)) {
            return null;
        }
        $line = trim((string) strtok((string) file_get_contents($file, false, null, 0, 200), "\n"));

        return $line === '' ? null : $line;
    }
}

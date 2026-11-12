#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shop-status.php: run/status/<slug>.json for shops that already exist (#343; core/ShopStatus). POS v3 writes it
 * itself at every pairing and unpairing; this writes it once for the shops that had devices before that, and again
 * whenever one is wanted. admin.radianceph.com's Features page reads it (radianceph#74) and switches no feature off for a
 * shop with a paired device (owner, 2026-11-12: "huwag munang mag-off sa may device").
 *
 *   php tools/shop-status.php <slug> [<slug> ...]   those shops
 *   php tools/shop-status.php --all                 every shop (tenants/<slug>/pos.sqlite)
 *
 * RPOS_HOME (default ~/radiance-pos): where tenants/ and run/ are. Each shop's count is read while its write lock is
 * held (BEGIN IMMEDIATE, nothing written to the shop file), so a pairing at the same moment leaves its own count last.
 * A shop file without the sync's tables (before migrations/0041) has 0 paired devices. One line per shop:
 * "<slug>: <n> paired device(s)". Exit 0 every file written, 1 one was not, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once dirname(__DIR__) . '/core/autoload.php';

/** The count read and the file written for one shop: [paired devices, the file] */
function rpos_status_shop(string $home, string $slug, int $now): array
{
    $file = $home . '/tenants/' . $slug . '/pos.sqlite';
    if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1 || !is_file($file)) {
        throw new RuntimeException('no shop file tenants/' . $slug . '/pos.sqlite');
    }
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $paired = \Radiance\Sync\Devices::paired($pdo, '');
        $written = \Radiance\ShopStatus::write($home, $slug, $paired, $now);
    } finally {
        $pdo->exec('COMMIT');
    }

    return [$paired, $written];
}

/** @return int the exit code */
function rpos_status_main(array $argv): int
{
    $home = rtrim((string) (getenv('RPOS_HOME') ?: (getenv('HOME') . '/radiance-pos')), '/');
    $slugs = array_slice($argv, 1);
    if ($slugs === ['--all']) {
        $slugs = array_map(static fn (string $f): string => basename(dirname($f)), glob($home . '/tenants/*/pos.sqlite') ?: []);
    } elseif ($slugs === [] || in_array('--all', $slugs, true)) {
        fwrite(STDERR, "usage: php tools/shop-status.php <slug> [<slug> ...] | --all\n");

        return 2;
    }
    $failed = 0;
    foreach ($slugs as $slug) {
        try {
            [$paired] = rpos_status_shop($home, $slug, time());
            echo $slug, ': ', $paired, ' paired device', $paired === 1 ? '' : 's', "\n";
        } catch (Throwable $e) {
            fwrite(STDERR, $slug . ': not written: ' . $e->getMessage() . "\n");
            $failed++;
        }
    }

    return $failed === 0 ? 0 : 1;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_status_main($_SERVER['argv']));
}

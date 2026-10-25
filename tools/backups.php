#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/backups.php: every shop's list of nightly backups for admin.radianceph.com (POS v3 > the shop > Backups; owner,
 * 2026-10-25: Backup = "Daily automatic + list", #98), written again between nights: run/backups/<slug>.json and
 * index.json (core/Backups). tools/snapshot.php writes the same list after each nightly backup; this tool only lists,
 * so a shop's list is there before its first night and shows a backup the admin keeps within a minute. It never makes
 * or removes a backup: it gives a kept one its second name in backups/kept/ (core/Backups::hold), so the nightly run
 * of the paying shops' line, which does not read the keep list, never takes its last copy.
 *
 *   php tools/backups.php --all [--stale <seconds>]   every shop whose list is older than <seconds>, or whose backups or
 *                                                    keep list (run/backups/keep/<slug>.json) changed since
 *   php tools/backups.php --shop <slug>              one shop; prints its index line (JSON)
 * RPOS_HOME (default ~/radiance-pos): where tenants/ and run/ are. Exit 0 done, 1 an error.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/Backups.php';

use Radiance\Backups;

/** Write one shop's list again; its index line */
function rpos_backups_shop(string $home, string $slug): array
{
    Backups::hold($home, $slug);
    $previous = Backups::read($home, $slug);
    $keep = (int) ($previous['retention']['keep'] ?? Backups::KEEP);
    $listing = Backups::listing($home, $slug, $keep > 0 ? $keep : Backups::KEEP, $previous);
    Backups::write($home, $listing);

    return Backups::line($listing);
}

/** Whether a shop's list is older than $stale seconds, or than its backups folder or keep list */
function rpos_backups_stale(string $home, string $slug, int $stale): bool
{
    $list = $home . '/run/backups/' . $slug . '.json';
    if (!is_file($list)) {
        return true;
    }
    $at = (int) filemtime($list);
    clearstatcache();
    foreach ([$home . '/tenants/' . $slug . '/backups', $home . '/run/backups/keep/' . $slug . '.json'] as $source) {
        if (file_exists($source) && (int) filemtime($source) > $at) {
            return true;
        }
    }

    return $stale <= 0 || $at <= time() - $stale;
}

function rpos_backups_main(array $argv): int
{
    $home = getenv('RPOS_HOME') ?: (getenv('HOME') ?: '') . '/radiance-pos';
    $arg = static function (string $name) use ($argv): ?string {
        $i = array_search($name, $argv, true);

        return $i !== false && isset($argv[$i + 1]) ? (string) $argv[$i + 1] : null;
    };
    $slug = $arg('--shop');
    if ($slug !== null) {
        if (preg_match(Backups::SLUG, $slug) !== 1 || !is_file($home . '/tenants/' . $slug . '/pos.sqlite')) {
            fwrite(STDERR, "backups: no shop $slug\n");

            return 1;
        }
        echo json_encode(rpos_backups_shop($home, $slug), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

        return 0;
    }
    if (!in_array('--all', $argv, true)) {
        fwrite(STDERR, "usage: php tools/backups.php --all [--stale <seconds>] | --shop <slug>\n");

        return 1;
    }
    $stale = (int) ($arg('--stale') ?? 0);
    $failed = 0;
    foreach (glob($home . '/tenants/*/pos.sqlite') ?: [] as $file) {
        $one = basename(dirname($file));
        if (preg_match(Backups::SLUG, $one) !== 1 || !rpos_backups_stale($home, $one, $stale)) {
            continue;
        }
        try {
            rpos_backups_shop($home, $one);
        } catch (Throwable $e) {
            fwrite(STDERR, "backups: $one: " . $e->getMessage() . "\n");
            $failed++;
        }
    }

    return $failed > 0 ? 1 : 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_backups_main($_SERVER['argv']));
}

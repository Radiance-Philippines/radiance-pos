#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/update-notice.php: the release state Sinag's update notice reads (#129, public/js/rpos-update.js), written by
 * deploy/activate.sh at the site root of the shops on a line:
 *
 *   php tools/update-notice.php <site root> updating|done <release> <shop folder>...
 *
 * - <site root>/rpos-update/state.json: {"v":1,"state":..,"release":..,"shops":[..],"at":<unix time>}, written whole
 *   (a new file, then renamed over the old one), so a screen never reads half of it;
 * - <site root>/rpos-update/.htaccess: never kept by a cache (Hostinger's CDN included), so a screen never reads an old
 *   state; written when it is missing or ours (its first line names this tool).
 * "updating": the line's release is about to change (<release>: the one coming); "done": it is over (<release>: the one
 * the line is on now, the old one after a roll-back). Exit 0 written, 1 refused (said why).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const RPOS_UPDATE_HTACCESS = "# radiance-pos tools/update-notice.php: Sinag's update notice reads state.json; never kept by a cache (#129)\n"
    . "<IfModule mod_headers.c>\n    Header always set Cache-Control \"no-store\"\n</IfModule>\n";

/** Write the state; null when written, else why not */
function rpos_update_notice(string $root, string $state, string $release, array $shops, int $now): ?string
{
    if (!is_dir($root)) {
        return 'no site root ' . $root;
    }
    if (!in_array($state, ['updating', 'done'], true)) {
        return 'the state is updating or done';
    }
    if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/', $release)) {
        return 'not a release name: ' . $release;
    }
    $shops = array_values(array_unique($shops));
    foreach ($shops as $shop) {
        if (!is_string($shop) || !preg_match('/^[a-z0-9_-]{1,64}$/', $shop)) {
            return 'not a shop folder: ' . $shop;
        }
    }
    $dir = rtrim($root, '/') . '/rpos-update';
    if (!is_dir($dir) && !@mkdir($dir, 0755) && !is_dir($dir)) {
        return 'cannot make ' . $dir;
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess) || str_starts_with((string) file_get_contents($htaccess), '# radiance-pos tools/update-notice.php')) {
        if (file_put_contents($htaccess . '.next', RPOS_UPDATE_HTACCESS) === false || !rename($htaccess . '.next', $htaccess)) {
            return 'cannot write ' . $htaccess;
        }
    }
    $json = json_encode(['v' => 1, 'state' => $state, 'release' => $release, 'shops' => $shops, 'at' => $now], JSON_UNESCAPED_SLASHES);
    $file = $dir . '/state.json';
    if (file_put_contents($file . '.next', $json . "\n") === false || !@chmod($file . '.next', 0644) || !rename($file . '.next', $file)) {
        return 'cannot write ' . $file;
    }

    return null;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc < 4) {
        fwrite(STDERR, "usage: php tools/update-notice.php <site root> updating|done <release> <shop folder>...\n");
        exit(1);
    }
    $why = rpos_update_notice($argv[1], $argv[2], $argv[3], array_slice($argv, 4), time());
    if ($why !== null) {
        fwrite(STDERR, 'update notice: ' . $why . "\n");
        exit(1);
    }
    echo 'update notice ' . $argv[2] . ' ' . $argv[3] . ' (' . (count($argv) - 4) . " shops)\n";
}

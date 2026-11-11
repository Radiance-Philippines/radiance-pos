#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shops.php: run/shops.json, the shops list admin.radianceph.com shows (owner, 2026-10-24: POS v3 in the admin,
 * radianceph#8). The admin never opens a shop's database; this tool does, read-only, once a minute (the provisioning
 * cron, after tools/new-shop.php --queue).
 *
 * For every shop (tenants/<slug>/pos.sqlite):
 * - its name (app_config company) and address on the website;
 * - its release line (current or canary, from its website folder) and that line's release;
 * - live updates on or off (.env LIVE_HUB);
 * - the file's size, its last sale (the shop's own time), and its newest snapshot (tenants/<slug>/backups).
 * No person, no money, no secret.
 *
 *   php tools/shops.php [--site-glob '<home>/domains/STAR/public_html']   (STAR = *)
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** slug => [folder, line] for every radiance-pos shop folder on the account's websites */
function rpos_shops_folders(string $site_glob): array
{
    $out = [];
    foreach (glob($site_glob . '/*/index.php') ?: [] as $index) {
        $php = (string) @file_get_contents($index, false, null, 0, 2000);
        if (preg_match("/define\\('RPOS_TENANT', '([a-z0-9_-]+)'\\)/", $php, $m) === 1) {
            // the line: $rpos_line = '<home>/core/<line>'; (tools/shop-index.php, #330), or the index.php before it,
            // require '<home>/core/<line>/public/boot.php';
            $line = preg_match("#/core/(current|canary)(?:/public/boot\\.php)?';\$#m", $php, $l) === 1 ? $l[1] : null;
            $out[$m[1]] = ['folder' => dirname($index), 'line' => $line];
        }
    }

    return $out;
}

/** @return list<array<string, mixed>> every shop, by address */
function rpos_shops_list(string $root, string $site_glob): array
{
    $folders = rpos_shops_folders($site_glob);
    $releases = [];
    foreach (['current', 'canary'] as $line) {
        $target = @readlink($root . '/core/' . $line);
        $releases[$line] = $target === false ? null : basename($target);
    }
    $shops = [];
    foreach (glob($root . '/tenants/*/pos.sqlite') ?: [] as $file) {
        $dir = dirname($file);
        $slug = basename($dir);
        $env = (string) @file_get_contents($dir . '/.env');
        $row = ['slug' => $slug, 'company' => null, 'url' => null, 'line' => null, 'release' => null,
            'live_hub' => preg_match('/^LIVE_HUB\s*=\s*on\s*$/mi', $env) === 1,
            'db_bytes' => (int) @filesize($file), 'last_sale_at' => null, 'last_snapshot_at' => null, 'error' => null];
        if (preg_match('/^BASE_URL\s*=\s*(\S+)\s*$/m', $env, $m) === 1) {
            $row['url'] = $m[1];
        }
        if (isset($folders[$slug])) {
            $row['line'] = $folders[$slug]['line'];
            $row['release'] = $row['line'] !== null ? $releases[$row['line']] : null;
        } else {
            $row['error'] = 'no website folder';
        }
        try {
            $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA busy_timeout = 2000');
            $row['company'] = $db->query("SELECT value FROM app_config WHERE key = 'company'")->fetchColumn() ?: null;
            $row['last_sale_at'] = $db->query('SELECT MAX(sale_time) FROM sales')->fetchColumn() ?: null;
            $db = null;
        } catch (Throwable $e) {
            $row['error'] = 'could not read the shop file';
        }
        $snaps = glob($dir . '/backups/*') ?: [];
        if ($snaps !== []) {
            $row['last_snapshot_at'] = gmdate('c', max(array_map('filemtime', $snaps)));
        }
        $shops[] = $row;
    }
    usort($shops, static fn (array $a, array $b): int => strcmp($a['slug'], $b['slug']));

    return $shops;
}

function rpos_shops_main(array $argv): int
{
    $home = getenv('HOME') ?: '';
    $root = getenv('RPOS_HOME') ?: $home . '/radiance-pos';
    $i = array_search('--site-glob', $argv, true);
    $glob = $i !== false && isset($argv[$i + 1]) ? (string) $argv[$i + 1] : $home . '/domains/*/public_html';
    $out = ['at' => gmdate('c'), 'shops' => rpos_shops_list($root, $glob)];
    @mkdir($root . '/run', 0700, true);
    $file = $root . '/run/shops.json';
    file_put_contents($file . '.tmp', json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($file . '.tmp', $file);

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_shops_main($_SERVER['argv']));
}

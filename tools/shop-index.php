#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shop-index.php: a shop folder's index.php rewritten to the template that reads its line's release on every
 * request (#330; owner, 2026-11-12, dialog: "Oo, canary muna"). The old one required <home>/core/<line>/public/boot.php:
 * with the host's opcache.revalidate_path=0 and realpath_cache_ttl=120 a PHP worker kept the old release's path for up
 * to about 2 minutes after deploy/activate.sh switched the line. The new one (deploy/tenant.sh writes it for a new shop)
 * reads the link itself, one readlink() a request, and requires <home>/core/releases/<that release>/public/boot.php;
 * where readlink() is not allowed it requires the line's path, as before.
 *
 *   php tools/shop-index.php [--dry-run] [--check[=<site address>]] <shop folder>...
 *   php tools/shop-index.php --restore <shop folder>...
 *
 * - only an index.php that is the old or the new template is touched (the shop, its folder, its line, nothing else);
 *   anything else is left alone and reported; one already new is left as it is (nothing written, no copy);
 * - the line must point at a release with public/boot.php, and the new file must be what the template makes;
 * - a copy first, <folder>/index.php.<YYYYmmdd-HHMMSS, UTC>.bak (same mode), then the new file written beside it and
 *   renamed over index.php (a request reads the old file or the new one, never half of one);
 * - --dry-run: says what it would do, writes nothing;
 * - --check: then asks the shop's sign-in page (https://<domain>/<folder>/login from ~/domains/<domain>/public_html/,
 *   or <site address>/<folder>/login) until it answers 200, 403 (closed by the admin) or 503 (maintenance) with
 *   X-Rpos-Release naming the line's release 3 times in a row (up to 15 s: OPcache sees the new file within 2 s), and
 *   puts the copy back at once on any other status, or when the time is up;
 * - --restore: the newest index.php.*.bak this tool made put back (written whole the same way; the copy stays).
 * Exit 0 every folder done (or nothing to do), 1 one was refused or failed, 2 bad arguments.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** The release lines (deploy/activate.sh) */
const RPOS_SHOP_LINES = ['current', 'canary'];

/** A path the template may hold: absolute, letters, digits, . _ - and / only (nothing to quote) */
const RPOS_SHOP_PATH = '#^/[A-Za-z0-9._/-]+$#';

/**
 * The shop's index.php: $slug, its settings folder $tenant_dir, its line $line of the releases under $core
 * (<home>/radiance-pos/core). deploy/tenant.sh's new shop writes the same text (tests/ShopIndexTest).
 */
function rpos_shop_index(string $slug, string $tenant_dir, string $core, string $line): string
{
    return "<?php\n"
        . "// $slug, one shop on radiance-pos (deploy/tenant.sh). Its .env, sessions and logs: RPOS_TENANT_DIR. Its release:\n"
        . "// the one its line's link points at, read on every request, so a new release answers at once (#330).\n"
        . "define('RPOS_TENANT', '$slug');\n"
        . "define('RPOS_TENANT_DIR', '$tenant_dir');\n"
        . "\$rpos_line = '$core/$line';\n"
        . "require (function_exists('readlink') && (\$rpos_release = readlink(\$rpos_line)) ? dirname(\$rpos_line) . '/releases/' . basename(\$rpos_release) : \$rpos_line) . '/public/boot.php';\n";
}

/**
 * What a shop's index.php says, when it is the old template or the new one and nothing else: slug, tenant_dir, core,
 * line, and which (old or new); null for any other file
 * @return array{slug: string, tenant_dir: string, core: string, line: string, template: string}|null
 */
function rpos_shop_index_read(string $php): ?array
{
    $lines = preg_split('/\r?\n/', rtrim($php, "\r\n"));
    $found = ['template' => 'old'];
    foreach ($lines as $i => $line) {
        if ($i === 0) {
            if ($line !== '<?php') {
                return null;
            }
        } elseif (str_starts_with($line, '//')) {
            continue;
        } elseif (preg_match("/^define\\('RPOS_TENANT', '([a-z0-9_-]+)'\\);$/", $line, $m) && !isset($found['slug'])) {
            $found['slug'] = $m[1];
        } elseif (preg_match("/^define\\('RPOS_TENANT_DIR', '([^'\\\\]+)'\\);$/", $line, $m) && !isset($found['tenant_dir'])) {
            $found['tenant_dir'] = $m[1];
        } elseif (preg_match("#^require '([^'\\\\]+)/(current|canary)/public/boot\\.php';$#", $line, $m) && !isset($found['line'])) {
            [$found['core'], $found['line']] = [$m[1], $m[2]];
        } elseif (preg_match("#^\\\$rpos_line = '([^'\\\\]+)/(current|canary)';$#", $line, $m) && !isset($found['line'])) {
            [$found['core'], $found['line'], $found['template']] = [$m[1], $m[2], 'new'];
        } elseif ($line === "require (function_exists('readlink') && (\$rpos_release = readlink(\$rpos_line)) ? dirname(\$rpos_line) . '/releases/' . basename(\$rpos_release) : \$rpos_line) . '/public/boot.php';"
            && ($found['template'] ?? '') === 'new' && !isset($found['require'])) {
            $found['require'] = true;
        } else {
            return null;
        }
    }
    if (!isset($found['slug'], $found['tenant_dir'], $found['line']) || ($found['template'] === 'new' && !isset($found['require']))) {
        return null;
    }
    unset($found['require']);
    foreach (['tenant_dir', 'core'] as $path) {
        if (preg_match(RPOS_SHOP_PATH, $found[$path]) !== 1 || str_contains($found[$path], '/../') || str_ends_with($found[$path], '/..')) {
            return null;
        }
    }

    return $found;
}

/** The release $core/$line points at (its folder name), null when it is no link to a release with public/boot.php */
function rpos_shop_release(string $core, string $line): ?string
{
    $target = @readlink($core . '/' . $line);
    if ($target === false) {
        return null;
    }
    $release = basename($target);

    return is_file($core . '/releases/' . $release . '/public/boot.php') ? $release : null;
}

/** $text written to $file whole (a temp file beside it in $mode, renamed into place) */
function rpos_shop_write(string $file, string $text, int $mode): bool
{
    $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $text) !== strlen($text) || !@chmod($tmp, $mode) || !@rename($tmp, $file)) {
        @unlink($tmp);

        return false;
    }

    return true;
}

/** The shop's sign-in page asked: [status, X-Rpos-Release] (a cookie jar, redirects followed, as deploy/activate.sh) */
function rpos_shop_ask(string $url): array
{
    require_once dirname(__DIR__) . '/core/Staging.php';
    if (\Radiance\Staging::refuse('shop-index ' . $url)) { // fail closed: the STAGING marker file counts, no env needed
        return [0, null];
    }
    $jar = tempnam(sys_get_temp_dir(), 'rpos-shop-index-');
    $release = null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$release): int {
            if (preg_match('/^x-rpos-release:\s*(\S+)/i', $header, $m)) {
                $release = $m[1];
            }

            return strlen($header);
        }]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    @unlink($jar);

    return [$status, $release];
}

/** The newest copy this tool kept of $folder's index.php, null for none */
function rpos_shop_backup(string $folder): ?string
{
    $copies = glob($folder . '/index.php.[0-9]*.bak') ?: [];
    rsort($copies);

    return $copies[0] ?? null;
}

/**
 * One folder: [ok, what happened]. $check: the site address to ask the shop at (null: not asked; '' : https://<domain>
 * from its path)
 * @return array{0: bool, 1: string}
 */
function rpos_shop_index_one(string $folder, bool $dry, ?string $check, bool $restore, ?int $now = null): array
{
    $folder = rtrim($folder, '/');
    $index = $folder . '/index.php';
    if (!is_file($index)) {
        return [false, "$folder: no index.php"];
    }
    $php = (string) file_get_contents($index);
    $mode = fileperms($index) & 0777;
    if ($restore) {
        $copy = rpos_shop_backup($folder);
        if ($copy === null) {
            return [false, "$folder: no index.php.<date>.bak to put back"];
        }
        if (rpos_shop_index_read((string) file_get_contents($copy)) === null) {
            return [false, "$folder: " . basename($copy) . ' is not a shop index.php; left alone'];
        }
        if ($dry) {
            return [true, "$folder: would put back " . basename($copy)];
        }

        return rpos_shop_write($index, (string) file_get_contents($copy), $mode) ? [true, "$folder: put back " . basename($copy)] : [false, "$folder: index.php not written"];
    }
    $shop = rpos_shop_index_read($php);
    if ($shop === null) {
        return [false, "$folder: its index.php is not the shop template; left alone"];
    }
    if ($shop['slug'] !== basename($folder)) {
        return [false, "$folder: its index.php names the shop {$shop['slug']}; left alone"];
    }
    $release = rpos_shop_release($shop['core'], $shop['line']);
    if ($release === null) {
        return [false, "$folder: {$shop['core']}/{$shop['line']} is no link to a release; left alone"];
    }
    $new = rpos_shop_index($shop['slug'], $shop['tenant_dir'], $shop['core'], $shop['line']);
    if ($php === $new) {
        return [true, "$folder: already the new index.php (core/{$shop['line']} -> $release)"];
    }
    $read = rpos_shop_index_read($new);
    if ($read === null || array_diff_assoc(['template' => 'new'] + $shop, $read) !== []) {
        return [false, "$folder: the new index.php would not say the same shop; left alone"];
    }
    $copy = $folder . '/index.php.' . gmdate('Ymd-His', $now ?? time()) . '.bak';
    for ($n = 2; file_exists($copy); $n++) {
        $copy = $folder . '/index.php.' . gmdate('Ymd-His', $now ?? time()) . '-' . $n . '.bak';
    }
    if ($dry) {
        return [true, "$folder: would rewrite index.php ({$shop['template']} template, core/{$shop['line']} -> $release), keeping " . basename($copy) . ":\n" . $new];
    }
    if (!@copy($index, $copy) || !@chmod($copy, $mode)) {
        @unlink($copy);

        return [false, "$folder: the copy " . basename($copy) . ' could not be made; nothing changed'];
    }
    if (!rpos_shop_write($index, $new, $mode)) {
        return [false, "$folder: index.php not written; nothing changed (copy " . basename($copy) . ')'];
    }
    $said = "$folder: index.php rewritten (core/{$shop['line']} -> $release), copy " . basename($copy);
    if ($check !== null) {
        if ($check === '' && preg_match('#/domains/([^/]+)/public_html/[^/]+$#', $folder, $m) !== 1) {
            rpos_shop_write($index, $php, $mode);

            return [false, "$folder: no site address to check it at (give --check=<address>); put back as it was"];
        }
        $url = ($check === '' ? 'https://' . $m[1] : rtrim($check, '/')) . '/' . basename($folder) . '/login';
        // OPcache looks at a changed file again only after its revalidate_freq (2 s on the host): until then a worker
        // may still run the old index.php (and, through it, the old release). Asked every second, up to
        // RPOS_SHOP_INDEX_WAIT seconds (15), until it answers 3 times in a row from the line's release; a wrong status
        // puts the old file back at once, and so does a shop still on another release when the time is up.
        $until = microtime(true) + max(1, (int) (getenv('RPOS_SHOP_INDEX_WAIT') ?: 15));
        $row = 0;
        do {
            [$status, $answered] = rpos_shop_ask($url);
            if (!in_array($status, [200, 403, 503], true)) {
                rpos_shop_write($index, $php, $mode);

                return [false, "$folder: $url answered $status from " . ($answered ?? 'no release') . "; index.php put back as it was"];
            }
            $row = $answered === $release ? $row + 1 : 0;
            if ($row === 0) {
                usleep(1000000);
            }
        } while ($row < 3 && microtime(true) < $until);
        if ($row < 3) {
            rpos_shop_write($index, $php, $mode);

            return [false, "$folder: $url still answers from " . ($answered ?? 'no release') . " (not $release); index.php put back as it was"];
        }
        $said .= "; $url answers $status from $answered";
    }

    return [true, $said];
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $dry = false;
    $restore = false;
    $check = null;
    $folders = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $dry = true;
        } elseif ($arg === '--restore') {
            $restore = true;
        } elseif ($arg === '--check' || str_starts_with($arg, '--check=')) {
            $check = (string) substr($arg, 8);
        } elseif (str_starts_with($arg, '--')) {
            fwrite(STDERR, "shop-index: unknown option $arg\n");
            exit(2);
        } else {
            $folders[] = $arg;
        }
    }
    if ($folders === [] || ($restore && $check !== null)) {
        fwrite(STDERR, "usage: php tools/shop-index.php [--dry-run] [--check[=<site address>]] <shop folder>...\n       php tools/shop-index.php [--dry-run] --restore <shop folder>...\n");
        exit(2);
    }
    if ($check !== null && !function_exists('curl_init')) {
        fwrite(STDERR, "shop-index: --check needs PHP's curl\n");
        exit(2);
    }
    $ok = true;
    foreach ($folders as $folder) {
        [$done, $said] = rpos_shop_index_one($folder, $dry, $check, $restore);
        echo ($done ? '' : 'NOT DONE: ') . $said . "\n";
        $ok = $ok && $done;
    }
    exit($ok ? 0 : 1);
}

#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/asset-hashes.php: a release's static files versioned by their content (#330), so a release re-downloads only
 * the files it changed (with ?v=<change time> every release re-downloaded every file: the host's unpack gives every
 * file the same time) and a browser keeps the rest for a year:
 *
 *   php tools/asset-hashes.php <public folder>      (deploy.yml, on the release tree it builds, after minifying)
 *
 * 1. the CSS's own url()s to a file in the folder (its fonts, its background pictures) get ?v=<that file's hash>;
 * 2. <public>/asset-hashes.php: every file's path => the first 12 hex of its content's SHA-256 (PHP files and dotfiles
 *    left out), PHP of var_export() only, written whole; rpos_asset() reads it (core/helpers.php);
 * 3. deploy/assets.htaccess as the .htaccess of <public>/css, js, images and fonts: those files kept for a year,
 *    immutable (the shops' css/js/images/fonts links lead into the release's public/).
 * A file's hash, and so its address, changes only when its content does. Exit 0 done, 1 not.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** The folders the shops link to (deploy/tenant.sh) and that get deploy/assets.htaccess */
const RPOS_ASSET_FOLDERS = ['css', 'js', 'images', 'fonts'];

/** A file's version: the first 12 hex of the SHA-256 of its content */
function rpos_asset_hash(string $file): string
{
    return substr((string) hash_file('sha256', $file), 0, 12);
}

/** Every file in $public that gets a version (not PHP, not a dotfile, not in a dot folder), its path in $public, sorted */
function rpos_asset_files(string $public): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS));
    foreach ($it as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($public) + 1));
        if (!$file->isFile() || preg_match('#(^|/)\.#', $path) || strtolower($file->getExtension()) === 'php') {
            continue;
        }
        $out[] = $path;
    }
    sort($out);

    return $out;
}

/**
 * $css (the file $css_file's text) with every url() to a file in $public versioned: "url(../fonts/a.ttf)" ->
 * "url(../fonts/a.ttf?v=<hash>)". Left as they are: data: and other schemes, //host and /root addresses, #fragments,
 * one with a query already (so a second run changes nothing), a CSS file, a file that isn't there.
 * @param callable(string): string $hash_of a path in $public => its hash
 */
function rpos_asset_versioned_css(string $public, string $css_file, string $css, callable $hash_of): string
{
    $root = realpath($public);

    return (string) preg_replace_callback('/url\(\s*(["\']?)([^"\')]+?)\1\s*\)/i', static function (array $m) use ($root, $css_file, $hash_of): string {
        $ref = trim($m[2]);
        if ($root === false || preg_match('#^([a-z][a-z0-9+.-]*:|//|/|\#)#i', $ref) || strpbrk($ref, '?#') !== false || preg_match('/\.css$/i', $ref)) {
            return $m[0];
        }
        $target = realpath(dirname($css_file) . '/' . $ref);
        if ($target === false || !is_file($target) || !str_starts_with($target, $root . DIRECTORY_SEPARATOR)) {
            return $m[0];
        }

        return 'url(' . $m[1] . $ref . '?v=' . $hash_of(str_replace('\\', '/', substr($target, strlen($root) + 1))) . $m[1] . ')';
    }, $css);
}

/** $text written to $file whole (a temp file beside it, renamed into place) */
function rpos_asset_write(string $file, string $text): bool
{
    $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $text) !== strlen($text) || !@rename($tmp, $file)) {
        @unlink($tmp);

        return false;
    }

    return true;
}

/**
 * The whole job (the comment at the top) on $public, with $htaccess as the folders' .htaccess: the manifest it wrote
 * (path => hash)
 * @return array<string, string>
 */
function rpos_asset_hashes(string $public, string $htaccess): array
{
    $public = rtrim($public, '/');
    $files = rpos_asset_files($public);
    $hashes = [];
    $hash_of = static function (string $path) use (&$hashes, $public): string {
        return $hashes[$path] ??= rpos_asset_hash($public . '/' . $path);
    };
    // the CSS's url()s first (they name pictures and fonts, never another CSS), then every file's hash, the CSS as written
    foreach ($files as $path) {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'css') {
            $css = (string) file_get_contents($public . '/' . $path);
            $versioned = rpos_asset_versioned_css($public, $public . '/' . $path, $css, $hash_of);
            if ($versioned !== $css && !rpos_asset_write($public . '/' . $path, $versioned)) {
                throw new RuntimeException('asset-hashes: ' . $path . ' not written');
            }
        }
    }
    $manifest = [];
    foreach ($files as $path) {
        $manifest[$path] = rpos_asset_hash($public . '/' . $path);
    }
    $php = "<?php\n// radiance-pos tools/asset-hashes.php (#330): each file in public/ => its content's hash, for rpos_asset(); made at release\nreturn "
        . var_export($manifest, true) . ";\n";
    if (!rpos_asset_write($public . '/asset-hashes.php', $php)) {
        throw new RuntimeException('asset-hashes: asset-hashes.php not written');
    }
    $rule = (string) @file_get_contents($htaccess);
    if ($rule === '') {
        throw new RuntimeException('asset-hashes: no ' . $htaccess);
    }
    foreach (RPOS_ASSET_FOLDERS as $folder) {
        if (is_dir($public . '/' . $folder) && !rpos_asset_write($public . '/' . $folder . '/.htaccess', $rule)) {
            throw new RuntimeException('asset-hashes: ' . $folder . '/.htaccess not written');
        }
    }

    return $manifest;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $public = (string) ($argv[1] ?? '');
    if ($public === '' || !is_dir($public)) {
        fwrite(STDERR, "usage: php tools/asset-hashes.php <public folder>\n");
        exit(1);
    }
    try {
        $manifest = rpos_asset_hashes($public, dirname(__DIR__) . '/deploy/assets.htaccess');
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    printf("asset-hashes: %d files in %s/asset-hashes.php; .htaccess in %s\n", count($manifest), rtrim($public, '/'), implode(', ', RPOS_ASSET_FOLDERS));
    exit(0);
}

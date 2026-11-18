<?php
declare(strict_types=1);

namespace Radiance;

/**
 * The release this code is (#129): the name of its folder, core/releases/<release> on the host (the shop folders reach
 * it through core/current or core/canary, and PHP's __DIR__ is the folder itself, never the link), the checkout's name
 * locally. Every answer carries it (X-Rpos-Release, modules/guard) and every page too (Templates: the meta Sinag's
 * update notice reads, ts/rpos-update.ts), so a screen left from before a release knows it is.
 */
final class Release
{
    /** This code's release, e.g. 20261027083319-b44f014; only letters, digits, ".", "_" and "-" */
    public static function id(): string
    {
        $id = preg_replace('/[^A-Za-z0-9._-]/', '', basename(dirname(__DIR__)));

        return $id !== '' ? $id : 'local';
    }

    /**
     * Where Sinag's update notice reads the release state of the shop's line (tools/update-notice.php writes it at the
     * site root, deploy/activate.sh runs it) and the shop's folder name: from the shop's own address (BASE_URL), so a
     * shop at https://posv3.radianceph.com/lmt/ reads /rpos-update/state.json as "lmt".
     * @return array{url: string, shop: string}
     */
    public static function notice_source(string $base_url): array
    {
        $path = rtrim((string) (parse_url($base_url, PHP_URL_PATH) ?: '/'), '/');
        $root = rtrim(str_replace('\\', '/', dirname($path === '' ? '/' : $path)), '/');

        return ['url' => $root . '/rpos-update/state.json', 'shop' => basename($path === '' ? '/' : $path)];
    }

    /*
     * The release's version (radiance-flow#32; owner, 2026-11-18: a version per main build, YYYY.MM.DD.N): VERSION in the
     * release tree's root, else the third field of public/build.txt ("<sha7> <utc time> <version>"), else null (older
     * releases have neither). Read once per request; never throws.
     */

    /** @var array<string, array{build: string, version: ?string}> */
    private static array $cache = [];
    private static ?string $root = null;

    public static function version(?string $root = null): ?string
    {
        return self::read($root)['version'];
    }

    public static function build(?string $root = null): string
    {
        return self::read($root)['build'];
    }

    /** what the printouts add after the product and version: " (release abc1234 2026-11-18T10:00:00Z, version 2026.11.18.4)", or '' */
    public static function note(?string $root = null): string
    {
        $r = self::read($root);
        $parts = array_filter([$r['build'] !== '' ? 'release ' . $r['build'] : '', $r['version'] !== null ? 'version ' . $r['version'] : '']);

        return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
    }

    /** read from another release tree from now on (tests); null goes back to this one */
    public static function from(?string $root): void
    {
        self::$root = $root;
        self::$cache = [];
    }

    /** @return array{build: string, version: ?string} */
    private static function read(?string $root): array
    {
        $root ??= self::$root ?? (defined('APPPATH') ? (string) APPPATH : dirname(__DIR__) . '/');
        $root = rtrim($root, '/') . '/';
        if (isset(self::$cache[$root])) {
            return self::$cache[$root];
        }
        $build = '';
        $third = null;
        $version = null;
        try {
            $line = self::first_line($root . 'public/build.txt');
            if ($line !== '') {
                $fields = preg_split('/\s+/', $line) ?: [];
                $build = implode(' ', array_slice($fields, 0, 2));
                $third = self::clean($fields[2] ?? '');
            }
            $version = self::clean(self::first_line($root . 'VERSION')) ?? $third;
        } catch (\Throwable) {
            $version = $third;
        }

        return self::$cache[$root] = ['build' => $build, 'version' => $version];
    }

    private static function first_line(string $file): string
    {
        if (!is_file($file) || !is_readable($file)) {
            return '';
        }
        $text = @file_get_contents($file, false, null, 0, 200);

        return $text === false ? '' : trim((string) strtok($text, "\n"));
    }

    /** a version is short plain text: digits, letters, dots and dashes; anything else is no version */
    private static function clean(string $value): ?string
    {
        $value = trim($value);

        return preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,31}$/', $value) === 1 ? $value : null;
    }
}

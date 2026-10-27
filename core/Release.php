<?php
declare(strict_types=1);

namespace Radiance;

/**
 * The release this code is (#129): the name of its folder, core/releases/<release> on the host (the shop folders reach
 * it through core/current or core/canary, and PHP's __DIR__ is the folder itself, never the link), the checkout's name
 * locally. Every answer carries it (X-Rpos-Release, modules/guard) and every page too (Templates: the meta Sinag's
 * update notice reads, public/js/rpos-update.js), so a screen left from before a release knows it is.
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
}

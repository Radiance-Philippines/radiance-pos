<?php
namespace Radiance;

/**
 * The shop's uploads folder: its logo and item pictures. Every shop on the host keeps it in its web folder
 * (<public_html>/<slug>/uploads, deploy/tenant.sh: made there, or a link to the shop's earlier uploads folder); only
 * some have a tenants/<slug>/uploads too. A request knows its web folder (the shop's index.php); a tool run for a shop
 * from the command line (tools/shop-views.php) sets RPOS_UPLOADS_DIR from find(). Owner, 2026-10-25, on phd's sample
 * email in the admin: "the brand hex is not being followed???" — the brand colour looked in tenants/<slug>/uploads
 * only, so 23 of 24 shops' emails had the default colour.
 */
final class Uploads
{
    public static function dir(): string
    {
        if (defined('RPOS_UPLOADS_DIR')) {
            return rtrim((string) RPOS_UPLOADS_DIR, '/');
        }
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        $public = defined('APPPATH') ? realpath(APPPATH . 'public') : false;
        if (basename($script) === 'index.php' && is_dir(dirname($script) . '/uploads') && realpath(dirname($script)) !== $public) {
            return dirname($script) . '/uploads';
        }

        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir()) . '/uploads';
    }

    /**
     * A shop's web uploads folder on this host, for a tool run outside the shop's web folder: the first
     * <home>/domains/<site>/public_html/<slug>/uploads, else null (then dir() falls back to the tenant's)
     */
    public static function find(string $home, string $slug): ?string
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return null;
        }
        foreach (glob($home . '/domains/*/public_html/' . $slug . '/uploads', GLOB_ONLYDIR) ?: [] as $folder) {
            return $folder;
        }

        return null;
    }
}

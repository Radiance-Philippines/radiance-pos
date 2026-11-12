<?php
namespace Radiance;

use Radiance\Sync\Devices;

/**
 * The shop's status for admin.radianceph.com (#343; the owner's condition on #326, dialog 2026-11-12: "Oo, pareho;
 * huwag munang mag-off sa may device"): until the apps can hide a feature (radiance-pos-apps#19), no feature is switched
 * off for a shop with a paired device, and the admin's Features page (radianceph#74) refuses it in plain words. It reads
 * run/status/<slug>.json in the radiance-pos home (beside run/features, run/modes):
 *   {"v":1,"paired_devices":<n>,"at":<unix>}
 * paired_devices: the shop's Radiance POS apps paired and not unpaired (core/Sync/Devices::paired; Kasama's phones are
 * not counted: they take the features from api/v1/me). Written by POS v3 after every pairing and unpairing
 * (Devices::pair, Devices::revoke: Office > Devices, the apps' own Office) and by tools/shop-status.php for the shops
 * that already exist; whole every time (a temporary file in the same folder, then rename(), mode 0644), so the admin
 * never reads half of one. POS v3 never reads it.
 */
final class ShopStatus
{
    /** The file's format */
    public const VERSION = 1;

    /** The folder of the files, under the radiance-pos home */
    public const DIR = '/run/status';

    /** A shop's file */
    public static function file(string $home, string $slug): string
    {
        return rtrim($home, '/') . self::DIR . '/' . $slug . '.json';
    }

    /** What the file says */
    public static function json(int $paired, int $now): string
    {
        return (string) json_encode(['v' => self::VERSION, 'paired_devices' => $paired, 'at' => $now]);
    }

    /**
     * The file written whole: a temporary file beside it, mode 0644, then renamed over it. Throws when it can't be
     */
    public static function write(string $home, string $slug, int $paired, int $now): string
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            throw new \InvalidArgumentException('not a shop: ' . $slug);
        }
        $file = self::file($home, $slug);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('run/status could not be made');
        }
        $tmp = $dir . '/.' . $slug . '.json.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, self::json($paired, $now)) === false || !@chmod($tmp, 0644) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('run/status/' . $slug . '.json could not be written');
        }

        return $file;
    }

    /**
     * This shop's file (RPOS_TENANT, RPOS_TENANT_DIR) after a pairing or an unpairing: the count read and the file
     * written while the shop's write lock is held (BEGIN IMMEDIATE), so two pairings at once leave the later count, never
     * the earlier. Never fails the request (an error_log line); false without a shop or when it was not written
     */
    public static function update(object $db, ?int $now = null): bool
    {
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            return false;
        }
        try {
            $db->transaction(static function (object $db) use ($now): void {
                self::write(ShopMode::home((string) RPOS_TENANT_DIR), (string) RPOS_TENANT, Devices::paired($db->pdo(), Sync\Triggers::db_prefix()), $now ?? time());
            });

            return true;
        } catch (\Throwable $e) {
            error_log('radiance-pos: run/status/' . RPOS_TENANT . '.json was not written: ' . $e->getMessage());

            return false;
        }
    }
}

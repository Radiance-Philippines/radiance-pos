<?php
namespace Radiance;

/**
 * A shop's mode, set from admin.radianceph.com (POS v3 > the shop > Mode), which writes run/modes/<slug>.json in the
 * radiance-pos home on this host; the admin never opens a shop's file. The owner's rulings, 2026-10-25 ("allow
 * maintenance / ban / pay balance modes"; DECISIONS.md "Shop modes"):
 * - normal (no file, or a file that is not one): nothing changes;
 * - maintenance: everyone gets "We'll be right back", those signed in too (their next page shows it, their session is
 *   kept, so they go on where they were when it ends); only Radiance's "super" account signs in and works;
 * - ban (a terminated client): every page says the account is closed, those signed in are signed out, nobody signs in
 *   but "super"; nothing of the shop is touched, and lifting the ban opens it as it was;
 * - balance: a bar on every page with the amount, the due date, the ways to pay and the payment QR, while everyone
 *   keeps working; after the due date (the day after it, in the shop's time) new sign-ins are refused as OSPOS's
 *   subscription switch does (core/Auth), "super" still signs in, and those signed in keep working.
 * The Radiance Store bridge (radiance_sync) is Radiance's own and stays open in every mode.
 * The file: {"mode": "normal|maintenance|ban|balance", "balance": {"amount": centavos, "due": "Y-m-d", "mop": text,
 * "qr": "<file in run/modes>"}, "set_by": ..., "set_at": ...}
 */
final class ShopMode
{
    public const MODES = ['normal', 'maintenance', 'ban', 'balance'];
    /** the payment QR the admin keeps next to the mode file */
    public const QR_FILE = '/^[a-z0-9_-]+-qr-[0-9A-Za-z]+\.(png|jpe?g|webp)$/D';

    /** @var array<string, array<string, mixed>> the mode of a shop, read once per request */
    private static array $read = [];

    /** The radiance-pos home of a shop folder: ~/radiance-pos for ~/radiance-pos/tenants/<slug> (dev/ locally) */
    public static function home(string $tenant_dir): string
    {
        return dirname($tenant_dir, 2);
    }

    /**
     * This shop's mode (RPOS_TENANT), normal without a shop
     * @return array{mode: string, amount: ?int, due: ?string, mop: string, qr: ?string, at: ?string}
     */
    public static function current(): array
    {
        if (self::$given !== null) {
            return self::normalize(self::$given);
        }
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            return self::normalize(null);
        }

        return self::$read[RPOS_TENANT] ??= self::read(self::home(RPOS_TENANT_DIR), RPOS_TENANT);
    }

    /** @var array<string, mixed>|null a mode given by a test, in place of the shop's file */
    private static ?array $given = null;

    /**
     * A shop's mode from its file; a missing or broken file is normal
     * @return array{mode: string, amount: ?int, due: ?string, mop: string, qr: ?string, at: ?string}
     */
    public static function read(string $home, string $slug): array
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return self::normalize(null);
        }
        $data = json_decode((string) @file_get_contents($home . '/run/modes/' . $slug . '.json'), true);

        return self::normalize(is_array($data) ? $data : null);
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array{mode: string, amount: ?int, due: ?string, mop: string, qr: ?string, at: ?string}
     */
    public static function normalize(?array $data): array
    {
        $mode = is_string($data['mode'] ?? null) && in_array($data['mode'], self::MODES, true) ? $data['mode'] : 'normal';
        $b = is_array($data['balance'] ?? null) ? $data['balance'] : [];
        $due = is_string($b['due'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $b['due']) === 1 && strtotime($b['due']) !== false ? $b['due'] : null;
        $qr = is_string($b['qr'] ?? null) && preg_match(self::QR_FILE, $b['qr']) === 1 ? $b['qr'] : null;

        return [
            'mode' => $mode,
            'amount' => $mode === 'balance' && is_int($b['amount'] ?? null) && $b['amount'] > 0 ? $b['amount'] : null,
            'due' => $mode === 'balance' ? $due : null,
            'mop' => $mode === 'balance' && is_string($b['mop'] ?? null) ? mb_substr(trim($b['mop']), 0, 1000) : '',
            'qr' => $mode === 'balance' ? $qr : null,
            'at' => is_string($data['set_at'] ?? null) ? $data['set_at'] : null,
        ];
    }

    /** What closes every page but for "super": 'maintenance', 'ban', or null */
    public static function stop(array $mode): ?string
    {
        return in_array($mode['mode'], ['maintenance', 'ban'], true) ? $mode['mode'] : null;
    }

    /** Whether a balance is past its due date ($today: Y-m-d in the shop's time): new sign-ins are refused */
    public static function overdue(array $mode, string $today): bool
    {
        return $mode['mode'] === 'balance' && $mode['due'] !== null && strcmp($today, $mode['due']) > 0;
    }

    /** The payment QR's file, when the shop's balance has one */
    public static function qr_path(string $home, array $mode): ?string
    {
        if ($mode['qr'] === null) {
            return null;
        }
        $file = $home . '/run/modes/' . $mode['qr'];

        return is_file($file) ? $file : null;
    }

    /** For tests: this mode in place of the shop's file (null: the file again), and nothing read kept */
    public static function given(?array $data): void
    {
        self::$given = $data;
        self::$read = [];
    }
}

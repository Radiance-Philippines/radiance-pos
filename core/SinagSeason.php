<?php
namespace Radiance;

/**
 * Sinag's season (#220; owner, 2026-11-07: Sinag changes by season on its own, everywhere, with faces that suit the
 * costume): which costume Sinag wears today, from config/sinag-seasons.json. That file is an export
 * (tools/sinag/export.mjs) of radianceph's scripts/stickers (costumes.mjs, faces.mjs, calendar.json): radianceph is
 * the one source of the costumes, their faces and the calendar, and POS v3 only reads the export, never Node.
 *
 * The calendar's rule (owner, 2026-11-07: "Use that rule"), in Asia/Manila time, as radianceph's
 * scripts/stickers/calendar.mjs runs it (the reference; tests/fixtures/sinag-days.json holds its answer for every day
 * of the table's years, and tests/SinagSeasonTest checks this against it):
 *   1. a quiet day shows the plain Sinag (Undas Nov 1-2 in `quiet`; Holy Week Thursday to Saturday and the Eid days
 *      in this year's `years.<Y>.quiet`);
 *   2. otherwise every rule { id, from: "MM-DD", to: "MM-DD", rank } whose window holds the day matches (to before
 *      from runs over New Year); a `yearly` rule's window is this year's `years.<Y>.<id>` ([from, to]: Chinese New
 *      Year, graduation, Balik-Eskwela), skipped in a year without one;
 *   3. the highest rank wins (3 a day or two, 2 a week, 1 a month, 0 a season: Halloween Oct 31 over Tag-ulan), and
 *      on a tie the shorter window, then the earlier rule.
 * An id with no costume in the export is passed over; none at all is the plain Sinag ("sinag").
 *
 * A shop's .env SINAG_SEASON=off keeps the plain Sinag. On a local copy (ENV=local) only, SINAG_DATE=YYYY-MM-DD in
 * the .env or ?sinag_date=YYYY-MM-DD shows another day's Sinag, to check a season (never on a live or demo shop).
 * The Tutorials page, its offer and the videos are always the plain Sinag (modules/tutorials, tools/tutorials/kit.cjs).
 */
final class SinagSeason
{
    /** The export */
    public const FILE = __DIR__ . '/../config/sinag-seasons.json';
    /** The toast faces (data-face) */
    public const FACES = ['success', 'info', 'warning', 'danger'];
    /** The plain Sinag's own layers (public/images/sinag/<name>.webp), the names a face hides */
    public const BASE = ['ring', 'face', 'eye-l', 'eye-r', 'mouth', 'hand-l', 'hand-r'];
    /** A costume's layers, bottom to top (costumes.mjs); `decor` is left out under 56 px */
    public const LAYERS = ['behind', 'mid', 'features', 'hat', 'held', 'decor', 'front'];
    public const TZ = 'Asia/Manila';

    /** @var array<string, mixed>|null */
    private static ?array $config = null;
    private static ?string $today = null;
    private static bool $known = false;

    /** @return array<string, mixed> the export, read once */
    public static function config(): array
    {
        if (self::$config === null) {
            $data = json_decode((string) @file_get_contents(self::FILE), true);
            self::$config = is_array($data) ? $data : [];
        }

        return self::$config;
    }

    /** @return array<string, mixed>|null a season's layers and faces from the export */
    public static function season(string $slug): ?array
    {
        $season = self::config()['seasons'][$slug] ?? null;

        return is_array($season) ? $season : null;
    }

    /**
     * The hands' boxes on the art, in % of its square (left, top, width, height), as public/css/rpos-sinag.css places
     * them (radianceph's app/visuals/Sinag.tsx); a hand's height is its width times its picture's 69/69 and 69/68
     */
    public const HANDS = ['l' => [18.833, 56.333, 14.333, 14.333], 'r' => [66.917, 56.333, 14.167, 14.375]];

    /**
     * Which hand holds a costume's held prop (#221): 'l', 'r', 'both', or '' when it touches neither, by the hand
     * boxes its own box overlaps (its box from the export, its height from its picture's shape). sinag.php puts the
     * prop in that hand's box, so it moves with the hand (public/css/rpos-sinag-motion.css); a prop in both hands has
     * both hands bob together, upright, and the prop with them. Once a request per costume.
     */
    public static function held_by(string $slug): string
    {
        static $seen = [];
        if (array_key_exists($slug, $seen)) {
            return $seen[$slug];
        }
        $box = self::season($slug)['layers']['held'] ?? null;
        $size = is_array($box) && preg_match('/^[a-z0-9-]+$/', $slug) === 1 ? @getimagesize(__DIR__ . '/../public/images/sinag/seasons/' . $slug . '/held.webp') : false;
        if (!is_array($box) || !is_array($size) || (int) $size[0] <= 0) {
            return $seen[$slug] = '';
        }
        [$left, $top, $width] = array_map('floatval', array_values($box)) + [0.0, 0.0, 0.0];
        $height = $width * (int) $size[1] / (int) $size[0];
        $hands = [];
        foreach (self::HANDS as $side => [$hl, $ht, $hw, $hh]) {
            if ($left < $hl + $hw && $left + $width > $hl && $top < $ht + $hh && $top + $height > $ht) {
                $hands[] = $side;
            }
        }

        return $seen[$slug] = count($hands) === 2 ? 'both' : ($hands[0] ?? '');
    }

    /** A layer's address with its change time (rpos_asset), looked up once a request: a page has several Sinags */
    public static function src(string $path): string
    {
        static $seen = [];

        return $seen[$path] ??= rpos_asset($path);
    }

    /** The slug of today's season in this shop, or null for the plain Sinag (once a request) */
    public static function today(): ?string
    {
        if (!self::$known) {
            $asked = isset($_GET['sinag_date']) && is_string($_GET['sinag_date']) ? $_GET['sinag_date'] : null;
            self::$today = self::resolve(self::config(), $GLOBALS['rpos_env'] ?? [], defined('ENV') ? (string) ENV : 'live', $asked, new \DateTimeImmutable('now'));
            self::$known = true;
        }

        return self::$today;
    }

    /**
     * Today's season for a shop's settings: off when SINAG_SEASON=off; another day only on a local copy.
     * @param array<string, mixed> $config the export
     * @param array<string, string> $env the shop's .env
     */
    public static function resolve(array $config, array $env, string $mode, ?string $asked, \DateTimeImmutable $now): ?string
    {
        if (strtolower(trim((string) ($env['SINAG_SEASON'] ?? ''))) === 'off') {
            return null;
        }
        $calendar = is_array($config['calendar'] ?? null) ? $config['calendar'] : [];
        $zone = new \DateTimeZone(is_string($calendar['tz'] ?? null) ? $calendar['tz'] : self::TZ);
        $day = $now->setTimezone($zone);
        if ($mode === 'local') {
            foreach ([$asked, $env['SINAG_DATE'] ?? null] as $try) {
                if (is_string($try) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $try) === 1) {
                    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $try, $zone);
                    if ($parsed !== false && $parsed->format('Y-m-d') === $try) {
                        $day = $parsed;
                        break;
                    }
                }
            }
        }

        return self::pick($calendar, $day, array_keys(is_array($config['seasons'] ?? null) ? $config['seasons'] : []));
    }

    /**
     * The season on a day by the calendar's rule (radianceph's calendar.mjs, sinagOn): null for the plain Sinag.
     * @param array<string, mixed> $calendar
     * @param list<string>|null $ids the seasons that have a costume (null: any)
     */
    public static function pick(array $calendar, \DateTimeImmutable $day, ?array $ids = null): ?string
    {
        $md = $day->format('m-d');
        $year = $calendar['years'][$day->format('Y')] ?? [];
        $year = is_array($year) ? $year : [];
        foreach (array_merge(self::listed($calendar['quiet'] ?? []), self::listed($year['quiet'] ?? [])) as $quiet) {
            $window = self::window([$quiet['from'] ?? null, $quiet['to'] ?? null]);
            if ($window !== null && self::within($md, $window[0], $window[1])) {
                return null;
            }
        }
        $best = null;
        foreach (self::listed($calendar['rules'] ?? []) as $rule) {
            $id = $rule['id'] ?? null;
            if (!is_string($id) || $id === 'sinag' || ($ids !== null && !in_array($id, $ids, true))) {
                continue;
            }
            $window = self::window(!empty($rule['yearly']) ? ($year[$id] ?? null) : [$rule['from'] ?? null, $rule['to'] ?? null]);
            if ($window === null || !self::within($md, $window[0], $window[1])) {
                continue;
            }
            $rank = (int) ($rule['rank'] ?? 0);
            $len = self::length($window[0], $window[1]);
            if ($best === null || $rank > $best[1] || ($rank === $best[1] && $len < $best[2])) {
                $best = [$id, $rank, $len];
            }
        }

        return $best[0] ?? null;
    }

    /** Whether MM-DD is inside a window, from after to running across the new year */
    public static function within(string $md, string $from, string $to): bool
    {
        return $from <= $to ? ($md >= $from && $md <= $to) : ($md >= $from || $md <= $to);
    }

    /** A window's days, both ends counted, counted in 2001 as calendar.mjs counts them */
    public static function length(string $from, string $to): int
    {
        $n = static fn (string $md): int => intdiv(gmmktime(0, 0, 0, (int) substr($md, 0, 2), (int) substr($md, 3, 2), 2001), 86400);

        return $from <= $to ? $n($to) - $n($from) + 1 : 365 - ($n($from) - $n($to)) + 1;
    }

    /** Forgets the export and today's season (tests) */
    public static function reset(): void
    {
        self::$config = null;
        self::$today = null;
        self::$known = false;
    }

    /**
     * @param mixed $window [from, to]
     * @return array{0: string, 1: string}|null its from and to, when both are MM-DD
     */
    private static function window($window): ?array
    {
        if (!is_array($window) || count($window) !== 2) {
            return null;
        }
        [$from, $to] = array_values($window);
        foreach ([$from, $to] as $md) {
            if (!is_string($md) || preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D', $md) !== 1) {
                return null;
            }
        }

        return [$from, $to];
    }

    /**
     * @param mixed $list
     * @return list<array<string, mixed>> its entries that are objects
     */
    private static function listed($list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }
}

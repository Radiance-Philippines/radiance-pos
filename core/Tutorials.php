<?php
namespace Radiance;

/**
 * The tutorials (owner, 2026-10-25: "tutorial gifs / vids"; 2026-10-27: Sinag presents them, in the videos and on the
 * pages; #103): short videos of the everyday tasks, recorded on the local tutorial shop by tools/tutorials (SAMPLE data,
 * never a client's), Sinag saying each step in Taglish. Each is for the people with the module it shows (Grants), and
 * Sinag offers it on the pages it is about (modules/tutorials/views/offer.php). The videos and their posters:
 * public/images/tutorials/<id>.mp4|.jpg (images: the folder every shop already serves, deploy/tenant.sh).
 * Their words: language/<code>/rpos_tutorials_lang.php (title, a line, the steps).
 */
final class Tutorials
{
    /** id => [the module it needs ('' anyone signed in), the pages (modules) Sinag offers it on, its group] */
    public const ALL = [
        'benta' => ['sales', ['sales'], 'cashier'],
        'sc-pwd' => ['sales', ['sales'], 'cashier'],
        'return' => ['sales', ['sales'], 'cashier'],
        'cash-count' => ['cashups', ['cashups'], 'cashier'],
        'receiving' => ['receivings', ['receivings'], 'stock'],
        'supplier-order' => ['receivings', ['receivings', 'orders'], 'stock'],
        'update-stock' => ['items', ['items'], 'stock'],
        'bir-z' => ['reports', ['reports'], 'owner'],
        'chat' => ['', ['home'], 'team'],
    ];
    public const GROUPS = ['cashier', 'stock', 'owner', 'team'];

    /** The tutorials of the person (their modules), in the catalogue's order, the ones whose video is here */
    public static function for_person(object $db, int $person_id): array
    {
        return array_values(array_filter(array_keys(self::ALL), static fn (string $id): bool => self::video($id) !== null
            && (self::ALL[$id][0] === '' || Grants::has_module($db, $person_id, self::ALL[$id][0]))));
    }

    /** The person's tutorials about a page (module) */
    public static function on_page(object $db, int $person_id, string $module): array
    {
        return array_values(array_filter(self::for_person($db, $person_id), static fn (string $id): bool => in_array($module, self::ALL[$id][1], true)));
    }

    /** The video's path under public/, or null when it is not here (not recorded yet) */
    public static function video(string $id): ?string
    {
        return isset(self::ALL[$id]) && is_file(self::dir() . '/' . $id . '.mp4') ? 'images/tutorials/' . $id . '.mp4' : null;
    }

    public static function poster(string $id): ?string
    {
        return isset(self::ALL[$id]) && is_file(self::dir() . '/' . $id . '.jpg') ? 'images/tutorials/' . $id . '.jpg' : null;
    }

    /** A tutorial's language keys' stem: rpos_tutorial_<id with _> */
    public static function key(string $id): string
    {
        return 'rpos_tutorial_' . str_replace('-', '_', $id);
    }

    /**
     * Its steps, as Sinag says them in the video
     * @return list<string>
     */
    public static function steps(string $id): array
    {
        return array_values(array_filter(array_map('trim', explode('|', Lang::line(self::key($id) . '_steps'))), static fn (string $s): bool => $s !== ''));
    }

    private static function dir(): string
    {
        return dirname(__DIR__) . '/public/images/tutorials';
    }
}

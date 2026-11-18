<?php
namespace Radiance;

/**
 * Which kitchen station an item goes to (#392, docs/KITCHEN.md section 4.1; T9). The key is the item's category text
 * (`items.category`, free text, compared without case): each category has at most one route to a station
 * (rpos_kitchen_routes). A category with no route, or whose station is archived, goes to the shop's default station
 * (app_config kitchen_default_station) while one is set and active; with none it is not sent anywhere (a drink the
 * cashier hands over). A renamed category has no route until it is mapped again.
 * The Settings > Kitchen tab (modules/config) writes the stations and routes; Send to kitchen (T10) asks station_for().
 * Plain reads: no framework calls, tested on their own (tests/KitchenRoutingTest.php).
 */
final class KitchenRouting
{
    /** app_config: the station for categories with no route ('' or missing: unrouted categories are not sent) */
    public const DEFAULT_KEY = 'kitchen_default_station';

    /** A shop's active stations at most (a kitchen has a few; the list on the tab is a card each, not a table) */
    public const MAX_STATIONS = 20;

    /** The longest station name, in characters */
    public const NAME_MAX = 30;

    /**
     * The stations in the order set, active first
     * @return list<array{station_id: int, name: string, sort: int, copies: int, deleted: int}>
     */
    public static function stations(object $db, bool $with_archived = false): array
    {
        $rows = [];
        $where = $with_archived ? '' : 'WHERE deleted = 0';
        foreach ($db->select("SELECT station_id, name, sort, copies, deleted FROM {rpos_kitchen_stations} $where ORDER BY deleted, sort, station_id") as $row) {
            $rows[] = ['station_id' => (int) $row['station_id'], 'name' => (string) $row['name'], 'sort' => (int) $row['sort'],
                'copies' => (int) $row['copies'], 'deleted' => (int) $row['deleted']];
        }

        return $rows;
    }

    /** The default station's id while one is set and not archived, else null (unrouted categories are not sent) */
    public static function default_station(object $db): ?int
    {
        $id = (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => self::DEFAULT_KEY]) ?? '');
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }
        $found = $db->value('SELECT station_id FROM {rpos_kitchen_stations} WHERE station_id = :id AND deleted = 0', ['id' => (int) $id]);

        return $found === null ? null : (int) $found;
    }

    /**
     * The station a category goes to: its route's station while that is active, else the default station, else null (not
     * sent anywhere)
     */
    public static function station_for(object $db, string $category): ?int
    {
        $category = trim($category);
        if ($category !== '') {
            $routed = $db->value('SELECT s.station_id FROM {rpos_kitchen_routes} r JOIN {rpos_kitchen_stations} s ON s.station_id = r.station_id
                WHERE r.category = :c AND s.deleted = 0', ['c' => $category]);
            if ($routed !== null) {
                return (int) $routed;
            }
        }

        return self::default_station($db);
    }
}

<?php
namespace RposConfig;

require_once __DIR__ . '/Store.php';

use Radiance\KitchenRouting;

/**
 * Settings > Kitchen (#392, docs/KITCHEN.md section 4.1; T9): the writes of the stations, the category routes and the
 * default station, each with its activity line and in one transaction. The rules live here, so the web (Config) and a
 * paired device's Settings save go through the same ones. Nothing is ever deleted: a station is archived (and brought
 * back), a route is removed only by choosing "no station" for its category (the route row is the setting).
 * Reads and the routing itself: core/KitchenRouting.php. Tested in tests/KitchenSettingsTest.php.
 */
final class Kitchen_store
{
    /** Ticket copies a station prints, the most */
    public const COPIES_MAX = 5;

    /** The longest category text a route keys on (items.category is free text) */
    public const CATEGORY_MAX = 255;

    /**
     * A station's form checked: name (1 to 30 characters, not another station's) and copies (1 to 5). The errors are
     * field => language key.
     * @param callable(string): bool $taken whether another active station has this name
     * @return array{errors: array<string, string>, name: string, copies: int}
     */
    public static function parse(array $post, callable $taken): array
    {
        $errors = [];
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['name'] ?? '')));
        if ($name === '') {
            $errors['name'] = 'rpos_kitchen_err_name_required';
        } elseif (mb_strlen($name) > KitchenRouting::NAME_MAX) {
            $errors['name'] = 'rpos_kitchen_err_name_long';
        } elseif ($taken($name)) {
            $errors['name'] = 'rpos_kitchen_err_name_taken';
        }
        $copies_text = trim((string) ($post['copies'] ?? '1'));
        $copies = ctype_digit($copies_text) ? (int) $copies_text : 0;
        if ($copies < 1 || $copies > self::COPIES_MAX) {
            $errors['copies'] = 'rpos_kitchen_err_copies';
            $copies = 1;
        }

        return ['errors' => $errors, 'name' => $name, 'copies' => $copies];
    }

    /** @return array<string, mixed>|null the station (archived too), or null */
    public static function station(object $db, int $id): ?array
    {
        return $id > 0 ? $db->row('SELECT station_id, name, sort, copies, deleted FROM {rpos_kitchen_stations} WHERE station_id = :id', ['id' => $id]) : null;
    }

    /** Whether an active station other than $except has this name (without case) */
    public static function name_taken(object $db, string $name, ?int $except = null): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM {rpos_kitchen_stations} WHERE name = :n AND deleted = 0 AND station_id <> :id', ['n' => $name, 'id' => $except ?? 0]) > 0;
    }

    /** How many active stations there are */
    public static function active_count(object $db): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM {rpos_kitchen_stations} WHERE deleted = 0');
    }

    /**
     * A new station (at the end of the order) or $id renamed and its copies set. Null as the key of an error when the shop
     * already has the most active stations.
     * @return array{id: int|null, error: string|null}
     */
    public static function save_station(object $db, ?int $id, string $name, int $copies, ?int $person_id = null): array
    {
        return $db->transaction(static function ($db) use ($id, $name, $copies, $person_id): array {
            if ($id === null) {
                if (self::active_count($db) >= KitchenRouting::MAX_STATIONS) {
                    return ['id' => null, 'error' => 'rpos_kitchen_err_too_many'];
                }
                $sort = (int) $db->value('SELECT COALESCE(MAX(sort), -1) + 1 FROM {rpos_kitchen_stations} WHERE deleted = 0');
                $id = $db->insert('rpos_kitchen_stations', ['name' => $name, 'sort' => $sort, 'copies' => $copies, 'deleted' => 0]);
                \Radiance\Activity::log($db, 'kitchen.station_saved', 'rpos_kitchen_stations', $id, $name . ' · ' . $copies, null, ['name' => $name, 'copies' => $copies], $person_id);
            } else {
                $before = self::station($db, $id);
                $db->update('rpos_kitchen_stations', ['name' => $name, 'copies' => $copies], 'station_id = :id', ['id' => $id]);
                \Radiance\Activity::log($db, 'kitchen.station_saved', 'rpos_kitchen_stations', $id, $name . ' · ' . $copies,
                    $before === null ? null : ['name' => $before['name'], 'copies' => (int) $before['copies']], ['name' => $name, 'copies' => $copies], $person_id);
            }

            return ['id' => $id, 'error' => null];
        });
    }

    /**
     * A station archived (its routes are kept: they count for nothing while it is archived, and its categories go to the
     * default station), or brought back. Archiving the default station clears the default. Bringing one back needs its
     * name free and room for it.
     * @return string|null the language key of why not
     */
    public static function archive_station(object $db, int $id, bool $archived, ?int $person_id = null): ?string
    {
        return $db->transaction(static function ($db) use ($id, $archived, $person_id): ?string {
            $station = self::station($db, $id);
            if ($station === null) {
                return 'rpos_kitchen_err_missing';
            }
            if ((int) $station['deleted'] === ($archived ? 1 : 0)) {
                return null;
            }
            if (!$archived) {
                if (self::name_taken($db, (string) $station['name'], $id)) {
                    return 'rpos_kitchen_err_name_taken';
                }
                if (self::active_count($db) >= KitchenRouting::MAX_STATIONS) {
                    return 'rpos_kitchen_err_too_many';
                }
            }
            $sort = $archived ? (int) $station['sort'] : (int) $db->value('SELECT COALESCE(MAX(sort), -1) + 1 FROM {rpos_kitchen_stations} WHERE deleted = 0');
            $db->update('rpos_kitchen_stations', ['deleted' => $archived ? 1 : 0, 'sort' => $sort], 'station_id = :id', ['id' => $id]);
            if ($archived && (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => KitchenRouting::DEFAULT_KEY]) ?? '') === (string) $id) {
                self::write_default($db, '', $person_id);
            }
            \Radiance\Activity::log($db, 'kitchen.station_archived', 'rpos_kitchen_stations', $id, (string) $station['name'] . ' · ' . ($archived ? 'archived' : 'restored'), null, null, $person_id);

            return null;
        });
    }

    /** A station one place up or down among the active ones; false when it is not active or already at the end */
    public static function move_station(object $db, int $id, string $direction): bool
    {
        return (bool) $db->transaction(static function ($db) use ($id, $direction): bool {
            $ids = array_map(static fn (array $s): int => $s['station_id'], KitchenRouting::stations($db));
            $at = array_search($id, $ids, true);
            $to = $direction === 'up' ? $at - 1 : $at + 1;
            if ($at === false || $to < 0 || $to >= count($ids)) {
                return false;
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            foreach ($ids as $sort => $station_id) {
                $db->update('rpos_kitchen_stations', ['sort' => $sort], 'station_id = :id AND sort <> :s', ['id' => $station_id, 's' => $sort]);
            }

            return true;
        });
    }

    /**
     * A category sent to a station, or to none ($station_id null: the route is removed, the category goes to the default
     * station). The category must be one the shop's items use.
     * @return string|null the language key of why not
     */
    public static function set_route(object $db, string $category, ?int $station_id, ?int $person_id = null): ?string
    {
        $category = trim($category);
        if ($category === '' || mb_strlen($category) > self::CATEGORY_MAX
            || (int) $db->value('SELECT COUNT(*) FROM {items} WHERE deleted = 0 AND category = :c', ['c' => $category]) === 0) {
            return 'rpos_kitchen_err_category';
        }
        if ($station_id !== null) {
            $station = self::station($db, $station_id);
            if ($station === null || (int) $station['deleted'] === 1) {
                return 'rpos_kitchen_err_missing';
            }
        }

        return $db->transaction(static function ($db) use ($category, $station_id, $person_id): ?string {
            $route = $db->row('SELECT route_id, category, station_id FROM {rpos_kitchen_routes} WHERE category = :c', ['c' => $category]);
            if ($route === null && $station_id === null) {
                return null;
            }
            if ($route === null) {
                $db->insert('rpos_kitchen_routes', ['category' => $category, 'station_id' => $station_id]);
            } elseif ($station_id === null) {
                $db->exec('DELETE FROM {rpos_kitchen_routes} WHERE route_id = :id', ['id' => (int) $route['route_id']]);
            } elseif ((int) $route['station_id'] !== $station_id) {
                $db->update('rpos_kitchen_routes', ['station_id' => $station_id], 'route_id = :id', ['id' => (int) $route['route_id']]);
            } else {
                return null;
            }
            \Radiance\Activity::log($db, 'kitchen.route_set', 'rpos_kitchen_routes', $category, $category . ' → ' . ($station_id === null ? '-' : (string) $station_id),
                $route === null ? null : ['station_id' => (int) $route['station_id']], ['station_id' => $station_id], $person_id);

            return null;
        });
    }

    /**
     * The default station set (an active one's id) or cleared ('' or null).
     * @return string|null the language key of why not
     */
    public static function set_default(object $db, ?int $station_id, ?int $person_id = null): ?string
    {
        if ($station_id !== null) {
            $station = self::station($db, $station_id);
            if ($station === null || (int) $station['deleted'] === 1) {
                return 'rpos_kitchen_err_missing';
            }
        }
        self::write_default($db, $station_id === null ? '' : (string) $station_id, $person_id);

        return null;
    }

    private static function write_default(object $db, string $value, ?int $person_id): void
    {
        Store::save_config($db, [KitchenRouting::DEFAULT_KEY => $value], $person_id);
    }
}

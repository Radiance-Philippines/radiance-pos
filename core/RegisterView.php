<?php
namespace Radiance;

/**
 * How the Sales register shows the items (#188; owner, 2026-10-31: "in the settings page allow tile mode an owner /
 * admin can set default view. a person can set its own view."; dialog: "Item tiles to tap", "the list / tiles is on the
 * user profile"):
 *
 *   list   the register as it always was: find or scan an item, its lines in the table under the box
 *   tiles  the items as tiles to tap (Best sellers first, then the shop's categories), the sale's lines beside them
 *
 * Two places say which:
 *   app_config rpos_register_view             the shop's default, Configuration > General (the config grant: owner /
 *                                             admin); missing or anything else: list
 *   employees.register_view (0030)            a person's own, their Profile: '' = use the shop's default, list, tiles
 *
 * The person's own choice wins, then the shop's default, then list. Plain PHP, unit-tested (tests/RegisterViewTest).
 */
final class RegisterView
{
    public const LIST = 'list';
    public const TILES = 'tiles';
    /** a person's "Use the shop's default" (the column's default) */
    public const SHOP = '';

    /** the shop's default, in app_config */
    public const SHOP_KEY = 'rpos_register_view';
    /** a person's own, the employees column of migrations/0030 */
    public const COLUMN = 'register_view';

    /** The views, in the order they are offered */
    public const VIEWS = [self::LIST, self::TILES];

    /** The view a person sees: their own choice, else the shop's default, else List */
    public static function resolve(string $person, string $shop): string
    {
        if (in_array($person, self::VIEWS, true)) {
            return $person;
        }

        return self::shop_default($shop);
    }

    /** The shop's default as stored (anything that is not a view is List) */
    public static function shop_default(string $stored): string
    {
        return in_array($stored, self::VIEWS, true) ? $stored : self::LIST;
    }

    /** A person's own choice as stored ('' and anything that is not a view: the shop's default) */
    public static function own(string $stored): string
    {
        return in_array($stored, self::VIEWS, true) ? $stored : self::SHOP;
    }

    /** A posted choice for a person (list, tiles, or '' for the shop's default), or null when it is none of them */
    public static function person_choice(mixed $posted): ?string
    {
        if (!is_string($posted)) {
            return null;
        }

        return in_array($posted, [self::SHOP, self::LIST, self::TILES], true) ? $posted : null;
    }

    /**
     * A person's own choice, read from their employee row ('' when it is the shop's default, or the shop file has no
     * such column yet: an OSPOS database, a file before migrations/0030)
     */
    public static function stored(object $db, int $person_id): string
    {
        if ($person_id <= 0) {
            return self::SHOP;
        }
        try {
            return self::own((string) $db->value('SELECT ' . self::COLUMN . ' FROM {employees} WHERE person_id = :id', ['id' => $person_id]));
        } catch (\Throwable) {
            return self::SHOP;
        }
    }

    /** The view the register shows this person now */
    public static function of(object $db, int $person_id): string
    {
        return self::resolve(self::stored($db, $person_id), AppConfig::get(self::SHOP_KEY));
    }
}

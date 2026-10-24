<?php
namespace Radiance;

/**
 * Who may open what: OSPOS's {modules}, {permissions} and {grants} (RadOSPOS models/Module.php and
 * Employee::has_grant / has_module_grant), read as they are.
 */
final class Grants
{
    /**
     * The modules on a menu (Module::get_allowed_home_modules / _office_modules): granted to the person on that
     * menu group or on both, sort != 0, in sort order.
     * @return array<int, array{module_id: string, name_lang_key: string, desc_lang_key: string, sort: int}>
     */
    public static function menu(object $db, int $person_id, string $menu_group): array
    {
        $groups = $menu_group === 'office' ? ['office', 'both'] : ['home', 'both'];

        return $db->select(
            'SELECT m.module_id, m.name_lang_key, m.desc_lang_key, m.sort
             FROM {modules} m
             JOIN {permissions} p ON p.permission_id = m.module_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND g.menu_group IN (:g1, :g2) AND m.sort != 0
             ORDER BY m.sort ASC',
            ['person' => $person_id, 'g1' => $groups[0], 'g2' => $groups[1]]
        );
    }

    /**
     * menu(), with Home always first for a person who may open it (the "home" grant on any menu group). Home is the
     * dashboard (owner, 2026-10-24: "pls do not remove the home icon ... home / dashboard"); OSPOS puts an admin's
     * Home grant on the Office menu only, so on the main menu bar it was missing (alphaton, jvmpharmacy).
     * @return array<int, array{module_id: string, name_lang_key: string, desc_lang_key: string, sort: int}>
     */
    public static function menu_with_home(object $db, int $person_id, string $menu_group): array
    {
        $menu = self::menu($db, $person_id, $menu_group);
        if (in_array('home', array_column($menu, 'module_id'), true) || !self::has($db, $person_id, 'home')) {
            return $menu;
        }
        $home = $db->row("SELECT module_id, name_lang_key, desc_lang_key, sort FROM {modules} WHERE module_id = 'home'");
        if ($home !== null) {
            array_unshift($menu, $home);
        }

        return $menu;
    }

    /** Employee::has_grant: an exact permission */
    public static function has(object $db, int $person_id, string $permission_id): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = :person AND permission_id = :perm', ['person' => $person_id, 'perm' => $permission_id]) > 0;
    }

    /**
     * Employee::has_module_grant: a grant of any permission that belongs to the module (permissions.module_id). A
     * name prefix is not enough: "expenses_categories" starts with "expenses_", so the categories grant alone opened
     * Expenses (security, 2026-10-22); a grant of a permission that no longer exists counts for nothing.
     */
    public static function has_module(object $db, int $person_id, string $module_id): bool
    {
        return (int) $db->value(
            'SELECT COUNT(*) FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id WHERE g.person_id = :person AND p.module_id = :module',
            ['person' => $person_id, 'module' => $module_id]
        ) > 0;
    }
}

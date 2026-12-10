<?php
namespace Radiance;

/**
 * Who may open what: the shop's {modules}, {permissions} and {grants}, read as they are.
 */
final class Grants
{
    /**
     * "See the whole shop's sales" (#96; owner, 2026-10-25: "they should only be able to see their own sales at all
     * times"): a Radiance permission of the Reports module (migrations/0012), next to Reports > Transactions in
     * Employees > Permissions. Its module is Reports, not Sales: everyone it was given to already holds a Reports grant,
     * so it opens no module for anyone (has_module), and its name starts with "reports_", so a name-prefix module
     * check (LIKE 'sales%') never takes it for a Sales grant either.
     */
    public const SHOP_SALES = 'reports_sales_all';

    /**
     * Tables (#392, docs/KITCHEN.md section 3.6; migrations/0074): "Serve tables" opens, adds to, sends, moves, merges,
     * splits and closes a table's order, and "Void sent items" cancels an order or a line already sent to the kitchen. Both
     * are permissions of the Sales module (the Register's), given on top of `sales` (Employee_rules::NEEDS), and offered
     * while the shop uses tables (its Table switch on, and the admin's `tables` feature, core/Features).
     */
    public const TABLES_SERVE = 'tables_serve';
    public const TABLES_VOID = 'tables_void';

    /**
     * Where each module shows (owner, 2026-10-31, #177: "Automatic", the same for everyone): the everyday screens on
     * Home, the shop's own running in Office; Home itself on both; a module not listed here where its grant says. The
     * menus place a module by this, never by a grant's stored menu_group (owner, 2026-11-09: Expense types showed on
     * /test's main menu, "dapat nasa office yun eh", "naka ilang sabe na ako": grants saved before #177, or brought in
     * from an old shop, kept their old groups); migrations/0044 writes the stored groups to match, for the devices.
     * Reports is on both (owner, 2026-11-18, "baka magulat ang mga tao": it left the main menu at the #177 upgrade);
     * migrations/0073 writes that to the stored groups.
     */
    public const MENU_MAP = [
        'home' => 'both', 'office' => 'home',
        'sales' => 'home', 'cashups' => 'home', 'giftcards' => 'home', 'customers' => 'home', 'items' => 'home', 'item_kits' => 'home',
        'suppliers' => 'home', 'receivings' => 'home', 'expenses' => 'home', 'messages' => 'home',
        'reports' => 'both', 'employees' => 'office', 'config' => 'office', 'taxes' => 'office', 'notices' => 'office',
        'expenses_categories' => 'office', 'attributes' => 'office',
        // the Kitchen screen (#392): an operational screen, so Home, like the Register; a kitchen-only person lands on it
        'kitchen' => 'home',
    ];

    /**
     * Whether a person sees the whole shop's sales (#96): the super user (Radiance support, core/Support) always, anyone
     * else with SHOP_SALES. Everyone
     * else sees only the sales they rang up themselves (sales.employee_id): on Home, in Daily Sales, the reports, the BIR
     * forms and a co-worker's card.
     */
    public static function shop_sales(object $db, int $person_id): bool
    {
        return Support::is($db, $person_id) || self::has($db, $person_id, self::SHOP_SALES);
    }

    /** Whether $viewer sees $person's sales figures (#96: a co-worker's card): their own always, another's with shop_sales */
    public static function sees_sales_of(object $db, int $viewer, int $person): bool
    {
        return $viewer === $person || self::shop_sales($db, $viewer);
    }

    /**
     * The modules on a menu (Module::get_allowed_home_modules / _office_modules): granted to the person, placed on
     * that menu or on both by MENU_MAP (a module it doesn't list: by its grant's menu_group), sort != 0, in sort order.
     * @return array<int, array{module_id: string, name_lang_key: string, desc_lang_key: string, sort: int}>
     */
    public static function menu(object $db, int $person_id, string $menu_group): array
    {
        $groups = $menu_group === 'office' ? ['office', 'both'] : ['home', 'both'];

        $rows = $db->select(
            'SELECT m.module_id, m.name_lang_key, m.desc_lang_key, m.sort, g.menu_group
             FROM {modules} m
             JOIN {permissions} p ON p.permission_id = m.module_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND m.sort != 0
             ORDER BY m.sort ASC',
            ['person' => $person_id]
        );
        $menu = [];
        foreach ($rows as $row) {
            // a module of a feature the admin has off for the shop (#326, core/Features) is on no menu, its grant kept
            if (!Features::module_on((string) $row['module_id'])) {
                continue;
            }
            if (in_array(self::MENU_MAP[(string) $row['module_id']] ?? (string) $row['menu_group'], $groups, true)) {
                unset($row['menu_group']);
                $menu[] = $row;
            }
        }

        // item attributes leave the menu unless Radiance support turned them on for the shop (#155)
        return ItemAttributes::shown() ? $menu : array_values(array_filter($menu, static fn (array $m): bool => $m['module_id'] !== 'attributes'));
    }

    /**
     * menu(), with Home always first for a person who may open it (the "home" grant on any menu group). Home is the
     * dashboard (owner, 2026-10-24: "pls do not remove the home icon ... home / dashboard"); a shop's data may hold an
     * admin's Home grant on the Office menu only, so on the main menu bar it was missing (alphaton, jvmpharmacy).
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

    /**
     * Employee::has_grant: an exact permission. Read once a request per person and permission (#330: \Db::memo(), until
     * anything is written, so a grant given or taken in the same request is seen). A permission of a feature the admin
     * has off for the shop (#326, core/Features) is held by no one while it's off: the grant is kept as it is
     */
    public static function has(object $db, int $person_id, string $permission_id): bool
    {
        if (!Features::permission_on($permission_id)) {
            return false;
        }

        return \Db::kept($db, 'grants.has:' . $person_id . ':' . $permission_id, static fn (object $db): bool
            => (int) $db->value('SELECT COUNT(*) FROM {grants} WHERE person_id = :person AND permission_id = :perm', ['person' => $person_id, 'perm' => $permission_id]) > 0);
    }

    /**
     * Employee::has_module_grant: a grant of any permission that belongs to the module (permissions.module_id). A
     * name prefix is not enough: "expenses_categories" starts with "expenses_", so the categories grant alone opened
     * Expenses (security, 2026-10-22); a grant of a permission that no longer exists counts for nothing. Read once a
     * request per person and module, as has(). A module of a feature the admin has off (#326) is no one's while it's off.
     */
    public static function has_module(object $db, int $person_id, string $module_id): bool
    {
        if (!Features::module_on($module_id)) {
            return false;
        }

        return \Db::kept($db, 'grants.module:' . $person_id . ':' . $module_id, static fn (object $db): bool => (int) $db->value(
            // an archived stock location's permission (#123: kept, for its reports) opens nothing
            'SELECT COUNT(*) FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id LEFT JOIN {stock_locations} l ON l.location_id = p.location_id
             WHERE g.person_id = :person AND p.module_id = :module AND (p.location_id IS NULL OR l.deleted = 0)',
            ['person' => $person_id, 'module' => $module_id]
        ) > 0);
    }
}

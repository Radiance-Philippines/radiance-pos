<?php
use PHPUnit\Framework\TestCase;

/*
 * core/Grants::menu_with_home: the menu bar always starts with Home (the dashboard) for a person who may open it,
 * also when their Home grant sits on the Office menu, the install's default for an admin (owner, 2026-10-24: "pls do not
 * remove the home icon"). core/Grants::shop_sales / sees_sales_of: who sees the whole shop's sales (#96).
 * core/Grants::menu places every module by MENU_MAP (#177), whatever group its grant holds (owner, 2026-11-09: Expense
 * types on /test's main menu); migrations/0044 writes the stored groups to match and gives Office to whoever holds a
 * module that shows there.
 */
require_once __DIR__ . '/PeopleShopTest.php';

final class GrantsMenuTest extends TestCase
{
    public function testHomeIsOnTheMenuBarWhereverTheGrantSits(): void
    {
        [$db, $file] = rpos_people_test_shop('grants_menu');
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            // the manager's Home grant on both menus: once, first
            $this->assertSame('home', $ids(Radiance\Grants::menu_with_home($db, 3, 'home'))[0]);
            $this->assertSame(1, count(array_keys($ids(Radiance\Grants::menu_with_home($db, 3, 'home')), 'home')));
            // on the Office menu only (alphaton's super): Home is placed on both by MENU_MAP, still first on the main bar
            $db->exec("UPDATE {grants} SET menu_group = 'office' WHERE person_id = 3 AND permission_id = 'home'");
            $menu = $ids(Radiance\Grants::menu_with_home($db, 3, 'home'));
            $this->assertSame('home', $menu[0]);
            $this->assertSame(1, count(array_keys($menu, 'home')));
            // no Home grant: no Home
            $db->exec("DELETE FROM {grants} WHERE person_id = 3 AND permission_id = 'home'");
            $this->assertNotContains('home', $ids(Radiance\Grants::menu_with_home($db, 3, 'home')));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    /** #155: item attributes leave the menu (and the employee form) unless Radiance support turned them on */
    public function testItemAttributesAreOnTheMenuOnlyWhenTheShopShowsThem(): void
    {
        [$db, $file] = rpos_people_test_shop('grants_attributes');
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            $db->insert('modules', ['name_lang_key' => 'module_attributes', 'desc_lang_key' => 'module_attributes_desc', 'sort' => 25, 'module_id' => 'attributes']);
            $db->insert('permissions', ['permission_id' => 'attributes', 'module_id' => 'attributes']);
            $db->insert('grants', ['permission_id' => 'attributes', 'person_id' => 3, 'menu_group' => 'office']);
            Radiance\AppConfig::set_all([]);
            $this->assertNotContains('attributes', $ids(Radiance\Grants::menu($db, 3, 'office')));
            Radiance\AppConfig::set_all([Radiance\ItemAttributes::KEY => '1']);
            $this->assertContains('attributes', $ids(Radiance\Grants::menu($db, 3, 'office')));
        } finally {
            Radiance\AppConfig::set_all([]);
            rpos_people_test_drop($file);
        }
    }

    /** #177 and 2026-11-09: a module is where MENU_MAP puts it, whatever group its grant was saved with */
    public function testEachModuleIsWhereMenuMapPutsItWhateverItsGrantSays(): void
    {
        [$db, $file] = rpos_people_test_shop('grants_menu_map');
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            $db->insert('modules', ['name_lang_key' => 'module_expenses_categories', 'desc_lang_key' => 'module_expenses_categories_desc', 'sort' => 115, 'module_id' => 'expenses_categories']);
            $db->insert('permissions', ['permission_id' => 'expenses_categories', 'module_id' => 'expenses_categories']);
            // as the /test build brought them in: Expense types, Settings and Employees saved on the main menu, Sales on Office
            $db->insert('grants', ['permission_id' => 'expenses_categories', 'person_id' => 3, 'menu_group' => 'home']);
            $db->exec("UPDATE {grants} SET menu_group = 'home' WHERE person_id = 1 AND permission_id IN ('config', 'employees')");
            $db->exec("UPDATE {grants} SET menu_group = 'office' WHERE person_id = 1 AND permission_id = 'sales'");
            $home = $ids(Radiance\Grants::menu($db, 3, 'home'));
            $this->assertNotContains('expenses_categories', $home);
            $this->assertContains('expenses_categories', $ids(Radiance\Grants::menu($db, 3, 'office')));
            $home = $ids(Radiance\Grants::menu($db, 1, 'home'));
            foreach (['config', 'employees'] as $module) {
                $this->assertNotContains($module, $home, $module);
                $this->assertContains($module, $ids(Radiance\Grants::menu($db, 1, 'office')), $module);
            }
            $this->assertContains('sales', $home);
            $this->assertContains('office', $home, 'the Office tile on the main menu');
            $this->assertNotContains('sales', $ids(Radiance\Grants::menu($db, 1, 'office')));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    /** #390: Reports is on the main menu AND in Office for whoever holds it, on neither for whoever does not */
    public function testReportsShowsOnTheMainMenuAndInOffice(): void
    {
        [$db, $file] = rpos_people_test_shop('grants_reports_both');
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            $this->assertSame('both', Radiance\Grants::MENU_MAP['reports']);
            foreach ([1, 2, 3] as $person) {
                $this->assertContains('reports', $ids(Radiance\Grants::menu($db, $person, 'home')), 'main menu, person ' . $person);
                $this->assertContains('reports', $ids(Radiance\Grants::menu($db, $person, 'office')), 'Office, person ' . $person);
            }
            $this->assertNotContains('reports', $ids(Radiance\Grants::menu($db, 4, 'home')));
            $this->assertNotContains('reports', $ids(Radiance\Grants::menu($db, 4, 'office')));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    /** migrations/0044: the stored groups as MENU_MAP's, Office given with an Office module, nothing else touched */
    public function testTheMigrationWritesTheStoredGroupsAndGivesOffice(): void
    {
        [$db, $file] = rpos_people_test_shop('grants_menu_migration');
        try {
            $db->insert('modules', ['name_lang_key' => 'module_expenses_categories', 'desc_lang_key' => 'module_expenses_categories_desc', 'sort' => 115, 'module_id' => 'expenses_categories']);
            $db->insert('permissions', ['permission_id' => 'expenses_categories', 'module_id' => 'expenses_categories']);
            $db->exec("DELETE FROM {grants} WHERE person_id = 3 AND permission_id = 'office'");
            $db->insert('grants', ['permission_id' => 'expenses_categories', 'person_id' => 3, 'menu_group' => 'home']);
            $db->exec("UPDATE {grants} SET menu_group = 'office' WHERE permission_id = 'home'");
            $parts = $db->select("SELECT person_id, permission_id, menu_group FROM {grants} WHERE menu_group = '--' ORDER BY person_id, permission_id");
            $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
            $sql = (string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0044_menu_groups.sql'));
            $db->pdo()->exec($sql);
            // 0073 (#390) then puts Reports on both, as MENU_MAP says; a part's grant stays '--'
            $sql73 = (string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0073_reports_both.sql'));
            $db->pdo()->exec($sql73);
            foreach ($db->select("SELECT g.permission_id, g.menu_group FROM {grants} g JOIN {modules} m ON m.module_id = g.permission_id") as $row) {
                $this->assertSame(Radiance\Grants::MENU_MAP[$row['permission_id']] ?? $row['menu_group'], $row['menu_group'], $row['permission_id']);
            }
            $this->assertSame('home', $db->value("SELECT menu_group FROM {grants} WHERE person_id = 3 AND permission_id = 'office'"), 'Office given with Expense types');
            $this->assertSame($parts, $db->select("SELECT person_id, permission_id, menu_group FROM {grants} WHERE menu_group = '--' ORDER BY person_id, permission_id"), 'the parts\' grants untouched');
            // run again: nothing more to do
            $before = $db->select('SELECT * FROM {grants} ORDER BY person_id, permission_id');
            $db->pdo()->exec($sql);
            $db->pdo()->exec($sql73);
            $this->assertSame($before, $db->select('SELECT * FROM {grants} ORDER BY person_id, permission_id'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function testWhoSeesTheShopsSalesAndAWorkmatesSales(): void
    {
        // #96: super, the admin and the manager (given it by migrations/0012) see the shop's sales; the cashier their own
        [$db, $file] = rpos_people_test_shop('grants_shop_sales');
        try {
            $this->assertSame([true, true, true, false, false], array_map(static fn (int $id): bool => Radiance\Grants::shop_sales($db, $id), [1, 2, 3, 4, 99]));
            // a co-worker's card: the cashier sees their own sales only, the manager anyone's
            $this->assertTrue(Radiance\Grants::sees_sales_of($db, 4, 4));
            $this->assertFalse(Radiance\Grants::sees_sales_of($db, 4, 3));
            $this->assertTrue(Radiance\Grants::sees_sales_of($db, 3, 4));
            // a permission of Reports, given only to people who already open Reports (Transactions): it opens no
            // module for anyone (the cashier still has no Reports)
            $this->assertSame('reports', $db->value('SELECT module_id FROM {permissions} WHERE permission_id = :p', ['p' => Radiance\Grants::SHOP_SALES]));
            foreach ([1, 2, 3] as $id) {
                $this->assertTrue(Radiance\Grants::has($db, $id, 'reports_sales'), (string) $id);
            }
            $this->assertFalse(Radiance\Grants::has_module($db, 4, 'reports'));
            // given by hand (Employees > Permissions), the cashier sees everyone's
            $db->insert('grants', ['permission_id' => Radiance\Grants::SHOP_SALES, 'person_id' => 4, 'menu_group' => '--']);
            $this->assertTrue(Radiance\Grants::shop_sales($db, 4));
            $this->assertTrue(Radiance\Grants::sees_sales_of($db, 4, 3));
            // super always, even without the row
            $db->exec('DELETE FROM {grants} WHERE person_id = 1 AND permission_id = :p', ['p' => Radiance\Grants::SHOP_SALES]);
            $this->assertTrue(Radiance\Grants::shop_sales($db, 1));
        } finally {
            rpos_people_test_drop($file);
        }
    }
}

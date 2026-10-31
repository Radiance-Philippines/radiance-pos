<?php
use PHPUnit\Framework\TestCase;

/*
 * core/Grants::menu_with_home: the menu bar always starts with Home (the dashboard) for a person who may open it,
 * also when their Home grant sits on the Office menu, the install's default for an admin (owner, 2026-10-24: "pls do not
 * remove the home icon"). core/Grants::shop_sales / sees_sales_of: who sees the whole shop's sales (#96).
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
            // on the Office menu only (alphaton's super): Home still leads the main menu bar
            $db->exec("UPDATE {grants} SET menu_group = 'office' WHERE person_id = 3 AND permission_id = 'home'");
            $this->assertNotContains('home', $ids(Radiance\Grants::menu($db, 3, 'home')));
            $menu = $ids(Radiance\Grants::menu_with_home($db, 3, 'home'));
            $this->assertSame('home', $menu[0]);
            $this->assertSame($ids(Radiance\Grants::menu($db, 3, 'home')), array_slice($menu, 1));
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

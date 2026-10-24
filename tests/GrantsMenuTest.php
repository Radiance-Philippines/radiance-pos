<?php
use PHPUnit\Framework\TestCase;

/*
 * core/Grants::menu_with_home: the menu bar always starts with Home (the dashboard) for a person who may open it,
 * also when their Home grant sits on the Office menu, OSPOS's own default for an admin (owner, 2026-10-24: "pls do not
 * remove the home icon").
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
}

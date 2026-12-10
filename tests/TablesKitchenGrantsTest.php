<?php
use PHPUnit\Framework\TestCase;
use Radiance\Features;
use Radiance\Grants;

/*
 * The features `tables` and `kitchen`, and their grants (#392, tables and kitchen T4; docs/KITCHEN.md sections 3.6 and 9):
 * - tables_serve and tables_void are permissions of the Sales module, kitchen is a module of its own on Home;
 * - a grant not held is not held; with the feature off the grant counts for nothing (kept, never deleted) and the menu
 *   entry is gone; the Permissions tab offers the table grants only while the shop uses tables (the admin's feature on and
 *   its own Table switch on), the Kitchen module while the feature is on;
 * - Employees > Permissions: the switches, what each needs (Sales), the words in English and Filipino (the owner's terms
 *   Mesa and Kahera; "po" only in a sentence to a person, never on a label);
 * - a shop with both features off sees none of it: the menus, the grants and the settings read as they did before.
 * The addresses over HTTP and a paired device's pull (features.off): tests/FeaturesHttpTest.php.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';

final class TablesKitchenGrantsTest extends TestCase
{
    protected function setUp(): void
    {
        Features::given(null);
        Radiance\AppConfig::set_all([]);
    }

    protected function tearDown(): void
    {
        Features::given(null);
        Radiance\AppConfig::set_all([]);
    }

    /** @return array{0: Db, 1: string} the people test shop with migration 0074's rows; the admin (2) holds Kitchen and both table grants, the cashier (4) none */
    private static function shop(): array
    {
        [$db, $file] = rpos_people_test_shop('tables_kitchen_' . bin2hex(random_bytes(3)));
        $db->insert('modules', ['name_lang_key' => 'module_kitchen', 'desc_lang_key' => 'module_kitchen_desc', 'sort' => 75, 'module_id' => 'kitchen']);
        $db->insert('permissions', ['permission_id' => 'kitchen', 'module_id' => 'kitchen']);
        $db->insert('permissions', ['permission_id' => Grants::TABLES_SERVE, 'module_id' => 'sales']);
        $db->insert('permissions', ['permission_id' => Grants::TABLES_VOID, 'module_id' => 'sales']);
        $db->insert('grants', ['permission_id' => 'kitchen', 'person_id' => 2, 'menu_group' => 'home']);
        $db->insert('grants', ['permission_id' => Grants::TABLES_SERVE, 'person_id' => 2, 'menu_group' => '--']);
        $db->insert('grants', ['permission_id' => Grants::TABLES_VOID, 'person_id' => 2, 'menu_group' => '--']);
        // Johanna (4), the cashier: Sales, and tables_serve only
        $db->insert('grants', ['permission_id' => Grants::TABLES_SERVE, 'person_id' => 4, 'menu_group' => '--']);

        return [$db, $file];
    }

    public function test_the_two_features_are_ones_the_admin_may_switch_and_each_map_names_them(): void
    {
        $this->assertContains('tables', Features::MAY_BE_OFF);
        $this->assertContains('kitchen', Features::MAY_BE_OFF);
        $this->assertSame(['kitchen'], Features::MODULES['kitchen']);
        $this->assertSame('tables', Features::PERMISSIONS[Grants::TABLES_SERVE]);
        $this->assertSame('tables', Features::PERMISSIONS[Grants::TABLES_VOID]);
        $this->assertSame('kitchen', Features::ROUTES['kitchen']);
        $this->assertSame('tables', Features::TABS['table']);
        $this->assertSame('tables', Features::SWITCHES['dinner_table_enable']);
        $this->assertSame('tables', Features::TABLES['dinner_tables']);
        $this->assertSame('tables', Features::TABLES['rpos_table_areas']);
        $this->assertSame('home', Grants::MENU_MAP['kitchen'], 'the Kitchen is on Home');
        $this->assertSame('tables_serve', Grants::TABLES_SERVE);
        $this->assertSame('tables_void', Grants::TABLES_VOID);
        // an address of the Kitchen: refused while it is off, and only then; the other features' addresses are untouched
        $this->assertNull(Features::route_off('kitchen', 'index'));
        Features::given(['kitchen']);
        $this->assertSame('kitchen', Features::route_off('kitchen', 'index'));
        $this->assertNull(Features::route_off('sales', 'index'));
        Features::given(['tables']);
        $this->assertSame('tables', Features::route_off('config', 'save_tables'));
        $this->assertNull(Features::route_off('kitchen', 'index'), 'the kitchen does not need tables');
        $this->assertNull(Features::route_off('config', 'save_general'));
    }

    public function test_a_grant_not_held_is_not_held_and_the_kitchen_is_on_home_only(): void
    {
        [$db, $file] = self::shop();
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            // the cashier holds tables_serve, not tables_void, not the Kitchen
            $this->assertTrue(Grants::has($db, 4, Grants::TABLES_SERVE));
            $this->assertFalse(Grants::has($db, 4, Grants::TABLES_VOID), 'not held');
            $this->assertFalse(Grants::has($db, 4, 'kitchen'), 'not held');
            $this->assertFalse(Grants::has_module($db, 4, 'kitchen'));
            $this->assertNotContains('kitchen', $ids(Grants::menu($db, 4, 'home')), 'no Kitchen for her');
            // the admin holds all three: Kitchen on Home, never in Office
            foreach ([Grants::TABLES_SERVE, Grants::TABLES_VOID, 'kitchen'] as $permission) {
                $this->assertTrue(Grants::has($db, 2, $permission), $permission);
            }
            $this->assertTrue(Grants::has_module($db, 2, 'kitchen'));
            $this->assertContains('kitchen', $ids(Grants::menu($db, 2, 'home')));
            $this->assertNotContains('kitchen', $ids(Grants::menu($db, 2, 'office')));
            // even a grant saved with the Office group sits on Home (MENU_MAP places it)
            $db->exec("UPDATE {grants} SET menu_group = 'office' WHERE person_id = 2 AND permission_id = 'kitchen'");
            $this->assertContains('kitchen', $ids(Grants::menu($db, 2, 'home')));
            $this->assertNotContains('kitchen', $ids(Grants::menu($db, 2, 'office')));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_off_the_menu_entry_and_the_grants_go_and_are_kept_for_when_they_are_back(): void
    {
        [$db, $file] = self::shop();
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            $held = static fn (int $person): array => array_column($db->select('SELECT permission_id FROM {grants} WHERE person_id = :p ORDER BY permission_id', ['p' => $person]), 'permission_id');
            $before = [$held(2), $held(4)];

            Features::given(['kitchen']);
            $this->assertNotContains('kitchen', $ids(Grants::menu($db, 2, 'home')), 'the menu is hidden');
            $this->assertFalse(Grants::has_module($db, 2, 'kitchen'));
            $this->assertFalse(Grants::has($db, 2, 'kitchen'));
            $this->assertTrue(Grants::has($db, 2, Grants::TABLES_SERVE), 'the tables are on');
            $this->assertContains('sales', $ids(Grants::menu($db, 2, 'home')));

            Features::given(['tables']);
            $this->assertFalse(Grants::has($db, 2, Grants::TABLES_SERVE), 'tables off: not held');
            $this->assertFalse(Grants::has($db, 2, Grants::TABLES_VOID));
            $this->assertFalse(Grants::has($db, 4, Grants::TABLES_SERVE));
            $this->assertTrue(Grants::has_module($db, 2, 'sales'), 'the Register is the core');
            $this->assertContains('kitchen', $ids(Grants::menu($db, 2, 'home')), 'the kitchen needs no tables');

            Features::given(['tables', 'kitchen']);
            $this->assertSame($before, [$held(2), $held(4)], 'nothing was deleted');
            Features::given(null);
            $this->assertTrue(Grants::has($db, 2, Grants::TABLES_VOID), 'back as they were');
            $this->assertTrue(Grants::has_module($db, 2, 'kitchen'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_the_permissions_tab_offers_them_only_while_the_shop_uses_them(): void
    {
        [$db, $file] = self::shop();
        try {
            $store = new Employee_store($db);
            // tables: the admin has it on, the shop's Table switch decides
            Radiance\AppConfig::set_all([]);
            $offered = $store->offered_permissions();
            foreach ([Grants::TABLES_SERVE, Grants::TABLES_VOID] as $permission) {
                $this->assertArrayNotHasKey($permission, $offered, $permission . ': the shop has tables off');
            }
            $this->assertArrayHasKey('kitchen', $offered);
            Radiance\AppConfig::set_all(['dinner_table_enable' => '1']);
            $offered = $store->offered_permissions();
            $this->assertSame('sales', $offered[Grants::TABLES_SERVE]);
            $this->assertSame('sales', $offered[Grants::TABLES_VOID]);
            // the admin off: the shop's own switch reads as off, whatever it says; the value is kept
            Features::given(['tables']);
            $offered = $store->offered_permissions();
            $this->assertArrayNotHasKey(Grants::TABLES_SERVE, $offered);
            $this->assertArrayNotHasKey(Grants::TABLES_VOID, $offered);
            $this->assertSame('0', Radiance\AppConfig::get('dinner_table_enable'));
            Features::given(['kitchen']);
            $this->assertArrayNotHasKey('kitchen', $store->offered_permissions());
            $this->assertNotContains('kitchen', array_column($store->modules(), 'module_id'));
            Features::given(null);
            $this->assertContains('kitchen', array_column($store->modules(), 'module_id'));
            $this->assertSame('1', Radiance\AppConfig::get('dinner_table_enable'), 'the shop\'s own choice is back');

            // a save of the tab while they are not offered keeps what the person holds (tables off: Johanna's tables_serve)
            Radiance\AppConfig::set_all([]);
            $offered = $store->offered_permissions();
            $tree = Employee_rules::tree($store->modules(), array_map(static fn ($p, $m): array => ['permission_id' => (string) $p, 'module_id' => $m], array_keys($offered), $offered),
                $store->grants(4), $store->grants(1), true, static fn (string $id): ?string => $id);
            $saved = Employee_rules::parse_grants(['grants' => ['sales', 'sales_stock'], 'branches_mode' => 'parts'], $tree, $store->grants(4), $store->permissions());
            $this->assertSame([], $saved['errors']);
            $this->assertArrayHasKey(Grants::TABLES_SERVE, $saved['grants'], 'kept');
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_the_switches_sit_under_selling_and_need_the_register(): void
    {
        $this->assertContains(Grants::TABLES_SERVE, Employee_rules::GROUPS['selling']);
        $this->assertContains(Grants::TABLES_VOID, Employee_rules::GROUPS['selling']);
        $this->assertContains('kitchen', Employee_rules::GROUPS['selling']);
        $this->assertSame('sales', Employee_rules::NEEDS[Grants::TABLES_SERVE]);
        $this->assertSame('sales', Employee_rules::NEEDS[Grants::TABLES_VOID]);
        $this->assertSame('home', Employee_rules::MENU_MAP['kitchen']);
    }

    /** @return array<string, string> a language file's lines */
    private static function lines(string $code, string $file): array
    {
        $lang = [];
        include dirname(__DIR__) . '/language/' . $code . '/' . $file . '_lang.php';

        return $lang;
    }

    public function test_the_words_are_in_both_languages_with_the_owners_terms(): void
    {
        $keys = [
            'rpos_people' => ['rpos_people_perm_tables_serve', 'rpos_people_perm_tables_serve_help', 'rpos_people_perm_tables_void', 'rpos_people_perm_tables_void_help', 'rpos_people_perm_kitchen', 'rpos_people_perm_kitchen_help'],
            'module' => ['module_kitchen', 'module_kitchen_desc'],
            'rpos_features' => ['rpos_features_name_tables', 'rpos_features_name_kitchen'],
            'rpos_kitchen' => ['rpos_kitchen_soon'],
        ];
        foreach ($keys as $file => $names) {
            $en = self::lines('en-US', $file);
            $tl = self::lines('tl-PH', $file);
            foreach ($names as $key) {
                $this->assertNotSame('', trim($en[$key] ?? ''), 'en-US ' . $key);
                $this->assertNotSame('', trim($tl[$key] ?? ''), 'tl-PH ' . $key);
                $this->assertNotSame($en[$key], $tl[$key], $key . ' is translated');
                // never "Tagalog" or "Taglish"; no old-POS name
                $this->assertDoesNotMatchRegularExpression('/tagalog|taglish/i', $tl[$key], $key);
            }
        }
        $tl = self::lines('tl-PH', 'rpos_people');
        $features = self::lines('tl-PH', 'rpos_features');
        // the owner's terms: Mesa for a table, Kahera for the Register; Kusina for the kitchen (a draft, "to confirm" in KITCHEN.md 2.4)
        $this->assertStringContainsString('mesa', mb_strtolower($tl['rpos_people_perm_tables_serve']));
        $this->assertStringContainsString('Kahera', $tl['rpos_people_perm_tables_serve_help']);
        $this->assertStringContainsString('mesa', mb_strtolower($features['rpos_features_name_tables']));
        $this->assertStringContainsString('Kusina', $features['rpos_features_name_kitchen']);
        $this->assertStringContainsString('Kusina', self::lines('tl-PH', 'module')['module_kitchen']);
        // "po" never on a label (a switch's name, a module's name, a feature's name)
        foreach (['rpos_people_perm_tables_serve', 'rpos_people_perm_tables_void', 'rpos_people_perm_kitchen'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\bpo\b/iu', $tl[$key], $key);
        }
        foreach (['module_kitchen'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\bpo\b/iu', self::lines('tl-PH', 'module')[$key], $key);
        }
        foreach (['rpos_features_name_tables', 'rpos_features_name_kitchen'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\bpo\b/iu', $features[$key], $key);
        }
        // the Filipino lines keep the same words as the English ones for a person to read: no "cashier" or "puwede" (FILIPINO_BLUEPRINT)
        foreach (['rpos_people_perm_tables_serve_help', 'rpos_people_perm_tables_void_help', 'rpos_people_perm_kitchen_help'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\bcashiers?\b/iu', $tl[$key], $key);
        }
    }

    public function test_with_both_features_off_a_shop_sees_none_of_them(): void
    {
        [$db, $file] = self::shop();
        try {
            Features::given(['tables', 'kitchen']);
            Radiance\AppConfig::set_all(['dinner_table_enable' => '1']);
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            foreach (['home', 'office'] as $group) {
                $this->assertNotContains('kitchen', $ids(Grants::menu($db, 2, $group)), $group);
            }
            $store = new Employee_store($db);
            $offered = $store->offered_permissions();
            foreach ([Grants::TABLES_SERVE, Grants::TABLES_VOID, 'kitchen'] as $permission) {
                $this->assertArrayNotHasKey($permission, $offered, $permission);
                $this->assertFalse(Grants::has($db, 2, $permission), $permission);
            }
            $this->assertSame('0', Radiance\AppConfig::get('dinner_table_enable'), 'the shop\'s switch reads as off');
            $this->assertFalse(Radiance\AppConfig::enabled('dinner_table_enable'));
            $this->assertFalse(Features::tab_on('table'));
            $this->assertTrue(Features::tab_on('clock'));
            $this->assertSame('tables', Features::table_off('dinner_tables'));
            $this->assertSame('tables', Features::table_off('rpos_table_areas'));
            $this->assertNull(Features::table_off('sales'), 'a sale is never refused for the floor');
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_the_docs_keep_a_row_for_each(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/FEATURES-PER-SHOP.md');
        foreach (['tables', 'kitchen'] as $id) {
            $this->assertMatchesRegularExpression('/^\| `' . $id . '` /m', $doc, $id);
        }
        $this->assertStringContainsString('`tables_serve`', $doc);
        $this->assertStringContainsString('`tables_void`', $doc);
    }
}

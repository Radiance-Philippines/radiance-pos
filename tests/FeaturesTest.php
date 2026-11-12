<?php
use PHPUnit\Framework\TestCase;
use Radiance\Features;

/*
 * Features per shop (#326; owner, 2026-11-12: "sa admin sana na aallow lang ang mga feature per shop", dialog "Features
 * per shop"; core/Features): the admin's file (none, or one that doesn't parse: every feature on; only the ids that may be
 * off count), the maps (each names real modules, routes, tabs, Help questions, tutorials, switches and device tables),
 * and what a feature that's off hides on a real shop file: its menus and grants (kept, never deleted, Office kept with a
 * hidden Office module), its Settings tab and fields (the shop's own switch kept and back when it's on), its Help
 * questions and tutorials, its live events and top-bar counts; the words in both languages, the same keys in the same
 * order, and the map in docs/FEATURES-PER-SHOP.md.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';

final class FeaturesTest extends TestCase
{
    private string $home = '';

    protected function setUp(): void
    {
        Features::given(null);
        $this->home = sys_get_temp_dir() . '/rpos-features-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run/features', 0700, true);
    }

    protected function tearDown(): void
    {
        Features::given(null);
        Radiance\AppConfig::set_all([]);
        foreach (glob($this->home . '/run/features/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->home . '/run/features');
        @rmdir($this->home . '/run');
        @rmdir($this->home);
    }

    private function write(string $slug, string $text): void
    {
        file_put_contents(Features::file($this->home, $slug), $text);
    }

    /** What error_log() writes while $run runs */
    private static function logged(callable $run): string
    {
        $log = tempnam(sys_get_temp_dir(), 'rpos-features-log-');
        $was = ini_set('error_log', $log);
        try {
            $run();
        } finally {
            ini_set('error_log', (string) $was);
        }
        $text = (string) file_get_contents($log);
        unlink($log);

        return $text;
    }

    public function test_no_file_is_every_feature_on_and_a_bad_file_too_with_a_line_in_the_log(): void
    {
        $this->assertSame([], Features::read($this->home, 'pgt'), 'no file');
        $this->assertSame('', self::logged(fn () => Features::read($this->home, 'pgt')), 'no file is not an error');
        foreach (['{not json', '', '[]', '"off"', '{"off": ["chat"]}', '{"v": 0, "off": ["chat"]}', '{"v": "1", "off": ["chat"]}', '{"v": 1}', '{"v": 1, "off": "chat"}', '{"v": 1, "off": {"a": "chat"}}'] as $bad) {
            $this->write('pgt', $bad);
            $log = self::logged(fn () => $this->assertSame([], Features::read($this->home, 'pgt'), $bad));
            $this->assertStringContainsString('run/features/pgt.json is not a features file; every feature is on', $log, $bad);
        }
        // the admin's shape, and a later version that still says "off"
        $this->write('pgt', '{"v": 1, "off": ["chat", "time_clock"], "by": "staff@radianceph.com", "at": 1762905600}');
        $this->assertSame(['time_clock', 'chat'], Features::read($this->home, 'pgt'), 'in the admin\'s order');
        $this->write('pgt', '{"v": 2, "off": ["refer"]}');
        $this->assertSame(['refer'], Features::read($this->home, 'pgt'));
        // a name that is not a shop's is never a path
        $this->assertSame([], Features::read($this->home, '../pgt'));
        $this->assertSame($this->home . '/run/features/pgt.json', Features::file($this->home . '/', 'pgt'));
    }

    public function test_only_the_ids_that_may_be_off_count(): void
    {
        $this->write('pgt', '{"v": 1, "off": ["register", "items", "cashups", "reports", "employees", "config", "nonsense", 7, null, ["chat"], "giftcards", "giftcards", "expenses"]}');
        $this->assertSame(['giftcards', 'expenses'], Features::read($this->home, 'pgt'), 'the core and unknown ids ignored, each id once');
        Features::given(['register', 'config', 'chat']);
        $this->assertSame(['chat'], Features::off_list());
        foreach (Features::ALWAYS_ON as $id) {
            $this->assertTrue(Features::on($id), $id . ' is always on');
        }
        $this->assertFalse(Features::on('chat'));
        $this->assertTrue(Features::on('notices'));
        $this->assertTrue(Features::on('nonsense'));
        Features::given(null);
        $this->assertSame([], Features::off_list(), 'without a shop (no RPOS_TENANT): every feature on');
        $this->assertSame(array_merge(...array_values(Features::GROUPS)), array_values(array_unique(array_merge(...array_values(Features::GROUPS)))), 'each id in one group');
        $grouped = array_merge(...array_values(Features::GROUPS));
        sort($grouped);
        $all = array_merge(Features::MAY_BE_OFF, Features::ALWAYS_ON);
        sort($all);
        $this->assertSame($all, $grouped, 'every id has its group');
        $this->assertSame([], array_intersect(Features::MAY_BE_OFF, Features::ALWAYS_ON));
    }

    public function test_the_maps_name_real_modules_routes_tabs_questions_tutorials_switches_and_tables(): void
    {
        $ids = Features::MAY_BE_OFF;
        foreach ([Features::TABS, Features::SWITCHES, Features::FIELDS, Features::HELP, Features::TUTORIALS, Features::EVENTS, Features::TABLES, Features::PERMISSIONS] as $map) {
            foreach ($map as $key => $id) {
                $this->assertContains($id, $ids, (string) $key);
            }
        }
        foreach (Features::MODULES as $id => $modules) {
            $this->assertContains($id, $ids);
            foreach ($modules as $module) {
                $this->assertFileExists(__DIR__ . '/../modules/' . $module . '/' . ucfirst($module) . '.php', $module);
            }
        }
        // each address: a module of radiance-pos, a method it answers (Trongate calls public methods by name)
        foreach (Features::ROUTES as $module => $route) {
            $file = __DIR__ . '/../modules/' . $module . '/' . ucfirst($module) . '.php';
            $this->assertFileExists($file, $module);
            $code = (string) file_get_contents($file);
            foreach (glob(dirname($file) . '/lib/*.php') ?: [] as $lib) {
                $code .= (string) file_get_contents($lib);
            }
            foreach (is_array($route) ? $route : [] as $method => $id) {
                $this->assertContains($id, $ids, $module . '/' . $method);
                $this->assertMatchesRegularExpression('/public function ' . preg_quote($method, '/') . '\(/', $code, $module . '/' . $method);
            }
            if (!is_array($route)) {
                $this->assertContains($route, $ids, $module);
            }
        }
        $this->assertSame(['chat' => ['person']], Features::OPEN_ROUTES);
        foreach (Features::TABS as $tab => $id) {
            $this->assertContains($tab, Radiance\SettingsTabs::SHOP, $tab);
        }
        $this->assertSame('time_clock', Features::SWITCHES[Radiance\TimeClock::SWITCH]);
        $this->assertSame('ewallets', Features::SWITCHES[Radiance\Wallets::SWITCH]);
        foreach (array_keys(Features::HELP) as $topic) {
            $this->assertArrayHasKey($topic, Radiance\Help::ALL, $topic);
        }
        foreach (array_keys(Features::TUTORIALS) as $tutorial) {
            $this->assertArrayHasKey($tutorial, Radiance\Tutorials::ALL, $tutorial);
        }
        foreach (array_keys(Features::TABLES) as $table) {
            $this->assertArrayHasKey($table, Radiance\Sync\Tables::WRITE_MODULES, $table);
        }
        // a sale's own rows are never a feature's: a device's sale always goes through
        foreach (['sales', 'sales_items', 'sales_payments', 'rpos_sale_kits', 'rpos_sale_kit_lines', 'notices', 'notice_persons', 'app_config'] as $table) {
            $this->assertArrayNotHasKey($table, Features::TABLES, $table);
        }
        // the General tab's fields are fields of Settings' rules
        $rules = (string) file_get_contents(__DIR__ . '/../modules/config/lib/Rules.php');
        foreach (array_keys(Features::FIELDS) as $field) {
            $this->assertStringContainsString("'" . $field . "'", $rules, $field);
        }
    }

    public function test_an_address_of_a_feature_that_is_off_and_only_that(): void
    {
        $this->assertNull(Features::route_off('chat', 'index'), 'all on');
        Features::given(['chat', 'giftcards', 'supplier_orders', 'time_clock', 'ewallets', 'invoices']);
        $this->assertSame('chat', Features::route_off('chat', 'index'));
        $this->assertSame('chat', Features::route_off('chat', 'presence'));
        $this->assertNull(Features::route_off('chat', 'person'), 'the co-worker\'s card stays');
        $this->assertSame('giftcards', Features::route_off('giftcards', 'index'));
        $this->assertSame('giftcards', Features::route_off('sales', 'giftcard_search'));
        $this->assertNull(Features::route_off('sales', 'index'), 'the register stays');
        $this->assertNull(Features::route_off('sales', 'add_payment'));
        $this->assertSame('supplier_orders', Features::route_off('orders', 'low_stock'));
        $this->assertSame('supplier_orders', Features::route_off('receivings', 'save_order'));
        $this->assertNull(Features::route_off('receivings', 'complete'));
        $this->assertSame('time_clock', Features::route_off('timesheet', 'index'));
        $this->assertSame('time_clock', Features::route_off('config', 'save_spot'));
        $this->assertSame('ewallets', Features::route_off('cashups', 'ewallet'));
        $this->assertNull(Features::route_off('cashups', 'closing'));
        $this->assertSame('invoices', Features::route_off('config', 'save_invoice'));
        $this->assertNull(Features::route_off('config', 'save_general'));
        $this->assertNull(Features::route_off('item_kits', 'index'), 'kits are on');
        $this->assertNull(Features::route_off('home', 'notice'), 'notices are on');
        $this->assertNull(Features::route_off('home', 'index'));
        Features::given(['notices']);
        $this->assertSame('notices', Features::route_off('home', 'notice'));
        $this->assertSame('notices', Features::route_off('home', 'notice_list'));
        $this->assertSame('notices', Features::route_off('notices', 'acknowledged'));
        $this->assertNull(Features::route_off('home', 'panel'));
    }

    /** @return array{0: Db, 1: string} the people test shop with Gift cards, Expenses, Expense types and Notices, held by the admin (2) and Ana (3) */
    private static function shop(): array
    {
        [$db, $file] = rpos_people_test_shop('features_' . bin2hex(random_bytes(3)));
        foreach (['giftcards' => 90, 'expenses' => 108, 'expenses_categories' => 109, 'notices' => 99, 'item_kits' => 30] as $module => $sort) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
            $db->insert('grants', ['permission_id' => $module, 'person_id' => 2, 'menu_group' => Radiance\Grants::MENU_MAP[$module] ?? 'home']);
        }
        $db->insert('modules', ['name_lang_key' => 'module_cashups', 'desc_lang_key' => 'module_cashups_desc', 'sort' => 110, 'module_id' => 'cashups']);
        $db->insert('permissions', ['permission_id' => 'cashups', 'module_id' => 'cashups']);
        $db->insert('permissions', ['permission_id' => Radiance\Wallets::PERMISSION, 'module_id' => 'cashups']);
        foreach (['cashups', Radiance\Wallets::PERMISSION] as $permission) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 2, 'menu_group' => $permission === 'cashups' ? 'home' : '--']);
        }
        // Johanna (4): the cashier, with Gift cards; and Notices, her only Office module
        $db->insert('grants', ['permission_id' => 'giftcards', 'person_id' => 4, 'menu_group' => 'home']);
        $db->insert('grants', ['permission_id' => 'notices', 'person_id' => 4, 'menu_group' => 'office']);
        $db->insert('grants', ['permission_id' => 'office', 'person_id' => 4, 'menu_group' => 'home']);
        Radiance\AppConfig::set_all([]);

        return [$db, $file];
    }

    public function test_off_its_modules_leave_the_menus_and_its_grants_count_for_nothing_but_are_kept(): void
    {
        [$db, $file] = self::shop();
        try {
            $ids = static fn (array $menu): array => array_column($menu, 'module_id');
            $grants = static fn (int $person): array => array_column($db->select('SELECT permission_id FROM {grants} WHERE person_id = :p ORDER BY permission_id', ['p' => $person]), 'permission_id');
            $before = $grants(2);
            $this->assertContains('giftcards', $ids(Radiance\Grants::menu($db, 2, 'home')));
            $this->assertContains('expenses_categories', $ids(Radiance\Grants::menu($db, 2, 'office')));
            $this->assertTrue(Radiance\Grants::has($db, 2, 'reports_expenses_categories'));

            Features::given(['giftcards', 'expenses', 'notices', 'ewallets']);
            $home = $ids(Radiance\Grants::menu($db, 2, 'home'));
            $office = $ids(Radiance\Grants::menu($db, 2, 'office'));
            foreach (['giftcards', 'expenses'] as $module) {
                $this->assertNotContains($module, $home, $module);
            }
            foreach (['expenses_categories', 'notices'] as $module) {
                $this->assertNotContains($module, $office, $module);
            }
            $this->assertContains('item_kits', $home, 'a feature that is on stays');
            $this->assertContains('sales', $home);
            $this->assertContains('reports', $office);
            foreach (['giftcards', 'expenses', 'expenses_categories', 'notices'] as $module) {
                $this->assertFalse(Radiance\Grants::has_module($db, 2, $module), $module);
                $this->assertFalse(Radiance\Grants::has($db, 2, $module), $module);
            }
            $this->assertFalse(Radiance\Grants::has($db, 2, 'reports_expenses_categories'), 'the Expenses report is the feature\'s');
            $this->assertFalse(Radiance\Grants::has($db, 2, Radiance\Wallets::PERMISSION), 'Cash-in and cash-out');
            $this->assertTrue(Radiance\Grants::has($db, 2, 'reports_sales'));
            $this->assertTrue(Radiance\Grants::has_module($db, 2, 'cashups'), 'Cash count is the core');

            // the Permissions tab: the modules and permissions not offered, so a save keeps them
            $store = new Employee_store($db);
            $this->assertNotContains('giftcards', array_column($store->modules(), 'module_id'));
            $this->assertNotContains('notices', array_column($store->modules(), 'module_id'));
            $this->assertContains('item_kits', array_column($store->modules(), 'module_id'));
            $offered = $store->offered_permissions();
            foreach (['giftcards', 'expenses', 'expenses_categories', 'notices', 'reports_expenses_categories', Radiance\Wallets::PERMISSION] as $permission) {
                $this->assertArrayNotHasKey($permission, $offered, $permission);
            }
            $this->assertArrayHasKey('reports_sales', $offered);
            // Johanna saved by Radiance support with what the tab shows her (Sales and Home): her Gift cards and Notices are
            // kept, and Office with Notices (her only Office module)
            $tree = Employee_rules::tree($store->modules(), array_map(static fn ($p, $m): array => ['permission_id' => (string) $p, 'module_id' => $m], array_keys($offered), $offered),
                $store->grants(4), $store->grants(1), true, static fn (string $id): ?string => $id);
            $saved = Employee_rules::parse_grants(['grants' => ['sales', 'sales_stock'], 'branches_mode' => 'parts'], $tree, $store->grants(4), $store->permissions());
            $this->assertSame([], $saved['errors']);
            ksort($saved['grants']);
            $this->assertSame(['giftcards' => 'home', 'home' => 'both', 'notices' => 'office', 'office' => 'home', 'sales' => 'home', 'sales_stock' => '--'], $saved['grants']);

            // nothing was deleted, and it all counts again when it's on
            $this->assertSame($before, $grants(2));
            Features::given(null);
            $this->assertContains('giftcards', $ids(Radiance\Grants::menu($db, 2, 'home')));
            $this->assertTrue(Radiance\Grants::has($db, 2, 'reports_expenses_categories'));
            $this->assertContains('notices', array_column($store->modules(), 'module_id'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_off_its_settings_tab_and_fields_go_and_the_shops_own_switch_is_kept_for_when_it_is_back(): void
    {
        [$db, $file] = self::shop();
        try {
            foreach ([Radiance\TimeClock::SWITCH, Radiance\Wallets::SWITCH, 'invoice_enable', 'work_order_enable'] as $key) {
                $db->insert('app_config', ['key' => $key, 'value' => '1']);
            }
            Radiance\AppConfig::load($db);
            $this->assertTrue(Radiance\TimeClock::on($db));
            $this->assertTrue(Radiance\Wallets::on($db));
            $this->assertTrue(Radiance\SettingsTabs::may_edit($db, 2, 'clock'));
            $this->assertContains('clock', Radiance\SettingsTabs::editable($db, 2, true));

            Features::given(['time_clock', 'ewallets', 'invoices']);
            $this->assertFalse(Radiance\TimeClock::on($db), 'the admin wins');
            $this->assertTrue(Radiance\TimeClock::switched_on($db), 'the shop\'s own switch, kept');
            $this->assertFalse(Radiance\Wallets::on($db));
            $this->assertTrue(Radiance\Wallets::switched_on($db));
            $this->assertSame('0', Radiance\AppConfig::get('invoice_enable'));
            $this->assertFalse(Radiance\AppConfig::enabled('work_order_enable'));
            $this->assertSame('0', Radiance\AppConfig::get(Radiance\TimeClock::SWITCH));
            $this->assertSame(['invoice_enable' => '0', 'company' => 'X', 'work_order_enable' => '0'], Features::effective(['invoice_enable' => '1', 'company' => 'X', 'work_order_enable' => '1']));
            $this->assertSame(['company' => 'X'], Features::effective(['company' => 'X']), 'nothing added');
            foreach (['clock', 'ewallets', 'invoice'] as $tab) {
                $this->assertFalse(Radiance\SettingsTabs::may_edit($db, 2, $tab), $tab);
                $this->assertFalse(Radiance\SettingsTabs::may_edit($db, 1, $tab), $tab . ': Radiance support too');
                $this->assertFalse(Features::tab_on($tab), $tab);
            }
            $this->assertFalse(Radiance\SettingsTabs::may_post($db, 2, 'save_clock'));
            $this->assertFalse(Radiance\SettingsTabs::may_post($db, 2, 'save_wallet_fees'), 'the owner\'s exception goes with its tab');
            $this->assertTrue(Radiance\SettingsTabs::may_post($db, 2, 'save_info'));
            $editable = Radiance\SettingsTabs::editable($db, 2, true);
            $this->assertSame(['info', 'general', 'locale', 'barcode', 'receipt', 'reward', 'table'], $editable, 'a device\'s settings.editable');
            $this->assertSame(['1', '1', '1'], array_map(static fn (string $k): string => (string) $db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => $k]),
                [Radiance\TimeClock::SWITCH, Radiance\Wallets::SWITCH, 'invoice_enable']), 'never rewritten');

            // a General save never carries an off feature's fields
            Features::given(['chat', 'notices', 'supplier_orders', 'giftcards']);
            $post = ['rpos_chat_retention_months' => '3', 'rpos_notice_update_months' => '2', 'rpos_order_lead_days' => '1', 'rpos_order_cover_days' => '1', 'giftcard_number' => 'random', 'lines_per_page' => '25'];
            $this->assertSame(['lines_per_page' => '25'], Features::strip($post));
            Features::given(['chat']);
            $this->assertSame(array_diff_key($post, ['rpos_chat_retention_months' => true]), Features::strip($post));

            // back on: the shop's last choice
            Features::given(null);
            $this->assertTrue(Radiance\TimeClock::on($db));
            $this->assertTrue(Radiance\Wallets::on($db));
            $this->assertSame('1', Radiance\AppConfig::get('invoice_enable'));
            $this->assertTrue(Radiance\SettingsTabs::may_edit($db, 2, 'clock'));
            $this->assertSame(Radiance\SettingsTabs::SHOP, Radiance\SettingsTabs::editable($db, 2, true));
            $this->assertSame($post, Features::strip($post));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_off_its_help_questions_and_tutorials_go(): void
    {
        [$db, $file] = self::shop();
        try {
            $db->insert('app_config', ['key' => Radiance\TimeClock::SWITCH, 'value' => '1']);
            $db->insert('app_config', ['key' => 'invoice_enable', 'value' => '1']);
            Radiance\AppConfig::load($db);
            $shop_has = new ReflectionMethod(Radiance\Help::class, 'shop_has');
            $tutorial = new ReflectionMethod(Radiance\Tutorials::class, 'shop_has');
            foreach (Features::HELP as $topic => $id) {
                Features::given(null);
                $on = $shop_has->invoke(null, $db, 2, $topic);
                Features::given([$id]);
                $this->assertFalse($shop_has->invoke(null, $db, 2, $topic), $topic . ' with ' . $id . ' off');
                Features::given(array_values(array_diff(Features::MAY_BE_OFF, [$id])));
                $this->assertSame($on, $shop_has->invoke(null, $db, 2, $topic), $topic . ': only its own feature');
            }
            foreach (Features::TUTORIALS as $id_tutorial => $id) {
                Features::given([$id]);
                $this->assertFalse($tutorial->invoke(null, $db, $id_tutorial), $id_tutorial);
                Features::given(null);
                // the time clock's, while phones can't time in (#344, core/TimeClock::PHONES_PAUSED): not even then
                $this->assertSame(!($id_tutorial === 'time-clock' && Radiance\TimeClock::PHONES_PAUSED), $tutorial->invoke(null, $db, $id_tutorial), $id_tutorial . ' with every feature on');
            }
            // the person's own list: Help questions about gift cards and expenses gone, the rest as it was
            Features::given(null);
            $all = Radiance\Help::for_person($db, 2);
            $this->assertContains('gift-card', $all);
            Features::given(['giftcards', 'expenses']);
            $this->assertSame(array_values(array_diff($all, ['gift-card', 'expenses', 'recurring'])), Radiance\Help::for_person($db, 2));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_off_its_live_events_are_not_sent_and_its_count_is_zero(): void
    {
        [$db, $file] = self::shop();
        try {
            $now = date('Y-m-d H:i:s');
            Features::given(['chat', 'notices']);
            $this->assertSame(0, Radiance\Events::emit($db, [2, 3], 'chat', ['thread_id' => 1], $now));
            $this->assertSame(0, Radiance\Events::emit($db, [2], 'notice', ['notice_id' => 1], $now));
            $this->assertSame(1, Radiance\Events::emit($db, [2], 'scan', ['code' => '1'], $now), 'a phone\'s scan to the register goes on');
            $this->assertSame(['notice' => 0, 'chat' => 0], Radiance\Badges::counts($db, 2));
            $this->assertSame(['scan'], array_column(Radiance\Events::after($db, 2, 0), 'type'));
            Features::given(null);
            $this->assertSame(1, Radiance\Events::emit($db, [2], 'notice', ['notice_id' => 1], $now));
            $this->assertTrue(Features::event_on('chat'));
            $this->assertTrue(Features::event_on('badge'));
        } finally {
            rpos_people_test_drop($file);
        }
    }

    public function test_a_devices_change_of_an_off_features_table_and_nothing_else(): void
    {
        Features::given(['giftcards', 'expenses']);
        $this->assertSame('giftcards', Features::table_off('giftcards'));
        $this->assertSame('expenses', Features::table_off('expense_categories'));
        $this->assertNull(Features::table_off('item_kits'), 'kits are on');
        $this->assertNull(Features::table_off('sales_payments'), 'a sale always goes through');
        Features::given(null);
        $this->assertNull(Features::table_off('giftcards'));
    }

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code, string $file): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/' . $file . '_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_the_words_same_keys_same_order_every_feature_named_in_the_owners_terms(): void
    {
        $en = self::pairs('en-US', 'rpos_features');
        $tl = self::pairs('tl-PH', 'rpos_features');
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($en as $i => [$key, $value]) {
            $this->assertStringStartsWith('rpos_features_', $key);
            $this->assertNotSame('', trim($tl[$i][1]), $key);
            preg_match_all('/%[0-9]/', $value, $a);
            preg_match_all('/%[0-9]/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
            foreach (['/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/\bkawani\b/iu', '/\bkustomer\b/iu'] as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
        }
        $keys = array_column($en, 0);
        $this->assertSame(array_map(static fn (string $id): string => 'rpos_features_name_' . $id, Features::MAY_BE_OFF), array_values(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'rpos_features_name_'))), 'every feature named, in the admin\'s order');
        // the devices' refusal, in both languages, beside the time clock's
        foreach (['rpos_sync' => 'rpos_sync_error_', 'rpos_api' => 'rpos_api_error_'] as $file => $prefix) {
            foreach (['en-US', 'tl-PH'] as $code) {
                $lines = array_column(self::pairs($code, $file), 0);
                $at = array_search($prefix . 'feature_off', $lines, true);
                $this->assertIsInt($at, $code . ' ' . $file);
                $this->assertSame($prefix . 'clock_off', $lines[$at - 1], $code . ' ' . $file);
            }
        }
        Radiance\Lang::use('en-US');
        $this->assertSame('Gift cards: not in this shop\'s POS v3.', Features::refusal('giftcards'));
    }

    public function test_the_map_in_the_docs_names_every_id_and_the_decision_is_recorded(): void
    {
        $doc = (string) file_get_contents(__DIR__ . '/../docs/FEATURES-PER-SHOP.md');
        foreach (array_merge(Features::MAY_BE_OFF, Features::ALWAYS_ON) as $id) {
            $this->assertStringContainsString('`' . $id . '`', $doc, $id);
        }
        foreach (Features::MAY_BE_OFF as $id) {
            $this->assertMatchesRegularExpression('/^\| `' . $id . '` /m', $doc, $id . ' has its row in the map');
        }
        $this->assertStringContainsString('"sa admin sana na aallow lang ang mga feature per shop"', (string) file_get_contents(__DIR__ . '/../DECISIONS.md'));
    }
}

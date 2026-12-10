<?php
namespace Radiance;

/**
 * Features per shop, switched from admin.radianceph.com (#326; owner, 2026-11-12: "sa admin sana na aallow lang ang mga
 * feature per shop"; his dialog: "Features per shop"). In the admin, each shop's features are switched on or off; a
 * feature that's off is not in that shop's POS v3 or its apps. The admin's side: radianceph#74 (the PM's).
 *
 * The file, written by the admin only (atomically: run/features/.<slug>.json.tmp, then rename(), mode 0644), read here
 * once a request and never written: run/features/<slug>.json in the radiance-pos home (as run/modes/<slug>.json is,
 * core/ShopMode):
 *   {"v": 1, "off": ["<id>", ...], "by": "<staff>", "at": <unix>}
 * No file: every feature on. A file that doesn't parse (or isn't one): every feature on too, and an error_log line.
 * Only the ids of MAY_BE_OFF count; an unknown id, and an id of the always-on core (ALWAYS_ON), are ignored.
 *
 * Admin-off wins: the feature AND its own Settings switch disappear for the shop (Time clock, E-wallets, Invoice). The
 * shop's own switch value is kept, never rewritten, and matters only while the admin has the feature on (SWITCHES:
 * AppConfig, core/TimeClock::on, core/Wallets::on read it through here), so turning the feature back on brings back the
 * shop's last choice. Nothing of a feature is ever deleted or changed while it's off: its rows, its grants (hidden in
 * Employees > Permissions, kept), its settings; turning it back on shows everything again.
 *
 * Where each id hides, all from the maps below (docs/FEATURES-PER-SHOP.md has the table):
 * - its addresses (ROUTES) answer "not in this shop" before the module runs (modules/guard), as a refused module does;
 * - its modules (MODULES) leave every menu, Home's tiles and Office's tiles (core/Grants::menu), and their grants and
 *   its permissions (PERMISSIONS) count as not held (core/Grants::has, has_module) and leave the Permissions tab
 *   (modules/employees Employee_store), kept as they are;
 * - its Settings tab (TABS) and fields (FIELDS) leave Settings and are never saved (core/SettingsTabs, RposConfig\Saves);
 * - its Help questions (HELP) and tutorials (TUTORIALS) leave the person's lists (core/Help, core/Tutorials);
 * - its live events (EVENTS) and top-bar counts (core/Badges) stop;
 * - a paired device's changes of its tables (TABLES) are refused (modules/sync: 403 feature_off), and the pull's answer
 *   lists the features that are off (features.off), so the apps hide the same things (radiance-pos-apps#18).
 * Unit-tested: tests/FeaturesTest.php; over HTTP, the web and a paired device: tests/FeaturesHttpTest.php.
 */
final class Features
{
    /** The file's format */
    public const VERSION = 1;

    /** The admin's folder of the files, under the radiance-pos home */
    public const DIR = '/run/features';

    /** The features the admin may switch off, in the admin's order */
    public const MAY_BE_OFF = ['time_clock', 'ewallets', 'giftcards', 'item_kits', 'invoices', 'chat', 'notices', 'expenses', 'supplier_orders', 'refer', 'tables', 'kitchen'];

    /** The core every shop has, never switched off (an id of these in the file is ignored) */
    public const ALWAYS_ON = ['register', 'items', 'cashups', 'reports', 'employees', 'config'];

    /** Every id by its group (the admin's headings), the switchable ones and the core alike */
    public const GROUPS = [
        'selling' => ['register', 'ewallets', 'giftcards', 'invoices', 'tables', 'kitchen'],
        'stock' => ['items', 'item_kits', 'supplier_orders'],
        'money' => ['cashups', 'expenses', 'reports'],
        'team' => ['employees', 'time_clock', 'chat', 'notices'],
        'shop' => ['config', 'refer'],
    ];

    /** A feature's own modules ({modules} rows, each its grant's permission too): off the menus and the Permissions tab */
    public const MODULES = [
        'giftcards' => ['giftcards'],
        'item_kits' => ['item_kits'],
        'notices' => ['notices'],
        'expenses' => ['expenses', 'expenses_categories'],
        // the Kitchen screen (#392, docs/KITCHEN.md): its own module and grant, on Home (Grants::MENU_MAP)
        'kitchen' => ['kitchen'],
    ];

    /** A feature's permissions inside another module: never held while it's off, off the Permissions tab */
    public const PERMISSIONS = [
        Wallets::PERMISSION => 'ewallets',
        'reports_expenses_categories' => 'expenses',
        // a table's order (#392): serve it, and void what was already sent; both are the Register's, so they need `sales`
        Grants::TABLES_SERVE => 'tables',
        Grants::TABLES_VOID => 'tables',
    ];

    /**
     * The addresses: module => its feature (every method), or module => [method => feature]. chat/person stays (the
     * co-worker's card on hovering a name, everywhere), and the time clock's own page signed out stays its off page
     * (core/TimeClock::on), which looks again every minute
     */
    public const ROUTES = [
        'giftcards' => 'giftcards',
        'item_kits' => 'item_kits',
        'expenses' => 'expenses',
        'expenses_categories' => 'expenses',
        'notices' => 'notices',
        'chat' => 'chat',
        'orders' => 'supplier_orders',
        'refer' => 'refer',
        'kitchen' => 'kitchen',
        'timesheet' => 'time_clock',
        'clock' => 'time_clock',
        'sales' => ['giftcard_search' => 'giftcards'],
        'barcodes' => ['item_kits' => 'item_kits'],
        'receivings' => ['save_order' => 'supplier_orders', 'from_order' => 'supplier_orders', 'edit_order' => 'supplier_orders', 'unlink_order' => 'supplier_orders'],
        'home' => ['notice' => 'notices', 'notice_list' => 'notices'],
        'cashups' => ['ewallet' => 'ewallets', 'ewallet_void' => 'ewallets', 'ewallet_move' => 'ewallets', 'ewallet_slip' => 'ewallets'],
        'config' => [
            'save_clock' => 'time_clock', 'spot' => 'time_clock', 'save_spot' => 'time_clock',
            'save_ewallets' => 'ewallets', 'wallet' => 'ewallets', 'save_wallet' => 'ewallets', 'wallet_fees' => 'ewallets', 'save_wallet_fees' => 'ewallets', 'archive_wallet' => 'ewallets',
            'save_invoice' => 'invoices',
            'save_tables' => 'tables',
            // the Table tab's list, areas and forms (#392, T2)
            'mesa_rows' => 'tables', 'mesa_table' => 'tables', 'save_mesa_table' => 'tables', 'mesa_areas' => 'tables', 'mesa_area' => 'tables', 'save_mesa_area' => 'tables',
            'move_mesa_area' => 'tables', 'archive_mesa_area' => 'tables', 'restore_mesa_area' => 'tables', 'archive_mesa_tables' => 'tables', 'restore_mesa_tables' => 'tables',
            'mesa_move' => 'tables', 'move_mesa_tables' => 'tables',
        ],
    ];

    /** The methods of a feature's module that stay (ROUTES' exceptions) */
    public const OPEN_ROUTES = ['chat' => ['person']];

    /** Settings' tabs that are a feature's own: gone from Settings (and from a device's settings.editable) while it's off */
    public const TABS = ['clock' => 'time_clock', 'ewallets' => 'ewallets', 'invoice' => 'invoices', 'table' => 'tables'];

    /** The shop's own switches (app_config): read as off while the admin has the feature off; their value is kept */
    public const SWITCHES = ['rpos_time_clock' => 'time_clock', 'rpos_ewallets' => 'ewallets', 'invoice_enable' => 'invoices', 'work_order_enable' => 'invoices', 'dinner_table_enable' => 'tables'];

    /** Settings fields of another tab (Settings > General) that are a feature's: not shown and never saved while it's off */
    public const FIELDS = [
        'rpos_chat_retention_months' => 'chat',
        'rpos_notice_update_months' => 'notices',
        'rpos_order_lead_days' => 'supplier_orders',
        'rpos_order_cover_days' => 'supplier_orders',
        'giftcard_number' => 'giftcards',
    ];

    /** Help's questions about a feature (core/Help::ALL) */
    public const HELP = [
        'gift-card' => 'giftcards', 'quote' => 'invoices', 'what-to-order' => 'supplier_orders', 'short-delivery' => 'supplier_orders',
        'acknowledge' => 'notices', 'expenses' => 'expenses', 'recurring' => 'expenses', 'chat' => 'chat', 'tell-everyone' => 'chat',
        'refer' => 'refer', 'time-clock' => 'time_clock',
    ];

    /** The tutorials about a feature (core/Tutorials::ALL) */
    public const TUTORIALS = [
        'giftcard' => 'giftcards', 'quote-invoice' => 'invoices', 'settings-invoice' => 'invoices', 'supplier-order' => 'supplier_orders',
        'receive-order' => 'supplier_orders', 'item-kits' => 'item_kits', 'acknowledge' => 'notices', 'notices' => 'notices',
        'expenses' => 'expenses', 'chat' => 'chat', 'time-clock' => 'time_clock',
    ];

    /** The live events of a feature (core/Events types): not sent while it's off */
    public const EVENTS = ['chat' => 'chat', 'notice' => 'notices'];

    /**
     * The tables a paired device writes that are a feature's own (core/Sync/Tables::WRITE_MODULES): a change of one while
     * the feature is off is refused, 403 feature_off with its entry's seq (a sale and its own rows are never refused)
     */
    public const TABLES = [
        'giftcards' => 'giftcards',
        'item_kits' => 'item_kits', 'item_kit_items' => 'item_kits', 'rpos_kits' => 'item_kits',
        'expenses' => 'expenses', 'expense_categories' => 'expenses', 'rpos_expense_schedules' => 'expenses', 'rpos_expense_schedule_done' => 'expenses',
        'rpos_orders' => 'supplier_orders', 'rpos_order_items' => 'supplier_orders', 'rpos_order_received' => 'supplier_orders',
        'rpos_wallets' => 'ewallets', 'rpos_wallet_entries' => 'ewallets', 'rpos_wallet_counts' => 'ewallets',
        // the floor (migration 0074, #392): the areas and the tables. The orders, sends and tickets of T5 to T10 go here too
        'dinner_tables' => 'tables', 'rpos_table_areas' => 'tables',
    ];

    /** @var array<string, list<string>> what is off for a shop, read once a request (slug => ids) */
    private static array $read = [];

    /** @var list<string>|null what a test says is off, in place of the shop's file */
    private static ?array $given = null;

    /** The admin's file of a shop */
    public static function file(string $home, string $slug): string
    {
        return rtrim($home, '/') . self::DIR . '/' . $slug . '.json';
    }

    /**
     * What is off for this shop (RPOS_TENANT), in MAY_BE_OFF's order; [] without a shop. Read once a request (the file
     * is the admin's and changes only between requests; a test's given() takes its place)
     * @return list<string>
     */
    public static function off_list(): array
    {
        // the free plan (core/Plan; owner, 2026-12-07): the core only, so every switchable feature is off (the admin's file
        // united with it is all of MAY_BE_OFF, in its order)
        return Plan::free() ? self::MAY_BE_OFF : self::admin_off();
    }

    /**
     * What the admin's file (or a test's given()) has off, without the plan
     * @return list<string>
     */
    private static function admin_off(): array
    {
        if (self::$given !== null) {
            return self::$given;
        }
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            return [];
        }

        return self::$read[RPOS_TENANT] ??= self::read(ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT);
    }

    /**
     * A shop's features that are off, from its file: none without the file; none, and an error_log line, when the file
     * isn't one (not JSON, no "v" of 1 or more, no "off" list)
     * @return list<string>
     */
    public static function read(string $home, string $slug): array
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return [];
        }
        $file = self::file($home, $slug);
        if (!is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_int($data['v'] ?? null) || $data['v'] < self::VERSION || !is_array($data['off'] ?? null) || !array_is_list($data['off'])) {
            error_log('radiance-pos: run/features/' . $slug . '.json is not a features file; every feature is on');

            return [];
        }

        return self::normalize($data['off']);
    }

    /**
     * The ids that count: those of MAY_BE_OFF, each once, in its order (an unknown id, or one of the core, ignored)
     * @param array<mixed> $ids
     * @return list<string>
     */
    public static function normalize(array $ids): array
    {
        return array_values(array_filter(self::MAY_BE_OFF, static fn (string $id): bool => in_array($id, $ids, true)));
    }

    /** Whether the shop has $id: every id but one the admin switched off (the core and an unknown id: always) */
    public static function on(string $id): bool
    {
        return !in_array($id, self::off_list(), true);
    }

    /** Whether the {modules} row $module_id (and its grant) is in the shop */
    public static function module_on(string $module_id): bool
    {
        foreach (self::MODULES as $id => $modules) {
            if (in_array($module_id, $modules, true)) {
                return self::on($id);
            }
        }

        return true;
    }

    /** Whether a permission counts: none of an off feature's module (its module's own permission) nor of PERMISSIONS */
    public static function permission_on(string $permission_id): bool
    {
        $id = self::PERMISSIONS[$permission_id] ?? null;

        return ($id === null || self::on($id)) && self::module_on($permission_id);
    }

    /**
     * The feature an address belongs to while it's off (module and method as the guard cleans them), else null
     */
    public static function route_off(string $module, string $method): ?string
    {
        $route = self::ROUTES[$module] ?? null;
        if ($route === null || in_array($method, self::OPEN_ROUTES[$module] ?? [], true)) {
            return null;
        }
        $id = is_array($route) ? ($route[$method] ?? null) : $route;

        return $id !== null && !self::on($id) ? $id : null;
    }

    /** Whether a Settings tab is in the shop (a feature's own tab: while the feature is on) */
    public static function tab_on(string $tab): bool
    {
        return !isset(self::TABS[$tab]) || self::on(self::TABS[$tab]);
    }

    /** Whether an app_config key reads as off because the admin has its feature off (SWITCHES) */
    public static function masked(string $key): bool
    {
        return isset(self::SWITCHES[$key]) && !self::on(self::SWITCHES[$key]);
    }

    /**
     * The shop's settings as the POS reads them: a switch of an off feature as '0' (the value kept in app_config as it is)
     * @param array<string, string> $config
     * @return array<string, string>
     */
    public static function effective(array $config): array
    {
        foreach (array_keys(self::SWITCHES) as $key) {
            if (array_key_exists($key, $config) && self::masked($key)) {
                $config[$key] = '0';
            }
        }

        return $config;
    }

    /**
     * What a Settings form posted, without the fields of an off feature (FIELDS), so a save never writes them (their
     * values kept as they were)
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function strip(array $post): array
    {
        foreach (self::FIELDS as $key => $id) {
            if (!self::on($id)) {
                unset($post[$key]);
            }
        }

        return $post;
    }

    /** Whether a Help question is the shop's (one about an off feature isn't) */
    public static function help_on(string $topic): bool
    {
        return !isset(self::HELP[$topic]) || self::on(self::HELP[$topic]);
    }

    /** Whether a tutorial is the shop's (one about an off feature isn't) */
    public static function tutorial_on(string $tutorial): bool
    {
        return !isset(self::TUTORIALS[$tutorial]) || self::on(self::TUTORIALS[$tutorial]);
    }

    /** Whether a live event of $type is sent (a chat message or a notice: while their feature is on) */
    public static function event_on(string $type): bool
    {
        return !isset(self::EVENTS[$type]) || self::on(self::EVENTS[$type]);
    }

    /** The feature whose table a device's change touches while it's off, else null */
    public static function table_off(string $table): ?string
    {
        $id = self::TABLES[$table] ?? null;

        return $id !== null && !self::on($id) ? $id : null;
    }

    /** A feature's name in the page's language (language/<code>/rpos_features_lang.php) */
    public static function name(string $id): string
    {
        if ($id === Plan::BIR_ID) {
            // not a switchable feature: the BIR pages a free shop doesn't have (core/Plan::BIR_ROUTES)
            Lang::load('rpos_plan');

            return Lang::line('rpos_plan_name_bir');
        }
        Lang::load('rpos_features');

        return Lang::line('rpos_features_name_' . $id);
    }

    /** The refusal of an off feature's page or action, in the page's language: "This shop's POS v3 doesn't have …" */
    public static function refusal(string $id): string
    {
        Lang::load('rpos_features');

        return Lang::line('rpos_features_off', self::name($id));
    }

    /**
     * For tests: these ids off in place of the shop's file (null: the file again), and nothing read kept
     * @param list<string>|null $off
     */
    public static function given(?array $off): void
    {
        self::$given = $off === null ? null : self::normalize($off);
        self::$read = [];
    }

    /** Nothing read kept (a test that writes the file, then reads it again in the same process) */
    public static function forget(): void
    {
        self::$read = [];
    }
}

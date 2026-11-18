<?php
use PHPUnit\Framework\TestCase;
use Radiance\SettingsTabs;

/*
 * Who saves which Settings tab, the one rule (#320; owner, 2026-11-11: "Ilang tab lang", "Anyone with Settings";
 * core/SettingsTabs): the shop's tabs and Radiance support's are Settings' own and every one of them is one or the other;
 * every write of modules/config is named with its tab (a write not named is Radiance support's); the setup guide's steps,
 * the Settings tutorials and the shared saves (RposConfig\Saves) follow the same tabs; on a test shop, Radiance support
 * saves every tab, the admin with the Settings permission the shop's alone, the manager and the cashier without it none;
 * the words changed for it in both languages, the same keys in the same order, the Tagalog in the owner's terms.
 * The rule over HTTP, the web and a paired device: SettingsTabsHttpTest.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/config/lib/Saves.php';
require_once __DIR__ . '/../modules/setup/lib/Setup_state.php';

final class SettingsTabsTest extends TestCase
{
    private const BANNED = ['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/kustomer/iu', '/\bkawani\b/iu'];

    /** Config's tabs and the Setup pills, read from its source (the controller needs the framework to load) */
    private static function config_tabs(): array
    {
        $source = (string) file_get_contents(__DIR__ . '/../modules/config/Config.php');
        $tabs = [];
        foreach (['TABS', 'SYSTEM_TABS'] as $const) {
            preg_match('/public const ' . $const . ' = \[(.*?)\n    \];/s', $source, $block);
            preg_match_all("/^\s*'([a-z_]+)' => \[/m", $block[1] ?? '', $m);
            $tabs[$const] = $m[1];
        }

        return $tabs;
    }

    public function test_every_tab_is_the_shops_or_radiance_supports(): void
    {
        $tabs = self::config_tabs();
        $this->assertNotEmpty($tabs['TABS']);
        $this->assertEqualsCanonicalizing(array_merge($tabs['TABS'], $tabs['SYSTEM_TABS']), array_merge(SettingsTabs::SHOP, SettingsTabs::SUPPORT), 'every tab, once');
        $this->assertSame([], array_intersect(SettingsTabs::SHOP, SettingsTabs::SUPPORT));
        // the owner's list (2026-11-11), and what stays Radiance support's
        $this->assertSame(['info', 'general', 'locale', 'barcode', 'receipt', 'invoice', 'reward', 'table', 'clock', 'ewallets'], SettingsTabs::SHOP);
        $this->assertSame(['tax', 'stock', 'system', 'system_info', 'email', 'integrations', 'license'], SettingsTabs::SUPPORT);
        // the shop's tabs in Settings' own order
        $this->assertSame(SettingsTabs::SHOP, array_values(array_intersect($tabs['TABS'], SettingsTabs::SHOP)));
        // each shop tab has its shared save (the web's and the device's)
        $this->assertSame(SettingsTabs::SHOP, \RposConfig\Saves::TABS);
    }

    /** #393 (owner, 2026-11-18): every Configuration tab and Setup pill leads with an icon the app's CSS draws */
    public function test_every_tab_and_pill_has_a_leading_icon_that_exists(): void
    {
        $tabs = self::config_tabs();
        $source = (string) file_get_contents(__DIR__ . '/../modules/config/Config.php');
        preg_match('/public const TAB_ICONS = \[(.*?)\n    \];/s', $source, $block);
        preg_match_all("/'([a-z_]+)' => '([a-z-]+)'/", $block[1] ?? '', $m);
        $icons = array_combine($m[1], $m[2]);
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-icons.css') . (string) file_get_contents(__DIR__ . '/../public/css/radiance-base.css');
        foreach (array_merge($tabs['TABS'], $tabs['SYSTEM_TABS']) as $tab) {
            $this->assertArrayHasKey($tab, $icons, $tab . ' has an icon');
            $this->assertMatchesRegularExpression('/\.glyphicon-' . preg_quote($icons[$tab], '/') . '[{,: ]/', $css, $tab . ': the icon ' . $icons[$tab] . ' is drawn');
        }
        foreach (['page.php', 'system.php'] as $view) {
            $this->assertStringContainsString('rpos_icon(Config::TAB_ICONS[$rpos_id]', (string) file_get_contents(__DIR__ . '/../modules/config/views/' . $view), $view);
        }
    }

    public function test_every_settings_write_is_named_with_its_tab(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../modules/config/Config.php');
        preg_match_all('/public function ([a-z_]+)\(\): void\s*\{\s*\$this->allow_post\(__FUNCTION__\);/', $source, $m);
        $this->assertEqualsCanonicalizing(array_keys(SettingsTabs::ENDPOINTS), $m[1], 'each write of Config, by its own name');
        $this->assertSame(count($m[1]), substr_count($source, '$this->allow_post('), 'no write asks by another name');
        $all = array_merge(SettingsTabs::SHOP, SettingsTabs::SUPPORT);
        foreach (SettingsTabs::ENDPOINTS as $endpoint => $tab) {
            $this->assertContains($tab, $all, $endpoint);
        }
        $this->assertSame([], array_diff(SettingsTabs::OWNER_TOO, array_keys(SettingsTabs::ENDPOINTS)));
        // each branch's time clock spot is the Time clock tab's, the shop's (#328; owner, 2026-11-12: "Move them to Time
        // clock"); the branches themselves stay Stock's, Radiance support's
        $this->assertSame('clock', SettingsTabs::ENDPOINTS['save_spot']);
        foreach (['save_locations', 'archive_location', 'restore_location'] as $endpoint) {
            $this->assertSame('stock', SettingsTabs::ENDPOINTS[$endpoint], $endpoint);
        }
    }

    public function test_the_setup_guide_and_the_tutorials_follow_the_same_tabs(): void
    {
        $this->assertSame(array_keys(Setup_state::STEPS), array_keys(SettingsTabs::SETUP_STEPS), 'every step of the setup');
        $all = array_merge(SettingsTabs::SHOP, SettingsTabs::SUPPORT);
        foreach (SettingsTabs::SETUP_STEPS as $step => $tabs) {
            foreach ($tabs as $tab) {
                $this->assertContains($tab, $all, $step);
            }
            // each section of the step is on one of its tabs
            foreach (\RposConfig\Sections::fields(Setup_state::STEPS[$step][2]) as $field) {
                $on = \RposConfig\Sections::tab_of($field);
                if ($on !== null) {
                    $this->assertContains($on, $tabs, $step . ': ' . $field);
                }
            }
        }
        foreach (\Radiance\Tutorials::SETTINGS_TABS as $id => $tab) {
            $this->assertArrayHasKey($id, \Radiance\Tutorials::ALL, $id);
            $this->assertContains($tab, $all, $id);
        }
        $support = array_keys(array_filter(\Radiance\Tutorials::SETTINGS_TABS, static fn (string $tab): bool => in_array($tab, SettingsTabs::SUPPORT, true)));
        $this->assertEqualsCanonicalizing(array_merge(['notices'], $support), \Radiance\Tutorials::SYSTEM_ONLY, 'the support-only tutorials: a notice, and the support tabs\'');
    }

    public function test_radiance_support_saves_every_tab_the_settings_permission_the_shops(): void
    {
        [$db, $file] = rpos_people_test_shop('settings-tabs');
        try {
            \Radiance\Support::forget();
            $all = array_merge(SettingsTabs::SHOP, SettingsTabs::SUPPORT);
            // 1 super (Radiance support), 2 the admin (every grant, Settings too), 3 a manager without Settings, 4 a cashier
            foreach ($all as $tab) {
                $this->assertTrue(SettingsTabs::may_edit($db, 1, $tab), 'support: ' . $tab);
                $this->assertSame(in_array($tab, SettingsTabs::SHOP, true), SettingsTabs::may_edit($db, 2, $tab), 'the admin: ' . $tab);
                $this->assertFalse(SettingsTabs::may_edit($db, 3, $tab), 'no Settings: ' . $tab);
                $this->assertFalse(SettingsTabs::may_edit($db, 4, $tab), 'a cashier: ' . $tab);
            }
            $this->assertFalse(SettingsTabs::may_edit($db, 0, 'info'), 'nobody signed in');
            $this->assertFalse(SettingsTabs::may_edit($db, 2, 'nope'), 'a tab not there: support\'s');
            $this->assertTrue(SettingsTabs::may_edit($db, 1, 'nope'));
            $this->assertSame(array_merge(SettingsTabs::SHOP, SettingsTabs::SUPPORT), SettingsTabs::editable($db, 1));
            $this->assertSame(SettingsTabs::SHOP, SettingsTabs::editable($db, 1, true), 'a device saves the shop\'s tabs only');
            $this->assertSame(SettingsTabs::SHOP, SettingsTabs::editable($db, 2));
            $this->assertSame(SettingsTabs::SHOP, SettingsTabs::editable($db, 2, true));
            $this->assertSame([], SettingsTabs::editable($db, 3, true));
            // the writes: by their tab; the owner's exceptions for the Settings permission; one not named, support's
            $this->assertTrue(SettingsTabs::may_post($db, 2, 'save_info'));
            $this->assertTrue(SettingsTabs::may_post($db, 2, 'save_wallet'));
            $this->assertFalse(SettingsTabs::may_post($db, 2, 'save_tax'));
            $this->assertFalse(SettingsTabs::may_post($db, 2, 'save_machine'));
            $this->assertTrue(SettingsTabs::may_post($db, 2, 'save_spot'), 'a branch\'s time clock spot (#328)');
            $this->assertFalse(SettingsTabs::may_post($db, 3, 'save_spot'), 'not without Settings');
            foreach (['save_locations', 'archive_location', 'restore_location'] as $endpoint) {
                $this->assertFalse(SettingsTabs::may_post($db, 2, $endpoint), $endpoint . ': Stock stays Radiance support\'s');
                $this->assertTrue(SettingsTabs::may_post($db, 1, $endpoint), $endpoint);
            }
            $this->assertFalse(SettingsTabs::may_post($db, 2, 'save_google'));
            foreach (SettingsTabs::OWNER_TOO as $endpoint) {
                $this->assertTrue(SettingsTabs::may_post($db, 2, $endpoint), $endpoint);
                $this->assertFalse(SettingsTabs::may_post($db, 3, $endpoint), $endpoint);
            }
            $this->assertFalse(SettingsTabs::may_post($db, 2, 'save_something_new'));
            $this->assertTrue(SettingsTabs::may_post($db, 1, 'save_something_new'));
            // the setup guide: opened with Settings, each step by its tabs
            $this->assertTrue(SettingsTabs::may_open_setup($db, 2));
            $this->assertFalse(SettingsTabs::may_open_setup($db, 3));
            foreach (['overview' => true, 'business' => true, 'receipt' => true, 'cash' => true, 'language' => true, 'bir' => false, 'vat' => false, 'location' => false, 'nope' => false] as $step => $may) {
                $this->assertSame($may, SettingsTabs::may_save_step($db, 2, $step), $step);
                $this->assertTrue(SettingsTabs::may_save_step($db, 1, $step), 'support: ' . $step);
                $this->assertFalse(SettingsTabs::may_save_step($db, 3, $step), 'no Settings: ' . $step);
            }
        } finally {
            \Radiance\Support::forget();
            rpos_people_test_drop($file);
        }
    }

    public function test_the_words_say_who_has_settings_in_both_languages(): void
    {
        $pairs = static function (string $code, string $file): array {
            $out = [];
            foreach (file(__DIR__ . '/../language/' . $code . '/' . $file . '_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                    $out[] = [$m[1], stripcslashes($m[2])];
                }
            }

            return $out;
        };
        $changed = [
            'rpos_api' => ['rpos_api_error_clock_off', 'rpos_api_error_no_spot'],
            'rpos_clock' => ['rpos_clock_off_ask'],
            'rpos_config' => ['rpos_config_clock_who', 'rpos_config_clock_on_spots', 'rpos_config_spot_moved', 'rpos_config_spot_moved_button'],
            'rpos_ewallet' => ['rpos_ewallet_none_ask', 'rpos_ewallet_off', 'rpos_ewallet_set_viewing', 'rpos_ewallet_set_who', 'rpos_ewallet_fees_lead', 'rpos_ewallet_fees_steps'],
            'rpos_help' => ['rpos_help_ask_opening_a'],
            'rpos_sync' => ['rpos_sync_error_clock_off', 'rpos_sync_error_system_only', 'rpos_sync_error_tab'],
        ];
        foreach ($changed as $file => $keys) {
            $en = $pairs('en-US', $file);
            $tl = $pairs('tl-PH', $file);
            $this->assertSame(array_column($en, 0), array_column($tl, 0), $file . ': the same keys in the same order');
            $en = array_column($en, 1, 0);
            $tl = array_column($tl, 1, 0);
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $en, $key);
                foreach (self::BANNED as $re) {
                    $this->assertDoesNotMatchRegularExpression($re, $tl[$key], $key);
                }
                // the shop's tabs are no longer said to be Radiance support's
                if ($key !== 'rpos_sync_error_system_only') {
                    $this->assertStringNotContainsString('Radiance support', $en[$key], $key);
                    $this->assertStringNotContainsString('Radiance support', $tl[$key], $key);
                }
                // nor the time clock's spots on Stock (#328)
                $this->assertStringNotContainsString('Settings > Stock', $en[$key], $key);
                $this->assertStringNotContainsString('Mga setting > Lokasyon', $tl[$key], $key);
            }
        }
    }
}

<?php
namespace RposConfig;

require_once __DIR__ . '/Options.php';
require_once __DIR__ . '/NumberLocale.php';
require_once __DIR__ . '/Crypt.php';
require_once __DIR__ . '/Rules.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Checks.php';
require_once __DIR__ . '/Kitchen_store.php';

use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Support;
use Radiance\TimeClock;
use Radiance\Wallets;

/**
 * The saves of the Settings tabs the shop may change (core/SettingsTabs::SHOP, #320): what the tab's form posts,
 * checked by the tab's own rules (Rules) and written as Settings writes it (Store, core/TimeClock, core/Wallets), with
 * the same activity lines, by $person_id. The one place both the web (modules/config Config::save_<tab>) and a paired
 * device (POST sync/office/settings, modules/sync/lib/Sync_office) save a tab through, so neither has a copy of the
 * rules. Who may save is not asked here: the callers ask core/SettingsTabs first.
 * Each returns ['saved' => nothing refused, 'errors' => field => words, 'warnings' => [words], 'values' => the
 * app_config keys written => their text] and the tab's own parts: 'problems' (Language and region's checks as saved),
 * 'logo' (Information: the stored logo's name, when a new one came), 'enabled' and 'rows' (Reward, Table: the switch and
 * the rows as saved), 'on' (Time clock, E-wallets: the switch).
 */
final class Saves
{
    /** The tabs saved here (SettingsTabs::SHOP), each with its save */
    public const TABS = ['info', 'general', 'locale', 'barcode', 'receipt', 'invoice', 'reward', 'table', 'kitchen', 'clock', 'ewallets'];

    /** The language files Settings' rules and words read (Config's own; a paired device's save loads the same) */
    public const LANG = ['config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'error', 'rpos_extra', 'rpos_bir', 'rpos_setup', 'rpos_ewallet', 'rpos_kitchen', 'cashups', 'rpos_cashups', 'common'];

    /**
     * Save $tab from $post (one of TABS)
     * @param array<string, mixed> $post what the tab's form posts
     * @param (callable(): array{0: string|null, 1: string|null})|null $logo Information's logo, asked only once the rest
     *        passed: [the stored file's name or null for none, the words of its refusal or null] (the web's upload)
     * @return array<string, mixed>
     */
    public static function save(object $db, string $tab, array $post, int $person_id, ?callable $logo = null): array
    {
        // a feature the admin has off for the shop (#326, core/Features): its own tab is never saved (the callers refuse it
        // first), and its fields on another tab (Settings > General) are not read, so their values stay as they were
        if (!\Radiance\Features::tab_on($tab)) {
            throw new \InvalidArgumentException('radiance-pos: the Settings tab ' . $tab . ' is of a feature that is off');
        }
        $post = \Radiance\Features::strip($post);

        return match ($tab) {
            'info' => self::info($db, $post, $person_id, $logo),
            'general' => self::general($db, $post, $person_id),
            'locale' => self::checked($db, 'locale', Rules::locale($post, Store::config($db)), $person_id),
            'barcode' => self::values($db, Rules::barcode($post, self::barcode_fonts()), $person_id),
            // the BIR receipt (invoice) only with what it prints (Checks, #89)
            'receipt' => self::values($db, Rules::receipt($post, Store::config($db), Store::machines($db)), $person_id),
            'invoice' => self::values($db, Rules::invoice($post), $person_id),
            'reward' => self::rewards($db, $post, $person_id),
            'table' => self::tables($db, $post, $person_id),
            'kitchen' => self::kitchen($db, $post, $person_id),
            'clock' => self::turn($db, TimeClock::SWITCH, ($post[TimeClock::SWITCH] ?? '') === '1', $person_id),
            'ewallets' => self::turn($db, Wallets::SWITCH, ($post[Wallets::SWITCH] ?? '') === '1', $person_id),
            default => throw new \InvalidArgumentException('radiance-pos: no shop Settings tab ' . $tab),
        };
    }

    /**
     * Settings > Information: the shop's name, address and contacts and the receipt's return policy; a new logo (the
     * web's upload) only once the rest passed; no new logo keeps the stored one (C-058: never cleared by a save)
     */
    private static function info(object $db, array $post, int $person_id, ?callable $logo): array
    {
        $result = Rules::info($post);
        $errors = $result['errors'];
        $values = $result['values'];
        $stored = null;
        if ($errors === [] && $logo !== null) {
            [$stored, $refused] = $logo();
            if ($refused !== null) {
                $errors['company_logo'] = $refused;
            } elseif ($stored !== null) {
                $values['company_logo'] = $stored;
            }
        }
        if ($errors === []) {
            Store::save_config($db, $values, $person_id);
        }

        return ['saved' => $errors === [], 'errors' => $errors, 'warnings' => [], 'values' => $errors === [] ? $values : [], 'logo' => $errors === [] ? $stored : null];
    }

    /**
     * Settings > General, with the office icon and the category dropdown (Rules::general); Application status, its
     * notice and the item attributes switch are Radiance support's (C-052, #155)
     */
    private static function general(object $db, array $post, int $person_id): array
    {
        $result = Rules::general($post, Support::is($db, $person_id), AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'));
        if ($result['errors'] === []) {
            $db->transaction(static function ($db) use ($result, $person_id): void {
                if ($result['office_group'] !== null) {
                    Store::set_office_group($db, $result['office_group']);
                }
                if ($result['category_dropdown'] !== null) {
                    Store::set_category_dropdown($db, $result['category_dropdown']);
                }
                Store::save_config($db, $result['values'], $person_id);
            });
        }

        return ['saved' => $result['errors'] === [], 'errors' => $result['errors'], 'warnings' => $result['warnings'], 'values' => $result['errors'] === [] ? $result['values'] : []];
    }

    /**
     * A sectioned tab (Rules::sections: Language and region; Tax, Radiance support's, through Config) saved, and its
     * checks worked out again from the settings as they now are; a save that leaves problems says so in a warning
     */
    public static function checked(object $db, string $tab, array $result, ?int $person_id): array
    {
        $saved = $result['errors'] === [];
        if ($saved && $result['values'] !== []) {
            Store::save_config($db, $result['values'], $person_id);
        }
        $config = Store::config($db);
        $problems = $tab === 'tax' ? Store::bir_badge($db, $config)['problems'] : Checks::locale($config);
        $warnings = $result['warnings'];
        if ($problems !== []) {
            $warnings[] = Lang::line('rpos_setup_saved_with_checks', (string) count($problems));
        }

        return ['saved' => $saved, 'errors' => $result['errors'], 'warnings' => $warnings, 'values' => $saved ? $result['values'] : [], 'problems' => $problems];
    }

    /** A tab of app_config values alone (Barcode, Receipt, Invoice) saved in one transaction */
    private static function values(object $db, array $result, int $person_id): array
    {
        $saved = $result['errors'] === [];
        if ($saved && $result['values'] !== []) {
            Store::save_config($db, $result['values'], $person_id);
        }

        return ['saved' => $saved, 'errors' => $result['errors'], 'warnings' => $result['warnings'], 'values' => $saved ? $result['values'] : []];
    }

    /** Settings > Reward: the switch, and while on the packages (customer_reward[<id>], reward_points[<id>], the _new[] pairs) */
    private static function rewards(object $db, array $post, int $person_id): array
    {
        $enabled = Batch::flag_value($post, 'customer_reward_enable') === '1';
        $result = $enabled ? Rules::rewards($post, Store::rewards($db)) : ['rows' => [], 'errors' => []];
        if ($result['errors'] === []) {
            Store::save_rewards($db, $enabled, $result['rows'], $person_id);
        }

        return ['saved' => $result['errors'] === [], 'errors' => $result['errors'], 'warnings' => [], 'values' => $result['errors'] === [] ? ['customer_reward_enable' => $enabled ? '1' : '0'] : [],
            'enabled' => $enabled, 'rows' => Store::rewards($db)];
    }

    /** Settings > Table: the switch, and while on the tables (dinner_table[<id>], dinner_table_new[]) */
    private static function tables(object $db, array $post, int $person_id): array
    {
        $enabled = Batch::flag_value($post, 'dinner_table_enable') === '1';
        $result = $enabled ? Rules::tables($post, Store::tables($db)) : ['rows' => [], 'errors' => []];
        if ($result['errors'] === []) {
            Store::save_tables($db, $enabled, $result['rows'], $person_id);
        }

        return ['saved' => $result['errors'] === [], 'errors' => $result['errors'], 'warnings' => [], 'values' => $result['errors'] === [] ? ['dinner_table_enable' => $enabled ? '1' : '0'] : [],
            'enabled' => $enabled, 'rows' => Store::tables($db)];
    }

    /**
     * Settings > Kitchen (#392, T9): the default station (kitchen_default_station), '' for none; an active station's id
     * otherwise. The stations and the routes are rows, saved by their own writes (Kitchen_store), as a device's push does.
     */
    private static function kitchen(object $db, array $post, int $person_id): array
    {
        $key_name = \Radiance\KitchenRouting::DEFAULT_KEY;
        $given = trim((string) ($post[$key_name] ?? ''));
        $error = null;
        if ($given !== '' && !ctype_digit($given)) {
            $error = 'rpos_kitchen_err_missing';
        } else {
            $error = Kitchen_store::set_default($db, $given === '' ? null : (int) $given, $person_id);
        }

        return ['saved' => $error === null, 'errors' => $error === null ? [] : [$key_name => Lang::line($error)], 'warnings' => [], 'values' => $error === null ? [$key_name => $given] : []];
    }

    /**
     * The Time clock's or the E-wallets' switch (#210, #212): on or off, logged by its own class (clock.turned_on,
     * wallet.turned_off …; nothing logged when it already was so); nothing of it is deleted
     */
    private static function turn(object $db, string $key, bool $on, int $person_id): array
    {
        if ($key === TimeClock::SWITCH) {
            TimeClock::turn($db, $on, $person_id);
        } else {
            Wallets::turn($db, $on, $person_id);
        }

        return ['saved' => true, 'errors' => [], 'warnings' => [], 'values' => [$key => $on ? '1' : '0'], 'on' => $on];
    }

    /** The barcode fonts offered (public/fonts); a font the shop saved that this install does not have stays selectable */
    public static function barcode_fonts(): array
    {
        $fonts = Options::barcode_fonts(APPPATH . 'public/fonts');
        $stored = AppConfig::get('barcode_font');
        if ($stored !== '' && !isset($fonts[$stored])) {
            $fonts[$stored] = $stored;
        }

        return $fonts;
    }
}

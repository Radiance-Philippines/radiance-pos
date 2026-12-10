<?php
namespace Radiance;

/**
 * Who may save which Settings tab: the one rule (#320; owner, 2026-11-11, relayed by the PM from the POSV3 Android
 * session: "huy bakit hindi maedit ng owner / admin yung settings ???? sa android???", dialog "Ilang tab lang"; and to
 * POS v3 web, who exactly: "Anyone with Settings"). It changes #275's "only system users" (core/Support::SYSTEM_ONLY)
 * for Settings' tabs alone:
 * - SHOP: the tabs the shop saves again, by anyone who holds the Settings permission (the "config" module grant):
 *   Shop (Information, General, Language and region, Barcode), Selling (Receipt, Invoice, Reward, Table), Time clock
 *   (with each branch's time clock spot on the map since #328; owner, 2026-11-12: "Move them to Time clock") and
 *   E-wallets;
 * - SUPPORT: the tabs that stay Radiance support's: Tax (VAT, TIN, the BIR machines: the no-penalty rule), Stock (the
 *   branches: added, renamed, archived, restored) and Setup (System info, Email, Integrations, License).
 * Radiance support (core/Support::is) saves every tab. Item attributes and Notices stay the system user's
 * (Support::SYSTEM_ONLY); this is about Settings' tabs only.
 * Every write of modules/config is named here with its tab (ENDPOINTS: Config::allow_post asks may_post with the
 * method's own name; one not named is Radiance support's), and the owner's two earlier exceptions keep working
 * (OWNER_TOO). The setup guide saves Settings too: each step follows the tabs it saves (SETUP_STEPS). A paired device
 * saves the shop's tabs through POST sync/office/settings (modules/sync/lib/Sync_office) and learns them from the
 * pull's answer (editable($db, $person, true)).
 * Tested: tests/SettingsTabsHttpTest.php (the web and the device), tests/SettingsTabsTest.php (the map).
 */
final class SettingsTabs
{
    /** The tabs the shop saves (anyone with the Settings permission), in Settings' order */
    public const SHOP = ['info', 'general', 'locale', 'barcode', 'receipt', 'invoice', 'reward', 'table', 'clock', 'ewallets'];

    /** The tabs Radiance support alone saves: Tax, Stock, and Setup with its pills */
    public const SUPPORT = ['tax', 'stock', 'system', 'system_info', 'email', 'integrations', 'license'];

    /**
     * Every POST of modules/config (Config's method => the tab it saves). A tab's form, its rows and its slide-overs:
     * the Information tab's logo, the Language and region tab's number check, the E-wallets tab's wallets and their
     * fees, the Tax tab's BIR machines, the Stock tab's branches, the Time clock tab's spots (views/stock_spots.php on the
     * Time clock tab since #328), the Integrations pill's Mailchimp check and Google switch
     */
    public const ENDPOINTS = [
        'save_info' => 'info', 'remove_logo' => 'info',
        'save_general' => 'general',
        'save_tax' => 'tax', 'save_machine' => 'tax', 'remove_machine' => 'tax', 'use_machine' => 'tax', 'stop_machine' => 'tax',
        'save_locale' => 'locale', 'check_number_locale' => 'locale',
        'save_barcode' => 'barcode',
        'save_locations' => 'stock', 'archive_location' => 'stock', 'restore_location' => 'stock',
        'save_receipt' => 'receipt',
        'save_invoice' => 'invoice',
        'save_rewards' => 'reward',
        'save_tables' => 'table', 'save_mesa_table' => 'table', 'save_mesa_area' => 'table', 'move_mesa_area' => 'table', 'archive_mesa_area' => 'table', 'restore_mesa_area' => 'table',
        'archive_mesa_tables' => 'table', 'restore_mesa_tables' => 'table', 'move_mesa_tables' => 'table',
        'save_clock' => 'clock', 'save_spot' => 'clock',
        'save_ewallets' => 'ewallets', 'save_wallet' => 'ewallets', 'archive_wallet' => 'ewallets', 'save_wallet_fees' => 'ewallets',
        'save_email' => 'email',
        'save_mailchimp' => 'integrations', 'check_mailchimp_api_key' => 'integrations', 'save_google' => 'integrations',
    ];

    /**
     * The owner's dialogs of 2026-11-09 that gave these back to the shop whatever their tab: "This PC = BIR machine"
     * (this PC is a BIR machine, or no longer one, done on the very device: Tax) and "Owner may set it" (an e-wallet's
     * fees: "prices are the shop's business")
     */
    public const OWNER_TOO = ['use_machine', 'stop_machine', 'save_wallet_fees'];

    /**
     * The setup guide's steps (modules/setup Setup_state::STEPS) => the tabs each saves: a step is saved by whoever may
     * save all of them; the rest see it read-only and go on (the overview saves nothing)
     */
    public const SETUP_STEPS = [
        'overview' => [],
        'business' => ['info'],
        'bir' => ['tax'],
        'vat' => ['tax'],
        'receipt' => ['receipt', 'info'],
        'cash' => ['general'],
        'location' => ['stock'],
        'language' => ['locale'],
    ];

    /**
     * Whether $person_id may save $tab: Radiance support any tab; anyone with the Settings permission a SHOP tab. A tab of
     * a feature the admin has off for the shop (#326, core/Features::TABS: Time clock, E-wallets, Invoice) is nobody's
     * while it's off: it isn't in Settings, nor in a device's settings.editable
     */
    public static function may_edit(object $db, int $person_id, string $tab): bool
    {
        if ($person_id <= 0 || !Features::tab_on($tab)) {
            return false;
        }
        if (Support::is($db, $person_id)) {
            return true;
        }

        return in_array($tab, self::SHOP, true) && Grants::has_module($db, $person_id, 'config');
    }

    /**
     * Whether $person_id may make the POST config/<$endpoint>: its tab's rule, the owner's exceptions for the Settings
     * permission; a write not named in ENDPOINTS is Radiance support's
     */
    public static function may_post(object $db, int $person_id, string $endpoint): bool
    {
        $tab = self::ENDPOINTS[$endpoint] ?? null;
        if ($tab === null) {
            return $person_id > 0 && Support::is($db, $person_id);
        }
        if (!Features::tab_on($tab)) {
            return false;
        }
        if (in_array($endpoint, self::OWNER_TOO, true)) {
            return $person_id > 0 && (Support::is($db, $person_id) || Grants::has_module($db, $person_id, 'config'));
        }

        return self::may_edit($db, $person_id, $tab);
    }

    /**
     * The tabs $person_id may save, the shop's first (SHOP, then SUPPORT, each in Settings' order); $device: only those
     * a paired device saves (the SHOP tabs: POST sync/office/settings takes no other), the field the pull's answer
     * carries (settings.editable)
     * @return list<string>
     */
    public static function editable(object $db, int $person_id, bool $device = false): array
    {
        $tabs = $device ? self::SHOP : array_merge(self::SHOP, self::SUPPORT);

        return array_values(array_filter($tabs, static fn (string $tab): bool => self::may_edit($db, $person_id, $tab)));
    }

    /** Whether $person_id may open the setup guide: a step of it saves a SHOP tab (the rest are shown read-only) */
    public static function may_open_setup(object $db, int $person_id): bool
    {
        return $person_id > 0 && (Support::is($db, $person_id) || Grants::has_module($db, $person_id, 'config'));
    }

    /** Whether $person_id may save the setup guide's $step: every tab it saves (a step not known: Radiance support's) */
    public static function may_save_step(object $db, int $person_id, string $step): bool
    {
        if (!isset(self::SETUP_STEPS[$step])) {
            return $person_id > 0 && Support::is($db, $person_id);
        }
        foreach (self::SETUP_STEPS[$step] as $tab) {
            if (!self::may_edit($db, $person_id, $tab)) {
                return false;
            }
        }

        return self::may_open_setup($db, $person_id);
    }
}

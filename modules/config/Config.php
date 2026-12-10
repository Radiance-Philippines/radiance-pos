<?php
require_once __DIR__ . '/lib/Options.php';
require_once __DIR__ . '/lib/NumberLocale.php';
require_once __DIR__ . '/lib/Crypt.php';
require_once __DIR__ . '/lib/Rules.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/Mesa.php';
require_once __DIR__ . '/lib/Logo.php';
require_once __DIR__ . '/lib/Mailchimp.php';
require_once __DIR__ . '/lib/Form.php';
require_once __DIR__ . '/lib/SystemInfo.php';
require_once __DIR__ . '/lib/Licenses.php';
require_once dirname(__DIR__) . '/table/Table_query.php';
require_once dirname(__DIR__) . '/table/Table_list.php';
require_once dirname(__DIR__) . '/reports/bir/Bir_format.php';
require_once dirname(__DIR__) . '/reports/bir/Bir_device.php';
require_once __DIR__ . '/lib/Checks.php';
require_once __DIR__ . '/lib/Sections.php';
require_once __DIR__ . '/lib/Saves.php';
require_once dirname(__DIR__) . '/cashups/lib/Wallet_rules.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\SettingsTabs;
use RposConfig\Checks;
use RposConfig\Crypt;
use RposConfig\Form;
use RposConfig\Licenses;
use RposConfig\Logo;
use RposConfig\Mailchimp;
use RposConfig\Mesa;
use RposConfig\NumberLocale;
use RposConfig\ReservedName;
use RposConfig\Rules;
use RposConfig\Saves;
use RposConfig\Store;
use RposConfig\SystemInfo;

/**
 * Settings: the shop's app_config, its stock locations,
 * reward packages and tables, tab by tab.
 *   GET  config                    the page, on the Information tab
 *   GET  config/tab/<tab>          a tab (HTMX: just the tabs and the tab; otherwise the whole page on that tab)
 *   POST config/save_<tab>         save a tab: a toast (HX-Trigger rpos-toast) and the parts it changed, never a new page
 *   POST config/remove_logo        clear the company logo
 *   GET  config/logo               the stored logo (from the shop's uploads folder)
 *   POST config/check_number_locale, config/check_mailchimp_api_key   JSON, for the page's checks
 *   GET  config/backup_db          a consistent copy of the shop's database file (VACUUM INTO), downloaded
 *   GET  config/system_quick_check System Info's PRAGMA quick_check line (HTMX, once the tab shows)
 *   GET  config/machine/<id>       a BIR machine's form (0: a new one), in the slide-over (#86, Settings > Tax)
 *   POST config/save_machine/<id>, config/remove_machine/<id>   save it, remove it (kept with its numbers)
 *   POST config/use_machine/<id>, config/stop_machine            this device is the machine / is no machine any more
 *   GET  config/spot/<location id> a branch's time-clock spot on a map (#204), in the slide-over: find its address, drop
 *                                  or drag the pin, how far (30–1000 m); POST config/save_spot/<location id> saves it.
 *                                  The spots are on the Time clock tab (#328), the shop's: anyone with Settings
 *   POST config/save_clock         the shop's Time clock switch (#210, the Time clock tab): on or off, by the owner or an
 *                                  admin (the Settings grant, never while viewing as one of the shop's people); in the
 *                                  activity log (clock.turned_on / clock.turned_off). Off hides every time-clock screen
 *                                  (the branches' spots on that tab too); nothing of it is deleted
 *   POST config/save_ewallets      the shop's "Track GCash / e-wallets" switch (#212, the E-wallets tab): on or off, by
 *                                  the owner or an admin, in the activity log (wallet.turned_on / _off). Off: no
 *                                  wallet, no Cash-in / Cash-out anywhere, GCash just a payment type; nothing deleted
 *   GET  config/wallet/<id>        a wallet's form in three steps (0: a new one), in the slide-over; POST
 *                                  config/save_wallet/<id> goes Back / Next and saves it; POST config/archive_wallet/<id>
 *                                  archives or restores it (never deleted)
 * Only an employee with the "config" grant may open it (others get the no-access page, 403). Every write is a POST with
 * the CSRF token (modules/guard) and runs in one Db::transaction(), by whoever may save its tab (core/SettingsTabs,
 * #320; owner, 2026-11-11: "Ilang tab lang", "Anyone with Settings"): the shop's tabs (Information, General, Language
 * and region, Barcode, Receipt, Invoice, Reward, Table, Time clock, E-wallets) by anyone with the Settings permission,
 * Tax, Stock and Setup by Radiance support alone (#275, "only system users"): to the rest those are read-only, a save
 * refused 403. The shop's tabs save through RposConfig\Saves, as a paired device does (POST sync/office/settings).
 */
class Config extends Trongate
{
    /**
     * tab id => [name key, title key, save method] (manage.php's tabs, then the System tab's own); a tab of a feature the
     * admin has off for the shop (#326, core/Features::TABS: Time clock, E-wallets, Invoice) is left out (tabs())
     */
    public const TABS = [
        'info' => ['config_info', 'config_info_configuration'],
        'general' => ['config_general', 'config_general_configuration'],
        'tax' => ['config_tax', 'config_tax_configuration'],
        'locale' => ['config_locale', 'config_locale_configuration'],
        'barcode' => ['config_barcode', 'config_barcode_configuration'],
        'stock' => ['config_location', 'config_location_configuration'],
        'receipt' => ['config_receipt', 'config_receipt_configuration'],
        'invoice' => ['config_invoice', 'config_invoice_configuration'],
        'reward' => ['config_reward', 'config_reward_configuration'],
        'table' => ['config_table', 'config_table_configuration'],
        // the shop's Time clock switch (#210; owner, 2026-11-02: "only show if the time clock feature is enabled")
        'clock' => ['rpos_config_clock_tab', 'rpos_config_clock_tab_title'],
        // the shop's GCash / e-wallets switch and its wallets (#212; owner, 2026-11-02: optional, off by default)
        'ewallets' => ['rpos_ewallet_tab', 'rpos_ewallet_tab_title'],
        'system' => ['config_system_conf', 'config_system_conf'],
    ];
    /** system_config.php's pills: System Info first (named "Setup & Conf" there too), License last (no Order: Q18) */
    public const SYSTEM_TABS = [
        'system_info' => ['config_system_conf', 'config_system_conf'],
        'email' => ['config_email', 'config_email_configuration'],
        'integrations' => ['config_integrations', 'config_integrations_configuration'],
        'license' => ['config_license', 'config_license_configuration'],
    ];

    /** the Lucide icon (a glyphicon class of public/css/rpos-icons.css) before each tab's and sub-pill's name (#393) */
    public const TAB_ICONS = [
        'info' => 'store', 'general' => 'sliders-horizontal', 'tax' => 'landmark', 'locale' => 'languages',
        'barcode' => 'barcode', 'stock' => 'warehouse', 'receipt' => 'receipt', 'invoice' => 'file-text',
        'reward' => 'gift', 'table' => 'armchair', 'clock' => 'time', 'ewallets' => 'wallet', 'system' => 'cog',
        'system_info' => 'info-sign', 'email' => 'envelope', 'integrations' => 'plug', 'license' => 'badge-check',
    ];

    private ?Db $db = null;

    /**
     * The tabs the shop's Settings shows: TABS without those of a feature the admin has off (#326)
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tabs(): array
    {
        return array_filter(self::TABS, static fn (string $tab): bool => \Radiance\Features::tab_on($tab), ARRAY_FILTER_USE_KEY);
    }

    public function __construct(?string $module_name = null)
    {
        parent::__construct($module_name);
        foreach (Saves::LANG as $file) {
            Lang::load($file);
        }
    }

    public function index(): void
    {
        $this->allow();
        $this->page('info');
    }

    public function tab(): void
    {
        $this->allow();
        $tab = strtolower((string) segment(3));
        // a tab of a feature the admin has off for the shop (#326, core/Features::TABS) is not there, as an unknown one
        if ((!isset(self::TABS[$tab]) && !isset(self::SYSTEM_TABS[$tab])) || !\Radiance\Features::tab_on($tab)) {
            $tab = 'info';
        }
        if ($this->htmx() && empty($_SERVER['HTTP_HX_HISTORY_RESTORE_REQUEST'])) {
            $this->render('page', $this->tab_data($tab));

            return;
        }
        $this->page($tab);
    }

    // ---------------------------------------------------------------- saves

    public function save_info(): void
    {
        $this->allow_post(__FUNCTION__);
        // the logo, once the rest passed: the demo shop takes no file (#169); C-058: no new logo keeps the stored one
        // (never cleared by a save); Remove Image is its own request
        $logo = static function (): array {
            if (\Radiance\Demo::on() && is_array($_FILES['company_logo'] ?? null) && (int) ($_FILES['company_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                return [null, \Radiance\Demo::line('rpos_demo_no_upload')];
            }

            return Logo::store($_FILES['company_logo'] ?? [], Logo::dir());
        };
        $result = Saves::save($this->db(), 'info', $_POST, $this->person_id(), $logo);
        $this->saved('info', $result['errors'], $result['warnings'], $result['logo'] !== null ? $this->view_html('logo', ['logo' => $result['logo'], 'oob' => true]) : '');
    }

    public function remove_logo(): void
    {
        $this->allow_post(__FUNCTION__);
        Store::save_config($this->db(), ['company_logo' => ''], $this->person_id());
        $this->saved('info', [], [], $this->view_html('logo', ['logo' => '', 'oob' => true]));
    }

    /** The stored logo, read from the shop's uploads folder (the preview on the Information tab) */
    public function logo(): void
    {
        $this->allow();
        $path = Logo::path(AppConfig::get('company_logo'), Logo::dir());
        if ($path === null) {
            http_response_code(404);

            return;
        }
        $info = getimagesize($path);
        header('Content-Type: ' . $info['mime']);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=300');
        readfile($path);
    }

    public function save_general(): void
    {
        $this->allow_post(__FUNCTION__);
        $this->save_values('general', Saves::save($this->db(), 'general', $_POST, $this->person_id()));
    }

    /**
     * Settings > Buwis (#89): saved with the BIR setup checks (Checks::tax: a refusal whose field is posted refuses the
     * save); the list of what is still wrong at the top of the tab is redrawn from the settings as saved
     */
    public function save_tax(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $stored = Store::config($db);
        $result = Rules::tax($_POST, Store::tax_code_options($db), Store::tax_category_options($db), Store::tax_jurisdiction_options($db), AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'),
            $stored, Store::vat_facts($db, $stored), date('Y-m-d'), Store::machines($db));
        $this->save_checked('tax', Saves::checked($db, 'tax', $result, $this->person_id()));
    }

    public function save_locale(): void
    {
        $this->allow_post(__FUNCTION__);
        $this->save_checked('locale', Saves::save($this->db(), 'locale', $_POST, $this->person_id()));
    }

    /** Config::ajax_check_number_locale (the example beside Localization, and the currency a locale brings) */
    public function check_number_locale(): void
    {
        $this->allow_post(__FUNCTION__);
        $result = NumberLocale::check(
            (string) ($_POST['number_locale'] ?? ''),
            (string) ($_POST['save_number_locale'] ?? ''),
            (string) ($_POST['currency_symbol'] ?? ''),
            ($_POST['thousands_separator'] ?? 'true') !== 'false'
        );
        $this->json($result);
    }

    public function save_barcode(): void
    {
        $this->allow_post(__FUNCTION__);
        $this->save_values('barcode', Saves::save($this->db(), 'barcode', $_POST, $this->person_id()));
    }

    public function save_receipt(): void
    {
        $this->allow_post(__FUNCTION__);
        // the BIR receipt (invoice) only with what it prints (Checks, #89)
        $this->save_values('receipt', Saves::save($this->db(), 'receipt', $_POST, $this->person_id()));
    }

    public function save_invoice(): void
    {
        $this->allow_post(__FUNCTION__);
        $this->save_values('invoice', Saves::save($this->db(), 'invoice', $_POST, $this->person_id()));
    }

    public function save_email(): void
    {
        $this->allow_post(__FUNCTION__);
        // a field Radiance Flow deploys (core/DeployedConfig) is never written from here, posted or not: the shop's own value stays
        $this->save_values('email', $this->write_values(Rules::email(array_diff_key($_POST, \Radiance\DeployedConfig::locks()), Crypt::key())));
    }

    public function save_mailchimp(): void
    {
        $this->allow_post(__FUNCTION__);
        $this->save_values('integrations', $this->write_values(Rules::mailchimp($_POST, Crypt::key())));
    }

    /** Config::ajax_check_mailchimp_api_key: the lists of a typed key, and whether the key works */
    public function check_mailchimp_api_key(): void
    {
        $this->allow_post(__FUNCTION__);
        $lists = Mailchimp::lists(trim((string) ($_POST['mailchimp_api_key'] ?? '')));
        $this->json([
            'success' => $lists !== [],
            'message' => Lang::line('config_mailchimp_key_' . ($lists !== [] ? '' : 'un') . 'successfully'),
            'mailchimp_lists' => $lists,
        ]);
    }

    public function save_locations(): void
    {
        $this->allow_post(__FUNCTION__);
        // C-033: only person 1 adds, renames or removes stock locations; person 1 is the
        // super user, Radiance support (core/Support, #124)
        if (!$this->radiance_support()) {
            $this->saved('stock', [], [], '', false);

            return;
        }
        $db = $this->db();
        $result = Rules::locations($_POST, Store::locations($db));
        $errors = $result['errors'];
        if ($errors === []) {
            try {
                Store::save_locations($db, $result['rows']);
            } catch (ReservedName $e) {
                foreach ($result['rows'] as $row) {
                    if ($row['name'] === $e->name) {
                        $errors[$row['field']] = Lang::line($e->message_key());
                    }
                }
            } catch (\Radiance\PlanLimit $e) {
                // the free plan's one branch (core/Plan): said on the new row(s), the existing ones kept as they are
                $known = Store::locations($db);
                foreach ($result['rows'] as $row) {
                    if ($row['id'] === null || !isset($known[$row['id']])) {
                        $errors[$row['field']] = $e->text();
                    }
                }
            }
        }
        $oob = $errors === [] ? $this->stock_html(true) : '';
        $this->saved('stock', $errors, [], $oob);
    }

    /**
     * POST config/archive_location/<id> (#123; owner, 2026-10-26: "branch archive only not deleted. contact radiance
     * support to return."): the location archived (Store::archive_location: its sales, stock history, reports, BIR
     * records, permissions and grants kept; no operation offers it). Who may change the locations (person 1, register
     * C-033: Radiance support) may; the last location is never archived. The confirm is the page's (stock_archived.php)
     */
    public function archive_location(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->radiance_support()) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_archive_refused'), 403);

            return;
        }
        try {
            $name = Store::archive_location($this->db(), $this->segment_id());
        } catch (\DomainException $e) {
            $this->location_answer('danger', Lang::line($e->getMessage() === 'last' ? 'rpos_config_stock_archive_last' : 'rpos_config_stock_location_not_found'), $e->getMessage() === 'last' ? 409 : 404);

            return;
        }
        $this->location_answer('success', Lang::line('rpos_config_stock_archived_done', $name));
    }

    /**
     * POST config/restore_location/<id> (#123): an archived location back (Store::restore_location). Radiance support
     * only: the operator account "super" (as the activity log's rule); anyone else is refused (403), whatever they post
     */
    public function restore_location(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->radiance_support()) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_restore_refused'), 403);

            return;
        }
        try {
            $name = Store::restore_location($this->db(), $this->segment_id());
        } catch (ReservedName $e) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_restore_name', $e->name), 409);

            return;
        } catch (\Radiance\PlanLimit $e) {
            $this->location_answer('danger', $e->text(), 409);

            return;
        } catch (\DomainException $e) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_location_not_found'), 404);

            return;
        }
        $this->location_answer('success', Lang::line('rpos_config_stock_restored_done', $name));
    }

    /** Radiance support: the operator account "super" (core/Support, the one definition), as the activity log reads it */
    private function radiance_support(): bool
    {
        return \Radiance\Support::is($this->db(), $this->person_id());
    }

    /**
     * What Settings > Stock locations shows (stock.php, stock_rows.php, stock_archived.php); clock_on: the line that says
     * the branches' time clock spots are on the Time clock tab now (#328)
     */
    private function stock_data(): array
    {
        $db = $this->db();

        return ['locations' => Store::locations($db), 'archived' => Store::archived_locations($db), 'can_archive' => $this->radiance_support(), 'can_restore' => $this->radiance_support(),
            'clock_on' => \Radiance\TimeClock::on($db)];
    }

    // ---------------------------------------------------------------- the shop's Time clock switch (#210)
    // Owner, 2026-11-02: "only show if the time clock feature is enabled"; his dialog: a switch here that the owner or an
    // admin changes (the Settings permission: a shop's tab again since #320), every shop starting off (no stored value),
    // the demo on. Off: no QR on the sign-in page or in the top bar, no timesheet, the phone's time clock refused
    // (core/TimeClock::this_pc, ::punch, modules/api); the punches, fixes, phones, PCs and spots are never touched.

    /** POST config/save_clock: the switch saved and logged (core/TimeClock::turn, through Saves); a toast, and the tab redrawn */
    public function save_clock(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->may_clock()) {
            $this->clock_answer('danger', Lang::line('rpos_config_clock_viewing'), 403);

            return;
        }
        $on = Saves::save($this->db(), 'clock', $_POST, $this->person_id())['on'];
        $this->clock_answer('success', Lang::line($on ? 'rpos_config_clock_saved_on' : 'rpos_config_clock_saved_off'));
    }

    // ---------------------------------------------------------------- the shop's Google sign-in switch (core/Google)
    // The owner's answer (2026-11-09): on at release, Radiance support may turn it off for a shop, always off on the demo.
    // Off: no Google button or Profile block, Google's sessions end (modules/guard); the links stay.

    /** POST config/save_google: the switch saved (Radiance support: allow_post, as every Settings save) and logged; a toast, the card again */
    public function save_google(): void
    {
        $this->allow_post(__FUNCTION__);
        Lang::load('rpos_google');
        if (\Radiance\Demo::on() || \Radiance\Support::viewing() !== 0) {
            $this->google_answer('danger', Lang::line('common_system_only'), 403);

            return;
        }
        $on = ($_POST[\Radiance\Google::SWITCH] ?? '') === '1';
        Store::save_config($this->db(), [\Radiance\Google::SWITCH => $on ? '1' : '0']);
        \Radiance\AppConfig::load($this->db());
        $this->google_answer('success', Lang::line($on ? 'rpos_google_config_saved_on' : 'rpos_google_config_saved_off'));
    }

    /** What the Integrations tab's Google card shows (google.php) */
    private function google_data(): array
    {
        Lang::load('rpos_google');

        return ['google_on' => !\Radiance\Demo::on() && \Radiance\Google::switched_on(), 'google_configured' => \Radiance\Google::configured(), 'google_demo' => \Radiance\Demo::on(),
            'can_google' => SettingsTabs::may_edit($this->db(), $this->person_id(), 'integrations') && \Radiance\Support::viewing() === 0];
    }

    /** The switch's answer: a toast and (HTMX) the card again, out of band; without scripts back to the tab */
    private function google_answer(string $type, string $message, int $status = 200): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/integrations'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->view_html('google', $this->google_data() + ['oob' => true]);
        }
    }

    /** Who turns the time clock on or off: the Settings grant (allow()), never someone seeing the shop as one of its people (#130) */
    private function may_clock(): bool
    {
        return \Radiance\Support::viewing() === 0;
    }

    /** What the Time clock tab shows (clock.php): the switch, and while it is on each branch's spot (stock_spots.php, #328) */
    private function clock_data(): array
    {
        return ['clock_on' => \Radiance\TimeClock::on($this->db()), 'can_clock' => $this->may_clock()] + $this->spots_data();
    }

    /** The switch's answer: a toast and (HTMX) the tab's card again, out of band; without scripts back to the tab */
    private function clock_answer(string $type, string $message, int $status = 200): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/clock'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->view_html('clock', $this->clock_data() + ['oob' => true]);
        }
    }

    // ---------------------------------------------------------------- GCash and e-wallets (#212)
    // Owner, 2026-11-02, his dialog: optional, off by default (no stored value), a switch here that the owner or an admin
    // changes (the Settings permission: a shop's tab again since #320), the demo on. On, the wallets are set up here
    // (several per branch: GCash, Maya, a partner-outlet wallet), each in three steps: the wallet, its services and
    // fees, the balance it starts with.

    /** POST config/save_ewallets: the switch saved and logged (core/Wallets::turn, through Saves); a toast, and the tab redrawn */
    public function save_ewallets(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->may_clock()) {
            $this->ewallets_answer('danger', Lang::line('rpos_ewallet_set_viewing'), 403);

            return;
        }
        $on = Saves::save($this->db(), 'ewallets', $_POST, $this->person_id())['on'];
        $this->ewallets_answer('success', Lang::line($on ? 'rpos_ewallet_set_saved_on' : 'rpos_ewallet_set_saved_off'));
    }

    /** GET config/wallet/<id>: a wallet's form at its first step (0: a new wallet), in the slide-over */
    public function wallet(): void
    {
        $this->allow();
        $store = new Wallet_store($this->db());
        $id = $this->segment_id();
        $wallet = $id > 0 ? $store->wallet($id) : null;
        if (!\Radiance\Wallets::on($this->db()) || ($id > 0 && $wallet === null)) {
            http_response_code(404);
            echo rpos_t('rpos_ewallet_entry_missing');

            return;
        }
        $locations = Store::locations($this->db());
        echo $this->view_html('wallet_form', ['wallet' => $wallet, 'step' => 'wallet', 'values' => Wallet_rules::values($wallet, $locations), 'errors' => [], 'locations' => $locations]);
    }

    /**
     * POST config/save_wallet/<id>: Back and Next through the steps (each checked before the next), then saved
     * (Wallet_store::save_wallet: a new wallet starts from its balance and makes the fee items); a toast and the tab's
     * wallets again, the dialog closed
     */
    public function save_wallet(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $store = new Wallet_store($db);
        $id = $this->segment_id();
        $wallet = $id > 0 ? $store->wallet($id) : null;
        if (!\Radiance\Wallets::on($db) || !$this->may_clock() || ($id > 0 && $wallet === null)) {
            $this->ewallets_answer('danger', Lang::line(\Radiance\Wallets::on($db) ? 'rpos_ewallet_set_viewing' : 'rpos_ewallet_off'), 409);

            return;
        }
        $locations = Store::locations($db);
        $steps = $wallet === null ? Wallet_rules::STEPS : ['wallet', 'services'];
        $step = (string) ($_POST['step'] ?? 'wallet');
        $at = in_array($step, $steps, true) ? (int) array_search($step, $steps, true) : 0;
        $action = (string) ($_POST['rpos_action'] ?? 'next');
        $taken = static function (int $location, string $type) use ($store, $wallet): bool {
            foreach ($store->wallets() as $other) {
                if ((int) $other['takes_sales'] === 1 && (int) $other['location_id'] === $location && strcasecmp((string) $other['payment_type'], $type) === 0
                    && (int) $other['wallet_id'] !== (int) ($wallet['wallet_id'] ?? 0)) {
                    return true;
                }
            }

            return false;
        };
        $form = fn (string $to, array $values, array $errors): string => $this->view_html('wallet_form', ['wallet' => $wallet, 'step' => $to, 'values' => $values, 'errors' => $errors, 'locations' => $locations]);
        if ($action === 'back' || $action === 'change') {
            $parsed = Wallet_rules::parse($_POST, $locations, $wallet, 'wallet', $taken);
            echo $form($action === 'back' ? $steps[max(0, $at - 1)] : $steps[$at], $parsed['values'], []);

            return;
        }
        $parsed = Wallet_rules::parse($_POST, $locations, $wallet, $steps[$at], $taken);
        if ($parsed['errors'] !== []) {
            echo $form(Wallet_rules::step_of((string) array_key_first($parsed['errors'])), $parsed['values'], $parsed['errors']);

            return;
        }
        if ($at < count($steps) - 1) {
            echo $form($steps[$at + 1], $parsed['values'], []);

            return;
        }
        try {
            $saved = $store->save_wallet($wallet !== null ? (int) $wallet['wallet_id'] : null, $parsed['wallet'], $parsed['start'], $this->person_id(), date('Y-m-d H:i:s'));
        } catch (\Throwable $e) {
            error_log('radiance-pos config/save_wallet: ' . $e->getMessage());
            echo $form($steps[$at], $parsed['values'], ['_' => ['rpos_ewallet_not_saved', []]]);

            return;
        }
        $this->ewallets_answer('success', Lang::line($wallet === null ? 'rpos_ewallet_set_added' : 'rpos_ewallet_set_changed', $parsed['wallet']['name']), 200, true, $saved);
    }

    /**
     * GET config/wallet_fees/<id>: a wallet's fees alone, in the slide-over (owner, 2026-11-09: "Owner may set it"): its
     * Cash-in and Cash-out percent with their minimum, and whether a cashier may change a fee for one customer
     */
    public function wallet_fees(): void
    {
        $this->allow();
        $wallet = (new Wallet_store($this->db()))->wallet($this->segment_id());
        if (!\Radiance\Wallets::on($this->db()) || $wallet === null || (int) ($wallet['archived'] ?? 0) === 1) {
            http_response_code(404);
            echo rpos_t('rpos_ewallet_entry_missing');

            return;
        }
        echo $this->view_html('wallet_fees', ['wallet' => $wallet, 'values' => Wallet_rules::values($wallet, Store::locations($this->db())), 'errors' => []]);
    }

    /**
     * POST config/save_wallet_fees/<id>: the fees saved by the owner or an admin (the Settings grant: the owner's
     * exception of 2026-11-09, SettingsTabs::OWNER_TOO; the whole wallet is the shop's again since #320): only the
     * percent, the minimum and the switch are read, over the wallet as it is, through the wallet's own rules
     * (Wallet_rules::parse); in the activity log as a wallet's change
     */
    public function save_wallet_fees(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $store = new Wallet_store($db);
        $wallet = $store->wallet($this->segment_id());
        if (!\Radiance\Wallets::on($db) || !$this->may_clock() || $wallet === null || (int) ($wallet['archived'] ?? 0) === 1) {
            $this->ewallets_answer('danger', Lang::line(\Radiance\Wallets::on($db) ? 'rpos_ewallet_set_viewing' : 'rpos_ewallet_off'), 409);

            return;
        }
        $locations = Store::locations($db);
        $post = Wallet_rules::values($wallet, $locations);
        foreach (['cash_in_percent', 'cash_in_minimum', 'cash_out_percent', 'cash_out_minimum', 'fee_editable'] as $field) {
            if (array_key_exists($field, $_POST)) {
                $post[$field] = $_POST[$field];
            }
        }
        $parsed = Wallet_rules::parse($post, $locations, $wallet, 'services', static fn (): bool => false);
        $errors = array_intersect_key($parsed['errors'], array_flip(['cash_in_percent', 'cash_in_minimum', 'cash_out_percent', 'cash_out_minimum']));
        if ($errors !== []) {
            echo $this->view_html('wallet_fees', ['wallet' => $wallet, 'values' => $parsed['values'], 'errors' => $errors]);

            return;
        }
        try {
            $store->save_wallet((int) $wallet['wallet_id'], $parsed['wallet'], null, $this->person_id(), date('Y-m-d H:i:s'));
        } catch (\Throwable $e) {
            error_log('radiance-pos config/save_wallet_fees: ' . $e->getMessage());
            echo $this->view_html('wallet_fees', ['wallet' => $wallet, 'values' => $parsed['values'], 'errors' => ['_' => ['rpos_ewallet_not_saved', []]]]);

            return;
        }
        $this->ewallets_answer('success', Lang::line('rpos_ewallet_fees_saved', (string) $wallet['name']), 200, true, (int) $wallet['wallet_id']);
    }

    /** POST config/archive_wallet/<id>: archived (archived=1) or restored (0); its history stays */
    public function archive_wallet(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $store = new Wallet_store($db);
        $wallet = $store->wallet($this->segment_id());
        if (!\Radiance\Wallets::on($db) || !$this->may_clock() || $wallet === null) {
            $this->ewallets_answer('danger', Lang::line('rpos_ewallet_entry_missing'), 409);

            return;
        }
        $archived = ($_POST['archived'] ?? '1') === '1';
        $store->archive((int) $wallet['wallet_id'], $archived, $this->person_id());
        $this->ewallets_answer('success', Lang::line($archived ? 'rpos_ewallet_set_archived' : 'rpos_ewallet_set_restored', (string) $wallet['name']));
    }

    /** What the E-wallets tab shows (ewallets.php): the switch, and while on the wallets with their last count */
    private function ewallets_data(): array
    {
        $db = $this->db();
        $on = \Radiance\Wallets::on($db);
        $wallets = [];
        if ($on) {
            $store = new Wallet_store($db);
            foreach ($store->wallets(null, true) as $wallet) {
                $wallets[] = $wallet + ['last' => $store->last_count((int) $wallet['wallet_id'])];
            }
        }

        return ['ewallets_on' => $on, 'can_ewallets' => $this->may_clock(), 'wallets' => $wallets];
    }

    /** The switch's or a wallet's answer: a toast and (HTMX) the tab's card again, out of band; $close the dialog */
    private function ewallets_answer(string $type, string $message, int $status = 200, bool $close = false, ?int $highlight = null): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/ewallets'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + ($close ? ['rpos-dialog-close' => true] : []), JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->view_html('ewallets', $this->ewallets_data() + ['oob' => true, 'highlight' => $highlight]);
            // the fees list of someone who sees the tab read-only (views/wallet_fees_list.php, after the tab)
            if (!SettingsTabs::may_edit($this->db(), $this->person_id(), 'ewallets')) {
                echo $this->view_html('wallet_fees_list', $this->ewallets_data() + ['oob' => true]);
            }
        }
    }

    // ---------------------------------------------------------------- a branch's time-clock spot (#204)
    // Owner, 2026-11-01: "sa address and location talaga tayo amg bebase???", his choice: the map here AND a phone at the
    // branch (the app's Set the shop's spot here, modules/api clock_spot). The same TimeClock::set_spot and activity log.
    // On the Time clock tab since #328 (owner, 2026-11-12: "Move them to Time clock"): anyone with Settings sets them
    // (core/SettingsTabs: save_spot is the clock tab's); they were on Stock, which stays Radiance support's.

    /** config/spot/<location id>: the branch's spot on a map, in the slide-over */
    public function spot(): void
    {
        $this->allow();
        $location_id = $this->segment_id();
        $locations = Store::locations($this->db());
        if (!isset($locations[$location_id])) {
            http_response_code(404);
            echo rpos_t('rpos_config_stock_location_not_found');

            return;
        }
        if (!\Radiance\TimeClock::on($this->db())) {
            http_response_code(409);
            echo rpos_t('rpos_config_clock_spots_off');

            return;
        }
        echo $this->view_html('spot_form', ['location_id' => $location_id, 'name' => $locations[$location_id], 'spot' => Store::clock_spots($this->db())[$location_id] ?? null,
            'values' => [], 'errors' => [], 'can_spot' => $this->may_spot()]);
    }

    /** POST config/save_spot/<location id>: the form again with what to fix, or a toast and the spots again (it closes) */
    public function save_spot(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $location_id = $this->segment_id();
        $locations = Store::locations($db);
        if (!isset($locations[$location_id])) {
            $this->spot_answer('danger', Lang::line('rpos_config_stock_location_not_found'), 404);

            return;
        }
        if (!$this->may_spot()) {
            $this->spot_answer('danger', Lang::line('rpos_config_spot_refused'), 403);

            return;
        }
        if (!\Radiance\TimeClock::on($db)) {
            $this->spot_answer('danger', Lang::line('rpos_config_clock_spots_off'), 409);

            return;
        }
        $values = ['lat' => trim((string) ($_POST['lat'] ?? '')), 'lng' => trim((string) ($_POST['lng'] ?? '')), 'radius' => trim((string) ($_POST['radius'] ?? (string) \Radiance\TimeClock::RADIUS))];
        $lat = is_numeric($values['lat']) ? (float) $values['lat'] : null;
        $lng = is_numeric($values['lng']) ? (float) $values['lng'] : null;
        $errors = [];
        if ($lat === null || $lng === null || !is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            $errors['lat'] = 'rpos_config_spot_no_pin';
        }
        if (!preg_match('/^\d{1,6}$/', $values['radius'])) {
            $errors['radius'] = 'rpos_config_spot_radius_bad';
        }
        if ($errors !== []) {
            // the form again with what to fix (200: the slide-over swaps it in, as the machine's form)
            echo $this->view_html('spot_form', ['location_id' => $location_id, 'name' => $locations[$location_id], 'spot' => Store::clock_spots($db)[$location_id] ?? null,
                'values' => $values, 'errors' => $errors, 'can_spot' => true]);

            return;
        }
        $radius = max(30, min(1000, (int) $values['radius']));
        \Radiance\TimeClock::set_spot($db, $location_id, (float) $lat, (float) $lng, $radius, $this->person_id(), date('Y-m-d H:i:s'));
        \Radiance\Activity::log($db, 'clock.spot_set', 'stock_locations', (string) $location_id, round((float) $lat, 5) . ', ' . round((float) $lng, 5) . ' · ' . $radius . ' m · ' . Lang::line('rpos_config_spot_by_map'));
        $this->spot_answer('success', Lang::line('rpos_config_spot_saved', $locations[$location_id]), 200, true);
    }

    /** Who sets a spot here: the Settings grant (allow()), never someone seeing the shop as one of its people (#130) */
    private function may_spot(): bool
    {
        return \Radiance\Support::viewing() === 0;
    }

    /** What the branches' spots show (stock_spots.php, on the Time clock tab): the active branches, their spots, the button */
    private function spots_data(): array
    {
        $db = $this->db();

        return ['locations' => Store::locations($db), 'spots' => Store::clock_spots($db), 'can_spot' => $this->may_spot()];
    }

    /** A spot's answer: a toast and the branches' spots again (out of band); $close: the dialog closes too */
    private function spot_answer(string $type, string $message, int $status = 200, bool $close = false): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/clock'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + ($close ? ['rpos-dialog-close' => true] : []), JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->view_html('stock_spots', $this->spots_data() + ['oob' => true]);
        }
    }

    /** The rows and the archived list again, out of band (the branches' spots are on the Time clock tab, #328) */
    private function stock_html(bool $oob): string
    {
        $data = $this->stock_data();

        return $this->view_html('stock_rows', $data + ['oob' => $oob]) . $this->view_html('stock_archived', $data + ['oob' => $oob]);
    }

    /** An archive's or a restore's answer: a toast and (HTMX) the rows and the archived list redrawn; else back to the tab */
    private function location_answer(string $type, string $message, int $status = 200): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/stock'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->stock_html(true);
        }
    }

    public function save_rewards(): void
    {
        $this->allow_post(__FUNCTION__);
        $result = Saves::save($this->db(), 'reward', $_POST, $this->person_id());
        $oob = $result['saved'] ? $this->view_html('reward_rows', ['rewards' => $result['rows'], 'enabled' => $result['enabled'], 'oob' => true]) : '';
        $this->saved('reward', $result['errors'], [], $oob);
    }

    /** POST config/save_tables: the shop's Table switch (#392: the tables themselves are the list's, below it); a toast and the tab's card again */
    public function save_tables(): void
    {
        $this->allow_post(__FUNCTION__);
        $result = Saves::save($this->db(), 'table', $_POST, $this->person_id());
        $on = $result['enabled'];
        $ok = $result['errors'] === [];
        $this->mesa_answer($ok ? 'success' : 'danger', Lang::line($ok ? ($on ? 'rpos_mesa_saved_on' : 'rpos_mesa_saved_off') : 'config_saved_unsuccessfully'),
            $ok ? 200 : 409, $ok ? $this->view_html('table', $this->mesa_data($_GET) + ['oob' => true, 'c' => Store::config($this->db())]) : '');
    }

    // ---------------------------------------------------------------- the Table (Mesa) tab (#392, T2)
    // The areas and the tables of the floor (docs/KITCHEN.md section 2): the shop's Table switch, a strip of areas, and a
    // list (modules/table: paginated, search, Active / Archived / All, sort) whose rows open in the slide-over. The rules
    // and the writes are RposConfig\Mesa. A table is archived, never deleted. Every address below needs the `tables`
    // feature on for the shop (core/Features::ROUTES) and the shop's switch on.

    /** GET config/mesa_rows: the list's rows again (HTMX: search, sort, page, status, area) */
    public function mesa_rows(): void
    {
        $this->allow();
        if (!$this->mesa_ready()) {
            return;
        }
        $list = $this->mesa_list($_GET);
        echo $list->body($list->fetch($this->db(), $_GET), true);
    }

    /** GET config/mesa_table/<id>: a table's form (0: a new table), in the slide-over */
    public function mesa_table(): void
    {
        $this->allow();
        if (!$this->mesa_ready()) {
            return;
        }
        $id = $this->segment_id();
        $table = $id > 0 ? Mesa::table($this->db(), $id) : null;
        if ($id > 0 && ($table === null || $table['deleted'] === 1)) {
            http_response_code(404);
            echo rpos_t('rpos_mesa_missing');

            return;
        }
        $values = $table !== null
            ? ['name' => $table['name'], 'area_id' => (string) $table['area_id'], 'seats' => $table['seats'] > 0 ? (string) $table['seats'] : '', 'shape' => $table['shape']]
            : ['name' => '', 'area_id' => (string) (Mesa::areas($this->db())[0]['area_id'] ?? ''), 'seats' => '', 'shape' => 'square'];
        echo $this->view_html('mesa_table_form', $this->mesa_form_data($table, $values, []));
    }

    /** POST config/save_mesa_table/<id>: the form again with what to fix, or a toast, the list lit up and the dialog closed */
    public function save_mesa_table(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $db = $this->db();
        $id = $this->segment_id();
        $table = $id > 0 ? Mesa::table($db, $id) : null;
        if ($id > 0 && ($table === null || $table['deleted'] === 1)) {
            $this->mesa_answer('danger', Lang::line('rpos_mesa_missing'), 404);

            return;
        }
        $areas = array_column(Mesa::areas($db), 'area_id');
        $parsed = Mesa::parse_table($_POST, $areas, static fn (string $name): bool => Mesa::table_name_taken($db, $name, $id > 0 ? $id : null));
        if ($parsed['errors'] !== []) {
            echo $this->view_html('mesa_table_form', $this->mesa_form_data($table, $parsed['values'], $parsed['errors']));

            return;
        }
        try {
            $saved = Mesa::save_table($db, $table !== null ? $id : null, $parsed['table'], $this->person_id());
        } catch (Throwable $e) {
            error_log('radiance-pos config/save_mesa_table: ' . $e->getMessage());
            echo $this->view_html('mesa_table_form', $this->mesa_form_data($table, $parsed['values'], ['_' => ['rpos_mesa_not_saved', []]]));

            return;
        }
        $this->mesa_answer('success', Lang::line($table === null ? 'rpos_mesa_added' : 'rpos_mesa_changed', $parsed['table']['name']), 200, $this->mesa_strip(),
            ['rpos-table-refresh' => ['table' => 'mesa', 'highlight' => (string) $saved], 'rpos-dialog-close' => true]);
    }

    /** GET config/mesa_areas: the areas managed in the slide-over: rename, order, archive, restore */
    public function mesa_areas(): void
    {
        $this->allow();
        if (!$this->mesa_ready()) {
            return;
        }
        echo $this->view_html('mesa_areas', $this->mesa_areas_data());
    }

    /** GET config/mesa_area/<id>: the Add area form (a name), in the slide-over */
    public function mesa_area(): void
    {
        $this->allow();
        if (!$this->mesa_ready()) {
            return;
        }
        echo $this->view_html('mesa_area_form', ['name' => '', 'error' => null]);
    }

    /**
     * POST config/save_mesa_area/<id>: an area added (0) or renamed. From the Add area form it closes the dialog; from the
     * Manage areas dialog (from=manage) the dialog is drawn again
     */
    public function save_mesa_area(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $db = $this->db();
        $id = $this->segment_id();
        $manage = ($_POST['from'] ?? '') === 'manage';
        $area = $id > 0 ? Mesa::area($db, $id) : null;
        if ($id > 0 && ($area === null || $area['deleted'] === 1)) {
            $this->mesa_answer('danger', Lang::line('rpos_mesa_area_missing'), 404);

            return;
        }
        $parsed = Mesa::parse_area($_POST, static fn (string $name): bool => Mesa::area_name_taken($db, $name, $id > 0 ? $id : null));
        if ($parsed['errors'] !== []) {
            $message = Lang::line($parsed['errors']['name'][0], ...$parsed['errors']['name'][1]);
            if ($manage) {
                $this->mesa_manage_answer('danger', $message, $id, is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            } else {
                echo $this->view_html('mesa_area_form', ['name' => is_string($_POST['name'] ?? null) ? $_POST['name'] : '', 'error' => $message]);
            }

            return;
        }
        try {
            Mesa::save_area($db, $area !== null ? $id : null, $parsed['name'], $this->person_id());
        } catch (Throwable $e) {
            error_log('radiance-pos config/save_mesa_area: ' . $e->getMessage());
            $this->mesa_answer('danger', Lang::line('rpos_mesa_not_saved'), 500);

            return;
        }
        $message = Lang::line($area === null ? 'rpos_mesa_area_added' : 'rpos_mesa_area_renamed', $parsed['name']);
        if ($manage) {
            $this->mesa_manage_answer('success', $message);
        } else {
            $this->mesa_answer('success', $message, 200, $this->mesa_strip(), ['rpos-table-refresh' => ['table' => 'mesa'], 'rpos-dialog-close' => true]);
        }
    }

    /** POST config/move_mesa_area/<id>: one place earlier (by=-1) or later (by=1) in the order of the areas */
    public function move_mesa_area(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $by = (int) ($_POST['by'] ?? 0) < 0 ? -1 : 1;
        Mesa::move_area($this->db(), $this->segment_id(), $by);
        $this->mesa_manage_answer('success', Lang::line('rpos_mesa_area_moved'));
    }

    /** POST config/archive_mesa_area/<id>: archived (never the last one, never with active tables in it) */
    public function archive_mesa_area(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        try {
            $name = Mesa::archive_area($this->db(), $this->segment_id(), $this->person_id());
        } catch (\DomainException $e) {
            $this->mesa_manage_answer('danger', Lang::line(['last' => 'rpos_mesa_area_last', 'tables' => 'rpos_mesa_area_has_tables'][$e->getMessage()] ?? 'rpos_mesa_area_missing'));

            return;
        }
        $this->mesa_manage_answer('success', Lang::line('rpos_mesa_area_archived', $name));
    }

    /** POST config/restore_mesa_area/<id>: an archived area back, last in the order */
    public function restore_mesa_area(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        try {
            $name = Mesa::restore_area($this->db(), $this->segment_id(), $this->person_id());
        } catch (\DomainException $e) {
            $this->mesa_manage_answer('danger', Lang::line($e->getMessage() === 'taken' ? 'rpos_mesa_area_taken' : 'rpos_mesa_area_missing'));

            return;
        }
        $this->mesa_manage_answer('success', Lang::line('rpos_mesa_area_restored', $name));
    }

    /** POST config/archive_mesa_tables: the ticked tables (ids[]) or one (id) to Archived; the list again. Never a delete */
    public function archive_mesa_tables(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $ids = $this->mesa_ids();
        if ($ids === []) {
            $this->mesa_rows_answer('danger', Lang::line('rpos_table_none_ticked'));

            return;
        }
        $n = Mesa::archive_tables($this->db(), $ids, $this->person_id());
        $this->mesa_rows_answer('success', Lang::line('rpos_table_archived', (string) $n));
    }

    /** POST config/restore_mesa_tables: the ticked archived tables (ids[]) or one (id) back to Active; the list again */
    public function restore_mesa_tables(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $ids = $this->mesa_ids();
        if ($ids === []) {
            $this->mesa_rows_answer('danger', Lang::line('rpos_table_none_ticked'));

            return;
        }
        $result = Mesa::restore_tables($this->db(), $ids, $this->person_id());
        if ($result['refused'] !== []) {
            $this->mesa_rows_answer($result['restored'] > 0 ? 'warning' : 'danger', Lang::line('rpos_mesa_restore_refused', implode(', ', $result['refused'])));

            return;
        }
        $this->mesa_rows_answer('success', Lang::line('rpos_table_restored', (string) $result['restored']));
    }

    /** GET config/mesa_move?ids[]=..: the Move to area form for the ticked tables, in the slide-over */
    public function mesa_move(): void
    {
        $this->allow();
        if (!$this->mesa_ready()) {
            return;
        }
        $ids = $this->mesa_ids($_GET);
        if ($ids === []) {
            echo '<p class="rpos-note">' . rpos_t('rpos_table_none_ticked') . '</p>';

            return;
        }
        echo $this->view_html('mesa_move', ['ids' => $ids, 'areas' => Mesa::areas($this->db()), 'error' => null]);
    }

    /** POST config/move_mesa_tables: the ticked tables into an area, last in its order; a toast, the list, the dialog closed */
    public function move_mesa_tables(): void
    {
        $this->allow_post(__FUNCTION__);
        if (!$this->mesa_ready()) {
            return;
        }
        $db = $this->db();
        $ids = $this->mesa_ids();
        $area = ctype_digit((string) ($_POST['area_id'] ?? '')) ? (int) $_POST['area_id'] : 0;
        if ($ids === [] || !in_array($area, array_column(Mesa::areas($db), 'area_id'), true)) {
            echo $this->view_html('mesa_move', ['ids' => $ids, 'areas' => Mesa::areas($db), 'error' => Lang::line('rpos_mesa_area_choose')]);

            return;
        }
        $n = Mesa::move_tables($db, $ids, $area, $this->person_id());
        $this->mesa_answer('success', Lang::line('rpos_mesa_moved', (string) $n), 200, $this->mesa_strip(), ['rpos-table-refresh' => ['table' => 'mesa'], 'rpos-dialog-close' => true]);
    }

    /** What the tab shows (table.php): the switch, and while on the areas strip and the list */
    private function mesa_data(array $get): array
    {
        $db = $this->db();
        $on = (Store::config($db)['dinner_table_enable'] ?? '') === '1';
        $data = ['mesa_on' => $on];
        if ($on) {
            $this->mesa_lang();
            $list = $this->mesa_list($get);
            $data['mesa_list_html'] = $list->render($this->view_html('mesa_toolbar', ['status' => Table_list::status($get), 'strip' => $this->mesa_strip(false, $get)]), $list->fetch($db, $get));
        }

        return $data;
    }

    /** The words of the list (modules/table) and of the tab */
    private function mesa_lang(): void
    {
        foreach (['common', 'bootstrap_tables', 'datepicker', 'rpos_table', 'rpos_mesa'] as $file) {
            Lang::load($file);
        }
    }

    /** The shop's Table switch is on; else 409 and the reason (the write was checked by allow_post) */
    private function mesa_ready(): bool
    {
        $this->mesa_lang();
        if ((Store::config($this->db())['dinner_table_enable'] ?? '') === '1') {
            return true;
        }
        $this->mesa_answer('danger', Lang::line('rpos_mesa_off'), 409);

        return false;
    }

    /** @return list<int> the ticked tables (ids[]) or the one asked for (id) */
    private function mesa_ids(?array $source = null): array
    {
        $source ??= $_POST;
        $ids = [];
        foreach (is_array($source['ids'] ?? null) ? $source['ids'] : [] as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        if (isset($source['id']) && is_string($source['id']) && ctype_digit($source['id']) && (int) $source['id'] > 0) {
            $ids = [(int) $source['id']];
        }

        return array_values(array_unique($ids));
    }

    /** The areas strip (areas as chips that filter the list, Add area, Manage areas); $oob: drawn out of band after a change */
    private function mesa_strip(bool $oob = true, ?array $get = null): string
    {
        $get ??= $_POST;
        $area = ctype_digit((string) ($get['area'] ?? '')) ? (int) $get['area'] : 0;
        $areas = Mesa::areas($this->db());
        if ($area > 0 && !in_array($area, array_column($areas, 'area_id'), true)) {
            $area = 0;
        }

        return $this->view_html('mesa_strip', ['areas' => $areas, 'area' => $area, 'oob' => $oob,
            'total' => (int) $this->db()->value('SELECT COUNT(*) FROM {dinner_tables} WHERE deleted = 0')]);
    }

    private function mesa_areas_data(string $message = '', string $type = 'danger', int $edited = 0, string $typed = ''): array
    {
        return ['areas' => Mesa::areas($this->db()), 'archived' => Mesa::areas($this->db(), true), 'message' => $message, 'message_type' => $type, 'edited' => $edited, 'typed' => $typed];
    }

    private function mesa_form_data(?array $table, array $values, array $errors): array
    {
        return ['table' => $table, 'values' => $values, 'errors' => $errors, 'areas' => Mesa::areas($this->db())];
    }

    /** The list of tables for a request: Active / Archived / All, one area, search, sort, pages (modules/table) */
    private function mesa_list(array $get): Table_list
    {
        $status = Table_list::status($get);
        $area = ctype_digit((string) ($get['area'] ?? '')) ? (int) $get['area'] : 0;
        $where = [];
        $params = [];
        if (($by_status = Table_list::status_where($status, 'dt.deleted')) !== null) {
            $where[] = $by_status;
        }
        if ($area > 0) {
            $where[] = 'dt.area_id = :area';
            $params['area'] = $area;
        }
        $query = new Table_query([
            'select' => 'dt.dinner_table_id, dt.name, dt.seats, dt.shape, dt.deleted, dt.area_id, a.name AS area_name',
            'from' => '{dinner_tables} dt LEFT JOIN {rpos_table_areas} a ON a.area_id = dt.area_id',
            'where' => $where,
            'params' => $params,
            'sortable' => ['area' => 'a.sort', 'name' => 'dt.name', 'seats' => 'dt.seats', 'shape' => 'dt.shape', 'state' => 'dt.deleted'],
            'search' => ['dt.name', 'a.name'],
            'default_sort' => ['area', 'asc'],
            'tiebreak' => 'a.area_id ASC, dt.sort ASC, dt.dinner_table_id',
        ]);
        $L = static fn (string $key, string ...$args): string => Lang::line($key, ...$args);
        $dash = "\u{2013}";
        $row_post = static fn (string $action, int $id): string => ' hx-post="' . rpos_e(rpos_url('config/' . $action)) . '" hx-vals=\'{"id": "' . $id . '"}\' hx-target="#mesa-body" hx-swap="outerHTML" hx-sync="#mesa-table:replace" hx-indicator="#mesa-table"';
        $add = Table_list::dialog_link(rpos_url('config/mesa_table/0'), $L('rpos_mesa_add'), rpos_icon('plus') . rpos_e($L('rpos_mesa_add')), ['submit' => $L('rpos_mesa_save')], 'button', 'tw-btn tw-btn-primary tw-btn-sm modal-dlg')
            . Table_list::dialog_link(rpos_url('config/mesa_area/0'), $L('rpos_mesa_area_add'), rpos_icon('folder-plus') . rpos_e($L('rpos_mesa_area_add')), ['submit' => $L('rpos_mesa_save')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg');

        return new Table_list([
            'id' => 'mesa',
            'url' => rpos_url('config/mesa_rows'),
            'clear_url' => rpos_url('config/tab/table'),
            'query' => $query,
            'key' => 'dinner_table_id',
            'filtered' => $status !== 'active' || $area > 0,
            'page_size' => (int) AppConfig::get('lines_per_page', '25'),
            'storage_key' => (string) $this->person_id(),
            'no_rows' => $L('rpos_mesa_none'),
            'next' => $add,
            'columns' => [
                'name' => ['title' => $L('rpos_mesa_col_name')],
                'area' => ['title' => $L('rpos_mesa_col_area'), 'value' => static fn (array $r): string => rpos_e((string) ($r['area_name'] ?? '') !== '' ? (string) $r['area_name'] : $dash)],
                'seats' => ['title' => $L('rpos_mesa_col_seats'), 'value' => static fn (array $r): string => (int) $r['seats'] > 0 ? (string) (int) $r['seats'] : $dash],
                'shape' => ['title' => $L('rpos_mesa_col_shape'), 'value' => static fn (array $r): string => rpos_e($L('rpos_mesa_shape_' . $r['shape']))],
                'state' => ['title' => $L('rpos_mesa_col_status'), 'value' => static fn (array $r): string => rpos_e($L((int) $r['deleted'] === 1 ? 'rpos_table_status_archived' : 'rpos_table_status_active'))],
                // one right-aligned actions cell: Edit, Move to area (only offered in a phone's action sheet) and Archive / Restore
                'actions' => [
                    'title' => '',
                    'card' => 'open',
                    'value' => static function (array $r) use ($L, $row_post): string {
                        $id = (int) $r['dinner_table_id'];
                        $name = (string) $r['name'];
                        if ((int) $r['deleted'] === 1) {
                            $buttons = '<button type="button" class="tw-btn tw-btn-default tw-btn-sm"' . $row_post('restore_mesa_tables', $id) . ' hx-confirm="' . rpos_e($L('rpos_table_confirm_restore')) . '">' . rpos_icon('archive-restore') . rpos_e($L('rpos_table_restore')) . '</button>';
                        } else {
                            $buttons = Table_list::dialog_link(rpos_url('config/mesa_table/' . $id), $L('rpos_mesa_edit_title', $name),
                                rpos_icon('pencil') . rpos_e($L('rpos_mesa_edit')), ['submit' => $L('rpos_mesa_save')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg')
                                . Table_list::dialog_link(rpos_url('config/mesa_move') . '?ids%5B%5D=' . $id, $L('rpos_mesa_move'),
                                    rpos_icon('folder-input') . rpos_e($L('rpos_mesa_move')), ['submit' => $L('rpos_mesa_move')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg rpos-sheet-only')
                                . '<button type="button" class="tw-btn tw-btn-default tw-btn-sm"' . $row_post('archive_mesa_tables', $id) . ' hx-confirm="' . rpos_e($L('rpos_mesa_archive_confirm', $name)) . '">' . rpos_icon('archive') . rpos_e($L('rpos_mesa_archive')) . '</button>';
                        }

                        return '<div class="rpos-row-actions" data-rpos-more="' . rpos_e($L('rpos_mesa_actions', $name)) . '">' . $buttons . '</div>';
                    },
                ],
            ],
            // the phone card's one scan line: "Main hall · 4 seats · Square" (Archived only when it is)
            'card_line' => static fn (array $r): string => rpos_e(implode(' · ', array_filter([
                (string) ($r['area_name'] ?? ''),
                (int) $r['seats'] > 0 ? $L('rpos_mesa_seats_n', (string) (int) $r['seats']) : '',
                $L('rpos_mesa_shape_' . $r['shape']),
                (int) $r['deleted'] === 1 ? $L('rpos_table_status_archived') : '',
            ], static fn (string $part): bool => $part !== ''))),
            'compact_cards' => true,
        ]);
    }

    /** A bulk or row action's answer: a toast and the list again (the filters the button sent) with the strip's counts */
    private function mesa_rows_answer(string $type, string $message): void
    {
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('Content-Type: text/html; charset=utf-8');
        $list = $this->mesa_list($_POST);
        echo $list->body($list->fetch($this->db(), $_POST), true), $this->mesa_strip();
    }

    /** The Manage areas dialog drawn again (and the strip, out of band) after a change, with its toast; the list follows a success */
    private function mesa_manage_answer(string $type, string $message, int $edited = 0, string $typed = ''): void
    {
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + ($type === 'success' ? ['rpos-table-refresh' => ['table' => 'mesa']] : []), JSON_HEX_TAG | JSON_HEX_AMP));
        header('Content-Type: text/html; charset=utf-8');
        echo $this->view_html('mesa_areas', $this->mesa_areas_data($type === 'danger' ? $message : '', $type, $edited, $typed)), $this->mesa_strip();
    }

    /**
     * A Table tab answer: a toast (plus $events, ASCII JSON as a header is read as Latin-1) and $body, drawn out of band
     * (HX-Reswap none); without scripts back to the tab, a refusal as plain text
     */
    private function mesa_answer(string $type, string $message, int $status = 200, string $body = '', array $events = []): void
    {
        http_response_code($status);
        if (!$this->htmx()) {
            if ($status >= 400) {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;

                return;
            }
            redirect(rpos_url('config/tab/table'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + $events, JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        echo $body;
    }

    /**
     * Config::backup_db, for a shop's SQLite file: VACUUM INTO a dated copy (consistent even while cashiers write, WAL),
     * sent as a download and removed
     */
    public function backup_db(): void
    {
        $this->allow();
        // the demo shop's file is never downloaded (#169, core/Demo)
        if (\Radiance\Demo::on()) {
            http_response_code(403);
            echo rpos_e(\Radiance\Demo::line('rpos_demo_no_backup'));

            return;
        }
        $db = $this->db();
        if ($db->driver() !== 'sqlite') {
            http_response_code(501);
            echo rpos_e(Lang::line('rpos_config_backup_unavailable'));

            return;
        }
        $dir = defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : sys_get_temp_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $name = 'radiance-pos-' . (defined('RPOS_TENANT') ? RPOS_TENANT . '-' : '') . date('Y-m-d-H-i-s') . '.sqlite';
        $file = $dir . '/backup-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $db->pdo()->exec('VACUUM INTO ' . $db->pdo()->quote($file));
        } catch (Throwable $e) {
            @unlink($file);
            http_response_code(500);
            echo rpos_e(Lang::line('rpos_config_backup_failed'));

            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.sqlite3');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store');
        readfile($file);
        @unlink($file);
    }

    /** System Info's quick check line (asked for once the tab shows: PRAGMA quick_check reads the whole file) */
    public function system_quick_check(): void
    {
        $this->allow();
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $db = $this->db();
        if ($db->driver() !== 'sqlite') {
            echo '-';

            return;
        }
        $check = SystemInfo::quick_check($db);
        $colour = $check['result'] === 'ok' ? 'var(--r-success-dark, #047857)' : 'var(--r-danger, #e11d48)';
        echo '<span style="color: ' . $colour . '">' . rpos_e($check['result']) . ' ' . ($check['result'] === 'ok' ? '&#x2713;' : '&#x2717;') . '</span> (' . $check['ms'] . ' ms)';
    }

    // ---------------------------------------------------------------- helpers

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    private function person_id(): int
    {
        return (int) ($_SESSION['rpos_person_id'] ?? 0);
    }

    private function htmx(): bool
    {
        return !empty($_SERVER['HTTP_HX_REQUEST']);
    }

    // ---------------------------------------------------------------- the BIR machines (#86, Settings > Tax)

    /** config/machine/<id>: the machine's form (0: a new machine) */
    public function machine(): void
    {
        $this->allow();
        $id = $this->segment_id();
        $store = new Bir_machines($this->db());
        $machine = $id > 0 ? $store->get($id) : null;
        if (!Bir_machines::ready($this->db()) || ($id > 0 && ($machine === null || $machine['deleted'] === 1))) {
            http_response_code(404);
            echo rpos_t('rpos_bir_machine_not_found');

            return;
        }
        $values = $machine !== null ? array_map(static fn ($v): string => (string) $v, $machine) : ['location_id' => (string) (array_key_first(Store::locations($this->db())) ?? '')];
        echo $this->view_html('machine_form', ['machine' => $machine, 'values' => $values, 'errors' => [], 'locations' => Store::locations($this->db())]);
    }

    /** POST config/save_machine/<id>: the form again with what to fix, or a toast and the list (the dialog closes) */
    public function save_machine(): void
    {
        $this->allow_post(__FUNCTION__);
        $db = $this->db();
        $id = $this->segment_id();
        $store = new Bir_machines($db);
        $machine = $id > 0 ? $store->get($id) : null;
        if (!Bir_machines::ready($db) || ($id > 0 && ($machine === null || $machine['deleted'] === 1))) {
            $this->machine_toast('danger', Lang::line('rpos_bir_machine_not_found'));

            return;
        }
        $locations = Store::locations($db);
        $parsed = Bir_machines::parse($_POST, $locations, $machine, fn (string $field, string $value): bool => $store->taken($field, $value, $machine !== null ? $id : null));
        if ($parsed['errors'] !== []) {
            echo $this->view_html('machine_form', ['machine' => $machine, 'values' => array_map('strval', $parsed['values']), 'errors' => $parsed['errors'], 'locations' => $locations]);

            return;
        }
        $store->save($machine !== null ? $id : null, $parsed['values'], date('Y-m-d H:i:s'));
        $this->machine_toast('success', Lang::line('rpos_bir_machine_saved', $parsed['values']['name']), true);
    }

    /** POST config/remove_machine/<id>: marked removed; its numbers, sales and readings stay */
    public function remove_machine(): void
    {
        $this->allow_post(__FUNCTION__);
        $machine = (new Bir_machines($this->db()))->get($this->segment_id());
        if ($machine === null || $machine['deleted'] === 1) {
            $this->machine_toast('danger', Lang::line('rpos_bir_machine_not_found'));

            return;
        }
        (new Bir_machines($this->db()))->remove((int) $machine['machine_id'], $this->person_id(), date('Y-m-d H:i:s'));
        $this->machine_toast('success', Lang::line('rpos_bir_machine_removed_done', (string) $machine['name']));
    }

    /** POST config/use_machine/<id>: this device is the machine (Bir_device: a signed cookie; the device before it is no longer) */
    public function use_machine(): void
    {
        $this->allow_post(__FUNCTION__);
        $machine = (new Bir_machines($this->db()))->get($this->segment_id());
        if ($machine === null || $machine['deleted'] === 1) {
            $this->machine_toast('danger', Lang::line('rpos_bir_machine_not_found'));

            return;
        }
        if (Bir_device::key() === '') {
            $this->machine_toast('danger', Lang::line('rpos_bir_machine_no_key'));

            return;
        }
        $done = Bir_device::set($this->db(), (int) $machine['machine_id'], $this->person_id(), date('Y-m-d H:i:s'));
        $this->machine_toast($done ? 'success' : 'danger', Lang::line($done ? 'rpos_bir_machine_device_set' : 'rpos_bir_machine_not_found', (string) $machine['name']));
    }

    /** POST config/stop_machine: this device is no BIR machine any more */
    public function stop_machine(): void
    {
        $this->allow_post(__FUNCTION__);
        Bir_device::clear($this->db(), date('Y-m-d H:i:s'));
        $this->machine_toast('success', Lang::line('rpos_bir_machine_device_cleared'));
    }

    /** What the machines list needs (views/machines.php) */
    private function machines_data(): array
    {
        $db = $this->db();
        $device = Bir_device::machine($db);

        return [
            'machines' => (new Bir_machines($db))->all(),
            'device_machine' => $device !== null ? (int) $device['machine_id'] : null,
            'can_sign' => Bir_device::key() !== '',
            'machines_ready' => Bir_machines::ready($db),
            // adding, editing and removing a machine: the Tax tab's, Radiance support's (SettingsTabs); "Use on this device": anyone here
            'system' => SettingsTabs::may_edit($db, $this->person_id(), 'tax'),
        ];
    }

    /** A machine action's answer: a toast and the machines list redrawn (out of band); $close: the dialog closes too */
    private function machine_toast(string $type, string $message, bool $close = false): void
    {
        if (!$this->htmx()) {
            redirect(rpos_url('config/tab/tax'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + ($close ? ['rpos-dialog-close' => true] : []), JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        // a machine's MIN, serial no. or PTU counts for the "BIR Compliant" badge (#100): the list at the top follows
        Store::forget_bir_badge($_SESSION);
        echo $this->view_html('machines', $this->machines_data() + ['oob' => true]),
            Form::checks('tax', Store::bir_badge($this->db())['problems'], true, null, true, true);
    }

    /** The id in config/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function segment_id(): int
    {
        $segment = explode('?', (string) segment(3))[0];

        return ctype_digit($segment) ? (int) $segment : 0;
    }

    /** Settings is for an employee with the "config" grant; anyone else sees the no-access page (403) */
    private function allow(): void
    {
        if ($this->person_id() > 0 && Grants::has($this->db(), $this->person_id(), 'config')) {
            return;
        }
        http_response_code(403);
        if ($this->htmx()) {
            header('HX-Redirect: ' . rpos_url('config'));
            exit;
        }
        $this->templates->radiance([
            'title' => Lang::line('module_config'),
            'view_module' => 'config',
            'view_file' => 'no_access',
        ]);
        exit;
    }

    /**
     * A write: a POST, by whoever may save its tab (core/SettingsTabs::may_post, #320): $endpoint is the method's own name
     * (__FUNCTION__), each one named there with its tab: the shop's tabs by anyone with the Settings permission, Tax,
     * Stock and Setup by Radiance support alone (the rest see them read-only), the owner's two exceptions of 2026-11-09
     * ("This PC = BIR machine", "Owner may set it": an e-wallet's fees) for the Settings permission; a write not named
     * there is Radiance support's. Refused: 403 and "Only Radiance can change this" (the toast, or the text)
     */
    private function allow_post(string $endpoint): void
    {
        $this->allow();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!SettingsTabs::may_post($this->db(), $this->person_id(), $endpoint)) {
            http_response_code(403);
            if ($this->htmx()) {
                header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => Lang::line('common_system_only'), 'type' => 'danger']], JSON_HEX_TAG | JSON_HEX_AMP));
                header('HX-Reswap: none');
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo Lang::line('common_system_only');
            }
            exit;
        }
    }

    /** The whole Settings page on $tab, in the Radiance layout */
    private function page(string $tab): void
    {
        // the time-clock spot's "Use this PC's location" (#204) asks this page's own browser where it is; every other page
        // keeps it off (modules/guard)
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
        $this->templates->radiance([
            'title' => Lang::line('module_config'),
            'view_module' => 'config',
            'view_file' => 'manage',
        ] + $this->tab_data($tab));
    }

    /** What a tab's view needs */
    private function tab_data(string $tab): array
    {
        $db = $this->db();
        $config = Store::config($db);
        $data = ['tab' => $tab, 'sub' => null, 'c' => $config, 'person_id' => $this->person_id(), 'super' => $this->radiance_support(),
            // the setup guide, from Settings (#95): a step of it saves a shop's tab (core/SettingsTabs::SETUP_STEPS)
            'can_setup' => SettingsTabs::may_open_setup($db, $this->person_id())];
        if (isset(self::SYSTEM_TABS[$tab])) {
            $data['tab'] = 'system';
            $data['sub'] = $tab;
        } elseif ($tab === 'system') {
            $data['sub'] = 'system_info';
        }
        // the tab's form is live for whoever may save it, else read-only under the note (views/page.php; #320)
        $data['can_edit'] = SettingsTabs::may_edit($db, $this->person_id(), $data['sub'] ?? $data['tab']);
        switch ($data['sub'] ?? $tab) {
            case 'general':
                $data['office_group'] = Store::office_group_shown($db);
                break;
            case 'email':
                // the fields Radiance Flow sets (never the password's value), as the page shows them (views/email.php)
                $data['deployed'] = \Radiance\DeployedConfig::locks();
                $data['deployed_values'] = \Radiance\DeployedConfig::app_config();
                $data['deployed_from'] = (string) (\Radiance\DeployedConfig::get('smtp_from') ?? '');
                break;
            case 'tax':
                $data['tax_codes'] = Store::tax_code_options($db);
                $data['tax_categories'] = Store::tax_category_options($db);
                $data['tax_jurisdictions'] = Store::tax_jurisdiction_options($db);
                $data += $this->machines_data();
                $data['vat'] = Store::vat_facts($db, $config);
                // the "BIR Compliant" badge's problems (#100): every BIR setup check, the BIR receipt and the permit
                $data['problems'] = Checks::bir_badge($config, $data['vat'], Store::machines($db), date('Y-m-d'))['problems'];
                $data['badge'] = true;
                break;
            case 'locale':
                $data['example'] = NumberLocale::example($config['number_locale'] ?? 'en_PH', $config['currency_symbol'] ?? '', (int) ($config['currency_decimals'] ?? 2), !in_array($config['thousands_separator'] ?? '1', ['', '0'], true));
                $data['problems'] = Checks::locale($config);
                break;
            case 'barcode':
                $data['fonts'] = $this->barcode_fonts();
                break;
            case 'stock':
                $data += $this->stock_data();
                break;
            case 'reward':
                $data['rewards'] = Store::rewards($db);
                break;
            case 'table':
                $data += $this->mesa_data($_GET);
                break;
            case 'clock':
                $data += $this->clock_data();
                break;
            case 'ewallets':
                $data += $this->ewallets_data();
                break;
            case 'integrations':
                $key = Crypt::key();
                $data['mailchimp_api_key'] = Crypt::decrypt($config['mailchimp_api_key'] ?? '', $key) ?? '';
                $data['mailchimp_list_id'] = Crypt::decrypt($config['mailchimp_list_id'] ?? '', $key) ?? '';
                // the lists are asked of Mailchimp only when this tab opens (never on every Settings page)
                $data['mailchimp_lists'] = Mailchimp::lists($data['mailchimp_api_key']);
                // and the shop's Google sign-in switch (core/Google)
                $data += $this->google_data();
                break;
            case 'system_info':
                $data['info'] = $this->system_info($db);
                break;
            case 'license':
                $data['licenses'] = Licenses::all(APPPATH . 'public/license', trim(rpos_product() . ' ' . (defined('RPOS_VERSION') ? RPOS_VERSION : '')), APPPATH . 'VENDOR.md');
                break;
        }

        return $data;
    }

    /** What System Info shows (views/system_info.php) */
    private function system_info(Db $db): array
    {
        $tenant = defined('RPOS_TENANT_DIR') ? (string) RPOS_TENANT_DIR : APPPATH . 'storage';
        $database = $db->driver() === 'sqlite' ? SystemInfo::database($db) : null;
        $extensions = [];
        foreach (SystemInfo::EXTENSIONS as $label => $extension) {
            $extensions[$label] = extension_loaded($extension);
        }

        return [
            'data_version' => AppConfig::get('application_version'),
            'version' => RPOS_VERSION,
            'build' => SystemInfo::build(APPPATH . 'public'),
            'language_code' => Lang::code(),
            'timezone' => AppConfig::get('timezone'),
            'extensions' => $extensions,
            'browser' => SystemInfo::browser((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            'server_software' => (string) ($_SERVER['SERVER_SOFTWARE'] ?? ''),
            'php_version' => PHP_VERSION,
            'db_version' => $database !== null ? 'SQLite ' . $database['version'] : 'MySQL ' . (string) $db->value('SELECT VERSION()'),
            'server_port' => (string) ($_SERVER['SERVER_PORT'] ?? ''),
            'os' => php_uname('s') . ' ' . php_uname('r'),
            'database' => $database,
            'checks' => SystemInfo::checks(SystemInfo::places($tenant, Logo::dir(), $tenant . '/uploads/item_pics', $database['file'] ?? null)),
        ];
    }

    /** The barcode fonts offered (Saves: a font the shop saved that this install does not have stays selectable) */
    private function barcode_fonts(): array
    {
        return Saves::barcode_fonts();
    }

    /**
     * The answer to a sectioned tab's save (Saves::checked: tax, locale), with its checks redrawn from the settings as
     * they now are; a save that leaves problems says so in its toast (the list is at the top of the tab)
     */
    private function save_checked(string $tab, array $result): void
    {
        $this->saved($tab, $result['errors'], $result['warnings'], Form::checks($tab, $result['problems'], true, null, true, $tab === 'tax'));
    }

    /** The answer to a tab's save (Saves::save, or write_values) */
    private function save_values(string $tab, array $result): void
    {
        $this->saved($tab, $result['errors'], $result['warnings']);
    }

    /** A Setup pill's app_config values (Email, Integrations: Radiance support's, not the shop's Saves) written in one transaction */
    private function write_values(array $result): array
    {
        if ($result['errors'] === [] && $result['values'] !== []) {
            Store::save_config($this->db(), $result['values'], $this->person_id());
        }

        return $result;
    }

    /**
     * The answer to a save: the toast (config_saved_successfully / _unsuccessfully, or a warning)
     * through HX-Trigger, the tab's error list (cleared on success) and $oob (rows / logo redrawn). Without HTMX (scripts
     * off) back to the tab.
     */
    private function saved(string $tab, array $errors, array $warnings = [], string $oob = '', bool $success = true): void
    {
        // the footer's "BIR Compliant" badge is worked out again on the next page (#100)
        Store::forget_bir_badge($_SESSION);
        $success = $success && $errors === [];
        $message = Lang::line('config_saved_' . ($success ? '' : 'un') . 'successfully');
        $type = $success ? 'success' : 'danger';
        if ($success && $warnings !== []) {
            $message .= ' ' . implode(' ', $warnings);
            $type = 'warning';
        }
        if (!$this->htmx()) {
            redirect(rpos_url('config/tab/' . $tab));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]]));
        header('Content-Type: text/html; charset=utf-8');
        echo Form::errors($tab, $errors, true), $oob;
    }

    private function json(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
    }

    private function render(string $view, array $data): void
    {
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/' . $view . '.php';
    }

    private function view_html(string $view, array $data): string
    {
        ob_start();
        $this->render($view, $data);

        return (string) ob_get_clean();
    }
}

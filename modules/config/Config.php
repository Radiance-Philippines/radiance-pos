<?php
require_once __DIR__ . '/lib/Options.php';
require_once __DIR__ . '/lib/NumberLocale.php';
require_once __DIR__ . '/lib/Crypt.php';
require_once __DIR__ . '/lib/Rules.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/Logo.php';
require_once __DIR__ . '/lib/Mailchimp.php';
require_once __DIR__ . '/lib/Form.php';
require_once __DIR__ . '/lib/SystemInfo.php';
require_once __DIR__ . '/lib/Licenses.php';
require_once dirname(__DIR__) . '/table/Table_list.php';
require_once dirname(__DIR__) . '/reports/bir/Bir_format.php';
require_once dirname(__DIR__) . '/reports/bir/Bir_device.php';
require_once __DIR__ . '/lib/Checks.php';
require_once __DIR__ . '/lib/Sections.php';
require_once dirname(__DIR__) . '/cashups/lib/Wallet_rules.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Crypt;
use RposConfig\Form;
use RposConfig\Licenses;
use RposConfig\Logo;
use RposConfig\Mailchimp;
use RposConfig\NumberLocale;
use RposConfig\Options;
use RposConfig\ReservedName;
use RposConfig\Rules;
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
 *                                  or drag the pin, how far (30–1000 m); POST config/save_spot/<location id> saves it
 *   POST config/save_clock         the shop's Time clock switch (#210, the Time clock tab): on or off, by the owner or an
 *                                  admin (the Settings grant, never while viewing as one of the shop's people); in the
 *                                  activity log (clock.turned_on / clock.turned_off). Off hides every time-clock screen
 *                                  (the branches' spots on Stock too); nothing of it is deleted
 *   POST config/save_ewallets      the shop's "Track GCash / e-wallets" switch (#212, the E-wallets tab): on or off, by
 *                                  the owner or an admin, in the activity log (wallet.turned_on / _off). Off: no
 *                                  wallet, no Cash-in / Cash-out anywhere, GCash just a payment type; nothing deleted
 *   GET  config/wallet/<id>        a wallet's form in three steps (0: a new one), in the slide-over; POST
 *                                  config/save_wallet/<id> goes Back / Next and saves it; POST config/archive_wallet/<id>
 *                                  archives or restores it (never deleted)
 * Only an employee with the "config" grant may open it (others get the no-access page, 403). Every write is a POST with
 * the CSRF token (modules/guard) and runs in one Db::transaction(), by the system user alone (owner, 2026-11-09: "only
 * system users", core/Support::SYSTEM_ONLY): the shop's people see every tab read-only, a save refused 403.
 */
class Config extends Trongate
{
    /** tab id => [name key, title key, save method] (manage.php's tabs, then the System tab's own) */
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

    private ?Db $db = null;

    public function __construct(?string $module_name = null)
    {
        parent::__construct($module_name);
        foreach (['config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'error', 'rpos_extra', 'rpos_bir', 'rpos_setup', 'rpos_ewallet', 'cashups', 'rpos_cashups', 'common'] as $file) {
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
        if (!isset(self::TABS[$tab]) && !isset(self::SYSTEM_TABS[$tab])) {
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
        $this->allow_post();
        $result = Rules::info($_POST);
        $errors = $result['errors'];
        $logo = null;
        if ($errors === [] && \Radiance\Demo::on() && is_array($_FILES['company_logo'] ?? null) && (int) ($_FILES['company_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $errors['company_logo'] = \Radiance\Demo::line('rpos_demo_no_upload'); // the demo shop takes no file (#169)
        } elseif ($errors === []) {
            [$logo, $upload_error] = Logo::store($_FILES['company_logo'] ?? [], Logo::dir());
            if ($upload_error !== null) {
                $errors['company_logo'] = $upload_error;
            }
        }
        $values = $result['values'];
        // C-058: no new logo keeps the stored one (never cleared by a save); Remove Image is its own request
        if ($logo !== null) {
            $values['company_logo'] = $logo;
        }
        $oob = '';
        if ($errors === []) {
            Store::save_config($this->db(), $values);
            if ($logo !== null) {
                $oob = $this->view_html('logo', ['logo' => $logo, 'oob' => true]);
            }
        }
        $this->saved('info', $errors, [], $oob);
    }

    public function remove_logo(): void
    {
        $this->allow_post();
        Store::save_config($this->db(), ['company_logo' => '']);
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
        $this->allow_post();
        $result = Rules::general($_POST, $this->radiance_support(), AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'));
        if ($result['errors'] === []) {
            $this->db()->transaction(function (Db $db) use ($result): void {
                if ($result['office_group'] !== null) {
                    Store::set_office_group($db, $result['office_group']);
                }
                if ($result['category_dropdown'] !== null) {
                    Store::set_category_dropdown($db, $result['category_dropdown']);
                }
                Store::save_config($db, $result['values']);
            });
        }
        $this->saved('general', $result['errors'], $result['warnings']);
    }

    /**
     * Settings > Buwis (#89): saved with the BIR setup checks (Checks::tax: a refusal whose field is posted refuses the
     * save); the list of what is still wrong at the top of the tab is redrawn from the settings as saved
     */
    public function save_tax(): void
    {
        $this->allow_post();
        $db = $this->db();
        $stored = Store::config($db);
        $result = Rules::tax($_POST, Store::tax_code_options($db), Store::tax_category_options($db), Store::tax_jurisdiction_options($db), AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'),
            $stored, Store::vat_facts($db, $stored), date('Y-m-d'), Store::machines($db));
        $this->save_checked('tax', $result);
    }

    public function save_locale(): void
    {
        $this->allow_post();
        $this->save_checked('locale', Rules::locale($_POST, Store::config($this->db())));
    }

    /** Config::ajax_check_number_locale (the example beside Localization, and the currency a locale brings) */
    public function check_number_locale(): void
    {
        $this->allow_post();
        $result = NumberLocale::check(
            (string) ($_POST['number_locale'] ?? ''),
            (string) ($_POST['save_number_locale'] ?? ''),
            (string) ($_POST['currency_symbol'] ?? ''),
            (string) ($_POST['currency_code'] ?? ''),
            ($_POST['thousands_separator'] ?? 'true') !== 'false'
        );
        $this->json($result);
    }

    public function save_barcode(): void
    {
        $this->allow_post();
        $this->save_values('barcode', Rules::barcode($_POST, $this->barcode_fonts()));
    }

    public function save_receipt(): void
    {
        $this->allow_post();
        // the BIR receipt (invoice) only with what it prints (Checks, #89)
        $this->save_values('receipt', Rules::receipt($_POST, Store::config($this->db()), Store::machines($this->db())));
    }

    public function save_invoice(): void
    {
        $this->allow_post();
        $this->save_values('invoice', Rules::invoice($_POST));
    }

    public function save_email(): void
    {
        $this->allow_post();
        $this->save_values('email', Rules::email($_POST, Crypt::key()));
    }

    public function save_mailchimp(): void
    {
        $this->allow_post();
        $this->save_values('integrations', Rules::mailchimp($_POST, Crypt::key()));
    }

    /** Config::ajax_check_mailchimp_api_key: the lists of a typed key, and whether the key works */
    public function check_mailchimp_api_key(): void
    {
        $this->allow_post();
        $lists = Mailchimp::lists(trim((string) ($_POST['mailchimp_api_key'] ?? '')));
        $this->json([
            'success' => $lists !== [],
            'message' => Lang::line('config_mailchimp_key_' . ($lists !== [] ? '' : 'un') . 'successfully'),
            'mailchimp_lists' => $lists,
        ]);
    }

    public function save_locations(): void
    {
        $this->allow_post();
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
        $this->allow_post();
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
        $this->allow_post();
        if (!$this->radiance_support()) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_restore_refused'), 403);

            return;
        }
        try {
            $name = Store::restore_location($this->db(), $this->segment_id());
        } catch (ReservedName $e) {
            $this->location_answer('danger', Lang::line('rpos_config_stock_restore_name', $e->name), 409);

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

    /** What Settings > Stock locations shows (stock.php, stock_rows.php, stock_archived.php) */
    private function stock_data(): array
    {
        $db = $this->db();

        return ['locations' => Store::locations($db), 'archived' => Store::archived_locations($db), 'can_archive' => $this->radiance_support(), 'can_restore' => $this->radiance_support(),
            'spots' => Store::clock_spots($db), 'can_spot' => $this->may_spot(), 'clock_on' => \Radiance\TimeClock::on($db)];
    }

    // ---------------------------------------------------------------- the shop's Time clock switch (#210)
    // Owner, 2026-11-02: "only show if the time clock feature is enabled"; his dialog: a switch here that only the owner or
    // an admin changes, every shop starting off (no stored value), the demo on. Off: no QR on the sign-in page or in the
    // top bar, no timesheet, the phone's time clock refused (core/TimeClock::this_pc, ::punch, modules/api); the
    // punches, fixes, phones, PCs and spots are never touched.

    /** POST config/save_clock: the switch saved and logged (core/TimeClock::turn); a toast, and the tab redrawn */
    public function save_clock(): void
    {
        $this->allow_post();
        $db = $this->db();
        if (!$this->may_clock()) {
            $this->clock_answer('danger', Lang::line('rpos_config_clock_viewing'), 403);

            return;
        }
        $on = ($_POST[\Radiance\TimeClock::SWITCH] ?? '') === '1';
        \Radiance\TimeClock::turn($db, $on, $this->person_id());
        $this->clock_answer('success', Lang::line($on ? 'rpos_config_clock_saved_on' : 'rpos_config_clock_saved_off'));
    }

    // ---------------------------------------------------------------- the shop's Google sign-in switch (core/Google)
    // The owner's answer (2026-11-09): on at release, Radiance support may turn it off for a shop, always off on the demo.
    // Off: no Google button or Profile block, Google's sessions end (modules/guard); the links stay.

    /** POST config/save_google: the switch saved (Radiance support: allow_post, as every Settings save) and logged; a toast, the card again */
    public function save_google(): void
    {
        $this->allow_post();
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
            'can_google' => \Radiance\Support::edits_modules($this->db(), $this->person_id()) && \Radiance\Support::viewing() === 0];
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

    /** What the Time clock tab shows (clock.php) */
    private function clock_data(): array
    {
        return ['clock_on' => \Radiance\TimeClock::on($this->db()), 'can_clock' => $this->may_clock()];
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
    // Owner, 2026-11-02, his dialog: optional, off by default (no stored value), a switch here that only the owner or an
    // admin changes, the demo on. On, the wallets are set up here (several per branch: GCash, Maya, a partner-outlet
    // wallet), each in three steps: the wallet, its services and fees, the balance it starts with.

    /** POST config/save_ewallets: the switch saved and logged (core/Wallets::turn); a toast, and the tab redrawn */
    public function save_ewallets(): void
    {
        $this->allow_post();
        if (!$this->may_clock()) {
            $this->ewallets_answer('danger', Lang::line('rpos_ewallet_set_viewing'), 403);

            return;
        }
        $on = ($_POST[\Radiance\Wallets::SWITCH] ?? '') === '1';
        \Radiance\Wallets::turn($this->db(), $on, $this->person_id());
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
        $this->allow_post();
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
     * POST config/save_wallet_fees/<id>: the fees saved by the owner or an admin (the Settings grant; the rest of the
     * wallet is Radiance support's, core/Support::SYSTEM_ONLY): only the percent, the minimum and the switch are read,
     * over the wallet as it is, through the wallet's own rules (Wallet_rules::parse); in the activity log as a wallet's
     * change
     */
    public function save_wallet_fees(): void
    {
        $this->allow_post(true);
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
        $this->allow_post();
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
            // the owners' own fees list (views/wallet_fees_list.php, after the tab they see read-only)
            if (!$this->radiance_support()) {
                echo $this->view_html('wallet_fees_list', $this->ewallets_data() + ['oob' => true]);
            }
        }
    }

    // ---------------------------------------------------------------- a branch's time-clock spot (#204)
    // Owner, 2026-11-01: "sa address and location talaga tayo amg bebase???", his choice: the map here AND a phone at the
    // branch (the app's Set the shop's spot here, modules/api clock_spot). The same TimeClock::set_spot and activity log.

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
        $this->allow_post();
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
            redirect(rpos_url('config/tab/stock'));

            return;
        }
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['message' => $message, 'type' => $type]] + ($close ? ['rpos-dialog-close' => true] : []), JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        header('Content-Type: text/html; charset=utf-8');
        if ($status < 400) {
            echo $this->view_html('stock_spots', $this->stock_data() + ['oob' => true]);
        }
    }

    /** The rows and the archived list again, out of band; the spots too while the time clock is on (#210) */
    private function stock_html(bool $oob): string
    {
        $data = $this->stock_data();

        return $this->view_html('stock_rows', $data + ['oob' => $oob]) . $this->view_html('stock_archived', $data + ['oob' => $oob])
            . ($data['clock_on'] ? $this->view_html('stock_spots', $data + ['oob' => $oob]) : '');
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
        $this->allow_post();
        $db = $this->db();
        $enabled = \RposConfig\Batch::flag_value($_POST, 'customer_reward_enable') === '1';
        $result = $enabled ? Rules::rewards($_POST, Store::rewards($db)) : ['rows' => [], 'errors' => []];
        if ($result['errors'] === []) {
            Store::save_rewards($db, $enabled, $result['rows']);
        }
        $oob = $result['errors'] === [] ? $this->view_html('reward_rows', ['rewards' => Store::rewards($db), 'enabled' => $enabled, 'oob' => true]) : '';
        $this->saved('reward', $result['errors'], [], $oob);
    }

    public function save_tables(): void
    {
        $this->allow_post();
        $db = $this->db();
        $enabled = \RposConfig\Batch::flag_value($_POST, 'dinner_table_enable') === '1';
        $result = $enabled ? Rules::tables($_POST, Store::tables($db)) : ['rows' => [], 'errors' => []];
        if ($result['errors'] === []) {
            Store::save_tables($db, $enabled, $result['rows']);
        }
        $oob = $result['errors'] === [] ? $this->view_html('table_rows', ['tables' => Store::tables($db), 'enabled' => $enabled, 'oob' => true]) : '';
        $this->saved('table', $result['errors'], [], $oob);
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
        $this->allow_post();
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
        $this->allow_post();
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
        $this->allow_post(true);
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
        $this->allow_post(true);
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
            // adding, editing and removing a machine: the system user's (Support::SYSTEM_ONLY); "Use on this device": anyone here
            'system' => $this->radiance_support(),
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
     * A write: a POST, by the system user alone (Support::SYSTEM_ONLY; the shop's people see Settings read-only).
     * $owner_too: one the owner's dialogs gave back to the shop (the Settings grant), 2026-11-09: "This PC = BIR machine"
     * (this PC is a BIR machine, or no longer one: done on the very device), and "Owner may set it" (an e-wallet's fees:
     * "prices are the shop's business")
     */
    private function allow_post(bool $owner_too = false): void
    {
        $this->allow();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!$owner_too && !\Radiance\Support::edits_modules($this->db(), $this->person_id())) {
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
        $data = ['tab' => $tab, 'sub' => null, 'c' => $config, 'person_id' => $this->person_id(), 'super' => $this->radiance_support()];
        if (isset(self::SYSTEM_TABS[$tab])) {
            $data['tab'] = 'system';
            $data['sub'] = $tab;
        } elseif ($tab === 'system') {
            $data['sub'] = 'system_info';
        }
        switch ($data['sub'] ?? $tab) {
            case 'general':
                $data['office_group'] = Store::office_group_shown($db);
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
                $data['tables'] = Store::tables($db);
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

    private function barcode_fonts(): array
    {
        $fonts = Options::barcode_fonts(APPPATH . 'public/fonts');
        // a font the shop saved that this install does not have stays selectable, so saving keeps it
        $stored = AppConfig::get('barcode_font');
        if ($stored !== '' && !isset($fonts[$stored])) {
            $fonts[$stored] = $stored;
        }

        return $fonts;
    }

    /**
     * Save a sectioned tab (Rules::sections: tax, locale) and answer with its checks redrawn from the settings as they
     * now are; a save that leaves problems says so in its toast (the list is at the top of the tab)
     */
    private function save_checked(string $tab, array $result): void
    {
        $db = $this->db();
        if ($result['errors'] === [] && $result['values'] !== []) {
            Store::save_config($db, $result['values']);
        }
        $config = Store::config($db);
        $problems = $tab === 'tax' ? Store::bir_badge($db, $config)['problems'] : Checks::locale($config);
        $warnings = $result['warnings'];
        if ($problems !== []) {
            $warnings[] = Lang::line('rpos_setup_saved_with_checks', (string) count($problems));
        }
        $this->saved($tab, $result['errors'], $warnings, Form::checks($tab, $problems, true, null, true, $tab === 'tax'));
    }

    /** Save a tab's app_config values (one transaction) and answer */
    private function save_values(string $tab, array $result): void
    {
        if ($result['errors'] === [] && $result['values'] !== []) {
            Store::save_config($this->db(), $result['values']);
        }
        $this->saved($tab, $result['errors'], $result['warnings']);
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

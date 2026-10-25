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
require_once __DIR__ . '/lib/Checks.php';
require_once __DIR__ . '/lib/Sections.php';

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
 * Settings (RadOSPOS controllers/Config.php and views/configs/*.php): the shop's app_config, its stock locations,
 * reward packages and tables, tab by tab.
 *   GET  config                    the page, on the Information tab
 *   GET  config/tab/<tab>          a tab (HTMX: just the tabs and the tab; otherwise the whole page on that tab)
 *   POST config/save_<tab>         save a tab: a toast (HX-Trigger rpos-toast) and the parts it changed, never a new page
 *   POST config/remove_logo        clear the company logo
 *   GET  config/logo               the stored logo (from the shop's uploads folder)
 *   POST config/check_number_locale, config/check_mailchimp_api_key   JSON, as OSPOS's ajax_* calls
 *   GET  config/backup_db          a consistent copy of the shop's database file (VACUUM INTO), downloaded
 *   GET  config/system_quick_check System Info's PRAGMA quick_check line (HTMX, once the tab shows)
 * Only an employee with the "config" grant may open it (others get the no-access page, 403). Every write is a POST with
 * the CSRF token (modules/guard) and runs in one Db::transaction().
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
        foreach (['config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'error', 'rpos_extra', 'rpos_bir', 'rpos_setup'] as $file) {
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
        if ($errors === []) {
            [$logo, $upload_error] = Logo::store($_FILES['company_logo'] ?? [], Logo::dir());
            if ($upload_error !== null) {
                $errors['company_logo'] = $upload_error;
            }
        }
        $values = $result['values'];
        // C-058: no new logo keeps the stored one (RadOSPOS cleared it); Remove Image is its own request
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
        $result = Rules::general($_POST, $this->person_id(), AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'));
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
            $stored, Store::vat_facts($db, $stored), date('Y-m-d'));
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
        $this->save_values('receipt', Rules::receipt($_POST, Store::config($this->db())));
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
        // RadOSPOS AV337IV11 (register C-033): only person 1 adds, renames or removes stock locations
        if ($this->person_id() !== 1) {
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
                        $errors[$row['field']] = Lang::line('rpos_config_stock_location_reserved');
                    }
                }
            }
        }
        $oob = $errors === [] ? $this->view_html('stock_rows', ['locations' => Store::locations($db), 'oob' => true]) : '';
        $this->saved('stock', $errors, [], $oob);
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

    /** Settings is for an employee with the "config" grant; anyone else sees OSPOS's no-access page (403) */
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

    private function allow_post(): void
    {
        $this->allow();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
    }

    /** The whole Settings page on $tab, in the Radiance layout */
    private function page(string $tab): void
    {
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
        $data = ['tab' => $tab, 'sub' => null, 'c' => $config, 'person_id' => $this->person_id()];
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
                $data['vat'] = Store::vat_facts($db, $config);
                $data['problems'] = Checks::tax($config, $data['vat'], date('Y-m-d'));
                break;
            case 'locale':
                $data['example'] = NumberLocale::example($config['number_locale'] ?? 'en_PH', $config['currency_symbol'] ?? '', (int) ($config['currency_decimals'] ?? 2), !in_array($config['thousands_separator'] ?? '1', ['', '0'], true));
                $data['problems'] = Checks::locale($config);
                break;
            case 'barcode':
                $data['fonts'] = $this->barcode_fonts();
                break;
            case 'stock':
                $data['locations'] = Store::locations($db);
                break;
            case 'reward':
                $data['rewards'] = Store::rewards($db);
                break;
            case 'table':
                $data['tables'] = Store::tables($db);
                break;
            case 'integrations':
                $key = Crypt::key();
                $data['mailchimp_api_key'] = Crypt::decrypt($config['mailchimp_api_key'] ?? '', $key) ?? '';
                $data['mailchimp_list_id'] = Crypt::decrypt($config['mailchimp_list_id'] ?? '', $key) ?? '';
                // the lists are asked of Mailchimp only when this tab opens (OSPOS asked on every Settings page)
                $data['mailchimp_lists'] = Mailchimp::lists($data['mailchimp_api_key']);
                break;
            case 'system_info':
                $data['info'] = $this->system_info($db);
                break;
            case 'license':
                $data['licenses'] = Licenses::all(APPPATH . 'public/license', trim(AppConfig::get('application_name') . ' ' . AppConfig::get('application_version')), APPPATH . 'VENDOR.md');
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
            'ospos_version' => AppConfig::get('application_version'),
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
        $problems = $tab === 'tax' ? Checks::tax($config, Store::vat_facts($db, $config), date('Y-m-d')) : Checks::locale($config);
        $warnings = $result['warnings'];
        if ($problems !== []) {
            $warnings[] = Lang::line('rpos_setup_saved_with_checks', (string) count($problems));
        }
        $this->saved($tab, $result['errors'], $warnings, Form::checks($tab, $problems, true));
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
     * The answer to a save: the toast (OSPOS's $.notify: config_saved_successfully / _unsuccessfully, or a warning)
     * through HX-Trigger, the tab's error list (cleared on success) and $oob (rows / logo redrawn). Without HTMX (scripts
     * off) back to the tab.
     */
    private function saved(string $tab, array $errors, array $warnings = [], string $oob = '', bool $success = true): void
    {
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

<?php
require_once __DIR__ . '/lib/Setup_state.php';
require_once dirname(__DIR__) . '/config/lib/Options.php';
require_once dirname(__DIR__) . '/config/lib/NumberLocale.php';
require_once dirname(__DIR__) . '/config/lib/Crypt.php';
require_once dirname(__DIR__) . '/config/lib/Rules.php';
require_once dirname(__DIR__) . '/config/lib/Store.php';
require_once dirname(__DIR__) . '/config/lib/Logo.php';
require_once dirname(__DIR__) . '/config/lib/Form.php';
require_once dirname(__DIR__) . '/items/Vat_exempt_store.php';
require_once dirname(__DIR__) . '/training/Training.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Logo;
use RposConfig\ReservedName;
use RposConfig\Rules;
use RposConfig\Sections;
use RposConfig\Store;

/**
 * The shop's setup, step by step (#91: a new shop's setup, before the rest of the app; #95: the setup check of a
 * running shop, its problems first). When each shows: Setup_state. Every step is made of Settings sections
 * (modules/config/views/sections) and saves through the same rules as Settings (Rules::sections, Rules::locations),
 * with the same BIR setup checks (Checks).
 *   (interceptor)        check(): a fresh shop's admin opening a page is sent to the setup (config INTERCEPTORS)
 *   GET  setup                    the first step (a new shop: Your shop; a running shop: what to check)
 *   GET  setup/step/<step>        a step
 *   POST setup/save/<step>        save it, then the next step (the last one finishes: rpos_setup_done / _checked_at)
 *   POST setup/later/<step>       a step the new shop may leave for later (BIR): the next one, nothing saved
 *   POST setup/skip               the new shop's setup is over without finishing it (rpos_setup_done = skipped)
 *   POST setup/not_now            this sign-in only (anyone, so "super" can always look around)
 * Only with the shop's switch on (rpos_setup_wizard = '1'), the "config" grant, and the system user (it saves Settings,
 * core/Support::SYSTEM_ONLY: owner, 2026-11-09); otherwise there is no setup.
 */
class Setup extends Trongate
{
    private ?Db $db = null;

    public function __construct(?string $module_name = null)
    {
        parent::__construct($module_name);
    }

    /**
     * The interceptor (after modules/guard, which has loaded the shop's settings and the sign-in): with the switch off
     * (every shop) it reads nothing; a fresh shop's admin opening any page but the setup's is sent to the setup
     */
    public function check(): void
    {
        if (strpos((string) parse_url(ASSUMED_URL, PHP_URL_PATH), MODULE_ASSETS_TRIGGER) !== false) {
            return;
        }
        // the Radiance Store bridge, the sign-in, the setup itself …: untouched, before anything is read
        [$module] = Guard::clean_route(SEGMENTS, DEFAULT_MODULE, DEFAULT_METHOD);
        if (in_array(strtolower($module), Setup_state::PASS, true)) {
            return;
        }
        try {
            $config = ['rpos_setup_wizard' => AppConfig::get(Setup_state::FLAG), 'rpos_setup_done' => AppConfig::get(Setup_state::DONE)];
        } catch (LogicException) {
            return; // modules/guard did not load the shop's settings for this request
        }
        if (!Setup_state::enabled($config)) {
            return;
        }
        $person = (int) ($_SESSION['rpos_person_id'] ?? 0);
        // the setup saves Settings: the system user's alone (core/Support::SYSTEM_ONLY), so only the system user is sent there
        if (Setup_state::sends($config, $_SERVER, $_SESSION, $module, fn (): bool => Grants::has($this->db(), $person, 'config') && \Radiance\Support::edits_modules($this->db(), $person), fn (): bool => Setup_state::fresh($this->db()))) {
            redirect(rpos_url('setup'));
            exit;
        }
    }

    public function index(): void
    {
        $mode = $this->allow();
        $this->page(Setup_state::steps($mode)[0], $mode);
    }

    public function step(): void
    {
        $mode = $this->allow();
        $step = (string) segment(3);
        if (!in_array($step, Setup_state::steps($mode), true)) {
            redirect(rpos_url('setup'));

            return;
        }
        $this->page($step, $mode);
    }

    public function save(): void
    {
        $mode = $this->allow(true);
        $step = (string) segment(3);
        if (!in_array($step, Setup_state::steps($mode), true)) {
            redirect(rpos_url('setup'));

            return;
        }
        $errors = $this->save_step($step, $mode);
        if ($errors !== []) {
            $this->page($step, $mode, $errors);

            return;
        }
        \Radiance\Activity::log($this->db(), 'setup.step', 'setup', $step, $mode . ' · ' . $step); // the activity log (#97)
        $next = Setup_state::next($mode, $step);
        if ($next !== null) {
            redirect(rpos_url('setup/step/' . $next));

            return;
        }
        // the last step: the setup is over
        if ($mode === 'wizard') {
            Store::save_config($this->db(), [Setup_state::DONE => 'done', Setup_state::CHECKED => date('Y-m-d H:i:s')]);
            redirect(rpos_url());

            return;
        }
        Store::save_config($this->db(), [Setup_state::CHECKED => date('Y-m-d H:i:s')]);
        redirect(rpos_url('setup/step/overview?finished=1'));
    }

    public function later(): void
    {
        $mode = $this->allow(true);
        $step = (string) segment(3);
        $next = in_array($step, Setup_state::steps($mode), true) ? Setup_state::next($mode, $step) : null;
        redirect(rpos_url($next !== null ? 'setup/step/' . $next : 'setup'));
    }

    public function skip(): void
    {
        $mode = $this->allow(true);
        if ($mode === 'wizard') {
            Store::save_config($this->db(), [Setup_state::DONE => 'skipped']);
            \Radiance\Activity::log($this->db(), 'setup.skipped', 'setup', '', $mode); // the activity log (#97)
        }
        redirect(rpos_url());
    }

    public function not_now(): void
    {
        $this->allow(true);
        $_SESSION[Setup_state::LATER] = true;
        redirect(rpos_url());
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

    /** The setup's mode for whoever may see it; anyone else goes home (a POST is refused) */
    private function allow(bool $post = false): string
    {
        $config = Store::config($this->db());
        if ($this->person_id() <= 0 || !Setup_state::enabled($config) || !Grants::has($this->db(), $this->person_id(), 'config') || !\Radiance\Support::edits_modules($this->db(), $this->person_id())) {
            if ($post) {
                http_response_code(403);
                exit;
            }
            redirect(rpos_url());
            exit;
        }
        if ($post && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        foreach (['config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'rpos_bir', 'rpos_setup', 'customers', 'rpos_vat_exempt'] as $file) {
            Lang::load($file);
        }

        return Setup_state::mode($config, Setup_state::fresh($this->db()));
    }

    /**
     * Save one step through Settings' own rules; [] when saved, else field => message (nothing saved).
     * The first stock location's name: renaming is otherwise person 1's alone (register C-033); the new shop's own
     * admin may name it here, only while the shop is fresh (the setup is not shown otherwise) and only the locations
     * that exist (none added or removed).
     */
    private function save_step(string $step, string $mode): array
    {
        $db = $this->db();
        $stored = Store::config($db);
        if ($step === 'overview') {
            return [];
        }
        if ($step === 'location') {
            $existing = Store::locations($db);
            $posted = is_array($_POST['stock_location'] ?? null) ? $_POST['stock_location'] : [];
            $names = [];
            foreach ($existing as $id => $name) {
                $names[$id] = is_string($posted[$id] ?? null) ? $posted[$id] : $name;
            }
            $result = Rules::locations(['stock_location' => $names], $existing);
            if ($result['errors'] === []) {
                try {
                    Store::save_locations($db, $result['rows']);
                } catch (ReservedName $e) {
                    foreach ($result['rows'] as $row) {
                        if ($row['name'] === $e->name) {
                            $result['errors'][$row['field']] = Lang::line($e->message_key());
                        }
                    }
                }
            }

            return $result['errors'];
        }
        $sections = Setup_state::STEPS[$step][2];
        $result = Rules::sections($sections, $_POST, [], AppConfig::get('number_locale', 'en_PH'), AppConfig::enabled('thousands_separator'), $stored, Store::vat_facts($db, $stored), date('Y-m-d'), Store::machines($db));
        $errors = $result['errors'];
        $values = $result['values'];
        if ($errors === [] && $step === 'business' && \Radiance\Demo::on() && is_array($_FILES['company_logo'] ?? null) && (int) ($_FILES['company_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $errors['company_logo'] = \Radiance\Demo::line('rpos_demo_no_upload'); // the demo shop takes no file (#169)
        } elseif ($errors === [] && $step === 'business') {
            [$logo, $upload_error] = Logo::store($_FILES['company_logo'] ?? [], Logo::dir());
            if ($upload_error !== null) {
                $errors['company_logo'] = $upload_error;
            } elseif ($logo !== null) {
                $values['company_logo'] = $logo;
            }
        }
        if ($errors === [] && $values !== []) {
            Store::save_config($db, $values);
        }

        return $errors;
    }

    /** One step's page, in the Radiance layout without the module menu (the setup comes first) */
    private function page(string $step, string $mode, array $errors = []): void
    {
        $db = $this->db();
        $config = Store::config($db);
        $vat = Store::vat_facts($db, $config);
        $fixed = Store::fixed_sc_pwd($db);
        $coverage = Store::coverage_review($db);
        $badge = Checks::bir_badge($config, $vat, Store::machines($db), date('Y-m-d'));
        // every check, as the admin's Config page reads them too (Store::problems); the items that look VAT-exempt by
        // law (#101) are counted on the setup check's first page only
        $problems = Store::problems($db, $config, $step === 'overview');
        $fields = Sections::fields(Setup_state::STEPS[$step][2]);
        // a refused step shows what was typed, so nothing has to be typed again (the problems stay the stored ones)
        if ($errors !== []) {
            foreach ($fields as $key) {
                if (is_string($_POST[$key] ?? null)) {
                    $config[$key] = $_POST[$key];
                }
            }
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_setup_title'),
            'view_module' => 'setup',
            'view_file' => 'wizard',
            'menu_module' => 'config',
            'rpos_bare' => $mode === 'wizard',
            'mode' => $mode,
            'step' => $step,
            'steps' => Setup_state::steps($mode),
            'c' => $config,
            'vat' => $vat,
            // the step's own problems; the setup check's first page lists them all
            'problems' => $step === 'overview' ? $problems : Checks::about($problems, $fields),
            'all_problems' => $problems,
            'badge' => $badge,
            'fixed' => $fixed,
            'coverage' => $coverage,
            'errors' => $errors,
            'locations' => $step === 'location' ? Store::locations($db) : [],
            'example' => '',
            'finished' => isset($_GET['finished']),
            // the free training's offer (#104) on the setup check's first page
            'training' => $step === 'overview' ? Training::offer($db, (int) ($_SESSION['rpos_person_id'] ?? 0)) : null,
        ]);
    }
}

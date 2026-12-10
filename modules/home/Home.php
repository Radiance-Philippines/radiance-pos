<?php
require_once __DIR__ . '/lib/Home_profile.php';
require_once __DIR__ . '/lib/Home_remittance.php';
require_once __DIR__ . '/lib/Home_dashboard.php';
require_once dirname(__DIR__) . '/reports/Report_filters.php';
require_once dirname(__DIR__) . '/reports/Report_operations_page.php';
require_once dirname(__DIR__) . '/table/Table_list.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_html.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_store.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_entries.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_links.php';
require_once dirname(__DIR__) . '/training/Training.php';
require_once dirname(__DIR__) . '/refer/Refer.php';
require_once __DIR__ . '/lib/Home_checklist.php';
require_once __DIR__ . '/lib/Home_cards.php';

/**
 * The home page and the top bar's dialogs:
 *
 *   GET  home                       the home page: "Today" (owner, 2026-10-24: My sales today, notices, low stock,
 *                                   expiring soon, Radiance news), and on phones first a tile for every module the
 *                                   employee may open (the menu hides behind ☰ there)
 *   GET  home/panel/<name>          one "Today" panel, loaded by the page (today, my_week, shop_today, sales_week,
 *                                   notices, low_stock, expiring, top_items, operations, news: Home_dashboard::panels)
 *   GET  home/profile               Profile (the name in the top bar): the quick language switch, change password
 *   POST home/language              the signed-in person's own language (language=<code>:<folder>)
 *   POST home/save_password         the signed-in person's own password (current, new, repeat)
 *   POST home/register_view         the signed-in person's own Sales register view (view=list|tiles|'' the shop's
 *                                   default, #188, core/RegisterView); answers Profile's switch drawn again
 *   POST home/phone_link            Profile's My phone (#194): a one-time QR to link the signed-in person's OWN phone
 *                                   (core/Phones); the phone then waits for an owner's or admin's approval
 *   POST home/phone_unlink          the signed-in person unlinks their own phone (and one still waiting)
 *   POST home/google_link           Profile's Google (core/Google, migrations/0048): the person's password asked again,
 *                                   then Google (HX-Redirect); its return links the account (modules/login google_return)
 *   POST home/google_unlink         the signed-in person unlinks their own Google account
 *   POST home/own_device            (on=1|0) this browser marked as the person's own device, or not: "Sign in with
 *                                   Google" shows only there (the owner's answer: own devices only)
 *   GET  home/notice                the Notice board: the person's own notices, 20 at a time, newest first
 *   GET  home/notice_list           one page of its cards (search, category, offset): the search, the filter, Show more
 *   GET  home/remittance            My Remittance: the person's own figures for today
 *   GET  home/checklist             Sinag's setup list (#158), the card in the "For you" band, asked for after the page shows
 *   POST home/hide                  put a promo of the "For you" band away for a while, for this person (card=<name>, #179)
 *
 * Every signed-in employee may use them (Home has no module of its own to grant), and only for themselves
 * (C-102): a person id in the address that is not the signed-in one (home/notice/5) gets
 * employees_mismatch_error, and nothing reads a person from the request. Writes are POSTs (modules/guard has already
 * checked their CSRF token) in one Db::transaction().
 *
 * On purpose (security, since 2026-10-22): the password change works on the signed-in account only (never the
 * password of a POSTED username checked, then the account in the URL changed) and its rules are checked on the server (the 8-character minimum was checked in the browser only); a
 * password over 72 bytes is refused (bcrypt would cut it).
 */
class Home extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $_SESSION['rpos_menu_group'] = 'home';
        \Radiance\Lang::load('rpos_home');
        $person_id = (int) $_SESSION['rpos_person_id'];
        $db = $this->db();
        $panels = $this->panels($person_id);
        $bento = [
            'wide' => Home_dashboard::bento($panels, 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER),
            'tablet' => Home_dashboard::bento($panels, 2, Home_dashboard::SHAPES),
            'phone' => Home_dashboard::bento($panels, 2, Home_dashboard::PHONE_SHAPES),
        ];
        // the "For you" band under the dashboard's first band (#179): the promos a person has not put away (Home_cards),
        // Sinag's setup list for who may set the shop up (the Settings grant, Home::checklist) and Home's tutorials
        $hidden = Home_cards::hidden(\Radiance\AppConfig::get(Home_cards::key($person_id)), date('Y-m-d'));
        // the free training's offer (#104): the shop's admin, until a training is done
        $training = isset($hidden['training']) ? null : Training::offer($db, $person_id);
        // Refer & earn's card (#171): anyone in the shop, until they open the page once
        $refer = !isset($hidden['refer']) && Refer::offer($db, $person_id);
        $checklist = \Radiance\Grants::has($db, $person_id, 'config');
        $tutorials = \Radiance\Tutorials::on_page($db, $person_id, 'home');
        // a free shop's admin sees what is used of each limit, in one slim line (core/Plan; owner 2026-12-07); nobody else, and no one on a paid plan
        $plan = $checklist ? \Radiance\Plan::summary($db) : [];
        if ($plan !== []) {
            \Radiance\Lang::load('rpos_plan');
        }
        $rail = null;
        if ($checklist || $refer || $tutorials !== [] || ($training !== null && !($training['open'] === null && $training['done']))) {
            $rail = [];
            foreach ($bento as $size => $tiles) {
                $placed = Home_dashboard::with_rail($tiles);
                $bento[$size] = $placed['tiles'];
                $rail[$size] = $placed['row'];
            }
        }
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_home'),
            'view_module' => 'home',
            'view_file' => 'home',
            'modules' => \Radiance\Grants::menu($db, $person_id, 'home'),
            'panels' => $panels,
            'bento' => $bento,
            'rail' => $rail,
            'plan' => $plan,
            'checklist' => $checklist,
            'training' => $training,
            'refer' => $refer,
            'tutorials' => $tutorials,
            // Home's tutorials are in its "For you" band, not in the strip under the top bar (modules/templates)
            'rpos_tutorials_here' => $tutorials !== [],
        ]);
    }

    /**
     * POST home/hide (card=training|refer): the promo is put away for Home_cards::DAYS days, for this person only, on
     * every device (#179); the band's card goes (the empty answer takes its place) and Sinag says where it still is
     */
    public function hide(): void
    {
        $this->open(true);
        $card = is_string($_POST['card'] ?? null) ? $_POST['card'] : '';
        $key = Home_cards::key($this->person_id);
        $said = ['training' => 'rpos_home_hidden_training', 'refer' => 'rpos_home_hidden_refer'];
        try {
            $value = Home_cards::hide((string) $this->db()->value('SELECT "value" FROM {app_config} WHERE "key" = :k', ['k' => $key]), $card, date('Y-m-d'));
            if ($value === null || !isset($said[$card])) {
                throw new InvalidArgumentException('no such card: ' . $card);
            }
            $this->db()->transaction(fn (Db $db) => $db->exec('INSERT INTO {app_config} ("key", "value") VALUES (:k, :v) ON CONFLICT ("key") DO UPDATE SET "value" = excluded."value"', ['k' => $key, 'v' => $value]));
        } catch (Throwable $e) {
            error_log('radiance-pos home/hide: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_home_hide_failed')]]);
            header('HX-Reswap: none');

            return;
        }
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($said[$card])]]);
    }

    // ------------------------------------------------------------------ the "Today" panels

    /** The panels this person sees, each with its own grant (Home_dashboard::panels) */
    private function panels(int $person_id): array
    {
        return Home_dashboard::panels($this->db(), $person_id);
    }

    /**
     * GET home/checklist: the owner's setup checklist (#158, Home_checklist), for the owner or an admin (the Settings
     * grant) only, and nothing once all is set up; the page asks for it after it shows, so Home never waits for it
     */
    public function checklist(): void
    {
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        header('Cache-Control: no-store');
        if ($person_id <= 0 || !\Radiance\Grants::has($this->db(), $person_id, 'config')) {
            return;
        }
        $lines = Home_checklist::lines($this->db(), \Radiance\Support::edits_modules($this->db(), $person_id));
        if ($lines === []) {
            return;
        }
        \Radiance\Lang::load('rpos_home');
        $lines_for_view = $lines;
        (static function (array $lines): void {
            require __DIR__ . '/views/checklist.php';
        })($lines_for_view);
    }

    /** GET home/panel/<name>: one panel's content (the page shows a skeleton until it arrives) */
    public function panel(): void
    {
        foreach (['employees', 'notices', 'sales', 'items', 'reports', 'radiance', 'rpos_home'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $name = strtolower(explode('?', (string) (SEGMENTS[3] ?? ''))[0]);
        if ($this->person_id <= 0 || !in_array($name, $this->panels($this->person_id), true)) {
            http_response_code(404);
            exit;
        }
        $today = date('Y-m-d');
        $data = ['panel' => $name];
        if ($name === 'today') {
            $remittance = new Home_remittance($this->db());
            $data['branches'] = $remittance->branches($this->person_id, $today, $today, (int) \Radiance\AppConfig::get('currency_decimals', '2'));
            $data['sales'] = count(array_unique(array_column($remittance->sales($this->person_id, $today, $today), 'sale_id')));
        } elseif ($name === 'my_week') {
            // their own week (#96), each day as "My sales today" counts it; the link opens their own sales report
            // (Reports > My sales) when they may open it
            $data['days'] = Home_dashboard::my_week(new Home_remittance($this->db()), $this->person_id, $today, (int) \Radiance\AppConfig::get('currency_decimals', '2'));
            $data['report_url'] = null;
            $db = $this->db();
            if (\Radiance\Grants::has_module($db, $this->person_id, 'reports')
                && (\Radiance\Grants::has($db, $this->person_id, 'reports_sales') || \Radiance\Grants::has($db, $this->person_id, 'reports_employees'))) {
                $data['report_url'] = rpos_url(\Report_filters::path('specific_employee', 'specific',
                    ['start' => Home_dashboard::first_day($today), 'end' => $today, 'entity' => (string) $this->person_id, 'type' => 'complete', 'discount_type' => '0']));
            }
        } elseif ($name === 'notices') {
            $store = new Notice_store($this->db());
            $data['notices'] = $store->board($this->person_id, '', '', 0, 3);
            $data['total'] = $store->board_count($this->person_id, '', '');
        } elseif ($name === 'low_stock') {
            $data['stock'] = (new Home_dashboard($this->db()))->low_stock();
            // Start from Low stock (#78): an order from the sales history, for who may receive (not in linked mode), while the
            // admin has Supplier orders on for the shop (#326, core/Features)
            $data['can_order'] = \Radiance\Grants::has_module($this->db(), $this->person_id, 'receivings') && !Guard::linked() && \Radiance\Features::on('supplier_orders');
        } elseif ($name === 'expiring') {
            $data['stock'] = (new Home_dashboard($this->db()))->expiring($today);
        } elseif ($name === 'operations') {
            // the Operations heatmap's default (#112): the last 90 days, every location; the report is the link
            \Radiance\Lang::load('rpos_reports');
            $values = \Report_operations_page::defaults();
            $page = new \Report_operations_page($this->db(), ['today' => $today, 'decimals' => (int) \Radiance\AppConfig::get('currency_decimals', '2')]);
            try {
                $data['ops'] = $page->figures($values);
                $data['busiest'] = $data['ops']['grid'] !== null ? $page->busiest($data['ops']['grid']) : null;
            } catch (\RuntimeException | \PDOException $e) {
                error_log('radiance-pos home operations: ' . $e->getMessage());
                $data['failed'] = true;
            }
            $data['report_url'] = rpos_url(\Report_operations_page::path($values));
        } elseif ($name === 'shop_today' || $name === 'sales_week' || $name === 'top_items') {
            // the report's own default inputs (Report_filters: completed sales, every location): today, or the last 7 days
            $params = ['start_date' => $name === 'shop_today' ? $today : Home_dashboard::first_day($today), 'end_date' => $today, 'sale_type' => 'complete', 'location_id' => 'all'];
            try {
                $report = \Radiance\Reports::run($name === 'top_items' ? 'summary_items' : 'summary_sales', $params);
            } catch (\RuntimeException $e) {
                error_log('radiance-pos home ' . $name . ': ' . $e->getMessage());
                $data['failed'] = true;
                $report = [];
            }
            $data['report_url'] = rpos_url(\Report_filters::path($name === 'top_items' ? 'summary_items' : 'summary_sales', 'sales',
                ['start' => $params['start_date'], 'end' => $today, 'type' => 'complete', 'location' => 'all', 'discount_type' => '0']));
            if ($name === 'shop_today') {
                $data['days'] = Home_dashboard::week_sales($report, $today, 1);
            } elseif ($name === 'sales_week') {
                $data['days'] = Home_dashboard::week_sales($report, $today);
            } else {
                $data['items'] = Home_dashboard::top_items($report);
            }
        } else {
            $data['news'] = \Radiance\News::posts(defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache' : APPPATH . 'storage/cache', 3);
        }
        echo $this->render('panel', $data);
    }

    // ------------------------------------------------------------------ Profile

    /** GET: the Profile dialog */
    public function profile(): void
    {
        $this->open();
        echo $this->profile_form([]);
    }

    /** POST: the quick language switch (Home::language); a success reloads the page so all of it follows */
    public function language(): void
    {
        $this->open(true);
        $columns = Home_profile::language_columns(
            is_string($_POST['language'] ?? null) ? $_POST['language'] : '',
            \Radiance\AppConfig::get('language_code', 'en-US'),
            self::has_language(...)
        );
        $saved = false;
        if ($columns !== null) {
            try {
                $this->db()->transaction(fn (Db $db): int => $db->update('employees', $columns, 'person_id = :id', ['id' => $this->person_id]));
                $saved = true;
            } catch (Throwable $e) {
                error_log('radiance-pos home/language: ' . $e->getMessage());
            }
        }
        if (!$saved) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('radiance_language_failed')]]);
            header('HX-Reswap: none');

            return;
        }
        // the page reloads so every word follows the new language
        header('HX-Refresh: true');
    }

    /**
     * POST: the signed-in person's own Sales register view (#188; owner: "the list / tiles is on the user profile"): List,
     * Tiles, or '' (follow the shop's default, Configuration > General). Only for a person who may sell. Answers the
     * switch drawn again with a toast; on the register itself the page then opens again in that view (rpos-tiles.js).
     */
    public function register_view(): void
    {
        $this->open(true);
        $choice = \Radiance\RegisterView::person_choice($_POST['view'] ?? null);
        $saved = false;
        if ($choice !== null && $this->register_view_shown()) {
            try {
                $this->db()->transaction(fn (Db $db): int => $db->update('employees', [\Radiance\RegisterView::COLUMN => $choice], 'person_id = :id AND deleted = 0', ['id' => $this->person_id]));
                $saved = true;
            } catch (Throwable $e) {
                error_log('radiance-pos home/register_view: ' . $e->getMessage());
            }
        }
        if (!$saved) {
            http_response_code($choice === null ? 422 : 403);
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_home_register_failed')]]);
            header('HX-Reswap: none');

            return;
        }
        $data = $this->register_view_data();
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_home_register_saved', $data['labels'][$choice])],
            'rpos-register-view' => ['view' => \Radiance\RegisterView::resolve($choice, $data['shop'])],
        ]);
        echo $this->render('profile_register', $data);
    }

    // ------------------------------------------------------------------ Profile > Passkeys (core/Passkey, core/Passkeys)

    /**
     * POST home/passkey_options {password}: what the browser's navigator.credentials.create() is given for a new passkey
     * of the signed-in person (JSON), once their password is typed again (the owner's answer: nobody at a PC left
     * signed in adds a passkey to someone else's account); its challenge kept in the session for passkey_add, 5 minutes
     */
    public function passkey_options(): void
    {
        $this->open(true);
        if (!$this->passkeys_shown()) {
            $this->passkey_json(403, ['ok' => false, 'message' => \Radiance\Lang::line('rpos_passkey_add_failed')]);

            return;
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $password = is_array($body) && is_string($body['password'] ?? null) ? $body['password'] : '';
        if (!\Radiance\Passkeys::password_ok($this->db(), $this->person_id, $password)) {
            $this->passkey_json(401, ['ok' => false, 'message' => \Radiance\Lang::line($password === '' ? 'rpos_passkey_password_needed' : 'rpos_passkey_password_wrong')]);

            return;
        }
        $challenge = \Radiance\Passkey::challenge();
        $_SESSION['rpos_passkey_new'] = ['challenge' => $challenge, 'until' => time() + \Radiance\Passkey::CHALLENGE_SECONDS];
        $rp = \Radiance\Passkey::rp(BASE_URL);
        $me = $this->db()->row('SELECT e.username, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :id', ['id' => $this->person_id]) ?? [];
        $company = (string) \Radiance\AppConfig::get('company', '');
        $this->passkey_json(200, ['ok' => true, 'options' => \Radiance\Passkey::creation_options(
            $rp['id'],
            $company !== '' ? $company : 'Radiance POS',
            \Radiance\Passkeys::handle($this->db(), $this->person_id),
            // the shop in the name: every shop is under the same address, so a phone with two shops' passkeys tells them apart
            trim((string) ($me['username'] ?? '') . ' · ' . $company, ' ·'),
            trim((string) ($me['first_name'] ?? '') . ' ' . (string) ($me['last_name'] ?? '')),
            $challenge,
            \Radiance\Passkeys::ids($this->db(), $this->person_id)
        )]);
    }

    /** POST home/passkey_add {credential: create()'s answer, name}: the passkey checked and kept; Profile's block again */
    public function passkey_add(): void
    {
        $this->open(true);
        $new = $_SESSION['rpos_passkey_new'] ?? null;
        unset($_SESSION['rpos_passkey_new']);
        $body = json_decode((string) file_get_contents('php://input'), true);
        $fail = fn (string $key) => $this->passkey_json(422, ['ok' => false, 'message' => \Radiance\Lang::line($key)]);
        if (!$this->passkeys_shown() || !is_array($new) || (int) ($new['until'] ?? 0) < time() || !is_array($body) || !is_array($body['credential'] ?? null)) {
            $fail('rpos_passkey_add_failed');

            return;
        }
        $rp = \Radiance\Passkey::rp(BASE_URL);
        $made = \Radiance\Passkey::register($body['credential'], (string) $new['challenge'], $rp['id'], $rp['origin']);
        if (!$made['ok']) {
            error_log('radiance-pos home/passkey_add: refused (' . $made['error'] . ')');
            $fail('rpos_passkey_add_failed');

            return;
        }
        $id = \Radiance\Passkeys::add($this->db(), $this->person_id, $made, is_string($body['name'] ?? null) ? $body['name'] : '', date('Y-m-d H:i:s'));
        if ($id === null) {
            $fail('rpos_passkey_already');

            return;
        }
        $this->passkey_json(200, ['ok' => true, 'message' => \Radiance\Lang::line('rpos_passkey_added'), 'html' => $this->render('profile_passkeys', $this->passkeys_data())]);
    }

    /** POST home/passkey_remove (passkey_id): one of the person's own passkeys removed (HTMX); Profile's block again */
    public function passkey_remove(): void
    {
        $this->open(true);
        $id = is_string($_POST['passkey_id'] ?? null) && ctype_digit($_POST['passkey_id']) ? (int) $_POST['passkey_id'] : 0;
        $removed = $this->passkeys_shown() && \Radiance\Passkeys::remove($this->db(), $this->person_id, $id, date('Y-m-d H:i:s'));
        $this->trigger(['rpos-toast' => ['type' => $removed ? 'success' : 'danger', 'message' => \Radiance\Lang::line($removed ? 'rpos_passkey_removed' : 'rpos_passkey_add_failed')]]);
        echo $this->render('profile_passkeys', $this->passkeys_data());
    }

    /**
     * Whether Profile offers passkeys (the owner's dialog: "Everyone"): any of the shop's people, never Radiance support
     * (its pass from the admin) nor an access key's sign-in (its key), on a shop file that keeps them (SQLite, 0046)
     */
    private function passkeys_shown(): bool
    {
        return $this->db()->driver() === 'sqlite' && !\Radiance\Support::is($this->db(), $this->person_id) && !\Radiance\AccessKey::is($this->db(), $this->person_id);
    }

    /** What Profile's Passkeys block shows */
    private function passkeys_data(): array
    {
        \Radiance\Lang::load('rpos_passkey');

        return ['passkeys' => \Radiance\Passkeys::of($this->db(), $this->person_id)];
    }

    // ------------------------------------------------------------------ Google (core/Google, core/GoogleLinks)

    /**
     * POST home/google_link (password): the person's password asked again (as for a passkey), at most 5 links an hour,
     * then a Google round for them (Google::start, purpose link) answered as HX-Redirect (a 303 without HTMX); refused,
     * Profile's Google block again with why
     */
    public function google_link(): void
    {
        $this->open(true);
        if (!$this->google_shown()) {
            $this->refuse(\Radiance\Lang::line('rpos_google_off'));
        }
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        unset($_POST['password']);
        $error = match (true) {
            $password === '' => 'rpos_google_password_needed',
            !\Radiance\Passkeys::password_ok($this->db(), $this->person_id, $password) => 'rpos_google_password_wrong',
            \Radiance\GoogleLinks::of($this->db(), $this->person_id) !== null => 'rpos_google_has',
            !\Radiance\Google::take('person:' . $this->person_id, 'link', \Radiance\Google::LINKS, \Radiance\Google::LINK_WINDOW, time()) => 'rpos_google_link_wait',
            default => null,
        };
        if ($error !== null) {
            echo $this->render('profile_google', ['error' => \Radiance\Lang::line($error)] + $this->google_data());

            return;
        }
        $start = \Radiance\Google::start(RPOS_TENANT, 'link', $this->person_id, BASE_URL, time());
        $_SESSION['rpos_google'] = $start['round'];
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . $start['url']);
            header('Cache-Control: no-store');

            return;
        }
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $start['url'], true, 303);
        exit;
    }

    /** POST home/google_unlink: the signed-in person's own Google link removed; Profile's Google block again */
    public function google_unlink(): void
    {
        $this->open(true);
        if (!$this->google_shown()) {
            $this->refuse(\Radiance\Lang::line('rpos_google_off'));
        }
        $done = \Radiance\GoogleLinks::unlink($this->db(), $this->person_id, $this->person_id, 'self', date('Y-m-d H:i:s'));
        // this session itself was signed in with that link: it stays, now as a password one would (the person is here)
        unset($_SESSION[\Radiance\GoogleLinks::SESSION]);
        $this->trigger(['rpos-toast' => ['type' => $done ? 'success' : 'danger', 'message' => \Radiance\Lang::line($done ? 'rpos_google_unlinked' : 'rpos_google_failed')]]);
        echo $this->render('profile_google', $this->google_data());
    }

    /** POST home/own_device (on=1|0): this browser marked as the person's own device (a year), or not; the block again */
    public function own_device(): void
    {
        $this->open(true);
        if (!$this->google_shown()) {
            $this->refuse(\Radiance\Lang::line('rpos_google_off'));
        }
        $on = ($_POST['on'] ?? '') === '1';
        $value = $on ? \Radiance\Google::own_value() : '';
        $p = session_get_cookie_params();
        setcookie(\Radiance\Google::own_cookie(), $value, ['expires' => $on ? time() + \Radiance\Google::OWN_DAYS * 86400 : time() - 42000, 'path' => $p['path'] ?: '/',
            'secure' => (bool) $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[\Radiance\Google::own_cookie()] = $value;
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($on ? 'rpos_google_own_on' : 'rpos_google_own_off')]]);
        echo $this->render('profile_google', $this->google_data());
    }

    /**
     * Whether Profile offers Google (the owner's answer: everyone, each person linking their own): while the shop takes
     * it (core/Google::on), for any of the shop's people, never Radiance support nor an access key's sign-in
     */
    private function google_shown(): bool
    {
        return defined('RPOS_TENANT') && \Radiance\Google::on($this->db()) && !\Radiance\Support::is($this->db(), $this->person_id) && !\Radiance\AccessKey::is($this->db(), $this->person_id);
    }

    /** What Profile's Google block shows: the person's link, whether this browser is their own device */
    private function google_data(): array
    {
        \Radiance\Lang::load('rpos_google');

        return ['link' => \Radiance\GoogleLinks::of($this->db(), $this->person_id), 'own' => \Radiance\Google::own_device($_COOKIE), 'error' => ''];
    }

    private function passkey_json(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    }

    /** Whether Profile offers the register view: a person who may sell, on a shop file that keeps it (SQLite) */
    private function register_view_shown(): bool
    {
        return $this->db()->driver() === 'sqlite' && \Radiance\Grants::has_module($this->db(), $this->person_id, 'sales');
    }

    /** What Profile's register view switch shows: the person's own choice, the shop's default, the choices' names */
    private function register_view_data(): array
    {
        $shop = \Radiance\RegisterView::shop_default(\Radiance\AppConfig::get(\Radiance\RegisterView::SHOP_KEY));
        $names = [\Radiance\RegisterView::LIST => \Radiance\Lang::line('rpos_home_register_list'), \Radiance\RegisterView::TILES => \Radiance\Lang::line('rpos_home_register_tiles')];

        return [
            'own' => \Radiance\RegisterView::stored($this->db(), $this->person_id),
            'shop' => $shop,
            'labels' => [\Radiance\RegisterView::SHOP => \Radiance\Lang::line('rpos_home_register_shop', $names[$shop])] + $names,
        ];
    }

    /**
     * POST: a one-time QR to link the signed-in person's own phone (#194; owner, 2026-11-01: "dapat sa sarili nilang
     * account sila mag lilink phone"): never for anyone else (nothing reads a person from the request). Answers Profile's
     * My phone drawn again with the QR; the phone then waits until an owner or admin approves it (modules/phones), unless
     * this person is one and no one else can (core/Phones::needs_approval). Not for Radiance support.
     */
    public function phone_link(): void
    {
        $this->open(true);
        if (!$this->my_phone_shown()) {
            $this->refuse(\Radiance\Lang::line('rpos_phones_mine_failed'));
        }
        $code = \Radiance\Phones::make_link($this->db(), $this->person_id, $this->person_id, new DateTimeImmutable('now'));
        \Radiance\Activity::log($this->db(), 'phone.link_shown', 'employees', (string) $this->person_id, (string) $this->db()->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $this->person_id]));
        echo $this->render('profile_phone', $this->my_phone_data(\Radiance\Phones::link_url(BASE_URL, $code)));
    }

    /** POST: the signed-in person unlinks their own phone (#194, the owner's dialog: "Person + owner/admin"), and one waiting */
    public function phone_unlink(): void
    {
        $this->open(true);
        if (!$this->my_phone_shown()) {
            $this->refuse(\Radiance\Lang::line('rpos_phones_mine_failed'));
        }
        $now = new DateTimeImmutable('now');
        foreach ($this->db()->select('SELECT phone_id, model FROM {rpos_phones} WHERE person_id = :p AND revoked_at IS NULL', ['p' => $this->person_id]) as $phone) {
            if (\Radiance\Phones::revoke($this->db(), (int) $phone['phone_id'], $this->person_id, $now)) {
                \Radiance\Activity::log($this->db(), 'phone.unlinked', 'rpos_phones', (string) $phone['phone_id'], (string) $phone['model']);
            }
        }
        \Radiance\Push::soon($this->db());
        $this->trigger(['rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_phones_mine_unlinked')]]);
        echo $this->render('profile_phone', $this->my_phone_data(null));
    }

    /** Whether Profile offers My phone: a person of the shop (not Radiance support) on a shop file with phones (SQLite) */
    private function my_phone_shown(): bool
    {
        // nor for an access key's sign-in (#213): a phone linked to it would outlive the key
        return $this->db()->driver() === 'sqlite' && !\Radiance\Support::is($this->db(), $this->person_id) && !\Radiance\AccessKey::is($this->db(), $this->person_id);
    }

    /** What Profile's My phone shows: the approved phone, one waiting, the QR just made (or null), and whether it needs approval */
    private function my_phone_data(?string $qr): array
    {
        \Radiance\Lang::load('rpos_phones');

        return [
            'phone' => \Radiance\Phones::of($this->db(), $this->person_id),
            'waiting' => \Radiance\Phones::waiting_of($this->db(), $this->person_id),
            'qr' => $qr,
            'alone' => !\Radiance\Phones::needs_approval($this->db(), $this->person_id),
            'minutes' => \Radiance\Phones::LINK_MINUTES,
            'clock' => \Radiance\TimeClock::on($this->db()),
        ];
    }

    /** POST: change the signed-in person's own password (Home::save) */
    public function save_password(): void
    {
        $this->open(true);
        // Radiance support has no password (#124, core/Support): none is ever set here
        if (\Radiance\Support::is($this->db(), $this->person_id)) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_support_no_password')]]);
            echo $this->profile_form(['_' => ['rpos_support_no_password', []]]);

            return;
        }
        // nor for an access key's sign-in (#213, core/AccessKey): only its key signs it in
        if (\Radiance\AccessKey::is($this->db(), $this->person_id)) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_access_key_no_password')]]);
            echo $this->profile_form(['_' => ['rpos_access_key_no_password', []]]);

            return;
        }
        $account = $this->db()->row('SELECT username, password FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $this->person_id]);
        // a sign-in shown on the demo's login screen keeps its password (#169, core/Demo)
        if ($account !== null && \Radiance\Demo::is_signin((string) $account['username'])) {
            $message = \Radiance\Demo::line('rpos_demo_signin_locked');
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            echo $this->profile_form(['_' => ['rpos_demo_signin_locked', []]]);

            return;
        }
        // P3a (#366): at a Retired shop the employees row holds the marker: the current password is asked of Radiance ID (purpose
        // confirm), its cache when it gives no decision (core/Passkeys::password_ok); elsewhere the shop's own hash, as before
        $retired = \Radiance\RadianceIdAccount::active($this->db());
        $problem = Home_profile::password_problem($_POST, $retired
            ? fn (string $current): bool => \Radiance\Passkeys::password_ok($this->db(), $this->person_id, $current)
            : static fn (string $current): bool => $account !== null && password_verify($current, (string) $account['password']));
        if ($problem !== null) {
            [$field, $key, $args] = $problem;
            if ($key === 'employees_current_password_invalid') {
                $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line($key)]]);
            }
            echo $this->profile_form([$field => [$key, $args]]);

            return;
        }
        try {
            $now = time();
            $columns = Home_profile::password_columns((string) $_POST['password']);
            $local = function (Db $db) use ($columns, $retired, $now): void {
                $mirrored = \Radiance\RadianceIdOutbox::snapshot($db, $this->person_id);
                $db->update('employees', $retired ? \Radiance\RadianceIdAccount::marker() : $columns, 'person_id = :id AND deleted = 0', ['id' => $this->person_id]);
                // the password's date for the devices' 30 days; the person's device tokens end (radiance-pos-apps docs/PASSKEYS.md)
                \Radiance\Passkeys::password_changed($db, $this->person_id, $now);
                // Radiance ID's copy follows (#321, core/RadianceIdOutbox: a password_set, while the shop's switch is on)
                \Radiance\RadianceIdOutbox::changed($db, $this->person_id, $mirrored, $now);
            };
            if ($retired) {
                // P3a (#366): Radiance ID first (password_set), then the shop writes the marker: nothing changes unless it took it
                \Radiance\RadianceIdAccount::change($this->db(), $this->person_id, ['password' => $columns['password'], 'hash_version' => 2], $now, $this->person_id, 'web', $local);
            } else {
                $this->db()->transaction($local);
            }
        } catch (\Radiance\RadianceIdAccountRefused) {
            \Radiance\Lang::load('rpos_iam');
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('rpos_iam_account_later')]]);
            echo $this->profile_form(['_' => ['rpos_iam_account_later', []]]);

            return;
        } catch (Throwable $e) {
            error_log('radiance-pos home/save_password: ' . get_class($e));
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('employees_unsuccessful_change_password')]]);
            echo $this->profile_form(['_' => ['employees_unsuccessful_change_password', []]]);

            return;
        }
        $this->trigger([
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('employees_successful_change_password')],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    /** The Profile dialog's content; $errors: field => [key, args] ('_' = the whole form) */
    private function profile_form(array $errors): string
    {
        $username = (string) $this->db()->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $this->person_id]);

        return $this->render('profile', [
            'languages' => Home_profile::languages(self::has_language(...)),
            'current' => \Radiance\Lang::code(),
            'username' => $username,
            'support' => \Radiance\Support::is($this->db(), $this->person_id),
            'access_key' => \Radiance\AccessKey::is($this->db(), $this->person_id),
            'errors' => $errors,
            // Certified Radiance (#162): the badges earned, and whether there is one to work for
            'certified' => \Radiance\Certification::certificates($this->db(), $this->person_id),
            'cert_roles' => array_keys(\Radiance\Certification::roles($this->db(), $this->person_id)),
            // Refer & earn (#171): the Referrer badge, and the way to the page for a person of the shop's
            'referrer' => \Radiance\Referrals::level_of($this->person_id),
            'refer' => Refer::may($this->db(), $this->person_id),
            // the Sales register's view, only for whoever may sell (#188)
            'register_view' => $this->register_view_shown() ? $this->register_view_data() : null,
            // My phone: the person links their own phone here (#194)
            'my_phone' => $this->my_phone_shown() ? $this->my_phone_data(null) : null,
            // Passkeys: sign in with the device's fingerprint, face or screen lock (owner, 2026-11-09)
            'passkeys' => $this->passkeys_shown() ? $this->passkeys_data() : null,
            // Google: link it, unlink it, mark this browser as the person's own device (core/Google)
            'google' => $this->google_shown() ? $this->google_data() : null,
        ]);
    }

    // ------------------------------------------------------------------ the notice board

    /** GET: the Notice board, its first page (Home::notice) */
    public function notice(): void
    {
        $this->open();
        $this->notices_seen();
        echo $this->render('notice', $this->notice_page('', '', 0));
    }

    /**
     * The board is on screen: the person's newest notice is seen (the Notice badge goes to 0), and their other tabs and
     * devices hear of it (core/Badges, a live "badge" event, #31)
     */
    private function notices_seen(): void
    {
        $db = $this->db();
        if (\Radiance\Badges::notices($db, $this->person_id) > 0) {
            \Radiance\Badges::seen_notices($db, $this->person_id);
            \Radiance\Events::emit_with_badges($db, [$this->person_id], 'badge', [], date('Y-m-d H:i:s'));
            // this tab at once (the others through the stream)
            header('HX-Trigger: ' . json_encode(['rpos-badges' => \Radiance\Badges::counts($db, $this->person_id)], JSON_HEX_TAG | JSON_HEX_AMP));
        }
    }

    /** GET: one page of cards for the search (300 ms after typing stops), the category and "Show more" */
    public function notice_list(): void
    {
        $this->open();
        $search = trim(is_string($_GET['search'] ?? null) ? mb_substr($_GET['search'], 0, 255) : '');
        $category = strtoupper(is_string($_GET['category'] ?? null) ? $_GET['category'] : '');
        $offset = is_string($_GET['offset'] ?? null) && ctype_digit($_GET['offset']) ? (int) $_GET['offset'] : 0;
        if ($offset === 0) {
            // the newest cards are on screen again (a search, a filter, a live notice)
            $this->notices_seen();
        }
        echo $this->render('notice_cards', $this->notice_page($search, $category, $offset));
    }

    /** Home::notice_page: the person's notices, 20 from $offset, and how many there are */
    private function notice_page(string $search, string $category, int $offset): array
    {
        if (!in_array($category, Notice_store::CATEGORIES, true)) {
            $category = '';
        }
        $offset = max(0, $offset);
        $db = $this->db();
        $store = new Notice_store($db);
        $notices = $store->board($this->person_id, $search, $category, $offset);
        $total = $store->board_count($this->person_id, $search, $category);
        // inventory, SRP and receiving notices as cards with the item as it is now (#61), read from the stored text
        $ids = [];
        foreach ($notices as $i => $notice) {
            $notices[$i]['rpos_entries'] = Notice_entries::parse((string) $notice['message']);
            $notices[$i]['rpos_receiving'] = Notice_entries::receiving_title((string) $notice['title']);
            foreach ($notices[$i]['rpos_entries']['entries'] ?? [] as $entry) {
                $ids[] = $entry['item_id'];
            }
        }

        // a notice that says where to go: the button in its footer that opens it, or why this person may not (#207); a
        // notice drawn as cards keeps the cards' own links
        $go = Notice_links::buttons($db, $this->person_id, array_values(array_filter($notices, static fn (array $n): bool => $n['rpos_entries'] === null)), Guard::linked());
        foreach ($notices as $i => $notice) {
            $notices[$i]['rpos_go'] = $go[(int) $notice['notice_id']] ?? null;
        }

        return ['notices' => $notices, 'notice_total' => $total, 'notice_offset' => $offset, 'notice_shown' => $offset + count($notices),
            'notice_items' => Notice_entries::items($db, $ids),
            // a card opens the item, a title the receiving, only for the people with that module (as the chat's cards)
            'notice_can' => ['items' => \Radiance\Grants::has_module($db, $this->person_id, 'items'), 'receivings' => \Radiance\Grants::has_module($db, $this->person_id, 'receivings') && !Guard::linked()]];
    }

    // ------------------------------------------------------------------ My Remittance

    /** GET: My Remittance, the signed-in person's figures for today (Home::remittance) */
    public function remittance(): void
    {
        $this->open();
        $today = date('Y-m-d');
        $remittance = new Home_remittance($this->db());
        $person = $this->db()->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $this->person_id]) ?? ['first_name' => '', 'last_name' => ''];
        echo $this->render('remittance', [
            'person' => $person,
            'branches' => $remittance->branches($this->person_id, $today, $today, (int) \Radiance\AppConfig::get('currency_decimals', '2')),
            'sales' => $remittance->sales($this->person_id, $today, $today),
        ]);
    }

    // ------------------------------------------------------------------ plumbing

    /**
     * Every handler: the wording, the signed-in person (modules/guard let only a signed-in one through), POST for a
     * write, and C-102: a person id in the address must be the signed-in one
     */
    private function open(bool $write = false): void
    {
        foreach (['employees', 'notices', 'sales', 'rpos_people', 'rpos_home', 'rpos_passkey', 'rpos_google'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        if ($this->person_id <= 0 || ($segment !== '' && $segment !== (string) $this->person_id)) {
            $this->refuse(\Radiance\Lang::line('rpos_home_mismatch_error'));
        }
    }

    /** 403 with a reason: a toast for HTMX, plain text otherwise */
    private function refuse(string $message): never
    {
        http_response_code(403);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
            header('HX-Reswap: none');
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit;
    }

    /** A language this install has a folder for */
    private static function has_language(string $code): bool
    {
        return preg_match('/^[A-Za-z-]+$/', $code) === 1 && is_dir(dirname(__DIR__, 2) . '/language/' . $code);
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON (a header is read as Latin-1) */
    private function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    private function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}

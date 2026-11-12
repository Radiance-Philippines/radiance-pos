<?php
require_once __DIR__ . '/../table/Table_query.php';
require_once __DIR__ . '/../table/Table_list.php';
require_once __DIR__ . '/../items/Items_list.php';
require_once __DIR__ . '/Report_catalog.php';
require_once __DIR__ . '/Report_filters.php';
require_once __DIR__ . '/Report_format.php';
require_once __DIR__ . '/Report_snapshot.php';
require_once __DIR__ . '/Report_table.php';
require_once __DIR__ . '/Report_export.php';
require_once __DIR__ . '/Report_dashboard.php';
require_once __DIR__ . '/Report_expenses.php';
require_once __DIR__ . '/Report_page.php';
require_once __DIR__ . '/Report_operations_page.php';
require_once __DIR__ . '/bir/Bir_page.php';
require_once __DIR__ . '/bir/Bir_device.php';
require_once dirname(__DIR__) . '/cashups/lib/Wallet_store.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;

/**
 * Reports: the Reports page and every report, drawn from the
 * report engine's answers (core/Reports.php runs bin/rpos-report; the figures are proven by
 * tests/reports-golden).
 *
 *   GET  reports                                   the Reports page by subject (listing.php, #187): each report once,
 *                                                   with its Graph / Table / Detail, by grant
 *   GET  reports/<report>                           opens the report for today (ae31a81, C-044): a redirect to its URL
 *   GET  reports/<report>/<inputs...>               the report: summary_*, graphical_summary_*, detailed_sales,
 *                                                   detailed_receivings, specific_*, inventory_*, summary_dashboards;
 *                                                   the URLs the shops know (Report_filters)
 *   GET  reports/rows?snapshot=&path=&sort=&order=&limit=&offset=   a page of a report's table (HTMX)
 *   GET  reports/export/<json|xml|csv|txt|sql|excel>?...             the table's Export menu
 *   GET  reports/printable?...                     the table to print (and the menu's PDF)
 *   GET  reports/operations_heatmap/<period>/<location>/<measure>[?format=print|csv]
 *                                                   the operations heatmap (#112, Report_operations_page): when the shop
 *                                                   sells by weekday and hour, and the suggested opening and closing time;
 *                                                   its own grant (reports_operations) and the whole shop's sales
 *   GET  reports/bir/<form>?...[&format=print|csv] the BIR forms (#74, modules/reports/bir): the sales summary, the
 *                                                   sales books, the X and Z readings, the 2550Q / 2551Q worksheets,
 *                                                   2307 for suppliers, the inventory list; each form's grant is the
 *                                                   one of the records it reads (Bir_catalog); with BIR machines
 *                                                   (#86) the readings and the E-1 are a machine's (&machine=)
 *   POST reports/close_z                            "Close the day" on a machine's Z-Reading (reports_sales + cashups)
 *   GET  reports/ewallet_services?start=&end=&location=&wallet=[&format=print|csv]
 *                                                   E-wallet services (#212, under Sales while the shop's e-wallets
 *                                                   are on): per day and wallet, the cash-ins and cash-outs, the fees
 *                                                   invoiced, the fund-in fees, the opening and closing balances and
 *                                                   the check; Transactions' grant and the whole shop's sales
 *
 * Grants: the Reports module, then the report's own reports_* grant (Report_catalog::permission); a
 * report's stock location list holds the person's own locations and a URL naming another one is refused. A person
 * without "See the whole shop's sales" (#96, core/Grants::shop_sales) sees only their own sales: the reports of the
 * shop's sales and the BIR forms of them are neither listed nor opened (403, saying why), "My sales" (the employee
 * report, Report_catalog::may_open) and the X-Reading are theirs only, and closing a Z-Reading needs the shop's. The
 * engine runs with 2 threads and its roll-ups (core/Reports.php's defaults). Every failure is a page that says what
 * happened, never a blank one: the engine missing or exec() disabled (Reports::run throws), a report too large for
 * the host's memory, a wrong URL.
 */
class Reports extends Trongate
{
    private Db $db;
    private int $person_id = 0;

    // =========================================================================================================
    // The Reports page and the reports
    // =========================================================================================================

    public function index(): void
    {
        $this->open();
        $grants = $this->grants();
        $shop = Grants::shop_sales($this->db, $this->person_id);
        $line = static fn (string $key): string => ($text = Lang::line($key)) === $key ? '' : $text;
        $groups = Report_catalog::listing($grants, $line, $shop);
        $bir = Bir_catalog::listing($grants, $shop);
        // #96: say why, when their grants would open more of the shop's sales than they see
        $own_only = !$shop && ($groups !== Report_catalog::listing($grants, $line) || $bir !== Bir_catalog::listing($grants));
        Lang::load('rpos_activity');
        // the activity log (#97) beside the BIR forms: BIR's checklist asks for its printed copy; the Settings grant or "super"
        $activity = Grants::has_module($this->db, $this->person_id, 'config') || \Radiance\Support::is($this->db, $this->person_id);
        // #187: by subject, each report once with its views (the same links, the same grants)
        $subjects = Report_catalog::subjects($groups, $bir, $activity, $shop);
        // #212: E-wallet services under Sales, while the shop's e-wallets are on (Transactions' grant, the whole shop's sales)
        if ($this->may_ewallets()) {
            foreach ($subjects as &$tile) {
                if ($tile['subject'] === 'sales') {
                    $tile['rows'][] = ['row' => 'ewallet', 'label' => 'rpos_ewallet_report_title', 'hint' => 'rpos_ewallet_report_hint', 'aliases' => [],
                        'text' => Lang::line('rpos_ewallet_report_title'), 'views' => ['table' => 'ewallet_services']];
                    $tile['slots'] = array_values(array_unique([...$tile['slots'], 'table']));
                }
            }
            unset($tile);
        }
        $this->page('listing', ['title' => Lang::line('module_reports'), 'subjects' => $subjects, 'bento' => Report_catalog::bento($subjects),
            'own_only' => $own_only, 'who' => \Radiance\Refusal::who($this->db, $this->person_id),
            'employees' => Grants::has_module($this->db, $this->person_id, 'employees')]);
    }

    /** @return list<string> the signed-in person's permission ids, in the order the Reports page lists them */
    private function grants(): array
    {
        // a report of a feature the admin has off for the shop (#326, core/Features: Expenses) is no one's while it's off
        return array_values(array_filter(array_map(static fn (array $r): string => (string) $r['permission_id'],
            $this->db->select('SELECT permission_id FROM {grants} WHERE person_id = :person ORDER BY permission_id', ['person' => $this->person_id])),
            static fn (string $permission): bool => \Radiance\Features::permission_on($permission)));
    }

    /**
     * #96: the person whose sales alone a report or BIR form may show: the signed-in one when they may not see the whole
     * shop's sales (core/Grants::shop_sales), else null
     */
    private function own_sales_only(): ?int
    {
        return Grants::shop_sales($this->db, $this->person_id) ? null : $this->person_id;
    }

    /** GET reports/bir/<form>: a BIR form's screen, its print view (&format=print) or its CSV file (&format=csv) */
    public function bir(): void
    {
        $this->open();
        $page = strtolower(explode('?', (string) (SEGMENTS[3] ?? ''))[0]);
        $def = Bir_catalog::page($page);
        if ($def === null) {
            $this->refuse(404, Lang::line('rpos_reports_unknown'));
        }
        if (!Grants::has($this->db, $this->person_id, $def['perm'])) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_reports') . ' (' . $def['perm'] . ')', $this->db, $this->person_id));
        }
        // #96: a form of the shop's sales needs "See the whole shop's sales"; without it only the X-Reading, their own
        if (!Bir_catalog::may_open($page, $this->grants(), $this->own_sales_only() === null)) {
            $this->refuse(403, Lang::line('rpos_reports_own_sales_only'), true);
        }
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }
        $form = $this->bir_page($page, $config, $def);
        try {
            $in = $form->inputs($_GET);
            $format = is_string($_GET['format'] ?? null) ? $_GET['format'] : '';
            if ($format === 'csv') {
                [$file, $bytes] = $form->csv($in);
                \Radiance\Activity::log($this->db, 'report.exported', 'reports', $page, $file); // an extract, logged (#97; RMO 24-2023 IV(5)(c))
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $file . '"');
                header('Cache-Control: no-store');
                echo $bytes;

                return;
            }
            if ($format === 'print') {
                echo $form->print_html($in);

                return;
            }
            $this->page_html($form->html($in), $form->title($in));
        } catch (Bir_refusal $e) {
            $this->refuse($e->status, $e->getMessage());
        }
    }

    /** A BIR form for this person: the shop, who they are, what they may see, the shop's BIR machines and this device's */
    private function bir_page(string $page, array $config, array $def): Bir_page
    {
        $build = is_file(APPPATH . 'public/build.txt') ? trim((string) strtok((string) file_get_contents(APPPATH . 'public/build.txt', false, null, 0, 200), "\n")) : '';
        $device = Bir_device::machine($this->db);

        return new Bir_page($page, $this->db, $config, [
            'now' => date('Y-m-d H:i:s'),
            'user' => (string) $this->db->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $this->person_id]),
            'software' => rpos_product() . ' ' . RPOS_VERSION . ($build !== '' ? ' (release ' . $build . ')' : ''),
            'receivings' => Grants::has($this->db, $this->person_id, 'reports_receivings'),
            'settings' => Grants::has_module($this->db, $this->person_id, 'config'),
            'cashups' => Grants::has_module($this->db, $this->person_id, 'cashups'),
            'linked' => Guard::linked(),
            'locations' => $def['locations'] !== null ? $this->person_locations($def['locations']) : [],
            'machines' => (new Bir_machines($this->db))->all(true),
            'device' => $device !== null ? (int) $device['machine_id'] : null,
            // closing the day is the shop's Z-Reading: with the cash-up grant and the shop's sales (#96)
            'can_close' => Grants::has($this->db, $this->person_id, 'cashups') && $this->own_sales_only() === null,
            // #96: the X-Reading of this cashier only, for a person who may not see the whole shop's sales
            'employee' => $this->own_sales_only(),
        ]);
    }

    /**
     * POST reports/close_z (machine, z): "Close the day" on a BIR machine's Z-Reading (#86). It needs the Z-Reading's
     * own grant (reports_sales) and the cash-up's ("cashups"): closing the day's reading is the BIR side of the shop's
     * day close, given to whoever may count the drawer. Then back to the closed Z (HTMX: HX-Redirect).
     */
    public function close_z(): void
    {
        $this->open();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        $def = (array) Bir_catalog::page('z_reading');
        foreach (['reports_sales', 'cashups'] as $grant) {
            if (!Grants::has($this->db, $this->person_id, $grant)) {
                $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_reports') . ' (' . $grant . ')', $this->db, $this->person_id));
            }
        }
        // the Z-Reading is the shop's day (#96): closing it needs "See the whole shop's sales" too
        if ($this->own_sales_only() !== null) {
            $this->refuse(403, Lang::line('rpos_reports_own_sales_only'), true);
        }
        $config = [];
        foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $config[(string) $row['key']] = (string) $row['value'];
        }
        $machine = is_string($_POST['machine'] ?? null) && ctype_digit($_POST['machine']) ? (int) $_POST['machine'] : 0;
        $z = is_string($_POST['z'] ?? null) && ctype_digit($_POST['z']) ? (int) $_POST['z'] : 0;
        try {
            $id = $this->bir_page('z_reading', $config, $def)->close_z($machine, $z, $this->person_id);
        } catch (Bir_refusal $e) {
            $this->refuse($e->status, $e->getMessage());
        }
        $url = rpos_url('reports/bir/z_reading?' . http_build_query(['machine' => $machine, 'z' => $id]));
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    /**
     * The stock locations a BIR form (or the operations heatmap) offers this person: their own
     * (Stock_location::get_allowed_locations($module)), an archived one too, named "(archived)" (#123: its records stay)
     */
    private function person_locations(string $module): array
    {
        Lang::load('rpos_reports');

        return Report_page::person_locations($this->db, $this->person_id, $module);
    }

    /** E-wallet services (#212): the shop's e-wallets on, Transactions' grant (reports_sales), the whole shop's sales */
    private function may_ewallets(): bool
    {
        Lang::load('rpos_ewallet');

        return \Radiance\Wallets::on($this->db) && Grants::has($this->db, $this->person_id, 'reports_sales') && Grants::shop_sales($this->db, $this->person_id);
    }

    /**
     * GET reports/ewallet_services (#212; docs/study-212 screen 6): per day and wallet, newest first, the cash-ins and
     * cash-outs (how many, how much), the fees invoiced (in every sales report too, as items of "E-wallet services"),
     * the fund-in fees of top-ups from a drawer (here only), the day's first and last balance from the app and its
     * closing checks; tiles of the totals; filters: the dates (the last 7 days at first), the branch, the wallet;
     * &format=print the paper, &format=csv the file
     */
    public function ewallet_services(): void
    {
        $this->open();
        if (!\Radiance\Wallets::on($this->db)) {
            Lang::load('rpos_ewallet');
            $this->refuse(409, Lang::line('rpos_ewallet_off'), true);
        }
        if (!$this->may_ewallets()) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('rpos_ewallet_report_title'), $this->db, $this->person_id), true);
        }
        Lang::load('rpos_cashups');
        $store = new Wallet_store($this->db);
        $day = static function (mixed $value, string $default): string {
            return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : $default;
        };
        $end = $day($_GET['end'] ?? null, date('Y-m-d'));
        $start = $day($_GET['start'] ?? null, date('Y-m-d', strtotime($end . ' -6 days') ?: time()));
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }
        $locations = $this->person_locations('sales');
        $location = isset($_GET['location']) && ctype_digit((string) $_GET['location']) && isset($locations[(int) $_GET['location']]) ? (int) $_GET['location'] : null;
        $wallets = $store->wallets($location, true);
        $chosen = isset($_GET['wallet']) && ctype_digit((string) $_GET['wallet']) ? (int) $_GET['wallet'] : null;
        $ids = [];
        foreach ($wallets as $w) {
            if ($chosen === null || (int) $w['wallet_id'] === $chosen) {
                $ids[] = (int) $w['wallet_id'];
            }
        }
        $rows = $store->days($ids, $start, $end);
        $names = array_column($wallets, 'name', 'wallet_id');
        $totals = ['fees' => 0, 'services' => 0, 'cash_in' => 0, 'cash_in_n' => 0, 'cash_out' => 0, 'cash_out_n' => 0, 'fund_in' => 0, 'counts' => 0, 'counts_off' => 0];
        foreach ($rows as $r) {
            $totals['fees'] += $r['fees'];
            $totals['services'] += $r['cash_in_n'] + $r['cash_out_n'];
            foreach (['cash_in', 'cash_in_n', 'cash_out', 'cash_out_n', 'fund_in', 'counts', 'counts_off'] as $k) {
                $totals[$k] += $r[$k];
            }
        }
        $money = static fn (int $c): string => \Radiance\Money::format($c);
        $format = is_string($_GET['format'] ?? null) ? $_GET['format'] : '';
        if ($format === 'csv') {
            $out = fopen('php://temp', 'r+');
            fputcsv($out, ['Day', 'Wallet', 'Cash-in (count)', 'Cash-in', 'Cash-out (count)', 'Cash-out', 'Fees', 'Fund-in fees', 'Opening', 'Closing (app)', 'Check'], ',', '"', '');
            foreach ($rows as $r) {
                fputcsv($out, [$r['day'], (string) ($names[$r['wallet_id']] ?? $r['wallet_id']), $r['cash_in_n'], \Radiance\Money::to_decimal($r['cash_in']), $r['cash_out_n'], \Radiance\Money::to_decimal($r['cash_out']),
                    \Radiance\Money::to_decimal($r['fees']), \Radiance\Money::to_decimal($r['fund_in']), $r['opening'] === null ? '' : \Radiance\Money::to_decimal($r['opening']),
                    $r['closing'] === null ? '' : \Radiance\Money::to_decimal($r['closing']), $r['counts'] === 0 ? '' : ($r['off'] === 0 ? 'BALANCED' : ($r['off'] < 0 ? 'SHORT ' : 'OVER ') . \Radiance\Money::to_decimal(abs($r['off'])))], ',', '"', '');
            }
            rewind($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="ewallet-services-' . $start . '-' . $end . '.csv"');
            header('Cache-Control: no-store');
            echo stream_get_contents($out);

            return;
        }
        $data = ['title' => Lang::line('rpos_ewallet_report_title'), 'rows' => $rows, 'totals' => $totals, 'names' => $names, 'wallets' => $wallets, 'locations' => $locations,
            'start' => $start, 'end' => $end, 'location' => $location, 'wallet' => $chosen, 'money' => $money, 'print' => $format === 'print',
            'day' => static fn (string $d): string => date(AppConfig::get('dateformat', 'm/d/Y'), strtotime($d) ?: 0)];
        if ($format === 'print') {
            $this->templates->radiance(['title' => $data['title'], 'view_module' => 'reports', 'view_file' => 'ewallet'] + $data);

            return;
        }
        $this->page('ewallet', $data);
    }

    /**
     * GET reports/operations_heatmap/<period>/<location>/<measure> (#112): the Reports module, its own grant
     * (reports_operations, Employees > Permissions > Reports) and "See the whole shop's sales" (#96: it is the whole
     * shop's trade); a bare link opens the default (the last 90 days, every location, transactions). &format=print the
     * paper, &format=csv the file.
     */
    public function operations_heatmap(): void
    {
        $this->open();
        if (!Grants::has($this->db, $this->person_id, Report_catalog::OPERATIONS_PERMISSION)) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_reports') . ' (' . Report_catalog::OPERATIONS_PERMISSION . ')', $this->db, $this->person_id));
        }
        if ($this->own_sales_only() !== null) {
            $this->refuse(403, Lang::line('rpos_reports_own_sales_only'), true);
        }
        $segments = [];
        foreach (array_slice(SEGMENTS, 3) as $segment) {
            $segments[] = explode('?', (string) $segment)[0];
        }
        if ($segments === []) {
            redirect(BASE_URL . Report_operations_page::path(Report_operations_page::defaults()));
            exit;
        }
        $page = new Report_operations_page($this->db, [
            'locations' => $this->person_locations('sales'),
            'decimals' => (int) AppConfig::get('currency_decimals', '2'),
        ]);
        try {
            $values = $page->values($segments);
            $format = is_string($_GET['format'] ?? null) ? $_GET['format'] : '';
            if ($format === 'csv') {
                [$file, $bytes] = $page->csv($values);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $file . '"');
                header('Cache-Control: no-store');
                echo $bytes;

                return;
            }
            if ($format === 'print') {
                echo $page->print_html($values);

                return;
            }
            $html = $page->html($values);
        } catch (Report_refusal $e) {
            $this->refuse($e->status, $e->getMessage());
        } catch (\RuntimeException | \PDOException $e) {
            error_log('radiance-pos reports operations_heatmap: ' . $e->getMessage());
            $this->refuse(503, Lang::line('rpos_reports_failed') . ' ' . Lang::line('rpos_reports_ops_failed'));
        }
        $this->page_html($html, Lang::line('module_reports'));
    }

    public function summary_sales(): void { $this->report('summary_sales'); }
    public function summary_categories(): void { $this->report('summary_categories'); }
    public function summary_expenses_categories(): void { $this->report('summary_expenses_categories'); }
    public function summary_customers(): void { $this->report('summary_customers'); }
    public function summary_suppliers(): void { $this->report('summary_suppliers'); }
    public function summary_items(): void { $this->report('summary_items'); }
    public function summary_employees(): void { $this->report('summary_employees'); }
    public function summary_taxes(): void { $this->report('summary_taxes'); }
    public function summary_sales_taxes(): void { $this->report('summary_sales_taxes'); }
    public function summary_discounts(): void { $this->report('summary_discounts'); }
    public function summary_payments(): void { $this->report('summary_payments'); }
    public function summary_dashboards(): void { $this->report('summary_dashboards'); }
    public function graphical_summary_sales(): void { $this->report('graphical_summary_sales'); }
    public function graphical_summary_categories(): void { $this->report('graphical_summary_categories'); }
    public function graphical_summary_expenses_categories(): void { $this->report('graphical_summary_expenses_categories'); }
    public function graphical_summary_customers(): void { $this->report('graphical_summary_customers'); }
    public function graphical_summary_suppliers(): void { $this->report('graphical_summary_suppliers'); }
    public function graphical_summary_items(): void { $this->report('graphical_summary_items'); }
    public function graphical_summary_employees(): void { $this->report('graphical_summary_employees'); }
    public function graphical_summary_taxes(): void { $this->report('graphical_summary_taxes'); }
    public function graphical_summary_sales_taxes(): void { $this->report('graphical_summary_sales_taxes'); }
    public function graphical_summary_discounts(): void { $this->report('graphical_summary_discounts'); }
    public function graphical_summary_payments(): void { $this->report('graphical_summary_payments'); }
    public function specific_customer(): void { $this->report('specific_customer'); }
    public function specific_employee(): void { $this->report('specific_employee'); }
    public function specific_discount(): void { $this->report('specific_discount'); }
    public function specific_supplier(): void { $this->report('specific_supplier'); }
    public function detailed_sales(): void { $this->report('detailed_sales'); }
    public function detailed_receivings(): void { $this->report('detailed_receivings'); }
    public function inventory_low(): void { $this->report('inventory_low'); }
    public function inventory_summary(): void { $this->report('inventory_summary'); }
    public function inventory_rating(): void { $this->report('inventory_rating'); }

    /** GET reports/rows: one page of a report's table, from the snapshot its page made (again from the engine when it is gone) */
    public function rows(): void
    {
        $this->open();
        $request = $this->request_report((string) ($_GET['path'] ?? ''));
        if ($request === null) {
            $this->htmx_refusal(Lang::line('rpos_reports_bad_input'));
        }
        $page = $this->reports_page($request['report']);
        $refresh = !empty($_GET['refresh']);
        $snapshot = $refresh ? null : $page->load_snapshot($_GET['snapshot'] ?? null);
        $fresh = false;
        if ($snapshot === null) {
            try {
                $snapshot = $page->snapshot_for($request['segments']);
            } catch (Report_refusal $e) {
                $this->htmx_refusal($e->getMessage());
            }
            $fresh = true;
        }
        echo $page->rows_html($snapshot, $_GET, $fresh);
    }

    /** GET reports/export/<type>: every row of the report as a file (Report_export) */
    public function export(): void
    {
        $this->open();
        $type = strtolower(explode('?', (string) (SEGMENTS[3] ?? ''))[0]);
        $request = $this->request_report((string) ($_GET['path'] ?? ''));
        if ($request === null || !isset(Report_export::TYPES[$type]) || $type === 'pdf') {
            $this->refuse(400, Lang::line('rpos_reports_bad_input'));
        }
        $page = $this->reports_page($request['report']);
        try {
            $snapshot = $page->load_snapshot($_GET['snapshot'] ?? null) ?? $page->snapshot_for($request['segments']);
        } catch (Report_refusal $e) {
            $this->refuse($e->status, $e->getMessage());
        }
        [$titles, $rows, $no_rows] = $page->export_rows($snapshot, $_GET);
        [$content_type, $file] = Report_export::headers($type, Report_export::FILE_NAME);
        header('Content-Type: ' . $content_type);
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        Report_export::write($out, $type, $titles, $rows, 'Table', $no_rows);
        fclose($out);
    }

    /** GET reports/printable: the whole table, ready to print (the Print button and the Export menu's PDF) */
    public function printable(): void
    {
        $this->open();
        $request = $this->request_report((string) ($_GET['path'] ?? ''));
        if ($request === null) {
            $this->refuse(400, Lang::line('rpos_reports_bad_input'));
        }
        $page = $this->reports_page($request['report']);
        try {
            $snapshot = $page->load_snapshot($_GET['snapshot'] ?? null) ?? $page->snapshot_for($request['segments']);
        } catch (Report_refusal $e) {
            $this->refuse($e->status, $e->getMessage());
        }
        echo $page->printable_html($snapshot, $_GET);
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /** A report's page: its grant, its inputs (a bare link opens it for today), the engine, the page */
    private function report(string $report): void
    {
        $this->open();
        $page = $this->reports_page($report);
        $segments = [];
        foreach (array_slice(SEGMENTS, 3) as $segment) {
            $segments[] = explode('?', (string) $segment)[0];
        }
        $kind = (string) Report_catalog::get($report)['kind'];
        // _open_report(): a bare link goes to the report with its defaults
        if ($kind !== '' && $segments === []) {
            redirect(BASE_URL . $page->default_path());
            exit;
        }
        $this->page_html($page->html($segments), $page->title_for_layout());
    }

    private function reports_page(string $report): Report_page
    {
        $permission = Report_catalog::permission($report);
        if ($permission === null) {
            $this->refuse(404, Lang::line('rpos_reports_unknown'));
        }
        $own = $this->own_sales_only();
        if (!Report_catalog::may_open($report, $this->grants(), $own === null)) {
            // #96: a report of the shop's sales, for a person who sees only their own
            if ($own !== null && Report_catalog::sales_scope($report) === 'shop' && Grants::has($this->db, $this->person_id, $permission)) {
                $this->refuse(403, Lang::line('rpos_reports_own_sales_only'), true);
            }
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_reports') . ' (' . $permission . ')', $this->db, $this->person_id));
        }

        return new Report_page($report, $this->db, $this->person_id, [], $own);
    }

    /**
     * The report a rows / export / print request is for: its path as the page's URL ("reports/<report>/<inputs...>")
     * @return array{report: string, segments: list<string>}|null
     */
    private function request_report(string $path): ?array
    {
        $parts = explode('/', trim($path, '/'));
        if (count($parts) < 2 || $parts[0] !== 'reports' || Report_catalog::get($parts[1]) === null) {
            return null;
        }

        return ['report' => $parts[1], 'segments' => array_slice($parts, 2)];
    }

    /** The Reports module grant and the wording; the menu group stays as it was (only Home and Office set it) */
    private function open(): void
    {
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['reports', 'sales', 'receivings', 'common', 'bootstrap_tables', 'datepicker', 'rpos_table', 'radiance', 'error', 'rpos_reports', 'rpos_config', 'rpos_bir', 'module'] as $file) {
            Lang::load($file);
        }
        if (!Grants::has_module($this->db, $this->person_id, 'reports')) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_reports'), $this->db, $this->person_id));
        }
    }

    private function page(string $view, array $data): void
    {
        $this->templates->radiance(['title' => $data['title'] ?? Lang::line('module_reports'), 'view_module' => 'reports', 'view_file' => $view] + $data);
    }

    private function page_html(string $html, string $title): void
    {
        $this->templates->radiance(['title' => $title, 'view_module' => 'reports', 'view_file' => 'shell', 'html' => $html]);
    }

    /** $back: the way back to the Reports page (#96: a person who sees only their own sales has theirs there) */
    private function refuse(int $code, string $message, bool $back = false): never
    {
        http_response_code($code);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            $this->htmx_refusal($message);
        }
        $this->page('refused', ['title' => Lang::line('module_reports'), 'message' => $message, 'back' => $back]);
        exit;
    }

    private function htmx_refusal(string $message): never
    {
        header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'danger', 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP));
        header('HX-Reswap: none');
        exit;
    }
}

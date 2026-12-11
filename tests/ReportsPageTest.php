<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_page.php with the real engine (bin/rpos-report) on a tiny shop file made from
 * migrations/0001_schema.sql: the page drawn for a report (title, dates, inputs with the person's own
 * locations, the table newest first, the totals with After tax under Profit, a detailed report's lines and edit
 * links, the chart's data), the URLs a bare link opens, what a wrong URL or a missing engine shows, a big answer
 * that runs PHP out of memory. Skips without the engine or pdo_sqlite (as tests/ReportsBridgeTest.php).
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/items/Items_list.php';
require_once __DIR__ . '/../modules/reports/Report_catalog.php';
require_once __DIR__ . '/../modules/reports/Report_filters.php';
require_once __DIR__ . '/../modules/reports/Report_format.php';
require_once __DIR__ . '/../modules/reports/Report_snapshot.php';
require_once __DIR__ . '/../modules/reports/Report_table.php';
require_once __DIR__ . '/../modules/reports/Report_export.php';
require_once __DIR__ . '/../modules/reports/Report_dashboard.php';
require_once __DIR__ . '/../modules/reports/Report_page.php';

/** The shop file as modules/db's Db reads it ({table} names, no prefix in a shop file) */
final class Reports_page_test_db
{
    public function __construct(private PDO $pdo)
    {
    }

    /** as modules/db Db: the connection (core/Support keeps super's id per connection, #124) */
    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare((string) preg_replace('/\{([a-z0-9_]+)\}/', '"$1"', $sql));
        $statement->execute($params);

        return $statement;
    }

    public function select(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function row(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }
}

final class ReportsPageTest extends TestCase
{
    private static ?string $dir = null;
    private static string $file = '';
    private static ?PDO $pdo = null;

    private static function engine(): ?string
    {
        $root = dirname(__DIR__);
        foreach (array_filter([getenv('RPOS_REPORT_BIN') ?: null, $root . '/bin/rpos-report', $root . '/reports/target/release/rpos-report']) as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }

        return null;
    }

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite') || self::engine() === null) {
            return;
        }
        self::$dir = sys_get_temp_dir() . '/rpos-report-page-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        self::$file = self::$dir . '/pos.sqlite';
        $pdo = new PDO('sqlite:' . self::$file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        foreach (self::config() as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $person = $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments)
            VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '')");
        foreach ([[1, 'Ana', 'Cashier'], [2, 'Ben', 'Buyer'], [3, 'Carla', 'Clerk'], [4, 'Dan', 'Supplier']] as $p) {
            $person->execute($p);
        }
        $pdo->exec("INSERT INTO employees (username, password, person_id) VALUES ('ana', '-', 1), ('carla', '-', 3)");
        $pdo->exec("INSERT INTO customers (person_id, employee_id, company_name) VALUES (2, 1, 'Buyer Co')");
        $pdo->exec("INSERT INTO suppliers (person_id, company_name, agency_name, category) VALUES (4, 'Dan Trading', '', 0)");
        $pdo->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'stock', 0), (2, 'Annex', 0), (3, 'Closed', 1)");
        $pdo->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports'), ('module_sales', 'module_sales_desc', 70, 'sales')");
        $pdo->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('reports', 'reports', NULL), ('reports_sales', 'reports', NULL), ('reports_items', 'reports', NULL),
            ('reports_inventory', 'reports', NULL), ('sales', 'sales', NULL), ('sales_stock', 'sales', 1), ('sales_Annex', 'sales', 2), ('items', 'items', NULL), ('items_stock', 'items', 1)");
        // Ana: everything; Carla: the sales reports of the first location only
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('reports', 1, 'home'), ('reports_sales', 1, '--'), ('reports_items', 1, '--'), ('reports_inventory', 1, '--'),
            ('sales', 1, 'home'), ('sales_stock', 1, '--'), ('sales_Annex', 1, '--'), ('items', 1, 'home'), ('items_stock', 1, '--'),
            ('reports', 3, 'home'), ('reports_items', 3, '--'), ('sales', 3, 'home'), ('sales_stock', 3, '--')");
        $pdo->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, supplier_id)
            VALUES (1, 'Paracetamol', 'MED', '', 8000, 11200, 0, 0, 4), (2, 'Vitamin C', 'SUPP', '', 500, 750, 0, 0, NULL)");
        $pdo->exec("INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 5000), (2, 1, -2000), (1, 2, 1000)");
        $pdo->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, sale_status, sale_type)
            VALUES (1, '2025-03-01 10:00:00', NULL, 1, '', 0, 0), (2, '2025-03-01 15:30:00', 2, 1, 'promo', 0, 0), (3, '2025-03-02 09:00:00', NULL, 1, '', 0, 0)");
        $pdo->exec("INSERT INTO sales_items (sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location)
            VALUES (1, 1, 1, 2000, 8000, 11200, 0, 0, 1), (2, 2, 1, 3000, 500, 750, 1000, 0, 1), (3, 1, 1, 1000, 8000, 11200, 0, 0, 2)");
        $pdo->exec("INSERT INTO sales_items_taxes (sale_id, item_id, line, name, percent, tax_type, item_tax_amount)
            VALUES (1, 1, 1, 'VAT', 120000, 0, 240000), (2, 2, 1, 'VAT', 120000, 0, 21696), (3, 1, 1, 'VAT', 120000, 0, 120000)");
        $pdo->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, payment_time)
            VALUES (1, 'Cash', 22400, 0, 0, '2025-03-01 10:00:00'), (2, 'GCash', 2025, 0, 0, '2025-03-01 15:30:00'), (3, 'Cash', 11200, 0, 0, '2025-03-02 09:00:00')");
        self::$pdo = $pdo;
    }

    public static function tearDownAfterClass(): void
    {
        self::$pdo = null;
        if (self::$dir !== null) {
            foreach (array_merge(glob(self::$dir . '/*') ?: [], glob(self::$dir . '/snapshots/*') ?: []) as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir(self::$dir . '/snapshots');
            @rmdir(self::$dir);
        }
    }

    private static function config(): array
    {
        return ['currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'tax_included' => '0', 'currency_symbol' => '₱',
            'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'date_or_time_format' => '', 'multi_pack_enabled' => '0',
            'lines_per_page' => '25', 'financial_year' => '1', 'default_sales_discount_type' => '0', 'invoice_enable' => '0', 'customer_reward_enable' => '0'];
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            $this->markTestSkipped('no report engine or no pdo_sqlite');
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        \Radiance\AppConfig::set_all(self::config());
        \Radiance\Lang::use('en-US');
        foreach (['reports', 'sales', 'receivings', 'common', 'bootstrap_tables', 'datepicker', 'rpos_table', 'radiance', 'error', 'rpos_reports', 'module'] as $file) {
            \Radiance\Lang::load($file);
        }
        $_GET = [];
        // the page logs an engine failure for the host's error log; not into the test output
        $this->error_log = (string) ini_get('error_log');
        ini_set('error_log', self::$dir . '/php-errors.log');
    }

    private string $error_log = '';

    protected function tearDown(): void
    {
        ini_set('error_log', $this->error_log);
    }

    private function page(string $report, int $person = 1, array $engine = [], ?int $own = null): Report_page
    {
        return new Report_page($report, new Reports_page_test_db(self::$pdo), $person, $engine + [
            'db' => self::$file, 'binary' => self::engine(), 'snapshots' => self::$dir . '/snapshots', 'now' => '2025-03-02 18:00:00',
        ], $own);
    }

    public function testWhoSeesOnlyTheirOwnSalesHasOnlyTheirOwnReport(): void
    {
        // #96: Ana rang every sale; Carla (3) sees only her own sales
        $mine = $this->page('specific_employee', 3, [], 3);
        $this->assertSame(['3' => 'Carla Clerk'], $mine->options()['entity'], 'the employee list holds only her');
        $this->assertSame('reports/specific_employee/2025-03-02/2025-03-02/3/complete/0', $mine->default_path());
        $html = $mine->html(['2025-03-01', '2025-03-02', '3', 'complete', '0']);
        $this->assertStringContainsString('Carla Clerk Report', $html);
        $this->assertStringNotContainsString('₱224.00', $html, 'none of Ana\'s sales');
        $this->assertStringNotContainsString('data-uniqueid="1"', $html);
        // Ana's sales by address: refused, with the reason, not her figures
        $ana = $mine->html(['2025-03-01', '2025-03-02', '1', 'complete', '0']);
        $this->assertSame(403, http_response_code());
        $this->assertStringContainsString('You see only the sales you rang up yourself.', $ana);
        $this->assertStringNotContainsString('₱224.00', $ana);
        $this->assertStringNotContainsString('data-uniqueid="1"', $ana);
        foreach (['summary_sales' => ['2025-03-01', '2025-03-02', 'complete', 'all', '0'], 'detailed_sales' => ['2025-03-01', '2025-03-02', 'complete', 'all', '0'],
            'graphical_summary_items' => ['2025-03-01', '2025-03-02', 'complete', 'all', '0'], 'specific_customer' => ['2025-03-01', '2025-03-02', '2', 'complete', 'all']] as $report => $segments) {
            http_response_code(200);
            $shop = $this->page($report, 3, [], 3)->html($segments);
            $this->assertSame(403, http_response_code(), $report);
            $this->assertStringContainsString('You see only the sales you rang up yourself.', $shop, $report);
            $this->assertStringNotContainsString('radiance-stat-value">₱', $shop, $report);
        }
        http_response_code(200);
        // the rows, export and print requests go through snapshot_for: refused the same way
        try {
            $mine->snapshot_for(['2025-03-01', '2025-03-02', '1', 'complete', '0']);
            $this->fail('another employee\'s sales');
        } catch (Report_refusal $e) {
            $this->assertSame(403, $e->status);
        }
        // a snapshot of Ana's sales she made before the release is not read any more
        $before = $this->page('specific_employee', 3)->snapshot_for(['2025-03-01', '2025-03-02', '1', 'complete', '0']);
        $this->assertNotNull($this->page('specific_employee', 3)->load_snapshot($before['_token']));
        $this->assertNull($mine->load_snapshot($before['_token']));
        $own = $mine->snapshot_for(['2025-03-01', '2025-03-02', '3', 'complete', '0']);
        $this->assertNotNull($mine->load_snapshot($own['_token']));
        // who sees the shop's sales: any employee, as before
        $all = $this->page('specific_employee', 1);
        $this->assertSame([1, 3], array_keys($all->options()['entity']));
        $this->assertStringContainsString('₱224.00', $all->html(['2025-03-01', '2025-03-02', '1', 'complete', '0']));
        // not about sales: unchanged for her (Item ratings, low stock)
        $this->assertStringContainsString('Items running low', $this->page('inventory_low', 3, [], 3)->html([]));
    }

    public function testABareLinkOpensTodayInTheReportUrl(): void
    {
        $this->assertSame('reports/summary_sales/2025-03-02/2025-03-02/complete/all/0', $this->page('summary_sales')->default_path());
        $this->assertSame('reports/summary_payments/2025-03-02/2025-03-02/0/all/0', $this->page('summary_payments')->default_path());
        $this->assertSame('reports/inventory_summary/all/all', $this->page('inventory_summary')->default_path());
        $this->assertSame('reports/specific_customer/2025-03-02/2025-03-02/2/complete/all', $this->page('specific_customer')->default_path(), 'the first customer');
        $this->assertSame('reports/specific_supplier/2025-03-02/2025-03-02/4/complete/0', $this->page('specific_supplier')->default_path());
    }

    public function testSummaryPage(): void
    {
        $html = $this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('<div id="page_title" class="phone:tw-px-[15px] phone:tw-leading-tight">Transactions by day</div>', $html);
        // #88: the way back to the Reports page, right above the title (on its line, #187: the report's other views), not on paper
        $this->assertMatchesRegularExpression('#<p class="rpos-report-back print_hide[^"]*"><a href="[^"]*/reports"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> Reports</a></p><div class="rpos-report-titlebar"><div id="page_title"#', $html);
        $this->assertStringContainsString('>03/01/2025 - 03/02/2025</div>', $html);
        // the inputs: the date range, the sale types, the person's two locations, All first then reversed
        $this->assertStringContainsString('<label for="daterangepicker">Days</label>', $html);
        $this->assertStringContainsString('value="03/01/2025 - 03/02/2025"', $html);
        $this->assertMatchesRegularExpression('#<select name="location" id="report_filter_location"[^>]*><option value="all" selected="selected">All</option><option value="2">Annex</option><option value="1">stock</option></select>#', $html);
        $this->assertStringContainsString('data-base="http://shop.test/demo/reports/summary_sales"', $html);
        // newest day first
        $this->assertMatchesRegularExpression('#<tr data-index="0">\s*<td class="" data-col="sale_date" data-label="Date">03/02/2025</td>#', $html);
        $this->assertStringContainsString('<span class="radiance-stat-label">Profit</span>', $html);
        $this->assertMatchesRegularExpression('#<span class="radiance-stat-label">Profit</span><span class="radiance-stat-value">₱[0-9.,]+</span><span class="radiance-stat-sub">After tax ₱[0-9.,]+</span>#', $html);
        $this->assertStringNotContainsString('Profit After Tax', $html, 'After tax is the line under Profit, not a total of its own');
        $this->assertStringContainsString('rpos-reports.js', $html);
        $this->assertStringNotContainsString('chartist', $html);
    }

    public function testTheGraphTableDetailToggle(): void
    {
        // #187: beside the title, the report's other views, with the same dates, branch and kind of sale; this one marked
        $html = $this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'sales', '2', '0']);
        preg_match('#<nav class="rpos-rx-views print_hide" aria-label="See this report as">(.*?)</nav>#', $html, $m);
        $this->assertNotEmpty($m, 'the toggle');
        preg_match_all('#<span>([^<]+)</span>#', $m[1], $words);
        $this->assertSame(['Graph', 'Table', 'Detail'], $words[1]);
        $this->assertStringContainsString('<a class="rpos-rx-view" href="' . rpos_url('reports/graphical_summary_sales/2025-03-01/2025-03-02/sales/2/0') . '">', $m[1]);
        $this->assertStringContainsString('<span class="rpos-rx-view is-on" aria-current="page"><span class="glyphicon glyphicon-th rpos-icon" aria-hidden="true"></span><span>Table</span></span>', $m[1]);
        $this->assertStringContainsString('href="' . rpos_url('reports/detailed_sales/2025-03-01/2025-03-02/sales/2/0') . '"', $m[1]);
        $this->assertLessThan(strpos($html, 'id="page_subtitle"'), strpos($html, 'rpos-rx-views'), 'on the title\'s line');
        // the chart's toggle back to the table; a failed report keeps it (the way to another view)
        $chart = $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('<a class="rpos-rx-view" href="' . rpos_url('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0') . '">', $chart);
        $this->assertStringContainsString('<span class="rpos-rx-view is-on" aria-current="page"><span class="glyphicon glyphicon-chart-column', $chart);
        $this->assertStringContainsString('rpos-rx-views', $this->page('detailed_sales')->html(['2025-02-30', '2025-03-02', 'complete', 'all', '0']));
        http_response_code(200);
        // one view, or only one this person opens: no toggle (Carla: Items' graph and table, no Transactions)
        $this->assertStringNotContainsString('rpos-rx-views', $this->page('inventory_low')->html([]));
        $this->assertStringContainsString('reports/summary_items/2025-03-01/2025-03-02/complete/all/0', $this->page('graphical_summary_items', 3)->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']));
        $this->assertStringNotContainsString('rpos-rx-views', $this->page('specific_employee', 3, [], 3)->html(['2025-03-01', '2025-03-02', '3', 'complete', '0']), '#96: My sales alone');
        // what only the other view has takes its own default: a Detail's first customer, a graph's kind of sale
        $values = ['start' => '2025-03-01', 'end' => '2025-03-02', 'type' => 'sales', 'location' => '1', 'discount_type' => '0', 'entity' => '0', 'payment_type' => 'all', 'item_count' => 'all'];
        $this->assertSame('reports/specific_customer/2025-03-01/2025-03-02/2/sales/all', $this->page('summary_customers')->view_path('specific_customer', $values));
        $this->assertSame('reports/summary_customers/2025-03-01/2025-03-02/sales/all/0', $this->page('specific_customer')->view_path('summary_customers', ['entity' => '2'] + $values),
            'the customer list has no branch: All');
        $this->assertSame('reports/graphical_summary_payments/2025-03-01/2025-03-02/complete/all/0', $this->page('summary_payments')->view_path('graphical_summary_payments', ['type' => '0'] + $values),
            'Payments\' table shows the dates only');
    }

    public function testDetailedSalesWithLinesAndEditLinks(): void
    {
        $page = $this->page('detailed_sales');
        $html = $page->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('Every transaction in detail', $html);
        $this->assertStringContainsString('data-rpos-report-detail', $html);
        $this->assertMatchesRegularExpression('#<tr data-index="0" data-uniqueid="3" data-has-detail-view="true">#', $html, 'newest sale first');
        $this->assertStringContainsString('<td data-sort="1">1 [Annex]</td>', $html, 'two locations: the line\'s location after its quantity');
        $this->assertStringContainsString('href="http://shop.test/demo/sales/edit/3" class="modal-dlg print_hide" title="Save" data-rpos-dialog', $html);
        $this->assertStringContainsString('data-btn-submit="Save" data-btn-delete="Delete"', $html);
        $this->assertStringContainsString('<input type="checkbox" data-field="comment" data-rpos-local="1"', $html);
        $this->assertStringContainsString('all[list][f] = false', $html, 'Comments hidden until the person shows them');
        $this->assertStringContainsString('rpos-sales-manage.js', $html, 'the Update dialog\'s own script');
        // the snapshot serves the next pages and the exports
        preg_match('/name="snapshot" value="([a-f0-9]{32})"/', $html, $m);
        $snapshot = $page->load_snapshot($m[1]);
        $this->assertNotNull($snapshot);
        $this->assertNull($this->page('detailed_sales', 3)->load_snapshot($m[1]), 'another person cannot read it');
        $this->assertNull($this->page('summary_sales')->load_snapshot($m[1]), 'nor another report');
        [$titles, $rows] = $page->export_rows($snapshot, ['columns' => 'id,total,comment', 'sort' => 'total', 'order' => 'asc', 'sorts' => 'sale_time:desc']);
        $this->assertSame(['Trans. no.', 'Total', 'Remarks'], $titles);
        $this->assertSame([['2', '₱20.25', 'promo'], ['3', '₱112.00', ''], ['1', '₱224.00', '']], iterator_to_array($rows, false));
        $rows_html = $page->rows_html($snapshot, ['offset' => '0', 'sort' => 'total', 'order' => 'desc'], true);
        $this->assertStringContainsString('hx-swap-oob="true"', $rows_html);
        $this->assertStringContainsString('id="report_summary" class="radiance-report-stats" hx-swap-oob="true"', $rows_html);
        // no reports_sales grant: no edit link (sales/edit needs it)
        $this->assertStringNotContainsString('sales/edit/', $this->page('specific_customer', 3)->html(['2025-03-01', '2025-03-02', '2', 'complete', 'all']));
    }

    public function testChartPage(): void
    {
        // a graphical report is a dashboard (owner, 2026-10-25: "all graphical reports.", "not just donut"): its totals
        // first, then its charts drawn on the server, and the same report as a table a link away; no Chartist
        $html = $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('id="chart_report_summary"', $html);
        $this->assertStringContainsString('class="rpos-report-back print_hide', $html);
        $this->assertLessThan(strpos($html, 'data-rpos-report-dashboard'), strpos($html, 'id="chart_report_summary"'), 'the totals above the charts');
        foreach (['Sales and profit', 'Transactions', 'Average sale', 'Average by day of the week', 'Best days'] as $title) {
            $this->assertStringContainsString('<h3>' . $title . '</h3>', $html);
        }
        $this->assertStringContainsString('class="rpos-rc-trend"', $html);
        $this->assertStringContainsString('href="' . rpos_url('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0') . '"', $html);
        $this->assertStringNotContainsString('chartist', $html);
        $this->assertStringNotContainsString('id="rpos-report-chart"', $html);
        $this->assertStringNotContainsString('data-rpos-report-grid', $html);
        // nothing in the range: says so, no empty charts
        $none = $this->page('graphical_summary_categories')->html(['2020-01-01', '2020-01-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('<div class="rpos-rd-empty">', $none);
        $this->assertStringNotContainsString('rpos-rd-card', $none);
    }

    public function testInventoryAndTheLocationsAPersonHolds(): void
    {
        $html = $this->page('inventory_summary')->html(['all', 'all']);
        $this->assertStringContainsString('The stock and its value', $html);
        $this->assertStringContainsString('<span class="radiance-stat-label">Qty in all</span>', $html);
        $this->assertStringNotContainsString('id="report_filter_location"', $html, 'one items location: no list');
        $carla = $this->page('summary_items', 3);
        $this->assertStringNotContainsString('id="report_filter_location"', $carla->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']));
        $this->assertStringContainsString('You do not have access to this stock location.', $carla->html(['2025-03-01', '2025-03-02', 'complete', '2', '0']));
        $this->assertStringContainsString('<span class="radiance-stat-value">', $carla->html(['2025-03-01', '2025-03-02', 'complete', '1', '0']));
    }

    public function testAllIsOnlyThePersonsOwnLocationsOfStockAndReceivings(): void
    {
        // Ana holds the items and receivings of both locations, Carla of the Annex only
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('items_Annex', 'items', 2), ('receivings', 'receivings', NULL),
            ('receivings_stock', 'receivings', 1), ('receivings_Annex', 'receivings', 2)");
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('items_Annex', 1, '--'), ('receivings', 1, 'home'), ('receivings_stock', 1, '--'),
            ('receivings_Annex', 1, '--'), ('reports_inventory', 3, '--'), ('items', 3, 'home'), ('items_Annex', 3, '--'), ('receivings', 3, 'home'), ('receivings_Annex', 3, '--')");
        $pdo->exec("INSERT INTO receivings (receiving_id, receiving_time, employee_id, comment) VALUES (1, '2025-03-01 09:00:00', 1, ''), (2, '2025-03-01 11:00:00', 1, '')");
        $pdo->exec("INSERT INTO receivings_items (receiving_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, item_location)
            VALUES (1, 1, 1, 1000, 8000, 11200, 1), (2, 1, 1, 1000, 8000, 11200, 2)");
        // Paracetamol is low at the Annex (1 left), not at stock (5); Vitamin C is low at stock (-2)
        $pdo->exec('UPDATE items SET reorder_level = 2000 WHERE item_id = 1');
        try {
            $db = new Reports_page_test_db($pdo);
            $this->assertTrue(Report_page::holds_every_location($db, 1, 'items'));
            $this->assertFalse(Report_page::holds_every_location($db, 3, 'items'));
            $stock = ['start' => '2025-03-01', 'end' => '2025-03-01', 'location' => 'all', 'item_count' => 'all'];
            $where = static fn (array $answer): array => array_values(array_unique(array_column($answer['rows'] ?? [], 'location_name')));
            $ids = static fn (array $answer): array => array_map('intval', array_column($answer['rows'] ?? [], 'id'));

            $this->assertSame(['stock', 'Annex'], $where($this->page('inventory_summary')->run($stock)), 'Ana: every location');
            $carla = $this->page('inventory_summary', 3);
            $this->assertSame(['all' => 'All', '2' => 'Annex'], $carla->options()['location'], 'Carla: All and her one location');
            $this->assertSame(['Annex'], $where($carla->run($stock)), 'her All is the Annex only');
            $this->assertStringContainsString('You do not have access to this stock location.', $carla->html(['1', 'all']));

            $low = $this->page('inventory_low', 3)->run($stock);
            $this->assertSame(['Annex'], $where($low), 'the low stock of her location only');
            $this->assertSame(['Paracetamol'], array_column($low['rows'], 'item_name'));
            $this->assertCount(2, $this->page('inventory_low')->run($stock)['rows'], 'Ana: both locations\' low stock');

            $rating = $this->page('inventory_rating', 3)->run($stock);
            $this->assertSame(['2' => 'Annex'], $rating['locations'], 'Item ratings: her location\'s column only');

            $values = ['start' => '2025-03-01', 'end' => '2025-03-01', 'type' => 'all', 'location' => 'all', 'discount_type' => '0'];
            $this->assertSame([1, 2], $ids($this->page('detailed_receivings')->run($values)), 'Ana: both receivings');
            $this->assertSame([2], $ids($this->page('detailed_receivings', 3)->run($values)), 'Carla: the Annex\'s only');
        } finally {
            $pdo->exec('UPDATE items SET reorder_level = 0 WHERE item_id = 1');
            $pdo->exec('DELETE FROM receivings_items');
            $pdo->exec('DELETE FROM receivings');
            $pdo->exec("DELETE FROM grants WHERE permission_id LIKE 'receivings%' OR permission_id = 'items_Annex' OR (person_id = 3 AND permission_id IN ('reports_inventory', 'items'))");
            $pdo->exec("DELETE FROM permissions WHERE permission_id LIKE 'receivings%' OR permission_id = 'items_Annex'");
        }
    }

    public function testWhatAWrongUrlOrAMissingEngineShows(): void
    {
        $bad = $this->page('summary_sales')->html(['2025-13-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('The report&#039;s dates are not valid dates.', $bad);
        $this->assertStringContainsString('id="report_filters"', $bad, 'the inputs stay, to choose again');
        $missing = $this->page('summary_sales', 1, ['binary' => self::$dir . '/no-engine'])->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('This report could not be made. The report engine is not installed (bin/rpos-report).', $missing);
        $this->assertStringContainsString('Transactions by day', $missing);
        $this->assertStringContainsString('class="rpos-report-back print_hide', $missing, 'a failed report has the way back too');
        touch(self::$dir . '/not-a-folder');
        $cache = $this->page('summary_sales', 1, ['snapshots' => self::$dir . '/not-a-folder/reports'])->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']);
        $this->assertStringContainsString('This report could not be made. radiance-pos reports: cannot make the report cache folder', $cache);
        $refused = $this->page('graphical_summary_payments')->html(['2025-03-01', '2025-03-02', 'complete', '1', '0']);
        $this->assertStringContainsString('The report engine says: ', $refused, 'the engine refuses it (reports/README.md)');
        $this->assertStringContainsString('payments report cannot be run for one location', $refused);
    }

    public function testEngineFailuresInThePersonsWords(): void
    {
        $this->assertSame('This report could not be made. The report engine cannot run: exec() is disabled on this host (hPanel > PHP Configuration > Disabled functions).',
            Report_page::failure_message('radiance-pos reports: exec() is disabled on this host (enable exec and shell_exec in hPanel > PHP Configuration > Disabled functions)'));
        $this->assertStringContainsString('took longer than 30 seconds', Report_page::failure_message('radiance-pos reports: detailed_sales took longer than 30 s'));
        $this->assertStringContainsString('database was not found', Report_page::failure_message('radiance-pos reports: no shop database at /x'));
        $this->assertSame('This report could not be made. The report engine says: missing parameter: now',
            Report_page::failure_message('radiance-pos reports: inventory_rating failed (exit 1): missing parameter: now'));
        $this->assertSame('First Last [ Co ]', Report_page::entity_name('customer', ['first_name' => 'First', 'last_name' => 'Last', 'company_name' => 'Co']));
        $this->assertSame('First Last', Report_page::entity_name('customer', ['first_name' => 'First', 'last_name' => 'Last', 'company_name' => null]));
        $this->assertSame('Co (First Last)', Report_page::entity_name('supplier', ['first_name' => 'First', 'last_name' => 'Last', 'company_name' => 'Co']));
    }

    public function testRunningOutOfMemoryEndsInAPage(): void
    {
        // a child PHP: the report's memory handler, then a limit it cannot raise and an answer too big for it
        $root = dirname(__DIR__);
        $script = '<?php define("BASE_URL", "http://shop.test/demo/"); define("APPPATH", ' . var_export($root . '/', true) . ');'
            . ' require ' . var_export($root . '/core/autoload.php', true) . ';'
            . ' foreach (["table/Table_query", "table/Table_list", "items/Items_list", "reports/Report_catalog", "reports/Report_filters", "reports/Report_format", "reports/Report_snapshot", "reports/Report_table", "reports/Report_export", "reports/Report_page"] as $f) { require ' . var_export($root . '/modules/', true) . ' . $f . ".php"; }'
            . ' \Radiance\Lang::use("en-US"); \Radiance\Lang::load("rpos_reports"); \Radiance\Lang::load("module");'
            . ' $m = new ReflectionMethod("Report_page", "room_for_big_answers"); $m->invoke(null);'
            . ' ini_set("memory_limit", "32M"); $a = []; for ($i = 0; $i < 10000000; $i++) { $a[] = str_repeat("x", 100); }';
        $file = self::$dir . '/oom.php';
        file_put_contents($file, $script);
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($file) . ' 2>/dev/null');
        $this->assertStringContainsString('This report is too large to show at once. Choose a shorter date range.', $out);
        $this->assertStringContainsString('href="http://shop.test/demo/reports"', $out);
    }
}

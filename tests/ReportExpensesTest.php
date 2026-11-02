<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * "Include expenses" on the sales and profit reports (#211; owner, 2026-11-02: "on the reports theres no option to
 * include the expenses???", dialog: "Include expenses switch", "Expenses get a branch"): modules/reports/Report_expenses,
 * the switch and its two lines in Report_page, the branch comparison's expenses in Report_branches / Report_dashboard,
 * the export's lines in Report_export, the address in Report_filters. With the real engine on a shop file:
 * - off (no segment): the page has no Expenses or Net profit, the export no lines after its rows;
 * - on, the whole shop: every expense of the dates (a branch's, the shop-wide ones, another location's), not a deleted
 *   one, not one outside the dates; Net profit = Profit - Expenses; Profit itself the same figure as off (sales - cost,
 *   the tax never deducted, the expenses never in it);
 * - on, one branch: only that branch's expenses;
 * - the branch comparison: each branch's expenses and net profit, the shop-wide ones a line of their own, everything
 *   adding up to All locations;
 * - CSV and print carry the two lines; the switch is offered only on the reports that show the shop's profit and only
 *   to someone who sees the shop's expenses in Reports.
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
require_once __DIR__ . '/../modules/reports/Report_expenses.php';
require_once __DIR__ . '/../modules/reports/Report_page.php';

/** The shop file as modules/db's Db reads it ({table} names, no prefix in a shop file) */
final class Report_expenses_test_db
{
    public function __construct(private PDO $pdo)
    {
    }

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

final class ReportExpensesTest extends TestCase
{
    private static ?string $dir = null;
    private static string $file = '';
    private static ?PDO $pdo = null;

    /** the period of the reports: two days */
    private const PERIOD = ['2025-03-01', '2025-03-02', 'complete', 'all', '0'];

    private static function config(): array
    {
        return ['currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'tax_included' => '0', 'currency_symbol' => '₱',
            'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'date_or_time_format' => '', 'multi_pack_enabled' => '0',
            'lines_per_page' => '25', 'financial_year' => '1', 'default_sales_discount_type' => '0', 'invoice_enable' => '0', 'customer_reward_enable' => '0'];
    }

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
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        if (!extension_loaded('pdo_sqlite') || self::engine() === null) {
            return;
        }
        self::$dir = sys_get_temp_dir() . '/rpos-report-expenses-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        self::$file = self::$dir . '/pos.sqlite';
        $pdo = new PDO('sqlite:' . self::$file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        foreach (['0001_schema.sql', '0026_recurring_expenses.sql', '0038_expense_branches.sql'] as $migration) {
            $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/' . $migration));
        }
        foreach (self::config() as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $person = $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments)
            VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '')");
        foreach ([[1, 'Ana', 'Owner'], [2, 'Ben', 'Manager'], [3, 'Carla', 'Clerk']] as $p) {
            $person->execute($p);
        }
        $pdo->exec("INSERT INTO employees (username, password, person_id) VALUES ('ana', '-', 1), ('ben', '-', 2), ('carla', '-', 3)");
        // Main and the Annex sell; the store room never sold (an expense there is another location's)
        $pdo->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'Main', 0), (2, 'Annex', 0), (4, 'Store room', 0)");
        $pdo->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports'), ('module_sales', 'module_sales_desc', 70, 'sales')");
        $pdo->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('reports', 'reports', NULL), ('reports_sales', 'reports', NULL), ('reports_sales_all', 'reports', NULL),
            ('reports_expenses_categories', 'reports', NULL), ('sales', 'sales', NULL), ('sales_Main', 'sales', 1), ('sales_Annex', 'sales', 2), ('sales_Store room', 'sales', 4)");
        // Ana: the whole shop's sales and its expenses; Ben: the whole shop's sales, not the expenses report; Carla: her own sales
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('reports', 1, 'home'), ('reports_sales', 1, '--'), ('reports_sales_all', 1, '--'),
            ('reports_expenses_categories', 1, '--'), ('sales', 1, 'home'), ('sales_Main', 1, '--'), ('sales_Annex', 1, '--'), ('sales_Store room', 1, '--'),
            ('reports', 2, 'home'), ('reports_sales', 2, '--'), ('reports_sales_all', 2, '--'), ('sales', 2, 'home'), ('sales_Main', 2, '--'), ('sales_Annex', 2, '--'),
            ('reports', 3, 'home'), ('reports_sales', 3, '--'), ('reports_expenses_categories', 3, '--'), ('sales', 3, 'home'), ('sales_Main', 3, '--')");
        $pdo->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized)
            VALUES (1, 'Paracetamol', 'MED', '', 8000, 11200, 0, 0)");
        // Main: 3 x 112.00 (cost 80.00) on the 1st; the Annex: 1 x 112.00 on the 2nd; 12% VAT on each, never in the profit
        $pdo->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, sale_status, sale_type)
            VALUES (1, '2025-03-01 10:00:00', NULL, 1, '', 0, 0), (2, '2025-03-02 09:00:00', NULL, 1, '', 0, 0)");
        $pdo->exec("INSERT INTO sales_items (sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location)
            VALUES (1, 1, 1, 3000, 8000, 11200, 0, 0, 1), (2, 1, 1, 1000, 8000, 11200, 0, 0, 2)");
        $pdo->exec("INSERT INTO sales_items_taxes (sale_id, item_id, line, name, percent, tax_type, item_tax_amount)
            VALUES (1, 1, 1, 'VAT', 120000, 0, 403200), (2, 1, 1, 'VAT', 120000, 0, 134400)");
        $pdo->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, payment_time)
            VALUES (1, 'Cash', 37632, 0, 0, '2025-03-01 10:00:00'), (2, 'GCash', 12544, 0, 0, '2025-03-02 09:00:00')");
        $pdo->exec("INSERT INTO expense_categories (expense_category_id, category_name, category_description, deleted) VALUES (1, 'Rent', '', 0), (2, 'Supplies', '', 0)");
        // the period's: Main 50.00 (Cash), the Annex 30.00 (GCash: a report takes every expense, whatever paid it), the
        // whole shop 20.00, the store room 7.00; out: a deleted one, one the day before, one the day after
        $pdo->exec("INSERT INTO expenses (date, amount, payment_type, expense_category_id, description, employee_id, deleted, tax_amount, location_id) VALUES
            ('2025-03-01 09:00:00', 5000, 'Cash', 2, 'Bags', 1, 0, 536, 1),
            ('2025-03-01 12:00:00', 3000, 'GCash', 2, 'Delivery', 1, 0, 0, 2),
            ('2025-03-02 08:00:00', 2000, 'Cash', 1, 'Internet', 1, 0, 0, NULL),
            ('2025-03-02 23:59:59', 700, 'Cash', 2, 'Boxes', 1, 0, 0, 4),
            ('2025-03-02 11:00:00', 99900, 'Cash', 1, 'Wrong', 1, 1, 0, 1),
            ('2025-02-28 23:59:59', 400, 'Cash', 2, 'Before', 1, 0, 0, 1),
            ('2025-03-03 00:00:00', 800, 'Cash', 2, 'After', 1, 0, 0, NULL)");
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

    protected function setUp(): void
    {
        \Radiance\AppConfig::set_all(self::config());
        Lang::use('en-US');
        foreach (['reports', 'sales', 'receivings', 'common', 'bootstrap_tables', 'datepicker', 'rpos_table', 'radiance', 'error', 'rpos_reports', 'module'] as $file) {
            Lang::load($file);
        }
        $_GET = [];
    }

    // ---------------------------------------------------------------------------------------------- helpers

    private function page(string $report, int $person = 1, ?int $own = null): Report_page
    {
        if (self::$pdo === null) {
            $this->markTestSkipped('no report engine or no pdo_sqlite');
        }

        return new Report_page($report, new Report_expenses_test_db(self::$pdo), $person, [
            'db' => self::$file, 'binary' => self::engine(), 'snapshots' => self::$dir . '/snapshots', 'now' => '2025-03-03 18:00:00',
        ], $own);
    }

    /** The totals under a report: label => [value, the line under it] */
    private static function stats(string $html, string $id): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $out = [];
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*[@id="' . $id . '"]/div[contains(@class, "radiance-stat")]') as $stat) {
            $label = trim($xpath->query('.//*[contains(@class, "radiance-stat-label")]', $stat)->item(0)->textContent);
            $value = trim($xpath->query('.//*[contains(@class, "radiance-stat-value")]', $stat)->item(0)->textContent);
            $sub = $xpath->query('.//*[contains(@class, "radiance-stat-sub")]', $stat)->item(0);
            $out[$label] = [$value, $sub !== null ? trim($sub->textContent) : null];
        }

        return $out;
    }

    /** @return list<list<string>> a table's rows (th and td texts), thead left out */
    private static function table_rows(string $html, string $class): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $out = [];
        foreach ((new DOMXPath($dom))->query('//table[contains(concat(" ", @class, " "), " ' . $class . ' ")]//tr[not(ancestor::thead)]') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array($cell->nodeName, ['th', 'td'], true)) {
                    $cells[] = trim($cell->textContent);
                }
            }
            $out[] = $cells;
        }

        return $out;
    }

    /** ₱1,234.56 -> 123456, -₱5.00 -> -500 (– -> null) */
    private static function centavos(string $text): ?int
    {
        $text = trim($text);
        if ($text === '–' || $text === '') {
            return null;
        }
        $digits = (int) preg_replace('/\D/', '', $text);

        return str_contains($text, '-') ? -$digits : $digits;
    }

    /** The CSV the Export menu writes for a report's snapshot */
    private static function csv(Report_page $page, array $snapshot, array $get = []): string
    {
        [$titles, $rows, $no_rows] = $page->export_rows($snapshot, $get);
        $out = fopen('php://memory', 'w+');
        Report_export::write($out, 'csv', $titles, $rows, 'Table', $no_rows, $page->export_tail($snapshot, $get));
        rewind($out);

        return (string) stream_get_contents($out);
    }

    // ---------------------------------------------------------------------------------------------- the address

    public function test_the_switch_lives_in_the_address_after_the_inputs(): void
    {
        $values = ['start' => '2025-03-01', 'end' => '2025-03-02', 'type' => 'complete', 'location' => 'all', 'discount_type' => '0'];
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0', Report_filters::path('summary_sales', 'sales', $values), 'off: the address it always had');
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0/expenses', Report_filters::path('summary_sales', 'sales', ['expenses' => '1'] + $values));
        $this->assertTrue(Report_filters::expenses_on('sales', ['2025-03-01', '2025-03-02', 'complete', 'all', '0', 'expenses']));
        $this->assertFalse(Report_filters::expenses_on('sales', ['2025-03-01', '2025-03-02', 'complete', 'all', '0']));
        $this->assertFalse(Report_filters::expenses_on('sales', ['2025-03-01', '2025-03-02', 'complete', 'expenses']), 'only right after the inputs');

        // the reports that show the shop's profit; never one person's (the specific reports, My sales)
        foreach (['graphical_summary_sales', 'summary_sales', 'detailed_sales', 'summary_categories', 'graphical_summary_items', 'summary_suppliers', 'summary_customers', 'summary_employees', 'summary_dashboards'] as $report) {
            $this->assertTrue(Report_catalog::expenses_switch($report), $report);
        }
        foreach (['specific_employee', 'specific_customer', 'specific_supplier', 'specific_discount', 'summary_taxes', 'summary_payments', 'summary_discounts', 'summary_expenses_categories', 'detailed_receivings', 'inventory_low'] as $report) {
            $this->assertFalse(Report_catalog::expenses_switch($report), $report);
        }
    }

    public function test_the_range_is_the_expenses_reports(): void
    {
        // whole days (the day after the end not included), or the two moments with the shop reporting by date and time
        $this->assertSame(['e.date >= :exp_from AND e.date < :exp_to', ['exp_from' => '2025-03-01', 'exp_to' => '2025-03-03']], Report_expenses::range('2025-03-01', '2025-03-02', false));
        $this->assertSame(['e.date >= :exp_from AND e.date <= :exp_to', ['exp_from' => '2025-03-01 08:00:00', 'exp_to' => '2025-03-02 12:00:00']], Report_expenses::range('2025-03-01 08:00:00', '2025-03-02 12:00:00', true));
        $this->assertSame([12345, 123450, 1234], [Report_expenses::at_scale(12345, 2), Report_expenses::at_scale(12345, 3), Report_expenses::at_scale(12345, 1)]);
        if (self::$pdo === null) {
            return;
        }
        $e = new Report_expenses(new Report_expenses_test_db(self::$pdo));
        $this->assertSame(['amount' => 10700, 'count' => 4], $e->total('2025-03-01', '2025-03-02', false, 'all'), 'every branch\'s, the shop-wide, another location\'s; not deleted, not outside');
        $this->assertSame(['amount' => 5000, 'count' => 1], $e->total('2025-03-01', '2025-03-02', false, '1'));
        $this->assertSame(['amount' => 0, 'count' => 0], $e->total('2025-03-01', '2025-03-01', false, '4'));
        $this->assertSame([0 => 2000, 1 => 5000, 2 => 3000, 4 => 700], $e->by_branch('2025-03-01', '2025-03-02', false));
        $this->assertSame(['amount' => 5000 + 3000 + 2000, 'count' => 3], $e->total('2025-03-01 00:00:00', '2025-03-02 12:00:00', true, 'all'), 'by date and time: up to the end moment');
    }

    // ---------------------------------------------------------------------------------------------- the reports

    public function test_off_the_report_is_as_it_was(): void
    {
        $html = $this->page('summary_sales')->html(self::PERIOD);
        $this->assertStringNotContainsString('rpos-stat-net-profit', $html);
        $this->assertArrayNotHasKey('Net profit', self::stats($html, 'report_summary'));
        $this->assertStringContainsString('data-rpos-report-expenses', $html, 'the switch is offered, off');
        $this->assertStringNotContainsString('data-rpos-report-expenses aria-describedby="report_filter_expenses_help" checked', $html);
        $this->assertArrayNotHasKey('expenses', $this->page('summary_sales')->values(self::PERIOD));
        // the totals are the ones someone without the switch sees (Ben has no expenses report)
        $ben = $this->page('summary_sales', 2)->html(self::PERIOD);
        $this->assertStringNotContainsString('data-rpos-report-expenses', $ben);
        $this->assertSame(self::stats($ben, 'report_summary'), self::stats($html, 'report_summary'));
        $page = $this->page('summary_sales');
        $snapshot = $page->snapshot_for(self::PERIOD);
        $this->assertSame([], $page->export_tail($snapshot, []));
        $this->assertStringNotContainsString('Expenses', self::csv($page, $snapshot));
        $this->assertArrayNotHasKey('Expenses', self::stats($page->printable_html($snapshot, []), 'report_summary'));
    }

    public function test_on_the_whole_shop_takes_off_every_expense_and_profit_stays_sales_less_cost(): void
    {
        $off = self::stats($this->page('summary_sales')->html(self::PERIOD), 'report_summary');
        $html = $this->page('summary_sales')->html([...self::PERIOD, 'expenses']);
        $on = self::stats($html, 'report_summary');
        $this->assertStringContainsString('data-rpos-report-expenses aria-describedby="report_filter_expenses_help" checked', $html, 'the switch shows on');
        // the report's own totals untouched; then the two lines
        $this->assertSame($off, array_slice($on, 0, count($off), true));
        $this->assertSame(['Subtotal', 'Tax', 'Total', 'Cost', 'Profit', 'Expenses', 'Net profit'], array_keys($on));
        // profit = sales - cost (448.00 - 320.00), the 53.76 VAT never taken off, the expenses never in it
        $this->assertSame('₱128.00', $on['Profit'][0]);
        $this->assertSame(['₱107.00', '4 expenses'], $on['Expenses']);
        $this->assertSame(['₱21.00', 'Profit less expenses'], $on['Net profit']);
        $this->assertSame(self::centavos($on['Profit'][0]) - self::centavos($on['Expenses'][0]), self::centavos($on['Net profit'][0]));
        // the same lines on the graph, the detail, a breakdown and My Dashboard (the whole shop's, whatever branch is chosen
        // there), each from its own Profit as it shows it with the switch off
        foreach (['graphical_summary_sales' => 'chart_report_summary', 'detailed_sales' => 'report_summary', 'summary_categories' => 'report_summary', 'summary_employees' => 'report_summary'] as $report => $id) {
            $was = self::stats($this->page($report)->html(self::PERIOD), $id);
            $stats = self::stats($this->page($report)->html([...self::PERIOD, 'expenses']), $id);
            $this->assertSame($was['Profit'], $stats['Profit'], $report . ': its profit as it was');
            $this->assertSame(['₱107.00', '4 expenses'], $stats['Expenses'], $report);
            $this->assertSame(self::centavos($stats['Profit'][0]) - 10700, self::centavos($stats['Net profit'][0]), $report);
        }
        $dashboard = self::stats($this->page('summary_dashboards')->html(['2025-03-01', '2025-03-02', 'complete', '1', '0', 'expenses']), 'report_summary');
        $this->assertSame('₱107.00', $dashboard['Expenses'][0]);
    }

    public function test_on_a_branch_takes_off_only_its_own(): void
    {
        $main = self::stats($this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', '1', '0', 'expenses']), 'report_summary');
        // Main: 336.00 - 240.00 = 96.00, less its own 50.00
        $this->assertSame(['₱96.00', ['₱50.00', '1 expense'], '₱46.00'], [$main['Profit'][0], $main['Expenses'], $main['Net profit'][0]]);
        $annex = self::stats($this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', '2', '0', 'expenses']), 'report_summary');
        $this->assertSame(['₱32.00', ['₱30.00', '1 expense'], '₱2.00'], [$annex['Profit'][0], $annex['Expenses'], $annex['Net profit'][0]], 'a GCash expense is the Annex\'s too');
        $store = self::stats($this->page('graphical_summary_sales')->html(['2025-03-02', '2025-03-02', 'complete', '1', '0', 'expenses']), 'chart_report_summary');
        $this->assertSame(['₱0.00', 'No expenses'], $store['Expenses'], 'none that day');
    }

    public function test_the_branch_comparison_shows_each_branchs_expenses_and_the_shop_wide_as_their_own_line(): void
    {
        $off = $this->page('graphical_summary_sales')->html(self::PERIOD);
        $this->assertStringNotContainsString('Shop-wide expenses', $off);
        $this->assertCount(7, self::table_rows($off, 'rpos-rc-branches')[0], 'off: the comparison\'s columns as they were');
        $html = $this->page('graphical_summary_sales')->html([...self::PERIOD, 'expenses']);
        $rows = self::table_rows($html, 'rpos-rc-branches');
        $foot = array_pop($rows);
        // Branch, Sales, Share, Transactions, Average, Profit, Margin, Expenses, Net profit
        $this->assertSame([
            ['Main', '₱336.00', '75.0%', '1', '₱336.00', '₱96.00', '29%', '₱50.00', '₱46.00'],
            ['Annex', '₱112.00', '25.0%', '1', '₱112.00', '₱32.00', '29%', '₱30.00', '₱2.00'],
            ['Shop-wide expenses (no branch)', '–', '–', '–', '–', '–', '–', '₱20.00', '-₱20.00'],
            ['Expenses of other locations', '–', '–', '–', '–', '–', '–', '₱7.00', '-₱7.00'],
        ], $rows);
        $this->assertSame(['All locations', '₱448.00', '100.0%', '2', '₱224.00', '₱128.00', '29%', '₱107.00', '₱21.00'], $foot);
        foreach ([1, 5, 7, 8] as $col) {
            $this->assertSame(self::centavos($foot[$col]), array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$col]), $rows)), 'column ' . $col . ' adds up');
        }
        $this->assertStringContainsString('Shop-wide expenses are the whole shop&#039;s: they are not split among the branches', $html);
        // the profit of each branch as it is with the switch off
        $before = self::table_rows($off, 'rpos-rc-branches');
        $this->assertSame(array_column($before, 5), array_column([...array_slice($rows, 0, 2), $foot], 5));
    }

    public function test_csv_and_print_carry_the_two_lines(): void
    {
        $page = $this->page('summary_sales');
        $snapshot = $page->snapshot_for([...self::PERIOD, 'expenses']);
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0/expenses', $snapshot['_meta']['path'], 'the table\'s pages, print and export read the same snapshot');
        $lines = array_values(array_filter(explode("\n", self::csv($page, $snapshot))));
        $titles = str_getcsv($lines[0], ',', '"', '');
        $profit = array_search('Profit', $titles, true);
        $expenses = str_getcsv($lines[count($lines) - 2], ',', '"', '');
        $net = str_getcsv($lines[count($lines) - 1], ',', '"', '');
        $this->assertSame(['Expenses (4 expenses)', '₱107.00'], [$expenses[0], $expenses[$profit]]);
        $this->assertSame(['Net profit (Profit less expenses)', '₱21.00'], [$net[0], $net[$profit]]);
        // the Profit column hidden: the amount in the last column shown
        $tail = $page->export_tail($snapshot, ['columns' => 'sale_date,subtotal,total']);
        $this->assertSame([['Expenses (4 expenses)', '', '₱107.00'], ['Net profit (Profit less expenses)', '', '₱21.00']], $tail);
        $print = $page->printable_html($snapshot, []);
        $this->assertSame([['₱107.00', '4 expenses'], ['₱21.00', 'Profit less expenses']], [self::stats($print, 'report_summary')['Expenses'], self::stats($print, 'report_summary')['Net profit']]);
        // a report with no sales in the range still says what came off
        $empty = $this->page('summary_sales');
        $none = $empty->snapshot_for(['2025-03-03', '2025-03-03', 'complete', 'all', '0', 'expenses']);
        $this->assertSame('₱8.00', self::stats($empty->printable_html($none, []), 'report_summary')['Expenses'][0] ?? null);
    }

    public function test_the_switch_is_offered_only_where_it_means_something(): void
    {
        // a person without the expenses report: no switch, the segment does nothing
        $ben = $this->page('summary_sales', 2);
        $this->assertFalse($ben->offers_expenses());
        $this->assertArrayNotHasKey('expenses', $ben->values([...self::PERIOD, 'expenses']));
        $this->assertStringNotContainsString('rpos-stat-net-profit', $ben->html([...self::PERIOD, 'expenses']));
        // a report that does not show the shop's profit
        $taxes = $this->page('summary_taxes');
        $this->assertFalse($taxes->offers_expenses());
        $this->assertStringNotContainsString('data-rpos-report-expenses', $taxes->html(self::PERIOD));
        // My sales (someone who sees only their own sales): never
        $mine = $this->page('specific_employee', 3, 3);
        $this->assertFalse($mine->offers_expenses());
        // the other views of the report keep it on (#187's toggle), the table link of the graph too
        $graph = $this->page('graphical_summary_sales')->html([...self::PERIOD, 'expenses']);
        $this->assertStringContainsString('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0/expenses', $graph);
        $this->assertStringContainsString('reports/detailed_sales/2025-03-01/2025-03-02/complete/all/0/expenses', $graph);
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0', $this->page('graphical_summary_sales')->view_path('summary_sales', $this->page('graphical_summary_sales')->values(self::PERIOD)), 'off stays off');
    }
}

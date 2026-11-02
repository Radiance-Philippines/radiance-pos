<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * "After expenses" under Profit on the sales and profit reports, a guide as "After tax" is (#211; owner, 2026-11-02: "on
 * the reports theres no option to include the expenses???", then "kagaya ng tax na suggestive, gumawa den ng parang
 * suggestive minus yung expenses"): modules/reports/Report_expenses, the line in Report_page (and My Dashboard's rows
 * through Report_table), the branch comparison's column in Report_branches / Report_dashboard. With the real engine:
 * - the whole shop: every expense of the dates (a branch's, the shop-wide ones, another location's), not a deleted one,
 *   not one outside the dates; After expenses = Profit - Expenses, right after After tax, never with it; Profit and
 *   After tax the same figures as for someone who does not see it;
 * - one branch: only its own expenses; My Dashboard: each branch's row its own, the total every expense;
 * - the branch comparison: each branch's After expenses, the shop-wide ones a line of their own, adding up;
 * - only for completed sales (and returns), only to someone who sees the shop's sales and the Expenses report, never on
 *   one person's report; no switch, nothing in the address; the print has it, the exports do not (as After tax).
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

    /** The totals under a report: label => [value, the small lines under it] */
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
            $subs = [];
            foreach ($xpath->query('.//*[contains(@class, "radiance-stat-sub")]', $stat) as $sub) {
                $subs[] = trim($sub->textContent);
            }
            $out[$label] = [$value, $subs];
        }

        return $out;
    }

    /** The "After expenses" amount under a report's Profit total (null: not there) */
    private static function after(array $stats): ?int
    {
        foreach ($stats['Profit'][1] ?? [] as $sub) {
            if (str_starts_with($sub, 'After expenses ')) {
                return self::centavos(substr($sub, strlen('After expenses ')));
            }
        }

        return null;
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

    // ---------------------------------------------------------------------------------------------- the catalogue

    public function test_which_reports_and_kinds_and_nothing_in_the_address(): void
    {
        // the reports that show the shop's profit; never one person's (the specific reports, My sales)
        foreach (['graphical_summary_sales', 'summary_sales', 'detailed_sales', 'summary_categories', 'graphical_summary_items', 'summary_suppliers', 'summary_customers', 'summary_employees', 'summary_dashboards'] as $report) {
            $this->assertTrue(Report_catalog::shows_after_expenses($report), $report);
        }
        foreach (['specific_employee', 'specific_customer', 'specific_supplier', 'specific_discount', 'summary_taxes', 'summary_payments', 'summary_discounts', 'summary_expenses_categories', 'detailed_receivings', 'inventory_low'] as $report) {
            $this->assertFalse(Report_catalog::shows_after_expenses($report), $report);
        }
        $this->assertSame(['complete', 'sales'], Report_catalog::AFTER_EXPENSES_TYPES, 'completed sales (and returns) only');
        // no switch, nothing more in the address
        $values = ['start' => '2025-03-01', 'end' => '2025-03-02', 'type' => 'complete', 'location' => 'all', 'discount_type' => '0'];
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0', Report_filters::path('summary_sales', 'sales', $values));
        $this->assertFalse(method_exists(Report_filters::class, 'expenses_on'));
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

    public function test_after_expenses_is_under_profit_like_after_tax_and_changes_nothing_else(): void
    {
        $html = $this->page('summary_sales')->html(self::PERIOD);
        $stats = self::stats($html, 'report_summary');
        // the totals as they were, no card added; under Profit: After tax, then After expenses
        $this->assertSame(['Subtotal', 'Tax', 'Total', 'Cost', 'Profit'], array_keys($stats));
        // profit = sales - cost (448.00 - 320.00): the 53.76 VAT never taken off, the expenses never in it
        $this->assertSame('₱128.00', $stats['Profit'][0]);
        $this->assertSame(['After tax ₱74.24', 'After expenses ₱21.00'], $stats['Profit'][1], 'each on its own: never tax and expenses together');
        $this->assertStringContainsString('title="Profit less the expenses of these dates (₱107.00); a branch takes off only its own. Just a guide', $html);
        // no switch, no explanation, no cards
        foreach (['data-rpos-report-expenses', 'Include expenses', 'Net profit', 'rpos-stat-expenses'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        // someone who does not see the expenses (Ben): every figure the same, After tax the same, no After expenses
        $ben = self::stats($this->page('summary_sales', 2)->html(self::PERIOD), 'report_summary');
        $this->assertSame(['₱128.00', ['After tax ₱74.24']], $ben['Profit']);
        $this->assertSame(array_diff_key($stats, ['Profit' => 0]), array_diff_key($ben, ['Profit' => 0]));
        // the graph, the detail, a breakdown: each from its own Profit
        foreach (['graphical_summary_sales' => 'chart_report_summary', 'detailed_sales' => 'report_summary', 'summary_categories' => 'report_summary', 'summary_employees' => 'report_summary'] as $report => $id) {
            $was = self::stats($this->page($report, 2)->html(self::PERIOD), $id);
            $now = self::stats($this->page($report)->html(self::PERIOD), $id);
            $this->assertSame($was['Profit'][0], $now['Profit'][0], $report . ': its profit as it was');
            $this->assertNull(self::after($was), $report);
            $this->assertSame(self::centavos($now['Profit'][0]) - 10700, self::after($now), $report);
        }
    }

    public function test_a_branch_takes_off_only_its_own(): void
    {
        $main = self::stats($this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', '1', '0']), 'report_summary');
        // Main: 336.00 - 240.00 = 96.00, less its own 50.00
        $this->assertSame(['₱96.00', 4600], [$main['Profit'][0], self::after($main)]);
        $annex = self::stats($this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', '2', '0']), 'chart_report_summary');
        $this->assertSame(['₱32.00', 200], [$annex['Profit'][0], self::after($annex)], 'a GCash expense is the Annex\'s too');
        // completed sales only (no returns): the same
        $this->assertSame(4600, self::after(self::stats($this->page('summary_sales')->html(['2025-03-01', '2025-03-02', 'sales', '1', '0']), 'report_summary')));
    }

    public function test_only_for_completed_sales(): void
    {
        foreach (['quotes', 'work_orders', 'canceled', 'returns'] as $type) {
            $html = $this->page('summary_sales')->html(['2025-03-01', '2025-03-02', $type, 'all', '0']);
            $this->assertStringNotContainsString('rpos-after-expenses', $html, $type);
            $this->assertStringNotContainsString('After expenses', $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-02', $type, 'all', '0']), $type . ' (graph, comparison)');
        }
    }

    public function test_my_dashboard_each_branch_its_own_the_total_every_expense(): void
    {
        $page = $this->page('summary_dashboards');
        // whatever branch is chosen there (its figures are the whole shop's)
        $html = $page->html(['2025-03-01', '2025-03-02', 'complete', '1', '0']);
        $this->assertSame(2100, self::after(self::stats($html, 'report_summary')), 'the total: every expense, the shop-wide ones too');
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $cells = [];
        foreach ((new DOMXPath($dom))->query('//table[@data-rpos-report-grid]//tbody/tr') as $tr) {
            $name = trim((new DOMXPath($dom))->query('./td[@data-col="stock_location"]', $tr)->item(0)->textContent);
            $cells[$name] = trim(preg_replace('/\s+/u', ' ', (new DOMXPath($dom))->query('./td[@data-col="profit"]', $tr)->item(0)->textContent));
        }
        $this->assertSame('₱96.00After expenses ₱46.00', $cells['Main']);
        $this->assertSame('₱32.00After expenses ₱2.00', $cells['Annex']);
        // Ben: the rows as they were
        $this->assertStringNotContainsString('After expenses', $this->page('summary_dashboards', 2)->html(['2025-03-01', '2025-03-02', 'complete', 'all', '0']));
    }

    public function test_the_branch_comparison_shows_each_branchs_after_expenses_and_the_shop_wide_as_their_own_line(): void
    {
        $ben = $this->page('graphical_summary_sales', 2)->html(self::PERIOD);
        $this->assertCount(7, self::table_rows($ben, 'rpos-rc-branches')[0], 'without it: the comparison\'s columns as they were');
        $html = $this->page('graphical_summary_sales')->html(self::PERIOD);
        $rows = self::table_rows($html, 'rpos-rc-branches');
        $foot = array_pop($rows);
        // Branch, Sales, Share, Transactions, Average, Profit, Margin, After expenses
        $this->assertSame([
            ['Main', '₱336.00', '75.0%', '1', '₱336.00', '₱96.00', '29%', '₱46.00'],
            ['Annex', '₱112.00', '25.0%', '1', '₱112.00', '₱32.00', '29%', '₱2.00'],
            ['Shop-wide expenses (no branch): ₱20.00', '–', '–', '–', '–', '–', '–', '-₱20.00'],
            ['Expenses of other locations: ₱7.00', '–', '–', '–', '–', '–', '–', '-₱7.00'],
        ], $rows);
        $this->assertSame(['All locations', '₱448.00', '100.0%', '2', '₱224.00', '₱128.00', '29%', '₱21.00'], $foot);
        foreach ([1, 5, 7] as $col) {
            $this->assertSame(self::centavos($foot[$col]), array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$col]), $rows)), 'column ' . $col . ' adds up');
        }
        $this->assertStringContainsString('<th scope="col" class="is-num is-soft">After expenses</th>', $html, 'a guide: muted');
        $this->assertStringContainsString('Shop-wide expenses are not split among the branches: they come off All locations only.', $html);
        // the branches' figures as without it
        $this->assertSame(array_map(static fn (array $r): array => array_slice($r, 0, 7), [...array_slice($rows, 0, 2), $foot]), self::table_rows($ben, 'rpos-rc-branches'));
    }

    public function test_the_print_has_it_the_exports_do_not_as_after_tax(): void
    {
        $page = $this->page('summary_sales');
        $snapshot = $page->snapshot_for(self::PERIOD);
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-02/complete/all/0', $snapshot['_meta']['path']);
        $print = self::stats($page->printable_html($snapshot, []), 'report_summary');
        $this->assertSame(['After tax ₱74.24', 'After expenses ₱21.00'], $print['Profit'][1]);
        foreach (['csv', 'json', 'excel'] as $type) {
            [$titles, $rows, $no_rows] = $page->export_rows($snapshot, []);
            $out = fopen('php://memory', 'w+');
            Report_export::write($out, $type, $titles, $rows, 'Table', $no_rows);
            rewind($out);
            $file = (string) stream_get_contents($out);
            $this->assertStringNotContainsString('After tax', $file, $type);
            $this->assertStringNotContainsString('After expenses', $file, $type);
        }
        // a period with no sales still says what its expenses leave (the day after: 8.00 shop-wide)
        $none = $page->snapshot_for(['2025-03-03', '2025-03-03', 'complete', 'all', '0']);
        $this->assertSame(-800, self::after(self::stats($page->printable_html($none, []), 'report_summary')));
    }

    public function test_only_for_whoever_sees_the_shops_sales_and_its_expenses(): void
    {
        // Ben sees the shop's sales, not the Expenses report
        $this->assertFalse($this->page('summary_sales', 2)->shows_after_expenses(['type' => 'complete']));
        $this->assertTrue($this->page('summary_sales')->shows_after_expenses(['type' => 'complete']));
        // a report that does not show the shop's profit
        $this->assertFalse($this->page('summary_taxes')->shows_after_expenses(['type' => 'complete']));
        $this->assertStringNotContainsString('After expenses', $this->page('summary_taxes')->html(self::PERIOD));
        // My sales (Carla sees only her own sales; she has the Expenses report): never
        $mine = $this->page('specific_employee', 3, 3);
        $this->assertFalse($mine->shows_after_expenses(['type' => 'complete']));
        $this->assertStringNotContainsString('After expenses', $mine->html(['2025-03-01', '2025-03-02', '3', 'complete', '0']));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The branches side by side on the graphical reports (#114; owner, 2026-10-25: "pede ba na ma compare ko ito sa ibang
 * branch??? kapag naka pili ang lahat. accumalated + yung isa isa branch"): modules/reports/Report_branches.php, its cards
 * in Report_dashboard, the marks in Report_charts, the engine runs in Report_page.
 * - which branches a person sees (their own locations that sell; the rest one "Other locations"), each in its colour by
 *   its place in the shop, never by rank, and for everyone the same;
 * - every figure adds up to the accumulated one to the centavo: the table, each point of the lines, each split row,
 *   the shares to 100.0%; the engine's rounding (a quantity with decimals) goes to the largest branch;
 * - a sale with lines at two branches counts at both, and the page says so;
 * - with the real engine on a shop file: a deleted location that sold, rounding, a mixed sale, a person with one branch,
 *   one location chosen, the taxes report (no figures per location in OSPOS).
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
final class Report_branches_test_db
{
    public function __construct(private PDO $pdo)
    {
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

final class ReportBranchesTest extends TestCase
{
    private static ?string $dir = null;
    private static string $file = '';
    private static ?PDO $pdo = null;

    private static function config(): array
    {
        return ['currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '3', 'tax_included' => '0', 'currency_symbol' => '₱',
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
        self::$dir = sys_get_temp_dir() . '/rpos-report-branches-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        self::$file = self::$dir . '/pos.sqlite';
        $pdo = new PDO('sqlite:' . self::$file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_ospos_schema.sql'));
        foreach (self::config() as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $person = $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments)
            VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '')");
        foreach ([[1, 'Ana', 'Owner'], [3, 'Carla', 'Clerk']] as $p) {
            $person->execute($p);
        }
        $pdo->exec("INSERT INTO employees (username, password, person_id) VALUES ('ana', '-', 1), ('carla', '-', 3)");
        // Main, Annex and Mall sell; Old sold and was deleted; the store room never sold
        $pdo->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'Main', 0), (2, 'Annex', 0), (3, 'Old', 1), (4, 'Store room', 0), (5, 'Mall', 0)");
        $pdo->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports'), ('module_sales', 'module_sales_desc', 70, 'sales')");
        $pdo->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('reports', 'reports', NULL), ('reports_sales', 'reports', NULL), ('reports_items', 'reports', NULL),
            ('reports_taxes', 'reports', NULL), ('sales', 'sales', NULL), ('sales_Main', 'sales', 1), ('sales_Annex', 'sales', 2), ('sales_Store room', 'sales', 4), ('sales_Mall', 'sales', 5)");
        // Ana: Main, Annex and the store room (not the Mall); Carla: Main and the store room (one branch that sells)
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('reports', 1, 'home'), ('reports_sales', 1, '--'), ('reports_items', 1, '--'), ('reports_taxes', 1, '--'),
            ('sales', 1, 'home'), ('sales_Main', 1, '--'), ('sales_Annex', 1, '--'), ('sales_Store room', 1, '--'),
            ('reports', 3, 'home'), ('reports_sales', 3, '--'), ('sales', 3, 'home'), ('sales_Main', 3, '--'), ('sales_Store room', 3, '--')");
        $pdo->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized)
            VALUES (1, 'Paracetamol', 'MED', '', 8000, 11200, 0, 0), (2, 'Cotton', 'SUPP', '', 10, 25, 0, 0)");
        // 1 Main and Annex in one sale; 2 half a cotton (0.125) at Main, 3 the same at Annex: each rounds up alone, not
        // together; 4 at Old; 5 at the Mall
        $pdo->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, sale_status, sale_type)
            VALUES (1, '2025-03-01 10:00:00', NULL, 1, '', 0, 0), (2, '2025-03-01 11:00:00', NULL, 1, '', 0, 0), (3, '2025-03-02 09:00:00', NULL, 1, '', 0, 0),
                   (4, '2025-03-02 12:00:00', NULL, 1, '', 0, 0), (5, '2025-03-03 15:00:00', NULL, 1, '', 0, 0)");
        $pdo->exec("INSERT INTO sales_items (sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location)
            VALUES (1, 1, 1, 2000, 8000, 11200, 0, 0, 1), (1, 1, 2, 1000, 8000, 11200, 0, 0, 2), (2, 2, 1, 500, 10, 25, 0, 0, 1), (3, 2, 1, 500, 10, 25, 0, 0, 2),
                   (4, 1, 1, 1000, 8000, 11200, 0, 0, 3), (5, 1, 1, 3000, 8000, 11200, 0, 0, 5)");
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

    private static function format(): Report_format
    {
        return new Report_format(['currency_symbol' => '₱', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A']);
    }

    /** ₱1,234.56 -> 123456 (– -> null) */
    private static function centavos(string $text): ?int
    {
        $text = trim($text);
        if ($text === '–' || $text === '') {
            return null;
        }
        $negative = str_contains($text, '-');
        $digits = (int) preg_replace('/\D/', '', $text);

        return $negative ? -$digits : $digits;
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

    /** A sales answer as the engine gives it: a row a day, the summary */
    private static function sales_answer(array $days, ?array $summary = null): array
    {
        $rows = [];
        foreach ($days as $date => [$subtotal, $profit, $count]) {
            $rows[] = ['sale_date' => $date, 'sales' => $count, 'quantity' => 1, 'subtotal' => $subtotal, 'tax' => 0, 'total' => $subtotal, 'cost' => $subtotal - $profit, 'profit' => $profit];
        }
        $summary ??= ['subtotal' => array_sum(array_column($rows, 'subtotal')), 'cost' => array_sum(array_column($rows, 'cost')), 'profit' => array_sum(array_column($rows, 'profit'))];

        return ['rows' => $rows, 'summary' => $summary + ['tax' => 0, 'total' => $summary['subtotal']]];
    }

    /** The cards' table of the branches: each column of the branches (and Other) adds up to the footer's */
    private function assertTheBranchesAddUp(string $html, int $mixed = 0): array
    {
        $rows = self::table_rows($html, 'rpos-rc-branches');
        $foot = array_pop($rows);
        $this->assertSame('All locations', $foot[0]);
        foreach ([1 => 'sales', 3 => 'transactions', 5 => 'profit'] as $col => $what) {
            $sum = array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$col]), $rows));
            $this->assertSame((int) self::centavos($foot[$col]) + ($col === 3 ? $mixed : 0), $sum, $what . ' of the branches add up to the whole');
        }
        $shares = array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[2]), $rows));
        $this->assertSame(1000, $shares, 'the shares add up to 100.0%');

        return [$rows, $foot];
    }

    // ---------------------------------------------------------------------------------------------- the rules

    public function test_which_branches_and_their_colours(): void
    {
        $sold = [['location_id' => 1, 'deleted' => 0], ['location_id' => 2, 'deleted' => 0], ['location_id' => 3, 'deleted' => 1], ['location_id' => 5, 'deleted' => 0], ['location_id' => 9, 'deleted' => 1]];
        $plan = Report_branches::plan([1 => 'Main', 2 => 'Annex', 4 => 'Store room', 5 => 'Mall'], $sold);
        $this->assertSame([['id' => 1, 'name' => 'Main', 'slot' => 1], ['id' => 2, 'name' => 'Annex', 'slot' => 2], ['id' => 5, 'name' => 'Mall', 'slot' => 3]], $plan['branches'], 'the store room never sold');
        $this->assertSame([3, 9], $plan['others'], 'deleted, or no longer a location: Other');
        // another person, two of the branches: the same colours (the place in the shop, not in their list)
        $two = Report_branches::plan([2 => 'Annex', 5 => 'Mall'], $sold);
        $this->assertSame([2, 3], array_column($two['branches'], 'slot'));
        $this->assertSame([1, 3, 9], $two['others'], 'Main is not theirs');
        $this->assertNull(Report_branches::plan([1 => 'Main', 4 => 'Store room'], $sold), 'one branch that sells: nothing changes');
        // lines cross: every pair of up to 4 colours passes the validator's all-pairs check; 5 and more the 8 in order
        $this->assertSame([1, 2, 3], Report_branches::slots(3));
        $this->assertSame([1, 4, 5, 6], Report_branches::slots(4));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], Report_branches::slots(6));
        $nine = [];
        foreach (range(1, 9) as $id) {
            $nine[] = ['location_id' => $id, 'deleted' => 0];
        }
        $all = Report_branches::plan(array_combine(range(1, 9), array_map(static fn (int $i): string => 'B' . $i, range(1, 9))), $nine);
        $this->assertSame('other', $all['branches'][8]['slot'], 'a 9th branch is never a new hue');
        $this->assertSame('rpos-rc-other', Report_charts::slot_class('other'));
    }

    public function test_reconcile_and_shares_add_up(): void
    {
        $this->assertSame([1 => 100, 2 => 200], Report_branches::reconcile(300, [1 => 100, 2 => 200]), 'whole quantities: as they are');
        $this->assertSame([1 => 100, 2 => 199], Report_branches::reconcile(299, [1 => 100, 2 => 200]), 'a centavo of rounding: the largest branch');
        $this->assertSame([1 => 12, 2 => 13], Report_branches::reconcile(25, [1 => 13, 2 => 13]), 'on a tie the first');
        $this->assertSame([1 => 100, 2 => -299], Report_branches::reconcile(-200, [1 => 100, 2 => -300], -1), 'by size, a loss too; Other counted');
        $this->assertSame([147, 477, 376], Report_branches::shares([84086120, 272337678, 214852389]), 'lmt over a year: 14.719, 47.672, 37.609; the tenth left to the largest remainder');
        $this->assertSame(1000, array_sum(Report_branches::shares([1, 1, 1])));
        $this->assertSame([334, 333, 333], Report_branches::shares([1, 1, 1]));
        $this->assertNull(Report_branches::shares([100, -5]), 'returns at a branch: no share');
        $this->assertNull(Report_branches::shares([0, 0]));
        $this->assertTrue(Report_branches::same_whole(['subtotal' => 5, 'cost' => 2, 'profit' => 3, 'tax' => 1], ['subtotal' => 5, 'cost' => 2, 'profit' => 3]));
        $this->assertFalse(Report_branches::same_whole(['subtotal' => 5, 'cost' => 2, 'profit' => 3], ['subtotal' => 6, 'cost' => 2, 'profit' => 3]));
    }

    public function test_the_sales_dashboard_adds_up_point_by_point(): void
    {
        $branches = [['id' => 1, 'name' => 'FRANCIA', 'slot' => 1], ['id' => 2, 'name' => 'LUCBAN', 'slot' => 2], ['id' => 3, 'name' => '<b>NHA</b>', 'slot' => 3]];
        $f = self::sales_answer(['2026-10-01' => [10000, 3000, 2], '2026-10-02' => [5001, 1000, 1]], ['subtotal' => 15001, 'cost' => 11001, 'profit' => 4000]);
        $l = self::sales_answer(['2026-10-01' => [20000, 6000, 4], '2026-10-03' => [7000, 2000, 2]]);
        $n = self::sales_answer(['2026-10-02' => [3000, 900, 1]]);
        $o = self::sales_answer(['2026-10-03' => [1000, 100, 1]]);
        // the whole: a centavo less on the 2nd than its locations (rounding), one sale at two branches on the 1st
        $all = self::sales_answer(['2026-10-01' => [30000, 9000, 5], '2026-10-02' => [8000, 1900, 2], '2026-10-03' => [8000, 2100, 3]],
            ['subtotal' => 46000, 'cost' => 33000, 'profit' => 13000]);
        $b = new Report_branches($branches, $all, [1 => $f, 2 => $l, 3 => $n], [], [$o]);
        $html = (new Report_dashboard('sales', $all, self::format(), '/table', $b))->html();
        foreach (['Sales and profit', 'Sales by branch', 'Branches side by side', 'Transactions'] as $title) {
            $this->assertStringContainsString('<h3>' . $title . '</h3>', $html);
        }
        $this->assertLessThan(strpos($html, '<h3>Sales by branch</h3>'), strpos($html, '<h3>Sales and profit</h3>'), 'the accumulated trend first, as it was');
        [$rows] = $this->assertTheBranchesAddUp($html, 1);
        $this->assertSame(['FRANCIA', 'LUCBAN', '<b>NHA</b>', 'Other locations'], array_column($rows, 0), 'the shop\'s order, then Other; names as text');
        $this->assertStringNotContainsString('<b>NHA</b>', $html);
        $this->assertStringContainsString('1 sale had items from two or more locations', $html);
        // the lines: each point's branches and Other add up to the point
        $points = self::table_rows($html, 'rpos-rc-figures-table');
        $total = array_pop($points);
        $this->assertSame('Total', $total[0]);
        foreach ([...$points, $total] as $p) {
            $cells = array_map(static fn (string $c): int => (int) self::centavos($c), array_slice($p, 1));
            $whole = array_pop($cells);
            $this->assertSame($whole, array_sum($cells), $p[0] . ': the branches add up to all locations');
        }
        $this->assertSame(46000, (int) self::centavos(end($total)));
        $this->assertStringContainsString('class="rpos-rc-trend rpos-rc-lines is-named"', $html, '4 lines or fewer: named at their ends');
        $this->assertSame(4, substr_count($html, 'class="rpos-rc-end-label"'));
        $lines = substr($html, (int) strpos($html, 'rpos-rc-lines'), (int) strpos($html, '<h3>Branches side by side</h3>') - (int) strpos($html, 'rpos-rc-lines'));
        $this->assertSame(4, substr_count($lines, '<path class="rpos-rc-line rpos-rc-'), 'three branches and Other');
        $this->assertStringContainsString('class="rpos-rc-line rpos-rc-other"', $html);
        $this->assertStringContainsString('data-rpos-tip="10/01/2026' . "\n" . 'FRANCIA ₱100.00' . "\n" . 'LUCBAN ₱200.00', $html, 'every line at a point in its tip, a line each');
    }

    public function test_five_lines_are_not_named_and_a_split_adds_up(): void
    {
        $series = [];
        foreach (range(1, 5) as $i) {
            $series[] = ['name' => 'B' . $i, 'slot' => $i, 'values' => [$i * 100, $i * 50], 'text' => (string) $i];
        }
        $lines = Report_charts::lines($series, [['label' => 'a', 'tip' => 'a'], ['label' => 'b', 'tip' => 'b']], static fn (int $v): string => (string) $v);
        $this->assertStringNotContainsString('rpos-rc-end-label', $lines, 'past 4 lines the legend and the tips name them');
        $this->assertStringContainsString('class="rpos-rc-trend rpos-rc-lines"', $lines);
        // the names at the ends never sit on each other, and stay inside the plot
        $placed = Report_charts::spread([50.0, 50.0, 51.0, 99.0], Report_charts::LABEL_GAP);
        $sorted = $placed;
        sort($sorted);
        for ($i = 1; $i < count($sorted); $i++) {
            $this->assertGreaterThanOrEqual(Report_charts::LABEL_GAP - 0.001, $sorted[$i] - $sorted[$i - 1]);
        }
        $this->assertLessThanOrEqual(100.0, max($placed));
        $this->assertGreaterThanOrEqual(0.0, min($placed));
        // a breakdown: each of the largest rows split by branch, the parts adding up to the row
        $row = static fn (string $c, int $s): array => ['category' => $c, 'quantity' => 1, 'subtotal' => $s, 'tax' => 0, 'total' => $s, 'cost' => 0, 'profit' => $s];
        $branches = [['id' => 1, 'name' => 'Main', 'slot' => 1], ['id' => 2, 'name' => 'Annex', 'slot' => 2]];
        $all = ['rows' => [$row('MED', 30001), $row('SUPP', 5000)], 'summary' => ['subtotal' => 35001, 'cost' => 0, 'profit' => 35001]];
        $sales = [1 => self::sales_answer(['2026-10-01' => [20001, 20001, 3]]), 2 => self::sales_answer(['2026-10-01' => [15000, 15000, 2]])];
        $own = [1 => ['rows' => [$row('MED', 20001)]], 2 => ['rows' => [$row('MED', 10001), $row('SUPP', 5000)]]];
        $b = new Report_branches($branches, self::sales_answer(['2026-10-01' => [35001, 35001, 5]]), $sales, $own);
        $html = (new Report_dashboard('categories', $all, self::format(), '/table', $b))->html();
        $this->assertStringContainsString('<h3>Categories by branch</h3>', $html);
        $this->assertLessThan(strpos($html, '<h3>What earns the profit</h3>'), strpos($html, '<h3>Branches side by side</h3>'), 'the branches first, the accumulated cards as they were');
        $this->assertTheBranchesAddUp($html);
        $split = self::table_rows($html, 'rpos-rc-figures-table');
        $this->assertSame(['MED', '₱200.00', '₱100.01', '₱300.01'], $split[0], 'a centavo of rounding (20,001 + 10,001 of 30,001): the largest branch gives it back');
        foreach ($split as $r) {
            $this->assertSame((int) self::centavos($r[3]), (int) self::centavos($r[1]) + (int) self::centavos($r[2]), $r[0]);
        }
        $this->assertSame(3, substr_count($html, 'class="rpos-rc-split-part '), 'MED at both, SUPP at the Annex only');
        // no branches: the dashboard as it was
        $plain = (new Report_dashboard('categories', $all, self::format(), '/table'))->html();
        $this->assertStringNotContainsString('Branches side by side', $plain);
        $this->assertStringNotContainsString('rpos-rc-split', $plain);
    }

    // ---------------------------------------------------------------------------------------------- with the engine

    private function page(string $report, int $person = 1): Report_page
    {
        if (self::$pdo === null) {
            $this->markTestSkipped('no report engine or no pdo_sqlite');
        }

        return new Report_page($report, new Report_branches_test_db(self::$pdo), $person, [
            'db' => self::$file, 'binary' => self::engine(), 'snapshots' => self::$dir . '/snapshots', 'now' => '2025-03-03 18:00:00',
        ]);
    }

    public function test_the_engines_figures_per_branch_add_up(): void
    {
        $html = $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']);
        [$rows, $foot] = $this->assertTheBranchesAddUp($html, 1);
        // Main: 2 x 112.00 and half a cotton (0.125, alone 0.13); Annex: 112.00 and the other half (0.13); together the two
        // halves are 0.25: the largest branch, Main, gives the centavo back. Old (deleted) and the Mall (not Ana's): Other
        $this->assertSame(['Main', 'Annex', 'Other locations'], array_column($rows, 0), 'the store room never sold');
        $this->assertSame(['₱224.12', '₱112.13', '₱448.00'], array_column($rows, 1));
        $this->assertSame('₱784.25', $foot[1]);
        $this->assertSame(['2', '2', '2'], array_column($rows, 3), 'the sale at Main and the Annex counts at both');
        $this->assertSame('5', $foot[3]);
        $this->assertStringContainsString('1 sale had items from two or more locations', $html);
        // the engine writes a count at the quantity decimals (3 here: 5 sales are 5000); the accumulated cards count 5 too
        $this->assertStringContainsString('<div><dt>Transactions</dt><dd>5</dd></div>', $html);
        // what Annex shows when it is chosen is what its row says
        $annex = $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-03', 'complete', '2', '0']);
        $this->assertStringContainsString('<span class="radiance-stat-value">₱112.13</span>', $annex);
        $this->assertStringNotContainsString('Branches side by side', $annex, 'one location chosen: nothing changes');
        // a breakdown: its rows split by branch, each adding up to its accumulated row
        $items = $this->page('graphical_summary_items')->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']);
        $this->assertTheBranchesAddUp($items, 1);
        $split = self::table_rows($items, 'rpos-rc-figures-table');
        $this->assertSame(['Paracetamol', '₱224.00', '₱112.00', '₱448.00', '₱784.00'], $split[0]);
        $this->assertSame(['Cotton', '₱0.12', '₱0.13', '₱0.00', '₱0.25'], $split[1]);
        // one branch that sells (Carla), the taxes (OSPOS reads every location there): as they were
        $this->assertStringNotContainsString('Branches side by side', $this->page('graphical_summary_sales', 3)->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']));
        $taxes = $this->page('graphical_summary_taxes')->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']);
        $this->assertStringNotContainsString('Branches side by side', $taxes);
    }
}

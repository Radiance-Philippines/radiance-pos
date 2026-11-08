<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The branches side by side on the graphical reports (#114; owner, 2026-10-25: "pede ba na ma compare ko ito sa ibang
 * branch??? kapag naka pili ang lahat. accumalated + yung isa isa branch"): modules/reports/Report_branches.php, its cards
 * in Report_dashboard, the marks in Report_charts, the engine runs in Report_page.
 * - which branches a person sees (their own locations that sell), each in its colour by its place in the shop, never by
 *   rank, and for everyone the same; none at all when a location not theirs (or deleted) sold in the period (owner,
 *   2026-10-26: "no comparison at all");
 * - every figure adds up to the accumulated one to the centavo: the tables, each point of the lines, each split row,
 *   the shares to 100.0%; the engine's rounding (a quantity with decimals, taxes to 4 decimals) goes to the largest
 *   branch;
 * - a sale with lines at two branches counts at both, and the page says so;
 * - with the real engine on a shop file: rounding, a mixed sale, the taxes by the lines' branches, the sales taxes and
 *   the payments of a sale at two branches by its shares (the cut centavo to the largest), a person with one branch,
 *   one location chosen, a deleted or another person's location that sold in the period, the expenses (no location).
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

    /** as modules/db Db: the connection (core/Support keeps super's id per connection) */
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
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        foreach (self::config() as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $person = $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments)
            VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '')");
        foreach ([[1, 'Ana', 'Owner'], [3, 'Carla', 'Clerk']] as $p) {
            $person->execute($p);
        }
        $pdo->exec("INSERT INTO employees (username, password, person_id) VALUES ('ana', '-', 1), ('carla', '-', 3)");
        // Main, Annex and the Mall sell; Old sold and was deleted; the store room never sold
        $pdo->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'Main', 0), (2, 'Annex', 0), (3, 'Old', 1), (4, 'Store room', 0), (5, 'Mall', 0)");
        $pdo->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_reports', 'module_reports_desc', 50, 'reports'), ('module_sales', 'module_sales_desc', 70, 'sales')");
        $pdo->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('reports', 'reports', NULL), ('reports_sales', 'reports', NULL), ('reports_sales_all', 'reports', NULL), ('sales', 'sales', NULL),
            ('sales_Main', 'sales', 1), ('sales_Annex', 'sales', 2), ('sales_Store room', 'sales', 4), ('sales_Mall', 'sales', 5)");
        // Ana: sees the whole shop's sales (#96: "See the whole shop's sales"; she was person 1, which counted as super
        // before #124 made super the account named "super" alone), Main, the Annex and the store room, not the Mall;
        // Carla: Main and the store room (one branch that sells), her own sales only
        $pdo->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('reports', 1, 'home'), ('reports_sales', 1, '--'), ('reports_sales_all', 1, '--'), ('sales', 1, 'home'),
            ('sales_Main', 1, '--'), ('sales_Annex', 1, '--'), ('sales_Store room', 1, '--'),
            ('reports', 3, 'home'), ('reports_sales', 3, '--'), ('sales', 3, 'home'), ('sales_Main', 3, '--'), ('sales_Store room', 3, '--')");
        $pdo->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized)
            VALUES (1, 'Paracetamol', 'MED', '', 8000, 11200, 0, 0), (2, 'Cotton', 'SUPP', '', 10, 25, 0, 0)");
        // 1 at Main and the Annex in one sale; 2 half a cotton (0.125) at Main, 3 the same at the Annex: each rounds up
        // alone, not together; 4 at Old (before the period), 5 at the Mall (after it)
        $pdo->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, sale_status, sale_type)
            VALUES (1, '2025-03-01 10:00:00', NULL, 1, '', 0, 0), (2, '2025-03-01 11:00:00', NULL, 1, '', 0, 0), (3, '2025-03-02 09:00:00', NULL, 1, '', 0, 0),
                   (4, '2025-02-20 12:00:00', NULL, 1, '', 0, 0), (5, '2025-03-03 15:00:00', NULL, 1, '', 0, 0)");
        $pdo->exec("INSERT INTO sales_items (sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location)
            VALUES (1, 1, 1, 2000, 8000, 11200, 0, 0, 1), (1, 1, 2, 1000, 8000, 11200, 0, 0, 2), (2, 2, 1, 500, 10, 25, 0, 0, 1), (3, 2, 1, 500, 10, 25, 0, 0, 2),
                   (4, 1, 1, 1000, 8000, 11200, 0, 0, 3), (5, 1, 1, 3000, 8000, 11200, 0, 0, 5)");
        // the line taxes to 4 decimals: 24.0050 at Main and 12.0050 at the Annex round up alone (24.01 + 12.01), not together (36.01)
        $pdo->exec("INSERT INTO sales_items_taxes (sale_id, item_id, line, name, percent, tax_type, item_tax_amount)
            VALUES (1, 1, 1, 'VAT', 120000, 0, 240050), (1, 1, 2, 'VAT', 120000, 0, 120050), (4, 1, 1, 'VAT', 120000, 0, 120000), (5, 1, 1, 'VAT', 120000, 0, 360000)");
        // the sale at both branches is paid 100.00 cash and 236.00 GCash: two thirds of it is Main's (224.00 of 336.00)
        $pdo->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, payment_time)
            VALUES (1, 'Cash', 10000, 0, 0, '2025-03-01 10:00:00'), (1, 'GCash', 23600, 0, 0, '2025-03-01 10:00:00'), (2, 'Cash', 13, 0, 0, '2025-03-01 11:00:00'),
                   (3, 'Cash', 13, 0, 0, '2025-03-02 09:00:00'), (4, 'Cash', 11200, 0, 0, '2025-02-20 12:00:00'), (5, 'Cash', 33600, 0, 0, '2025-03-03 15:00:00')");
        $pdo->exec("INSERT INTO tax_categories (tax_category_id, tax_category, tax_group_sequence, deleted) VALUES (1, 'Regular', 0, 0)");
        $pdo->exec("INSERT INTO tax_jurisdictions (jurisdiction_id, jurisdiction_name, tax_group, tax_type, reporting_authority) VALUES (1, 'Philippines', 'VAT', 0, 'BIR')");
        $pdo->exec("INSERT INTO sales_taxes (sale_id, jurisdiction_id, tax_category_id, tax_type, tax_group, sale_tax_basis, sale_tax_amount, name, tax_rate)
            VALUES (1, 1, 1, 0, 'VAT', 3360000, 360100, 'VAT', 120000), (5, 1, 1, 0, 'VAT', 3360000, 360000, 'VAT', 120000)");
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

    /**
     * A table of the branches (class rpos-rc-branches): each of the money columns $cols adds up to the footer's, the
     * transactions column (if any) to it plus the sales counted at two branches, the shares to 100.0%
     * @param list<int> $cols
     */
    private function assertTheBranchesAddUp(string $html, array $cols = [1, 5], ?int $count = 3, ?int $share = 2, int $mixed = 0): array
    {
        $rows = self::table_rows($html, 'rpos-rc-branches');
        $foot = array_pop($rows);
        $this->assertSame('All locations', $foot[0]);
        foreach ($cols as $col) {
            $sum = array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$col]), $rows));
            $this->assertSame((int) self::centavos($foot[$col]), $sum, 'column ' . $col . ' of the branches adds up to the whole');
        }
        if ($count !== null) {
            $this->assertSame((int) self::centavos($foot[$count]) + $mixed, array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$count]), $rows)), 'the transactions');
        }
        if ($share !== null) {
            $this->assertSame(1000, array_sum(array_map(static fn (array $r): int => (int) self::centavos($r[$share]), $rows)), 'the shares add up to 100.0%');
        }

        return [$rows, $foot];
    }

    /** Every split row's branches (all the cells between its name and its last) add up to its last, the accumulated one */
    private function assertTheSplitsAddUp(array $rows): void
    {
        foreach ($rows as $r) {
            $cells = array_map(static fn (string $c): int => (int) self::centavos($c), array_slice($r, 1));
            $whole = array_pop($cells);
            $this->assertSame($whole, array_sum($cells), $r[0] . ': the branches add up to all locations');
        }
    }

    // ---------------------------------------------------------------------------------------------- the rules

    public function test_which_branches_and_their_colours(): void
    {
        $sold = [['location_id' => 1, 'deleted' => 0], ['location_id' => 2, 'deleted' => 0], ['location_id' => 3, 'deleted' => 1, 'location_name' => 'Old'], ['location_id' => 5, 'deleted' => 0], ['location_id' => 9, 'deleted' => 1, 'location_name' => null]];
        $plan = Report_branches::plan([1 => 'Main', 2 => 'Annex', 4 => 'Store room', 5 => 'Mall'], $sold);
        // the store room never sold; Old is archived (#123) and shown, named so; 9 is no longer a location at all
        $this->assertSame([['id' => 1, 'name' => 'Main', 'slot' => 1, 'archived' => false], ['id' => 2, 'name' => 'Annex', 'slot' => 2, 'archived' => false],
            ['id' => 3, 'name' => 'Old (archived)', 'slot' => 3, 'archived' => true], ['id' => 5, 'name' => 'Mall', 'slot' => 4, 'archived' => false],
            ['id' => 9, 'name' => '#9 (archived)', 'slot' => 5, 'archived' => true]], $plan['branches']);
        $this->assertSame([], $plan['others'], 'every active location that sold is Ana\'s');
        // another person, two of the branches: the same colours (the place in the shop, not in their list); Main is not
        // theirs: when it sold in the period, no comparison
        $two = Report_branches::plan([2 => 'Annex', 5 => 'Mall'], $sold);
        $this->assertSame([2, 3, 4, 5], array_column($two['branches'], 'slot'));
        $this->assertSame([1], $two['others']);
        // without the whole shop's sales an archived branch is neither shown nor in the way
        $this->assertNull(Report_branches::plan([1 => 'Main', 4 => 'Store room'], $sold, false), 'one branch that sells: nothing changes');
        $this->assertSame([1, 2, 4], array_column(Report_branches::plan([1 => 'Main', 2 => 'Annex', 5 => 'Mall'], $sold, false)['branches'], 'slot'));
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
        $this->assertSame([1 => 100, 2 => -301], Report_branches::reconcile(-201, [1 => 100, 2 => -300]), 'by size, a loss too');
        $this->assertSame([147, 477, 376], Report_branches::shares([84086120, 272337678, 214852389]), 'lmt over a year: 14.719, 47.672, 37.609; the tenth left to the largest remainder');
        $this->assertSame(1000, array_sum(Report_branches::shares([1, 1, 1])));
        $this->assertSame([334, 333, 333], Report_branches::shares([1, 1, 1]));
        $this->assertNull(Report_branches::shares([100, -5]), 'returns at a branch: no share');
        $this->assertNull(Report_branches::shares([0, 0]));
        $this->assertTrue(Report_branches::same_whole(['total' => 5, 'cost' => 2, 'profit' => 3, 'tax' => 1], ['total' => 5, 'cost' => 2, 'profit' => 3]));
        $this->assertFalse(Report_branches::same_whole(['total' => 5, 'cost' => 2, 'profit' => 3], ['total' => 6, 'cost' => 2, 'profit' => 3]));
    }

    public function test_the_sales_dashboard_adds_up_point_by_point(): void
    {
        $branches = [['id' => 1, 'name' => 'FRANCIA', 'slot' => 1], ['id' => 2, 'name' => 'LUCBAN', 'slot' => 2], ['id' => 3, 'name' => '<b>NHA</b>', 'slot' => 3]];
        $f = self::sales_answer(['2026-10-01' => [10000, 3000, 2], '2026-10-02' => [5001, 1000, 1]], ['subtotal' => 15001, 'cost' => 11001, 'profit' => 4000]);
        $l = self::sales_answer(['2026-10-01' => [20000, 6000, 4], '2026-10-03' => [7000, 2000, 2]]);
        $n = self::sales_answer(['2026-10-02' => [3000, 900, 1]]);
        // the whole: a centavo less on the 2nd than its branches (rounding), one sale at two branches on the 1st
        $all = self::sales_answer(['2026-10-01' => [30000, 9000, 5], '2026-10-02' => [8000, 1900, 2], '2026-10-03' => [7000, 2000, 2]],
            ['subtotal' => 45000, 'cost' => 32101, 'profit' => 12899]);
        $b = new Report_branches($branches, $all, [1 => $f, 2 => $l, 3 => $n]);
        $html = (new Report_dashboard('sales', $all, self::format(), '/table', $b))->html();
        foreach (['Sales and profit', 'Sales by branch', 'Branches side by side', 'Transactions'] as $title) {
            $this->assertStringContainsString('<h3>' . $title . '</h3>', $html);
        }
        $this->assertLessThan(strpos($html, '<h3>Sales by branch</h3>'), strpos($html, '<h3>Sales and profit</h3>'), 'the accumulated trend first, as it was');
        [$rows] = $this->assertTheBranchesAddUp($html, [1, 5], 3, 2, 1);
        $this->assertSame(['FRANCIA', 'LUCBAN', '<b>NHA</b>'], array_column($rows, 0), 'the shop\'s order; names as text');
        $this->assertSame(['₱150.01', '₱269.99', '₱30.00'], array_column($rows, 1), 'LUCBAN, the largest, gives the centavo back');
        $this->assertStringNotContainsString('<b>NHA</b>', $html);
        $this->assertStringNotContainsString('Other locations', $html);
        $this->assertStringContainsString('1 sale had items from two or more branches', $html);
        // the lines: each point's branches add up to the point
        $points = self::table_rows($html, 'rpos-rc-figures-table');
        $total = array_pop($points);
        $this->assertSame('Total', $total[0]);
        $this->assertTheSplitsAddUp([...$points, $total]);
        $this->assertSame(45000, (int) self::centavos(end($total)));
        $this->assertStringContainsString('class="rpos-rc-trend rpos-rc-lines is-named"', $html, '4 lines or fewer: named at their ends');
        $this->assertSame(3, substr_count($html, 'class="rpos-rc-end-label"'));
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
        $this->assertTheSplitsAddUp($split);
        $this->assertSame(3, substr_count($html, 'class="rpos-rc-split-part '), 'MED at both, SUPP at the Annex only');
        // no branches: the dashboard as it was
        $plain = (new Report_dashboard('categories', $all, self::format(), '/table'))->html();
        $this->assertStringNotContainsString('Branches side by side', $plain);
        $this->assertStringNotContainsString('rpos-rc-split', $plain);
    }

    public function test_payments_find_their_groups_in_the_shops_language(): void
    {
        // the engine writes the groups in the shop's language (core/Reports::labels): a Tagalog shop's payments
        $reload = new ReflectionProperty(Lang::class, 'loaded');
        Lang::use('tl-PH');
        $reload->setValue(null, []);
        foreach (['reports', 'sales', 'rpos_reports'] as $file) {
            Lang::load($file);
        }
        try {
            $rows = [['trans_group' => 'Benta', 'trans_type' => 'Return (isinauli)', 'trans_sales' => 2, 'trans_amount' => -5000, 'trans_payments' => 0, 'trans_refunded' => 0, 'trans_due' => 0],
                ['trans_group' => 'Mga bayad', 'trans_type' => 'Cash', 'trans_sales' => 9, 'trans_amount' => 90000, 'trans_payments' => 95000, 'trans_refunded' => 5000, 'trans_due' => 0]];
            $html = (new Report_dashboard('payments', ['rows' => $rows], self::format(), ''))->html();
            $this->assertStringContainsString('<h3>' . Lang::line('rpos_reports_chart_paid_how') . '</h3>', $html);
            $this->assertStringContainsString('₱900.00', $html);
            $this->assertStringContainsString(Lang::line('rpos_reports_chart_returns'), $html);
        } finally {
            Lang::use('en-US');
            $reload->setValue(null, []);
            foreach (['reports', 'sales', 'receivings', 'common', 'bootstrap_tables', 'datepicker', 'rpos_table', 'radiance', 'error', 'rpos_reports', 'module'] as $file) {
                Lang::load($file);
            }
        }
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
        $period = ['2025-03-01', '2025-03-02', 'complete', 'all', '0'];
        $html = $this->page('graphical_summary_sales')->html($period);
        [$rows, $foot] = $this->assertTheBranchesAddUp($html, [1, 5], 3, 2, 1);
        // Main: 2 x 112.00 and half a cotton (0.125, alone 0.13); the Annex: 112.00 and the other half (0.13); together
        // the two halves are 0.25: the largest branch, Main, gives the centavo back
        $this->assertSame(['Main', 'Annex'], array_column($rows, 0), 'the store room never sold');
        $this->assertSame(['₱224.12', '₱112.13'], array_column($rows, 1));
        $this->assertSame('₱336.25', $foot[1]);
        $this->assertSame(['2', '2'], array_column($rows, 3), 'the sale at Main and the Annex counts at both');
        $this->assertSame('3', $foot[3]);
        $this->assertStringContainsString('1 sale had items from two or more branches', $html);
        // the engine writes a count at the quantity decimals (3 here: 3 sales are 3000); the accumulated cards count 3 too
        $this->assertStringContainsString('<div><dt>Transactions</dt><dd>3</dd></div>', $html);
        // what the Annex shows when it is chosen is what its row says
        $annex = $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-02', 'complete', '2', '0']);
        $this->assertStringContainsString('<span class="radiance-stat-value">₱112.13</span>', $annex);
        $this->assertStringNotContainsString('Branches side by side', $annex, 'one location chosen: nothing changes');
        // a breakdown: its rows split by branch, each adding up to its accumulated row
        $items = $this->page('graphical_summary_items')->html($period);
        $this->assertTheBranchesAddUp($items, [1, 5], 3, 2, 1);
        $split = self::table_rows($items, 'rpos-rc-figures-table');
        $this->assertSame(['Paracetamol', '₱224.00', '₱112.00', '₱336.00'], $split[0]);
        $this->assertSame(['Cotton', '₱0.12', '₱0.13', '₱0.25'], $split[1]);
        // the owner, 2026-10-26: someone without every location that sold in the period gets no comparison at all
        $this->assertStringNotContainsString('Branches side by side', $this->page('graphical_summary_sales')->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']), 'the Mall sold on the 3rd: not Ana\'s');
        // Old, archived (#123), sold in February: one of the branches then, named so (and not one before or after)
        $feb = $this->page('graphical_summary_sales')->html(['2025-02-01', '2025-03-02', 'complete', 'all', '0']);
        [$rows] = $this->assertTheBranchesAddUp($feb, [1, 5], 3, 2, 1);
        $this->assertSame(['Main', 'Annex', 'Old (archived)'], array_column($rows, 0));
        $this->assertSame('₱112.00', $rows[2][1]);
        // and Main keeps its own: Old's sale is never handed to the largest branch as if it were rounding (#124: the
        // archived branches follow the report's scope, the whole shop's here, not a second reading of who is super)
        $this->assertSame(['₱224.12', '₱112.13', '₱112.00'], array_column($rows, 1));
        $this->assertSame(['2', '2', '1'], array_column($rows, 3));
        $this->assertStringNotContainsString('Old (archived)', $html, 'it did not sell in March');
        $this->assertStringNotContainsString('Tax by branch', $this->page('graphical_summary_taxes')->html(['2025-03-01', '2025-03-03', 'complete', 'all', '0']));
        $this->assertStringNotContainsString('Branches side by side', $this->page('graphical_summary_sales', 3)->html($period), 'Carla: one branch that sells');
        $this->assertStringNotContainsString('Other locations', $html);
    }

    public function test_taxes_sales_taxes_and_payments_by_branch_add_up(): void
    {
        $period = ['2025-03-01', '2025-03-02', 'complete', 'all', '0'];
        // a line's tax is the branch's that sold it: 24.0050 at Main and 12.0050 at the Annex each round up alone (24.01 +
        // 12.01), the whole to 36.01: the largest, Main, gives the centavo back; the sales taxed and the totals exactly
        $taxes = $this->page('graphical_summary_taxes')->html($period);
        foreach (['Tax by branch', 'Tax by rate and branch', 'Sales taxed'] as $title) {
            $this->assertStringContainsString('<h3>' . $title . '</h3>', $taxes);
        }
        $this->assertStringNotContainsString('Branches side by side', $taxes, 'the taxes: their own figures by branch');
        [$rows, $foot] = $this->assertTheBranchesAddUp($taxes, [1, 2, 3], null, 4);
        // (with the cotton, no tax: 0.125 at each, 0.25 together, the centavo back from Main too)
        // the tax inside the price (owner, 2026-11-08, C-042): Subtotal net of it, Total what was paid; each column rounds
        // its own sum (the Annex: 100.125 + 12.005 = 112.13, shown 100.13 + 12.01)
        $this->assertSame([['Main', '₱200.12', '₱24.00', '₱224.12', '66.6%'], ['Annex', '₱100.13', '₱12.01', '₱112.13', '33.4%']], $rows);
        $this->assertSame(['All locations', '₱300.25', '₱36.01', '₱336.25', '100.0%'], $foot);
        $this->assertStringContainsString('a centavo of rounding goes to the largest branch', $taxes);
        $this->assertTheSplitsAddUp(self::table_rows($taxes, 'rpos-rc-figures-table'));
        // the sales taxes are the sale's: the sale at both branches by their shares of it (224 : 112), what the cut
        // parts leave to the largest
        $sales_taxes = $this->page('graphical_summary_sales_taxes')->html($period);
        $this->assertStringContainsString('<h3>Tax by jurisdiction and branch</h3>', $sales_taxes);
        [$rows, $foot] = $this->assertTheBranchesAddUp($sales_taxes, [1], null, 2);
        $this->assertSame(['₱24.01', '₱12.00'], array_column($rows, 1));
        $this->assertSame('₱36.01', $foot[1]);
        $this->assertStringContainsString('is split by each branch&#039;s share of the sale', $sales_taxes);
        // payments: 100.00 cash and 236.00 GCash of the sale at both, by its shares; the cut centavo to Main
        $payments = $this->page('graphical_summary_payments')->html($period);
        $this->assertTheBranchesAddUp($payments, [1, 5], 3, 2, 1);
        $this->assertStringContainsString('<h3>Payment types by branch</h3>', $payments);
        $split = self::table_rows($payments, 'rpos-rc-figures-table');
        $this->assertSame([['GCash', '₱157.34', '₱78.66', '₱236.00'], ['Cash', '₱66.80', '₱33.46', '₱100.26']], $split);
        $this->assertTheSplitsAddUp($split);
        $this->assertStringContainsString('the centavo left over goes to its largest branch', $payments);
        // expenses: the report is the whole shop's, said in one line (#211: a branch's own come off in its After expenses)
        $expenses = $this->page('graphical_summary_expenses_categories')->html(['2025-03-01', '2025-03-02', '0', 'all', '0']);
        $this->assertStringContainsString('This is the whole shop&#039;s expenses: every branch&#039;s and the shop-wide ones together.', $expenses);
        $this->assertStringNotContainsString('the whole shop&#039;s expenses', $this->page('graphical_summary_expenses_categories', 3)->html(['2025-03-01', '2025-03-02', '0', 'all', '0']), 'Carla has one branch: nothing to say');
    }
}

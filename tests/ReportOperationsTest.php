<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;

/*
 * The operations heatmap (#112; owner, 2026-10-25: "mag add ng operational heatmap. para sa suggested opening and closing
 * time. i sama ang historical data."): modules/reports/Report_operations.php (the reading, the grid, the suggestion),
 * Report_operations_page.php (the page, its print and CSV), its grant (Report_catalog, migrations/0019) and the Home
 * tile (Home_dashboard::panels).
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/reports/Report_catalog.php';
require_once __DIR__ . '/../modules/reports/Report_page.php';
require_once __DIR__ . '/../modules/reports/Report_operations_page.php';
require_once __DIR__ . '/../modules/home/lib/Home_dashboard.php';
if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // as tests/ReportsPageTest.php: whichever loads first sets it
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class ReportOperationsTest extends TestCase
{
    private Db $db;
    private string $file;
    private ?string $cache = null;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('report_operations');
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'branch', 'deleted' => 0]);
        $this->db->insert('items', ['item_id' => 1, 'name' => 'PARACETAMOL', 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 10000,
            'reorder_level' => 0, 'deleted' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'company' => 'Test Pharmacy']);
        Lang::use('en-US');
        foreach (['reports', 'common', 'rpos_reports'] as $file) {
            Lang::load($file);
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
        if ($this->cache !== null) {
            foreach (glob($this->cache . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->cache);
        }
    }

    /**
     * A sale with its lines: [quantity (thousandths), price (centavos), discount (x100), discount type, location]
     * @param list<array{0: int, 1: int, 2?: int, 3?: int, 4?: int}> $lines
     */
    private function sale(int $id, string $time, array $lines, int $status = 0, int $type = 0): void
    {
        $this->db->insert('sales', ['sale_id' => $id, 'sale_time' => $time, 'customer_id' => null, 'employee_id' => 1, 'comment' => '', 'sale_status' => $status, 'sale_type' => $type]);
        foreach ($lines as $i => $l) {
            $this->db->insert('sales_items', ['sale_id' => $id, 'item_id' => 1, 'description' => '', 'line' => $i + 1, 'quantity_purchased' => $l[0], 'item_cost_price' => 500,
                'item_unit_price' => $l[1], 'discount' => $l[2] ?? 0, 'discount_type' => $l[3] ?? 0, 'item_location' => $l[4] ?? 1, 'print_option' => 0]);
        }
    }

    /** read()'s shape from a list of sale times ("Y-m-d H:i"), each 100.00 */
    private static function data(array $times): array
    {
        $minutes = [];
        $hours = [];
        foreach ($times as $t) {
            $d = new DateTimeImmutable($t);
            $m = (int) $d->format('G') * 60 + (int) $d->format('i');
            $k = $d->format('w') . ':' . $m;
            $minutes[$k] ??= [(int) $d->format('w'), $m, 0, 0];
            $minutes[$k][2]++;
            $minutes[$k][3] += 10000000;
            $h = $d->format('Y-m-d') . ':' . $d->format('G');
            $hours[$h] ??= [$d->format('Y-m-d'), (int) $d->format('G'), $m, $m, 0];
            $hours[$h][2] = min($hours[$h][2], $m);
            $hours[$h][3] = max($hours[$h][3], $m);
            $hours[$h][4]++;
        }

        return ['minutes' => array_values($minutes), 'hours' => array_values($hours)];
    }

    // ---------------------------------------------------------------------------------------------- the reading

    public function testCountsCompletedSalesByWeekdayAndHourOverWholeDaysEndingYesterday(): void
    {
        // today is Monday 2026-10-26: the last 90 days are 2026-07-28 .. 2026-10-25
        $this->assertSame(['period' => '90', 'from' => '2026-07-28', 'to' => '2026-10-25', 'days' => 90], Report_operations::period_range('90', '2026-10-26', null));
        $this->sale(1, '2026-10-19 08:15:00', [[2000, 10000], [1000, 5000, 1000]]);          // Mon: 200.00 + 50.00 less 10% = 245.00
        $this->sale(2, '2026-10-19 08:45:59', [[1000, 3333, 1250]]);                          // Mon: 33.33 less 12.5% (4.16625 -> 4.17) = 29.16
        $this->sale(3, '2026-10-19 09:05:00', [[-1000, 10000]], 0, 4);                        // Mon: a return, -100.00
        $this->sale(4, '2026-10-19 10:00:00', [[1000, 10000]], 1, 0);                         // suspended: not counted
        $this->sale(5, '2026-10-19 11:00:00', [[1000, 10000]], 2, 0);                         // canceled: not counted
        $this->sale(6, '2026-10-20 23:30:00', [[3000, 2000, 500, 1, 2]]);                     // Tue, at the branch: 3 x (20.00 - 5.00) = 45.00
        $this->sale(7, '2026-10-26 09:00:00', [[1000, 10000]]);                               // today: not yet
        $this->sale(8, '2026-07-27 09:00:00', [[1000, 10000]]);                               // 91 days back: out
        $this->sale(9, '2026-07-28 09:00:00', [[1000, 10000]]);                               // the first day: in (Tue)
        $this->sale(10, '2026-10-21 14:20:00', [[1000, 1250]], 0, 1);                         // Wed, an invoice: 12.50
        $this->sale(11, '2026-10-21 15:00:00', [[1000, 10000]], 1, 3);                        // a quote: not counted

        $ops = new Report_operations($this->db, null);
        $range = $ops->range('90', '2026-10-26');
        $data = $ops->read($range['from'], $range['to'], null);
        $this->assertFalse($data['cached']);
        $grid = Report_operations::grid($data);
        $this->assertSame(['n' => 2, 'amount' => 27416], $grid['cells'][1][8]);
        $this->assertSame(['n' => 1, 'amount' => -10000], $grid['cells'][1][9]);
        $this->assertSame(['n' => 1, 'amount' => 4500], $grid['cells'][2][23]);
        $this->assertSame(['n' => 1, 'amount' => 10000], $grid['cells'][2][9]);
        $this->assertSame(['n' => 1, 'amount' => 1250], $grid['cells'][3][14]);
        $this->assertSame(['n' => 0, 'amount' => 0], $grid['cells'][1][10]);
        $this->assertSame(6, $grid['n']);
        $this->assertSame(27416 - 10000 + 4500 + 10000 + 1250, $grid['amount']);
        // days with sales per weekday (the averages' divisor): Mon 1, Tue 2 (07-28 and 10-20), Wed 1
        $this->assertSame([1 => 1, 2 => 2, 3 => 1, 4 => 0, 5 => 0, 6 => 0, 7 => 0], $grid['days']);
        $this->assertSame(4, $grid['open_days']);
        $this->assertSame(['n' => 3, 'amount' => 17416], $grid['day_totals'][1]);
        $this->assertSame(0.5, Report_operations::average($grid['cells'][2][23], 'count', $grid['days'][2]));

        // one stock location: the sales with a line there, their lines there
        $branch = Report_operations::grid($ops->read($range['from'], $range['to'], 2));
        $this->assertSame(1, $branch['n']);
        $this->assertSame(['n' => 1, 'amount' => 4500], $branch['cells'][2][23]);
        $this->assertSame(5, Report_operations::grid($ops->read($range['from'], $range['to'], 1))['n']);

        // a year or more reads the lines joined: the same figures (and the sale of 07-27, a Monday at 9, now inside)
        $year = Report_operations::grid($ops->read('2025-10-27', '2026-10-25', null));
        $expected = $grid['cells'];
        $expected[1][9] = ['n' => 2, 'amount' => 0];
        $this->assertSame($expected, $year['cells']);
        $this->assertSame(1, Report_operations::grid($ops->read('2020-01-01', '2026-10-25', 2))['n']);
    }

    public function testAllHistoryStartsAtTheFirstSaleAndAnEmptyShopHasNothing(): void
    {
        $ops = new Report_operations($this->db, null);
        $this->assertNull($ops->range('all', '2026-10-26'), 'no sale at all: nothing to read');
        $this->assertNull(Report_operations::period_range('all', '2026-10-26', '2026-10-26 08:00:00'), 'only today: nothing before today');
        $this->assertSame(0, Report_operations::grid($ops->read('2026-07-28', '2026-10-25', null))['n']);
        $this->sale(1, '2025-01-26 14:38:38', [[1000, 10000]]);
        $this->assertSame(['period' => 'all', 'from' => '2025-01-26', 'to' => '2026-10-25', 'days' => 638], $ops->range('all', '2026-10-26'));
        $this->assertSame('90', Report_operations::period_range('nonsense', '2026-10-26', null)['period']);
    }

    public function testAPeriodIsKeptForTheDayUntilAPastSaleChanges(): void
    {
        $this->cache = sys_get_temp_dir() . '/rpos-ops-test-' . bin2hex(random_bytes(4));
        $this->db->pdo()->exec('CREATE TABLE "ospos_rollup_dirty" ("day" TEXT NOT NULL PRIMARY KEY, "n" INTEGER NOT NULL DEFAULT 1)');
        $this->db->pdo()->exec('CREATE TABLE "ospos_rollup_days" ("day" TEXT NOT NULL PRIMARY KEY, "seq" INTEGER NOT NULL, "built_at" TEXT NOT NULL)');
        $this->sale(1, '2026-10-19 08:15:00', [[1000, 10000]]);
        $ops = new Report_operations($this->db, $this->cache);
        $this->assertFalse($ops->read('2026-07-28', '2026-10-25', null)['cached']);
        $kept = $ops->read('2026-07-28', '2026-10-25', null);
        $this->assertTrue($kept['cached']);
        $this->assertSame(1, Report_operations::grid($kept)['n']);
        // a sale today marks today: the period (to yesterday) is still kept
        $this->db->insert('rollup_dirty', ['day' => '2026-10-26', 'n' => 3]);
        $this->assertTrue($ops->read('2026-07-28', '2026-10-25', null)['cached']);
        // a past sale edited (its day marked): read again, with the change
        $this->sale(2, '2026-10-19 08:30:00', [[1000, 10000]]);
        $this->db->insert('rollup_dirty', ['day' => '2026-10-19', 'n' => 1]);
        $again = $ops->read('2026-07-28', '2026-10-25', null);
        $this->assertFalse($again['cached']);
        $this->assertSame(2, Report_operations::grid($again)['n']);
        // a roll-up build (its days' marks gone, a new seq): read again once, then kept
        $this->db->exec('DELETE FROM {rollup_dirty} WHERE day = :d', ['d' => '2026-10-19']);
        $this->db->insert('rollup_days', ['day' => '2026-10-19', 'seq' => 1, 'built_at' => '2026-10-26 01:00:00']);
        $this->assertFalse($ops->read('2026-07-28', '2026-10-25', null)['cached']);
        $this->assertTrue($ops->read('2026-07-28', '2026-10-25', null)['cached']);
        // a shop file without the roll-ups keeps nothing (the tests' other shops)
        $this->db->pdo()->exec('DROP TABLE "ospos_rollup_days"');
        $this->assertFalse($ops->read('2026-07-28', '2026-10-25', null)['cached']);
        $this->assertFalse($ops->read('2026-07-28', '2026-10-25', null)['cached']);
    }

    // ---------------------------------------------------------------------------------------------- the suggestion

    public function testPercentiles(): void
    {
        $this->assertSame(461.3, round(Report_operations::percentile([455, 462, 464, 468, 470, 472, 475, 480, 485, 490], 10), 1));
        $this->assertSame(1271.0, Report_operations::percentile([1240, 1245, 1250, 1255, 1260, 1262, 1265, 1268, 1270, 1280], 90));
        $this->assertSame(7.0, Report_operations::percentile([7], 90));
        // the minute by which p% have happened: at least p% at or before it
        $this->assertSame(600, Report_operations::histogram_percentile([480 => 1, 600 => 97, 1200 => 2], 2.5));
        $this->assertSame(600, Report_operations::histogram_percentile([480 => 1, 600 => 97, 1200 => 2], 97.5));
        $this->assertSame(1200, Report_operations::histogram_percentile([480 => 1, 600 => 96, 1200 => 3], 97.5));
    }

    public function testOpenAtTheTenthPercentileOfTheFirstSaleCloseAtTheNinetiethOfTheLast(): void
    {
        $times = [];
        $first = ['07:35', '07:42', '07:44', '07:48', '07:50', '07:52', '07:55', '08:00', '08:05', '08:10'];
        $last = ['20:40', '20:45', '20:50', '20:55', '21:00', '21:02', '21:05', '21:08', '21:10', '21:20'];
        // ten Mondays and ten Wednesdays alike: the first and last sale, and a sale every 40 minutes between
        foreach ([3, 5] as $offset) {
            for ($i = 0; $i < 10; $i++) {
                $day = (new DateTimeImmutable('2026-08-0' . $offset))->modify('+' . (7 * $i) . ' days')->format('Y-m-d');
                $times[] = $day . ' ' . $first[$i];
                $times[] = $day . ' ' . $last[$i];
                for ($m = 8 * 60 + 20; $m < 20 * 60 + 30; $m += 40) {
                    $times[] = $day . sprintf(' %02d:%02d', intdiv($m, 60), $m % 60);
                }
            }
        }
        // ten Sundays: one early customer at 6 AM (1.7% of the day: too few to cover a shift), then busy 9 AM to 6 PM
        for ($i = 0; $i < 10; $i++) {
            $day = (new DateTimeImmutable('2026-08-02'))->modify('+' . (7 * $i) . ' days')->format('Y-m-d');
            $times[] = $day . sprintf(' 06:%02d', 5 + $i * 2);
            for ($k = 0; $k < 58; $k++) {
                $m = 9 * 60 + intdiv($k * 530, 58);
                $times[] = $day . sprintf(' %02d:%02d', intdiv($m, 60), $m % 60);
            }
        }
        // two Tuesdays: too few days; no Saturday at all
        $times[] = '2026-08-04 10:00';
        $times[] = '2026-08-11 10:00';
        $s = Report_operations::suggest(self::data($times));

        $this->assertSame('ok', $s['weekdays'][1]['status']);
        // P10 of the first sale 7:41 -> open 7:30; P90 of the last 9:11 PM -> close 9:30 PM
        $this->assertSame(461, $s['weekdays'][1]['first'] % 1440);
        $this->assertSame(1271, $s['weekdays'][1]['last'] % 1440);
        $this->assertSame([450, 1290], [$s['weekdays'][1]['open'] % 1440, $s['weekdays'][1]['close'] % 1440]);
        $this->assertSame([], $s['weekdays'][1]['left_out']);
        $this->assertSame(['days' => 2, 'status' => 'few', 'n' => 2], $s['weekdays'][2]);
        $this->assertSame('closed', $s['weekdays'][6]['status']);
        // Sunday: P10 of the first sale is 6 AM, but 6-7 AM holds 1.7% of the day, 7-9 AM nothing: open at 9
        $this->assertSame(540, $s['weekdays'][7]['open'] % 1440);
        $this->assertSame([6, 7, 8], $s['weekdays'][7]['left_out']);
        $this->assertSame(1080, $s['weekdays'][7]['close'] % 1440);

        // the days with the same hours together: Mon and Wed, then Sun
        $this->assertSame([[1, 3], [7]], array_column($s['groups'], 'days'));
        $this->assertSame('Mon, Wed 7:30 AM–9:30 PM · Sun 9:00 AM–6:00 PM', Report_operations::headline($s));
        $g = $s['groups'][0];
        // 420 transactions: the 11th from the start (2.5%) is a 7:52 first sale, the 410th the 9:00 PM last ones
        $this->assertSame('7:52 AM', Report_operations::time_text($g['from']), '95% of the transactions from');
        $this->assertSame('9:00 PM', Report_operations::time_text($g['to']));
        $this->assertNull($g['before'], 'nothing before 7:30 AM');
        $this->assertNull($g['after'], 'nothing after 9:30 PM');
        $sun = $s['groups'][1];
        // the 6 AM customers: 10 in 10 days over the 3 hours from 6 AM to the opening at 9
        $this->assertEqualsWithDelta(10 / 10 / 3, $sun['before'], 1e-9);
        $this->assertSame(6, $sun['left_out'][0][0]);
        $this->assertEqualsWithDelta(10 / 590 * 100, $sun['left_out'][0][1], 1e-9);

        // in words
        $page = new Report_operations_page($this->db, ['today' => '2026-10-26', 'cache_dir' => null]);
        $lines = $page->suggestion_lines($s);
        $this->assertSame('Mon, Wed', $lines[0]['days']);
        $this->assertSame('Open 7:30 AM, close 9:30 PM', $lines[0]['hours']);
        $this->assertSame('95% of the transactions on these days happen between 7:52 AM and 9:00 PM.', $lines[0]['lines'][0]);
        $this->assertSame('No transactions before 7:30 AM. No transactions after 9:30 PM.', $lines[0]['lines'][1]);
        $this->assertSame('Before 9:00 AM: 0.3 transactions an hour on average. No transactions after 6:00 PM.', $lines[1]['lines'][1]);
        $this->assertSame('Left out, too few to cover a shift: 6–7 AM (1.7% of these days\' transactions), 7–8 AM (0% of these days\' transactions), 8–9 AM (0% of these days\' transactions).', $lines[1]['lines'][2]);
        $this->assertSame(['Tue: only 2 days with sales, too few for a suggestion.', 'Thu–Sat: no sales in this period.'], $page->other_days($s));
    }

    public function testTheDayStartsInTheQuietHoursSoALateShopIsNotToldToOpenAtMidnight(): void
    {
        // shut from 10 PM to 7 AM: the day starts at 2 AM (the middle of the 9 quiet hours)
        $normal = array_fill(0, 24, 0);
        for ($h = 7; $h < 22; $h++) {
            $normal[$h] = 100;
        }
        $this->assertSame(2, Report_operations::day_start($normal));
        // open round the clock, evenly: from midnight
        $this->assertSame(0, Report_operations::day_start(array_fill(0, 24, 50)));
        $this->assertSame(0, Report_operations::day_start([]));
        // open 6 PM to 2 AM every day: the quiet stretch is 2 AM to 6 PM, the day starts at 10 AM
        $times = [];
        for ($i = 0; $i < 28; $i++) {
            $day = (new DateTimeImmutable('2026-09-01'))->modify('+' . $i . ' days');
            foreach (['18:05', '19:30', '21:00', '22:45', '23:50'] as $t) {
                $times[] = $day->format('Y-m-d') . ' ' . $t;
            }
            foreach (['00:20', '01:10', '01:40'] as $t) {
                $times[] = $day->modify('+1 day')->format('Y-m-d') . ' ' . $t;
            }
        }
        $s = Report_operations::suggest(self::data($times));
        $this->assertSame(10, $s['start']);
        $this->assertSame('6:00 PM–2:00 AM', Report_operations::hours_text($s['groups'][0]['open'], $s['groups'][0]['close']));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $s['groups'][0]['days'], 'each night with its own weekday');
        $this->assertSame('Every day', Report_operations::days_text($s['groups'][0]['days']));
    }

    public function testTheWords(): void
    {
        $this->assertSame('Mon–Sat', Report_operations::days_text([1, 2, 3, 4, 5, 6]));
        $this->assertSame('Mon–Wed, Fri', Report_operations::days_text([5, 1, 2, 3]));
        $this->assertSame('Sat, Sun', Report_operations::days_text([6, 7]));
        $this->assertSame('Sun', Report_operations::days_text([7]));
        $this->assertSame('7:30 AM', Report_operations::time_text(450));
        $this->assertSame('12:00 PM', Report_operations::time_text(720));
        $this->assertSame('12:00 AM', Report_operations::time_text(1440));
        $this->assertSame('1:30 AM', Report_operations::time_text(1530));
        $this->assertSame('6–7 AM', Report_operations::hour_text(6));
        $this->assertSame('11 AM–12 PM', Report_operations::hour_text(11));
        $this->assertSame('11 PM–12 AM', Report_operations::hour_text(23));
        $this->assertSame('12 AM', Report_operations::hour_label(0));
        $this->assertSame('3 PM', Report_operations::hour_label(15));
        $this->assertSame('0.4', Report_operations::figure(0.43));
        $this->assertSame('26', Report_operations::figure(26.4));
        $this->assertSame('1,250', Report_operations::figure(1250.0));
        $this->assertSame('2', Report_operations::figure(2.0));
        $this->assertSame('<0.1', Report_operations::figure(0.02), 'an hour that had sales never reads 0');
        $this->assertSame(0, Report_operations::step(0.0, 10.0));
        $this->assertSame(1, Report_operations::step(0.1, 10.0));
        $this->assertSame(3, Report_operations::step(6.0, 10.0));
        $this->assertSame(5, Report_operations::step(10.0, 10.0));
        // Taglish
        Lang::use('tl-PH');
        $reload = new ReflectionProperty(Lang::class, 'loaded');
        $reload->setValue(null, []);
        Lang::load('rpos_reports');
        $this->assertSame('Lun–Sab', Report_operations::days_text([1, 2, 3, 4, 5, 6]));
        $this->assertSame('Araw-araw', Report_operations::days_text(range(1, 7)));
        Lang::use('en-US');
        $reload->setValue(null, []);
        Lang::load('rpos_reports');
    }

    // ---------------------------------------------------------------------------------------------- the page

    private function page(): Report_operations_page
    {
        return new Report_operations_page($this->db, ['today' => '2026-10-26', 'locations' => [1 => 'stock', 2 => 'branch <main>'], 'cache_dir' => null]);
    }

    public function testThePageTheHeatmapBothMeasuresTheTableAndTheSuggestion(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $day = (new DateTimeImmutable('2026-09-07'))->modify('+' . (7 * $i) . ' days')->format('Y-m-d');
            $this->sale(100 + $i * 10, $day . ' 08:10:00', [[1000, 10000]]);
            $this->sale(101 + $i * 10, $day . ' 10:30:00', [[2000, 10000]]);
            $this->sale(102 + $i * 10, $day . ' 10:40:00', [[1000, 5000]]);
            $this->sale(103 + $i * 10, $day . ' 17:55:00', [[1000, 10000]]);
        }
        $page = $this->page();
        $values = $page->values(['90', 'all', 'count']);
        $html = $page->html($values);
        $this->assertStringContainsString('data-rpos-report-page="operations_heatmap"', $html);
        $this->assertStringContainsString('data-rpos-ops-measure="count"', $html);
        $this->assertSame(1, substr_count($html, 'data-rpos-ops-view="count"><div class="rpos-rc-heat"'));
        $this->assertSame(1, substr_count($html, 'data-rpos-ops-view="amount"><div class="rpos-rc-heat"'));
        $this->assertSame(2 * 7 * 24, substr_count($html, 'class="rpos-rc-heat-cell'));
        // the hottest cells written in (here the 3 hours with sales, in each measure), every cell's words in its tip
        $this->assertSame(6, substr_count($html, 'is-labelled'));
        $this->assertStringContainsString('data-rpos-tip="Mon 10–11 AM · 2 transactions a day on average · ₱250.00 a day · 50% of the day&#039;s transactions · 10 in 5 days"', $html);
        $this->assertStringContainsString('data-rpos-tip="Tue 10–11 AM · no sales"', $html);
        // the legend: none, then five steps up to the largest
        $this->assertStringContainsString('<li><span class="rpos-rc-heat-swatch rpos-rc-h0" aria-hidden="true"></span>None</li>', $html);
        $this->assertStringContainsString('up to 2</li>', $html);
        $this->assertStringContainsString('up to ₱250</li>', $html);
        // the table view, both measures
        $this->assertSame(2, substr_count($html, '<table class="table table-bordered rpos-ops-table"><caption>'));
        // the suggestion and the week (Monday: 5 days, too few? no: 5 >= MIN_DAYS)
        $this->assertStringContainsString('Open 8:00 AM, close 6:00 PM', $html);
        $this->assertStringContainsString('Tue–Sun: no sales in this period.', $html);
        $this->assertStringContainsString('How this is worked out', $html);
        // the stock location list: the person's own, escaped
        $this->assertStringContainsString('<option value="2">branch &lt;main&gt;</option>', $html);
        // the measure's toggle and Print / CSV, each with both measures' addresses
        $this->assertStringContainsString('href="' . BASE_URL . 'reports/operations_heatmap/90/all/amount" class="rpos-ops-measure-option" data-rpos-ops-measure-option="amount" aria-pressed="false"', $html);
        $this->assertStringContainsString('data-rpos-ops-link-amount="' . BASE_URL . 'reports/operations_heatmap/90/all/amount?format=csv"', $html);

        // paper: every figure written in its cell, the chosen measure only, the way it is worked out spelled out
        $print = $page->print_html($page->values(['90', 'all', 'amount']));
        $this->assertSame(7 * 24, substr_count($print, 'class="rpos-rc-heat-cell'));
        $this->assertSame(3, substr_count($print, 'is-labelled'));
        $this->assertStringContainsString('Test Pharmacy', $print);
        $this->assertStringContainsString('window.print()', $print);
        $this->assertStringNotContainsString('<details', $print);

        // the file: an hour of each weekday a row, then the week and the suggestion
        [$name, $csv] = $page->csv($values);
        $this->assertSame('operations-heatmap-2026-07-28-2026-10-25.csv', $name);
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\r\n", trim($csv)));
        $this->assertSame(['Operations heatmap'], $rows[0]);
        $this->assertSame(['Day', 'Hour', 'Transactions', 'Sales', 'Days with sales', 'Transactions a day', 'Sales a day', "Share of the day's transactions (%)"], $rows[2]);
        $this->assertSame(['Mon', '10–11 AM', '10', '1250.00', '5', '2.00', '250.00', '50.00'], $rows[3 + 10]);
        $this->assertSame(3 + 168, array_search(['Suggested opening and closing time'], $rows, true) - 1);
        $this->assertContains(['Mon', '5', '8:10 AM', '5:55 PM', '8:00 AM–6:00 PM', '4.00', '450.00'], $rows);
    }

    public function testTheAddressIsChecked(): void
    {
        $page = $this->page();
        $this->assertSame(['period' => '90', 'location' => 'all', 'measure' => 'count'], $page->values([]));
        $this->assertSame(['period' => 'all', 'location' => '2', 'measure' => 'amount'], $page->values(['all', '2', 'amount']));
        foreach ([[['7']], [['90', 'all', 'pie']], [['90', '-1']]] as [$segments]) {
            try {
                $page->values($segments);
                $this->fail(implode('/', $segments) . ' is not offered');
            } catch (Report_refusal $e) {
                $this->assertSame(in_array('-1', $segments, true) ? 403 : 400, $e->status);
            }
        }
        // a stock location that is not the person's
        try {
            $page->values(['90', '9', 'count']);
            $this->fail('not their location');
        } catch (Report_refusal $e) {
            $this->assertSame(403, $e->status);
        }
        $this->assertSame('reports/operations_heatmap/90/all/count', Report_operations_page::path([]));
    }

    public function testAShopWithoutSalesSaysSo(): void
    {
        $page = $this->page();
        $this->assertStringContainsString('No completed sales before today yet.', $page->html($page->values(['all', 'all', 'count'])));
        $html = $page->html($page->values(['90', 'all', 'count']));
        $this->assertStringContainsString('data-rpos-ops-empty', $html);
        $this->assertStringContainsString('No completed sales in this period. Try a longer period or All history.', $html);
        $this->assertStringNotContainsString('rpos-rc-heat-cell', $html);
        $this->assertStringContainsString('No completed sales in this period', $page->csv($page->values(['90', 'all', 'count']))[1]);
        $this->assertStringContainsString('No completed sales', $page->print_html($page->values(['30', '1', 'amount'])));
    }

    // ---------------------------------------------------------------------------------------------- who sees it

    public function testItsOwnGrantAndTheWholeShopsSales(): void
    {
        $this->assertSame('reports_operations', Report_catalog::permission('operations_heatmap'));
        $this->assertSame('shop', Report_catalog::sales_scope('operations_heatmap'));
        $this->assertNotContains('operations_heatmap', Report_catalog::names(), 'not an engine report');
        $with = ['reports', 'reports_operations', 'reports_sales'];
        $this->assertTrue(Report_catalog::may_open('operations_heatmap', $with, true));
        $this->assertFalse(Report_catalog::may_open('operations_heatmap', $with, false), 'the whole shop\'s trade');
        $this->assertFalse(Report_catalog::may_open('operations_heatmap', ['reports', 'reports_sales'], true), 'its own grant');
        $line = static fn (string $key): string => ['reports_operations' => 'Operations heatmap', 'reports_sales' => 'Transactions', 'reports_items' => 'Items'][$key] ?? '';
        $groups = Report_catalog::listing(['reports', 'reports_items', 'reports_operations', 'reports_sales'], $line);
        // under Graphical, in its grant's place; not a summary report
        $this->assertSame([['graphical_summary_items', 'Items'], ['operations_heatmap', 'Operations heatmap'], ['graphical_summary_sales', 'Transactions']], $groups['graphical']);
        $this->assertNotContains('operations_heatmap', array_column($groups['summary'], 0));
        $this->assertNotContains('operations_heatmap', array_column(Report_catalog::listing(['reports', 'reports_operations', 'reports_sales'], $line, false)['graphical'], 0));

        // migrations/0019: given to who holds Transactions and the whole shop's sales (super, the admin, the manager)
        $holders = fn (): array => array_map('intval', array_column($this->db->select("SELECT person_id FROM {grants} WHERE permission_id = 'reports_operations' ORDER BY person_id"), 'person_id'));
        rpos_test_operations_migration($this->db);
        $this->assertSame([1, 2, 3], $holders());
        $this->assertSame('reports', $this->db->value("SELECT module_id FROM {permissions} WHERE permission_id = 'reports_operations'"));
        rpos_test_operations_migration($this->db);
        $this->assertSame([1, 2, 3], $holders(), 'once only');

        // Home: the tile with the grant and the shop's sales, before the news
        $this->assertSame(['today', 'shop_today', 'sales_week', 'notices', 'operations', 'news'], Home_dashboard::panels($this->db, 3));
        $this->db->exec('DELETE FROM {grants} WHERE person_id = 3 AND permission_id = :p', ['p' => \Radiance\Grants::SHOP_SALES]);
        $this->assertNotContains('operations', Home_dashboard::panels($this->db, 3), 'their own sales only');
        $this->db->insert('grants', ['permission_id' => 'reports_operations', 'person_id' => 4, 'menu_group' => '--']);
        $this->assertNotContains('operations', Home_dashboard::panels($this->db, 4), 'a cashier given the grant alone');
        $this->db->exec('DELETE FROM {grants} WHERE person_id = 1 AND permission_id = :p', ['p' => 'reports_operations']);
        $this->assertNotContains('operations', Home_dashboard::panels($this->db, 1), 'super without the report\'s grant');
        // its tile: two cells across on a laptop, the whole row on a phone, after the best sellers
        $this->assertSame([2, 1], Home_dashboard::SHAPES['operations']);
        $this->assertSame([2, 1], Home_dashboard::PHONE_SHAPES['operations']);
        $wide = Home_dashboard::bento(['today', 'shop_today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'operations', 'news'], 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER);
        $this->assertSame(['col' => 1, 'row' => 5, 'w' => 4, 'h' => 1], $wide['operations']);
    }
}

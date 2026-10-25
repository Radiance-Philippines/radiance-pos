<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The graphical reports' dashboards (modules/reports/Report_dashboard.php, Report_charts.php; owner, 2026-10-25: "pls
 * upgrade the graphical dashboards", "not just donut", "like a meaningfil graphical not just one", "all graphical
 * reports."), from engine answers shaped as the engine gives them:
 * - a donut keeps at most 6 parts (Other in grey), none for one part, and bars rank instead when Other outweighs the rest;
 * - bars rank largest first, a loss in the danger colour; what sold below cost has its own card;
 * - sales group by day, week (past 45 days) or month (past 200), on one peso axis;
 * - every name is escaped; an odd last card takes the whole row.
 */
require_once __DIR__ . '/../modules/reports/Report_format.php';
require_once __DIR__ . '/../modules/reports/Report_dashboard.php';

final class ReportDashboardTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['reports', 'rpos_reports'] as $file) {
            Lang::load($file);
        }
    }

    private function board(string $name, array $rows, array $columns = []): string
    {
        $format = new Report_format(['currency_symbol' => '₱', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A']);

        return (new Report_dashboard($name, ['rows' => $rows, 'columns' => $columns], $format, '/table'))->html();
    }

    private static function row(string $name, int $subtotal, int $cost, int $quantity = 1): array
    {
        return ['category' => $name, 'quantity' => $quantity, 'subtotal' => $subtotal, 'tax' => 0, 'total' => $subtotal, 'cost' => $cost, 'profit' => $subtotal - $cost];
    }

    public function test_a_breakdown_shares_ranks_and_flags_a_loss(): void
    {
        $rows = [self::row('MED', 50000, 30000, 40), self::row('-', 30000, 20000, 90), self::row('<b>SOAP</b>', 10000, 12000, 5)];
        $html = $this->board('categories', $rows);
        foreach (['Share of sales', 'What earns the profit', 'Sold the most', 'Sold below cost'] as $title) {
            $this->assertStringContainsString('<h3>' . $title . '</h3>', $html);
        }
        $this->assertSame(3, substr_count($html, 'class="rpos-rc-ring '), 'three parts');
        $this->assertStringContainsString('No category', $html, '"-" is no category');
        $this->assertStringContainsString('&lt;b&gt;SOAP&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>SOAP</b>', $html);
        $this->assertStringContainsString('<span class="rpos-rc-legend-pct">56%</span>', $html, '50,000 of 90,000');
        $this->assertStringContainsString('class="rpos-rc-bar is-negative"', $html, 'SOAP lost ₱20.00');
        $this->assertStringContainsString('Margin 40%', $html, 'MED: 20,000 of 50,000');
        $this->assertStringContainsString('href="/table"', $html);
        // 4 half cards: none widened
        $this->assertSame(0, substr_count($html, 'rpos-rd-card is-wide'));
    }

    public function test_many_parts_fold_into_other_or_rank_instead(): void
    {
        $few = [];
        foreach (range(1, 8) as $i) {
            $few[] = self::row('C' . $i, (9 - $i) * 10000, 1000);
        }
        $html = $this->board('categories', $few);
        $this->assertSame(6, substr_count($html, 'class="rpos-rc-ring '), '5 and Other');
        $this->assertStringContainsString('Other (3)', $html);
        // 40 items of the same size: Other would be most of the donut, so the best sellers are bars
        $many = [];
        foreach (range(1, 40) as $i) {
            $many[] = ['item_name' => 'Item ' . $i, 'category' => 'MED', 'unit_price' => 100, 'quantity' => 1, 'subtotal' => 1000, 'tax' => 0, 'total' => 1000, 'cost' => 500, 'profit' => 500];
        }
        $items = $this->board('items', $many);
        $this->assertStringContainsString('<h3>Sold for the most</h3>', $items);
        $this->assertStringNotContainsString('<h3>Share of sales</h3>', $items);
        $this->assertStringContainsString('The top 8 make', $items, 'a fifth of 40');
        $this->assertStringContainsString('<dd>20%', $items);
        // one part: no donut
        $one = $this->board('categories', [self::row('MED', 1000, 500)]);
        $this->assertStringNotContainsString('rpos-rc-ring ', $one);
        $this->assertStringContainsString('<h3>What earns the profit</h3>', $one);
        $this->assertStringContainsString('rpos-rd-card is-wide', $one, 'two cards left, the odd one takes the row');
    }

    public function test_sales_over_time_group_by_their_span(): void
    {
        $day = static fn (string $date, int $sales, int $count): array => ['sale_date' => $date, 'sales' => $count, 'quantity' => 1, 'subtotal' => $sales, 'tax' => 0, 'total' => $sales, 'cost' => intdiv($sales, 2), 'profit' => $sales - intdiv($sales, 2)];
        $week = $this->board('sales', [$day('2026-10-19', 10000, 2), $day('2026-10-20', 30000, 3), $day('2026-10-25', 5000, 1)]);
        $this->assertStringContainsString('By day', $week);
        $this->assertStringContainsString('<ol class="rpos-rc-hits" style="grid-template-columns: 1fr repeat(1, 2fr) 1fr">', $week, 'a point per day: the edge points half a step, so nothing reaches past the plot');
        $this->assertStringContainsString('<ol class="rpos-rc-columns" style="--n: 7">', $week, 'the seven days of the week');
        $this->assertStringContainsString('Tue 10/20/2026', $week, 'the best day');
        $this->assertStringContainsString('<dd>₱75.00</dd>', $week, 'average sale: 45,000 over 6');
        $months = [];
        foreach (['2026-01-05', '2026-03-10', '2026-09-30'] as $d) {
            $months[] = $day($d, 10000, 1);
        }
        $this->assertStringContainsString('By month', $this->board('sales', $months));
        $this->assertStringContainsString('By week (from Monday)', $this->board('sales', [$day('2026-08-01', 1000, 1), $day('2026-10-01', 1000, 1)]));
    }

    public function test_the_marks(): void
    {
        $this->assertSame(1, Report_charts::nice(1));
        $this->assertSame(50000, Report_charts::nice(41234));
        $this->assertSame(250, Report_charts::nice(201));
        $this->assertSame('7.5%', Report_charts::pct(7.49));
        $this->assertSame('56%', Report_charts::pct(55.6));
        $this->assertTrue(Report_charts::donut_fits([5, 4, 3, 2, 1, 1, 1]));
        $this->assertFalse(Report_charts::donut_fits(array_fill(0, 40, 1)));
        $this->assertFalse(Report_charts::donut_fits([9]));
        $bars = Report_charts::bars([['label' => 'A', 'value' => 200, 'text' => '200'], ['label' => 'B', 'value' => -100, 'text' => '-100']], 3);
        $this->assertStringContainsString('class="rpos-rc-bar rpos-rc-s3" style="--w: 100%"', $bars);
        $this->assertStringContainsString('class="rpos-rc-bar is-negative" style="--w: 50%"', $bars);
        $this->assertSame('', Report_charts::bars([], 1));
        // one axis for both lines: the lower of zero and the least value at the bottom
        $trend = Report_charts::trend([['label' => 'a', 'a' => 100, 'b' => -50, 'tip' => 't1'], ['label' => 'b', 'a' => 300, 'b' => 100, 'tip' => 't2']], 'Sales', 'Profit', static fn (int $v): string => (string) $v);
        $this->assertSame(1, substr_count($trend, '<svg'));
        $this->assertStringContainsString('<span style="--y: 100%">-50</span>', $trend);
        $this->assertSame(2, substr_count($trend, 'class="rpos-rc-dot '));
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/home/lib/Home_dashboard.php: the Home page's low-stock and expiring panels (owner, 2026-10-24). Low stock
 * is the Low Inventory report's rule (stock items, not deleted, at or below the reorder level, in a location that
 * is not deleted), the closest to running out first; expiring is the receivings' expiry dates of items still in
 * stock there, from 30 days back to 60 days ahead, one line per item, location and date. The charts shape the report
 * engine's answers (Transactions and Items summary, the last 7 days); each panel shows only with its screen's grant.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/home/lib/Home_dashboard.php';

final class HomeDashboardTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('home_dashboard');
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'warehouse', 'deleted' => 0]);
        $this->db->insert('stock_locations', ['location_id' => 3, 'location_name' => 'closed', 'deleted' => 1]);
        // name, deleted, stock_type, reorder level (thousandths), quantity per location (thousandths)
        $items = [
            1 => ['PARACETAMOL', 0, 0, 10000, [1 => 4000, 2 => 50000]],
            2 => ['VITAMIN C', 0, 0, 5000, [1 => -2000]],
            3 => ['GONE ITEM', 1, 0, 5000, [1 => 0]],
            4 => ['SERVICE FEE', 0, 1, 5000, [1 => 0]],
            5 => ['ZINC', 0, 0, 5000, [1 => 5000, 3 => 0]],
            6 => ['ASCORBIC', 0, 0, 0, [1 => 12000]],
        ];
        foreach ($items as $id => [$name, $deleted, $type, $reorder, $quantities]) {
            $this->db->insert('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 1000,
                'reorder_level' => $reorder, 'deleted' => $deleted, 'stock_type' => $type, 'allow_alt_description' => 0, 'is_serialized' => 0]);
            foreach ($quantities as $location => $quantity) {
                $this->db->insert('item_quantities', ['item_id' => $id, 'location_id' => $location, 'quantity' => $quantity]);
            }
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    public function testLowStockIsTheLowInventoryReportsRule(): void
    {
        $low = (new Home_dashboard($this->db))->low_stock();
        // VITAMIN C (-2 vs 5), PARACETAMOL at stock (4 vs 10), ZINC at stock (5 vs 5: at its level counts);
        // not: PARACETAMOL at the warehouse (50), a deleted item, a non-stock item, the closed location, ASCORBIC (12 vs 0)
        $this->assertSame(3, $low['count']);
        $this->assertSame(['VITAMIN C', 'PARACETAMOL', 'ZINC'], array_column($low['rows'], 'name'));
        $this->assertSame(['quantity' => -2000, 'reorder_level' => 5000, 'location_name' => 'stock'], array_intersect_key($low['rows'][0], ['location_name' => 0, 'quantity' => 0, 'reorder_level' => 0]));
    }

    public function testExpiringIsWhatIsStillInStockFromThirtyDaysBackToSixtyAhead(): void
    {
        $this->db->insert('receivings', ['receiving_id' => 1, 'receiving_time' => '2026-09-01 10:00:00', 'employee_id' => 1]);
        // item, location, expiry: in stock and in the window (twice the same batch: one line), expired 10 days ago,
        // too far ahead, too long expired, out of stock at that location, a deleted item, no date
        $lines = [[1, 1, '2026-11-01'], [1, 1, '2026-11-01'], [6, 1, '2026-10-14'], [6, 1, '2027-01-30'], [5, 1, '2026-09-01'],
            [2, 1, '2026-11-15'], [3, 1, '2026-11-02'], [1, 2, null], [1, 2, '2026-12-20']];
        foreach ($lines as $i => [$item, $location, $date]) {
            $this->db->insert('receivings_items', ['receiving_id' => 1, 'item_id' => $item, 'line' => $i + 1, 'description' => '', 'expiration' => $date,
                'quantity_purchased' => 1000, 'item_cost_price' => 500, 'item_unit_price' => 1000, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'receiving_quantity' => 1000]);
        }
        $soon = (new Home_dashboard($this->db))->expiring('2026-10-24');
        $this->assertSame(3, $soon['count']);
        $this->assertSame([['ASCORBIC', '2026-10-14', true], ['PARACETAMOL', '2026-11-01', false], ['PARACETAMOL', '2026-12-20', false]],
            array_map(static fn (array $r): array => [$r['name'], $r['expiration'], $r['expired']], $soon['rows']));
        $this->assertSame('warehouse', $soon['rows'][2]['location_name']);
    }

    public function testEachPanelNeedsTheGrantOfTheScreenItSummarises(): void
    {
        foreach (['reports_inventory', 'reports_items'] as $permission) {
            $this->db->insert('permissions', ['permission_id' => $permission, 'module_id' => 'reports', 'location_id' => null]);
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 1, 'menu_group' => '--']);
        }
        $this->assertSame(['today', 'shop_today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'], Home_dashboard::panels($this->db, 1));
        // the manager: sales and the Transactions summary, not the stock or items reports
        $this->assertSame(['today', 'shop_today', 'sales_week', 'notices', 'news'], Home_dashboard::panels($this->db, 3));
        // the cashier: sales only, so no shop-wide figures; their own week (#96)
        $this->assertSame(['today', 'my_week', 'notices', 'news'], Home_dashboard::panels($this->db, 4));
        // no grants at all: only what everyone has
        $this->assertSame(['notices', 'news'], Home_dashboard::panels($this->db, 99));
    }

    public function testOnlyWhoSeesTheShopsSalesHasTheShopsPanels(): void
    {
        // #96 (owner, 2026-10-25, of jvmpharmacy's cashiers: "WHY DO THEY HAVE THE PERMISSION TO SEE THIS???"): a cashier
        // holding the Transactions, Items and Low Inventory reports, without "See the whole shop's sales"
        foreach (['reports_inventory', 'reports_items'] as $permission) {
            $this->db->insert('permissions', ['permission_id' => $permission, 'module_id' => 'reports', 'location_id' => null]);
        }
        foreach (['reports', 'reports_sales', 'reports_items', 'reports_inventory'] as $permission) {
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 4, 'menu_group' => $permission === 'reports' ? 'home' : '--']);
        }
        $this->assertFalse(\Radiance\Grants::shop_sales($this->db, 4));
        // their own sales today and week, the stock lists; not the shop's day, week or best sellers
        $this->assertSame(['today', 'my_week', 'notices', 'low_stock', 'expiring', 'news'], Home_dashboard::panels($this->db, 4));
        // given the permission (Employees > Permissions): the shop's panels, as every manager kept them
        $this->db->insert('grants', ['permission_id' => \Radiance\Grants::SHOP_SALES, 'person_id' => 4, 'menu_group' => '--']);
        $this->assertSame(['today', 'shop_today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'], Home_dashboard::panels($this->db, 4));
        // the manager without it: their own sales only
        $this->db->exec('DELETE FROM {grants} WHERE person_id = 3 AND permission_id = :p', ['p' => \Radiance\Grants::SHOP_SALES]);
        $this->assertSame(['today', 'my_week', 'notices', 'news'], Home_dashboard::panels($this->db, 3));
        // super always sees the shop's, even without the grant's row
        $this->db->exec('DELETE FROM {grants} WHERE person_id = 1 AND permission_id = :p', ['p' => \Radiance\Grants::SHOP_SALES]);
        $this->assertTrue(\Radiance\Grants::shop_sales($this->db, 1));
        $this->assertSame(['today', 'shop_today', 'sales_week', 'notices', 'news'], Home_dashboard::panels($this->db, 1));
    }

    public function testTheWeeksSalesAreTheTransactionsSummaryRowsDayByDay(): void
    {
        $this->assertSame('2026-10-18', Home_dashboard::first_day('2026-10-24'));
        $report = ['rows' => [
            ['sale_date' => '2026-10-20', 'sales' => 21, 'quantity' => 85, 'subtotal' => 37503, 'tax' => 4497, 'total' => 42000],
            ['sale_date' => '2026-10-24', 'sales' => 1, 'quantity' => 2, 'subtotal' => -1500, 'tax' => 0, 'total' => -1500],
        ]];
        $days = Home_dashboard::week_sales($report, '2026-10-24');
        $this->assertSame(['2026-10-18', '2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24'], array_column($days, 'date'));
        // the Total, what was paid (tax never taken off; owner 2026-11-08, C-042), a day without sales as 0, a day of
        // returns below 0 as it is
        $this->assertSame([0, 0, 42000, 0, 0, 0, -1500], array_column($days, 'amount'));
        $this->assertSame([0, 0, 21, 0, 0, 0, 1], array_column($days, 'sales'));
        $this->assertSame(0, array_sum(array_column(Home_dashboard::week_sales([], '2026-10-24'), 'amount')));
    }

    public function testTheBestSellersAreTheItemsSummarysTopFiveByQuantity(): void
    {
        $row = static fn (string $name, int $quantity): array => ['item_name' => $name, 'category' => '-', 'unit_price' => 100, 'quantity' => $quantity, 'total' => $quantity * 100];
        $report = ['columns' => [['key' => 'item_name'], ['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0]], 'rows' => [
            $row('ZINC', 3), $row('ALCOHOL', 12), $row('RETURNED', -2), $row('BIOGESIC', 12), $row('NONE', 0),
            $row('SYRINGE', 7), $row('MASK', 5), $row('GAUZE', 4),
        ]];
        $top = Home_dashboard::top_items($report);
        $this->assertSame(0, $top['scale']);
        // the most first, ties by name, nothing sold 0 or less, five at most
        $this->assertSame(['ALCOHOL', 'BIOGESIC', 'SYRINGE', 'MASK', 'GAUZE'], array_column($top['rows'], 'name'));
        $this->assertSame([12, 12, 7, 5, 4], array_column($top['rows'], 'quantity'));
        $this->assertSame(1200, $top['rows'][0]['amount'], 'what was paid (the report\'s total)');
        $this->assertSame(['scale' => 0, 'rows' => []], Home_dashboard::top_items([]));
    }

    /**
     * Draws a layout as rows of panel initials, '.' for a gap
     * @param array<string, array{col: int, row: int, w: int, h: int}> $tiles
     * @return list<string>
     */
    private static function drawn(array $tiles, int $columns): array
    {
        $mark = ['today' => 'T', 'shop_today' => 'S', 'sales_week' => 'W', 'my_week' => 'M', 'notices' => 'N', 'low_stock' => 'L', 'expiring' => 'E', 'top_items' => 'B', 'news' => 'R'];
        $rows = 0;
        foreach ($tiles as $t) {
            $rows = max($rows, $t['row'] + $t['h'] - 1);
        }
        $grid = array_fill(1, $rows, str_repeat('.', $columns));
        foreach ($tiles as $name => $t) {
            for ($r = $t['row']; $r < $t['row'] + $t['h']; $r++) {
                for ($c = $t['col']; $c < $t['col'] + $t['w']; $c++) {
                    $grid[$r][$c - 1] = $mark[$name];
                }
            }
        }

        return array_values($grid);
    }

    public function testTheBentoMeetsEdgeToEdgeForEveryonesPanels(): void
    {
        $all = ['today', 'shop_today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'];
        $wide = static fn (array $panels): array => self::drawn(Home_dashboard::bento($panels, 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER), 4);
        // the owner: both figures in the first column, the chart beside them, the notices; then the stock, best sellers, news
        $this->assertSame(['TWWN', 'SWWN', 'LEBR', 'LEBR'], $wide($all));
        // the manager: no stock or items reports; the news takes the last band across, one row tall
        $this->assertSame(['TWWN', 'SWWN', 'RRRR'], $wide(['today', 'shop_today', 'sales_week', 'notices', 'news']));
        // the cashier: their own sales, the notices, the news
        $this->assertSame(['TNRR', 'TNRR'], $wide(['today', 'notices', 'news']));
        // a cashier who sees only their own sales (#96): their day, their week beside it (M), the notices, the news
        $this->assertSame(['TMMN', 'RMMN', 'RMMN'], $wide(['today', 'my_week', 'notices', 'news']));
        $this->assertSame(['TMMN', 'LMMN', 'LERR', 'LERR'], $wide(['today', 'my_week', 'notices', 'low_stock', 'expiring', 'news']));
        // nobody's grants: the notices, then the news across the rest (its posts side by side)
        $this->assertSame(['NRRR', 'NRRR'], $wide(['notices', 'news']));
        // stock only (the Low Inventory report, nothing of sales)
        $this->assertSame(['NLER', 'NLER'], $wide(['notices', 'low_stock', 'expiring', 'news']));
        $tablet = static fn (array $panels): array => self::drawn(Home_dashboard::bento($panels, 2, Home_dashboard::SHAPES), 2);
        $this->assertSame(['TS', 'WW', 'WW', 'NL', 'NL', 'EB', 'EB', 'RR'], $tablet($all));
        // the cashier's tablet: the news under their figure, the notices down the right
        $this->assertSame(['TN', 'RN', 'RN'], $tablet(['today', 'notices', 'news']));
        $phone = static fn (array $panels): array => self::drawn(Home_dashboard::bento($panels, 2, Home_dashboard::PHONE_SHAPES), 2);
        $this->assertSame(['TS', 'WW', 'NN', 'LL', 'EE', 'BB', 'RR'], $phone($all));
        // one figure alone takes the row
        $this->assertSame(['TT', 'NN', 'RR'], $phone(['today', 'notices', 'news']));
        $this->assertSame(['TT', 'MM', 'MM', 'NR', 'NR'], $tablet(['today', 'my_week', 'notices', 'news']));
        $this->assertSame(['TT', 'MM', 'NN', 'RR'], $phone(['today', 'my_week', 'notices', 'news']));
        // every layout of every mix of grants has no gap (the own week, #96, only ever in place of the shop's)
        $optional = [['today'], ['shop_today', 'sales_week'], ['low_stock', 'expiring'], ['top_items'], ['my_week']];
        $order = ['today', 'shop_today', 'sales_week', 'my_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'];
        for ($mask = 0; $mask < 32; $mask++) {
            if (($mask & 2) && ($mask & 16)) {
                continue;
            }
            $panels = [];
            foreach ($optional as $bit => $names) {
                if ($mask & (1 << $bit)) {
                    array_push($panels, ...$names);
                }
            }
            $panels = array_values(array_intersect($order, array_merge($panels, ['notices', 'news'])));
            foreach ([[4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER], [2, Home_dashboard::SHAPES, []], [2, Home_dashboard::PHONE_SHAPES, []]] as [$columns, $shapes, $order]) {
                $drawn = self::drawn(Home_dashboard::bento($panels, $columns, $shapes, $order), $columns);
                $this->assertStringNotContainsString('.', implode('', $drawn), implode(',', $panels) . ' in ' . $columns . ' columns: ' . implode('/', $drawn));
            }
        }
    }

    /** #179: the "For you" band under the first band, at a row no tile reaches across; the tiles under it a row lower */
    public function testTheForYouBandGoesUnderTheFirstBandWithoutCuttingATile(): void
    {
        $placed = static function (array $panels, int $columns, array $shapes, array $order = []): array {
            $rail = Home_dashboard::with_rail(Home_dashboard::bento($panels, $columns, $shapes, $order));

            return [self::drawn($rail['tiles'], $columns), $rail['row']];
        };
        $all = ['today', 'shop_today', 'sales_week', 'notices', 'low_stock', 'expiring', 'top_items', 'news'];
        // the owner's laptop: the figures, the week and the notices, then the band, then the rest
        $this->assertSame([['TWWN', 'SWWN', '....', 'LEBR', 'LEBR'], 3], $placed($all, 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER));
        // the owner's tablet: the notices share their rows with low stock, so the band comes after both
        $this->assertSame([['TS', 'WW', 'WW', 'NL', 'NL', '..', 'EB', 'EB', 'RR'], 6], $placed($all, 2, Home_dashboard::SHAPES));
        // the owner's phone: the figures, the week, the notices, the band
        $this->assertSame([['TS', 'WW', 'NN', '..', 'LL', 'EE', 'BB', 'RR'], 4], $placed($all, 2, Home_dashboard::PHONE_SHAPES));
        // the cashier's: nothing below their short dashboard, the band last
        $this->assertSame([['TNRR', 'TNRR'], 3], $placed(['today', 'notices', 'news'], 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER));
        $this->assertSame([['TMMN', 'RMMN', 'RMMN'], 4], $placed(['today', 'my_week', 'notices', 'news'], 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER));
        // a tile reaching across the row the notices end on: the band waits for its end
        $tiles = ['notices' => ['col' => 1, 'row' => 1, 'w' => 1, 'h' => 1], 'news' => ['col' => 2, 'row' => 1, 'w' => 1, 'h' => 2], 'low_stock' => ['col' => 1, 'row' => 2, 'w' => 1, 'h' => 2]];
        $rail = Home_dashboard::with_rail($tiles);
        $this->assertSame(4, $rail['row'], 'news ends on row 2, low stock on row 3');
        $this->assertSame($tiles, $rail['tiles'], 'nothing under the band to move');
        // every mix of grants: no tile crosses the band's row, and the rows above it keep their tiles
        $optional = [['today'], ['shop_today', 'sales_week'], ['low_stock', 'expiring'], ['top_items'], ['my_week'], ['operations']];
        $order = ['today', 'shop_today', 'sales_week', 'my_week', 'notices', 'low_stock', 'expiring', 'top_items', 'operations', 'news'];
        for ($mask = 0; $mask < 64; $mask++) {
            if (($mask & 2) && ($mask & 16)) {
                continue;
            }
            $panels = [];
            foreach ($optional as $bit => $names) {
                if ($mask & (1 << $bit)) {
                    array_push($panels, ...$names);
                }
            }
            $panels = array_values(array_intersect($order, array_merge($panels, ['notices', 'news'])));
            foreach ([[4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER], [2, Home_dashboard::SHAPES, []], [2, Home_dashboard::PHONE_SHAPES, []]] as [$columns, $shapes, $sizes]) {
                $before = Home_dashboard::bento($panels, $columns, $shapes, $sizes);
                $rail = Home_dashboard::with_rail($before);
                foreach ($rail['tiles'] as $name => $t) {
                    $this->assertFalse($t['row'] <= $rail['row'] && $t['row'] + $t['h'] - 1 >= $rail['row'], "$name crosses the band in " . implode(',', $panels));
                    $this->assertSame($before[$name]['row'] + ($before[$name]['row'] >= $rail['row'] ? 1 : 0), $t['row'], $name);
                }
                $this->assertGreaterThan($before['notices']['row'] + $before['notices']['h'] - 1, $rail['row'], 'under the notices');
            }
        }
    }

    public function testTheWeekAsAWaveStaysWithinItsDays(): void
    {
        // #75: one point per day, centred in its column; a monotone curve never dips below 0 nor rises past the top
        $wave = Home_dashboard::wave([370000, 205900, 220000, 0, 230000, 370000, 0]);
        $this->assertSame([[50.0, 0.0], [150.0, 44.35], [250.0, 40.54], [350.0, 100.0], [450.0, 37.84], [550.0, 0.0], [650.0, 100.0]], $wave['points']);
        $this->assertStringStartsWith('M50 0 C', $wave['line']);
        $this->assertStringEndsWith(' L650 100 L50 100 Z', $wave['area']);
        preg_match_all('/-?\d+(?:\.\d+)?/', $wave['line'], $m);
        $ys = array_values(array_filter($m[0], static fn ($v, $i) => $i % 2 === 1, ARRAY_FILTER_USE_BOTH));
        $this->assertGreaterThanOrEqual(0, min(array_map('floatval', $ys)), 'never above the week\'s top');
        $this->assertLessThanOrEqual(100, max(array_map('floatval', $ys)), 'never below 0 sales');
        $this->assertSame('M350 0', Home_dashboard::wave([5])['line'], 'one day: one point, at the top');
        $this->assertSame(['line' => '', 'area' => '', 'points' => []], Home_dashboard::wave([]));
    }
}

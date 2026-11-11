<?php
/**
 * The Home page's "Today" panels (owner, 2026-10-24, of the module tiles: "the menu and home page is redundant ...
 * Remittance?? announcement? Radiance news???", then "ok i want that"):
 *
 * - low stock: stock items (not deleted) at or below their reorder level in a location that is not deleted, the
 *   rule of the Low Inventory report (reports/rpos-report inventory_low), the closest to running out first;
 * - expiring: the receivings' expiry dates (receivings_items.expiration, a Radiance column) of items still in stock at that
 *   location: what expires within the next EXPIRY_AHEAD_DAYS days and what already expired in the last
 *   EXPIRED_BACK_DAYS, one line per item, location and date, the soonest first.
 * - the charts (owner, 2026-10-24: "if possible add some charts"), from the report engine so each figure is the
 *   report's own: the shop's sales for the last CHART_DAYS days (Transactions summary) and the best sellers over them
 *   (Items summary); this class only shapes the reports' answers.
 * The person's own sales (today, and the last 7 days for who sees only their own: #96) come from Home_remittance (My
 * Remittance's figures), the notices from Notice_store, the news from
 * core/News. Read only. Unit-tested: tests/HomeDashboardTest.php.
 */
final class Home_dashboard
{
    public const LIMIT = 5;
    public const EXPIRY_AHEAD_DAYS = 60;
    public const EXPIRED_BACK_DAYS = 30;
    /** The charts' range: the last 7 days, today included */
    public const CHART_DAYS = 7;

    /**
     * The bento (owner, 2026-10-24: "Pls bentofy"): every tile's size in grid cells [columns, rows] on a laptop or
     * tablet: the figures one cell, the week's chart two by two, the lists one wide and two tall
     */
    public const SHAPES = ['today' => [1, 1], 'shop_today' => [1, 1], 'sales_week' => [2, 2], 'my_week' => [2, 2], 'notices' => [1, 2],
        'low_stock' => [1, 2], 'expiring' => [1, 2], 'top_items' => [1, 2], 'operations' => [2, 1], 'news' => [1, 2]];
    /** On a phone (two columns): the two figures side by side, everything else across */
    public const PHONE_SHAPES = ['today' => [1, 1], 'shop_today' => [1, 1], 'sales_week' => [2, 1], 'my_week' => [2, 1], 'notices' => [2, 1],
        'low_stock' => [2, 1], 'expiring' => [2, 1], 'top_items' => [2, 1], 'operations' => [2, 1], 'news' => [2, 1]];
    /** The order the laptop's four columns are filled in: both figures in the first column, the chart beside them */
    public const WIDE_ORDER = ['today', 'sales_week', 'my_week', 'notices', 'shop_today', 'low_stock', 'expiring', 'top_items', 'operations', 'news'];

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * The panels a person sees (owner, 2026-10-24: "make sure that this dashboard is permission aware"), each with the
     * grant the screen it summarises needs; Home::panel checks it again when a panel is fetched (404 otherwise):
     * - today (their own sales today): the Sales module;
     * - shop_today, sales_week (the shop's sales today and over 7 days): the Transactions summary report (reports_sales)
     *   and "See the whole shop's sales" (core/Grants::shop_sales, #96);
     * - my_week (their own sales over 7 days): the Sales module, for the people who see only their own sales (#96; owner,
     *   2026-10-25: "they should only be able to see their own sales at all times"), in place of the shop's week;
     * - notices (their own notices) and news: everyone, as the top bar's Notice;
     * - low_stock, expiring: the Low Inventory report (reports_inventory);
     * - top_items (the week's best sellers, the shop's sales): the Items summary report (reports_items) and the shop's sales.
     * - operations (when the shop sells and the suggested hours, the last 90 days: #112): the Operations heatmap report
     *   (reports_operations) and the shop's sales.
     * @param object $db modules/db Db
     * @return list<string> in the page's order
     */
    public static function panels(object $db, int $person_id): array
    {
        $can = static fn (string $permission): bool => \Radiance\Grants::has($db, $person_id, $permission);
        $shop = \Radiance\Grants::shop_sales($db, $person_id);
        $own = \Radiance\Grants::has_module($db, $person_id, 'sales');
        $panels = [];
        if ($own) {
            $panels[] = 'today';
        }
        if ($shop && $can('reports_sales')) {
            array_push($panels, 'shop_today', 'sales_week');
        } elseif (!$shop && $own) {
            $panels[] = 'my_week';
        }
        // the notices' panel: while the admin has Notices on for the shop (#326, core/Features)
        if (\Radiance\Features::on('notices')) {
            $panels[] = 'notices';
        }
        if ($can('reports_inventory')) {
            array_push($panels, 'low_stock', 'expiring');
        }
        if ($shop && $can('reports_items')) {
            $panels[] = 'top_items';
        }
        if ($shop && $can('reports_operations')) {
            $panels[] = 'operations';
        }
        $panels[] = 'news';

        return $panels;
    }

    /**
     * The bento's layout: the panels placed in a grid of $columns columns in $order (each where it first fits, the
     * top rows first), then every gap filled by widening or lengthening the tile beside it, so the tiles meet edge to
     * edge whatever panels this person has; the news, when it ends up across the whole last band, takes one row
     * @param list<string> $panels
     * @param array<string, array{0: int, 1: int}> $shapes [columns, rows] per panel
     * @param list<string> $order the order to place them in (default: the page's)
     * @return array<string, array{col: int, row: int, w: int, h: int}> 1-based grid lines' starts and spans
     */
    public static function bento(array $panels, int $columns, array $shapes, array $order = []): array
    {
        $names = array_values(array_filter($order, static fn (string $n): bool => in_array($n, $panels, true)));
        foreach ($panels as $name) {
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $cells = [];
        $tiles = [];
        $free = static function (int $row, int $col, int $w, int $h) use (&$cells): bool {
            for ($r = $row; $r < $row + $h; $r++) {
                for ($c = $col; $c < $col + $w; $c++) {
                    if (isset($cells[$r][$c])) {
                        return false;
                    }
                }
            }

            return true;
        };
        $take = static function (string $name, int $row, int $col, int $w, int $h) use (&$cells): void {
            for ($r = $row; $r < $row + $h; $r++) {
                for ($c = $col; $c < $col + $w; $c++) {
                    $cells[$r][$c] = $name;
                }
            }
        };
        foreach ($names as $name) {
            [$w, $h] = $shapes[$name] ?? [1, 1];
            $w = max(1, min($w, $columns));
            $h = max(1, $h);
            for ($row = 1; !isset($tiles[$name]); $row++) {
                for ($col = 1; $col + $w - 1 <= $columns; $col++) {
                    if ($free($row, $col, $w, $h)) {
                        $tiles[$name] = ['col' => $col, 'row' => $row, 'w' => $w, 'h' => $h];
                        $take($name, $row, $col, $w, $h);
                        break;
                    }
                }
            }
        }
        $rows = 0;
        foreach ($tiles as $t) {
            $rows = max($rows, $t['row'] + $t['h'] - 1);
        }
        // a gap: the tile on its left grows right, else the one on its right grows left, else the one above grows
        // down, else the one below grows up; each only over cells that are all free
        do {
            $changed = false;
            for ($r = 1; $r <= $rows; $r++) {
                for ($c = 1; $c <= $columns; $c++) {
                    if (isset($cells[$r][$c])) {
                        continue;
                    }
                    foreach ([[0, -1], [0, 1], [-1, 0], [1, 0]] as [$dr, $dc]) {
                        $name = $cells[$r + $dr][$c + $dc] ?? null;
                        if ($name === null) {
                            continue;
                        }
                        $t = $tiles[$name];
                        $grow = $dr === 0
                            ? ['row' => $t['row'], 'col' => $c, 'w' => 1, 'h' => $t['h']]
                            : ['row' => $r, 'col' => $t['col'], 'w' => $t['w'], 'h' => 1];
                        if (!$free($grow['row'], $grow['col'], $grow['w'], $grow['h'])) {
                            continue;
                        }
                        $take($name, $grow['row'], $grow['col'], $grow['w'], $grow['h']);
                        $tiles[$name] = $dr === 0
                            ? ['col' => min($t['col'], $c), 'row' => $t['row'], 'w' => $t['w'] + 1, 'h' => $t['h']]
                            : ['col' => $t['col'], 'row' => min($t['row'], $r), 'w' => $t['w'], 'h' => $t['h'] + 1];
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);
        if (isset($tiles['news']) && $tiles['news']['w'] === $columns && $tiles['news']['row'] + $tiles['news']['h'] - 1 === $rows) {
            $tiles['news']['h'] = 1;
        }

        return $tiles;
    }

    /**
     * Home's "For you" band (#179; owner, 2026-10-31: "pasikip na ng pasikip ang dashboard"): the promos, the tutorials and
     * Sinag's setup list go under the dashboard's first band, never above it. The band takes the first row boundary at or
     * after the row the notices end on that no tile reaches across, so no tile is cut; the tiles under it move down a row.
     * @param array<string, array{col: int, row: int, w: int, h: int}> $tiles one size's bento (Home_dashboard::bento)
     * @return array{tiles: array<string, array{col: int, row: int, w: int, h: int}>, row: int} the tiles, the band's row
     */
    public static function with_rail(array $tiles, string $after = 'notices'): array
    {
        $last = 0;
        foreach ($tiles as $t) {
            $last = max($last, $t['row'] + $t['h'] - 1);
        }
        $row = isset($tiles[$after]) ? $tiles[$after]['row'] + $tiles[$after]['h'] - 1 : $last;
        for (; $row < $last; $row++) {
            $crossed = false;
            foreach ($tiles as $t) {
                if ($t['row'] <= $row && $t['row'] + $t['h'] - 1 > $row) {
                    $crossed = true;
                    break;
                }
            }
            if (!$crossed) {
                break;
            }
        }
        foreach ($tiles as $name => $t) {
            if ($t['row'] > $row) {
                $tiles[$name]['row']++;
            }
        }

        return ['tiles' => $tiles, 'row' => $row + 1];
    }

    /**
     * @return array{count: int, rows: list<array{item_id: int, name: string, quantity: int, reorder_level: int, location_name: string}>}
     *   quantities in thousandths (DECIMAL(15,3))
     */
    public function low_stock(): array
    {
        $from = ' FROM {items} i JOIN {item_quantities} q ON q.item_id = i.item_id JOIN {stock_locations} l ON l.location_id = q.location_id'
            . ' WHERE i.deleted = 0 AND i.stock_type = 0 AND q.quantity <= i.reorder_level AND l.deleted = 0';
        $rows = [];
        foreach ($this->db->select('SELECT i.item_id, i.name, q.quantity, i.reorder_level, l.location_name' . $from
            . ' ORDER BY q.quantity - i.reorder_level, i.name, i.item_id LIMIT ' . self::LIMIT) as $row) {
            $rows[] = ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'quantity' => (int) $row['quantity'],
                'reorder_level' => (int) $row['reorder_level'], 'location_name' => (string) $row['location_name']];
        }

        return ['count' => (int) $this->db->value('SELECT COUNT(*)' . $from), 'rows' => $rows];
    }

    /** The first day of the DAYS days ending today (the charts' range), Y-m-d */
    public static function first_day(string $today, int $days = self::CHART_DAYS): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($day === false) {
            throw new InvalidArgumentException('radiance-pos: today is Y-m-d');
        }

        return $day->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    }

    /**
     * The shop's sales day by day from the Transactions summary report (summary_sales, completed sales, every
     * location: the report's own default) over first_day..today, so each bar is that report's row for the day: its
     * Subtotal (what was charged, tax never taken off, the base the report's Profit uses) and its number of sales;
     * a day without sales is 0
     * @param array<string, mixed> $report Reports::run('summary_sales', ...)
     * @return list<array{date: string, amount: int, sales: int}> amount in centavos, oldest first
     */
    public static function week_sales(array $report, string $today, int $days = self::CHART_DAYS): array
    {
        $by_day = [];
        foreach ($report['rows'] ?? [] as $row) {
            $by_day[(string) $row['sale_date']] = ['amount' => (int) $row['total'], 'sales' => (int) $row['sales']]; // what was paid (C-042)
        }
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', self::first_day($today, $days));
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $first->modify('+' . $i . ' days')->format('Y-m-d');
            $out[] = ['date' => $date] + ($by_day[$date] ?? ['amount' => 0, 'sales' => 0]);
        }

        return $out;
    }

    /**
     * The person's own sales day by day over first_day..today (#96, the "my_week" panel), each day exactly as Home's "My
     * sales today" counts it (Home_remittance, My Remittance's figures: the item lines less their discount, and the
     * sales with a payment), so the last point is that panel's figure; a day without sales is 0
     * @param object $remittance Home_remittance
     * @return list<array{date: string, amount: int, sales: int}> amount in centavos, oldest first
     */
    public static function my_week(object $remittance, int $person_id, string $today, int $currency_decimals = 2, int $days = self::CHART_DAYS): array
    {
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', self::first_day($today, $days));
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $first->modify('+' . $i . ' days')->format('Y-m-d');
            $out[] = [
                'date' => $date,
                'amount' => array_sum(array_column($remittance->branches($person_id, $date, $date, $currency_decimals), 'sale_price')),
                'sales' => count(array_unique(array_column($remittance->sales($person_id, $date, $date), 'sale_id'))),
            ];
        }

        return $out;
    }

    /**
     * The week's best sellers from the Items summary report (summary_items, same range and inputs): the LIMIT items
     * sold the most by quantity (a return counts against its item), ties by name; nothing with 0 or less
     * @param array<string, mixed> $report Reports::run('summary_items', ...)
     * @return array{scale: int, rows: list<array{name: string, quantity: int, amount: int}>} quantity at the
     *   report's quantity scale (scale decimals), amount (what was paid, C-042) in centavos
     */
    public static function top_items(array $report): array
    {
        $scale = 0;
        foreach ($report['columns'] ?? [] as $column) {
            if (($column['key'] ?? '') === 'quantity') {
                $scale = (int) ($column['scale'] ?? 0);
            }
        }
        $rows = [];
        foreach ($report['rows'] ?? [] as $row) {
            if ((int) $row['quantity'] > 0) {
                $rows[] = ['name' => (string) $row['item_name'], 'quantity' => (int) $row['quantity'], 'amount' => (int) $row['total']];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$b['quantity'], $a['name']] <=> [$a['quantity'], $b['name']]);

        return ['scale' => $scale, 'rows' => array_slice($rows, 0, self::LIMIT)];
    }

    /**
     * @return array{count: int, rows: list<array{item_id: int, name: string, expiration: string, quantity: int, location_name: string, expired: bool}>}
     */
    public function expiring(string $today): array
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($day === false) {
            throw new InvalidArgumentException('radiance-pos: today is Y-m-d');
        }
        $params = [
            'from' => $day->modify('-' . self::EXPIRED_BACK_DAYS . ' days')->format('Y-m-d'),
            'to' => $day->modify('+' . self::EXPIRY_AHEAD_DAYS . ' days')->format('Y-m-d'),
        ];
        $from = ' FROM {receivings_items} r JOIN {items} i ON i.item_id = r.item_id'
            . ' JOIN {item_quantities} q ON q.item_id = r.item_id AND q.location_id = r.item_location'
            . ' JOIN {stock_locations} l ON l.location_id = r.item_location'
            . ' WHERE r.expiration IS NOT NULL AND r.expiration BETWEEN :from AND :to'
            // the window by receivings_items__expiration (migrations/0011); "+": the deleted flags only filter, never
            // drive (by items__deleted SQLite read every receiving line of every item: 13 ms, now 3 ms)
            . ' AND +i.deleted = 0 AND +l.deleted = 0 AND q.quantity > 0';
        $group = ' GROUP BY r.item_id, r.item_location, r.expiration';
        $rows = [];
        foreach ($this->db->select('SELECT r.item_id, i.name, r.expiration, q.quantity, l.location_name' . $from . $group
            . ' ORDER BY r.expiration, i.name, r.item_id LIMIT ' . self::LIMIT, $params) as $row) {
            $rows[] = ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'expiration' => (string) $row['expiration'],
                'quantity' => (int) $row['quantity'], 'location_name' => (string) $row['location_name'], 'expired' => (string) $row['expiration'] < $today];
        }

        return ['count' => (int) $this->db->value('SELECT COUNT(*) FROM (SELECT 1' . $from . $group . ') x', $params), 'rows' => $rows];
    }

    /**
     * The 7-day sales as a wave (owner, 2026-10-25: "instead of bar graph make this line / wave???", #75): a smooth
     * line through one point per day, centred in its column, over a viewBox $w x $h (0 sales at the bottom, the
     * week's top at the top). A monotone cubic (Fritsch-Carlson), so the curve never swings past a day's value: no dip
     * below 0, no peak above the top. $area is the line closed down to the bottom, for the soft fill under it.
     * @param list<int> $values centavos, one per day
     * @return array{line: string, area: string, points: list<array{0: float, 1: float}>}
     */
    public static function wave(array $values, int $w = 700, int $h = 100): array
    {
        $n = count($values);
        if ($n === 0) {
            return ['line' => '', 'area' => '', 'points' => []];
        }
        $top = max(1, max(array_map(static fn (int $v): int => max(0, $v), $values)));
        $pts = [];
        foreach (array_values($values) as $i => $v) {
            $pts[] = [round(($i + 0.5) / $n * $w, 2), round($h - max(0, $v) / $top * $h, 2)];
        }
        $f = static fn (float $x): string => rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');
        if ($n === 1) {
            $line = 'M' . $f($pts[0][0]) . ' ' . $f($pts[0][1]);
        } else {
            // the slopes between points, then each point's tangent (0 at a turn), kept monotone
            $m = [];
            for ($k = 0; $k < $n - 1; $k++) {
                $m[$k] = ($pts[$k + 1][1] - $pts[$k][1]) / ($pts[$k + 1][0] - $pts[$k][0]);
            }
            $t = [$m[0]];
            for ($k = 1; $k < $n - 1; $k++) {
                $t[$k] = $m[$k - 1] * $m[$k] <= 0 ? 0.0 : ($m[$k - 1] + $m[$k]) / 2;
            }
            $t[$n - 1] = $m[$n - 2];
            for ($k = 0; $k < $n - 1; $k++) {
                if ($m[$k] == 0.0) {
                    $t[$k] = 0.0;
                    $t[$k + 1] = 0.0;
                    continue;
                }
                $a = $t[$k] / $m[$k];
                $b = $t[$k + 1] / $m[$k];
                if ($a * $a + $b * $b > 9) {
                    $tau = 3 / sqrt($a * $a + $b * $b);
                    $t[$k] = $tau * $a * $m[$k];
                    $t[$k + 1] = $tau * $b * $m[$k];
                }
            }
            $line = 'M' . $f($pts[0][0]) . ' ' . $f($pts[0][1]);
            for ($k = 0; $k < $n - 1; $k++) {
                $dx = ($pts[$k + 1][0] - $pts[$k][0]) / 3;
                $line .= ' C' . $f($pts[$k][0] + $dx) . ' ' . $f($pts[$k][1] + $t[$k] * $dx)
                    . ' ' . $f($pts[$k + 1][0] - $dx) . ' ' . $f($pts[$k + 1][1] - $t[$k + 1] * $dx)
                    . ' ' . $f($pts[$k + 1][0]) . ' ' . $f($pts[$k + 1][1]);
            }
        }
        $area = $line . ' L' . $f($pts[$n - 1][0]) . ' ' . $h . ' L' . $f($pts[0][0]) . ' ' . $h . ' Z';

        return ['line' => $line, 'area' => $area, 'points' => $pts];
    }
}

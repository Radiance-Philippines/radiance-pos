<?php
use Radiance\Lang;
use Radiance\Money;

/**
 * The operations heatmap (#112; owner, 2026-10-25: "mag add ng operational heatmap. para sa suggested opening and
 * closing time. i sama ang historical data."): when the shop sells, by day of the week and hour, over a period of its
 * history, and the opening and closing time that history suggests. Read only: a suggestion, nothing in the shop changes.
 *
 * What is counted: the completed sales and returns (the Transactions summary's own default, "Completed Sales and
 * Returns": sale_status 0, sale_type 0, 1 or 4) that have a line at the stock location chosen (or at any), at the hour
 * of their sale_time (the shop's own clock). A transaction is one sale; its amount is what its lines sold for (quantity x
 * price less the line's discount: the reports' sale price; a return below zero), tax never taken off and before the
 * cash rounding adjustment. A period is whole days ending yesterday: today is still selling.
 *
 * Reading: two grouped queries over the sale_time index, each sale's lines read by its key: by weekday and minute (count
 * and amount), and by day and hour (the first and last sale in it, the count). The answer of a period is kept for the
 * day in the shop's cache folder, checked against the report roll-ups' change marks (migrations/0002: every write to a
 * sale, its lines or payments marks its day in rollup_dirty; a roll-up build moves rollup_days' seq), so an old sale
 * edited or a roll-up rebuilt is read again; all history of 300,000 sales (226 MB) takes about 1.5 s the first time.
 *
 * The suggestion (DECISIONS.md, 2026-10-25), per day of the week with at least MIN_DAYS days of sales:
 * - the day runs from the middle of the longest quiet stretch of the clock (the hours with at most QUIET_PERCENT of the
 *   transactions; 2 AM for a shop shut from 10 PM to 7 AM), so a sale after midnight belongs to the night before;
 * - open at the OPEN_PERCENTILE-th percentile of those days' first sale (on 9 days of 10 the first customer came later),
 *   rounded down to the half hour; close at the CLOSE_PERCENTILE-th percentile of the last sale, rounded up past it;
 * - then an hour at either end with less than THIN_PERCENT of that weekday's transactions is left out: too little to
 *   cover a shift. Days with the same hours are said together.
 * Plain PHP; the database is any object with select / row / value (modules/db Db). Unit-tested: tests/ReportOperationsTest.php.
 */
final class Report_operations
{
    /** The periods offered: whole days back from yesterday; 'all' from the shop's first sale */
    public const PERIODS = ['30' => 30, '90' => 90, '180' => 180, '365' => 365, 'all' => 0];
    public const DEFAULT_PERIOD = '90';
    /** What the heatmap's colour shows: the transactions or their amount */
    public const MEASURES = ['count', 'amount'];
    public const OPEN_PERCENTILE = 10;
    public const CLOSE_PERCENTILE = 90;
    /** "95% of the transactions on these days happen between ..." */
    public const COVER = 95;
    /** An hour at either end of the suggested hours with less than this share of the day's transactions is left out */
    public const THIN_PERCENT = 2.0;
    /** A quiet hour of the clock (the day's boundary is in the longest stretch of them) */
    public const QUIET_PERCENT = 0.5;
    /** A day of the week needs this many days with sales in the period for a suggestion */
    public const MIN_DAYS = 4;
    public const STEP_MINUTES = 30;
    /** The colour steps of the heatmap above "none" */
    public const STEPS = 5;
    /** The hottest cells with their figure written in them */
    public const LABELLED = 5;
    /** Completed sales and returns (the engine's "complete": reports/rpos-report/src/sales.rs sale_type_sql) */
    public const COMPLETE = 's.sale_status = 0 AND s.sale_type IN (0, 1, 4)';
    private const CACHE_VERSION = 1;

    /**
     * @param object $db modules/db Db
     * @param string|null $cache_dir where a period's answer is kept for the day (null: never kept)
     * @param int $decimals the currency's decimals (a percent discount is rounded to them, as the reports do)
     */
    public function __construct(private object $db, private ?string $cache_dir = null, private int $decimals = 2)
    {
        $this->decimals = max(0, min(2, $decimals));
    }

    /** RPOS_TENANT_DIR/cache/operations, or the system's temporary folder without a shop */
    public static function default_cache_dir(): string
    {
        return (defined('RPOS_TENANT_DIR') ? constant('RPOS_TENANT_DIR') . '/cache' : sys_get_temp_dir() . '/rpos-reports-cache') . '/operations';
    }

    // ---------------------------------------------------------------------------------------------- the period

    /**
     * A period's days, from..to inclusive (Y-m-d), ending the day before $today; 'all' from $first_day (the shop's first
     * sale). null: nothing to read (no sale before today)
     * @return array{period: string, from: string, to: string, days: int}|null
     */
    public static function period_range(string $period, string $today, ?string $first_day): ?array
    {
        $period = isset(self::PERIODS[$period]) ? $period : self::DEFAULT_PERIOD;
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($day === false) {
            throw new InvalidArgumentException('radiance-pos operations: today is Y-m-d');
        }
        $to = $day->modify('-1 day');
        if (self::PERIODS[$period] === 0) {
            $first = $first_day !== null ? DateTimeImmutable::createFromFormat('!Y-m-d', substr($first_day, 0, 10)) : false;
            if ($first === false || $first > $to) {
                return null;
            }
            $from = $first;
        } else {
            $from = $to->modify('-' . (self::PERIODS[$period] - 1) . ' days');
        }

        return ['period' => $period, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'days' => (int) $from->diff($to)->days + 1];
    }

    /** period_range() for this shop: its first sale's day for 'all' (the sale_time index's first entry) */
    public function range(string $period, string $today): ?array
    {
        $first = $period === 'all' ? $this->db->value('SELECT sale_time FROM {sales} ORDER BY sale_time LIMIT 1') : null;

        return self::period_range($period, $today, $first !== null ? (string) $first : null);
    }

    // ---------------------------------------------------------------------------------------------- reading

    /**
     * The period's completed sales, by weekday and minute and by day and hour, at a stock location (null: any)
     * @return array{minutes: list<array{0: int, 1: int, 2: int, 3: int}>, hours: list<array{0: string, 1: int, 2: int, 3: int, 4: int}>, ms: float, cached: bool}
     *   minutes: [weekday 0 Sun .. 6 Sat, minute of the clock, transactions, amount at scale 5 (pesos x 100,000)];
     *   hours: [Y-m-d, hour, first minute, last minute, transactions]
     */
    public function read(string $from, string $to, ?int $location): array
    {
        $start = microtime(true);
        $file = null;
        $mark = $this->cache_dir !== null ? $this->change_mark($to) : null;
        if ($mark !== null) {
            $key = hash('sha256', implode('|', [self::CACHE_VERSION, $from, $to, $location ?? 'all', $this->decimals, $mark]));
            $file = $this->cache_dir . '/' . substr($key, 0, 40) . '.json';
            $kept = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
            if (is_array($kept) && isset($kept['minutes'], $kept['hours'])) {
                return ['minutes' => $kept['minutes'], 'hours' => $kept['hours'], 'ms' => (microtime(true) - $start) * 1000, 'cached' => true];
            }
        }
        $params = ['from' => $from, 'to' => DateTimeImmutable::createFromFormat('!Y-m-d', $to)->modify('+1 day')->format('Y-m-d')];
        $at = '';
        if ($location !== null) {
            $at = ' AND i.item_location = :location';
            $params['location'] = $location;
        }
        $range = 's.sale_time >= :from AND s.sale_time < :to AND ' . self::COMPLETE;
        // a year or more: the lines read in their own order and joined (a third faster over all of hss's history);
        // a shorter period: each sale's lines by its key (90 days of a 226 MB shop in tens of milliseconds)
        $long = (int) DateTimeImmutable::createFromFormat('!Y-m-d', $from)->diff(DateTimeImmutable::createFromFormat('!Y-m-d', $to))->days >= 364;
        $price = $this->sale_price_sql();
        $by_minute = $long
            ? "SELECT strftime('%w', t) AS dow, substr(t, 12, 5) AS minute, COUNT(*) AS n, SUM(amount) AS amount FROM (
                SELECT s.sale_time AS t, SUM($price) AS amount FROM {sales} s JOIN {sales_items} i ON i.sale_id = s.sale_id
                WHERE $range$at GROUP BY s.sale_id) x GROUP BY dow, minute"
            : "SELECT dow, minute, COUNT(*) AS n, SUM(amount) AS amount FROM (
                SELECT strftime('%w', s.sale_time) AS dow, substr(s.sale_time, 12, 5) AS minute,
                    (SELECT SUM($price) FROM {sales_items} i WHERE i.sale_id = s.sale_id$at) AS amount
                FROM {sales} s WHERE $range
            ) x WHERE amount IS NOT NULL GROUP BY dow, minute";
        $with_lines = $long ? "s.sale_id IN (SELECT i.sale_id FROM {sales_items} i WHERE 1 = 1$at)" : "EXISTS (SELECT 1 FROM {sales_items} i WHERE i.sale_id = s.sale_id$at)";
        $minutes = [];
        foreach ($this->db->select($by_minute, $params) as $r) {
            $minutes[] = [(int) $r['dow'], self::minute((string) $r['minute']), (int) $r['n'], (int) round((float) $r['amount'])];
        }
        $hours = [];
        foreach ($this->db->select(
            "SELECT substr(s.sale_time, 1, 10) AS day, substr(s.sale_time, 12, 2) AS hour, MIN(substr(s.sale_time, 12, 5)) AS first,
                MAX(substr(s.sale_time, 12, 5)) AS last, COUNT(*) AS n
             FROM {sales} s WHERE $range AND $with_lines
             GROUP BY day, hour",
            $params
        ) as $r) {
            $hours[] = [(string) $r['day'], (int) $r['hour'], self::minute((string) $r['first']), self::minute((string) $r['last']), (int) $r['n']];
        }
        if ($file !== null) {
            $this->keep($file, ['minutes' => $minutes, 'hours' => $hours]);
        }

        return ['minutes' => $minutes, 'hours' => $hours, 'ms' => (microtime(true) - $start) * 1000, 'cached' => false];
    }

    /**
     * A line's sale price at scale 5, as the reports work it out (reports/rpos-report/src/sales.rs sale_price): quantity x
     * price less ROUND(quantity x price x discount / 100) to the currency's decimals for a percent discount, else
     * quantity x (price - discount). In whole numbers (SQLite divides integers toward zero; half away from zero by hand).
     */
    private function sale_price_sql(): string
    {
        $qpd = 'i.quantity_purchased * i.item_unit_price * i.discount';
        $unit = 10 ** (9 - $this->decimals);
        $half = intdiv($unit, 2);
        $to5 = 10 ** (5 - $this->decimals);

        return "CASE WHEN i.discount_type = 0 THEN i.quantity_purchased * i.item_unit_price"
            . " - (CASE WHEN $qpd >= 0 THEN ($qpd + $half) / $unit ELSE -(($half - $qpd) / $unit) END) * $to5"
            . " ELSE i.quantity_purchased * (i.item_unit_price - i.discount) END";
    }

    /**
     * The roll-ups' change marks for the days up to $to: the days marked changed and their changes, and the last build;
     * null when the shop file has no roll-ups (then nothing is kept)
     */
    private function change_mark(string $to): ?string
    {
        try {
            $dirty = $this->db->row('SELECT COUNT(*) AS days, COALESCE(SUM(n), 0) AS n FROM {rollup_dirty} WHERE day <= :to', ['to' => $to]);
            $built = $this->db->value('SELECT COALESCE(MAX(seq), 0) FROM {rollup_days}');
        } catch (\Throwable) {
            return null;
        }

        return (int) ($dirty['days'] ?? 0) . ':' . (int) ($dirty['n'] ?? 0) . ':' . (int) $built;
    }

    /** Keeps an answer (and lets go of the ones over two days old); a folder that cannot be written keeps nothing */
    private function keep(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*.json') ?: [] as $old) {
            if (@filemtime($old) < time() - 2 * 86400) {
                @unlink($old);
            }
        }
        if (@file_put_contents($file . '.tmp', json_encode($data), LOCK_EX) !== false) {
            @chmod($file . '.tmp', 0600);
            @rename($file . '.tmp', $file);
        }
    }

    /** "07:42" -> 462 */
    private static function minute(string $hh_mm): int
    {
        return (int) substr($hh_mm, 0, 2) * 60 + (int) substr($hh_mm, 3, 2);
    }

    // ---------------------------------------------------------------------------------------------- the heatmap

    /**
     * The heatmap of read()'s answer: per weekday (ISO: 1 Monday .. 7 Sunday) and hour of the clock, the transactions and
     * their amount over the period, the days that weekday had sales (a cell's average is per such day), the whole day's
     * figures, and the period's
     * @return array{cells: array<int, array<int, array{n: int, amount: int}>>, days: array<int, int>, day_totals: array<int, array{n: int, amount: int}>, n: int, amount: int, open_days: int}
     *   amounts in centavos
     */
    public static function grid(array $data): array
    {
        $cells = [];
        $scaled = [];
        foreach (range(1, 7) as $w) {
            for ($h = 0; $h < 24; $h++) {
                $cells[$w][$h] = ['n' => 0, 'amount' => 0];
                $scaled[$w][$h] = 0;
            }
        }
        $total5 = 0;
        foreach ($data['minutes'] as [$dow, $minute, $n, $amount]) {
            $w = $dow === 0 ? 7 : $dow;
            $h = intdiv($minute, 60);
            $cells[$w][$h]['n'] += $n;
            $scaled[$w][$h] += $amount;
            $total5 += $amount;
        }
        $day_totals = [];
        foreach ($cells as $w => $row) {
            $sum5 = 0;
            foreach ($row as $h => $cell) {
                $cells[$w][$h]['amount'] = Money::rescale($scaled[$w][$h], 5, 2);
                $sum5 += $scaled[$w][$h];
            }
            $day_totals[$w] = ['n' => array_sum(array_column($row, 'n')), 'amount' => Money::rescale($sum5, 5, 2)];
        }
        $days = array_fill(1, 7, 0);
        $seen = [];
        foreach ($data['hours'] as [$day]) {
            if (!isset($seen[$day])) {
                $seen[$day] = true;
                $days[(int) DateTimeImmutable::createFromFormat('!Y-m-d', $day)->format('N')]++;
            }
        }

        return ['cells' => $cells, 'days' => $days, 'day_totals' => $day_totals, 'n' => array_sum(array_column($day_totals, 'n')),
            'amount' => Money::rescale($total5, 5, 2), 'open_days' => count($seen)];
    }

    /**
     * What a cell shows in a measure: its average per day that weekday had sales (transactions, or centavos)
     * @param array{n: int, amount: int} $cell
     */
    public static function average(array $cell, string $measure, int $days): float
    {
        return $days > 0 ? ($measure === 'amount' ? $cell['amount'] : $cell['n']) / $days : 0.0;
    }

    /** The colour step of a value: 0 for none (or below zero), else 1 .. STEPS by its share of the largest */
    public static function step(float $value, float $max): int
    {
        if ($value <= 0 || $max <= 0) {
            return 0;
        }

        return max(1, min(self::STEPS, (int) ceil($value / $max * self::STEPS - 1e-9)));
    }

    // ---------------------------------------------------------------------------------------------- the suggestion

    /**
     * The hour the shop's day starts at: the middle of the longest run of quiet hours of the clock (at most QUIET_PERCENT
     * of the period's transactions, or the quietest there is), round the clock; 0 without sales
     * @param array<int, int> $by_hour transactions per hour of the clock (0 .. 23)
     */
    public static function day_start(array $by_hour): int
    {
        $total = array_sum($by_hour);
        if ($total <= 0) {
            return 0;
        }
        $counts = [];
        for ($h = 0; $h < 24; $h++) {
            $counts[$h] = (int) ($by_hour[$h] ?? 0);
        }
        $limit = max(min($counts), $total * self::QUIET_PERCENT / 100);
        $quiet = array_map(static fn (int $n): bool => $n <= $limit, $counts);
        if (!in_array(false, $quiet, true)) {
            return 0;
        }
        // start from a busy hour so a run across midnight is one run
        $begin = (int) array_search(false, $quiet, true);
        $best = [0, 0];
        $run = null;
        for ($i = 1; $i <= 24; $i++) {
            $h = ($begin + $i) % 24;
            if ($quiet[$h]) {
                $run ??= [$h, 0];
                $run[1]++;
                if ($run[1] > $best[1]) {
                    $best = $run;
                }
            } else {
                $run = null;
            }
        }

        return ($best[0] + intdiv($best[1], 2)) % 24;
    }

    /**
     * The suggested opening and closing time per day of the week, and the days with the same hours together
     * @return array{start: int, weekdays: array<int, array<string, mixed>>, groups: list<array<string, mixed>>}
     *   start: the hour the day starts at (day_start); weekdays[1 .. 7]: days (with sales), status ok / few / closed and
     *   for ok: first and last (the percentiles), open and close (minutes from midnight; close up to 1440 and, for a day
     *   that starts after midnight, past it), left_out (hours of the clock), n (transactions); groups: days (ISO list),
     *   open, close, from / to (the COVER span), before / after (transactions an hour on average outside the hours, or
     *   null: none), left_out (list of [hour of the clock, share %])
     */
    public static function suggest(array $data): array
    {
        $by_hour = array_fill(0, 24, 0);
        foreach ($data['minutes'] as [, $minute, $n]) {
            $by_hour[intdiv($minute, 60)] += $n;
        }
        $start = self::day_start($by_hour);
        $offset = $start * 60;
        // a minute of the clock -> [the days to move it to its own day (-1, 0 or +1), the minutes since that day started]
        $place = static function (int $minute) use ($start, $offset): array {
            $hour = intdiv($minute, 60);
            $shift = $start < 12 ? ($hour < $start ? -1 : 0) : ($hour >= $start ? 1 : 0);

            return [$shift, (($minute - $offset) % 1440 + 1440) % 1440];
        };
        // first and last sale of each business day, its weekday
        $days = [];
        foreach ($data['hours'] as [$day, $hour, $first, $last, $n]) {
            [$shift] = $place($hour * 60);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day)->modify(($shift >= 0 ? '+' : '') . $shift . ' days');
            $key = $date->format('Y-m-d');
            [, $f] = $place($first);
            [, $l] = $place($last);
            $days[$key] ??= ['w' => (int) $date->format('N'), 'first' => $f, 'last' => $l];
            $days[$key]['first'] = min($days[$key]['first'], $f);
            $days[$key]['last'] = max($days[$key]['last'], $l);
        }
        // transactions per business weekday and minute of its day
        $histogram = array_fill(1, 7, []);
        foreach ($data['minutes'] as [$dow, $minute, $n]) {
            [$shift, $at] = $place($minute);
            $w = ((($dow === 0 ? 7 : $dow) - 1 + $shift) % 7 + 7) % 7 + 1;
            $histogram[$w][$at] = ($histogram[$w][$at] ?? 0) + $n;
        }
        $weekdays = [];
        foreach (range(1, 7) as $w) {
            $mine = array_values(array_filter($days, static fn (array $d): bool => $d['w'] === $w));
            $count = count($mine);
            $total = array_sum($histogram[$w]);
            if ($count === 0 || $total <= 0) {
                $weekdays[$w] = ['days' => $count, 'status' => 'closed', 'n' => $total];
                continue;
            }
            if ($count < self::MIN_DAYS) {
                $weekdays[$w] = ['days' => $count, 'status' => 'few', 'n' => $total];
                continue;
            }
            $firsts = array_column($mine, 'first');
            $lasts = array_column($mine, 'last');
            sort($firsts);
            sort($lasts);
            $p_open = (int) round(self::percentile($firsts, self::OPEN_PERCENTILE));
            $p_close = (int) round(self::percentile($lasts, self::CLOSE_PERCENTILE));
            $open = intdiv($p_open, self::STEP_MINUTES) * self::STEP_MINUTES;
            $close = min(1440, intdiv($p_close + self::STEP_MINUTES, self::STEP_MINUTES) * self::STEP_MINUTES);
            $hours = array_fill(0, 24, 0);
            foreach ($histogram[$w] as $at => $n) {
                $hours[intdiv($at, 60)] += $n;
            }
            $left_out = [];
            while ($open < $close && $hours[intdiv($open, 60)] / $total * 100 < self::THIN_PERCENT) {
                $left_out[] = intdiv($open, 60);
                $open = (intdiv($open, 60) + 1) * 60;
            }
            while ($close > $open && $hours[intdiv($close - 1, 60)] / $total * 100 < self::THIN_PERCENT) {
                $left_out[] = intdiv($close - 1, 60);
                $close = intdiv($close - 1, 60) * 60;
            }
            if ($open >= $close) {
                $weekdays[$w] = ['days' => $count, 'status' => 'few', 'n' => $total];
                continue;
            }
            $weekdays[$w] = ['days' => $count, 'status' => 'ok', 'n' => $total, 'first' => $p_open + $offset, 'last' => $p_close + $offset,
                'open' => $open + $offset, 'close' => $close + $offset, 'left_out' => array_map(static fn (int $h): int => ($h + $start) % 24, $left_out),
                'business' => [$open, $close]];
        }
        // the days with the same hours, in the week's order
        $groups = [];
        foreach ($weekdays as $w => $s) {
            if ($s['status'] !== 'ok') {
                continue;
            }
            $key = $s['open'] . '-' . $s['close'];
            $groups[$key] ??= ['days' => [], 'open' => $s['open'], 'close' => $s['close']];
            $groups[$key]['days'][] = $w;
        }
        $out = [];
        foreach ($groups as $g) {
            [$open, $close] = $weekdays[$g['days'][0]]['business'];
            $merged = [];
            $hours = array_fill(0, 24, 0);
            $day_count = 0;
            foreach ($g['days'] as $w) {
                foreach ($histogram[$w] as $at => $n) {
                    $merged[$at] = ($merged[$at] ?? 0) + $n;
                    $hours[intdiv($at, 60)] += $n;
                }
                $day_count += $weekdays[$w]['days'];
            }
            ksort($merged);
            $total = array_sum($merged);
            $tail = (100 - self::COVER) / 2;
            $before = array_filter($merged, static fn (int $at): bool => $at < $open, ARRAY_FILTER_USE_KEY);
            $after = array_filter($merged, static fn (int $at): bool => $at >= $close, ARRAY_FILTER_USE_KEY);
            $rate = static function (array $part, float $hours) use ($day_count): ?float {
                return $part === [] || $hours <= 0 ? null : array_sum($part) / $day_count / $hours;
            };
            $left = [];
            foreach ($g['days'] as $w) {
                foreach ($weekdays[$w]['left_out'] as $h) {
                    $left[$h] = true;
                }
            }
            $left_out = [];
            foreach (array_keys($left) as $h) {
                $left_out[] = [$h, $hours[(($h - $start) % 24 + 24) % 24] / $total * 100];
            }
            usort($left_out, static fn (array $a, array $b): int => (($a[0] - $start + 24) % 24) <=> (($b[0] - $start + 24) % 24));
            $out[] = $g + [
                'from' => self::histogram_percentile($merged, $tail) + $offset,
                'to' => self::histogram_percentile($merged, 100 - $tail) + $offset,
                'before' => $rate($before, $before === [] ? 0 : ($open - intdiv((int) array_key_first($before), 60) * 60) / 60),
                'after' => $rate($after, $after === [] ? 0 : ((intdiv((int) array_key_last($after), 60) + 1) * 60 - $close) / 60),
                'left_out' => $left_out,
                'n' => $total,
            ];
        }
        foreach ($weekdays as $w => $s) {
            unset($weekdays[$w]['business']);
        }

        return ['start' => $start, 'weekdays' => $weekdays, 'groups' => $out];
    }

    /**
     * The p-th percentile of sorted values, between the two nearest (as a spreadsheet's PERCENTILE.INC)
     * @param list<int|float> $sorted
     */
    public static function percentile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) {
            throw new InvalidArgumentException('radiance-pos operations: a percentile of nothing');
        }
        $rank = $p / 100 * ($n - 1);
        $low = (int) floor($rank);
        $high = (int) ceil($rank);

        return $sorted[$low] + ($sorted[$high] - $sorted[$low]) * ($rank - $low);
    }

    /**
     * The minute by which p percent of the transactions have happened (the nearest rank: at least p% at or before it)
     * @param array<int, int> $histogram minute => transactions, in order
     */
    public static function histogram_percentile(array $histogram, float $p): int
    {
        $total = array_sum($histogram);
        $rank = max(1, (int) ceil($p / 100 * $total - 1e-9));
        $seen = 0;
        foreach ($histogram as $minute => $n) {
            $seen += $n;
            if ($seen >= $rank) {
                return (int) $minute;
            }
        }

        return (int) array_key_last($histogram);
    }

    // ---------------------------------------------------------------------------------------------- the words

    /** A time of the clock: 7:30 AM (a minute past midnight of the next day too: 1:00 AM) */
    public static function time_text(int $minute): string
    {
        $minute = (($minute % 1440) + 1440) % 1440;
        $h = intdiv($minute, 60);

        return ($h % 12 === 0 ? 12 : $h % 12) . ':' . str_pad((string) ($minute % 60), 2, '0', STR_PAD_LEFT) . ' ' . ($h < 12 ? 'AM' : 'PM');
    }

    /** An hour of the clock as a range: 6–7 AM, 11 AM–12 PM, 9–10 PM */
    public static function hour_text(int $hour): string
    {
        $name = static fn (int $h): array => [($h % 12 === 0 ? 12 : $h % 12), ($h % 24) < 12 ? 'AM' : 'PM'];
        [$a, $am] = $name($hour % 24);
        [$b, $bm] = $name(($hour + 1) % 24);

        return $am === $bm ? $a . '–' . $b . ' ' . $bm : $a . ' ' . $am . '–' . $b . ' ' . $bm;
    }

    /** The heatmap's column head: 12 AM, 1 AM ... 12 PM ... 11 PM */
    public static function hour_label(int $hour): string
    {
        return ($hour % 12 === 0 ? 12 : $hour % 12) . ' ' . ($hour < 12 ? 'AM' : 'PM');
    }

    /** @return list<string> the weekdays' short names, ISO order (1 Monday .. 7 Sunday) */
    public static function weekday_names(): array
    {
        $names = explode(',', Lang::line('rpos_reports_chart_weekdays'));
        $out = [];
        foreach (range(1, 7) as $w) {
            $out[$w] = $names[$w % 7] ?? (string) $w;
        }

        return $out;
    }

    /** Days of the week as the shop reads them: Mon–Sat, Mon, Wed–Fri, Sun; all seven: Every day */
    public static function days_text(array $days): string
    {
        sort($days);
        if ($days === range(1, 7)) {
            return Lang::line('rpos_reports_ops_every_day');
        }
        $names = self::weekday_names();
        $runs = [];
        foreach ($days as $w) {
            $last = count($runs) - 1;
            if ($last >= 0 && end($runs[$last]) === $w - 1) {
                $runs[$last][] = $w;
            } else {
                $runs[] = [$w];
            }
        }

        return implode(', ', array_map(static fn (array $run): string => count($run) === 1 ? $names[$run[0]]
            : $names[$run[0]] . (count($run) === 2 ? ', ' : '–') . $names[end($run)], $runs));
    }

    /** Hours a group opens: 7:30 AM–9:30 PM */
    public static function hours_text(int $open, int $close): string
    {
        return self::time_text($open) . '–' . self::time_text($close);
    }

    /** One line of every group: Mon–Sat 7:30 AM–9:30 PM · Sun 8:00 AM–6:00 PM; '' without a suggestion */
    public static function headline(array $suggestion): string
    {
        return implode(' · ', array_map(static fn (array $g): string => self::days_text($g['days']) . ' ' . self::hours_text($g['open'], $g['close']), $suggestion['groups']));
    }

    /** An average: one decimal under 10 (0.4, 1.3; 2 for 2.0; <0.1 for less, never a 0 that had sales), whole above (26) */
    public static function figure(float $value): string
    {
        if ($value > 0 && $value < 0.05) {
            return '<0.1';
        }

        return $value > 0 && $value < 10 ? (string) preg_replace('/\.0$/', '', number_format($value, 1)) : number_format($value);
    }
}

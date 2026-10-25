<?php
/**
 * The marks of the graphical reports' dashboards (Report_dashboard), drawn here as HTML and SVG: no chart library, so
 * a chart prints, works on the cashiers' old Chrome and is on the page before any script runs. Owner, 2026-10-25, of a
 * category pie with its labels on each other: "convert to donut?", then "pls upgrade the graphical dashboards", "not
 * just donut", "like a meaningfil graphical not just one", "all graphical reports.".
 *
 * The forms (skills/dataviz):
 * - part-to-whole: a donut of at most 6 parts (the 5 largest, the rest as Other in grey), the whole in its middle, a
 *   legend with every part's amount and share; none for a single part (Report_dashboard ranks instead when the rest
 *   outweighs the 5 largest);
 * - ranking: horizontal bars of one colour, largest first, the amount at the end of each, a loss in the danger colour;
 * - over time: sales as an area and profit as a line on ONE peso axis (never two scales); counts as columns of their own;
 * - when (the operations heatmap, #112): day of the week x hour as a grid of cells in ONE hue, light to dark (sequential,
 *   never the categorical slots), "none" its own light cell, the hottest cells' figures written in, a stepped legend.
 * Colours: the validated 8-slot categorical palette, light and dark (public/css/rpos-reports.css, .rpos-rc-s1 ... s8):
 * the donut's parts by rank; each measure keeps its own slot on every chart (sales 1, transactions 2, profit 3,
 * quantity 7). The light mode's lighter slots sit under 3:1 on white, so every mark has its words beside it (the legend,
 * the amount on the bar) and the report's table is a link away.
 * Hover / tap: [data-rpos-tip] (public/js/rpos-reports.js) shows the mark's words in a tip.
 * Every value given here is already written out (the $text of each); this class only places them.
 */
final class Report_charts
{
    /** The donut's parts at most (the 5 largest and Other) */
    public const DONUT_PARTS = 6;
    /** The x-axis labels a trend or a row of columns shows at most (every n-th) */
    public const AXIS_LABELS = 8;

    /**
     * A donut: the parts' shares of their whole
     * @param list<array{label: string, value: int, text: string}> $parts largest first; only those above zero are drawn
     * @param callable(int): string $money writes Other's amount
     */
    public static function donut(array $parts, string $center_value, string $center_label, string $other_label, callable $money): string
    {
        $parts = array_values(array_filter($parts, static fn (array $p): bool => $p['value'] > 0));
        if (count($parts) > self::DONUT_PARTS) {
            $rest = array_slice($parts, self::DONUT_PARTS - 1);
            $sum = array_sum(array_column($rest, 'value'));
            $parts = array_slice($parts, 0, self::DONUT_PARTS - 1);
            $parts[] = ['label' => str_replace('%1', (string) count($rest), $other_label), 'value' => $sum, 'text' => $money($sum), 'other' => true];
        }
        $total = array_sum(array_column($parts, 'value'));
        // one part is not a share of anything (its figure says it)
        if ($total <= 0 || count($parts) < 2) {
            return '';
        }
        $gap = count($parts) > 1 ? 0.8 : 0.0;
        $at = 0.0;
        $rings = '';
        $legend = '';
        foreach ($parts as $i => $p) {
            $share = $p['value'] / $total * 100;
            $class = !empty($p['other']) ? 'rpos-rc-other' : 'rpos-rc-s' . ($i + 1);
            $tip = $p['label'] . ' · ' . $p['text'] . ' · ' . self::pct($share);
            $len = max(0.0, $share - $gap);
            // a circle of circumference 100 (r = 15.9155): each part one dash, from the top, clockwise
            $rings .= '<circle class="rpos-rc-ring ' . $class . '" cx="21" cy="21" r="15.9155" pathLength="100"'
                . ' stroke-dasharray="' . self::num($len) . ' ' . self::num(100 - $len) . '" stroke-dashoffset="' . self::num(25 - $at - $gap / 2) . '"'
                . ' data-rpos-tip="' . rpos_e($tip) . '"><title>' . rpos_e($tip) . '</title></circle>';
            $at += $share;
            $legend .= '<li data-rpos-tip="' . rpos_e($tip) . '"><span class="rpos-rc-swatch ' . $class . '" aria-hidden="true"></span>'
                . '<span class="rpos-rc-legend-label">' . rpos_e($p['label']) . '</span>'
                . '<span class="rpos-rc-legend-value">' . rpos_e($p['text']) . '</span>'
                . '<span class="rpos-rc-legend-pct">' . rpos_e(self::pct($share)) . '</span></li>';
        }

        return '<div class="rpos-rc-donut">'
            . '<div class="rpos-rc-donut-figure"><svg viewBox="0 0 42 42" role="img" aria-label="' . rpos_e($center_label . ' ' . $center_value) . '">'
            . '<circle class="rpos-rc-ring-track" cx="21" cy="21" r="15.9155"></circle>' . $rings . '</svg>'
            . '<div class="rpos-rc-donut-center"><strong>' . rpos_e($center_value) . '</strong><span>' . rpos_e($center_label) . '</span></div></div>'
            . '<ul class="rpos-rc-legend">' . $legend . '</ul></div>';
    }

    /**
     * Ranked bars: one colour ($slot), the longest the largest; a value below zero in the danger colour
     * @param list<array{label: string, value: int, text: string, note?: string}> $rows in the order to show
     */
    public static function bars(array $rows, int $slot): string
    {
        if ($rows === []) {
            return '';
        }
        $top = max(1, max(array_map(static fn (array $r): int => abs($r['value']), $rows)));
        $html = '<ol class="rpos-rc-bars">';
        foreach ($rows as $r) {
            $width = $r['value'] === 0 ? 0 : max(1.5, abs($r['value']) / $top * 100);
            $note = (string) ($r['note'] ?? '');
            $tip = $r['label'] . ' · ' . $r['text'] . ($note !== '' ? ' · ' . $note : '');
            // the name, then its note and amount on the right, over the bar
            $html .= '<li data-rpos-tip="' . rpos_e($tip) . '"><div class="rpos-rc-bar-head"><span class="rpos-rc-bar-label">' . rpos_e($r['label']) . '</span>'
                . ($note !== '' ? '<span class="rpos-rc-bar-note">' . rpos_e($note) . '</span>' : '')
                . '<span class="rpos-rc-bar-value">' . rpos_e($r['text']) . '</span></div>'
                . '<div class="rpos-rc-bar-track"><span class="rpos-rc-bar ' . ($r['value'] < 0 ? 'is-negative' : 'rpos-rc-s' . $slot) . '" style="--w: ' . self::num($width) . '%"></span></div></li>';
        }

        return $html . '</ol>';
    }

    /**
     * Columns over time or over the week: one colour ($slot), the largest one's amount written above it, every one's in
     * its tip; at most AXIS_LABELS labels under them
     * @param list<array{label: string, sub?: string, value: int, text: string, tip?: string}> $cols
     */
    public static function columns(array $cols, int $slot): string
    {
        if ($cols === []) {
            return '';
        }
        $top = max(1, max(array_map(static fn (array $c): int => max(0, $c['value']), $cols)));
        $best = array_search(max(array_column($cols, 'value')), array_column($cols, 'value'), true);
        $every = max(1, (int) ceil(count($cols) / self::AXIS_LABELS));
        $html = '<ol class="rpos-rc-columns" style="--n: ' . count($cols) . '">';
        foreach ($cols as $i => $c) {
            $height = $c['value'] <= 0 ? 0 : max(2, $c['value'] / $top * 100);
            $tip = (string) ($c['tip'] ?? ($c['label'] . (isset($c['sub']) ? ' ' . $c['sub'] : '') . ' · ' . $c['text']));
            $label = $i % $every === 0 || $i === count($cols) - 1 ? rpos_e($c['label']) . (isset($c['sub']) ? '<small>' . rpos_e($c['sub']) . '</small>' : '') : '';
            $html .= '<li data-rpos-tip="' . rpos_e($tip) . '"><span class="rpos-rc-column-plot">'
                . ($i === $best && $c['value'] > 0 ? '<span class="rpos-rc-column-value" style="--h: ' . self::num($height) . '%">' . rpos_e($c['text']) . '</span>' : '')
                . '<span class="rpos-rc-column ' . 'rpos-rc-s' . $slot . '" style="--h: ' . self::num($height) . '%"></span></span>'
                . '<span class="rpos-rc-column-label" aria-hidden="true">' . $label . '</span></li>';
        }

        return $html . '</ol>';
    }

    /**
     * Two money measures over time on one axis: $a as an area (sales), $b as a line (profit); the axis from the lower
     * of zero and the least value to the largest, three gridlines with their amounts; a column per point to hover
     * @param list<array{label: string, sub?: string, a: int, b: int, tip: string}> $points
     * @param callable(int): string $short writes an axis amount (₱12.5k)
     */
    public static function trend(array $points, string $a_name, string $b_name, callable $short): string
    {
        $n = count($points);
        if ($n === 0) {
            return '';
        }
        $w = 700;
        $h = 200;
        $values = array_merge(array_column($points, 'a'), array_column($points, 'b'));
        $low = min(0, min($values));
        $high = max(1, max($values));
        // a round top: 1, 2, 2.5 or 5 times a power of ten, so the gridlines read as round amounts
        $high = self::nice($high - $low) + $low;
        $y = static fn (int $v): float => $h - ($v - $low) / ($high - $low) * $h;
        $x = static fn (int $i): float => $n === 1 ? $w / 2 : $i / ($n - 1) * $w;
        $line = static function (string $key) use ($points, $x, $y): string {
            $out = '';
            foreach ($points as $i => $p) {
                $out .= ($i === 0 ? 'M' : 'L') . self::num($x($i)) . ' ' . self::num($y($p[$key]));
            }

            return $out;
        };
        $base = self::num($y(0));
        $area = $line('a') . 'L' . self::num($x($n - 1)) . ' ' . $base . 'L' . self::num($x(0)) . ' ' . $base . 'Z';
        $grid = '';
        $ticks = '';
        foreach ([0, 0.5, 1] as $f) {
            $v = (int) round($low + ($high - $low) * $f);
            $grid .= '<line class="rpos-rc-grid' . ($v === 0 ? ' is-zero' : '') . '" x1="0" x2="' . $w . '" y1="' . self::num($y($v)) . '" y2="' . self::num($y($v)) . '"></line>';
            $ticks .= '<span style="--y: ' . self::num(($y($v)) / $h * 100) . '%">' . rpos_e($short($v)) . '</span>';
        }
        if ($low < 0) {
            $grid .= '<line class="rpos-rc-grid is-zero" x1="0" x2="' . $w . '" y1="' . $base . '" y2="' . $base . '"></line>';
        }
        // the points (45 or fewer) as round dots over the stretched drawing, so they stay round
        $dots = '';
        if ($n <= 45) {
            foreach ($points as $i => $p) {
                $dots .= '<span class="rpos-rc-dot rpos-rc-s1" style="--x: ' . self::num($x($i) / $w * 100) . '%; --y: ' . self::num($y($p['a']) / $h * 100) . '%"></span>';
            }
        }
        $every = max(1, (int) ceil($n / self::AXIS_LABELS));
        $hits = '';
        $labels = '';
        foreach ($points as $i => $p) {
            // the first and last point sit on the plot's edges: their cells are half a step, so no cell reaches past
            // the plot (owner, 2026-10-25, a page that scrolled sideways: "ma yextra space sa kanan??")
            $at = $n > 1 && $i === 0 ? ' style="--at: 0%"' : ($n > 1 && $i === $n - 1 ? ' style="--at: 100%"' : '');
            $hits .= '<li data-rpos-tip="' . rpos_e($p['tip']) . '"' . $at . '></li>';
            $show = $i % $every === 0 || $i === $n - 1;
            $labels .= '<span style="--x: ' . self::num($x($i) / $w * 100) . '%">' . ($show ? rpos_e($p['label']) . (isset($p['sub']) ? '<small>' . rpos_e($p['sub']) . '</small>' : '') : '') . '</span>';
        }

        return '<div class="rpos-rc-trend">'
            . '<ul class="rpos-rc-keys"><li><span class="rpos-rc-swatch rpos-rc-s1" aria-hidden="true"></span>' . rpos_e($a_name) . '</li>'
            . '<li><span class="rpos-rc-swatch is-line rpos-rc-s3" aria-hidden="true"></span>' . rpos_e($b_name) . '</li></ul>'
            . '<div class="rpos-rc-trend-plot"><div class="rpos-rc-ticks" aria-hidden="true">' . $ticks . '</div>'
            . '<div class="rpos-rc-trend-area"><svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">' . $grid
            . '<path class="rpos-rc-area rpos-rc-s1" d="' . $area . '"></path>'
            . '<path class="rpos-rc-line rpos-rc-s1" d="' . $line('a') . '"></path>'
            . '<path class="rpos-rc-line rpos-rc-s3" d="' . $line('b') . '"></path></svg>' . $dots
            . '<ol class="rpos-rc-hits" style="grid-template-columns: ' . ($n === 1 ? '1fr' : '1fr' . ($n > 2 ? ' repeat(' . ($n - 2) . ', 2fr)' : '') . ' 1fr') . '">' . $hits . '</ol></div></div>'
            . '<div class="rpos-rc-trend-labels" aria-hidden="true">' . $labels . '</div></div>';
    }

    /**
     * A heatmap (#112): rows x columns of cells in one hue, light to dark by their step (0 none .. 5 the most: the
     * validated blue ramp, light and dark, public/css/rpos-reports.css 6.), the figure written in the cells given one,
     * every cell's words in its tip (hover or tap); a legend of the steps above it; a figure at the end of each row. On a
     * phone the grid scrolls sideways inside its own box, the rows' names staying in view; the page never does. The
     * grid is a picture to screen readers: its figures are the table beside it (the caller's).
     * @param list<string> $rows the rows' names
     * @param list<string> $columns the columns' heads
     * @param list<list<array{step: int, tip: string, label?: string}>> $cells [row][column]
     * @param list<array{0: int, 1: string}> $legend [step, its words], none first
     * @param list<string> $ends the figure at the end of each row ([]: none)
     */
    public static function heatmap(array $rows, array $columns, array $cells, array $legend, string $legend_title, string $end_title = '', array $ends = []): string
    {
        $html = '<div class="rpos-rc-heat"><div class="rpos-rc-heat-legend"><span class="rpos-rc-heat-legend-title">' . rpos_e($legend_title) . '</span><ol>';
        foreach ($legend as [$step, $text]) {
            $html .= '<li><span class="rpos-rc-heat-swatch rpos-rc-h' . (int) $step . '" aria-hidden="true"></span>' . rpos_e($text) . '</li>';
        }
        $html .= '</ol></div><div class="rpos-rc-heat-scroll"><div class="rpos-rc-heat-grid' . ($ends !== [] ? ' has-ends' : '') . '" style="--cols: ' . count($columns) . '" aria-hidden="true">'
            . '<span class="rpos-rc-heat-corner"></span>';
        foreach ($columns as $column) {
            $html .= '<span class="rpos-rc-heat-col">' . rpos_e($column) . '</span>';
        }
        if ($ends !== []) {
            $html .= '<span class="rpos-rc-heat-end is-head">' . rpos_e($end_title) . '</span>';
        }
        foreach ($rows as $r => $name) {
            $html .= '<span class="rpos-rc-heat-row">' . rpos_e($name) . '</span>';
            foreach ($cells[$r] ?? [] as $cell) {
                $html .= '<span class="rpos-rc-heat-cell rpos-rc-h' . (int) $cell['step'] . (isset($cell['label']) ? ' is-labelled' : '') . '" data-rpos-tip="' . rpos_e($cell['tip']) . '">'
                    . (isset($cell['label']) ? rpos_e($cell['label']) : '') . '</span>';
            }
            if ($ends !== []) {
                $html .= '<span class="rpos-rc-heat-end">' . rpos_e($ends[$r] ?? '') . '</span>';
            }
        }

        return $html . '</div></div></div>';
    }

    /**
     * Whether a donut of these parts would say something: at least 2, and the 5 largest more than the rest (else it is
     * mostly grey Other: rank them instead)
     * @param list<int> $values largest first
     */
    public static function donut_fits(array $values): bool
    {
        $values = array_values(array_filter($values, static fn (int $v): bool => $v > 0));
        if (count($values) < 2) {
            return false;
        }
        if (count($values) <= self::DONUT_PARTS) {
            return true;
        }

        return array_sum(array_slice($values, 0, self::DONUT_PARTS - 1)) >= array_sum(array_slice($values, self::DONUT_PARTS - 1));
    }

    /** 42.3% (one decimal under 10%, none above) */
    public static function pct(float $share): string
    {
        return ($share < 10 && $share > 0 ? number_format($share, 1) : (string) round($share)) . '%';
    }

    /** The span rounded up to 1, 2, 2.5 or 5 times a power of ten */
    public static function nice(int $span): int
    {
        if ($span <= 0) {
            return 1;
        }
        $power = 10 ** (int) floor(log10($span));
        foreach ([1, 2, 2.5, 5, 10] as $step) {
            if ($span <= $step * $power) {
                return (int) ceil($step * $power);
            }
        }

        return $span;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }
}

<?php
require_once __DIR__ . '/Report_operations.php';
require_once __DIR__ . '/Report_charts.php';
require_once __DIR__ . '/Report_filters.php';
require_once __DIR__ . '/bir/Bir_format.php';

use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

/**
 * Reports > Graphical > Operations heatmap (#112), its print view and its CSV file:
 *
 *   reports/operations_heatmap/<period>/<location>/<measure>[?format=print|csv]
 *
 * period: 30, 90 (the default), 180, 365 or all (Report_operations::PERIODS); location: all or one of the person's own
 * stock locations of Sales (a URL naming another is refused, as every report); measure: count or amount, what the
 * heatmap's colour shows (a toggle: both are drawn and public/js/rpos-reports.js swaps them, the URL following).
 * The page: the period's figures, the heatmap (Report_charts::heatmap; its table a click away), the suggested opening
 * and closing time with its reasons, and the days of the week side by side. Its grant (Reports::operations_heatmap):
 * Reports, reports_operations and the whole shop's sales (core/Grants::shop_sales). Read only.
 */
final class Report_operations_page
{
    public const REPORT = 'operations_heatmap';
    public const LAYOUT = ['period', 'location', 'measure'];

    /** @var array<string, mixed>|null */
    private ?array $figures = null;

    /**
     * @param object $db modules/db Db
     * @param array{today?: string, locations?: array<int, string>, cache_dir?: string|null, decimals?: int, company?: string} $context
     *   today Y-m-d (default: the server's), the person's stock locations of Sales (id => name), where the answers are
     *   kept (Report_operations::default_cache_dir; null: never), the currency's decimals, the shop's name (print)
     */
    public function __construct(private object $db, private array $context = [])
    {
    }

    /** @return array{period: string, location: string, measure: string} */
    public static function defaults(): array
    {
        return ['period' => Report_operations::DEFAULT_PERIOD, 'location' => 'all', 'measure' => 'count'];
    }

    /** reports/operations_heatmap/90/all/count */
    public static function path(array $values): string
    {
        $values += self::defaults();

        return 'reports/' . self::REPORT . '/' . implode('/', array_map(static fn (string $k): string => rawurlencode((string) $values[$k]), self::LAYOUT));
    }

    /**
     * The URL's values, checked: a value that is not offered is refused (400), a stock location the person has not 403
     * @param list<string> $segments
     * @return array{period: string, location: string, measure: string}
     */
    public function values(array $segments): array
    {
        $values = self::defaults();
        foreach (self::LAYOUT as $i => $key) {
            if (isset($segments[$i]) && $segments[$i] !== '') {
                $values[$key] = rawurldecode((string) $segments[$i]);
            }
        }
        if (!isset(Report_operations::PERIODS[$values['period']]) || !in_array($values['measure'], Report_operations::MEASURES, true)) {
            throw new Report_refusal(Lang::line('rpos_reports_bad_input'), 400);
        }
        if ($values['location'] !== 'all' && (!ctype_digit($values['location']) || !isset($this->locations()[(int) $values['location']]))) {
            throw new Report_refusal(Lang::line('rpos_reports_location_refused'), 403);
        }

        return $values;
    }

    /** @return array<int, string> */
    private function locations(): array
    {
        return $this->context['locations'] ?? [];
    }

    private function today(): string
    {
        return (string) ($this->context['today'] ?? date('Y-m-d'));
    }

    /**
     * The period's range, the heatmap and the suggestion (read once per page)
     * @return array{range: array{period: string, from: string, to: string, days: int}|null, grid: array<string, mixed>|null, suggestion: array<string, mixed>|null, ms: float, cached: bool}
     */
    public function figures(array $values): array
    {
        if ($this->figures !== null && $this->figures['values'] === $values) {
            return $this->figures;
        }
        $ops = new Report_operations($this->db, array_key_exists('cache_dir', $this->context) ? $this->context['cache_dir'] : Report_operations::default_cache_dir(),
            (int) ($this->context['decimals'] ?? 2));
        $range = $ops->range($values['period'], $this->today());
        $out = ['values' => $values, 'range' => $range, 'grid' => null, 'suggestion' => null, 'ms' => 0.0, 'cached' => false];
        if ($range !== null) {
            $data = $ops->read($range['from'], $range['to'], $values['location'] === 'all' ? null : (int) $values['location']);
            $out['ms'] = $data['ms'];
            $out['cached'] = $data['cached'];
            $grid = Report_operations::grid($data);
            if ($grid['n'] > 0) {
                $out['grid'] = $grid;
                $out['suggestion'] = Report_operations::suggest($data);
            }
        }

        return $this->figures = $out;
    }

    // ---------------------------------------------------------------------------------------------- the page

    public function title(): string
    {
        return Lang::line('rpos_reports_ops_title');
    }

    /** "07/27/2026 to 10/24/2026 · 90 days, today not counted" */
    public function subtitle(array $values): string
    {
        $range = $this->figures($values)['range'];
        if ($range === null) {
            return '';
        }
        $format = AppConfig::get('dateformat', 'm/d/Y');
        $day = static fn (string $ymd): string => DateTimeImmutable::createFromFormat('!Y-m-d', $ymd)->format($format);

        return Lang::line('rpos_reports_ops_subtitle', $day($range['from']), $day($range['to']), number_format($range['days']));
    }

    public function html(array $values): string
    {
        $f = $this->figures($values);
        $html = '<p class="rpos-report-back print_hide phone:tw-px-[15px]"><a href="' . rpos_e(rpos_url('reports')) . '"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> ' . rpos_t('module_reports') . '</a></p>'
            . '<div id="page_title" class="phone:tw-px-[15px] phone:tw-leading-tight">' . rpos_e($this->title()) . '</div>'
            . '<div id="page_subtitle" class="phone:tw-px-[15px] phone:tw-leading-tight">' . rpos_e($this->subtitle($values)) . '</div>'
            . '<div class="rpos-report-filters-box rpos-ops-toolbar" id="report_filters_box">' . $this->filters_html($values) . $this->actions_html($values) . '</div>';
        if ($f['grid'] === null) {
            $html .= '<div class="rpos-rd-empty" data-rpos-ops-empty>' . rpos_t($values['period'] === 'all' && $values['location'] === 'all' ? 'rpos_reports_ops_empty_all' : 'rpos_reports_ops_empty') . '</div>';

            return $this->wrap($html, $values);
        }
        $html .= $this->stats_html($f);
        $html .= '<div class="rpos-rd rpos-ops" data-rpos-report-dashboard data-rpos-ops-measure="' . rpos_e($values['measure']) . '">'
            . '<section class="rpos-rd-card is-wide rpos-ops-heat" style="--i: 0"><header class="rpos-rd-head"><h3>' . rpos_t('rpos_reports_ops_heat') . '</h3><p>' . rpos_t('rpos_reports_ops_heat_note') . '</p></header>'
            . $this->heatmap_html($f, 'count', false) . $this->heatmap_html($f, 'amount', false)
            . '<details class="rpos-ops-details"><summary>' . rpos_t('rpos_reports_ops_table') . '</summary>' . $this->table_html($f, 'count') . $this->table_html($f, 'amount') . '</details>'
            . '</section>'
            . '<section class="rpos-rd-card is-wide rpos-ops-suggest" style="--i: 1"><header class="rpos-rd-head"><h3>' . rpos_t('rpos_reports_ops_suggest') . '</h3><p>' . rpos_t('rpos_reports_ops_suggest_note') . '</p></header>'
            . $this->suggestion_html($f) . '</section>'
            . '<section class="rpos-rd-card is-wide rpos-ops-days" style="--i: 2"><header class="rpos-rd-head"><h3>' . rpos_t('rpos_reports_ops_by_day') . '</h3><p>' . rpos_t('rpos_reports_ops_by_day_note') . '</p></header>'
            . $this->days_html($f) . '</section>'
            . '</div>';

        return $this->wrap($html, $values);
    }

    /** The page's stylesheet and script around it; data-rpos-report-ms: the reading's time (as the engine's reports) */
    private function wrap(string $html, array $values): string
    {
        $f = $this->figures($values);

        return '<link rel="stylesheet" href="' . rpos_asset('css/rpos-reports.css') . '">'
            . '<div class="rpos-report-page" data-rpos-report-page="' . self::REPORT . '" data-rpos-report-ms="' . round($f['ms'], 1) . '"' . ($f['cached'] ? ' data-rpos-report-cached="1"' : '') . '>'
            . $html . '</div><script src="' . rpos_asset('js/rpos-reports.js') . '" defer></script>';
    }

    /** The period and the stock location (one location: no list, as every report), as the reports' inputs (rpos-reports.js) */
    private function filters_html(array $values): string
    {
        $html = '<form id="report_filters" class="radiance-report-filters print_hide" onsubmit="return false" aria-label="' . rpos_t('reports_report_input') . '"'
            . ' data-rpos-report-filters data-base="' . rpos_e(rpos_url('reports/' . self::REPORT)) . '"'
            . ' data-layout="' . rpos_e((string) json_encode(self::LAYOUT)) . '"'
            . ' data-values="' . rpos_e((string) json_encode($values, JSON_UNESCAPED_UNICODE)) . '">';
        $periods = [];
        foreach (array_keys(Report_operations::PERIODS) as $p) {
            $periods[$p] = Lang::line('rpos_reports_ops_period_' . $p);
        }
        $lists = ['period' => [Lang::line('rpos_reports_ops_period'), $periods]];
        if (count($this->locations()) > 1) {
            $lists['location'] = [Lang::line('reports_stock_location'), Report_filters::location_options($this->locations(), Lang::line('reports_all'))];
        }
        foreach ($lists as $name => [$label, $options]) {
            $html .= '<div class="radiance-report-filter"><label for="report_filter_' . $name . '">' . rpos_e($label) . '</label>'
                . '<select name="' . $name . '" id="report_filter_' . $name . '" class="tw-input tw-input-sm" data-rpos-local="1">';
            foreach ($options as $value => $text) {
                $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $values[$name] ? ' selected="selected"' : '') . '>' . rpos_e($text) . '</option>';
            }
            $html .= '</select></div>';
        }

        return $html . '</form>';
    }

    /**
     * The measure's toggle (Transactions / Sales amount) and Print, CSV: links to the page as it would be, so they work
     * before any script; rpos-reports.js swaps the heatmap at once and keeps the links and the address in step
     */
    private function actions_html(array $values): string
    {
        $html = '<div class="rpos-ops-actions print_hide">'
            . '<div class="rpos-ops-measure" role="group" aria-label="' . rpos_t('rpos_reports_ops_show') . '">';
        foreach (Report_operations::MEASURES as $m) {
            $on = $m === $values['measure'];
            $html .= '<a href="' . rpos_e(rpos_url(self::path(['measure' => $m] + $values))) . '" class="rpos-ops-measure-option' . ($on ? ' is-on' : '') . '"'
                . ' data-rpos-ops-measure-option="' . $m . '" aria-pressed="' . ($on ? 'true' : 'false') . '" role="button">' . rpos_t('rpos_reports_ops_' . $m) . '</a>';
        }
        $html .= '</div>';
        foreach (['print' => 'print', 'csv' => 'download-alt'] as $format => $icon) {
            $urls = [];
            foreach (Report_operations::MEASURES as $m) {
                $urls[$m] = rpos_url(self::path(['measure' => $m] + $values)) . '?format=' . $format;
            }
            $html .= '<a class="btn btn-default btn-sm rpos-ops-action" href="' . rpos_e($urls[$values['measure']]) . '"' . ($format === 'print' ? ' target="_blank" rel="noopener"' : '')
                . ' data-rpos-ops-link-count="' . rpos_e($urls['count']) . '" data-rpos-ops-link-amount="' . rpos_e($urls['amount']) . '" data-rpos-ops-' . $format . '>'
                . '<span class="glyphicon glyphicon-' . $icon . '" aria-hidden="true"></span> ' . rpos_t('rpos_reports_ops_' . $format) . '</a>';
        }

        return $html . '</div>';
    }

    /** The period's figures: transactions, sales, days with sales, the busiest hour */
    private function stats_html(array $f): string
    {
        $grid = $f['grid'];
        $stat = static fn (string $label, string $value, string $sub = ''): string => '<div class="radiance-stat"><span class="radiance-stat-label">' . rpos_e($label) . '</span>'
            . '<span class="radiance-stat-value">' . rpos_e($value) . '</span>' . ($sub !== '' ? '<span class="radiance-stat-sub">' . rpos_e($sub) . '</span>' : '') . '</div>';
        [$w, $h, $avg] = $this->busiest($grid);
        $names = Report_operations::weekday_names();

        return '<div class="radiance-report-stats rpos-ops-stats">'
            . $stat(Lang::line('rpos_reports_ops_transactions'), number_format($grid['n']))
            . $stat(Lang::line('rpos_reports_ops_sales'), Money::format($grid['amount']))
            . $stat(Lang::line('rpos_reports_ops_days'), number_format($grid['open_days']))
            . ($w > 0 ? $stat(Lang::line('rpos_reports_ops_busiest'), $names[$w] . ' ' . Report_operations::hour_text($h), Lang::line('rpos_reports_ops_busiest_line', Report_operations::figure($avg))) : '')
            . '</div>';
    }

    /**
     * The busiest hour: the most transactions a day on average (ties: the earlier in the week, then in the day)
     * @return array{0: int, 1: int, 2: float} weekday (0: none), hour, average
     */
    public function busiest(array $grid): array
    {
        $best = [0, 0, 0.0];
        foreach ($grid['cells'] as $w => $row) {
            foreach ($row as $h => $cell) {
                $avg = Report_operations::average($cell, 'count', $grid['days'][$w]);
                if ($avg > $best[2]) {
                    $best = [$w, $h, $avg];
                }
            }
        }

        return $best;
    }

    /** A measure's value as a cell, the legend and the table write it: 26, 2.4 / ₱3,450.00 (short: ₱3.4k) */
    private function value_text(float $value, string $measure, bool $short = false): string
    {
        if ($measure === 'count') {
            return Report_operations::figure($value);
        }
        $centavos = (int) round($value);
        if (!$short) {
            return Money::format($centavos);
        }
        $pesos = abs($centavos) / 100;
        $symbol = AppConfig::get('currency_symbol', '₱');
        if ($pesos > 0 && $pesos < 1) {
            return ($centavos < 0 ? '-' : '') . '<' . $symbol . '1';
        }

        return ($centavos < 0 ? '-' : '') . $symbol . match (true) {
            $pesos >= 1000000 => rtrim(rtrim(number_format($pesos / 1000000, 1), '0'), '.') . 'M',
            $pesos >= 1000 => rtrim(rtrim(number_format($pesos / 1000, 1), '0'), '.') . 'k',
            default => number_format($pesos),
        };
    }

    /**
     * The heatmap in one measure: rows Monday to Sunday, the 24 hours of the clock; each cell the average per day that
     * weekday had sales, its step of the ramp, the LABELLED largest written in (on paper every one), its words in a tip
     */
    private function heatmap_html(array $f, string $measure, bool $paper): string
    {
        $grid = $f['grid'];
        $names = Report_operations::weekday_names();
        $max = 0.0;
        $values = [];
        foreach ($grid['cells'] as $w => $row) {
            foreach ($row as $h => $cell) {
                $values[$w][$h] = Report_operations::average($cell, $measure, $grid['days'][$w]);
                $max = max($max, $values[$w][$h]);
            }
        }
        $flat = [];
        foreach ($values as $w => $row) {
            foreach ($row as $h => $v) {
                if ($v > 0) {
                    $flat[] = [$v, $w, $h];
                }
            }
        }
        usort($flat, static fn (array $a, array $b): int => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);
        $labelled = [];
        foreach (array_slice($flat, 0, Report_operations::LABELLED) as [, $w, $h]) {
            $labelled[$w . ':' . $h] = true;
        }
        $rows = [];
        $cells = [];
        $ends = [];
        foreach ($grid['cells'] as $w => $row) {
            $rows[] = $names[$w];
            $days = $grid['days'][$w];
            $line = [];
            foreach ($row as $h => $cell) {
                $v = $values[$w][$h];
                $tip = $names[$w] . ' ' . Report_operations::hour_text($h) . ' · ';
                if ($cell['n'] === 0) {
                    $tip .= Lang::line('rpos_reports_ops_tip_none');
                } else {
                    $tip .= Lang::line('rpos_reports_ops_tip_count', Report_operations::figure(Report_operations::average($cell, 'count', $days)))
                        . ' · ' . Lang::line('rpos_reports_ops_tip_amount', $this->value_text(Report_operations::average($cell, 'amount', $days), 'amount'))
                        . ' · ' . Lang::line('rpos_reports_ops_tip_share', Report_charts::pct($cell['n'] / max(1, $grid['day_totals'][$w]['n']) * 100))
                        . ' · ' . Lang::line('rpos_reports_ops_tip_all', number_format($cell['n']), number_format($days));
                }
                $item = ['step' => Report_operations::step($v, $max), 'tip' => $tip];
                if ($v > 0 && ($paper || isset($labelled[$w . ':' . $h]))) {
                    $item['label'] = $this->value_text($v, $measure, true);
                }
                $line[] = $item;
            }
            $cells[] = $line;
            $ends[] = $days > 0 ? $this->value_text(Report_operations::average($grid['day_totals'][$w], $measure, $days), $measure, true) : '–';
        }
        $legend = [[0, Lang::line('rpos_reports_ops_none')]];
        for ($s = 1; $s <= Report_operations::STEPS; $s++) {
            $legend[] = [$s, Lang::line('rpos_reports_ops_up_to', $this->value_text($max * $s / Report_operations::STEPS, $measure, true))];
        }
        $columns = [];
        for ($h = 0; $h < 24; $h++) {
            $columns[] = Report_operations::hour_label($h);
        }

        return '<div class="rpos-ops-view" data-rpos-ops-view="' . $measure . '">'
            . Report_charts::heatmap($rows, $columns, $cells, $legend, Lang::line('rpos_reports_ops_legend_' . $measure), Lang::line('rpos_reports_ops_per_day'), $ends)
            . '</div>';
    }

    /** The heatmap as a table: an hour a row, a day of the week a column, each the average per day with sales */
    private function table_html(array $f, string $measure): string
    {
        $grid = $f['grid'];
        $names = Report_operations::weekday_names();
        $html = '<div class="rpos-ops-view rpos-ops-table-box" data-rpos-ops-view="' . $measure . '"><table class="table table-bordered rpos-ops-table"><caption>'
            . rpos_t('rpos_reports_ops_legend_' . $measure) . '</caption><thead><tr><th scope="col">' . rpos_t('rpos_reports_ops_hour') . '</th>';
        foreach ($names as $name) {
            $html .= '<th scope="col">' . rpos_e($name) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        for ($h = 0; $h < 24; $h++) {
            $html .= '<tr><th scope="row">' . rpos_e(Report_operations::hour_text($h)) . '</th>';
            foreach (array_keys($names) as $w) {
                $cell = $grid['cells'][$w][$h];
                $html .= '<td>' . ($cell['n'] === 0 ? '<span class="rpos-ops-zero">–</span>' : rpos_e($this->value_text(Report_operations::average($cell, $measure, $grid['days'][$w]), $measure))) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody><tfoot><tr><th scope="row">' . rpos_t('rpos_reports_ops_per_day') . '</th>';
        foreach (array_keys($names) as $w) {
            $html .= '<td>' . rpos_e($this->value_text(Report_operations::average($grid['day_totals'][$w], $measure, $grid['days'][$w]), $measure)) . '</td>';
        }

        return $html . '</tr></tfoot></table></div>';
    }

    /**
     * The suggestion's sentences per group of days: the hours, how much of the trade they hold, what comes before and
     * after, the hours left out; then the days without one
     * @return list<array{days: string, hours: string, lines: list<string>}>
     */
    public function suggestion_lines(array $suggestion): array
    {
        $out = [];
        foreach ($suggestion['groups'] as $g) {
            $lines = [Lang::line('rpos_reports_ops_span', (string) Report_operations::COVER, Report_operations::time_text($g['from']), Report_operations::time_text($g['to']))];
            $rate = static fn (float $r): string => $r < 0.05 ? Lang::line('rpos_reports_ops_under') : Report_operations::figure($r);
            $lines[] = trim(($g['before'] === null ? Lang::line('rpos_reports_ops_none_before', Report_operations::time_text($g['open']))
                : Lang::line('rpos_reports_ops_before', Report_operations::time_text($g['open']), $rate($g['before'])))
                . ' ' . ($g['after'] === null ? Lang::line('rpos_reports_ops_none_after', Report_operations::time_text($g['close']))
                : Lang::line('rpos_reports_ops_after', Report_operations::time_text($g['close']), $rate($g['after']))));
            if ($g['left_out'] !== []) {
                $lines[] = Lang::line('rpos_reports_ops_left_out', implode(', ', array_map(static fn (array $l): string => Lang::line('rpos_reports_ops_left_out_hour',
                    Report_operations::hour_text($l[0]), Report_charts::pct($l[1])), $g['left_out'])));
            }
            $out[] = ['days' => Report_operations::days_text($g['days']), 'hours' => Lang::line('rpos_reports_ops_open_close', Report_operations::time_text($g['open']), Report_operations::time_text($g['close'])),
                'lines' => $lines];
        }

        return $out;
    }

    /** The days of the week without a suggestion: those with too few days of sales one by one, then those with none together */
    public function other_days(array $suggestion): array
    {
        $names = Report_operations::weekday_names();
        $out = [];
        $closed = [];
        foreach ($suggestion['weekdays'] as $w => $s) {
            if ($s['status'] === 'closed') {
                $closed[] = $w;
            } elseif ($s['status'] === 'few') {
                $out[] = $s['days'] === 1 ? Lang::line('rpos_reports_ops_few_one', $names[$w]) : Lang::line('rpos_reports_ops_few', $names[$w], (string) $s['days']);
            }
        }
        if ($closed !== []) {
            $out[] = Lang::line('rpos_reports_ops_closed', Report_operations::days_text($closed));
        }

        return $out;
    }

    private function how_text(array $suggestion): string
    {
        return Lang::line('rpos_reports_ops_how_text', rtrim(rtrim(number_format(Report_operations::THIN_PERCENT, 1), '0'), '.'), Report_operations::time_text($suggestion['start'] * 60));
    }

    /** $paper: the way it is worked out written out (no click to open on paper) */
    private function suggestion_html(array $f, bool $paper = false): string
    {
        $s = $f['suggestion'];
        $html = '';
        if ($s['groups'] === []) {
            $html .= '<p class="rpos-ops-nothing">' . rpos_t('rpos_reports_ops_no_suggestion', (string) Report_operations::MIN_DAYS) . '</p>';
        } else {
            $html .= '<ul class="rpos-ops-groups">';
            foreach ($this->suggestion_lines($s) as $g) {
                $html .= '<li><div class="rpos-ops-when"><span class="rpos-ops-days-name">' . rpos_e($g['days']) . '</span>'
                    . '<strong class="rpos-ops-hours">' . rpos_e($g['hours']) . '</strong></div>';
                foreach ($g['lines'] as $line) {
                    $html .= '<p>' . rpos_e($line) . '</p>';
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }
        $other = $this->other_days($s);
        if ($other !== []) {
            $html .= '<ul class="rpos-ops-other">';
            foreach ($other as $line) {
                $html .= '<li>' . rpos_e($line) . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . ($paper ? '<p class="rpos-ops-note">' . rpos_e($this->how_text($s)) . '</p>'
            : '<details class="rpos-ops-details rpos-ops-how"><summary>' . rpos_t('rpos_reports_ops_how') . '</summary><p>' . rpos_e($this->how_text($s)) . '</p></details>');
    }

    /**
     * The days of the week side by side
     * @return list<list<string>> Day, days with sales, first sale, last sale, suggested hours, transactions a day, sales a day
     */
    public function day_rows(array $f, bool $csv = false): array
    {
        $grid = $f['grid'];
        $s = $f['suggestion'];
        $names = Report_operations::weekday_names();
        $rows = [];
        foreach ($names as $w => $name) {
            $d = $s['weekdays'][$w];
            $ok = $d['status'] === 'ok';
            $days = $grid['days'][$w];
            $none = $csv ? '' : '–';
            $count = Report_operations::average($grid['day_totals'][$w], 'count', $days);
            $amount = Report_operations::average($grid['day_totals'][$w], 'amount', $days);
            $rows[] = [$name, $csv ? (string) $days : number_format($days), $ok ? Report_operations::time_text($d['first']) : $none, $ok ? Report_operations::time_text($d['last']) : $none,
                $ok ? Report_operations::hours_text($d['open'], $d['close']) : $none,
                $days > 0 ? ($csv ? number_format($count, 2, '.', '') : Report_operations::figure($count)) : $none,
                $days > 0 ? ($csv ? Bir_format::csv((int) round($amount)) : $this->value_text($amount, 'amount')) : $none];
        }

        return $rows;
    }

    /** @return list<string> */
    private static function day_titles(): array
    {
        return array_map(static fn (string $k): string => Lang::line($k), ['rpos_reports_ops_day', 'rpos_reports_ops_days', 'rpos_reports_ops_first', 'rpos_reports_ops_last',
            'rpos_reports_ops_hours', 'rpos_reports_ops_a_day', 'rpos_reports_ops_sales_a_day']);
    }

    private function days_html(array $f): string
    {
        $html = '<div class="rpos-ops-table-box"><table class="table table-bordered rpos-ops-table rpos-ops-week"><thead><tr>';
        foreach (self::day_titles() as $i => $title) {
            $html .= '<th scope="col"' . ($i >= 5 ? ' class="is-number"' : '') . '>' . rpos_e($title) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($this->day_rows($f) as $row) {
            $html .= '<tr>';
            foreach ($row as $i => $cell) {
                $html .= $i === 0 ? '<th scope="row">' . rpos_e($cell) . '</th>' : '<td' . ($i >= 5 ? ' class="is-number"' : '') . '>' . rpos_e($cell) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    // ---------------------------------------------------------------------------------------------- paper, file

    /** To print: the shop, the title and period, the figures, the heatmap with every figure written in, the suggestion, the week */
    public function print_html(array $values): string
    {
        $f = $this->figures($values);
        $company = (string) ($this->context['company'] ?? AppConfig::get('company'));
        $body = '<p class="rpos-report-print-company">' . rpos_e($company) . '</p><div id="page_title">' . rpos_e($this->title()) . '</div>'
            . '<div id="page_subtitle">' . rpos_e($this->subtitle($values) . ($values['location'] !== 'all' ? ' · ' . ($this->locations()[(int) $values['location']] ?? '') : '')) . '</div>';
        if ($f['grid'] === null) {
            $body .= '<p>' . rpos_t($values['period'] === 'all' && $values['location'] === 'all' ? 'rpos_reports_ops_empty_all' : 'rpos_reports_ops_empty') . '</p>';
        } else {
            $body .= $this->stats_html($f)
                . '<section class="rpos-ops-paper-block"><h3>' . rpos_t('rpos_reports_ops_heat') . '</h3>' . $this->heatmap_html($f, $values['measure'], true) . '</section>'
                . '<section class="rpos-ops-paper-block"><h3>' . rpos_t('rpos_reports_ops_suggest') . '</h3><p class="rpos-ops-note">' . rpos_t('rpos_reports_ops_suggest_note') . '</p>'
                . $this->suggestion_html($f, true) . '</section>'
                . '<section class="rpos-ops-paper-block"><h3>' . rpos_t('rpos_reports_ops_by_day') . '</h3>' . $this->days_html($f) . '</section>';
        }
        // paper is always light (no theme script): the dark mode's light ink would print white on white
        return '<!doctype html><html lang="' . rpos_e(Lang::code()) . '" id="ospos"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . rpos_e($company . ' | ' . $this->title()) . '</title>'
            . '<link rel="stylesheet" href="' . rpos_asset('css/radiance-base.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/rpos-icons.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/tailwind.css') . '">'
            . '<link rel="stylesheet" href="' . rpos_asset('css/rpos-reports.css') . '">'
            . '<style>@page { size: A4 landscape; margin: 10mm; }</style>'
            . '</head><body class="rpos-report-print rpos-ops-print" data-rpos-ops-print="' . rpos_e($values['measure']) . '"><div class="wrapper"><div class="tw-container rpos-report-page">' . $body
            . '<p class="print_hide rpos-report-print-actions"><button type="button" class="tw-btn tw-btn-info tw-btn-sm" onclick="window.print()">' . rpos_icon('print') . rpos_t('common_print') . '</button></p>'
            . '</div></div><script>window.addEventListener(\'load\', function () { window.print(); });</script></body></html>';
    }

    /**
     * The CSV file: an hour of each day of the week a row (both measures, totals and averages per day with sales, the
     * hour's share of the day), then the days of the week with their suggested hours
     * @return array{0: string, 1: string} file name, bytes
     */
    public function csv(array $values): array
    {
        $f = $this->figures($values);
        $names = Report_operations::weekday_names();
        $rows = [[$this->title()], [$this->subtitle($values) . ($values['location'] !== 'all' ? ' · ' . ($this->locations()[(int) $values['location']] ?? '') : '')]];
        $file = 'operations-heatmap-' . ($f['range']['from'] ?? $this->today()) . '-' . ($f['range']['to'] ?? $this->today()) . '.csv';
        if ($f['grid'] === null) {
            $rows[] = [Lang::line($values['period'] === 'all' && $values['location'] === 'all' ? 'rpos_reports_ops_empty_all' : 'rpos_reports_ops_empty')];

            return [$file, Bir_format::csv_text($rows)];
        }
        $grid = $f['grid'];
        $rows[] = array_map(static fn (string $k): string => Lang::line($k), ['rpos_reports_ops_day', 'rpos_reports_ops_hour', 'rpos_reports_ops_transactions', 'rpos_reports_ops_sales',
            'rpos_reports_ops_days', 'rpos_reports_ops_a_day', 'rpos_reports_ops_sales_a_day', 'rpos_reports_ops_share']);
        foreach ($grid['cells'] as $w => $row) {
            $days = $grid['days'][$w];
            foreach ($row as $h => $cell) {
                $rows[] = [$names[$w], Report_operations::hour_text($h), (string) $cell['n'], Bir_format::csv($cell['amount']), (string) $days,
                    $days > 0 ? number_format($cell['n'] / $days, 2, '.', '') : '0.00', Bir_format::csv($days > 0 ? (int) round($cell['amount'] / $days) : 0),
                    number_format($grid['day_totals'][$w]['n'] > 0 ? $cell['n'] / $grid['day_totals'][$w]['n'] * 100 : 0, 2, '.', '')];
            }
        }
        $rows[] = [];
        $rows[] = [Lang::line('rpos_reports_ops_suggest')];
        $rows[] = self::day_titles();
        foreach ($this->day_rows($f, true) as $row) {
            $rows[] = $row;
        }
        foreach ($this->suggestion_lines($f['suggestion']) as $g) {
            $rows[] = [$g['days'], $g['hours'], implode(' ', $g['lines'])];
        }
        foreach ($this->other_days($f['suggestion']) as $line) {
            $rows[] = [$line];
        }
        $rows[] = [$this->how_text($f['suggestion'])];

        return [$file, Bir_format::csv_text($rows)];
    }
}

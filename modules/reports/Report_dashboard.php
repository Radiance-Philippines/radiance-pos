<?php
require_once __DIR__ . '/Report_charts.php';

use Radiance\Lang;

/**
 * A graphical report as a dashboard (owner, 2026-10-25: "pls upgrade the graphical dashboards", "not just donut",
 * "like a meaningfil graphical not just one", "all graphical reports."): its figures first, then a few charts that
 * each answer one question, all from the engine's own rows for the report (the same rows as its table, the same
 * figures as its totals). Read only; the money is the engine's, in centavos, written by Report_format.
 *
 * - Sales (a day per row): sales and profit over time (by day, by week past 45 days, by month past 200), the
 *   transactions, the average sale, the average by day of the week.
 * - Categories, items, suppliers, customers, employees: each one's share of sales, what earns the profit (with the
 *   margin), what sells the most; transactions and the average sale where the report counts them; what sold below
 *   cost; items also by category.
 * - Expense categories: the share of the expenses, the amounts, how many.
 * - Taxes, sales taxes: the tax by rate (or by jurisdiction), the sales taxed, the transactions.
 * - Discounts: how often each was given and its total.
 * - Payments: how customers paid, the transactions and the average by payment type, the returns.
 * "Sales" in these charts is the report's Subtotal, what the customers paid (Profit = Subtotal - Cost, as the totals).
 */
final class Report_dashboard
{
    /** The ranked bars show at most */
    public const TOP = 8;

    /** @var array<string, array<string, mixed>> the answer's columns by key */
    private array $columns = [];

    /**
     * @param string $name the report without graphical_summary_ (categories, sales, ...)
     * @param array<string, mixed> $answer the engine's
     */
    public function __construct(private string $name, private array $answer, private Report_format $format, private string $table_url = '')
    {
        foreach ($answer['columns'] ?? [] as $column) {
            $this->columns[(string) $column['key']] = $column;
        }
    }

    /** The charts, as cards; '' when the report has nothing in its range */
    public function html(): string
    {
        $rows = array_values(array_filter($this->answer['rows'] ?? [], static fn ($r): bool => is_array($r) && empty($r['_separator'])));
        $cards = match ($this->name) {
            'sales' => $this->sales($rows),
            'categories', 'items', 'suppliers', 'customers', 'employees' => $this->breakdown($rows),
            'expenses_categories' => $this->expenses($rows),
            'taxes' => $this->taxes($rows),
            'sales_taxes' => $this->sales_taxes($rows),
            'discounts' => $this->discounts($rows),
            'payments' => $this->payments($rows),
            default => [],
        };
        $cards = array_values(array_filter($cards, static fn (array $c): bool => $c['body'] !== ''));
        // two to a row on a laptop: an odd one out at the end takes the whole row
        $halves = count(array_filter($cards, static fn (array $c): bool => empty($c['wide'])));
        if ($halves % 2 === 1) {
            for ($i = count($cards) - 1; $i >= 0; $i--) {
                if (empty($cards[$i]['wide'])) {
                    $cards[$i]['wide'] = true;
                    break;
                }
            }
        }
        if ($cards === []) {
            return '<div class="rpos-rd-empty">' . rpos_t($this->name === 'expenses_categories' ? 'rpos_reports_chart_no_expenses' : 'rpos_reports_chart_none') . '</div>';
        }
        $html = '<div class="rpos-rd" data-rpos-report-dashboard>';
        foreach ($cards as $i => $c) {
            $html .= '<section class="rpos-rd-card' . (!empty($c['wide']) ? ' is-wide' : '') . '" style="--i: ' . $i . '">'
                . '<header class="rpos-rd-head"><h3>' . rpos_e($c['title']) . '</h3>'
                . (($c['note'] ?? '') !== '' ? '<p>' . rpos_e($c['note']) . '</p>' : '') . '</header>'
                . $c['body'] . '</section>';
        }
        if ($this->table_url !== '') {
            $html .= '<p class="rpos-rd-table"><a href="' . rpos_e($this->table_url) . '">' . rpos_t('rpos_reports_chart_table') . ' &rarr;</a></p>';
        }

        return $html . '</div>';
    }

    // ---------------------------------------------------------------------------------------------- the reports

    /** @param list<array<string, mixed>> $rows a day each */
    private function sales(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['sale_date'], (string) $b['sale_date']));
        $first = new DateTimeImmutable((string) $rows[0]['sale_date']);
        $last = new DateTimeImmutable((string) end($rows)['sale_date']);
        $span = (int) $first->diff($last)->days + 1;
        $grain = $span > 200 ? 'month' : ($span > 45 ? 'week' : 'day');
        $weekdays = explode(',', Lang::line('rpos_reports_chart_weekdays'));
        $buckets = [];
        foreach ($rows as $r) {
            $d = new DateTimeImmutable((string) $r['sale_date']);
            $start = match ($grain) {
                'month' => $d->modify('first day of this month'),
                'week' => $d->modify('-' . (((int) $d->format('N')) - 1) . ' days'),
                default => $d,
            };
            $key = $start->format('Y-m-d');
            $buckets[$key] ??= ['start' => $start, 'sales' => 0, 'profit' => 0, 'count' => 0];
            $buckets[$key]['sales'] += (int) $r['subtotal'];
            $buckets[$key]['profit'] += (int) $r['profit'];
            $buckets[$key]['count'] += (int) $r['sales'];
        }
        $label = function (DateTimeImmutable $d) use ($grain, $weekdays): array {
            return match ($grain) {
                'month' => ['label' => $d->format('M'), 'sub' => $d->format('Y'), 'long' => $d->format('F Y')],
                'week' => ['label' => $d->format('n/j'), 'long' => Lang::line('rpos_reports_chart_week_of', $this->format->date($d->format('Y-m-d'), false))],
                default => ['label' => $weekdays[(int) $d->format('w')] ?? $d->format('D'), 'sub' => $d->format('j'), 'long' => $this->format->date($d->format('Y-m-d'), false)],
            };
        };
        $trend = [];
        $counts = [];
        $averages = [];
        foreach ($buckets as $b) {
            $l = $label($b['start']);
            $tip = $l['long'] . ' · ' . Lang::line('rpos_reports_chart_sales') . ' ' . $this->money($b['sales']) . ' · ' . Lang::line('reports_profit') . ' ' . $this->money($b['profit'])
                . ' · ' . $this->transactions($b['count']);
            $trend[] = ['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'a' => $b['sales'], 'b' => $b['profit'], 'tip' => $tip];
            $counts[] = ['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'value' => $b['count'], 'text' => (string) $b['count'], 'tip' => $l['long'] . ' · ' . $this->transactions($b['count'])];
            $avg = $b['count'] > 0 ? intdiv($b['sales'], $b['count']) : 0;
            $averages[] = ['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'value' => $avg, 'text' => $this->money($avg), 'tip' => $l['long'] . ' · ' . $this->money($avg)];
        }
        foreach ([&$trend, &$counts, &$averages] as &$list) {
            $list = array_map(static fn (array $p): array => array_filter($p, static fn ($v): bool => $v !== null), $list);
        }
        unset($list);
        // the days of the week: the average of the days that had sales
        $week = array_fill(1, 7, ['sales' => 0, 'days' => 0]);
        foreach ($rows as $r) {
            $n = (int) (new DateTimeImmutable((string) $r['sale_date']))->format('N');
            $week[$n]['sales'] += (int) $r['subtotal'];
            $week[$n]['days']++;
        }
        $days = [];
        foreach ($week as $n => $w) {
            $avg = $w['days'] > 0 ? intdiv($w['sales'], $w['days']) : 0;
            $name = $weekdays[$n % 7] ?? (string) $n;
            $days[] = ['label' => $name, 'value' => $avg, 'text' => $this->money($avg), 'tip' => $name . ' · ' . $this->money($avg) . ' · ' . Lang::line('rpos_reports_chart_days', (string) $w['days'])];
        }
        $by = Lang::line(['day' => 'rpos_reports_chart_by_day', 'week' => 'rpos_reports_chart_by_week', 'month' => 'rpos_reports_chart_by_month'][$grain]);
        $total = array_sum(array_column($rows, 'subtotal'));
        $count = array_sum(array_column($rows, 'sales'));
        $best = $rows[array_search(max(array_column($rows, 'subtotal')), array_column($rows, 'subtotal'), true)];

        return [
            ['title' => Lang::line('rpos_reports_chart_trend'), 'note' => $by, 'wide' => true,
                'body' => $this->figures([
                    [Lang::line('rpos_reports_chart_transactions'), (string) $count],
                    [Lang::line('rpos_reports_chart_average'), $this->money($count > 0 ? intdiv($total, $count) : 0)],
                    [Lang::line('rpos_reports_chart_margin_label'), $this->margin(array_sum(array_column($rows, 'profit')), $total)],
                    [Lang::line('rpos_reports_chart_best_day'), $this->money((int) $best['subtotal']), $this->format->date((string) $best['sale_date'], false)],
                ]) . Report_charts::trend($trend, Lang::line('rpos_reports_chart_sales'), Lang::line('reports_profit'), fn (int $v): string => $this->short($v))],
            ['title' => Lang::line('rpos_reports_chart_transactions'), 'note' => $by, 'body' => Report_charts::columns($counts, 2)],
            ['title' => Lang::line('rpos_reports_chart_average'), 'note' => $by, 'body' => Report_charts::columns($averages, 1)],
            ['title' => Lang::line('rpos_reports_chart_weekday'), 'note' => Lang::line('rpos_reports_chart_weekday_note'), 'body' => Report_charts::columns($days, 1)],
            ['title' => Lang::line('rpos_reports_chart_best_days'), 'note' => Lang::line('rpos_reports_chart_best_days_note'), 'body' => Report_charts::bars(array_map(function (array $r) use ($weekdays): array {
                $d = new DateTimeImmutable((string) $r['sale_date']);

                return ['label' => ($weekdays[(int) $d->format('w')] ?? '') . ' ' . $this->format->date((string) $r['sale_date'], false), 'value' => (int) $r['subtotal'], 'text' => $this->money((int) $r['subtotal']),
                    'note' => $this->transactions((int) $r['sales'])];
            }, array_slice((static function (array $rows): array {
                usort($rows, static fn (array $a, array $b): int => (int) $b['subtotal'] <=> (int) $a['subtotal']);

                return $rows;
            })($rows), 0, 6)), 1)],
        ];
    }

    /** Categories, items, suppliers, customers, employees: one row each */
    private function breakdown(array $rows): array
    {
        $key = ['categories' => 'category', 'items' => 'item_name', 'suppliers' => 'supplier_name', 'customers' => 'customer_name', 'employees' => 'employee_name'][$this->name];
        $none = Lang::line($this->name === 'categories' ? 'rpos_reports_chart_no_category' : 'rpos_reports_chart_none_named');
        $name = static fn (array $r): string => trim((string) ($r[$key] ?? '')) === '' || trim((string) $r[$key]) === '-' ? $none : (string) $r[$key];
        $total = array_sum(array_map(static fn (array $r): int => (int) $r['subtotal'], $rows));
        $profit = array_sum(array_map(static fn (array $r): int => (int) $r['profit'], $rows));
        if ($rows === [] || $total === 0) {
            return [];
        }
        $by = static function (array $rows, string $field): array {
            usort($rows, static fn (array $a, array $b): int => [(int) $b[$field]] <=> [(int) $a[$field]]);

            return $rows;
        };
        $counted = array_key_exists('sales', $rows[0]);
        $cards = [];
        $sorted = $by($rows, 'subtotal');
        $share = array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['subtotal'], 'text' => $this->money((int) $r['subtotal'])], $sorted);
        $figures = [[Lang::line('rpos_reports_chart_margin_label'), $this->margin($profit, $total)]];
        if ($counted) {
            $figures[] = [Lang::line('rpos_reports_chart_transactions'), (string) array_sum(array_map(static fn (array $r): int => (int) $r['sales'], $rows))];
        }
        // how much the best fifth makes (10 or more of them): a few items carry most shops
        if (count($rows) >= 10) {
            $fifth = (int) ceil(count($rows) / 5);
            $figures[] = [Lang::line('rpos_reports_chart_top_fifth', (string) $fifth), Report_charts::pct(array_sum(array_map(static fn (array $r): int => (int) $r['subtotal'], array_slice($sorted, 0, $fifth))) / $total * 100),
                Lang::line('rpos_reports_chart_top_fifth_note')];
        }
        if (!Report_charts::donut_fits(array_column($share, 'value'))) {
            // mostly Other as a donut: the best sellers as bars, each with its share
            $cards[] = ['title' => Lang::line('rpos_reports_chart_sold_for_most'), 'note' => Lang::line('rpos_reports_chart_share_note'),
                'body' => $this->figures($figures) . Report_charts::bars(array_map(fn (array $r): array => $r + ['note' => Report_charts::pct($r['value'] / $total * 100)], array_slice($share, 0, self::TOP)), 1)];
        }
        $cards[] = ['title' => Lang::line('rpos_reports_chart_share'), 'note' => Lang::line('rpos_reports_chart_share_note'),
            'body' => !Report_charts::donut_fits(array_column($share, 'value')) ? '' : $this->figures($figures)
                . Report_charts::donut($share, Lang::line(['categories' => 'rpos_reports_chart_n_categories', 'items' => 'rpos_reports_chart_n_items', 'suppliers' => 'rpos_reports_chart_n_suppliers',
                'customers' => 'rpos_reports_chart_n_customers', 'employees' => 'rpos_reports_chart_n_employees'][$this->name], (string) count($rows)), Lang::line('rpos_reports_chart_in_range'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))];
        $cards[] = ['title' => Lang::line('rpos_reports_chart_profit'), 'note' => Lang::line('rpos_reports_chart_profit_note'),
            'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['profit'], 'text' => $this->money((int) $r['profit']),
                'note' => Lang::line('rpos_reports_chart_margin', $this->margin((int) $r['profit'], (int) $r['subtotal']))], array_slice($by($rows, 'profit'), 0, self::TOP)), 3)];
        $cards[] = ['title' => Lang::line('rpos_reports_chart_quantity'), 'note' => Lang::line('rpos_reports_chart_top', (string) min(self::TOP, count($rows))),
            'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['quantity'], 'text' => $this->quantity($r['quantity'])],
                array_slice($by($rows, 'quantity'), 0, self::TOP)), 7)];
        if ($counted) {
            $cards[] = ['title' => Lang::line('rpos_reports_chart_transactions'), 'note' => Lang::line('rpos_reports_chart_transactions_note'),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['sales'], 'text' => (string) (int) $r['sales'],
                    'note' => Lang::line('rpos_reports_chart_average_of', $this->money((int) $r['sales'] > 0 ? intdiv((int) $r['subtotal'], (int) $r['sales']) : 0))], array_slice($by($rows, 'sales'), 0, self::TOP)), 2)];
        }
        if ($this->name === 'items') {
            $categories = [];
            foreach ($rows as $r) {
                $c = trim((string) ($r['category'] ?? ''));
                $c = $c === '' || $c === '-' ? Lang::line('rpos_reports_chart_no_category') : $c;
                $categories[$c] = ($categories[$c] ?? 0) + (int) $r['subtotal'];
            }
            arsort($categories);
            $cards[] = ['title' => Lang::line('rpos_reports_chart_by_category'), 'note' => Lang::line('rpos_reports_chart_share_note'),
                'body' => Report_charts::donut(array_map(fn (string $c, int $v): array => ['label' => $c, 'value' => $v, 'text' => $this->money($v)], array_keys($categories), array_values($categories)),
                    Lang::line('rpos_reports_chart_n_categories', (string) count($categories)), Lang::line('rpos_reports_chart_in_range'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))];
        }
        // what sold below its cost: a loss to look at
        $losses = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['profit'] < 0));
        if ($losses !== []) {
            usort($losses, static fn (array $a, array $b): int => (int) $a['profit'] <=> (int) $b['profit']);
            $cards[] = ['title' => Lang::line('rpos_reports_chart_loss'), 'note' => Lang::line('rpos_reports_chart_loss_note', (string) count($losses)),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['profit'], 'text' => $this->money((int) $r['profit']),
                    'note' => Lang::line('rpos_reports_chart_loss_line', $this->money((int) $r['subtotal']), $this->money((int) $r['cost']))], array_slice($losses, 0, self::TOP)), 3)];
        }

        return $cards;
    }

    private function expenses(array $rows): array
    {
        $total = array_sum(array_map(static fn (array $r): int => (int) $r['total_amount'], $rows));
        if ($rows === [] || $total === 0) {
            return [];
        }
        usort($rows, static fn (array $a, array $b): int => (int) $b['total_amount'] <=> (int) $a['total_amount']);
        $name = static fn (array $r): string => trim((string) ($r['category_name'] ?? '')) !== '' ? (string) $r['category_name'] : Lang::line('rpos_reports_chart_none_named');
        $count = array_sum(array_map(static fn (array $r): int => (int) $r['count'], $rows));
        $by_count = $rows;
        usort($by_count, static fn (array $a, array $b): int => (int) $b['count'] <=> (int) $a['count']);

        return [
            ['title' => Lang::line('rpos_reports_chart_expense_share'), 'note' => '',
                'body' => $this->figures([
                    [Lang::line('rpos_reports_chart_expense_count'), (string) $count],
                    [Lang::line('rpos_reports_chart_average'), $this->money($count > 0 ? intdiv($total, $count) : 0)],
                ]) . Report_charts::donut(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['total_amount'], 'text' => $this->money((int) $r['total_amount'])], $rows),
                    Lang::line('rpos_reports_chart_n_expenses_categories', (string) count($rows)), Lang::line('rpos_reports_chart_in_range'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))],
            ['title' => Lang::line('rpos_reports_chart_expense_amounts'), 'note' => Lang::line('rpos_reports_chart_top', (string) min(self::TOP, count($rows))),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['total_amount'], 'text' => $this->money((int) $r['total_amount']),
                    'note' => (int) $r['total_tax_amount'] !== 0 ? Lang::line('reports_tax') . ' ' . $this->money((int) $r['total_tax_amount']) : ''], array_slice($rows, 0, self::TOP)), 1)],
            ['title' => Lang::line('rpos_reports_chart_expense_count'), 'note' => '',
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['count'], 'text' => (string) (int) $r['count'],
                    'note' => Lang::line('rpos_reports_chart_average_of', $this->money((int) $r['count'] > 0 ? intdiv((int) $r['total_amount'], (int) $r['count']) : 0))], array_slice($by_count, 0, self::TOP)), 2)],
        ];
    }

    private function taxes(array $rows): array
    {
        $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['report_count'] > 0));
        if ($rows === []) {
            return [];
        }
        $name = static fn (array $r): string => trim(((string) ($r['tax_name'] ?? '')) . ' ' . ((string) ($r['tax_percent'] ?? ''))) ?: '-';
        usort($rows, static fn (array $a, array $b): int => (int) $b['subtotal'] <=> (int) $a['subtotal']);

        return [
            ['title' => Lang::line('rpos_reports_chart_tax_by_rate'), 'note' => '',
                'body' => Report_charts::donut(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['tax'], 'text' => $this->money((int) $r['tax'])], $rows),
                        Lang::line('rpos_reports_chart_n_rates', (string) count($rows)), Lang::line('rpos_reports_chart_in_range'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))],
            ['title' => Lang::line('rpos_reports_chart_taxed_sales'), 'note' => '',
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['subtotal'], 'text' => $this->money((int) $r['subtotal']),
                    'note' => Lang::line('reports_tax') . ' ' . $this->money((int) $r['tax'])], $rows), 1)],
            ['title' => Lang::line('rpos_reports_chart_transactions'), 'note' => '',
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['report_count'], 'text' => (string) (int) $r['report_count']], $rows), 2)],
        ];
    }

    private function sales_taxes(array $rows): array
    {
        $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['tax'] !== 0));
        if ($rows === []) {
            return [];
        }
        usort($rows, static fn (array $a, array $b): int => (int) $b['tax'] <=> (int) $a['tax']);
        $rate = $this->columns['tax_rate'] ?? ['key' => 'tax_rate', 'kind' => 'percent', 'scale' => 4, 'format' => 'percent'];
        $name = fn (array $r): string => trim(implode(' ', array_filter([(string) ($r['tax_category'] ?? ''), $this->format->cell($rate, $r['tax_rate'] ?? 0), (string) ($r['jurisdiction_name'] ?? '')])));
        $tax = array_sum(array_map(static fn (array $r): int => (int) $r['tax'], $rows));

        return [
            ['title' => Lang::line('rpos_reports_chart_tax_by_jurisdiction'), 'note' => '',
                'body' => Report_charts::donut(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['tax'], 'text' => $this->money((int) $r['tax'])], $rows),
                    $this->money($tax), Lang::line('reports_tax'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))],
            ['title' => Lang::line('reports_tax'), 'note' => '',
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['tax'], 'text' => $this->money((int) $r['tax']),
                    'note' => (string) ($r['reporting_authority'] ?? '')], $rows), 1)],
        ];
    }

    private function discounts(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $by_count = $rows;
        usort($by_count, static fn (array $a, array $b): int => (int) $b['count'] <=> (int) $a['count']);
        $by_total = $rows;
        usort($by_total, static fn (array $a, array $b): int => (int) $b['total'] <=> (int) $a['total']);
        $count = array_sum(array_map(static fn (array $r): int => (int) $r['count'], $rows));
        $total = array_sum(array_map(static fn (array $r): int => (int) $r['total'], $rows));

        return [
            ['title' => Lang::line('rpos_reports_chart_discount_times'), 'note' => '',
                'body' => $this->figures([[Lang::line('rpos_reports_chart_discount_times'), (string) $count], [Lang::line('reports_total'), $this->money($total)]])
                    . Report_charts::donut(array_map(fn (array $r): array => ['label' => (string) $r['discount'], 'value' => (int) $r['count'], 'text' => (string) (int) $r['count']], $by_count),
                        (string) $count, Lang::line('rpos_reports_chart_discount_times'), Lang::line('rpos_reports_chart_other'), static fn (int $v): string => (string) $v)],
            ['title' => Lang::line('reports_total'), 'note' => Lang::line('rpos_reports_chart_discount_total_note'),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => (string) $r['discount'], 'value' => (int) $r['total'], 'text' => $this->money((int) $r['total']),
                    'note' => Lang::line('rpos_reports_chart_times', (string) (int) $r['count'])], array_slice($by_total, 0, self::TOP)), 1)],
        ];
    }

    private function payments(array $rows): array
    {
        $paid = array_values(array_filter($rows, static fn (array $r): bool => ($r['trans_group'] ?? '') === 'Payments' && $r['trans_amount'] !== null));
        $sales = array_values(array_filter($rows, static fn (array $r): bool => ($r['trans_group'] ?? '') === 'Sales'));
        if ($paid === []) {
            return [];
        }
        usort($paid, static fn (array $a, array $b): int => (int) $b['trans_amount'] <=> (int) $a['trans_amount']);
        $total = array_sum(array_map(static fn (array $r): int => max(0, (int) $r['trans_amount']), $paid));
        $figures = [[Lang::line('rpos_reports_chart_paid'), $this->money($total)]];
        foreach ($sales as $s) {
            if (($s['trans_type'] ?? '') === 'Return' && (int) $s['trans_sales'] > 0) {
                $figures[] = [Lang::line('rpos_reports_chart_returns'), $this->money((int) $s['trans_amount']), Lang::line('rpos_reports_chart_times', (string) (int) $s['trans_sales'])];
            }
        }
        $by_count = $paid;
        usort($by_count, static fn (array $a, array $b): int => (int) $b['trans_sales'] <=> (int) $a['trans_sales']);

        return [
            ['title' => Lang::line('rpos_reports_chart_paid_how'), 'note' => '',
                'body' => $this->figures($figures) . Report_charts::donut(array_map(fn (array $r): array => ['label' => (string) $r['trans_type'], 'value' => (int) $r['trans_amount'], 'text' => $this->money((int) $r['trans_amount'])], $paid),
                    $this->money($total), Lang::line('rpos_reports_chart_paid'), Lang::line('rpos_reports_chart_other'), fn (int $v): string => $this->money($v))],
            ['title' => Lang::line('rpos_reports_chart_transactions'), 'note' => Lang::line('rpos_reports_chart_transactions_note'),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => (string) $r['trans_type'], 'value' => (int) $r['trans_sales'], 'text' => (string) (int) $r['trans_sales'],
                    'note' => Lang::line('rpos_reports_chart_average_of', $this->money((int) $r['trans_sales'] > 0 ? intdiv((int) $r['trans_amount'], (int) $r['trans_sales']) : 0))], $by_count), 2)],
            ['title' => Lang::line('rpos_reports_chart_change'), 'note' => Lang::line('rpos_reports_chart_change_note'),
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => (string) $r['trans_type'], 'value' => (int) ($r['trans_payments'] ?? 0), 'text' => $this->money((int) ($r['trans_payments'] ?? 0)),
                    'note' => Lang::line('rpos_reports_chart_change_line', $this->money((int) ($r['trans_refunded'] ?? 0)))], array_values(array_filter($paid, static fn (array $r): bool => (int) ($r['trans_payments'] ?? 0) > 0))), 1)],
        ];
    }

    // ---------------------------------------------------------------------------------------------- helpers

    /**
     * A row of figures above a chart: label, value, and a small line under it
     * @param list<array{0: string, 1: string, 2?: string}> $figures
     */
    private function figures(array $figures): string
    {
        $html = '<dl class="rpos-rd-figures">';
        foreach ($figures as $f) {
            $html .= '<div><dt>' . rpos_e($f[0]) . '</dt><dd>' . rpos_e($f[1]) . (isset($f[2]) && $f[2] !== '' ? '<small>' . rpos_e($f[2]) . '</small>' : '') . '</dd></div>';
        }

        return $html . '</dl>';
    }

    private function money(int $centavos): string
    {
        return $this->format->currency($centavos, 2);
    }

    /** An axis amount: ₱950, ₱12.5k, ₱1.2M */
    private function short(int $centavos): string
    {
        $pesos = $centavos / 100;
        $symbol = $this->format->symbol();
        $sign = $pesos < 0 ? '-' : '';
        $abs = abs($pesos);

        return $sign . $symbol . match (true) {
            $abs >= 1000000 => rtrim(rtrim(number_format($abs / 1000000, 1), '0'), '.') . 'M',
            $abs >= 1000 => rtrim(rtrim(number_format($abs / 1000, 1), '0'), '.') . 'k',
            default => number_format($abs),
        };
    }

    private function quantity(mixed $value): string
    {
        $column = $this->columns['quantity'] ?? ['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity'];

        return $this->format->cell($column, $value);
    }

    /** Profit over sales, 32.5% (– when there were no sales) */
    private function margin(int $profit, int $sales): string
    {
        return $sales === 0 ? '–' : Report_charts::pct($profit / $sales * 100);
    }

    private function transactions(int $n): string
    {
        return $n === 1 ? Lang::line('rpos_reports_chart_one_transaction') : Lang::line('rpos_reports_chart_n_transactions', (string) $n);
    }
}

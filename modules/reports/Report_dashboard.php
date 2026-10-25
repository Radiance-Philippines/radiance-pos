<?php
require_once __DIR__ . '/Report_charts.php';
require_once __DIR__ . '/Report_branches.php';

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
 * - Every location chosen, two or more branches (#114, Report_branches): the branches side by side; Transactions after
 *   its trend, with a line per branch; the others first, the breakdowns and discounts with their largest rows split by
 *   branch. The report's own cards stay as they were.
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
     * @param Report_branches|null $branches #114: each branch's figures beside the accumulated ones (every location
     *   chosen, two or more of the person's own selling branches); null: the dashboard as it was
     */
    public function __construct(private string $name, private array $answer, private Report_format $format, private string $table_url = '', private ?Report_branches $branches = null)
    {
        foreach ($answer['columns'] ?? [] as $column) {
            $this->columns[(string) $column['key']] = $column;
        }
        // a count (the sales of a day, of a customer; a tax's sales) comes at the quantity decimals: 2 at 3 decimals is
        // 2000, so a shop selling by the decimal was shown a thousand times its transactions
        $this->answer = Report_branches::whole_counts($answer);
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
        $cards = $this->with_branches($cards, $rows);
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
        $grain = self::grain($rows);
        $weekdays = explode(',', Lang::line('rpos_reports_chart_weekdays'));
        $buckets = [];
        foreach ($rows as $r) {
            $start = self::bucket((string) $r['sale_date'], $grain);
            $key = $start->format('Y-m-d');
            $buckets[$key] ??= ['start' => $start, 'sales' => 0, 'profit' => 0, 'count' => 0];
            $buckets[$key]['sales'] += (int) $r['subtotal'];
            $buckets[$key]['profit'] += (int) $r['profit'];
            $buckets[$key]['count'] += (int) $r['sales'];
        }
        $label = fn (DateTimeImmutable $d): array => $this->bucket_label($d, $grain);
        $trend = [];
        $counts = [];
        $averages = [];
        foreach ($buckets as $b) {
            $l = $label($b['start']);
            $tip = $l['long'] . ' · ' . Lang::line('rpos_reports_chart_sales') . ' ' . $this->money($b['sales']) . ' · ' . Lang::line('reports_profit') . ' ' . $this->money($b['profit'])
                . ' · ' . $this->transactions($b['count']);
            $trend[] = ['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'a' => $b['sales'], 'b' => $b['profit'], 'tip' => $tip];
            $counts[] = ['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'value' => $b['count'], 'text' => number_format($b['count']), 'tip' => $l['long'] . ' · ' . $this->transactions($b['count'])];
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
                'body' => Report_charts::bars(array_map(fn (array $r): array => ['label' => $name($r), 'value' => (int) $r['count'], 'text' => number_format((int) $r['count']),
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
                    'note' => $this->times((int) $r['count'])], array_slice($by_total, 0, self::TOP)), 1)],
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
                $figures[] = [Lang::line('rpos_reports_chart_returns'), $this->money((int) $s['trans_amount']), $this->times((int) $s['trans_sales'])];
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

    // ---------------------------------------------------------------------------------------------- the branches (#114)

    /**
     * The branches' cards among the report's own (Report_branches): every report the branches side by side (sales,
     * transactions, average sale, profit, margin, each one's share), Transactions also each branch's sales over time
     * (after its trend), a breakdown and the discounts their top rows split by branch; first, wide, so the accumulated
     * cards below keep their places. None when the report has nothing in its range
     * @param list<array<string, mixed>> $cards
     * @param list<array<string, mixed>> $rows the report's own (every location)
     */
    private function with_branches(array $cards, array $rows): array
    {
        if ($this->branches === null || $cards === [] || $rows === []) {
            return $cards;
        }
        $t = $this->branches->totals();
        $compare = ['title' => Lang::line('rpos_reports_chart_branches'), 'note' => Lang::line('rpos_reports_chart_branches_note'), 'wide' => true, 'body' => $this->branch_compare($t)];
        if ($this->name === 'sales') {
            return [$cards[0], $this->branch_trend($t), $compare, ...array_slice($cards, 1)];
        }
        $split = in_array($this->name, Report_branches::SPLIT, true) ? [$this->branch_split($rows)] : [];

        return [$compare, ...$split, ...$cards];
    }

    /** A branch's name (Other locations: the person's word for every location not shown) */
    private function branch_name(array $b): string
    {
        return $b['id'] === null ? Lang::line('rpos_reports_chart_other_locations') : (string) $b['name'];
    }

    /**
     * The branches side by side: each one's share of sales as one bar, then a table of each branch (and Other
     * locations) with the accumulated figures under them, in the shop's order, never by rank
     * @param array{branches: list<array<string, mixed>>, other: ?array<string, mixed>, all: array<string, mixed>, mixed: int} $t
     */
    private function branch_compare(array $t): string
    {
        $list = $t['branches'];
        if ($t['other'] !== null) {
            $list[] = $t['other'];
        }
        // the shares to a tenth of a percent, adding up to 100.0% (largest remainder), or none where a figure is below zero
        $tenths = Report_branches::shares(array_map(static fn (array $b): int => $b['subtotal'], $list));
        $share = static fn (int $i): string => $tenths === null ? '–' : number_format($tenths[$i] / 10, 1) . '%';
        $parts = [];
        foreach ($list as $i => $b) {
            $parts[] = ['label' => $this->branch_name($b), 'slot' => $b['slot'], 'value' => $b['subtotal'], 'text' => $this->money($b['subtotal']), 'pct' => $share($i)];
        }
        $all = $t['all'];
        $heads = [Lang::line('rpos_reports_chart_branch'), Lang::line('rpos_reports_chart_sales'), Lang::line('rpos_reports_chart_share_col'), Lang::line('rpos_reports_chart_transactions'),
            Lang::line('rpos_reports_chart_average'), Lang::line('reports_profit'), Lang::line('rpos_reports_chart_margin_label')];
        $row = function (array $b, string $name, string $swatch, string $share) use ($heads): string {
            $cells = [$this->money($b['subtotal']), $share, number_format($b['count']), $b['count'] > 0 ? $this->money(intdiv($b['subtotal'], $b['count'])) : '–',
                $this->money($b['profit']), $this->margin($b['profit'], $b['subtotal'])];
            $html = '<tr><th scope="row">' . $swatch . '<span>' . rpos_e($name) . '</span></th>';
            foreach ($cells as $i => $cell) {
                $html .= '<td class="is-num" data-label="' . rpos_e($heads[$i + 1]) . '">' . rpos_e($cell) . '</td>';
            }

            return $html . '</tr>';
        };
        $body = '';
        foreach ($list as $i => $b) {
            $body .= $row($b, $this->branch_name($b), '<span class="rpos-rc-swatch ' . Report_charts::slot_class($b['slot']) . '" aria-hidden="true"></span>', $share($i));
        }
        $head = '';
        foreach ($heads as $i => $h) {
            $head .= '<th scope="col"' . ($i > 0 ? ' class="is-num"' : '') . '>' . rpos_e($h) . '</th>';
        }
        $html = Report_charts::stack($parts)
            . '<div class="rpos-rc-branches-box"><table class="rpos-rc-branches"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody>'
            . '<tfoot>' . $row($all, Lang::line('rpos_reports_chart_all_locations'), '', $tenths === null ? '–' : '100.0%') . '</tfoot></table></div>';
        if ($t['mixed'] > 0) {
            $html .= '<p class="rpos-rc-footnote">' . rpos_e($t['mixed'] === 1 ? Lang::line('rpos_reports_chart_mixed_one') : Lang::line('rpos_reports_chart_mixed', (string) $t['mixed'])) . '</p>';
        }

        return $html;
    }

    /**
     * Each branch's sales over time, a line each (Transactions; the same days, weeks or months as its trend): every
     * point's branches add up to the accumulated point (Report_branches::reconcile); a branch that sold nothing in the
     * range has no line (it is in the table, at zero)
     */
    private function branch_trend(array $t): array
    {
        $all = $this->branches->all_rows();
        usort($all, static fn (array $a, array $b): int => strcmp((string) $a['sale_date'], (string) $b['sale_date']));
        $grain = self::grain($all);
        $sum = static function (array $rows) use ($grain): array {
            $out = [];
            foreach ($rows as $r) {
                $key = self::bucket((string) $r['sale_date'], $grain)->format('Y-m-d');
                $out[$key] = ($out[$key] ?? 0) + (int) $r['subtotal'];
            }

            return $out;
        };
        $whole = $sum($all);
        $by = [];
        foreach ($this->branches->branches as $b) {
            $by[$b['id']] = $sum($this->branches->sales_rows($b['id']));
        }
        $others = $sum($this->branches->other_sales_rows());
        $values = [];
        $other = [];
        foreach (array_keys($whole) as $key) {
            $parts = [];
            foreach ($this->branches->branches as $b) {
                $parts[$b['id']] = $by[$b['id']][$key] ?? 0;
            }
            $rest = $others[$key] ?? 0;
            foreach (Report_branches::reconcile($whole[$key], $parts, $rest) as $id => $v) {
                $values[$id][] = $v;
            }
            $other[] = $rest;
        }
        $totals = [];
        foreach ($t['branches'] as $b) {
            $totals[$b['id']] = $b['subtotal'];
        }
        $series = [];
        foreach ($this->branches->branches as $b) {
            if (array_filter($values[$b['id']]) !== []) {
                $series[] = ['name' => $b['name'], 'slot' => $b['slot'], 'values' => $values[$b['id']], 'text' => $this->money($totals[$b['id']])];
            }
        }
        if (array_filter($other) !== []) {
            $series[] = ['name' => Lang::line('rpos_reports_chart_other_locations'), 'slot' => 'other', 'values' => $other, 'text' => $this->money((int) ($t['other']['subtotal'] ?? array_sum($other)))];
        }
        $points = [];
        $rows = [];
        $i = 0;
        foreach (array_keys($whole) as $key) {
            $l = $this->bucket_label(new DateTimeImmutable($key), $grain);
            $tip = [$l['long']];
            $cells = [$l['long']];
            foreach ($this->branches->branches as $b) {
                // the tip names the lines drawn; the table every branch
                if (array_filter($values[$b['id']]) !== []) {
                    $tip[] = $b['name'] . ' ' . $this->money($values[$b['id']][$i]);
                }
                $cells[] = $this->money($values[$b['id']][$i]);
            }
            if (array_filter($other) !== []) {
                $tip[] = Lang::line('rpos_reports_chart_other_locations') . ' ' . $this->money($other[$i]);
                $cells[] = $this->money($other[$i]);
            }
            $tip[] = Lang::line('rpos_reports_chart_all_locations') . ' ' . $this->money($whole[$key]);
            $cells[] = $this->money($whole[$key]);
            $points[] = array_filter(['label' => $l['label'], 'sub' => $l['sub'] ?? null, 'tip' => implode("\n", $tip)], static fn ($v): bool => $v !== null);
            $rows[] = $cells;
            $i++;
        }
        $head = [Lang::line('reports_date')];
        foreach ($this->branches->branches as $b) {
            $head[] = $b['name'];
        }
        $foot = [Lang::line('reports_total')];
        foreach ($t['branches'] as $b) {
            $foot[] = $this->money(array_sum($values[$b['id']]));
        }
        if (array_filter($other) !== []) {
            $head[] = Lang::line('rpos_reports_chart_other_locations');
            $foot[] = $this->money(array_sum($other));
        }
        $head[] = Lang::line('rpos_reports_chart_all_locations');
        $foot[] = $this->money(array_sum($whole));
        $by_line = Lang::line(['day' => 'rpos_reports_chart_by_day', 'week' => 'rpos_reports_chart_by_week', 'month' => 'rpos_reports_chart_by_month'][$grain]);

        return ['title' => Lang::line('rpos_reports_chart_branch_trend'), 'note' => $by_line, 'wide' => true,
            'body' => Report_charts::lines($series, $points, fn (int $v): string => $this->short($v))
                . Report_charts::table(Lang::line('rpos_reports_chart_see_figures'), $head, $rows, $foot)];
    }

    /**
     * A breakdown's (or the discounts') largest rows, each split by branch: sales (the discounts: the times given), the
     * parts adding up to the row's accumulated figure
     * @param list<array<string, mixed>> $rows the report's own (every location)
     */
    private function branch_split(array $rows): array
    {
        $discounts = $this->name === 'discounts';
        $field = $discounts ? 'count' : 'subtotal';
        $key = match ($this->name) {
            'items' => static fn (array $r): string => (string) ($r['item_name'] ?? '') . "\0" . (string) ($r['category'] ?? '') . "\0" . (string) ($r['unit_price'] ?? ''),
            'discounts' => static fn (array $r): string => (string) ($r['discount'] ?? ''),
            default => fn (array $r): string => (string) ($r[$this->entity_field()] ?? ''),
        };
        $label = $discounts ? static fn (array $r): string => (string) $r['discount'] : fn (array $r): string => $this->entity_name($r);
        $write = $discounts ? fn (int $v): string => $this->times($v) : fn (int $v): string => $this->money($v);
        $by = [];
        foreach ($this->branches->branches as $b) {
            foreach ($this->branches->report_rows($b['id']) as $r) {
                $k = $key($r);
                $by[$b['id']][$k] = ($by[$b['id']][$k] ?? 0) + (int) $r[$field];
            }
        }
        $others = [];
        foreach ($this->branches->other_report_rows() as $r) {
            $k = $key($r);
            $others[$k] = ($others[$k] ?? 0) + (int) $r[$field];
        }
        // the accumulated rows, largest first (several rows of one key, as two items of one name, are one)
        $whole = [];
        $names = [];
        foreach ($rows as $r) {
            $k = $key($r);
            $whole[$k] = ($whole[$k] ?? 0) + (int) $r[$field];
            $names[$k] ??= $label($r);
        }
        arsort($whole);
        $top = array_slice($whole, 0, self::TOP, true);
        $bars = [];
        $table = [];
        $any_other = false;
        foreach ($top as $k => $value) {
            $parts = [];
            foreach ($this->branches->branches as $b) {
                $parts[$b['id']] = $by[$b['id']][$k] ?? 0;
            }
            $rest = $others[$k] ?? 0;
            $parts = Report_branches::reconcile($value, $parts, $rest);
            $segments = [];
            $cells = [$names[$k]];
            $words = [$names[$k] . ' · ' . $write($value)];
            foreach ($this->branches->branches as $b) {
                $share = $value > 0 && $parts[$b['id']] > 0 ? ' · ' . Report_charts::pct($parts[$b['id']] / $value * 100) : '';
                $segments[] = ['slot' => $b['slot'], 'value' => $parts[$b['id']], 'tip' => $names[$k] . ' · ' . $b['name'] . ' · ' . $write($parts[$b['id']]) . $share];
                $cells[] = $write($parts[$b['id']]);
                $words[] = $b['name'] . ' ' . $write($parts[$b['id']]);
            }
            if ($rest !== 0) {
                $any_other = true;
                $share = $value > 0 && $rest > 0 ? ' · ' . Report_charts::pct($rest / $value * 100) : '';
                $segments[] = ['slot' => 'other', 'value' => $rest, 'tip' => $names[$k] . ' · ' . Lang::line('rpos_reports_chart_other_locations') . ' · ' . $write($rest) . $share];
                $words[] = Lang::line('rpos_reports_chart_other_locations') . ' ' . $write($rest);
            }
            $cells[] = $write($rest);
            $cells[] = $write($value);
            $bars[] = ['label' => $names[$k], 'value' => $value, 'text' => $write($value), 'tip' => implode("\n", $words), 'parts' => $segments];
            $table[] = $cells;
        }
        $keys = '';
        $head = [Lang::line($discounts ? 'reports_discount' : ['categories' => 'reports_category', 'items' => 'reports_item', 'suppliers' => 'reports_supplier',
            'customers' => 'reports_customer', 'employees' => 'reports_employee'][$this->name])];
        foreach ($this->branches->branches as $b) {
            $keys .= '<li><span class="rpos-rc-swatch ' . Report_charts::slot_class($b['slot']) . '" aria-hidden="true"></span>' . rpos_e($b['name']) . '</li>';
            $head[] = $b['name'];
        }
        if ($any_other) {
            $keys .= '<li><span class="rpos-rc-swatch rpos-rc-other" aria-hidden="true"></span>' . rpos_e(Lang::line('rpos_reports_chart_other_locations')) . '</li>';
            $head[] = Lang::line('rpos_reports_chart_other_locations');
        } else {
            $table = array_map(static fn (array $cells): array => [...array_slice($cells, 0, -2), end($cells)], $table);
        }
        $head[] = Lang::line('rpos_reports_chart_all_locations');
        $title = $discounts ? 'rpos_reports_chart_discount_branches' : ['categories' => 'rpos_reports_chart_categories_branches', 'items' => 'rpos_reports_chart_items_branches',
            'suppliers' => 'rpos_reports_chart_suppliers_branches', 'customers' => 'rpos_reports_chart_customers_branches', 'employees' => 'rpos_reports_chart_employees_branches'][$this->name];

        return ['title' => Lang::line($title), 'note' => Lang::line($discounts ? 'rpos_reports_chart_discount_branches_note' : 'rpos_reports_chart_split_note', (string) count($top)), 'wide' => true,
            'body' => $bars === [] ? '' : '<ul class="rpos-rc-keys">' . $keys . '</ul>' . Report_charts::split($bars)
                . Report_charts::table(Lang::line('rpos_reports_chart_see_figures'), $head, $table)];
    }

    /** The field a breakdown names its rows by */
    private function entity_field(): string
    {
        return ['categories' => 'category', 'items' => 'item_name', 'suppliers' => 'supplier_name', 'customers' => 'customer_name', 'employees' => 'employee_name'][$this->name];
    }

    /** A breakdown row's name as its charts write it ("-" or nothing: No category / No name) */
    private function entity_name(array $r): string
    {
        $field = $this->entity_field();
        $text = trim((string) ($r[$field] ?? ''));

        return $text === '' || $text === '-' ? Lang::line($this->name === 'categories' ? 'rpos_reports_chart_no_category' : 'rpos_reports_chart_none_named') : (string) $r[$field];
    }

    // ---------------------------------------------------------------------------------------------- helpers

    /** By day; by week past 45 days, by month past 200 (the rows a day each, oldest first) */
    private static function grain(array $rows): string
    {
        if ($rows === []) {
            return 'day';
        }
        $first = new DateTimeImmutable((string) $rows[0]['sale_date']);
        $last = new DateTimeImmutable((string) end($rows)['sale_date']);
        $span = (int) $first->diff($last)->days + 1;

        return $span > 200 ? 'month' : ($span > 45 ? 'week' : 'day');
    }

    /** The first day of a date's bucket: the day, its week's Monday, its month's first */
    private static function bucket(string $date, string $grain): DateTimeImmutable
    {
        $d = new DateTimeImmutable($date);

        return match ($grain) {
            'month' => $d->modify('first day of this month'),
            'week' => $d->modify('-' . (((int) $d->format('N')) - 1) . ' days'),
            default => $d,
        };
    }

    /** @return array{label: string, sub?: string, long: string} a bucket's words under the axis and in its tip */
    private function bucket_label(DateTimeImmutable $d, string $grain): array
    {
        $weekdays = explode(',', Lang::line('rpos_reports_chart_weekdays'));

        return match ($grain) {
            'month' => ['label' => $d->format('M'), 'sub' => $d->format('Y'), 'long' => $d->format('F Y')],
            'week' => ['label' => $d->format('n/j'), 'long' => Lang::line('rpos_reports_chart_week_of', $this->format->date($d->format('Y-m-d'), false))],
            default => ['label' => $weekdays[(int) $d->format('w')] ?? $d->format('D'), 'sub' => $d->format('j'), 'long' => $this->format->date($d->format('Y-m-d'), false)],
        };
    }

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

    /** "1 time", "932 times" */
    private function times(int $n): string
    {
        return $n === 1 ? Lang::line('rpos_reports_chart_time_one') : Lang::line('rpos_reports_chart_times', (string) $n);
    }

    private function transactions(int $n): string
    {
        return $n === 1 ? Lang::line('rpos_reports_chart_one_transaction') : Lang::line('rpos_reports_chart_n_transactions', number_format($n));
    }
}

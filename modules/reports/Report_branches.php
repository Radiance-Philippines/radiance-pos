<?php
/**
 * The branches side by side on a graphical report (#114; owner, 2026-10-25, on lmt's Transactions with Lokasyon: Lahat:
 * "pede ba na ma compare ko ito sa ibang branch??? kapag naka pili ang lahat. accumalated + yung isa isa branch").
 *
 * With every location chosen ("all"), two or more branches, and every active location that sold in the period the
 * person's own (owner, 2026-10-26: someone holding only some branches gets "no comparison at all"), the page keeps the
 * accumulated report exactly as it was and adds each branch. An archived branch that sold in the period is one of them,
 * named "(archived)" (#123, owner 2026-10-26: "branch archive only not deleted"):
 * - the reports of sales (Transactions, categories, items, suppliers, customers, employees, discounts): a branch's
 *   figures are the engine's own for that location, the very figures the report shows when that branch is chosen
 *   (Report_page runs the engine once per branch: the sales report for the figures every report shares, and the page's
 *   own report where it splits its rows);
 * - taxes, sales taxes and payment types (owner, 2026-10-26: "yes"), which the shop's records hold for every location only: the
 *   engine's `by_location` answer (reports/rpos-report/src/reports/branches.rs): a line's tax is the branch's that sold
 *   it; a sale's payments and sales taxes go to its branch, a sale with lines at two or more by each branch's share of
 *   the sale, the centavo left over to its largest branch;
 * - expenses (#211; owner, 2026-11-02: "Expenses get a branch", "kagaya ng tax na suggestive"): each branch's "After
 *   expenses" (its profit less its own expenses, a guide as "After tax" is) beside its profit; the shop-wide expenses
 *   (no branch: every one from before #211, and those recorded so) a line of their own, never split among the branches
 *   by guess, and any expenses of a location not among the branches (one that did not sell) another; the accumulated
 *   row takes them all. The Expenses report itself stays the whole shop's (its graph says so once).
 *
 * Adding up, to the centavo (DECISIONS.md, "Graphical reports: the branches side by side"): every figure of the
 * branches is the accumulated figure. The engine rounds once per figure (ROUND(SUM(...))), so where the parts
 * carry more decimals than they are shown with (a quantity with decimals; taxes kept to 4 decimals), each branch's
 * rounded figure can be a centavo off its share of the whole: that centavo goes to the largest branch (reconcile()).
 * A sale with lines at two branches counts at both, as the report of each branch counts it (COUNT(DISTINCT sale_id) per
 * location); totals()['mixed'] says how many more the branches count than the whole, and the page says so.
 *
 * Colours (skills/dataviz): a branch keeps its colour on every report and for everyone, by its place among the shop's
 * locations that have ever sold (archived ones too, #123) in location id order, never by rank. slots() picks the validated slots for
 * that many branches: lines cross, so every pair of up to 4 colours clears the colour-blind and normal-vision floors
 * on the light and the dark card (validate_palette.js --pairs all); 5 to 8 take the 8 slots in order (adjacent pairs),
 * a 9th and later the grey of Other, their names in the legend and the table.
 */
final class Report_branches
{
    /** The graphical reports with the branches side by side */
    public const REPORTS = ['sales', 'categories', 'items', 'suppliers', 'customers', 'employees', 'discounts', 'payments', 'taxes', 'sales_taxes'];

    /** The reports whose own rows are split by branch from the engine's run per location */
    public const SPLIT = ['categories', 'items', 'suppliers', 'customers', 'employees', 'discounts'];

    /** The reports the engine splits by location in one run (by_location) */
    public const BY_LOCATION = ['taxes', 'sales_taxes', 'payments'];

    /** The reports whose branches are the sales report's (sales, transactions, profit): all but the taxes */
    public const SALES = ['sales', 'categories', 'items', 'suppliers', 'customers', 'employees', 'discounts', 'payments'];

    /** The figures every branch has, from the sales report's summary (its sales: the total, what was paid; C-042) */
    public const MONEY = ['total', 'cost', 'profit'];

    /** The counts the engine writes at the quantity decimals, as the reports print them (the sales of a day, a tax's sales) */
    public const COUNTS = ['sales', 'report_count'];

    /**
     * @param list<array{id: int, name: string, slot: int|string}> $branches the person's selling branches, in the shop's order
     * @param array<string, mixed> $all the accumulated sales answer (graphical_summary_sales, every location; [] for the taxes)
     * @param array<int, array<string, mixed>> $sales branch id => its sales answer
     * @param array<int, array<string, mixed>> $report branch id => its answer of the page's own report (SPLIT; else [])
     * @param array<int, array<string, mixed>> $located branch id => its part of the page's report, from the engine's
     *   by_location (BY_LOCATION; else [])
     * @param array<int, int>|null $expenses #211, "After expenses" shown: the period's expenses by location id (0: the
     *   shop-wide ones), centavos (Report_expenses::by_branch); null: not shown
     */
    public function __construct(public readonly array $branches, private array $all, private array $sales, private array $report = [], private array $located = [], private ?array $expenses = null)
    {
        $this->all = self::whole_counts($this->all);
        $this->sales = array_map([self::class, 'whole_counts'], $this->sales);
        $this->report = array_map([self::class, 'whole_counts'], $this->report);
        $this->located = array_map([self::class, 'whole_counts'], $this->located);
    }

    /**
     * An answer with its counts as whole numbers: the engine gives a count at its column's scale, the shop's quantity
     * decimals (2 sales at 3 decimals: 2000). A part of by_location has the answer's columns
     * @param array<string, mixed> $answer
     * @param list<array<string, mixed>>|null $columns the columns when the answer has none of its own
     * @return array<string, mixed>
     */
    public static function whole_counts(array $answer, ?array $columns = null): array
    {
        foreach ($answer['columns'] ?? $columns ?? [] as $column) {
            $scale = (int) ($column['scale'] ?? 0);
            if (!in_array($column['key'] ?? '', self::COUNTS, true) || $scale <= 0) {
                continue;
            }
            foreach ($answer['rows'] ?? [] as $i => $row) {
                if (is_array($row) && isset($row[$column['key']]) && is_numeric($row[$column['key']])) {
                    $answer['rows'][$i][$column['key']] = intdiv((int) $row[$column['key']], 10 ** $scale);
                }
            }
        }

        return $answer;
    }

    /**
     * The validated slots for a shop with this many selling branches (the first branch the first slot); see the class
     * @return list<int>
     */
    public static function slots(int $count): array
    {
        return match (true) {
            $count <= 3 => [1, 2, 3],
            $count === 4 => [1, 4, 5, 6],
            default => [1, 2, 3, 4, 5, 6, 7, 8],
        };
    }

    /**
     * Which branches to show, from the locations that have ever sold (in location id order, so a branch keeps its
     * colour: its place among them, archived ones counted, slots()):
     * - an active location the person holds: a branch;
     * - an archived one (#123; owner, 2026-10-26: "branch archive only not deleted"): a branch, named "(archived)", for
     *   a person who sees the whole shop's sales; it never blocks the comparison (Report_page drops one that did not
     *   sell in the period);
     * - an active location the person does not hold: one of `others`; when one of them sold in the period there is no
     *   comparison (owner, 2026-10-26: "no comparison at all").
     * @param array<int|string, string> $held the person's own locations of the report's module (id => name)
     * @param list<array{location_id: int|string, deleted: int|string, location_name?: string|null}> $sold every location id a
     *   sale line has (deleted: 1 also for an id no longer in stock_locations)
     * @return array{branches: list<array{id: int, name: string, slot: int|string, archived: bool}>, others: list<int>}|null the
     *   branches in the shop's order, the active locations not theirs; null: fewer than 2 branches
     */
    public static function plan(array $held, array $sold, bool $shop_sales = true): ?array
    {
        $rows = [];
        foreach ($sold as $row) {
            $rows[(int) $row['location_id']] = $row;
        }
        ksort($rows);
        $slots = self::slots(count($rows));
        $branches = [];
        $others = [];
        $i = 0;
        foreach ($rows as $id => $row) {
            $slot = $slots[$i++] ?? 'other';
            if ((int) $row['deleted'] === 0) {
                if (isset($held[$id])) {
                    $branches[] = ['id' => $id, 'name' => (string) $held[$id], 'slot' => $slot, 'archived' => false];
                } else {
                    $others[] = $id;
                }
            } elseif ($shop_sales) {
                $name = trim((string) ($row['location_name'] ?? ''));
                $branches[] = ['id' => $id, 'name' => \Radiance\Lang::line('rpos_reports_location_archived', $name !== '' ? $name : '#' . $id), 'slot' => $slot, 'archived' => true];
            }
        }
        if (count($branches) < 2) {
            return null;
        }

        return ['branches' => $branches, 'others' => $others];
    }

    /** Whether two summaries hold the same figures (the page's report adds up to the same whole as the sales report) */
    public static function same_whole(array $a, array $b): bool
    {
        foreach (self::MONEY as $key) {
            if (!array_key_exists($key, $a) || !array_key_exists($key, $b) || (string) $a[$key] !== (string) $b[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The branches' parts of one accumulated figure, so that they add up to it: what is left (the engine's rounding of
     * each location's sum) goes to the largest branch (by size; the first in the shop's order on a tie)
     * @param array<int, int> $parts branch id => its figure
     * @return array<int, int> the parts
     */
    public static function reconcile(int $all, array $parts): array
    {
        $left = $all - array_sum($parts);
        if ($left === 0 || $parts === []) {
            return $parts;
        }
        $largest = null;
        foreach ($parts as $id => $value) {
            if ($largest === null || abs($value) > abs($parts[$largest])) {
                $largest = $id;
            }
        }
        $parts[$largest] += $left;

        return $parts;
    }

    /**
     * Each figure's share of their sum in tenths of a percent, adding up to exactly 1000 (100.0%): each one's share cut
     * to the tenth, then the tenths left over to the largest remainders (the first on a tie); null when a figure is
     * below zero or the sum is not above zero (no share to show)
     * @param list<int> $values
     * @return list<int>|null
     */
    public static function shares(array $values): ?array
    {
        $total = array_sum($values);
        if ($values === [] || $total <= 0 || min($values) < 0) {
            return null;
        }
        $out = [];
        $rest = [];
        foreach ($values as $i => $v) {
            $out[$i] = intdiv($v * 1000, $total);
            $rest[$i] = ($v * 1000) % $total;
        }
        $left = 1000 - array_sum($out);
        $order = array_keys($rest);
        usort($order, static fn (int $a, int $b): int => [$rest[$b], $a] <=> [$rest[$a], $b]);
        foreach (array_slice($order, 0, $left) as $i) {
            $out[$i]++;
        }

        return $out;
    }

    /** The accumulated sales answer's rows (a day each) */
    public function all_rows(): array
    {
        return self::rows($this->all);
    }

    /** A branch's sales rows (a day each) */
    public function sales_rows(int $id): array
    {
        return self::rows($this->sales[$id] ?? []);
    }

    /** A branch's rows of the page's own report (its run for the branch, or its part of by_location) */
    public function report_rows(int $id): array
    {
        return self::rows($this->report[$id] ?? $this->located[$id] ?? []);
    }

    /** Whether the branches have the sales report's figures (all but the taxes) */
    public function has_sales(): bool
    {
        return $this->all !== [];
    }

    /**
     * Each branch's figures and the accumulated ones: sales ('sold': the report's total, what was paid, owner 2026-11-08
     * C-042), cost, profit, transactions; how many more sales
     * the branches count than the whole (a sale with lines at two of them counts at both). With "After expenses" (#211)
     * also each branch's expenses and net (profit - its expenses), the accumulated ones (every expense),
     * and 'expenses': the shop-wide expenses ('shop') and those of locations not among the branches ('other'), so the
     * branches' net profits, less those two, add up to the accumulated one
     * @return array{branches: list<array<string, mixed>>, all: array<string, mixed>, mixed: int, expenses?: array{shop: int, other: int}}
     */
    public function totals(): array
    {
        $summary = is_array($this->all['summary'] ?? null) ? $this->all['summary'] : [];
        $figures = [];
        foreach (self::MONEY as $key) {
            $parts = [];
            foreach ($this->branches as $b) {
                $parts[$b['id']] = (int) ($this->sales[$b['id']]['summary'][$key] ?? 0);
            }
            $figures[$key] = self::reconcile((int) ($summary[$key] ?? 0), $parts);
        }
        $counts = [];
        foreach ($this->branches as $b) {
            $counts[$b['id']] = self::count($this->sales_rows($b['id']));
        }
        $all_count = self::count($this->all_rows());
        $out = [];
        foreach ($this->branches as $b) {
            $out[] = ['id' => $b['id'], 'name' => $b['name'], 'slot' => $b['slot'], 'sold' => $figures['total'][$b['id']],
                'cost' => $figures['cost'][$b['id']], 'profit' => $figures['profit'][$b['id']], 'count' => $counts[$b['id']]];
        }

        $result = ['branches' => $out,
            'all' => ['sold' => (int) ($summary['total'] ?? 0), 'cost' => (int) ($summary['cost'] ?? 0), 'profit' => (int) ($summary['profit'] ?? 0), 'count' => $all_count],
            'mixed' => max(0, array_sum($counts) - $all_count)];
        if ($this->expenses !== null) {
            $ids = array_column($this->branches, 'id');
            foreach ($result['branches'] as &$b) {
                $b['expenses'] = (int) ($this->expenses[$b['id']] ?? 0);
                $b['net'] = $b['profit'] - $b['expenses'];
            }
            unset($b);
            $other = 0;
            foreach ($this->expenses as $id => $amount) {
                if ($id !== 0 && !in_array($id, $ids, true)) {
                    $other += (int) $amount;
                }
            }
            $result['all']['expenses'] = array_sum(array_map('intval', $this->expenses));
            $result['all']['net'] = $result['all']['profit'] - $result['all']['expenses'];
            $result['expenses'] = ['shop' => (int) ($this->expenses[0] ?? 0), 'other' => $other];
        }

        return $result;
    }

    /**
     * Rows of the page's report keyed as the caller keys them, each branch's figures beside the accumulated row's,
     * reconciled so the branches add up to it, field by field
     * @param list<array<string, mixed>> $rows the accumulated rows
     * @param callable(array<string, mixed>): string $key
     * @param list<string> $fields
     * @return array<string, array{row: array<string, mixed>, parts: array<string, array<int, int>>}> by key, in the rows' order
     */
    public function split(array $rows, callable $key, array $fields): array
    {
        $by = [];
        foreach ($this->branches as $b) {
            foreach ($this->report_rows($b['id']) as $r) {
                $k = $key($r);
                foreach ($fields as $f) {
                    $by[$b['id']][$k][$f] = ($by[$b['id']][$k][$f] ?? 0) + (int) ($r[$f] ?? 0);
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $k = $key($r);
            if (isset($out[$k])) {
                // several rows of one key (two items of one name) are one
                foreach ($fields as $f) {
                    $out[$k]['row'][$f] = (int) ($out[$k]['row'][$f] ?? 0) + (int) ($r[$f] ?? 0);
                }
                continue;
            }
            $out[$k] = ['row' => $r];
        }
        foreach ($out as $k => $entry) {
            foreach ($fields as $f) {
                $parts = [];
                foreach ($this->branches as $b) {
                    $parts[$b['id']] = $by[$b['id']][$k][$f] ?? 0;
                }
                $out[$k]['parts'][$f] = self::reconcile((int) ($entry['row'][$f] ?? 0), $parts);
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $rows a day each: the sales they count */
    private static function count(array $rows): int
    {
        return array_sum(array_map(static fn (array $r): int => (int) ($r['sales'] ?? 0), $rows));
    }

    /** @return list<array<string, mixed>> an answer's rows (no separators) */
    private static function rows(array $answer): array
    {
        return array_values(array_filter($answer['rows'] ?? [], static fn ($r): bool => is_array($r) && empty($r['_separator'])));
    }
}

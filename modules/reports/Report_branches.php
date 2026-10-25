<?php
/**
 * The branches side by side on a graphical report (#114; owner, 2026-10-25, on lmt's Transactions with Lokasyon: Lahat:
 * "pede ba na ma compare ko ito sa ibang branch??? kapag naka pili ang lahat. accumalated + yung isa isa branch").
 *
 * With every location chosen ("all") and two or more of the person's own locations that sell, the page keeps the
 * accumulated report exactly as it was and adds each branch. A branch's figures are the engine's own for that location,
 * the very figures the report shows when that branch is chosen (Report_page runs the engine once per branch; with the
 * roll-ups a run is a few milliseconds): the sales report for the figures every report shares (sales, transactions,
 * profit), and the page's own report where it splits its rows by branch (categories, items, ...: what sells where).
 *
 * Adding up, to the centavo (DECISIONS.md, "Branches side by side"): every figure of the branches plus "Other locations"
 * is the accumulated figure.
 * - Other locations: a location the person does not hold, or one deleted since it sold, is in the accumulated figure (as
 *   OSPOS adds every location) but never shown by name: their figures are added up into one, "Other locations".
 * - Rounding: the engine rounds a sum of sale prices once per figure (OSPOS's ROUND(SUM(...))), so where a quantity has
 *   decimals the locations' rounded figures can be a centavo off their rounded whole. That centavo goes to the largest
 *   branch (reconcile()). Whole quantities never round: on lmt every figure adds up as it is (none moved).
 * - Transactions: a sale is counted at every branch it has a line at (COUNT(DISTINCT sale_id) per location, as the
 *   report for one branch counts it), so a sale with items from two branches counts at both; totals()['mixed'] says how
 *   many more the branches count than the whole, and the page says why.
 *
 * Colours (skills/dataviz): a branch keeps its colour on every report and for everyone, by its place among the shop's
 * selling locations (not deleted, ever sold) in location id order, never by rank. slots() picks the validated slots for
 * that many branches: lines cross, so every pair of up to 4 colours clears the colour-blind and normal-vision floors
 * on the light and the dark card (validate_palette.js --pairs all); 5 to 8 take the 8 slots in order (adjacent pairs),
 * a 9th and later the grey of Other, their names in the legend and the table.
 */
final class Report_branches
{
    /** The graphical reports whose figures the engine has per location (taxes ignore the location in OSPOS, payments run for every location only, expenses have none) */
    public const REPORTS = ['sales', 'categories', 'items', 'suppliers', 'customers', 'employees', 'discounts', 'payments'];

    /** The reports whose own rows are split by branch (Report_dashboard's "by branch" card) */
    public const SPLIT = ['categories', 'items', 'suppliers', 'customers', 'employees', 'discounts'];

    /** The figures every branch has, from the sales report's summary */
    public const MONEY = ['subtotal', 'cost', 'profit'];

    /** Other locations have sold (a location not the person's, or deleted): their figures are in the accumulated ones */
    public readonly bool $hidden;

    /**
     * @param list<array{id: int, name: string, slot: int|string}> $branches the person's selling branches, in the shop's order
     * @param array<string, mixed> $all the accumulated sales answer (graphical_summary_sales, every location)
     * @param array<int, array<string, mixed>> $sales branch id => its sales answer
     * @param array<int, array<string, mixed>> $report branch id => its answer of the page's own report (SPLIT; else [])
     * @param list<array<string, mixed>> $other_sales the sales answer of each other location that has sold
     * @param list<array<string, mixed>> $other_report their answers of the page's own report (SPLIT; else [])
     */
    public function __construct(public readonly array $branches, private array $all, private array $sales, private array $report = [],
        private array $other_sales = [], private array $other_report = [])
    {
        $this->hidden = $other_sales !== [];
        $this->all = self::whole_counts($this->all);
        $this->sales = array_map([self::class, 'whole_counts'], $this->sales);
        $this->report = array_map([self::class, 'whole_counts'], $this->report);
        $this->other_sales = array_map([self::class, 'whole_counts'], $this->other_sales);
        $this->other_report = array_map([self::class, 'whole_counts'], $this->other_report);
    }

    /** The counts the engine writes at the quantity decimals, as OSPOS prints them (the sales of a day, a tax's sales) */
    public const COUNTS = ['sales', 'report_count'];

    /**
     * An answer with its counts as whole numbers: the engine gives a count at its column's scale, the shop's quantity
     * decimals (2 sales at 3 decimals: 2000)
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    public static function whole_counts(array $answer): array
    {
        foreach ($answer['columns'] ?? [] as $column) {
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
     * Which branches to show, from the locations
     * @param array<int|string, string> $held the person's own locations of the report's module (id => name; "all" skipped)
     * @param list<array{location_id: int|string, deleted: int|string}> $sold every location id a sale line has (deleted: 1
     *   also for an id no longer in stock_locations)
     * @return array{branches: list<array{id: int, name: string, slot: int|string}>, others: list<int>}|null the branches in
     *   the shop's order and the other locations that sold; null: fewer than 2 branches
     */
    public static function plan(array $held, array $sold): ?array
    {
        $selling = [];
        $sold_ids = [];
        foreach ($sold as $row) {
            $sold_ids[] = (int) $row['location_id'];
            if ((int) $row['deleted'] === 0) {
                $selling[] = (int) $row['location_id'];
            }
        }
        sort($selling);
        $slots = self::slots(count($selling));
        $branches = [];
        foreach ($selling as $i => $id) {
            if (isset($held[$id])) {
                $branches[] = ['id' => $id, 'name' => (string) $held[$id], 'slot' => $slots[$i] ?? 'other'];
            }
        }
        if (count($branches) < 2) {
            return null;
        }

        return ['branches' => $branches, 'others' => array_values(array_diff($sold_ids, array_column($branches, 'id')))];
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
     * The branches' parts of one accumulated figure, so that they and Other add up to it: what is left (the engine's
     * rounding of each location's sum) goes to the largest branch (by size; the first in the shop's order on a tie)
     * @param array<int, int> $parts branch id => its figure
     * @return array<int, int> the parts
     */
    public static function reconcile(int $all, array $parts, int $other = 0): array
    {
        $left = $all - $other - array_sum($parts);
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

    /** A branch's rows of the page's own report */
    public function report_rows(int $id): array
    {
        return self::rows($this->report[$id] ?? []);
    }

    /** The other locations' sales rows, all of them (a day each, a day once per location) */
    public function other_sales_rows(): array
    {
        return array_merge([], ...array_map(static fn (array $a): array => self::rows($a), $this->other_sales));
    }

    /** The other locations' rows of the page's own report, all of them */
    public function other_report_rows(): array
    {
        return array_merge([], ...array_map(static fn (array $a): array => self::rows($a), $this->other_report));
    }

    /**
     * Each branch's figures and the accumulated ones: sales (subtotal), cost, profit, transactions; Other locations when
     * they have any in the range; how many more sales the branches and Other count than the whole (a sale with lines at
     * two of them counts at both)
     * @return array{branches: list<array<string, mixed>>, other: ?array<string, mixed>, all: array<string, mixed>, mixed: int}
     */
    public function totals(): array
    {
        $summary = is_array($this->all['summary'] ?? null) ? $this->all['summary'] : [];
        $figures = [];
        $other = ['id' => null, 'slot' => 'other'];
        foreach (self::MONEY as $key) {
            $parts = [];
            foreach ($this->branches as $b) {
                $parts[$b['id']] = (int) ($this->sales[$b['id']]['summary'][$key] ?? 0);
            }
            $other[$key] = array_sum(array_map(static fn (array $a): int => (int) ($a['summary'][$key] ?? 0), $this->other_sales));
            $figures[$key] = self::reconcile((int) ($summary[$key] ?? 0), $parts, $other[$key]);
        }
        $counts = [];
        foreach ($this->branches as $b) {
            $counts[$b['id']] = self::count($this->sales_rows($b['id']));
        }
        $other['count'] = self::count($this->other_sales_rows());
        $all_count = self::count($this->all_rows());
        $out = [];
        foreach ($this->branches as $b) {
            $out[] = ['id' => $b['id'], 'name' => $b['name'], 'slot' => $b['slot'], 'subtotal' => $figures['subtotal'][$b['id']],
                'cost' => $figures['cost'][$b['id']], 'profit' => $figures['profit'][$b['id']], 'count' => $counts[$b['id']]];
        }
        $any = $other['subtotal'] !== 0 || $other['cost'] !== 0 || $other['profit'] !== 0 || $other['count'] !== 0;

        return ['branches' => $out, 'other' => $any ? $other : null,
            'all' => ['subtotal' => (int) ($summary['subtotal'] ?? 0), 'cost' => (int) ($summary['cost'] ?? 0), 'profit' => (int) ($summary['profit'] ?? 0), 'count' => $all_count],
            'mixed' => max(0, array_sum($counts) + $other['count'] - $all_count)];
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

<?php
/**
 * The expenses behind a sales or profit report's "After expenses" (#211; owner, 2026-11-02: "on the reports theres no
 * option to include the expenses???", then "kagaya ng tax na suggestive, gumawa den ng parang suggestive minus yung
 * expenses"; dialog: "Expenses get a branch"). Read from the shop's file, never stored:
 * - the expenses not deleted dated in the report's range, as the engine's Expenses report reads them (reports/rpos-report
 *   db.rs Range): whole days from the start day to the end day, or with the shop reporting by date and time from the
 *   start moment to the end moment, both included; so the figure is the Expenses report's "Amount in all" for the same
 *   dates;
 * - the whole shop (Stock location "All"): every expense, a branch's and the shop-wide ones; one branch: only the
 *   expenses recorded for that branch (an expense with no branch, every one from before #211, is the whole shop's and
 *   is never split by guess);
 * - the amount as recorded (what was paid); its tax is never added or taken off.
 * After expenses = Profit - Expenses, a guide as "After tax" is (never the two together), where Profit stays the
 * report's own (sales - cost, the tax never deducted).
 */
final class Report_expenses
{
    /** @param object $db modules/db Db (select / row / value) */
    public function __construct(private object $db)
    {
    }

    /**
     * The range condition on e.date: [sql, params] (the engine's Range: date-only hi exclusive at the day after the end)
     * @return array{0: string, 1: array<string, string>}
     */
    public static function range(string $start, string $end, bool $date_and_time): array
    {
        if ($date_and_time) {
            return ['e.date >= :exp_from AND e.date <= :exp_to', ['exp_from' => $start, 'exp_to' => $end]];
        }
        $next = (new DateTimeImmutable(substr($end, 0, 10)))->modify('+1 day')->format('Y-m-d');

        return ['e.date >= :exp_from AND e.date < :exp_to', ['exp_from' => substr($start, 0, 10), 'exp_to' => $next]];
    }

    /**
     * The expenses of the range: $location 'all' every one (a branch's and the shop-wide ones), a branch id only that
     * branch's
     * @return array{amount: int, count: int} amount in centavos
     */
    public function total(string $start, string $end, bool $date_and_time, string $location): array
    {
        [$range, $params] = self::range($start, $end, $date_and_time);
        if ($location !== 'all') {
            $range .= ' AND e.location_id = :exp_location';
            $params['exp_location'] = (int) $location;
        }
        $row = $this->db->row('SELECT COUNT(*) AS n, COALESCE(SUM(e.amount), 0) AS amount FROM {expenses} e WHERE e.deleted = 0 AND ' . $range, $params);

        return ['amount' => (int) ($row['amount'] ?? 0), 'count' => (int) ($row['n'] ?? 0)];
    }

    /**
     * The expenses of the range by branch: location id => amount (centavos), 0 for the shop-wide ones (no branch)
     * @return array<int, int>
     */
    public function by_branch(string $start, string $end, bool $date_and_time): array
    {
        [$range, $params] = self::range($start, $end, $date_and_time);
        $out = [];
        foreach ($this->db->select('SELECT COALESCE(e.location_id, 0) AS location_id, SUM(e.amount) AS amount FROM {expenses} e WHERE e.deleted = 0 AND ' . $range
            . ' GROUP BY COALESCE(e.location_id, 0) ORDER BY 1', $params) as $row) {
            $out[(int) $row['location_id']] = (int) $row['amount'];
        }

        return $out;
    }

    /**
     * An amount in centavos at a report column's scale (the engine writes money at its column's scale, 2 for the shops'
     * currency decimals): 12345 at scale 2 is 12345, at scale 3 123450
     */
    public static function at_scale(int $centavos, int $scale): int
    {
        return $scale >= 2 ? $centavos * 10 ** ($scale - 2) : intdiv($centavos, 10 ** (2 - $scale));
    }
}

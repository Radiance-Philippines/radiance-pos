<?php
require_once dirname(__DIR__, 2) . '/sales/Sales_print.php';
require_once dirname(__DIR__, 2) . '/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/Bir_period.php';

use Radiance\Money;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Voids;

/**
 * The sales side of the BIR forms (owner, 2026-10-25: "add BIR Forms", "POS books BIR asks for", "Tax return
 * worksheets"; #74), worked out from the saved sales: the BIR Sales Summary Report (RMO 24-2023 Annex E-1), the X and
 * Z readings (Annexes D-1, D-2), the Senior Citizen and PWD sales books (E-2, E-3) and the sales lines of the 2550Q
 * and 2551Q worksheets. Nothing is stored; every figure is read again from the sales, so an edited sale shows at once.
 *
 * What counts (as reports/Summary_payments and the cash-up): POS and invoice sales, and returns. A completed sale is a
 * SALE; a completed return is a RETURN (its amounts are negative as saved). A canceled (deleted) POS or invoice sale
 * whose void is recorded (rpos_voids, #86: every cancel since then) was a completed sale: a SALE on the day it was
 * rung, and a VOIDED on the day it was voided, which takes back what the sale added (its net in Voids, its VAT in
 * Other VAT adjustments, its VATable / exempt / zero-rated sales off that day's). A canceled sale without that record
 * (canceled before it existed, or canceled while suspended) is a VOID of the day it was rung, as before. Suspended
 * sales, quotes, work orders and canceled returns are left out. A sale belongs to the stock location of its first
 * line.
 *
 * Each sale, in centavos (INTERPRETATION, DECISIONS.md; BIR's own samples do not add up, spec 1.3/1.4):
 *   base        the lines' quantity x price, before discounts, rounded once for the sale
 *   discount    the lines' discounts (each rounded as the register rounds it, Cart::item_discount)
 *   vat         the VAT the receipt charged: its tax rows at a rate above 0 (Sales_print::bir, DECISIONS Q5)
 *   vatable / exempt / zero    the receipt's VAT block: VATable sales net of VAT, lines with no tax (and every line
 *               of an SC/PWD VAT-exempt sale), lines taxed at 0%
 *   exempt_vat  an SC/PWD VAT-exempt sale (an SC or PWD customer, no tax rows): the VAT its prices lost, the receipt's
 *               "VAT Exemption" line (Sales_print::bir)
 *   disc_vat    the VAT inside the discounts when prices include VAT (a discount of 11.20 on a 112.00 price holds 1.20)
 *   gross       the VAT-inclusive shelf value: base + exempt_vat + the VAT added on top of prices that exclude it
 *   disc_ex     the discount net of the VAT inside it (discount - disc_vat), so that
 *               gross - disc_ex - (vat + disc_vat + exempt_vat) = vatable + exempt + zero (net sales)
 * An SC/PWD sale is one whose customer is SC or PWD (customers.discount_code, as it is now: the sale itself does not
 * keep it). Here accumulated sales, the reset counter and the Z-counter are worked out from the whole history in the
 * file (see days()): the readings of a shop without a BIR machine, and of the days before its first one. A machine
 * keeps its own counters (Bir_machines, #86), and its readings use them.
 * Needs modules/db Db (pdo() for reading large ranges row by row).
 */
final class Bir_sales
{
    public const SALE = 'sale';
    public const VOID = 'void';
    public const RETURN = 'return';
    /** a recorded void, on the day it was voided (the class comment) */
    public const VOIDED = 'voided';

    /** 9,999,999,999.99: the 12 digits (2 of them decimals) the accumulated grand total holds (RMO 24-2023 Sec. IV) */
    public const GRAND_TOTAL_LIMIT = 1000000000000;

    private ?SqliteStore $store = null;
    private Shop $shop;

    /** @param array<string, string> $config the shop's settings */
    public function __construct(private object $db, private array $config)
    {
        $this->shop = new Shop($config);
    }

    // =========================================================================================================
    // Sales
    // =========================================================================================================

    /**
     * Every sale, void and return of the days $from..$to ('Y-m-d'), oldest first, worked out as the class comment says
     * @return list<array<string, mixed>>
     */
    public function sales(string $from, string $to, ?int $location = null): array
    {
        $range = ['from' => $from . ' 00:00:00', 'to' => Bir_period::next_day($to) . ' 00:00:00'];
        $sales = $this->read('s.sale_time >= :from AND s.sale_time < :to', 'xs.sale_time >= :from AND xs.sale_time < :to', $range, $location, true);

        return $this->with_voids($sales, $range, $location);
    }

    /**
     * The figures of these sales as they are saved now (any status, any type: what a machine keeps of an invoice when
     * it numbers it, #86), by sale id; a sale without lines is not there
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function by_ids(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            $in = implode(', ', $chunk);
            foreach ($this->read('s.sale_id IN (' . $in . ')', 'xs.sale_id IN (' . $in . ')', [], null, false) as $sale) {
                $out[$sale['id']] = $sale;
            }
        }

        return $out;
    }

    /**
     * The sales $where picks (on sales s; $where_x is the same on sales xs), oldest first, worked out as the class
     * comment says; $counted: only what the BIR forms count (POS and invoice sales and their voids, completed returns)
     * @return list<array<string, mixed>>
     */
    private function read(string $where, string $where_x, array $params, ?int $location, bool $counted): array
    {
        $taxes = [];
        foreach ($this->db->select(
            'SELECT st.sale_id,
                    SUM(CASE WHEN st.tax_rate > 0 AND st.tax_type = 0 THEN st.sale_tax_basis ELSE 0 END) AS inc_basis,
                    SUM(CASE WHEN st.tax_rate > 0 AND st.tax_type = 0 THEN st.sale_tax_amount ELSE 0 END) AS inc_amount,
                    SUM(CASE WHEN st.tax_rate > 0 AND st.tax_type != 0 THEN st.sale_tax_basis ELSE 0 END) AS exc_basis,
                    SUM(CASE WHEN st.tax_rate > 0 AND st.tax_type != 0 THEN st.sale_tax_amount ELSE 0 END) AS exc_amount,
                    COUNT(*) AS n
             FROM {sales_taxes} st JOIN {sales} s ON s.sale_id = st.sale_id
             WHERE ' . $where . '
             GROUP BY st.sale_id',
            $params
        ) as $row) {
            $taxes[(int) $row['sale_id']] = array_map('intval', $row);
        }

        $sales = [];
        $current = null;
        $finish = function (?array $sale) use (&$sales, $taxes, $location): void {
            if ($sale === null || ($location !== null && $sale['location'] !== $location)) {
                return;
            }
            $sales[] = $this->finish($sale, $taxes[$sale['id']] ?? null);
        };
        $sql = 'SELECT s.sale_id, s.sale_time, s.sale_status, s.sale_type, s.employee_id, s.customer_id, s.invoice_number,
                       c.discount_code, c.tax_id AS customer_tin, cp.first_name AS c_first, cp.last_name AS c_last,
                       ep.first_name AS e_first, ep.last_name AS e_last,
                       i.item_id, i.line, i.quantity_purchased AS q, i.item_unit_price AS p, i.discount AS d, i.discount_type AS dt, i.item_location AS loc,
                       t.n AS tax_n, t.taxed AS tax_taxed, t.inc AS tax_inc, t.exc AS tax_exc
                FROM {sales} s
                JOIN {sales_items} i ON i.sale_id = s.sale_id
                LEFT JOIN (SELECT x.sale_id, x.item_id, x.line, COUNT(*) AS n,
                                  SUM(CASE WHEN x.percent > 0 THEN 1 ELSE 0 END) AS taxed,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type = 0 THEN x.percent ELSE 0 END) AS inc,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type != 0 THEN x.percent ELSE 0 END) AS exc
                           FROM {sales_items_taxes} x JOIN {sales} xs ON xs.sale_id = x.sale_id
                           WHERE ' . $where_x . '
                           GROUP BY x.sale_id, x.item_id, x.line) t ON t.sale_id = i.sale_id AND t.item_id = i.item_id AND t.line = i.line
                LEFT JOIN {customers} c ON c.person_id = s.customer_id
                LEFT JOIN {people} cp ON cp.person_id = s.customer_id
                LEFT JOIN {people} ep ON ep.person_id = s.employee_id
                WHERE ' . $where . ($counted ? ' AND s.sale_status IN (0, 2) AND s.sale_type IN (0, 1, 4)
                  AND NOT (s.sale_status = 2 AND s.sale_type = 4)' : '') . '
                ORDER BY s.sale_time, s.sale_id, i.line';
        foreach ($this->stream($sql, $params) as $row) {
            $id = (int) $row['sale_id'];
            if ($current === null || $current['id'] !== $id) {
                $finish($current);
                $current = $this->start($row);
            }
            $this->add_line($current, $row);
        }
        $finish($current);

        return $sales;
    }

    /**
     * The recorded voids (#86) of a range's sales: a canceled sale with one is a SALE of the day it was rung, and each
     * void recorded in the range is a VOIDED of its own day (the class comment), under who voided it; oldest first
     */
    private function with_voids(array $sales, array $range, ?int $location): array
    {
        if (!Voids::ready($this->db)) {
            return $sales;
        }
        // the latest void of a sale that was completed, while the sale is still canceled (a restored sale is not void)
        $latest = 'v.was_status = 0 AND v.void_id = (SELECT MAX(w.void_id) FROM {rpos_voids} w WHERE w.sale_id = v.sale_id)
                   AND EXISTS (SELECT 1 FROM {sales} vs WHERE vs.sale_id = v.sale_id AND vs.sale_status = 2 AND vs.sale_type IN (0, 1))';
        $canceled = [];
        foreach ($sales as $i => $sale) {
            if ($sale['kind'] === self::VOID) {
                $canceled[$sale['id']] = $i;
            }
        }
        foreach (array_chunk(array_keys($canceled), 500) as $chunk) {
            foreach ($this->db->select('SELECT v.sale_id FROM {rpos_voids} v WHERE v.sale_id IN (' . implode(', ', $chunk) . ') AND ' . $latest) as $row) {
                $sales[$canceled[(int) $row['sale_id']]]['kind'] = self::SALE;
            }
        }
        $voids = $this->db->select(
            'SELECT v.sale_id, v.voided_at, v.voided_by, p.first_name, p.last_name FROM {rpos_voids} v LEFT JOIN {people} p ON p.person_id = v.voided_by
             WHERE v.voided_at >= :from AND v.voided_at < :to AND ' . $latest . ' ORDER BY v.voided_at, v.void_id',
            $range
        );
        if ($voids === []) {
            return $sales;
        }
        $figures = $this->by_ids(array_map(static fn (array $v): int => (int) $v['sale_id'], $voids));
        foreach ($voids as $v) {
            $sale = $figures[(int) $v['sale_id']] ?? null;
            if ($sale === null || ($location !== null && $sale['location'] !== $location)) {
                continue;
            }
            $sales[] = ['kind' => self::VOIDED, 'time' => (string) $v['voided_at'], 'day' => substr((string) $v['voided_at'], 0, 10),
                'employee_id' => (int) $v['voided_by'], 'cashier' => trim($v['first_name'] . ' ' . $v['last_name'])] + $sale;
        }
        usort($sales, static fn (array $a, array $b): int => [$a['time'], $a['id'], $a['kind'] === self::VOIDED] <=> [$b['time'], $b['id'], $b['kind'] === self::VOIDED]);

        return $sales;
    }

    /** A sale's header as the first of its line rows gives it */
    private function start(array $row): array
    {
        $code = strtoupper(trim((string) ($row['discount_code'] ?? '')));
        $status = (int) $row['sale_status'];
        $type = (int) $row['sale_type'];

        return [
            'id' => (int) $row['sale_id'],
            'time' => (string) $row['sale_time'],
            'day' => substr((string) $row['sale_time'], 0, 10),
            'kind' => $status === 2 ? self::VOID : ($type === 4 ? self::RETURN : self::SALE),
            'canceled' => $status === 2,
            'number' => 'POS ' . (int) $row['sale_id'],
            'invoice_number' => $row['invoice_number'] !== null ? (string) $row['invoice_number'] : '',
            'employee_id' => (int) $row['employee_id'],
            'cashier' => trim($row['e_first'] . ' ' . $row['e_last']),
            'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
            'customer' => $row['customer_id'] !== null ? trim($row['c_first'] . ' ' . $row['c_last']) : '',
            'customer_tin' => trim((string) ($row['customer_tin'] ?? '')),
            'code' => in_array($code, ['SC', 'PWD'], true) ? $code : '',
            'location' => (int) $row['loc'],
            // working sums: scale 5 (quantity thousandths x price centavos) unless named _c (centavos)
            'base5' => 0, 'disc_c' => 0, 'none5' => 0, 'zero5' => 0, 'disc_vat5' => 0,
            'disc20_c' => 0, 'disc5_c' => 0, 'odd_discount' => false, 'lines' => 0,
        ];
    }

    private function add_line(array &$sale, array $row): void
    {
        $q = (int) $row['q'];
        $g5 = $q * (int) $row['p'];
        $d = (int) $row['d'];
        $percent = (int) $row['dt'] === 0;
        $disc = $percent ? Money::round_div($g5 * $d, 10000000) : Money::round_div($q * $d, 1000);
        $net5 = $g5 - $disc * 1000;
        $sale['base5'] += $g5;
        $sale['disc_c'] += $disc;
        $sale['lines']++;
        if ($disc !== 0) {
            // the SC/PWD books' 5% (basic necessities) and 20% columns: by the line's own percent
            if ($percent && $d === 500) {
                $sale['disc5_c'] += $disc;
            } else {
                $sale['disc20_c'] += $disc;
                $sale['odd_discount'] = $sale['odd_discount'] || !$percent || $d !== 2000;
            }
        }
        if ($row['tax_n'] === null || (int) $row['tax_n'] === 0) {
            $sale['none5'] += $net5;
        } elseif ((int) $row['tax_taxed'] === 0) {
            $sale['zero5'] += $net5;
        } else {
            $rate = (int) $row['tax_inc']; // ten-thousandths of a percent (12% = 120000)
            if ($rate > 0 && $disc !== 0) {
                $sale['disc_vat5'] += Money::round_div($disc * 1000 * $rate, 1000000 + $rate);
            }
        }
    }

    /** The sale's figures in centavos (the class comment), once its lines are read */
    private function finish(array $sale, ?array $tax): array
    {
        $inc_vat = Money::round_div($tax['inc_amount'] ?? 0, 100);
        $exc_vat = Money::round_div($tax['exc_amount'] ?? 0, 100);
        $base = Money::round_div($sale['base5'], 1000);
        $exempt_vat = 0;
        if ($sale['code'] !== '' && ($tax['n'] ?? 0) === 0 && $sale['kind'] !== self::RETURN) {
            $exempt_vat = $this->exemption($sale['id'], $sale['customer_id']);
        }
        $disc_vat = Money::round_div($sale['disc_vat5'], 1000);
        $out = [
            'id' => $sale['id'], 'time' => $sale['time'], 'day' => $sale['day'], 'kind' => $sale['kind'], 'canceled' => $sale['canceled'],
            'number' => $sale['number'], 'invoice_number' => $sale['invoice_number'],
            'employee_id' => $sale['employee_id'], 'cashier' => $sale['cashier'],
            'customer_id' => $sale['customer_id'], 'customer' => $sale['customer'], 'customer_tin' => $sale['customer_tin'],
            'code' => $sale['code'], 'location' => $sale['location'],
            'base' => $base,
            'discount' => $sale['disc_c'],
            'disc20' => $sale['disc20_c'],
            'disc5' => $sale['disc5_c'],
            'odd_discount' => $sale['odd_discount'],
            'vat' => $inc_vat + $exc_vat,
            'vatable' => Money::round_div($tax['inc_basis'] ?? 0, 100) - $inc_vat + Money::round_div($tax['exc_basis'] ?? 0, 100),
            'exempt' => Money::round_div($sale['none5'], 1000),
            'zero' => Money::round_div($sale['zero5'], 1000),
            'exempt_sale' => $sale['code'] !== '' && ($tax['n'] ?? 0) === 0,
            'exempt_vat' => $exempt_vat,
            'disc_vat' => $disc_vat,
            'gross' => $base + $exc_vat + $exempt_vat,
            'disc_ex' => $sale['disc_c'] - $disc_vat,
            // what the customer owed (before cash rounding): the price after discounts, plus VAT added on top
            'amount' => $base - $sale['disc_c'] + $exc_vat,
        ];
        // net sales (net of VAT), the identity the books rest on; vatable + exempt + zero equals it but for a rounding
        // of fractional quantities (shown on the page when it is not 0)
        $out['net'] = $out['amount'] - $out['vat'];

        return $out;
    }

    /** The receipt's "VAT Exemption" of an SC/PWD VAT-exempt sale (Sales_print::bir, the same figure) */
    private function exemption(int $sale_id, ?int $customer_id): int
    {
        $this->store ??= new SqliteStore($this->db);
        $bir = Sales_print::bir($this->store, $this->shop, $sale_id, ['customer_id' => $customer_id, 'total' => Num::zero(), 'discount' => Num::zero()], true);

        return $bir['vat_exemption']->to_scaled(2);
    }

    // =========================================================================================================
    // Days: the BIR Sales Summary Report (E-1) and the Z-Reading
    // =========================================================================================================

    /**
     * One row per day with transactions (sales, voids or returns), $from..$to, in Annex E-1's columns (centavos;
     * null = BIR asks for it, radiance-pos does not record it):
     *   beg_si / end_si, acc_end [4], acc_beg [5], manual (Sales Issued w/ Manual SI/OR: null), gross [6], vatable [7],
     *   vat [8] (VAT before adjustments), exempt [9], zero [10], sc_disc [11], pwd_disc [12], naac_disc / sp_disc
     *   (null), other_disc [13], returns [14], voids [15], deductions [16], sc_vat [17], pwd_vat [18], other_vat [19],
     *   return_vat [20], others_vat [21], vat_adjustment [22], vat_payable [23], net [24], overrun / income [25]/[26]
     *   (null: BIR does not define them), reset [27], z [28], beg_void / end_void, beg_return / end_return, residual
     * The grand total and the Z-counter start from the whole history before $from (accumulated()).
     * @return list<array<string, mixed>>
     */
    public function days(string $from, string $to, ?int $location = null, ?array $sales = null): array
    {
        $sales ??= $this->sales($from, $to, $location);
        [$accumulated, $z] = $this->accumulated($from, $location);
        $by_day = [];
        foreach ($sales as $sale) {
            $by_day[$sale['day']][] = $sale;
        }
        ksort($by_day);
        $rows = [];
        foreach ($by_day as $day => $list) {
            $row = self::day_row($day, $list);
            $z++;
            $row['acc_beg'] = $accumulated;
            $accumulated += $row['gross'];
            $row['acc_end'] = $accumulated;
            $row['reset'] = intdiv($accumulated, self::GRAND_TOTAL_LIMIT);
            $row['z'] = $z;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The E-1 columns of one day's sales (days()), without the history columns. The first and last numbers are by
     * 'seq' when the sales carry one (a machine's own numbers, Bir_machines), else by sale id.
     */
    public static function day_row(string $day, array $sales): array
    {
        $r = ['day' => $day, 'gross' => 0, 'vatable' => 0, 'vat' => 0, 'exempt' => 0, 'zero' => 0, 'sc_disc' => 0, 'pwd_disc' => 0, 'other_disc' => 0,
            'returns' => 0, 'voids' => 0, 'sc_vat' => 0, 'pwd_vat' => 0, 'other_vat' => 0, 'return_vat' => 0, 'others_vat' => 0,
            'manual' => null, 'naac_disc' => null, 'sp_disc' => null, 'overrun' => null, 'income' => null,
            'beg_si' => null, 'end_si' => null, 'beg_void' => null, 'end_void' => null, 'beg_return' => null, 'end_return' => null,
            'sales' => 0, 'void_count' => 0, 'return_count' => 0];
        $first = static function (?array $cur, array $sale, bool $last): array {
            if ($cur === null) {
                return $sale;
            }
            $a = $sale['seq'] ?? $sale['id'];
            $b = $cur['seq'] ?? $cur['id'];

            return ($last ? $a > $b : $a < $b) ? $sale : $cur;
        };
        $si = [null, null];
        $void = [null, null];
        $ret = [null, null];
        foreach ($sales as $s) {
            $all_vat = $s['vat'] + $s['disc_vat'] + $s['exempt_vat'];
            if ($s['kind'] === self::VOIDED) {
                // what the voided sale added on the day it was rung, taken back: its net and the VAT it charged
                $r['voids'] += $s['net'];
                $r['others_vat'] += $s['vat'];
                $r['vatable'] -= $s['vatable'];
                $r['exempt'] -= $s['exempt'];
                $r['zero'] -= $s['zero'];
                $r['void_count']++;
                $void = [$first($void[0], $s, false), $first($void[1], $s, true)];
                continue;
            }
            if ($s['kind'] === self::RETURN) {
                $r['returns'] += -$s['net'];
                $r['return_vat'] += -$s['vat'];
                $r['vatable'] += $s['vatable'];
                $r['exempt'] += $s['exempt'];
                $r['zero'] += $s['zero'];
                $r['return_count']++;
                $ret = [$first($ret[0], $s, false), $first($ret[1], $s, true)];
                continue;
            }
            $r['gross'] += $s['gross'];
            $r['vat'] += $all_vat;
            $si = [$first($si[0], $s, false), $first($si[1], $s, true)];
            if ($s['kind'] === self::VOID) {
                $r['voids'] += $s['gross'] - $all_vat;
                $r['others_vat'] += $all_vat;
                $r['void_count']++;
                $void = [$first($void[0], $s, false), $first($void[1], $s, true)];
                continue;
            }
            $r['sales']++;
            $r['vatable'] += $s['vatable'];
            $r['exempt'] += $s['exempt'];
            $r['zero'] += $s['zero'];
            $key = match ($s['code']) {
                'SC' => 'sc',
                'PWD' => 'pwd',
                default => 'other',
            };
            $r[$key . '_disc'] += $s['disc_ex'];
            $r[$key . '_vat'] += $s['disc_vat'] + $s['exempt_vat'];
        }
        $r['beg_si'] = $si[0]['number'] ?? null;
        $r['end_si'] = $si[1]['number'] ?? null;
        $r['beg_void'] = $void[0]['number'] ?? null;
        $r['end_void'] = $void[1]['number'] ?? null;
        $r['beg_return'] = $ret[0]['number'] ?? null;
        $r['end_return'] = $ret[1]['number'] ?? null;
        $r['deductions'] = $r['sc_disc'] + $r['pwd_disc'] + $r['other_disc'] + $r['returns'] + $r['voids'];
        $r['vat_adjustment'] = $r['sc_vat'] + $r['pwd_vat'] + $r['other_vat'] + $r['return_vat'] + $r['others_vat'];
        $r['vat_payable'] = $r['vat'] - $r['vat_adjustment'];
        $r['net'] = $r['gross'] - $r['deductions'] - $r['vat'];
        // fractional quantities can leave a centavo between the receipt's VAT block and net sales
        $r['residual'] = $r['net'] - ($r['vatable'] + $r['exempt'] + $r['zero']);

        return $r;
    }

    /**
     * The history before $from: [accumulated grand total sales (gross, centavos), Z-counter (days with transactions)].
     * Read in SQL with the same rounding as sales() (each sale's base rounded once, the VAT added on top per sale),
     * plus the VAT exemption of the SC/PWD VAT-exempt sales among them.
     * @return array{0: int, 1: int}
     */
    public function accumulated(string $from, ?int $location = null): array
    {
        $params = ['from' => $from . ' 00:00:00'];
        $where = 's.sale_time < :from AND s.sale_status IN (0, 2) AND s.sale_type IN (0, 1)';
        if ($location !== null) {
            $where .= ' AND (SELECT i2.item_location FROM {sales_items} i2 WHERE i2.sale_id = s.sale_id ORDER BY i2.line LIMIT 1) = :location';
            $params['location'] = $location;
        }
        $round = static fn (string $x, int $by): string => "CASE WHEN $x >= 0 THEN ($x + " . intdiv($by, 2) . ") / $by ELSE -((" . intdiv($by, 2) . " - $x) / $by) END";
        $base = (int) $this->db->value(
            'SELECT COALESCE(SUM(' . $round('g', 1000) . '), 0) FROM (SELECT s.sale_id, SUM(i.quantity_purchased * i.item_unit_price) AS g
             FROM {sales} s JOIN {sales_items} i ON i.sale_id = s.sale_id WHERE ' . $where . ' GROUP BY s.sale_id)',
            $params
        );
        $added = (int) $this->db->value(
            'SELECT COALESCE(SUM(' . $round('a', 100) . '), 0) FROM (SELECT s.sale_id, SUM(st.sale_tax_amount) AS a
             FROM {sales} s JOIN {sales_taxes} st ON st.sale_id = s.sale_id
             WHERE ' . $where . ' AND st.tax_rate > 0 AND st.tax_type != 0 AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id) GROUP BY s.sale_id)',
            $params
        );
        $exemption = 0;
        foreach ($this->db->select(
            "SELECT s.sale_id, s.customer_id FROM {sales} s JOIN {customers} c ON c.person_id = s.customer_id
             WHERE $where AND UPPER(TRIM(c.discount_code)) IN ('SC', 'PWD')
               AND NOT EXISTS (SELECT 1 FROM {sales_taxes} st WHERE st.sale_id = s.sale_id)
               AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)",
            $params
        ) as $row) {
            $exemption += $this->exemption((int) $row['sale_id'], (int) $row['customer_id']);
        }
        $at = $location !== null ? ' AND (SELECT i2.item_location FROM {sales_items} i2 WHERE i2.sale_id = s.sale_id ORDER BY i2.line LIMIT 1) = :location' : '';
        $z_where = 's.sale_time < :from AND ((s.sale_status = 0 AND s.sale_type IN (0, 1, 4)) OR (s.sale_status = 2 AND s.sale_type IN (0, 1)))' . $at;
        // a day with nothing but a recorded void is a day with transactions too (#86)
        $void_days = Voids::ready($this->db)
            ? ' UNION SELECT substr(v.voided_at, 1, 10) FROM {rpos_voids} v JOIN {sales} s ON s.sale_id = v.sale_id
                WHERE v.voided_at < :from AND v.was_status = 0 AND s.sale_status = 2 AND s.sale_type IN (0, 1)
                  AND v.void_id = (SELECT MAX(w.void_id) FROM {rpos_voids} w WHERE w.sale_id = v.sale_id)
                  AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)' . $at
            : '';
        $z = (int) $this->db->value(
            'SELECT COUNT(*) FROM (SELECT substr(s.sale_time, 1, 10) FROM {sales} s WHERE ' . $z_where . ' AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)' . $void_days . ')',
            $params
        );

        return [$base + $added + $exemption, $z];
    }

    // =========================================================================================================
    // Payments and cash-ups: the readings' TRANSACTION SUMMARY
    // =========================================================================================================

    /**
     * What was paid on these sales and returns, by payment type (payment less change, as the cash-up and the payments
     * report count it; "Cash Adjustment" is the cash rounding), in centavos; voids and canceled sales are left out.
     * Every type is its own line under its own name (a new one, such as "Withholding Tax", too).
     * @param list<array> $sales sales()
     * @return array<string, int> payment type => centavos, in the order first paid
     */
    public function payments(array $sales): array
    {
        $ids = [];
        foreach ($sales as $s) {
            if ($s['kind'] !== self::VOID && $s['kind'] !== self::VOIDED && empty($s['canceled'])) {
                $ids[] = (int) $s['id'];
            }
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->select(
                'SELECT payment_type, SUM(payment_amount - cash_refund) AS amount, MIN(payment_id) AS first FROM {sales_payments}
                 WHERE sale_id IN (' . implode(', ', array_map('intval', $chunk)) . ') GROUP BY payment_type ORDER BY first',
                []
            ) as $row) {
                $type = (string) $row['payment_type'];
                // a gift card payment is saved as "Gift Card:<number>": one line for all gift cards
                if (str_starts_with($type, \Radiance\Pos\Payment::GIFT_CARD)) {
                    $type = \Radiance\Pos\Payment::GIFT_CARD;
                }
                $out[$type] = ($out[$type] ?? 0) + (int) $row['amount'];
            }
        }

        return $out;
    }

    /**
     * The cash-ups opened on $day (Cashups: the shop's own drawer counts; they are not kept per stock location), those
     * opened by $employee_id only when given, each with what its drawer should hold (Cashup_store::closing, the cash-up's
     * own arithmetic: opening fund + in/out + cash payments - cash expenses; cards; checks) beside what was saved
     * @return list<array<string, int|string>>
     */
    public function cashups(string $day, ?int $employee_id = null): array
    {
        return $this->cashups_between($day . ' 00:00:00', Bir_period::next_day($day) . ' 00:00:00', $employee_id);
    }

    /** cashups() for the ones opened from $from up to (not including) $to, times 'Y-m-d H:i:s' (a machine's Z, #86) */
    public function cashups_between(string $from, string $to, ?int $employee_id = null): array
    {
        $store = new Cashup_store($this->db);
        $with_time = trim((string) ($this->config['date_or_time_format'] ?? '')) !== '';
        $sql = 'SELECT * FROM {cash_up} WHERE deleted = 0 AND open_date >= :from AND open_date < :to' . ($employee_id !== null ? ' AND open_employee_id = :employee' : '') . ' ORDER BY open_date, cashup_id';
        $params = ['from' => $from, 'to' => $to] + ($employee_id !== null ? ['employee' => $employee_id] : []);
        $out = [];
        foreach ($this->db->select($sql, $params) as $c) {
            $closed = Cashup_store::is_open($c) ? null : (string) ($c['close_date'] ?? '');
            $expected = $closed !== null && $closed !== '' ? $store->closing($c, $closed, $with_time) : null;
            $out[] = [
                'id' => (int) $c['cashup_id'],
                'open_date' => (string) $c['open_date'],
                'close_date' => $closed ?? '',
                'opening' => (int) $c['open_amount_cash'],
                'transfer' => (int) $c['transfer_amount_cash'],
                'cash' => (int) $c['closed_amount_cash'],
                'card' => (int) $c['closed_amount_card'],
                'check' => (int) $c['closed_amount_check'],
                'counted' => $closed !== null,
                'cash_payments' => $expected['cash_sales'] ?? 0,
                'cash_expenses' => $expected['cash_expenses'] ?? 0,
                'card_payments' => $expected['closed_amount_card'] ?? 0,
                'check_payments' => $expected['closed_amount_check'] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * The TRANSACTION SUMMARY of the readings from cash-ups (cashups()): Cash In Drawer, CHEQUE, CREDIT CARD as saved,
     * Opening Fund, Less Withdrawal (the cash expenses less any cash put in: In/Out Cash), Payments Received (cash,
     * card and check payments over each cash-up's days) and SHORT/OVER = drawer - (opening - withdrawal + payments)
     * (Annex D-1's arithmetic, spec 1.2); null when no cash-up of the day was closed
     */
    public static function drawer(array $cashups): ?array
    {
        $closed = array_values(array_filter($cashups, static fn (array $c): bool => $c['counted']));
        if ($closed === []) {
            return null;
        }
        $d = ['cash' => 0, 'check' => 0, 'card' => 0, 'opening' => 0, 'withdrawal' => 0, 'payments' => 0];
        foreach ($closed as $c) {
            $d['cash'] += $c['cash'];
            $d['check'] += $c['check'];
            $d['card'] += $c['card'];
            $d['opening'] += $c['opening'];
            $d['withdrawal'] += $c['cash_expenses'] - $c['transfer'];
            $d['payments'] += $c['cash_payments'] + $c['card_payments'] + $c['check_payments'];
        }
        $d['short_over'] = ($d['cash'] + $d['check'] + $d['card']) - ($d['opening'] - $d['withdrawal'] + $d['payments']);
        $d['count'] = count($closed);

        return $d;
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /** A large read row by row (a quarter of a busy shop is tens of thousands of lines) */
    private function stream(string $sql, array $params): Generator
    {
        $statement = $this->db->pdo()->prepare(Db::sql($sql));
        foreach ($params as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
        $statement->closeCursor();
    }
}

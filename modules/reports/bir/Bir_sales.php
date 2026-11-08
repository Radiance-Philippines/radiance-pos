<?php
require_once dirname(__DIR__, 2) . '/sales/Sales_print.php';
require_once dirname(__DIR__, 2) . '/cashups/lib/Cashup_store.php';
require_once __DIR__ . '/Bir_period.php';
require_once __DIR__ . '/Bir_days.php';

use Radiance\Money;
use Radiance\Pos\DiscountBuyer;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Voids;

/**
 * The sales side of the BIR forms (owner, 2026-10-25: "add BIR Forms", "POS books BIR asks for", "Tax return
 * worksheets"; #74), worked out from the saved sales: the BIR Sales Summary Report (RMO 24-2023 Annex E-1), the X and
 * Z readings (Annexes D-1, D-2), the Senior Citizen, PWD, National Athletes and Coaches and Solo Parent sales books
 * (E-2 to E-5) and the sales lines of the 2550Q and 2551Q worksheets. Nothing is stored; every figure is read again
 * from the sales, so an edited sale shows at once.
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
 *               of an SC/PWD/Solo Parent VAT-exempt sale), lines taxed at 0%
 *   exempt_vat  a VAT-exempt sale (an SC, PWD or Solo Parent buyer, no tax rows): the VAT its prices lost, the
 *               receipt's "VAT Exemption" line (Sales_print::bir); an NAAC sale keeps its VAT (RR 13-2020)
 *   disc_vat    the VAT inside the discounts when prices include VAT (a discount of 11.20 on a 112.00 price holds 1.20)
 *   gross       the VAT-inclusive shelf value: base + exempt_vat + the VAT added on top of prices that exclude it
 *   disc_ex     the discount net of the VAT inside it (discount - disc_vat), so that
 *               gross - disc_ex - (vat + disc_vat + exempt_vat) = vatable + exempt + zero (net sales)
 * A special-discount sale (SC, PWD, NAAC, Solo Parent) is one with a buyer record (rpos_discount_buyers, #85: the
 * code, ID number, name and TIN the cashier confirmed, kept since migrations/0009); a sale from before that, without
 * one, is one whose customer has the code now (customers.discount_code: the sale itself did not keep it), with no ID
 * number.
 * Which lines the special discount was on (#99): a special sale whose code did not cover every line kept how each item
 * was rung (rpos_sale_coverage): only the lines it covered are the special sale ('special': the books E-2 to E-5 list
 * those, E-1's SC / PWD / NAAC / Solo Parent columns take their discount), the others are ordinary sales (their VAT
 * stays VATable, a discount on them is an ordinary one: 'odisc_ex' / 'odisc_vat', E-1 [13] and [19]). A sale that kept
 * none had every line covered (every sale before #99): 'special' is then the whole sale, and nothing moves.
 * Here accumulated sales, the reset counter and the Z-counter are worked out from the whole history in the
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
    /** The shop's today ('Y-m-d') for what is kept of the closed days (Bir_days); null: the clock's */
    public ?string $today = null;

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

        // how a special sale's items were rung (#99; a shop file without migration 0015 has none)
        $rung = SqliteStore::coverage_ready($this->db);
        $rung_columns = $rung ? 'cv.covered AS cv_covered, cv.vat_exempt AS cv_exempt, cv.code AS cv_code' : 'NULL AS cv_covered, NULL AS cv_exempt, NULL AS cv_code';
        $rung_join = $rung ? 'LEFT JOIN {rpos_sale_coverage} cv ON cv.sale_id = i.sale_id AND cv.item_id = i.item_id' : '';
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
                       b.code AS b_code, b.id_number AS b_id, b.name AS b_name, b.tin AS b_tin, b.child_name AS b_child, b.child_birth_date AS b_child_birth,
                       i.item_id, i.line, i.quantity_purchased AS q, i.item_unit_price AS p, i.discount AS d, i.discount_type AS dt, i.item_location AS loc,
                       t.n AS tax_n, t.taxed AS tax_taxed, t.inc AS tax_inc, t.exc AS tax_exc, t.inc_amt AS tax_inc_amt, t.exc_amt AS tax_exc_amt,
                       ' . $rung_columns . '
                FROM {sales} s
                JOIN {sales_items} i ON i.sale_id = s.sale_id
                LEFT JOIN (SELECT x.sale_id, x.item_id, x.line, COUNT(*) AS n,
                                  SUM(CASE WHEN x.percent > 0 THEN 1 ELSE 0 END) AS taxed,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type = 0 THEN x.percent ELSE 0 END) AS inc,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type != 0 THEN x.percent ELSE 0 END) AS exc,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type = 0 THEN x.item_tax_amount ELSE 0 END) AS inc_amt,
                                  SUM(CASE WHEN x.percent > 0 AND x.tax_type != 0 THEN x.item_tax_amount ELSE 0 END) AS exc_amt
                           FROM {sales_items_taxes} x JOIN {sales} xs ON xs.sale_id = x.sale_id
                           WHERE ' . $where_x . '
                           GROUP BY x.sale_id, x.item_id, x.line) t ON t.sale_id = i.sale_id AND t.item_id = i.item_id AND t.line = i.line
                LEFT JOIN {customers} c ON c.person_id = s.customer_id
                LEFT JOIN {people} cp ON cp.person_id = s.customer_id
                LEFT JOIN {people} ep ON ep.person_id = s.employee_id
                LEFT JOIN {rpos_discount_buyers} b ON b.sale_id = s.sale_id
                ' . $rung_join . '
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

    /**
     * A sale's header as the first of its line rows gives it; the buyer from the sale's record, else (a sale from
     * before the records) the customer as they are now, with no ID number
     */
    private function start(array $row): array
    {
        $recorded = $row['b_code'] !== null;
        // the buyer record's code, else the code the sale's lines were rung with (#99), else the customer's now
        $code = DiscountBuyer::code($recorded ? (string) $row['b_code'] : ($row['cv_code'] ?? ($row['discount_code'] ?? null)));
        $status = (int) $row['sale_status'];
        $type = (int) $row['sale_type'];
        $customer = $row['customer_id'] !== null ? trim($row['c_first'] . ' ' . $row['c_last']) : '';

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
            'customer' => $customer,
            'customer_tin' => trim((string) ($row['customer_tin'] ?? '')),
            'code' => $code,
            'recorded' => $recorded,
            'buyer' => $recorded ? (string) $row['b_name'] : $customer,
            'buyer_id' => $recorded ? (string) $row['b_id'] : null,
            'buyer_tin' => $recorded ? (string) $row['b_tin'] : trim((string) ($row['customer_tin'] ?? '')),
            'child' => $recorded ? (string) $row['b_child'] : '',
            'child_birth' => $recorded ? (string) $row['b_child_birth'] : '',
            'location' => (int) $row['loc'],
            // working sums: scale 5 (quantity thousandths x price centavos) unless named _c (centavos)
            'base5' => 0, 'disc_c' => 0, 'none5' => 0, 'zero5' => 0, 'disc_vat5' => 0,
            'disc20_c' => 0, 'disc5_c' => 0, 'odd_discount' => false, 'lines' => 0,
            // #99: the same sums over the lines the special discount covered (s_: every line of a sale that kept no
            // coverage), the VAT the covered lines were charged (item tax rows, scale 4), and whether the sale kept any
            'rung' => false, 'rung_exempt' => false,
            's_base5' => 0, 's_disc_c' => 0, 's_disc_vat5' => 0, 's_disc20_c' => 0, 's_disc5_c' => 0, 's_odd' => false, 's_lines' => 0,
            's_inc_amt' => 0, 's_exc_amt' => 0,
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
        // a line of a sale that kept how its items were rung (#99): covered or not; else covered, as before
        $covered = $row['cv_covered'] === null || (int) $row['cv_covered'] === 1;
        if ($row['cv_covered'] !== null) {
            $sale['rung'] = true;
            $sale['rung_exempt'] = $sale['rung_exempt'] || (int) $row['cv_exempt'] === 1;
        }
        $sale['base5'] += $g5;
        $sale['disc_c'] += $disc;
        $sale['lines']++;
        // the SC/PWD books' 5% (basic necessities) and 20% columns: by the line's own percent; a line not at the
        // buyer's own percent (20%, Solo Parent 10%) is remarked in the books
        $five = $disc !== 0 && $percent && $d === 500 && $sale['code'] !== 'SP';
        $odd = $disc !== 0 && !$five && (!$percent || $d !== (DiscountBuyer::PERCENT[$sale['code']] ?? 2000));
        if ($disc !== 0) {
            $sale[$five ? 'disc5_c' : 'disc20_c'] += $disc;
            $sale['odd_discount'] = $sale['odd_discount'] || $odd;
        }
        $disc_vat5 = 0;
        if ($row['tax_n'] === null || (int) $row['tax_n'] === 0) {
            $sale['none5'] += $net5;
        } elseif ((int) $row['tax_taxed'] === 0) {
            $sale['zero5'] += $net5;
        } else {
            $rate = (int) $row['tax_inc']; // ten-thousandths of a percent (12% = 120000)
            if ($rate > 0 && $disc !== 0) {
                $disc_vat5 = Money::round_div($disc * 1000 * $rate, 1000000 + $rate);
                $sale['disc_vat5'] += $disc_vat5;
            }
        }
        if ($covered) {
            $sale['s_base5'] += $g5;
            $sale['s_disc_c'] += $disc;
            $sale['s_disc_vat5'] += $disc_vat5;
            $sale['s_lines']++;
            $sale['s_inc_amt'] += (int) ($row['tax_inc_amt'] ?? 0);
            $sale['s_exc_amt'] += (int) ($row['tax_exc_amt'] ?? 0);
            if ($disc !== 0) {
                $sale[$five ? 's_disc5_c' : 's_disc20_c'] += $disc;
                $sale['s_odd'] = $sale['s_odd'] || $odd;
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
        // a sale that kept how its lines were rung (#99) was exempt when some line was rung so
        $exempt_sale = $sale['rung'] ? $sale['rung_exempt'] : DiscountBuyer::vat_exempt($sale['code']) && ($tax['n'] ?? 0) === 0;
        if ($exempt_sale && $sale['kind'] !== self::RETURN) {
            $exempt_vat = $this->exemption($sale['id'], $sale['customer_id']);
        }
        $disc_vat = Money::round_div($sale['disc_vat5'], 1000);
        $out = [
            'id' => $sale['id'], 'time' => $sale['time'], 'day' => $sale['day'], 'kind' => $sale['kind'], 'canceled' => $sale['canceled'],
            'number' => $sale['number'], 'invoice_number' => $sale['invoice_number'],
            'employee_id' => $sale['employee_id'], 'cashier' => $sale['cashier'],
            'customer_id' => $sale['customer_id'], 'customer' => $sale['customer'], 'customer_tin' => $sale['customer_tin'],
            'code' => $sale['code'], 'recorded' => $sale['recorded'], 'buyer' => $sale['buyer'], 'buyer_id' => $sale['buyer_id'],
            'buyer_tin' => $sale['buyer_tin'], 'child' => $sale['child'], 'child_birth' => $sale['child_birth'], 'location' => $sale['location'],
            'base' => $base,
            'discount' => $sale['disc_c'],
            'disc20' => $sale['disc20_c'],
            'disc5' => $sale['disc5_c'],
            'odd_discount' => $sale['odd_discount'],
            'vat' => $inc_vat + $exc_vat,
            'vatable' => Money::round_div($tax['inc_basis'] ?? 0, 100) - $inc_vat + Money::round_div($tax['exc_basis'] ?? 0, 100),
            'exempt' => Money::round_div($sale['none5'], 1000),
            'zero' => Money::round_div($sale['zero5'], 1000),
            'exempt_sale' => $exempt_sale,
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
        // #99: the special sale, the lines its code covered (the whole sale when it kept no coverage), and the ordinary
        // discount on the others (net of its VAT, and that VAT)
        if ($sale['rung']) {
            $s_base = Money::round_div($sale['s_base5'], 1000);
            $s_exc_vat = Money::round_div($sale['s_exc_amt'], 100);
            $s_disc_vat = Money::round_div($sale['s_disc_vat5'], 1000);
            $special = ['lines' => $sale['s_lines'], 'base' => $s_base, 'discount' => $sale['s_disc_c'], 'disc20' => $sale['s_disc20_c'], 'disc5' => $sale['s_disc5_c'],
                'odd_discount' => $sale['s_odd'], 'vat' => Money::round_div($sale['s_inc_amt'], 100) + $s_exc_vat, 'disc_vat' => $s_disc_vat, 'exempt_vat' => $exempt_vat,
                'gross' => $s_base + $s_exc_vat + $exempt_vat, 'disc_ex' => $sale['s_disc_c'] - $s_disc_vat, 'amount' => $s_base - $sale['s_disc_c'] + $s_exc_vat];
        } else {
            $special = ['lines' => $sale['lines'], 'base' => $base, 'discount' => $sale['disc_c'], 'disc20' => $sale['disc20_c'], 'disc5' => $sale['disc5_c'],
                'odd_discount' => $sale['odd_discount'], 'vat' => $out['vat'], 'disc_vat' => $disc_vat, 'exempt_vat' => $exempt_vat,
                'gross' => $out['gross'], 'disc_ex' => $out['disc_ex'], 'amount' => $out['amount']];
        }
        $out['lines'] = $sale['lines'];
        $out['special'] = $special;
        $out['partial'] = $sale['rung'] && $special['lines'] < $sale['lines'];
        $out['odisc_ex'] = $out['disc_ex'] - $special['disc_ex'];
        $out['odisc_vat'] = $disc_vat - $special['disc_vat'];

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
     *   vat [8] (VAT before adjustments), exempt [9], zero [10], sc_disc [11], pwd_disc [12], naac_disc, sp_disc,
     *   other_disc [13], returns [14], voids [15], deductions [16], sc_vat [17], pwd_vat [18], other_vat [19] (also the
     *   VAT of the NAAC and Solo Parent discounts and exemptions: E-1 has no column of their own),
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
        $r = ['day' => $day, 'gross' => 0, 'vatable' => 0, 'vat' => 0, 'exempt' => 0, 'zero' => 0, 'sc_disc' => 0, 'pwd_disc' => 0, 'naac_disc' => 0, 'sp_disc' => 0,
            'other_disc' => 0, 'returns' => 0, 'voids' => 0, 'sc_vat' => 0, 'pwd_vat' => 0, 'other_vat' => 0, 'return_vat' => 0, 'others_vat' => 0,
            'manual' => null, 'overrun' => null, 'income' => null,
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
                'NAAC' => 'naac',
                'SP' => 'sp',
                default => 'other',
            };
            // a special sale's discount on the lines its code did not cover is an ordinary one (#99; 0 before)
            $ordinary = (int) ($s['odisc_ex'] ?? 0);
            $ordinary_vat = (int) ($s['odisc_vat'] ?? 0);
            $r[$key . '_disc'] += $s['disc_ex'] - $ordinary;
            $r['other_disc'] += $ordinary;
            // E-1's Adjustment on VAT has SC [17], PWD [18] and Others [19]: the NAAC and Solo Parent VAT goes to Others
            $r[in_array($key, ['sc', 'pwd'], true) ? $key . '_vat' : 'other_vat'] += $s['disc_vat'] - $ordinary_vat + $s['exempt_vat'];
            $r['other_vat'] += $ordinary_vat;
        }
        $r['beg_si'] = $si[0]['number'] ?? null;
        $r['end_si'] = $si[1]['number'] ?? null;
        $r['beg_void'] = $void[0]['number'] ?? null;
        $r['end_void'] = $void[1]['number'] ?? null;
        $r['beg_return'] = $ret[0]['number'] ?? null;
        $r['end_return'] = $ret[1]['number'] ?? null;
        $r['deductions'] = $r['sc_disc'] + $r['pwd_disc'] + $r['naac_disc'] + $r['sp_disc'] + $r['other_disc'] + $r['returns'] + $r['voids'];
        $r['vat_adjustment'] = $r['sc_vat'] + $r['pwd_vat'] + $r['other_vat'] + $r['return_vat'] + $r['others_vat'];
        $r['vat_payable'] = $r['vat'] - $r['vat_adjustment'];
        $r['net'] = $r['gross'] - $r['deductions'] - $r['vat'];
        // fractional quantities can leave a centavo between the receipt's VAT block and net sales
        $r['residual'] = $r['net'] - ($r['vatable'] + $r['exempt'] + $r['zero']);

        return $r;
    }

    /**
     * The history before $from: [accumulated grand total sales (gross, centavos), Z-counter (days with transactions)].
     * The closed days come from what is kept of them (migrations/0020, Bir_days: each day's share, worked out once by
     * day_figures() and again only when the day changes), the rest from the sales; on a file without those tables (during
     * a release), or with a sale time Bir_days cannot key by its day, the whole history is read (accumulated_scan()).
     * The same figures either way, to the centavo (tests/BirDaysTest).
     * @return array{0: int, 1: int}
     */
    public function accumulated(string $from, ?int $location = null): array
    {
        if (Bir_days::ready($this->db) && Voids::ready($this->db)) {
            $kept = (new Bir_days($this->db, $this, $this->today ?? date('Y-m-d')))->accumulated($from, $location);
            if ($kept !== null) {
                return $kept;
            }
        }

        return $this->accumulated_scan($from, $location);
    }

    /**
     * accumulated() read from the whole history: in SQL with the same rounding as sales() (each sale's base rounded once,
     * the VAT added on top per sale), plus the VAT exemption of the VAT-exempt sales among them (SC, PWD, Solo Parent: the
     * sale's record, else the customer's code now). What every reading did until #118; the figures day_figures() must
     * add up to.
     * @return array{0: int, 1: int}
     */
    public function accumulated_scan(string $from, ?int $location = null): array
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
        $exempt_codes = "'" . implode("', '", DiscountBuyer::VAT_EXEMPT) . "'";
        $old_rule = "COALESCE(b.code, UPPER(TRIM(c.discount_code))) IN ($exempt_codes) AND NOT EXISTS (SELECT 1 FROM {sales_taxes} st WHERE st.sale_id = s.sale_id)";
        // a sale that kept how its lines were rung (#99): exempt when some line was rung so
        $exempt = SqliteStore::coverage_ready($this->db)
            ? "((NOT EXISTS (SELECT 1 FROM {rpos_sale_coverage} cv WHERE cv.sale_id = s.sale_id) AND $old_rule)
                OR EXISTS (SELECT 1 FROM {rpos_sale_coverage} cv WHERE cv.sale_id = s.sale_id AND cv.vat_exempt = 1))"
            : $old_rule;
        foreach ($this->db->select(
            "SELECT s.sale_id, s.customer_id FROM {sales} s
             LEFT JOIN {rpos_discount_buyers} b ON b.sale_id = s.sale_id
             LEFT JOIN {customers} c ON c.person_id = s.customer_id
             WHERE $where AND $exempt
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

    /**
     * accumulated_scan()'s figures per day and stock location (the sale's first line's, as there) for the sales whose
     * sale_time is in [$lo, $hi) and the voids whose voided_at is: the same SQL, grouped by the day (the sale's, or the
     * void's for a void day) instead of added up. Each sale's base and added VAT are rounded once, as there, so the days'
     * sums add up to its figures exactly; z is 1 for a day with transactions at that location. Needs migrations/0010
     * (rpos_voids). Bir_days keeps these for the closed days.
     * @return array<string, array{day: string, location: int, base: int, added: int, exemption: int, z: int}> keyed "day|location"
     */
    public function day_figures(string $lo, string $hi): array
    {
        $params = ['lo' => $lo, 'hi' => $hi];
        $at = '(SELECT i2.item_location FROM {sales_items} i2 WHERE i2.sale_id = s.sale_id ORDER BY i2.line LIMIT 1)';
        $where = 's.sale_time >= :lo AND s.sale_time < :hi AND s.sale_status IN (0, 2) AND s.sale_type IN (0, 1)';
        $round = static fn (string $x, int $by): string => "CASE WHEN $x >= 0 THEN ($x + " . intdiv($by, 2) . ") / $by ELSE -((" . intdiv($by, 2) . " - $x) / $by) END";
        $out = [];
        $add = static function (array $r, string $field, int $value) use (&$out): void {
            $key = $r['d'] . '|' . (int) $r['loc'];
            $out[$key] ??= ['day' => (string) $r['d'], 'location' => (int) $r['loc'], 'base' => 0, 'added' => 0, 'exemption' => 0, 'z' => 0];
            $out[$key][$field] += $value;
        };
        // from the range's sales (sales__sale_time) to their lines and taxes: CROSS JOIN keeps that order and "+s.sale_id"
        // groups without asking for the sales in id order; left to itself SQLite read every sale or line of the file to
        // find one day's (30 ms a day, 4 ms now)
        foreach ($this->db->select(
            'SELECT d, loc, SUM(' . $round('g', 1000) . ') AS v FROM (SELECT substr(s.sale_time, 1, 10) AS d, ' . $at . ' AS loc, SUM(i.quantity_purchased * i.item_unit_price) AS g
             FROM {sales} s CROSS JOIN {sales_items} i ON i.sale_id = s.sale_id WHERE ' . $where . ' GROUP BY +s.sale_id) GROUP BY d, loc',
            $params
        ) as $r) {
            $add($r, 'base', (int) $r['v']);
        }
        foreach ($this->db->select(
            'SELECT d, loc, SUM(' . $round('a', 100) . ') AS v FROM (SELECT substr(s.sale_time, 1, 10) AS d, ' . $at . ' AS loc, SUM(st.sale_tax_amount) AS a
             FROM {sales} s CROSS JOIN {sales_taxes} st ON st.sale_id = s.sale_id
             WHERE ' . $where . ' AND st.tax_rate > 0 AND st.tax_type != 0 AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id) GROUP BY +s.sale_id) GROUP BY d, loc',
            $params
        ) as $r) {
            $add($r, 'added', (int) $r['v']);
        }
        $exempt_codes = "'" . implode("', '", DiscountBuyer::VAT_EXEMPT) . "'";
        $old_rule = "COALESCE(b.code, UPPER(TRIM(c.discount_code))) IN ($exempt_codes) AND NOT EXISTS (SELECT 1 FROM {sales_taxes} st WHERE st.sale_id = s.sale_id)";
        $exempt = SqliteStore::coverage_ready($this->db)
            ? "((NOT EXISTS (SELECT 1 FROM {rpos_sale_coverage} cv WHERE cv.sale_id = s.sale_id) AND $old_rule)
                OR EXISTS (SELECT 1 FROM {rpos_sale_coverage} cv WHERE cv.sale_id = s.sale_id AND cv.vat_exempt = 1))"
            : $old_rule;
        foreach ($this->db->select(
            "SELECT s.sale_id, s.customer_id, substr(s.sale_time, 1, 10) AS d, $at AS loc FROM {sales} s
             LEFT JOIN {rpos_discount_buyers} b ON b.sale_id = s.sale_id
             LEFT JOIN {customers} c ON c.person_id = s.customer_id
             WHERE $where AND $exempt
               AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)",
            $params
        ) as $r) {
            $add($r, 'exemption', $this->exemption((int) $r['sale_id'], (int) $r['customer_id']));
        }
        // a day with transactions at a location: a sale or return there that day, or the newest recorded void of a sale
        // there, on the day it was voided (accumulated_scan()'s UNION: each day once)
        foreach ($this->db->select(
            'SELECT substr(s.sale_time, 1, 10) AS d, ' . $at . ' AS loc FROM {sales} s
             WHERE s.sale_time >= :lo AND s.sale_time < :hi AND ((s.sale_status = 0 AND s.sale_type IN (0, 1, 4)) OR (s.sale_status = 2 AND s.sale_type IN (0, 1)))
               AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)
             UNION SELECT substr(v.voided_at, 1, 10), ' . $at . ' FROM {rpos_voids} v JOIN {sales} s ON s.sale_id = v.sale_id
             WHERE v.voided_at >= :lo AND v.voided_at < :hi AND v.was_status = 0 AND s.sale_status = 2 AND s.sale_type IN (0, 1)
               AND v.void_id = (SELECT MAX(w.void_id) FROM {rpos_voids} w WHERE w.sale_id = v.sale_id)
               AND EXISTS (SELECT 1 FROM {sales_items} e WHERE e.sale_id = s.sale_id)',
            $params
        ) as $r) {
            $add($r, 'z', 1);
        }

        return $out;
    }

    /**
     * What the VAT exemptions are worked out from besides the sales themselves (Sales_print::bir and the exempt-sale rule
     * above): the settings this works with (without the invoice / quote / work order counters, which move with every
     * sale), the tax codes, categories, jurisdictions and rates, every item's tax category and taxes, every customer's
     * code, tax code, city and province. Another value and every kept day is worked out again (Bir_days).
     */
    public function exemption_inputs(): string
    {
        $config = array_filter($this->config, static fn ($key): bool => !str_starts_with((string) $key, 'last_used_'), ARRAY_FILTER_USE_KEY);
        ksort($config);
        $parts = [json_encode($config)];
        foreach (['tax_codes', 'tax_categories', 'tax_jurisdictions', 'tax_rates'] as $table) {
            $parts[] = json_encode($this->db->select('SELECT * FROM {' . $table . '} ORDER BY rowid'));
        }
        $parts[] = (string) $this->db->value("SELECT group_concat(item_id || ':' || COALESCE(tax_category_id, ''), ',') FROM (SELECT item_id, tax_category_id FROM {items} ORDER BY item_id)");
        $parts[] = (string) $this->db->value("SELECT group_concat(item_id || ':' || name || ':' || percent, ',') FROM (SELECT item_id, name, percent FROM {items_taxes} ORDER BY item_id, name, percent)");
        $parts[] = (string) $this->db->value(
            "SELECT group_concat(id, ',') FROM (SELECT c.person_id || ':' || COALESCE(c.discount_code, '') || ':' || COALESCE(c.sales_tax_code_id, '') || ':' || COALESCE(p.city, '') || ':' || COALESCE(p.state, '') AS id
             FROM {customers} c LEFT JOIN {people} p ON p.person_id = c.person_id ORDER BY c.person_id)"
        );

        return md5(implode("\n", $parts));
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
     * own arithmetic: opening fund + in/out + cash payments - cash expenses; cards; checks) beside what was saved. The
     * cash expenses are the count's own rule (Cashup_store::cash_rule, #211): a count closed from #211 on takes only
     * those paid in Cash, one closed before keeps every type containing "Cash", so a reading printed before reads the same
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
            // a shift (#110) is counted once its closing cash is verified, and is worked out over its own times
            $closed = $store->still_open($c) ? null : (string) ($c['close_date'] ?? '');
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
                // #212: the shift's cash-in and cash-out money, in the drawer but "not declared" on the readings
                'wallet_cash' => $expected['wallet_cash'] ?? 0,
                // #249: the drawer's own cash put in (a change fund) or taken out (a pick-up) from the register, in
                // minus out (the PM's review of 2026-11-08: the readings had left them out, so SHORT/OVER was off by them)
                'cash_moves' => $expected['cash_moves'] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * The TRANSACTION SUMMARY of the readings from cash-ups (cashups()): Cash In Drawer (as counted, less the shift's
     * cash-in and cash-out money, #212: never declared on a reading), CHEQUE, CREDIT CARD as saved,
     * Opening Fund, Less Withdrawal (the cash expenses less any cash put in: In/Out Cash and the drawer's cash moves, #249), Payments Received (cash,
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
            // #212 (owner's dialog 2026-11-02, "not declared"): the cash-in / cash-out money in the drawer is not the
            // shop's, so Cash In Drawer leaves it out and SHORT/OVER stays the count's; a count without any: as before
            $d['cash'] += $c['cash'] - (int) ($c['wallet_cash'] ?? 0);
            $d['check'] += $c['check'];
            $d['card'] += $c['card'];
            $d['opening'] += $c['opening'];
            // Less Withdrawal: the cash expenses less any cash put in, the typed In/Out Cash and the drawer's own moves
            // (#249: in minus out), so SHORT/OVER stays the count's against what the drawer should hold
            $d['withdrawal'] += $c['cash_expenses'] - $c['transfer'] - (int) ($c['cash_moves'] ?? 0);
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

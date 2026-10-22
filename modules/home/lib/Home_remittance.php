<?php
/**
 * "My Remittance" (C-050): the signed-in employee's figures for a day, exactly as RadOSPOS computes them
 * (models/reports/Summary_dashboards.php getEmployeeRemittanceData / getEmployeeSalesData, called by Home::remittance
 * with start = end = today). Money figures are RadOSPOS's own (owner: never changed without a decision; Q16 open):
 *
 * - per branch: SUM(quantity_purchased * item_unit_price - quantity_purchased * item_unit_price * (discount / 100))
 *   over the employee's completed sales (sale_status 0) in the day, grouped by the line's stock location, from the
 *   item lines (no tax, no payments). The discount is taken as a PERCENT whatever the line's discount_type says, as
 *   RadOSPOS's SQL does (a fixed ₱20 discount comes off as 20%). MySQL computed it in exact DECIMAL and PHP printed it
 *   with to_currency (ICU, half to even); here it is exact integer arithmetic (quantities in thousandths, prices in
 *   centavos, the discount in hundredths of a percent: one line is q * p * (10000 - d) / 10^7 centavos), rounded half
 *   to even once, to the shop's currency decimals.
 * - the sales list: one row per payment of those sales: Amount Due = payment_amount - cash_refund, Amount Tendered =
 *   payment_amount, Change Due = cash_refund, in MySQL's order (the sale, then its payments by payment type: the
 *   (sale_id, payment_type) index OSPOS's query ran on).
 * - the day: sale_time BETWEEN 'day 00:00:00' AND 'next day 00:00:00' (MySQL's BETWEEN ? AND DATE_ADD(?, INTERVAL 1
 *   DAY): both ends included, as there).
 * Unit-tested: tests/HomeRemittanceTest.php.
 */
final class Home_remittance
{
    /** 10^7: one line's product q * p * (10000 - d) in units of 10^-7 centavo */
    private const UNIT = 10000000;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** The day's bounds as MySQL compared them: [Y-m-d 00:00:00, the next day 00:00:00] */
    public static function bounds(string $start_date, string $end_date): array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $start_date);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $end_date);
        if ($start === false || $end === false) {
            throw new InvalidArgumentException('radiance-pos: a remittance day is Y-m-d');
        }

        return [$start->format('Y-m-d H:i:s'), $end->modify('+1 day')->format('Y-m-d H:i:s')];
    }

    /**
     * getEmployeeRemittanceData: per branch, in location order
     * @return list<array{location_id: int, location_name: string, sale_price: int}> sale_price in centavos at the
     *   shop's currency decimals (rounded half to even from the exact value)
     */
    public function branches(int $employee_id, string $start_date, string $end_date, int $currency_decimals = 2): array
    {
        [$from, $to] = self::bounds($start_date, $end_date);
        $lines = $this->db->select(
            'SELECT sl.location_id, sl.location_name, si.quantity_purchased, si.item_unit_price, si.discount'
            . ' FROM {sales_items} si'
            . ' JOIN {sales} s ON si.sale_id = s.sale_id'
            . ' JOIN {people} p ON s.employee_id = p.person_id'
            . ' JOIN {stock_locations} sl ON si.item_location = sl.location_id'
            . ' WHERE s.sale_status = 0 AND s.sale_time BETWEEN :from AND :to AND s.employee_id = :employee'
            . ' ORDER BY sl.location_id, si.sale_id, si.line',
            ['from' => $from, 'to' => $to, 'employee' => $employee_id]
        );
        $sums = [];
        foreach ($lines as $line) {
            $id = (int) $line['location_id'];
            $sums[$id] ??= ['location_id' => $id, 'location_name' => (string) $line['location_name'], 'whole' => 0, 'part' => 0];
            [$whole, $part] = self::line((int) $line['quantity_purchased'], (int) $line['item_unit_price'], (int) $line['discount']);
            $sums[$id]['whole'] += $whole;
            $sums[$id]['part'] += $part;
        }
        $branches = [];
        foreach ($sums as $sum) {
            $branches[] = ['location_id' => $sum['location_id'], 'location_name' => $sum['location_name'], 'sale_price' => self::round_half_even($sum['whole'], $sum['part'], $currency_decimals)];
        }

        return $branches;
    }

    /**
     * getEmployeeSalesData: every payment row of the employee's completed sales in the day
     * @return list<array{sale_id: int, amount_due: int, amount_tendered: int, change_due: int}> centavos
     */
    public function sales(int $employee_id, string $start_date, string $end_date): array
    {
        [$from, $to] = self::bounds($start_date, $end_date);
        $rows = $this->db->select(
            'SELECT s.sale_id, sp.payment_amount, sp.cash_refund'
            . ' FROM {sales} s JOIN {sales_payments} sp ON s.sale_id = sp.sale_id'
            . ' WHERE s.employee_id = :employee AND s.sale_status = 0 AND s.sale_time BETWEEN :from AND :to'
            . ' ORDER BY s.sale_id, sp.payment_type COLLATE NOCASE, sp.payment_id',
            ['employee' => $employee_id, 'from' => $from, 'to' => $to]
        );

        return array_map(static fn (array $r): array => [
            'sale_id' => (int) $r['sale_id'],
            'amount_due' => (int) $r['payment_amount'] - (int) $r['cash_refund'],
            'amount_tendered' => (int) $r['payment_amount'],
            'change_due' => (int) $r['cash_refund'],
        ], $rows);
    }

    /**
     * One line's q*p - q*p*d/100 in centavos, exactly, as [whole centavos, the rest in 10^-7 centavo] (both with the
     * line's sign), so a day of lines adds up without a float and without overflowing
     * @param int $quantity thousandths; @param int $price centavos; @param int $discount hundredths of a percent
     * @return array{0: int, 1: int}
     */
    public static function line(int $quantity, int $price, int $discount): array
    {
        $factor = 10000 - $discount;
        if (abs($quantity) >= 2 ** 31 || abs($price) >= 2 ** 31 || abs($factor) >= 10 ** 9) {
            throw new RangeException('radiance-pos: a sale line too large for My Remittance');
        }
        $qp = $quantity * $price;                 // < 2^62
        $high = intdiv($qp, self::UNIT);          // q*p = high * 10^7 + low
        $low = $qp % self::UNIT;
        $rest = $low * $factor;                   // < 10^16

        return [$high * $factor + intdiv($rest, self::UNIT), $rest % self::UNIT];
    }

    /**
     * whole + part / 10^7 centavos, rounded half to even to $decimals currency decimals (ICU's rounding, as
     * to_currency printed MySQL's exact sum), returned in centavos
     */
    public static function round_half_even(int $whole, int $part, int $decimals = 2): int
    {
        // put the rest inside (-10^7, 10^7) with the whole's sign
        $whole += intdiv($part, self::UNIT);
        $part %= self::UNIT;
        if ($whole > 0 && $part < 0) {
            $whole--;
            $part += self::UNIT;
        } elseif ($whole < 0 && $part > 0) {
            $whole++;
            $part -= self::UNIT;
        }
        $step = 10 ** (2 - max(0, min(2, $decimals)));   // centavos per last shown digit
        $units = intdiv($whole, $step);                   // the shown digits, truncated
        $numerator = ($whole % $step) * self::UNIT + $part;   // what is left, over $step * 10^7
        $denominator = $step * self::UNIT;
        $twice = 2 * abs($numerator);
        $negative = $numerator < 0 || ($numerator === 0 && $whole < 0);
        if ($twice > $denominator || ($twice === $denominator && $units % 2 !== 0)) {
            $units += $negative ? -1 : 1;
        }

        return $units * $step;
    }
}

<?php
require_once __DIR__ . '/Bir_atc.php';
require_once __DIR__ . '/Bir_period.php';
require_once __DIR__ . '/Bir_shop.php';

use Radiance\Money;

/**
 * The purchases side of the BIR forms (#74), from the saved receivings: the 2550Q worksheet's purchases (items 44 and
 * 48) and BIR Form 2307 for each supplier (the shop as payor, owner 2026-10-25: "2307 for suppliers").
 *
 * A receiving's amount is what the shop paid for it: each line's packs x pack size x COST, less its discount
 * (Receiving::item_total's arithmetic on the cost; the receipt's own total is at the selling price, behaviour 30).
 * Returns to a supplier are negative and lower the month they were made in. Requisitions (stock moved between
 * locations) add up to 0 and change nothing.
 *
 * What the forms need that the receivings do not hold (INTERPRETATION, DECISIONS.md; the owner or the shop's
 * accountant confirms): the receiving's cost is taken as VAT-inclusive when the supplier is VAT-registered (Suppliers >
 * BIR), so its input VAT is 12/112 of it and its amount net of VAT is 100/112 of it; it is not read from the
 * supplier's invoice. The 2307's income payment is that amount net of VAT for a VAT-registered supplier, the whole
 * amount otherwise. A receiving without a supplier, or of a supplier whose VAT registration is not set, is listed as
 * not classified, never guessed.
 */
final class Bir_purchases
{
    public const VAT_RATE = 1200; // hundredths of a percent

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * Every receiving of the days $from..$to, oldest first: id, time, day, supplier_id, reference, amount (centavos)
     * @return list<array{id: int, time: string, day: string, supplier_id: int|null, reference: string, amount: int}>
     */
    public function receivings(string $from, string $to, ?int $supplier_id = null): array
    {
        $params = ['from' => $from . ' 00:00:00', 'to' => Bir_period::next_day($to) . ' 00:00:00'];
        $where = 'r.receiving_time >= :from AND r.receiving_time < :to';
        if ($supplier_id !== null) {
            $where .= ' AND r.supplier_id = :supplier';
            $params['supplier'] = $supplier_id;
        }
        // packs (thousandths) x pack size (thousandths; a line saved without one counts as 1) x cost (centavos):
        // scale 8; a percent discount (scale 2) of that, or a fixed discount (centavos) off the line
        $rows = $this->db->select(
            'SELECT r.receiving_id, r.receiving_time, r.supplier_id, r.reference,
                    SUM(i.quantity_purchased * CASE WHEN i.receiving_quantity = 0 THEN 1000 ELSE i.receiving_quantity END * i.item_cost_price) AS gross8,
                    SUM(CASE WHEN i.discount_type = 0 THEN 0 ELSE i.discount END) AS fixed2,
                    SUM(CASE WHEN i.discount_type = 0 AND i.discount != 0 THEN 1 ELSE 0 END) AS pct_lines
             FROM {receivings} r JOIN {receivings_items} i ON i.receiving_id = r.receiving_id
             WHERE ' . $where . ' GROUP BY r.receiving_id ORDER BY r.receiving_time, r.receiving_id',
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $gross8 = (int) $row['gross8'];
            // a percent discount is worked out exactly line by line when there is one (rare: the stored discount is 0)
            $pct8 = (int) $row['pct_lines'] > 0 ? $this->percent_discounts8((int) $row['receiving_id']) : 0;
            $amount = Money::round_div($gross8 - $pct8, 1000000) - (int) $row['fixed2'];
            $out[] = [
                'id' => (int) $row['receiving_id'],
                'time' => (string) $row['receiving_time'],
                'day' => substr((string) $row['receiving_time'], 0, 10),
                'supplier_id' => $row['supplier_id'] !== null ? (int) $row['supplier_id'] : null,
                'reference' => (string) ($row['reference'] ?? ''),
                'amount' => $amount,
            ];
        }

        return $out;
    }

    /** The percent discounts of a receiving's lines, at scale 8, each exact */
    private function percent_discounts8(int $receiving_id): int
    {
        $sum = 0;
        foreach ($this->db->select('SELECT quantity_purchased, receiving_quantity, item_cost_price, discount FROM {receivings_items} WHERE receiving_id = :id AND discount_type = 0', ['id' => $receiving_id]) as $i) {
            $pack = (int) $i['receiving_quantity'] === 0 ? 1000 : (int) $i['receiving_quantity'];
            $sum += Money::round_div((int) $i['quantity_purchased'] * $pack * (int) $i['item_cost_price'] * (int) $i['discount'], 10000);
        }

        return $sum;
    }

    /**
     * The suppliers with their BIR details (Suppliers > BIR; rpos_bir_suppliers), deleted ones too (old receivings
     * keep pointing at them)
     * @return array<int, array<string, mixed>> person id => company_name, agency_name, tax_id, first_name, last_name,
     *   address_1, address_2, city, state, zip, country, deleted, payee_type, vat_status, atc, registered_name,
     *   registered_address, registered_zip
     */
    public function suppliers(): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT s.person_id, s.company_name, s.agency_name, s.tax_id, s.deleted, p.first_name, p.last_name, p.address_1, p.address_2, p.city, p.state, p.zip, p.country,
                    COALESCE(b.payee_type, \'\') AS payee_type, COALESCE(b.vat_status, \'\') AS vat_status, COALESCE(b.atc, \'\') AS atc,
                    COALESCE(b.registered_name, \'\') AS registered_name, COALESCE(b.registered_address, \'\') AS registered_address, COALESCE(b.zip, \'\') AS registered_zip
             FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id
             LEFT JOIN {rpos_bir_suppliers} b ON b.person_id = s.person_id
             ORDER BY s.company_name, s.person_id'
        ) as $row) {
            $out[(int) $row['person_id']] = $row;
        }

        return $out;
    }

    /** 2307 item 3: an individual's "Last Name, First Name"; a corporation's registered name (else its company name) */
    public static function payee_name(array $supplier): string
    {
        if (($supplier['payee_type'] ?? '') === 'I') {
            return trim(trim((string) $supplier['last_name']) . ', ' . trim((string) $supplier['first_name']), ', ');
        }

        return trim((string) ($supplier['registered_name'] ?? '')) !== '' ? trim((string) $supplier['registered_name']) : trim((string) $supplier['company_name']);
    }

    /** 2307 item 4: the registered address, else the address on the form; and its ZIP */
    public static function payee_address(array $supplier): array
    {
        $registered = trim((string) ($supplier['registered_address'] ?? ''));
        $address = $registered !== '' ? Bir_shop::one_line($registered)
            : implode(', ', array_filter(array_map(static fn ($k): string => trim((string) ($supplier[$k] ?? '')), ['address_1', 'address_2', 'city', 'state']), static fn (string $p): bool => $p !== ''));
        $zip = trim((string) ($supplier['registered_zip'] ?? '')) !== '' ? trim((string) $supplier['registered_zip']) : trim((string) ($supplier['zip'] ?? ''));

        return [$address, $zip];
    }

    /** What the supplier's 2307 still needs (language keys): a TIN of 9 digits, individual or corporation, a tax code */
    public static function missing(array $supplier): array
    {
        $missing = [];
        if (Bir_shop::tin_parts((string) $supplier['tax_id'])[0] === null) {
            $missing[] = 'rpos_bir_missing_tin';
        }
        if (!in_array($supplier['payee_type'] ?? '', ['I', 'C'], true)) {
            $missing[] = 'rpos_bir_missing_payee_type';
        }
        if (!Bir_atc::exists((string) ($supplier['atc'] ?? ''))) {
            $missing[] = 'rpos_bir_missing_atc';
        }

        return $missing;
    }

    /** A receiving's income payment for the 2307: net of VAT for a VAT-registered supplier, else the whole amount */
    public static function income_payment(int $amount, string $vat_status): int
    {
        return $vat_status === 'V' ? Money::round_div($amount * 10000, 10000 + self::VAT_RATE) : $amount;
    }

    /**
     * The 2550Q purchases of a quarter: VAT-registered suppliers (item 44A net of VAT, 44B input VAT), non-VAT
     * suppliers (48A), and what cannot be classified (no supplier, or the supplier's VAT registration not set), with
     * the suppliers behind each
     * @return array{vat: array{amount: int, net: int, input: int, suppliers: array<int, int>}, non_vat: array{amount: int, suppliers: array<int, int>},
     *   unclassified: array{amount: int, suppliers: array<int, int>, no_supplier: int, no_supplier_count: int}, count: int}
     */
    public function quarter(string $from, string $to): array
    {
        $suppliers = $this->suppliers();
        $out = ['vat' => ['amount' => 0, 'net' => 0, 'input' => 0, 'suppliers' => []], 'non_vat' => ['amount' => 0, 'suppliers' => []],
            'unclassified' => ['amount' => 0, 'suppliers' => [], 'no_supplier' => 0, 'no_supplier_count' => 0], 'count' => 0];
        foreach ($this->receivings($from, $to) as $r) {
            $out['count']++;
            $sid = $r['supplier_id'];
            $status = $sid !== null ? (string) ($suppliers[$sid]['vat_status'] ?? '') : '';
            if ($sid === null) {
                $out['unclassified']['amount'] += $r['amount'];
                $out['unclassified']['no_supplier'] += $r['amount'];
                $out['unclassified']['no_supplier_count']++;
            } elseif ($status === 'V') {
                $out['vat']['amount'] += $r['amount'];
                $out['vat']['suppliers'][$sid] = ($out['vat']['suppliers'][$sid] ?? 0) + $r['amount'];
            } elseif ($status === 'N') {
                $out['non_vat']['amount'] += $r['amount'];
                $out['non_vat']['suppliers'][$sid] = ($out['non_vat']['suppliers'][$sid] ?? 0) + $r['amount'];
            } else {
                $out['unclassified']['amount'] += $r['amount'];
                $out['unclassified']['suppliers'][$sid] = ($out['unclassified']['suppliers'][$sid] ?? 0) + $r['amount'];
            }
        }
        // the quarter's VAT-registered purchases split once (12/112), as the worksheet shows them
        $out['vat']['net'] = Money::round_div($out['vat']['amount'] * 10000, 10000 + self::VAT_RATE);
        $out['vat']['input'] = $out['vat']['amount'] - $out['vat']['net'];

        return $out;
    }

    /**
     * BIR Form 2307 Part III for each supplier with receivings in the quarter: per tax code in force (Bir_atc::on), the
     * income payments of the quarter's 1st, 2nd and 3rd month and the tax withheld (each month's payments at the code's
     * rate, rounded once per code); the supplier's details, what is missing, and the regular-supplier test (RR 31-2020:
     * 6 or more receivings this year up to the quarter's end or in the year before, or one of P10,000 or more). With $since (the shop withholds
     * from that day: Settings > Buwis), earlier receivings are left out.
     * @param array{from: string, to: string, months: list<string>} $quarter Bir_period::quarter()
     * @return list<array<string, mixed>>
     */
    public function certificates(array $quarter, string $since = '', ?int $supplier_id = null): array
    {
        $suppliers = $this->suppliers();
        $by = [];
        foreach ($this->receivings($quarter['from'], $quarter['to'], $supplier_id) as $r) {
            $sid = $r['supplier_id'];
            if ($sid === null || !isset($suppliers[$sid]) || ($since !== '' && $r['day'] < $since)) {
                continue;
            }
            $s = $suppliers[$sid];
            $by[$sid] ??= ['supplier' => $s, 'rows' => [], 'receivings' => 0, 'amount' => 0, 'largest' => 0];
            $by[$sid]['receivings']++;
            $by[$sid]['amount'] += $r['amount'];
            $by[$sid]['largest'] = max($by[$sid]['largest'], $r['amount']);
            $code = (string) $s['atc'];
            $code = Bir_atc::exists($code) ? Bir_atc::on($code, $r['day']) : '';
            $month = array_search(substr($r['day'], 0, 7), $quarter['months'], true);
            $by[$sid]['rows'][$code] ??= ['atc' => $code, 'months' => [0, 0, 0], 'total' => 0, 'tax' => 0];
            $payment = self::income_payment($r['amount'], (string) $s['vat_status']);
            $by[$sid]['rows'][$code]['months'][(int) $month] += $payment;
            $by[$sid]['rows'][$code]['total'] += $payment;
        }
        $year = substr($quarter['to'], 0, 4);
        $out = [];
        foreach ($by as $sid => $c) {
            $tax = 0;
            foreach ($c['rows'] as $code => $row) {
                $c['rows'][$code]['tax'] = $code !== '' ? Bir_atc::tax($row['total'], $code) : 0;
                $tax += $c['rows'][$code]['tax'];
            }
            [$address, $zip] = self::payee_address($c['supplier']);
            $counts = $this->receiving_counts($sid, $year, $quarter['to']);
            $out[] = [
                'supplier_id' => $sid,
                'supplier' => $c['supplier'],
                'name' => self::payee_name($c['supplier']),
                'tin' => Bir_shop::format_tin((string) $c['supplier']['tax_id']),
                'tin_parts' => Bir_shop::tin_parts((string) $c['supplier']['tax_id']),
                'address' => $address,
                'zip' => $zip,
                'rows' => array_values($c['rows']),
                'total' => array_sum(array_column($c['rows'], 'total')),
                'tax' => $tax,
                'receivings' => $c['receivings'],
                'amount' => $c['amount'],
                'missing' => self::missing($c['supplier']),
                'year_count' => $counts[0],
                'last_year_count' => $counts[1],
                'largest' => $c['largest'],
                'regular' => $counts[0] >= 6 || $counts[1] >= 6 || $c['largest'] >= 1000000,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['supplier_id'] <=> $b['supplier_id']);

        return $out;
    }

    /** Receivings from a supplier (not returns) in $year up to $to ('Y-m-d') and in the whole year before: [this year, last year] */
    private function receiving_counts(int $supplier_id, string $year, string $to): array
    {
        $count = fn (string $from, string $until): int => (int) $this->db->value(
            'SELECT COUNT(*) FROM {receivings} r WHERE r.supplier_id = :s AND r.receiving_time >= :from AND r.receiving_time < :to
               AND (SELECT SUM(i.quantity_purchased) FROM {receivings_items} i WHERE i.receiving_id = r.receiving_id) > 0',
            ['s' => $supplier_id, 'from' => $from . ' 00:00:00', 'to' => $until . ' 00:00:00']
        );

        return [$count($year . '-01-01', Bir_period::next_day($to)), $count(((int) $year - 1) . '-01-01', $year . '-01-01')];
    }
}

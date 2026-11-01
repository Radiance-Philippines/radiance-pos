<?php
namespace Radiance;

/**
 * The suppliers' papers matched to the receivings (#140; owner, 2026-10-28: "dapat ba pag uploadin ko si owner ng mga
 * receiving papers from supplier???", dialog: DRs and monthly statements, the owner or an admin uploads them, a
 * receiving stays optional but flagged). What the supplier handed over is what came in; the receivings are what was put
 * in the stock. So a paper no receiving answers is a delivery that never reached the stock, and a receiving no paper
 * shows (in a month the shop filed papers for) is stock with nothing from the supplier behind it. Patterns to look at,
 * never proof: a paper can be filed late, a DR can be typed under another number.
 *
 * Pure: the papers and receivings come in as arrays (modules/papers reads them), so the rules are tested on their own.
 *   a paper item: ['key' => string (the paper, or a statement's line), 'supplier_id' => int, 'ref_key' => string,
 *                  'date' => 'Y-m-d', 'amount' => int centavos]
 *   a receiving:  ['receiving_id' => int, 'supplier_id' => int, 'ref_key' => string, 'date' => 'Y-m-d',
 *                  'total' => int centavos, 'employee_id' => int]
 */
final class Papers
{
    /** a delivery is received from this many days before its paper's date to this many after */
    public const DAYS_BEFORE = 2;
    public const DAYS_AFTER = 7;
    /** totals this close (a share of the paper's) are the same delivery */
    public const CLOSE = 0.03;
    /** at most this many receivings are summed for one paper (a delivery put in one line at a time) */
    public const MAX_PARTS = 40;

    /**
     * A DR / invoice number for matching: its letters and digits, upper case, from its first digit on, with that
     * number's leading zeros dropped ("DR# 000123", "dr-123" and "123" are all 123; "DR-2026-10-23-B" is 20261023B, not
     * the same as its -A); a reference with no digit keeps its letters; '' when there is nothing to match ("000").
     */
    public static function ref_key(string $reference): string
    {
        $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));
        if (preg_match('/\d/', $key, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $key;
        }

        return ltrim(substr($key, (int) $m[0][1]), '0');
    }

    /**
     * Match each paper item to the receivings: first by its number, then by its amount near its date (one receiving, or
     * several by the same person summed in date order), each receiving used once.
     * @param list<array> $items  the paper items (see the class)
     * @param list<array> $receivings
     * @return array{items: array<string, array{how: string, receivings: list<int>}>, unmatched: list<int>}
     *         how: 'number', 'amount', 'sum' or 'none'; unmatched: the receivings no paper took
     */
    public static function match(array $items, array $receivings): array
    {
        $used = [];
        $out = [];
        $by_ref = [];
        foreach ($receivings as $r) {
            if ($r['ref_key'] !== '') {
                $by_ref[$r['ref_key']][] = $r;
            }
        }
        // 1. the number on the paper is the receiving's reference (the same supplier when both are known)
        foreach ($items as $it) {
            $hits = [];
            if ($it['ref_key'] !== '') {
                foreach ($by_ref[$it['ref_key']] ?? [] as $r) {
                    if (!isset($used[$r['receiving_id']]) && self::same_supplier($it, $r)) {
                        $hits[] = (int) $r['receiving_id'];
                    }
                }
            }
            foreach ($hits as $id) {
                $used[$id] = true;
            }
            $out[$it['key']] = ['how' => $hits === [] ? 'none' : 'number', 'receivings' => $hits];
        }
        // 2. by amount, near the paper's date: the closest single receiving, else one person's receivings summed
        foreach ($items as $it) {
            if ($out[$it['key']]['how'] !== 'none' || (int) $it['amount'] <= 0 || $it['date'] === '') {
                continue;
            }
            $near = array_values(array_filter($receivings, static fn (array $r): bool => !isset($used[$r['receiving_id']]) && self::same_supplier($it, $r)
                && self::days_between($it['date'], $r['date']) >= -self::DAYS_BEFORE && self::days_between($it['date'], $r['date']) <= self::DAYS_AFTER));
            $one = null;
            foreach ($near as $r) {
                if (self::close((int) $r['total'], (int) $it['amount']) && ($one === null || abs(self::days_between($it['date'], $r['date'])) < abs(self::days_between($it['date'], $one['date'])))) {
                    $one = $r;
                }
            }
            if ($one !== null) {
                $used[$one['receiving_id']] = true;
                $out[$it['key']] = ['how' => 'amount', 'receivings' => [(int) $one['receiving_id']]];
                continue;
            }
            $sum = self::summed($near, (int) $it['amount']);
            if ($sum !== []) {
                foreach ($sum as $id) {
                    $used[$id] = true;
                }
                $out[$it['key']] = ['how' => 'sum', 'receivings' => $sum];
            }
        }
        $unmatched = [];
        foreach ($receivings as $r) {
            if (!isset($used[$r['receiving_id']])) {
                $unmatched[] = (int) $r['receiving_id'];
            }
        }

        return ['items' => $out, 'unmatched' => $unmatched];
    }

    /** whether two totals are the same delivery's (within CLOSE of the paper's) */
    public static function close(int $total, int $amount): bool
    {
        return $amount > 0 && abs($total - $amount) <= self::CLOSE * $amount;
    }

    /**
     * One person's receivings in date order whose running sum reaches the amount (within CLOSE), each starting point
     * tried; [] when none does. A delivery split into many one-line receivings is found this way. When no such run
     * exists, a run with ONE other receiving of theirs inside it (another delivery put in between, #199) is tried, that
     * one left out: it is not part of the paper and stays free for another. At most MAX_PARTS receivings are summed
     * either way, and none twice.
     * @param list<array> $near
     * @return list<int>
     */
    private static function summed(array $near, int $amount): array
    {
        $by_person = [];
        foreach ($near as $r) {
            $by_person[(int) $r['employee_id']][] = $r;
        }
        foreach ($by_person as &$list) {
            usort($list, static fn (array $a, array $b): int => [$a['date'], $a['receiving_id']] <=> [$b['date'], $b['receiving_id']]);
        }
        unset($list);

        return self::run_summed($by_person, $amount) ?: self::run_summed_but_one($by_person, $amount);
    }

    /**
     * summed()'s first try: consecutive receivings of one person (in date order), nothing left out
     * @param array<int, list<array>> $by_person
     * @return list<int>
     */
    private static function run_summed(array $by_person, int $amount): array
    {
        foreach ($by_person as $list) {
            $n = count($list);
            for ($start = 0; $start < $n; $start++) {
                $sum = 0;
                $ids = [];
                for ($i = $start; $i < $n && count($ids) < self::MAX_PARTS; $i++) {
                    $sum += (int) $list[$i]['total'];
                    $ids[] = (int) $list[$i]['receiving_id'];
                    if (count($ids) >= 2 && self::close($sum, $amount)) {
                        return $ids;
                    }
                    if ($sum > $amount * (1 + self::CLOSE)) {
                        break;
                    }
                }
            }
        }

        return [];
    }

    /**
     * summed()'s second try (#199): a run of one person's receivings with one receiving inside it (never its first or
     * last) left out, the one whose leaving out comes closest to the amount; at least two and at most MAX_PARTS summed
     * @param array<int, list<array>> $by_person
     * @return list<int>
     */
    private static function run_summed_but_one(array $by_person, int $amount): array
    {
        foreach ($by_person as $list) {
            $n = count($list);
            for ($start = 0; $start < $n; $start++) {
                $sum = 0;
                $largest_inside = 0;
                for ($end = $start; $end < $n && $end - $start <= self::MAX_PARTS; $end++) {
                    $sum += (int) $list[$end]['total'];
                    if ($end - $start >= 2) {
                        $out = null;
                        for ($k = $start + 1; $k < $end; $k++) {
                            $left = $sum - (int) $list[$k]['total'];
                            if (self::close($left, $amount) && ($out === null || abs($left - $amount) < abs($sum - (int) $list[$out]['total'] - $amount))) {
                                $out = $k;
                            }
                        }
                        if ($out !== null) {
                            $ids = [];
                            for ($i = $start; $i <= $end; $i++) {
                                if ($i !== $out) {
                                    $ids[] = (int) $list[$i]['receiving_id'];
                                }
                            }

                            return $ids;
                        }
                    }
                    // this receiving is inside the run once it goes on; past the amount even without the largest one
                    // inside, no longer run comes back to it
                    if ($end > $start) {
                        $largest_inside = max($largest_inside, (int) $list[$end]['total']);
                    }
                    if ($sum - $largest_inside > $amount * (1 + self::CLOSE)) {
                        break;
                    }
                }
            }
        }

        return [];
    }

    /** a paper of no supplier, or a receiving of none, fits any; else the same supplier */
    private static function same_supplier(array $item, array $receiving): bool
    {
        return (int) $item['supplier_id'] === 0 || (int) $receiving['supplier_id'] === 0 || (int) $item['supplier_id'] === (int) $receiving['supplier_id'];
    }

    /** days from a to b ('Y-m-d'), negative when b is before a */
    public static function days_between(string $a, string $b): int
    {
        return (int) round((strtotime($b . ' 12:00:00 UTC') - strtotime($a . ' 12:00:00 UTC')) / 86400);
    }

    /**
     * The months the papers cover ('Y-m' => true): a DR's month, every month of a statement's period. A receiving is
     * looked for on paper only in these: before the owner files papers, every receiving would be "without one".
     * @param list<array{kind: string, paper_date: string, period_to: string}> $papers
     * @return array<string, true>
     */
    public static function months(array $papers): array
    {
        $months = [];
        foreach ($papers as $p) {
            if ($p['paper_date'] === '') {
                continue;
            }
            $from = substr($p['paper_date'], 0, 7);
            $to = $p['kind'] === 'statement' && $p['period_to'] !== '' ? substr($p['period_to'], 0, 7) : $from;
            for ($m = $from, $guard = 0; $m <= $to && $guard < 24; $m = date('Y-m', strtotime($m . '-01 +1 month')), $guard++) {
                $months[$m] = true;
            }
        }

        return $months;
    }

    /**
     * A statement's lines typed or pasted one per line: "DR number, date, amount" (commas, tabs or semicolons, as a
     * spreadsheet's copied cells come; the date as Y-m-d, m/d/Y or m/d/y; the amount with or without ₱ and thousands
     * commas). Lines that do not read are returned apart, with their line number, so the form can say which.
     * @return array{lines: list<array{reference: string, date: string, amount: int}>, bad: list<int>}
     */
    public static function parse_lines(string $text): array
    {
        $lines = [];
        $bad = [];
        foreach (preg_split('/\R/', $text) ?: [] as $i => $raw) {
            $raw = trim($raw);
            if ($raw === '') {
                continue;
            }
            // the date splits the line: the DR number before it, the amount after it (whose thousands commas would
            // otherwise read as separators)
            $date = null;
            if (preg_match_all('#(?<![\d/-])(\d{4}-\d{1,2}-\d{1,2}|\d{1,2}/\d{1,2}/(?:\d{4}|\d{2}))(?![\d/-])#', $raw, $m, PREG_OFFSET_CAPTURE) > 0) {
                [$found, $at] = end($m[1]);
                $date = self::date($found);
                $reference = trim(substr($raw, 0, $at), " \t,;\"");
                $amount = trim(substr($raw, $at + strlen($found)), " \t,;\"");
            }
            $centavos = $date !== null ? self::centavos($amount) : null;
            if ($date === null || $centavos === null || self::ref_key($reference) === '') {
                $bad[] = $i + 1;
                continue;
            }
            $lines[] = ['reference' => mb_substr($reference, 0, 60), 'date' => $date, 'amount' => $centavos];
        }

        return ['lines' => $lines, 'bad' => $bad];
    }

    /** the words a DR's total sits beside, strongest first; and the lines that are not the total */
    private const TOTAL_WORDS = ['GRAND TOTAL', 'TOTAL AMOUNT DUE', 'AMOUNT DUE', 'TOTAL AMOUNT', 'NET AMOUNT', 'TOTAL SALES', 'TOTAL'];
    private const NOT_TOTAL = ['SUBTOTAL', 'SUB TOTAL', 'SUB-TOTAL', 'VATABLE', 'VAT AMOUNT', 'VAT-EXEMPT', 'VAT EXEMPT', 'ZERO RATED', 'LESS', 'DISCOUNT', 'TOTAL QTY', 'TOTAL QUANTITY', 'NO. OF ITEMS'];
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    /**
     * What a DR photo's text says (#144; owner, 2026-10-28: "scanning it will run a ocr model from china most
     * leightweight. with limitation.", dialog: pre-fill + DR photos only): its number, date, total and the supplier
     * it is from, read from the lines the browser's OCR found (public/js/rpos-papers-ocr.js). Only a guess for the
     * form to show, never saved by itself; a field not found is ''. A date more than a year back or a week ahead is
     * taken for a misread.
     * @param list<string> $lines the OCR's lines, top to bottom
     * @param list<array{person_id: int|string, name: string}> $suppliers
     * @return array{reference: string, date: string, total: string, supplier_id: int}
     */
    public static function read_dr(array $lines, array $suppliers, string $today): array
    {
        $lines = array_values(array_filter(array_map(static fn ($l): string => trim(preg_replace('/\s+/', ' ', (string) $l) ?? ''), $lines), static fn (string $l): bool => $l !== ''));

        return ['reference' => self::read_number($lines), 'date' => self::read_date($lines, $today), 'total' => self::read_total($lines), 'supplier_id' => self::read_supplier($lines, $suppliers)];
    }

    /** the DR / invoice number: after "DR", "Invoice", "SI", "No." or "#"; a run of 3 or more digits (letters and dashes kept) */
    private static function read_number(array $lines): string
    {
        $patterns = [
            '/\b(?:D\.?\s?R\.?|DELIVERY\s+RECEIPT|(?:SALES\s+|CHARGE\s+)?INVOICE|S\.?\s?I\.?)\s*(?:NO\.?|N[O0]|#|NUMBER)?\s*[:.#]?\s*([A-Z]{0,3}-?\d{3,}[A-Z0-9-]*)/i',
            '/(?:\bNO\.?|\bN[O0]\b|#)\s*[:.]?\s*([A-Z]{0,3}-?\d{3,}[A-Z0-9-]*)/i',
        ];
        foreach ($patterns as $re) {
            foreach ($lines as $line) {
                // a phone number, a TIN or a date is not the DR's number
                if (preg_match('/\b(TIN|TEL|PHONE|CEL|MOBILE|CONTACT|DATE)\b/i', $line) === 1 && preg_match('/\b(DR|INVOICE|NO)\b/i', $line) !== 1) {
                    continue;
                }
                if (preg_match($re, $line, $m) === 1 && self::ref_key($m[1]) !== '') {
                    return strtoupper(rtrim($m[1], '-'));
                }
            }
        }

        return '';
    }

    /** the paper's date: on a line that says DATE if there is one, else the first date that reads */
    private static function read_date(array $lines, string $today): string
    {
        $found = [];
        foreach ($lines as $i => $line) {
            foreach (self::dates_in($line) as $d) {
                $found[] = [preg_match('/\bDATE\b/i', $line) === 1 ? 0 : 1, $i, $d];
            }
        }
        usort($found, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $from = date('Y-m-d', (int) strtotime($today . ' -1 year'));
        $to = date('Y-m-d', (int) strtotime($today . ' +7 days'));
        foreach ($found as [, , $d]) {
            if ($d >= $from && $d <= $to) {
                return $d;
            }
        }

        return '';
    }

    /** @return list<string> the dates a line has ('Y-m-d'): 10/26/2026, 10-26-26, 2026-10-26, Oct 26, 2026, 26 Oct 2026 */
    private static function dates_in(string $line): array
    {
        $out = [];
        if (preg_match_all('#\b(\d{1,2})[/.-](\d{1,2})[/.-](\d{4}|\d{2})\b#', $line, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [, $a, $b, $y]) {
                $y = strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
                if (checkdate((int) $a, (int) $b, $y)) {
                    $out[] = sprintf('%04d-%02d-%02d', $y, (int) $a, (int) $b);
                }
            }
        }
        if (preg_match_all('#\b(\d{4})-(\d{1,2})-(\d{1,2})\b#', $line, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [, $y, $a, $b]) {
                if (checkdate((int) $a, (int) $b, (int) $y)) {
                    $out[] = sprintf('%04d-%02d-%02d', (int) $y, (int) $a, (int) $b);
                }
            }
        }
        $month = '(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)[A-Z]*\.?';
        if (preg_match_all('#\b' . $month . '\s*(\d{1,2}),?\s*(\d{4})\b#i', $line, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [, $mon, $d, $y]) {
                $mo = self::MONTHS[strtoupper($mon)];
                if (checkdate($mo, (int) $d, (int) $y)) {
                    $out[] = sprintf('%04d-%02d-%02d', (int) $y, $mo, (int) $d);
                }
            }
        }
        if (preg_match_all('#\b(\d{1,2})\s*' . $month . ',?\s*(\d{4})\b#i', $line, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [, $d, $mon, $y]) {
                $mo = self::MONTHS[strtoupper($mon)];
                if (checkdate($mo, (int) $d, (int) $y)) {
                    $out[] = sprintf('%04d-%02d-%02d', (int) $y, $mo, (int) $d);
                }
            }
        }

        return $out;
    }

    /**
     * The total as typed in the form ("1,234.50"): beside the strongest total word. A total line whose amount does not
     * read cleanly ("DUE,228.00": its "1" lost) leaves it '' for the owner, never a guess; only a paper with no total
     * line at all takes its largest amount.
     */
    private static function read_total(array $lines): string
    {
        $money = static function (string $line): array {
            preg_match_all('/(?<![\d.,])(\d{1,3}(?:,\d{3})+(?:\.\d{2})?|\d+\.\d{2})(?![\d])/', $line, $m);

            return array_map(static fn (string $v): int => (int) round((float) str_replace(',', '', $v) * 100), $m[1]);
        };
        $total_line = false;
        foreach (self::TOTAL_WORDS as $word) {
            foreach ($lines as $i => $line) {
                $upper = strtoupper($line);
                if (!str_contains($upper, $word) || array_filter(self::NOT_TOTAL, static fn (string $not): bool => str_contains($upper, $not)) !== []) {
                    continue;
                }
                $total_line = true;
                // the amount on the line, else on the next (a total's figure often sits under or beside it)
                $amounts = $money($line) ?: $money($lines[$i + 1] ?? '');
                if ($amounts !== []) {
                    return number_format(max($amounts) / 100, 2);
                }
            }
        }
        if ($total_line) {
            return '';
        }
        $all = [];
        foreach ($lines as $line) {
            $all = array_merge($all, $money($line));
        }

        return $all === [] ? '' : number_format(max($all) / 100, 2);
    }

    /** the supplier whose name's words show in the paper's first lines (most of them), else 0 */
    private static function read_supplier(array $lines, array $suppliers): int
    {
        $head = ' ' . preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(implode(' ', array_slice($lines, 0, 8)))) . ' ';
        $common = ['INC', 'CORP', 'CORPORATION', 'CO', 'LTD', 'THE', 'AND', 'OF', 'SAMPLE', 'TRADING', 'ENTERPRISES', 'ENTERPRISE', 'PHARMA', 'PHARMACEUTICAL', 'DISTRIBUTOR', 'DISTRIBUTORS', 'DRUG', 'DRUGS', 'MEDICAL', 'SUPPLY', 'SUPPLIES', 'PHILS', 'PHILIPPINES'];
        $best = [0.0, 0, 0];
        foreach ($suppliers as $s) {
            $words = array_values(array_diff(array_filter(explode(' ', (string) preg_replace('/[^A-Z0-9]+/', ' ', strtoupper((string) $s['name']))), static fn (string $w): bool => strlen($w) >= 3), $common));
            if ($words === []) {
                $words = array_values(array_filter(explode(' ', (string) preg_replace('/[^A-Z0-9]+/', ' ', strtoupper((string) $s['name']))), static fn (string $w): bool => strlen($w) >= 3));
            }
            if ($words === []) {
                continue;
            }
            $hits = count(array_filter($words, static fn (string $w): bool => str_contains($head, ' ' . $w . ' ')));
            $score = $hits / count($words);
            if ($score >= 0.6 && [$score, $hits] > [$best[0], $best[2]]) {
                $best = [$score, (int) $s['person_id'], $hits];
            }
        }

        return $best[1];
    }

    /** a typed date as 'Y-m-d', or null */
    public static function date(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})$#', $text, $m)) {
            [$mo, $d, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $y = $y < 100 ? 2000 + $y : $y;
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) && $y >= 2000 && $y <= 2100 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** a typed amount in centavos ("1,234.50", "₱ 1234.5"), or null */
    public static function centavos(string $text): ?int
    {
        $text = str_replace([',', '₱', 'PHP', 'Php', ' '], '', trim($text));
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $text)) {
            return null;
        }

        return (int) round((float) $text * 100);
    }
}

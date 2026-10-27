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
     * tried; [] when none does. A delivery split into many one-line receivings is found this way.
     * @param list<array> $near
     * @return list<int>
     */
    private static function summed(array $near, int $amount): array
    {
        $by_person = [];
        foreach ($near as $r) {
            $by_person[(int) $r['employee_id']][] = $r;
        }
        foreach ($by_person as $list) {
            usort($list, static fn (array $a, array $b): int => [$a['date'], $a['receiving_id']] <=> [$b['date'], $b['receiving_id']]);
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

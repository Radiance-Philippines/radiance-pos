<?php
use Radiance\Pos\Dr_parser;

/**
 * The plain rules of a receiving draft (#195, #196; no database, no session: tests/ReceivingDraftsRulesTest.php).
 *
 * Quantities x1000, money in centavos, as the draft's tables keep them (migrations/0031, 0032):
 * - a line's DR unit is what its price is for: a box of B when "A X B" is priced per box, else the DR's piece;
 *   dr_qty is how many of them, unit_size the DR pieces in one (core/Pos/Dr_parser::check);
 * - the supplier's wording remembered (rpos_supplier_item_aliases) gives the item and its factor: the shop's units in
 *   ONE DR PIECE (normally 1000 = 1). The same wording comes as "1 X100" on one DR and "50 CAP" on another, so the box
 *   size always comes from the line's own quantity: the line's pack_factor (shop units per DR unit) is
 *   unit_size x the factor;
 * - qty_here (this branch) and qty_other (for other branches, a number only) are in DR units and add up to dr_qty;
 *   the shop's units received here are qty_here x pack_factor; cost is the amount over all the shop's units;
 * - the checks: qty x price = amount on each line, the lines add up to their page's Page Total, the pages chain to the
 *   Running Total. What blocks a submit is listed; a price far from the item's cost is only marked;
 * - the approver is never the one who created, last edited or submitted the draft;
 * - a DR attached to a receiving made by hand (#205, status 'attached') never moves stock: it needs its number and
 *   date, and its lines (optional) must read as the DR does; whoever may change the receiving attaches it, or the
 *   person who made it in its first ATTACH_OWN_HOURS hours.
 */
final class Draft_rules
{
    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'historical', 'attached'];
    /** the longest DR number a receiving keeps (receivings.reference: Receivings_rules::MAX_REFERENCE) */
    public const MAX_DR_NO = 32;
    public const MAX_TEXT = 120;
    public const MAX_LINES = 300;
    public const MAX_PAGES = 12;
    /** a draft still not approved this many hours after its DR's day ended tells the owner (Draft_store::notify_overdue) */
    public const OVERDUE_HOURS = 24;
    /** the person who made a receiving attaches its DR within this many hours of making it (#205) */
    public const ATTACH_OWN_HOURS = 24;
    /** what an attached DR (#205) may still leave open: its lines are optional, so are their items and branches */
    public const ATTACH_OPEN = ['rpos_drafts_problem_no_item', 'rpos_drafts_problem_location', 'rpos_drafts_problem_split', 'rpos_drafts_problem_no_lines', 'rpos_drafts_problem_supplier'];

    /**
     * A line's derived fields from what is printed and what the person set
     * @param array{dr_qty_text: string, price: int, amount: int, qty_here?: ?int, qty_other?: ?int, factor?: ?int, item_id?: int, item_cost?: int} $in
     *   factor: the shop's units per DR piece x1000 (the alias'; null = 1000); qty_here / qty_other null = all here
     * @return array{dr_qty: int, dr_unit: string, unit_size: int, pack_factor: int, factor: int, qty_here: int, qty_other: int,
     *               units_here: int, cost: int, check: array, flags: list<string>}
     */
    public static function line(array $in): array
    {
        $check = Dr_parser::check((string) $in['dr_qty_text'], (int) $in['price'] > 0 ? (int) $in['price'] : null, (int) $in['amount'] > 0 ? (int) $in['amount'] : null);
        $q = Dr_parser::qty((string) $in['dr_qty_text']);
        $unit_size = max(1, (int) $check['unit_size']);
        $dr_qty = $check['units'] !== null ? (int) round($check['units'] * 1000) : 0;
        $factor = max(1, (int) ($in['factor'] ?? 1000));
        $pack = $unit_size * $factor;
        $here = $in['qty_here'] ?? null;
        $other = $in['qty_other'] ?? null;
        if ($here === null && $other === null) {
            [$here, $other] = [$dr_qty, 0];
        } elseif ($here === null) {
            $here = max(0, $dr_qty - (int) $other);
        } elseif ($other === null) {
            $other = max(0, $dr_qty - (int) $here);
        }
        $flags = [];
        if (!$check['ok']) {
            $flags[] = $check['why'] === 'no_price' ? 'no_price' : 'arith';
        }
        if ($dr_qty <= 0) {
            $flags[] = 'qty';
        }
        if ((int) $here + (int) $other !== $dr_qty || $here < 0 || $other < 0) {
            $flags[] = 'split';
        }
        $all_units = self::shop_units($dr_qty, $pack);
        $cost = $all_units > 0 ? (int) round((int) $in['amount'] * 1000 / $all_units) : 0;
        if ((int) ($in['item_id'] ?? 0) <= 0 && (int) $here > 0) {
            $flags[] = 'no_item';
        } elseif ((int) ($in['item_id'] ?? 0) > 0 && !Draft_match::price_ok($cost > 0 ? (float) $cost : null, (int) ($in['item_cost'] ?? 0))) {
            $flags[] = 'price';
        }
        $unit = $unit_size > 1 ? 'X' . $unit_size : ($q['unit'] !== '' ? $q['unit'] : '');

        return ['dr_qty' => $dr_qty, 'dr_unit' => $unit, 'unit_size' => $unit_size, 'pack_factor' => $pack, 'factor' => $factor,
            'qty_here' => (int) $here, 'qty_other' => (int) $other, 'units_here' => self::shop_units((int) $here, $pack), 'cost' => $cost, 'check' => $check, 'flags' => $flags];
    }

    /** the flags that keep a draft from being submitted (a price far from the cost is only shown) */
    public const BLOCKING = ['arith', 'no_price', 'qty', 'split', 'no_item'];

    /**
     * The shop's units (x1000) in $dr_qty DR units (x1000) of $pack shop units each (x1000), to the thousandth. A DR unit
     * kept to 3 decimals ("1 X 30 — 20 TAB" is 1.667 boxes of 30) is off by at most half a thousandth of its pack, so a
     * result that close to a whole unit is that whole unit (50 pieces, not 50.01)
     */
    public static function shop_units(int $dr_qty, int $pack): int
    {
        $units = (int) round($dr_qty * $pack / 1000);
        $whole = (int) round($units / 1000) * 1000;
        $slack = (int) ceil($pack / 2000) + 1;

        return abs($units - $whole) <= $slack ? $whole : $units;
    }

    /**
     * The draft's checks: each page's lines against its Page Total, the pages' chain to the Running Total, and what
     * still keeps it from being submitted
     * @param array<string, mixed> $draft
     * @param list<array<string, mixed>> $pages rpos_receiving_draft_pages rows (page, page_total, running_total)
     * @param list<array<string, mixed>> $lines lines with 'page', 'amount' and their derived 'flags'
     * @return array{pages: array<int, array{sum: int, page_total: int, running_total: int, sum_ok: ?bool, chain: int, chain_ok: ?bool}>,
     *               total: int, problems: list<array{key: string, args: list<string>, line_id?: int, page?: int}>}
     *   sum_ok / chain_ok null: no total printed to check against; total: what the DR comes to (the last running
     *   total when it reads, else the lines' sum)
     */
    public static function checks(array $draft, array $pages, array $lines): array
    {
        $by_page = [];
        foreach ($pages as $p) {
            $by_page[(int) $p['page']] = ['sum' => 0, 'page_total' => (int) $p['page_total'], 'running_total' => (int) $p['running_total'], 'sum_ok' => null, 'chain' => 0, 'chain_ok' => null];
        }
        $problems = [];
        $sum_all = 0;
        foreach ($lines as $l) {
            $page = (int) $l['page'];
            $by_page[$page] ??= ['sum' => 0, 'page_total' => 0, 'running_total' => 0, 'sum_ok' => null, 'chain' => 0, 'chain_ok' => null];
            $by_page[$page]['sum'] += (int) $l['amount'];
            $sum_all += (int) $l['amount'];
            foreach ((array) ($l['flags'] ?? []) as $flag) {
                if (in_array($flag, self::BLOCKING, true)) {
                    $problems[] = ['key' => 'rpos_drafts_problem_' . $flag, 'args' => [(string) $page, (string) (int) $l['line'], (string) $l['dr_text']], 'line_id' => (int) ($l['line_id'] ?? 0), 'page' => $page];
                }
            }
        }
        ksort($by_page);
        $run = 0;
        $last_running = 0;
        foreach ($by_page as $n => &$p) {
            if ($p['page_total'] > 0) {
                $p['sum_ok'] = $p['sum'] === $p['page_total'];
                if (!$p['sum_ok']) {
                    $problems[] = ['key' => 'rpos_drafts_problem_page_sum', 'args' => [(string) $n, self::money($p['sum']), self::money($p['page_total'])], 'page' => $n];
                }
            }
            $run += $p['page_total'] > 0 ? $p['page_total'] : $p['sum'];
            $p['chain'] = $run;
            if ($p['running_total'] > 0) {
                $p['chain_ok'] = $p['running_total'] === $run;
                $last_running = $p['running_total'];
                if (!$p['chain_ok']) {
                    $problems[] = ['key' => 'rpos_drafts_problem_chain', 'args' => [(string) $n, self::money($run), self::money($p['running_total'])], 'page' => $n];
                }
            }
        }
        unset($p);
        if ($lines === []) {
            $problems[] = ['key' => 'rpos_drafts_problem_no_lines', 'args' => []];
        }
        foreach (['supplier_id' => 'rpos_drafts_problem_supplier', 'location_id' => 'rpos_drafts_problem_location'] as $field => $key) {
            if ((int) ($draft[$field] ?? 0) <= 0) {
                $problems[] = ['key' => $key, 'args' => []];
            }
        }
        if (trim((string) ($draft['dr_no'] ?? '')) === '') {
            $problems[] = ['key' => 'rpos_drafts_problem_dr_no', 'args' => []];
        } elseif (mb_strlen((string) $draft['dr_no'], 'UTF-8') > self::MAX_DR_NO) {
            $problems[] = ['key' => 'rpos_drafts_problem_dr_no_long', 'args' => [(string) self::MAX_DR_NO]];
        }
        if (self::date((string) ($draft['dr_date'] ?? '')) === null) {
            $problems[] = ['key' => 'rpos_drafts_problem_date', 'args' => []];
        }
        $total = $last_running > 0 && end($by_page) !== false && (end($by_page)['running_total'] ?? 0) > 0 ? $last_running : $sum_all;

        return ['pages' => $by_page, 'total' => $total, 'problems' => $problems];
    }

    /**
     * Why $person may not approve or reject the draft (a language key), or null when they may: only a submitted
     * draft, never by the one who created it, last edited it or submitted it (owner, 2026-11-01: "the one who uploads
     * a DR never approves it")
     */
    public static function approval_refusal(array $draft, int $person): ?string
    {
        if ((string) $draft['status'] !== 'submitted') {
            return 'rpos_drafts_refused_not_submitted';
        }
        if ($person <= 0 || in_array($person, [(int) $draft['created_by'], (int) $draft['updated_by'], (int) $draft['submitted_by']], true)) {
            return 'rpos_drafts_refused_self';
        }

        return null;
    }

    /**
     * What keeps a DR from being attached to its receiving (#205): the checks' problems but those ATTACH_OPEN leaves
     * open (the DR's number and date are needed; lines typed must add up)
     * @param list<array{key: string}> $problems Draft_rules::checks' problems
     * @return list<array>
     */
    public static function attach_problems(array $problems): array
    {
        return array_values(array_filter($problems, static fn (array $p): bool => !in_array($p['key'], self::ATTACH_OPEN, true)));
    }

    /** $person made the receiving ($made_by at $made_at) and it is still within ATTACH_OWN_HOURS hours (#205) */
    public static function attach_own(int $made_by, string $made_at, int $person, \DateTimeImmutable $now): bool
    {
        $made = strtotime($made_at);

        return $person > 0 && $person === $made_by && $made !== false && $now->getTimestamp() - $made <= self::ATTACH_OWN_HOURS * 3600;
    }

    /** a draft that can still be changed */
    public static function editable(array $draft): bool
    {
        return (string) $draft['status'] === 'draft';
    }

    /**
     * When a draft still waiting tells the owner: OVERDUE_HOURS after its DR's day ended (its creation when it has no
     * date yet), 'Y-m-d H:i:s'
     */
    public static function overdue_at(array $draft): string
    {
        $day = self::date((string) ($draft['dr_date'] ?? ''));
        $from = $day !== null ? strtotime($day . ' 00:00:00 +1 day') : strtotime((string) $draft['created_at']);

        return date('Y-m-d H:i:s', (int) $from + self::OVERDUE_HOURS * 3600);
    }

    /** the supplier's wording for the alias memory: upper case, single spaces */
    public static function dr_key(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper($text, 'UTF-8')));
    }

    /** a DR's expiry as printed ("2027/11", "11/2027", "2027-11-15", "/") -> 'Y-m-d' (a month: its last day) or '' */
    public static function expiry(string $printed): string
    {
        $t = trim($printed);
        if (preg_match('#^(\d{4})[/-](\d{1,2})$#', $t, $m) === 1 || preg_match('#^(\d{1,2})[/-](\d{4})$#', $t, $n) === 1) {
            [$y, $mo] = isset($m[1]) ? [(int) $m[1], (int) $m[2]] : [(int) $n[2], (int) $n[1]];

            return $mo >= 1 && $mo <= 12 && $y >= 2000 && $y <= 2100 ? date('Y-m-t', (int) mktime(0, 0, 0, $mo, 1, $y)) : '';
        }
        if (preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $t, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
        }

        return '';
    }

    /** a kept expiry as its box shows it: a month's last day as the DR prints it ("2027/11"), any other day 'Y-m-d' */
    public static function expiry_input(string $ymd): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) !== 1) {
            return '';
        }

        return (int) $m[3] === (int) date('t', (int) mktime(0, 0, 0, (int) $m[2], 1, (int) $m[1])) ? $m[1] . '/' . $m[2] : $ymd;
    }

    /** a typed date ('Y-m-d' or m/d/Y) -> 'Y-m-d', or null */
    public static function date(string $text): ?string
    {
        return \Radiance\Papers::date($text);
    }

    /** a typed amount ("1,234.50") -> centavos, or null */
    public static function centavos(string $text): ?int
    {
        return trim($text) === '' ? 0 : \Radiance\Papers::centavos($text);
    }

    /** a typed quantity ("2", "1.5") -> x1000, or null */
    public static function thousandths(string $text): ?int
    {
        $t = str_replace(',', '', trim($text));
        if (preg_match('/^\d{1,7}(\.\d{1,3})?$/', $t) !== 1) {
            return null;
        }

        return (int) round((float) $t * 1000);
    }

    /** x1000 -> "2", "1.5", "1.667" */
    public static function qty_text(int $thousandths): string
    {
        $s = number_format($thousandths / 1000, 3, '.', '');

        return rtrim(rtrim($s, '0'), '.');
    }

    /** centavos as the shop writes money */
    public static function money(int $centavos): string
    {
        return '₱' . number_format($centavos / 100, 2);
    }

    /** centavos as a form's box shows them ("1234.50") */
    public static function money_input(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }
}

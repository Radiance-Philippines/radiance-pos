<?php
namespace Radiance\Pos;

/**
 * A supplier's DR (delivery receipt) read off its photo (#196; owner, 2026-11-01: an Upload DR in the browser, "no
 * outside service"). The browser's OCR (public/js/rpos-papers-ocr.js' reader, tools/ocr/) gives the page's text lines,
 * top to bottom, each line's words left to right; this turns them into what the DR says:
 *
 *   the header  the DR / order number, the date, the instruction line, "Page 1 of 2";
 *   the lines   QTY | DESCRIPTION | LOT | EXPIRE | PRICE | AMOUNT, with the section heading each one is under
 *               ("Fourth Floor");
 *   the footer  the Page Total and the VAT Inclusive Running Total (the running total chains the pages).
 *
 * A line is read from its right end: the amount and the price (money, "1,234.56"), then the expiry ("2027/11", or
 * "/" printed for none), then the lot ("L032399", or "-"), then from its left the quantity ("30 KIT", "2 X 6",
 * "1 X 500 + 100 TAB", "2 X 12 — 6 JAR"); what is left is the description. A line that starts like one but does not
 * read is kept in 'unread' with its words, never dropped, so the person types it.
 *
 * Then the arithmetic self-check of one line (check()): qty x price = amount, where "A X B" may be priced per box of
 * B or per piece, and "A X B + R" (or "— R", or "A X B R TAB") is A x B + R pieces priced per B. A line that fits
 * no reading of its quantity is a misread to look at. Pure: no database, no session (tests/DrParserTest.php).
 */
final class Dr_parser
{
    /** the unit words a DR's quantity column uses (upper case); a word not here is the description's */
    public const UNITS = ['BOT', 'BOTS', 'BTL', 'BTLS', 'BOTTLE', 'BOTTLES', 'PCS', 'PC', 'PIECE', 'PIECES', 'TAB', 'TABS', 'TABLET', 'TABLETS',
        'CAP', 'CAPS', 'CAPSULE', 'CAPSULES', 'BOX', 'BOXES', 'BX', 'PACK', 'PACKS', 'PCK', 'PK', 'KIT', 'KITS', 'FLAP', 'FLAPS', 'SAC', 'SACH', 'SACHET',
        'SACHETS', 'TUBE', 'TUBES', 'JAR', 'JARS', 'AMP', 'AMPS', 'AMPULE', 'VIAL', 'VIALS', 'ROLL', 'ROLLS', 'BAG', 'BAGS', 'CAN', 'CANS', 'PAIR',
        'PAIRS', 'SET', 'SETS', 'DOZ', 'STRIP', 'STRIPS', 'BLISTER', 'TIN', 'TINS', 'GAL', 'LTR', 'REAM', 'UNIT', 'UNITS', 'EA', 'CTN', 'CASE'];

    /** money as a DR prints it: 1,234.56 or 1234.56 */
    private const MONEY = '/^(?:\d{1,3}(?:,\d{3})+|\d+)\.\d{2}$/';
    /** the words of the lines' column heading */
    private const COLUMNS = ['QTY', 'QUANTITY', 'DESCRIPTION', 'ARTICLES', 'LOT', 'EXPIRE', 'EXPIRY', 'PRICE', 'AMOUNT'];

    /**
     * A page's OCR lines -> the DR's header, lines and totals
     * @param list<string> $lines top to bottom
     * @return array{header: array{dr_no: string, date: string, instruction: string, page: int, pages: int},
     *               lines: list<array{line: int, qty_text: string, description: string, lot: string, expiry: string,
     *                                 price: ?int, amount: ?int, section: string, raw: string}>,
     *               page_total: ?int, running_total: ?int, unread: list<string>}
     *         money in centavos (null: not printed / not read); date 'Y-m-d' or ''
     */
    public static function parse(array $lines): array
    {
        $lines = array_values(array_filter(array_map(static fn ($l): string => trim((string) preg_replace('/\s+/u', ' ', (string) $l)), $lines), static fn (string $l): bool => $l !== ''));
        $header = ['dr_no' => '', 'date' => '', 'instruction' => '', 'page' => 0, 'pages' => 0];
        $out = [];
        $unread = [];
        $page_total = null;
        $running_total = null;
        $section = '';
        $columns_seen = false;
        $after_total = false;
        foreach ($lines as $i => $line) {
            $upper = mb_strtoupper($line, 'UTF-8');
            $next = $lines[$i + 1] ?? '';
            // the footer's totals (their figure beside the words, else alone on the next line)
            $is_running = preg_match('/RUNNING\s*TOTAL/', $upper) === 1;
            $is_page = preg_match('/\bPAGE\s*TOTAL\b/', $upper) === 1;
            if ($is_running || $is_page) {
                // both on one line (the reader can put them side by side): each takes the figure after its own words
                if ($is_page) {
                    $page_total ??= self::money_after($upper, '/\bPAGE\s*TOTAL\b/') ?? ($is_running ? null : self::money_alone($next));
                }
                if ($is_running) {
                    $running_total ??= self::money_after($upper, '/RUNNING\s*TOTAL/') ?? self::money_alone($next);
                }
                $after_total = true;
                continue;
            }
            if (preg_match('/\bPAGE\s*(\d{1,2})\s*(?:OF|\/)\s*(\d{1,2})\b/', $upper, $m) === 1 && $header['page'] === 0) {
                $header['page'] = (int) $m[1];
                $header['pages'] = (int) $m[2];
            }
            if ($header['dr_no'] === '' && preg_match('/\b(?:ORDER|D\.?\s?R\.?|DELIVERY\s+RECEIPT|(?:SALES\s+|CHARGE\s+)?INVOICE|S\.?\s?I\.?)\s*(?:NO\.?|N[O0]\.?|#|NUMBER)\s*[:.#]?\s*([A-Z]{0,3}-?\d{3,}[A-Z0-9-]*)/', $upper, $m) === 1) {
                $header['dr_no'] = rtrim($m[1], '-');
                if (self::is_header_only($upper)) {
                    continue;
                }
            }
            if ($header['date'] === '' && preg_match('#\bDATE\s*[:.]?\s*(\d{1,2})[/.-](\d{1,2})[/.-](\d{4}|\d{2})\b#', $upper, $m) === 1) {
                $y = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
                if (checkdate((int) $m[1], (int) $m[2], $y)) {
                    $header['date'] = sprintf('%04d-%02d-%02d', $y, (int) $m[1], (int) $m[2]);
                }
                if (self::is_header_only($upper)) {
                    continue;
                }
            }
            if ($header['instruction'] === '' && preg_match('/\bINSTRUCTIONS?\s*[:.]?\s*(.*)$/iu', $line, $m) === 1) {
                $header['instruction'] = trim($m[1]);
                continue;
            }
            $words = explode(' ', $upper);
            if (count(array_intersect($words, self::COLUMNS)) >= 3) {
                $columns_seen = true;
                continue;
            }
            if ($after_total) {
                continue; // the signatures, the printed time, the page number
            }
            $read = self::article($line);
            if ($read !== null) {
                $out[] = $read + ['line' => count($out) + 1, 'section' => $section, 'raw' => $line];
                continue;
            }
            // a line among the DR's lines that starts with a quantity but did not read: the person types it
            if (($columns_seen || $out !== []) && preg_match('/^\d+\s*(?:X\s*\d+|[A-Z]{2,})\b/', $upper) === 1 && mb_strlen($line, 'UTF-8') > 12) {
                $unread[] = $line;
                continue;
            }
            // a section heading: words only, short, among the lines (after the columns' heading when there is one)
            if (($columns_seen || $out !== []) && preg_match('/\d/', $line) !== 1 && mb_strlen($line, 'UTF-8') <= 40 && preg_match('/^[\p{L} .,&\'()\/-]+$/u', $line) === 1) {
                $section = $line;
            }
        }

        return ['header' => $header, 'lines' => $out, 'page_total' => $page_total, 'running_total' => $running_total, 'unread' => $unread];
    }

    /**
     * One article line read, or null when it is not one
     * @return array{qty_text: string, description: string, lot: string, expiry: string, price: ?int, amount: ?int}|null
     */
    public static function article(string $line): ?array
    {
        $tokens = explode(' ', trim((string) preg_replace('/\s+/u', ' ', $line)));
        $money = static fn (?string $t): bool => $t !== null && preg_match(self::MONEY, $t) === 1;
        if (count($tokens) < 3 || !$money(end($tokens))) {
            return null;
        }
        $amount = self::centavos((string) array_pop($tokens));
        $price = $money(end($tokens) ?: null) ? self::centavos((string) array_pop($tokens)) : null;
        $expiry = '';
        $lot = '';
        $last = end($tokens) ?: '';
        if (preg_match('#^(?:\d{4}[/-]\d{1,2}|\d{1,2}[/-]\d{4}|\d{4}[/-]\d{1,2}[/-]\d{1,2}|\d{1,2}[/-]\d{1,2}[/-]\d{2,4}|/|-/-)$#', $last) === 1) {
            $expiry = (string) array_pop($tokens);
            // the lot: the word before the expiry ("-" printed for none)
            if (count($tokens) >= 3) {
                $lot = (string) array_pop($tokens);
                // "(RED)186YPE": the description's last word and the lot printed with no space between
                if (preg_match('/^(.*\))([A-Z0-9][A-Z0-9-]*)$/i', $lot, $m) === 1) {
                    $tokens[] = $m[1];
                    $lot = $m[2];
                }
            }
        } elseif ($last === '-') {
            $lot = (string) array_pop($tokens);
        }
        $rest = implode(' ', $tokens);
        $qty = self::qty_prefix($rest);
        if ($qty === null) {
            return null;
        }
        $description = trim(substr($rest, strlen($qty)));
        if ($description === '') {
            return null;
        }

        return ['qty_text' => trim($qty), 'description' => $description, 'lot' => $lot, 'expiry' => $expiry, 'price' => $price, 'amount' => $amount];
    }

    /** the quantity at the start of a line as printed ("30 KIT", "2 X 6", "1 X 500 + 100 TAB"), or null */
    public static function qty_prefix(string $text): ?string
    {
        $units = implode('|', self::UNITS);
        $dash = '(?:\s*(?:[-+]|—|–|一)\s*|\s+)';
        // A X B, then a remainder of pieces with its unit word ("+ 100 TAB", "— 6 JAR", " 20 TAB")
        if (preg_match('/^(\d+\s*[Xx×]\s*\d+(?:' . $dash . '\d+\s*(?:' . $units . ')\b)?(?:\s*(?:' . $units . ')\b)?)/iu', $text, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^(\d+(?:\.\d+)?\s*(?:' . $units . ')\b\.?)/iu', $text, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^(\d+)\s/', $text, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * A quantity as printed, read: "A X B" (boxes of B), its remainder R of pieces, the unit word; or a plain count N
     * @return array{a: ?int, b: ?int, r: int, n: ?float, unit: string, pieces: ?float, box: int, candidates: list<int>}
     *   pieces: what the quantity says in the DR's pieces (A x B + R, or N); box: pieces per box (B, else 1);
     *   candidates: every count the quantity could mean (compare_reads.py's qty_candidates)
     */
    public static function qty(string $text): array
    {
        $q = self::qty_norm($text);
        $nums = array_map('intval', preg_match_all('/\d+/', $q, $m) > 0 ? $m[0] : []);
        $c = array_fill_keys($nums, true);
        if (preg_match('/^(\d+) X (\d+)(?: (\d+))?(?: ([A-Z\']+))?/', $q, $m) === 1) {
            [$a, $b, $r] = [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)];
            foreach ([$a, $b, $a * $b, $a * $b + $r, $a + $r] as $v) {
                $c[$v] = true;
            }

            return ['a' => $a, 'b' => $b, 'r' => $r, 'n' => null, 'unit' => (string) ($m[4] ?? ''), 'pieces' => (float) ($a * $b + $r), 'box' => max(1, $b), 'candidates' => array_keys($c)];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)(?: ([A-Z\']+))?/', $q, $m) === 1) {
            return ['a' => null, 'b' => null, 'r' => 0, 'n' => (float) $m[1], 'unit' => (string) ($m[2] ?? ''), 'pieces' => (float) $m[1], 'box' => 1, 'candidates' => array_keys($c)];
        }

        return ['a' => null, 'b' => null, 'r' => 0, 'n' => null, 'unit' => '', 'pieces' => null, 'box' => 1, 'candidates' => array_keys($c)];
    }

    /** upper case, the dashes and pluses gone, " X " between a box's numbers ("2 X 12 — 6 JAR" -> "2 X 12 6 JAR") */
    public static function qty_norm(string $text): string
    {
        $q = mb_strtoupper(trim($text), 'UTF-8');
        $q = str_replace(['—', '–', '一', '×', '+'], ' ', $q);
        $q = (string) preg_replace('/\s-\s|\s-(?=\d)|(?<=\d)-\s/', ' ', $q);
        $q = (string) preg_replace('/(?<=\d)\s*X\s*(?=\d)/', ' X ', $q);

        return trim((string) preg_replace('/\s+/', ' ', $q));
    }

    /**
     * The arithmetic self-check of one line: qty x price = amount (compare_reads.py's gate). The price is per the DR's
     * unit (amount / price is a count the quantity can mean: a box, a piece) or, for a box with a remainder, per box
     * of B pieces (the per-piece price rounded on the DR: 0.6 centavo a piece + 2 centavos allowed).
     * @return array{ok: bool, why: string, per: int, units: ?float, pieces: ?float, unit_size: int}
     *   why: '' (ok), 'no_price' (no price or amount), 'units' (amount / price is whole but not the quantity), 'arith'
     *   (amount / price is no count); per: the price is for this many pieces when per a box with a remainder (else 1);
     *   units: the count the price multiplies (DR units, may be a fraction of a box); pieces: what came in the DR's
     *   pieces; unit_size: pieces per DR unit (the box when priced per box)
     */
    public static function check(string $qty_text, ?int $price, ?int $amount): array
    {
        $q = self::qty($qty_text);
        $fallback = ['per' => 1, 'units' => $q['a'] !== null ? (float) $q['a'] + ($q['b'] > 0 ? $q['r'] / $q['b'] : 0) : $q['n'], 'pieces' => $q['pieces'], 'unit_size' => $q['box']];
        if ($price === null || $amount === null || $price <= 0) {
            return ['ok' => false, 'why' => 'no_price'] + $fallback;
        }
        $n = $amount / $price;
        $cands = array_fill_keys($q['candidates'], true);
        $why = 'arith';
        $divisors = [1];
        if ($q['b'] !== null && $q['b'] > 1) {
            $divisors[] = $q['b'];
        }
        foreach ($divisors as $dv) {
            $pcs = $n * $dv;
            $pr = (int) round($pcs);
            $tol = $dv === 1 ? 1.0 : 0.6 * $pr + 2.0;
            $allowed = $cands;
            if ($dv > 1) {
                foreach (array_keys($cands) as $c) {
                    $allowed[$c * $dv] = true;
                }
            }
            if (abs($pr * $price / $dv - $amount) <= $tol + 1e-9 && isset($allowed[$pr])) {
                if ($dv > 1) {
                    return ['ok' => true, 'why' => '', 'per' => $dv, 'units' => $pr / $dv, 'pieces' => (float) $pr, 'unit_size' => $dv];
                }
                // per box (the count is A, with boxes of B) or per piece / per the DR's unit
                $box = $q['a'] !== null && $q['b'] > 1 && $pr === $q['a'] && $q['a'] * $q['b'] !== $q['a'] ? $q['b'] : 1;

                return ['ok' => true, 'why' => '', 'per' => 1, 'units' => (float) $pr, 'pieces' => (float) ($pr * $box), 'unit_size' => $box];
            }
            if ($dv === 1 && abs($pr * $price - $amount) <= 1) {
                $why = 'units';
            }
        }

        return ['ok' => false, 'why' => $why] + $fallback;
    }

    /** "1,234.56" -> 123456 */
    public static function centavos(string $money): int
    {
        [$whole, $cents] = explode('.', str_replace(',', '', $money)) + [1 => '0'];

        return (int) $whole * 100 + (int) str_pad(substr($cents, 0, 2), 2, '0');
    }

    /** the first figure written after a label on the same line ("Page Total: 23,564.15"); null when none */
    private static function money_after(string $line, string $label): ?int
    {
        if (preg_match($label, $line, $l, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $after = substr($line, (int) $l[0][1] + strlen($l[0][0]));
        if (preg_match('/(?<![\d.,])(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2})(?!\d)/', $after, $m) === 1) {
            return self::centavos($m[1]);
        }

        return null;
    }

    /** a line that is a figure and nothing else */
    private static function money_alone(string $line): ?int
    {
        $t = trim(str_replace(['₱', 'PHP', 'Php', 'P '], '', $line));

        return preg_match(self::MONEY, $t) === 1 ? self::centavos($t) : null;
    }

    /** a header line (number, date) that is not also an article line */
    private static function is_header_only(string $upper): bool
    {
        return preg_match('/\d\.\d{2}\s*$/', $upper) !== 1;
    }
}

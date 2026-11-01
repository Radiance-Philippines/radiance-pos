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

    /** the words around the columns' heading that are no line ("DESCRIPTION OF ARTICLES", "LOT NO.", "Vol Sin.") */
    private const COLUMN_NOISE = ['OF', 'ARTICLES', 'NO.', 'NO', 'VOL', 'SIN.', 'SIN', 'UNIT', 'ITEM', 'CODE', 'QTY.', 'U/M', ''];
    /** a lot printed "-" as the reader may give it */
    private const DASHES = ['-', '—', '–', '一', '_', '~', '--', '——'];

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
        $heading_above = '';
        $last_was_line = false;
        $first_date = '';
        $after_total = false;
        foreach ($lines as $i => $line) {
            $upper = mb_strtoupper($line, 'UTF-8');
            $next = $lines[$i + 1] ?? '';
            // the line just above, when it was a heading's words (only the very line above counts)
            $above = $heading_above;
            $heading_above = '';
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
            $column_words = count(array_intersect($words, self::COLUMNS));
            if ($column_words >= 3) {
                $columns_seen = true;
                continue;
            }
            // a piece of the columns' heading the reader put on a line of its own ("PRICE AMOUNT", "Vol Sin.")
            if (array_diff($words, self::COLUMNS, self::COLUMN_NOISE) === [] && ($column_words > 0 || $columns_seen)) {
                continue;
            }
            if (!$columns_seen && $out === []) {
                // before the lines: a DR number alone on its line, a date with its label elsewhere
                if ($header['dr_no'] === '' && preg_match('/^\d{5,10}$/', $line) === 1) {
                    $header['dr_no'] = $line;
                    continue;
                }
                if (preg_match('#\b(\d{1,2})/(\d{1,2})/(\d{4})\b#', $line, $m) === 1 && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
                    $first_date = $first_date === '' ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[1], (int) $m[2]) : $first_date;
                }
            }
            if ($after_total) {
                continue; // the signatures, the printed time, the page number
            }
            $read = self::article($line);
            if ($read !== null) {
                // the columns' heading not read: the words right above the first line are its section's heading
                if ($out === [] && $section === '' && $above !== '') {
                    $section = $above;
                }
                $out[] = $read + ['line' => count($out) + 1, 'section' => $section, 'raw' => $line];
                $last_was_line = true;
                continue;
            }
            // a description's own second line ("(GREY)") under its line: part of that line's description
            if ($out !== [] && $last_was_line && preg_match('/^\([^()]{1,40}\)$/u', $line) === 1) {
                $out[count($out) - 1]['description'] .= ' ' . $line;
                $last_was_line = false;
                continue;
            }
            $last_was_line = false;
            $heading_above = self::is_heading($line) ? $line : '';
            // a line among the DR's lines that starts with a quantity but did not read: the person types it
            if (($columns_seen || $out !== []) && preg_match('/^\d+\s*(?:X\s*\d+|[A-Z]{2,})\b/', $upper) === 1 && mb_strlen($line, 'UTF-8') > 12) {
                $unread[] = $line;
                continue;
            }
            // a section heading: words only, short, among the lines (after the columns' heading when there is one)
            if (($columns_seen || $out !== []) && self::is_heading($line)) {
                $section = $line;
            }
        }

        if ($header['date'] === '') {
            $header['date'] = $first_date;
        }

        return ['header' => $header, 'lines' => $out, 'page_total' => $page_total, 'running_total' => $running_total, 'unread' => $unread];
    }

    /**
     * The reader's boxes (each line's words with where they sit on the photo) -> the page's text lines, the DR's rows
     * put back together. The reader groups a photo's words into lines by height, so on a page photographed at a
     * slant or with a curl one DR row comes out as two or three lines ("—RDL FACIAL ... 2029/03 35.01", "175.05",
     * "5BOT"). Here each amount (the rightmost money, under AMOUNT) starts a row; the page's slant is measured from its
     * prices beside their amounts; every other word under the columns' heading joins the row it lies on, by its slant-
     * corrected height; and the row is written in the columns' order, "-" and "/" put in for a lot or an expiry the
     * reader did not see, the lot and expiry taken from their own columns (never a word of the description). Words that
     * join no row (a section heading, a description's second line) stay lines of their own, in place. Null when the
     * columns' heading is not found: the reader's own lines are read then.
     * @param list<list<array{0: string, 1: float|int, 2: float|int, 3: float|int, 4: float|int}>> $boxes per line, each word
     *   [text, x, y, width, height] in the photo's pixels
     * @return list<string>|null
     */
    public static function lines_from_boxes(array $boxes): ?array
    {
        $all = [];
        foreach ($boxes as $li => $line) {
            foreach ((array) $line as $b) {
                if (!is_array($b) || count($b) < 5 || !is_string($b[0]) || trim($b[0]) === '') {
                    continue;
                }
                [$t, $x, $y, $w, $h] = [trim((string) preg_replace('/\s+/u', ' ', $b[0])), (float) $b[1], (float) $b[2], max(1.0, (float) $b[3]), max(1.0, (float) $b[4])];
                $all[] = ['t' => $t, 'x' => $x, 'w' => $w, 'h' => $h, 'cx' => $x + $w / 2, 'cy' => $y + $h / 2, 'line' => (int) $li];
            }
        }
        if (count($all) < 6) {
            return null;
        }
        $heights = array_map(static fn (array $b): float => $b['h'], $all);
        sort($heights);
        $h = $heights[intdiv(count($heights), 2)];
        // the columns' heading: AMOUNT first, then each other column's word on the same height, where it starts
        $amount_head = null;
        foreach ($all as $b) {
            if (preg_match('/\bAMOUNT\b/i', $b['t']) === 1 && preg_match('/\d/', $b['t']) !== 1) {
                $amount_head = $b;
                break;
            }
        }
        if ($amount_head === null) {
            return null;
        }
        $head = ['amount' => $amount_head];
        foreach (['qty' => '/\b(QTY|QUANTITY)\b/i', 'desc' => '/\bDESCRIPTION\b|\bARTICLES\b/i', 'lot' => '/\bLOT\b/i', 'exp' => '/\bEXPIR(E|Y)\b/i', 'price' => '/\bPRICE\b/i'] as $col => $rx) {
            foreach ($all as $b) {
                if (preg_match($rx, $b['t']) === 1 && preg_match('/\d/', $b['t']) !== 1 && abs($b['cy'] - $amount_head['cy']) <= 2.5 * $h
                    && (!isset($head[$col]) || abs($b['cy'] - $amount_head['cy']) < abs($head[$col]['cy'] - $amount_head['cy']))) {
                    $head[$col] = $b;
                }
            }
        }
        // the price and the amount read as one heading box, or too few columns: the reader's own lines are read
        if (!isset($head['price']) || count($head) < 4 || $head['price']['x'] >= $head['amount']['x']) {
            return null;
        }
        $top = max(array_map(static fn (array $b): float => $b['cy'], $head)) + 0.5 * $h;
        $bottom = INF;
        foreach ($all as $b) {
            if ($b['cy'] > $top && preg_match('/PAGE\s*TOTAL|RUNNING\s*TOTAL/i', $b['t']) === 1) {
                $bottom = min($bottom, $b['cy'] - 0.5 * $h);
            }
        }
        $x_of = static fn (string $col): ?float => isset($head[$col]) ? $head[$col]['x'] : null;
        $amount_from = $x_of('amount') - 0.3 * max(0.0, $x_of('amount') - $x_of('price'));
        $exp_from = $x_of('exp') !== null ? $x_of('exp') - 0.3 * max(0.0, $x_of('exp') - ($x_of('lot') ?? $x_of('exp') - 100)) : null;
        $lot_from = $x_of('lot') !== null ? $x_of('lot') - 0.15 * max(0.0, $x_of('lot') - ($x_of('desc') ?? $x_of('lot') - 200)) : null;
        $region = [];
        $anchors = [];
        foreach ($all as $i => $b) {
            if ($b['cy'] <= $top || $b['cy'] >= $bottom) {
                continue;
            }
            // a box with two figures ("312.96 312.96"): the price and the amount, each its own
            if (preg_match('/^(\S+)\s+(\S+)$/', $b['t'], $m) === 1 && preg_match(self::MONEY, $m[1]) === 1 && preg_match(self::MONEY, $m[2]) === 1) {
                $half = $b['w'] / 2;
                $region[] = ['t' => $m[1], 'w' => $half, 'x' => $b['x'], 'cx' => $b['x'] + $half / 2] + $b;
                $b = ['t' => $m[2], 'x' => $b['x'] + $half, 'w' => $half, 'cx' => $b['x'] + 1.5 * $half] + $b;
            }
            $region[] = $b;
        }
        foreach ($region as $i => $b) {
            if (preg_match(self::MONEY, $b['t']) === 1 && $b['x'] >= $amount_from) {
                $anchors[$i] = $b;
            }
        }
        if ($anchors === []) {
            return null;
        }
        // the slant: a price beside its amount lies this much lower per pixel to the left
        $slopes = [];
        foreach ($region as $i => $b) {
            if (isset($anchors[$i]) || preg_match(self::MONEY, $b['t']) !== 1) {
                continue;
            }
            $best = null;
            foreach ($anchors as $a) {
                $dx = $a['cx'] - $b['cx'];
                if ($dx > 0 && abs($b['cy'] - $a['cy']) < $h && ($best === null || abs($b['cy'] - $a['cy']) < abs($b['cy'] - $best['cy']))) {
                    $best = $a;
                }
            }
            if ($best !== null) {
                $slopes[] = ($b['cy'] - $best['cy']) / ($best['cx'] - $b['cx']);
            }
        }
        sort($slopes);
        $slope = $slopes !== [] ? $slopes[intdiv(count($slopes), 2)] : 0.0;
        $rows = [];
        foreach ($anchors as $i => $a) {
            $rows[$i] = ['y' => $a['cy'], 'boxes' => [$a], 'slope' => $slope];
        }
        $right_from = $lot_from ?? $exp_from ?? $x_of('price');
        $nearest = static function (array $b, array $rows, array $anchors): array {
            $best = null;
            $gap = INF;
            foreach ($anchors as $k => $a) {
                $d = abs($b['cy'] - $rows[$k]['slope'] * ($a['cx'] - $b['cx']) - $a['cy']);
                if ($d < $gap) {
                    [$best, $gap] = [$k, $d];
                }
            }

            return [$best, $gap];
        };
        // first the words near the amounts (lot, expiry, price), with the page's slant; each row's own slant from
        // them, eased with its neighbours'; then the description and quantity, far to the left, with their row's
        $loose = [];
        $later = [];
        foreach ($region as $i => $b) {
            if (isset($anchors[$i])) {
                continue;
            }
            if ($b['x'] < $right_from) {
                $later[$i] = $b;
                continue;
            }
            [$best, $gap] = $nearest($b, $rows, $anchors);
            if ($best !== null && $gap <= 0.6 * $h) {
                $rows[$best]['boxes'][] = $b;
            } else {
                $loose[] = $b + ['y' => $b['cy'] - $slope * (reset($anchors)['cx'] - $b['cx'])];
            }
        }
        $keys = array_keys($rows);
        usort($keys, static fn ($p, $q): int => $rows[$p]['y'] <=> $rows[$q]['y']);
        $own = [];
        foreach ($keys as $k) {
            $far = null;
            foreach ($rows[$k]['boxes'] as $b) {
                if ($anchors[$k]['cx'] - $b['cx'] > 150 && ($far === null || $b['cx'] < $far['cx'])) {
                    $far = $b;
                }
            }
            $own[$k] = $far !== null ? ($far['cy'] - $anchors[$k]['cy']) / ($anchors[$k]['cx'] - $far['cx']) : null;
        }
        foreach ($keys as $n => $k) {
            $near = array_values(array_filter(array_map(static fn ($j) => $own[$keys[$j]] ?? null, range(max(0, $n - 2), min(count($keys) - 1, $n + 2))), static fn ($v): bool => $v !== null));
            sort($near);
            $rows[$k]['slope'] = $near !== [] ? $near[intdiv(count($near), 2)] : $slope;
        }
        foreach ($later as $b) {
            [$best, $gap] = $nearest($b, $rows, $anchors);
            if ($best !== null && $gap <= 0.6 * $h) {
                $rows[$best]['boxes'][] = $b;
            } else {
                $loose[] = $b + ['y' => $b['cy'] - $slope * (reset($anchors)['cx'] - $b['cx'])];
            }
        }
        // each row in the columns' order
        $items = [];
        foreach ($rows as $r) {
            usort($r['boxes'], static fn (array $p, array $q): int => $p['x'] <=> $q['x']);
            $left = [];
            $lot = [];
            $exp = [];
            $money = [];
            $last_left = null;
            foreach ($r['boxes'] as $b) {
                if (preg_match(self::MONEY, $b['t']) === 1 && $b['x'] >= ($exp_from ?? $lot_from ?? 0) + 1) {
                    $money[] = $b['t'];
                } elseif ($exp_from !== null && $b['x'] >= $exp_from) {
                    // the expiry and the price read as one ("2028/0430.69.")
                    if (preg_match('#^(\d{4}/\d{1,2})(\d{1,3}(?:,\d{3})*\.\d{2})\.?$#', $b['t'], $m) === 1) {
                        $exp[] = $m[1];
                        $money[] = $m[2];
                    } else {
                        $exp[] = $b['t'];
                    }
                } elseif ($lot_from !== null && $b['x'] >= $lot_from) {
                    $lot[] = $b['t'];
                } else {
                    $left[] = $b['t'];
                    $last_left = $b;
                }
            }
            // no lot in its column, but the last word of the description's side stands on its own between the
            // description and the lot, with a figure in it: that is the lot, printed a little to the left
            if ($lot === [] && $last_left !== null && count($left) > 1 && isset($head['desc'], $head['lot'])
                && $last_left['x'] >= $head['desc']['x'] + 0.6 * ($head['lot']['x'] - $head['desc']['x'])
                && preg_match('/^[A-Z0-9][A-Z0-9-]{3,}$/i', $last_left['t']) === 1 && preg_match('/\d/', $last_left['t']) === 1
                && preg_match('/^\d+(?:\.\d+)?(?:ML|MG|G|GM|MCG|L|KG|IU|\'S|S)$/i', $last_left['t']) !== 1) {
                $lot[] = array_pop($left);
            }
            $lot_text = trim(implode('', $lot));
            $exp_text = trim(implode('', $exp));
            if ($lot_text === '' || in_array($lot_text, self::DASHES, true)) {
                $lot_text = '-';
            }
            // "/" printed for no expiry, read as a stroke
            if ($exp_text === '' || preg_match('#^[/1lI|7]\.?$#', $exp_text) === 1) {
                $exp_text = '/';
            }
            $items[] = ['y' => $r['y'], 'text' => trim(implode(' ', $left) . ' ' . $lot_text . ' ' . $exp_text . ' ' . implode(' ', array_slice($money, -2)))];
        }
        foreach ($loose as $b) {
            $items[] = ['y' => $b['y'], 'text' => $b['t']];
        }
        usort($items, static fn (array $p, array $q): int => $p['y'] <=> $q['y']);
        // the reader's own lines above the columns and from the totals down, around the rows put back together
        $before = [];
        $after = [];
        foreach ($boxes as $li => $line) {
            $words = array_values(array_filter($all, static fn (array $b): bool => $b['line'] === (int) $li));
            if ($words === []) {
                continue;
            }
            $text = implode(' ', array_map(static fn (array $b): string => $b['t'], $words));
            if ($words[0]['cy'] <= $top) {
                $before[] = $text;
            } elseif ($words[0]['cy'] >= $bottom || array_filter($words, static fn (array $b): bool => $b['cy'] >= $bottom) !== []) {
                $after[] = $text;
            }
        }
        // the columns' heading once, as the parser knows it
        $before[] = 'QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT';

        return array_merge($before, array_map(static fn (array $i): string => $i['text'], $items), $after);
    }

    /**
     * One article line read, or null when it is not one
     * @return array{qty_text: string, description: string, lot: string, expiry: string, price: ?int, amount: ?int}|null
     */
    public static function article(string $line): ?array
    {
        // "一" (a CJK one) is the reader's stroke for a dash or a pen mark: a dash with spaces round it
        $line = trim((string) preg_replace('/\s+/u', ' ', str_replace('一', ' - ', $line)));
        // a tick or a stroke before the quantity ("/12 PACK", "∠6BOT", "-3BOT"), a figure written beside it ("6+ 2X 12")
        $line = (string) preg_replace('/^[^\p{L}\p{N}(]+/u', '', $line);
        $line = (string) preg_replace('/^\d{1,3}\+\s+(?=\d)/u', '', $line);
        // the quantity's figure read as a letter ("SBOT" is 5 BOT, "lBOT" 1 BOT)
        if (preg_match('/^([SOIl|])(\d*)\s*(' . implode('|', self::UNITS) . ')\b/iu', $line, $m) === 1) {
            $line = strtr($m[1], ['S' => '5', 'O' => '0', 'I' => '1', 'l' => '1', '|' => '1']) . substr($line, 1);
        }
        $tokens = explode(' ', $line);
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
        } elseif (in_array($last, self::DASHES, true)) {
            $lot = (string) array_pop($tokens);
        }
        if (in_array($lot, self::DASHES, true)) {
            $lot = '-';
        }
        $rest = implode(' ', $tokens);
        $qty = self::qty_prefix($rest);
        if ($qty === null) {
            return null;
        }
        // the description without the strokes the reader put around it ("— DR. WONG SOAP 80G—", "250ML一")
        $description = trim((string) preg_replace(['/^[\s\-—–一_~.,:;]+/u', '/[\s\-—–一_~]+$/u'], '', substr($rest, strlen($qty))));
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
        $q = (string) preg_replace('/(?<=\d)(?=[A-WYZ])/', ' ', $q);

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

    /** a section heading's shape: words only (no figure), short ("Fourth Floor", "Pharmacy Room") */
    private static function is_heading(string $line): bool
    {
        return preg_match('/\d/', $line) !== 1 && mb_strlen($line, 'UTF-8') <= 40 && preg_match('/^[\p{L} .,&\'()\/-]+$/u', $line) === 1;
    }

    /** a header line (number, date) that is not also an article line */
    private static function is_header_only(string $upper): bool
    {
        return preg_match('/\d\.\d{2}\s*$/', $upper) !== 1;
    }
}

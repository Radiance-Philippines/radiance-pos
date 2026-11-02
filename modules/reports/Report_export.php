<?php
/**
 * A report's Export menu (bootstrap-table's export with exportDataType 'all', as made in the browser by
 * tableExport.jquery.plugin 1.10.22 with the extension's default exportOptions): every row of the report in its
 * current order, the columns the person shows, each figure as the page prints it, saved as tableExport.<type>. Here
 * the server writes the file, with the plugin's own rules (checked against its output: tests/ReportsExportTest.php):
 *   every cell read as the plugin read it: each line trimmed, lines joined by a space, soft hyphens out, no-break
 *   spaces as spaces
 *   JSON   {"header": [[titles]], "data": [{title: value}]}; a value that reads as a number once its commas go is a
 *          number, written as JavaScript writes it (a cell of only spaces is 0)
 *   XML    <tabledata><fields><field>…</field></fields><data><row id="1"><column-1>…</column-1></row></data></tabledata>,
 *          nothing escaped (a & or < in a cell is written as it is)
 *   CSV    comma; quoted when the cell has a comma, a space or a line break; quotes doubled; a cell starting with
 *          = + - @ prefixed with ' (a negative figure too); UTF-8 with no BOM, as the lists' (owner,
 *          2026-10-23: drop the BOM)
 *   TXT    the same lines as CSV, plain text
 *   SQL    INSERT INTO `Table` (`title`, …) VALUES ('…', …), (…);
 *   MS-Excel  the Excel 2000 HTML workbook (.xls) tableExport made, nothing escaped, cells guarded as in CSV
 *   PDF    the print view (the browser saves it as a PDF; tableExport's jsPDF had no ₱ in its fonts: DECISIONS.md)
 * A detailed report exports its rows, not their lines. Plain PHP, unit-tested.
 * The rules are ported from tableExport.jquery.plugin 1.10.22, MIT, Copyright (c) 2015-2021 hhurz
 * (public/license/tableexport.license).
 */
final class Report_export
{
    public const TYPES = ['json' => 'JSON', 'xml' => 'XML', 'csv' => 'CSV', 'txt' => 'TXT', 'sql' => 'SQL', 'excel' => 'MS-Excel', 'pdf' => 'PDF'];

    /** The files' name: tableExport's default, the same for every report */
    public const FILE_NAME = 'tableExport';

    /** The message row's mark: how many columns its one cell spans (MS-Excel writes it as a colspan) */
    private const SPAN = '_span';

    /** JavaScript's whitespace (\s): what the plugin's trims take off */
    private const JS_SPACE = '\t\n\x{0B}\f\r \x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /** The file's name, type and extension */
    public static function headers(string $type, string $name): array
    {
        $base = preg_replace('/[^a-z0-9_-]/i', '', $name) ?: 'report';

        return match ($type) {
            'json' => ['application/json; charset=utf-8', $base . '.json'],
            'xml' => ['application/xml; charset=utf-8', $base . '.xml'],
            'csv' => ['text/csv; charset=utf-8', $base . '.csv'],
            'txt' => ['text/plain; charset=utf-8', $base . '.txt'],
            'sql' => ['application/sql; charset=utf-8', $base . '.sql'],
            'excel' => ['application/vnd.ms-excel; charset=utf-8', $base . '.xls'],
            default => ['application/octet-stream', $base],
        };
    }

    /**
     * Write the file to $out
     * @param resource $out
     * @param list<string> $titles
     * @param iterable<list<string>> $rows the cells' text as the page shows it
     * @param string|null $no_rows a report without rows: bootstrap-table's message row, one cell over every column
     * @param list<list<string>> $tail lines after the rows (#211: "Include expenses" on, Expenses and Net profit)
     */
    public static function write($out, string $type, array $titles, iterable $rows, string $sheet = 'Table', ?string $no_rows = null, array $tail = []): void
    {
        $rows = self::or_message($rows, count($titles), $no_rows, $tail);
        match ($type) {
            'csv', 'txt' => self::csv($out, $titles, $rows),
            'json' => self::json($out, $titles, $rows),
            'xml' => self::xml($out, $titles, $rows),
            'sql' => self::sql($out, $titles, $rows),
            'excel' => self::excel($out, $titles, $rows, $sheet),
            default => throw new InvalidArgumentException('radiance-pos reports: no export type ' . $type),
        };
    }

    /**
     * The rows, or for none the message as tableExport met it: the message, then an empty cell for each other column;
     * then the $tail lines (#211)
     */
    private static function or_message(iterable $rows, int $columns, ?string $message, array $tail = []): Generator
    {
        $any = false;
        foreach ($rows as $row) {
            $any = true;
            yield $row;
        }
        if (!$any && $message !== null && $columns > 0) {
            yield [self::SPAN => $columns, 0 => $message] + array_fill(1, $columns - 1, '');
        }
        foreach ($tail as $row) {
            yield $row;
        }
    }

    /** @return list<string> a row's cells (the message row without its mark) */
    private static function cells(array $row): array
    {
        unset($row[self::SPAN]);

        return array_values(array_map('strval', $row));
    }

    /**
     * A cell as tableExport read it (parseString): each line trimmed and the lines joined by a space, soft hyphens
     * taken out, no-break spaces made spaces (the browser had read a carriage return as a line break)
     */
    public static function text(string $cell): string
    {
        $lines = array_map(static fn (string $line): string => self::js_trim($line), explode("\n", str_replace(["\r\n", "\r"], "\n", $cell)));
        $text = self::js_trim(implode(' ', $lines));

        return str_replace("\u{00A0}", ' ', str_replace("\u{00AD}", '', $text));
    }

    private static function js_trim(string $text): string
    {
        return (string) preg_replace('/^[' . self::JS_SPACE . ']+|[' . self::JS_SPACE . ']+$/u', '', $text);
    }

    /** preventInjection: a cell starting with = + - @ gets a ' in front */
    private static function guarded(string $text): string
    {
        return $text !== '' && str_contains('=+-@', $text[0]) ? "'" . $text : $text;
    }

    /** @param resource $out */
    private static function csv($out, array $titles, iterable $rows): void
    {
        $line = static function (array $cells): string {
            $values = array_map(static function (string $cell): string {
                $value = str_replace('"', '""', self::guarded(self::text($cell)));

                return str_contains($value, ',') || preg_match('/[\r\n ]/', $value) ? '"' . $value . '"' : $value;
            }, self::cells($cells));

            return implode(',', $values);
        };
        $any = false;
        foreach ((static function () use ($titles, $rows): Generator {
            yield $titles;
            yield from $rows;
        })() as $cells) {
            $text = $line($cells);
            // a line that comes out empty (one empty cell) is left out
            if ($text !== '') {
                fwrite($out, ($any ? "\n" : '') . $text);
                $any = true;
            }
        }
        fwrite($out, "\n");
    }

    /** @param resource $out */
    private static function json($out, array $titles, iterable $rows): void
    {
        $keys = array_map(static fn (string $title): string => self::json_key(self::json_value($title)), $titles);
        fwrite($out, '{"header":[[' . implode(',', array_map(static fn (string $title): string => self::json_encode_value(self::json_value($title)), $titles)) . ']],"data":[');
        $first = true;
        foreach ($rows as $row) {
            // an object: a heading met again keeps its first place and takes the later value; JavaScript puts
            // index-like keys ("0", "12") first, in number order
            $object = [];
            foreach (self::cells($row) as $i => $cell) {
                $object[$keys[$i] ?? 'undefined'] = self::json_encode_value(self::json_value((string) $cell));
            }
            $indexes = array_values(array_filter(array_keys($object), static fn ($k): bool => preg_match('/^(0|[1-9][0-9]*)$/', (string) $k) === 1 && (float) $k < 4294967295));
            usort($indexes, static fn ($a, $b): int => (float) $a <=> (float) $b);
            $order = array_merge($indexes, array_values(array_filter(array_keys($object), static fn ($k): bool => !in_array($k, $indexes, true))));
            $pairs = array_map(static fn ($k): string => self::json_string((string) $k) . ':' . $object[$k], $order);
            if ($pairs !== []) {
                fwrite($out, ($first ? '' : ',') . '{' . implode(',', $pairs) . '}');
                $first = false;
            }
        }
        fwrite($out, ']}');
    }

    /**
     * tableExport's JSON cell (parseString, parseNumber with jQuery 2.1.4's isNumeric): an empty cell stays "", a
     * cell of only spaces is 0, text that reads as a number once its thousands commas go is that number (12.0000 is
     * 12, 0x1A is 26), anything else stays text ("₱635.00", "98.36%")
     */
    public static function json_value(string $cell): int|float|string|null
    {
        if ($cell === '') {
            return '';
        }
        $text = self::text($cell);
        $plain = str_replace(',', '', $text === '' ? '0' : $text);
        if (preg_match('/^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?$/', $plain)) {
            $number = (float) $plain;
            if (!is_finite($number)) {
                return $text;
            }
        } elseif (preg_match('/^0([xX][0-9a-fA-F]+|[bB][01]+|[oO][0-7]+)$/', $plain, $m)) {
            $digits = substr($m[1], 1);
            $base = match (strtolower($m[1][0])) { 'x' => 16, 'b' => 2, default => 8 };
            $number = 0.0;
            foreach (str_split(strtolower($digits)) as $digit) {
                $number = $number * $base + (float) hexdec($digit);
            }
            if (!is_finite($number)) {
                return null;
            }
        } else {
            return $text;
        }

        return floor($number) === $number && abs($number) < 2 ** 53 ? (int) $number : $number;
    }

    /** A JSON value as JavaScript's JSON.stringify writes it */
    private static function json_encode_value(int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_int($value) => (string) $value,
            is_float($value) => self::js_number($value),
            default => self::json_string($value),
        };
    }

    private static function json_key(int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_int($value) => (string) $value,
            is_float($value) => self::js_number($value),
            default => $value,
        };
    }

    private static function json_string(string $text): string
    {
        return (string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Number.prototype.toString(): the shortest digits, in plain or e-notation as JavaScript chooses (1e21 and up, below 1e-6) */
    public static function js_number(float $number): string
    {
        if (!is_finite($number)) {
            return 'null';
        }
        if ($number == 0.0) {
            return '0';
        }
        $sign = $number < 0 ? '-' : '';
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $shortest = (string) json_encode(abs($number));
        ini_set('serialize_precision', (string) $precision);
        // the digits d1..dk and n: the number is 0.d1..dk × 10^n
        if (preg_match('/^([0-9])(?:\.([0-9]+))?e([+-][0-9]+)$/i', $shortest, $m)) {
            $digits = rtrim($m[1] . ($m[2] ?? ''), '0');
            $n = (int) $m[3] + 1;
        } else {
            [$whole, $fraction] = array_pad(explode('.', $shortest, 2), 2, '');
            $all = $whole . $fraction;
            $n = strlen($whole);
            $stripped = ltrim($all, '0');
            $n -= strlen($all) - strlen($stripped);
            $digits = rtrim($stripped, '0');
        }
        $k = strlen($digits);
        if ($k <= $n && $n <= 21) {
            return $sign . $digits . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return $sign . substr($digits, 0, $n) . '.' . substr($digits, $n);
        }
        if (-6 < $n && $n <= 0) {
            return $sign . '0.' . str_repeat('0', -$n) . $digits;
        }
        $e = $n - 1;

        return $sign . $digits[0] . ($k > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
    }

    /** @param resource $out */
    private static function xml($out, array $titles, iterable $rows): void
    {
        fwrite($out, '<?xml version="1.0" encoding="utf-8"?><tabledata><fields>');
        foreach ($titles as $title) {
            fwrite($out, '<field>' . self::text($title) . '</field>');
        }
        fwrite($out, '</fields><data>');
        $n = 1;
        foreach ($rows as $row) {
            $cells = '';
            foreach (self::cells($row) as $i => $cell) {
                $cells .= '<column-' . ($i + 1) . '>' . self::text((string) $cell) . '</column-' . ($i + 1) . '>';
            }
            if ($cells !== '' && $cells !== '<column-1></column-1>') {
                fwrite($out, '<row id="' . $n++ . '">' . $cells . '</row>');
            }
        }
        fwrite($out, '</data></tabledata>');
    }

    /** @param resource $out */
    private static function sql($out, array $titles, iterable $rows): void
    {
        $names = array_map(static fn (string $t): string => '`' . str_replace('`', '``', self::text($t)) . '`', $titles);
        $sql = 'INSERT INTO `Table` (' . implode(',', $names) . ') VALUES ';
        $first = true;
        foreach ($rows as $row) {
            $values = array_map(static fn (string $v): string => "'" . str_replace("'", "''", self::text($v)) . "'", self::cells($row));
            // a row of one empty cell is left out
            if ($values !== [] && $values !== ["''"]) {
                $sql .= ($first ? '' : ',') . '(' . implode(',', $values) . ')';
                $first = false;
            }
        }
        fwrite($out, ($first ? rtrim($sql) : $sql) . ';');
    }

    /** @param resource $out */
    private static function excel($out, array $titles, iterable $rows, string $sheet): void
    {
        $sheet = self::js_trim(substr((string) preg_replace('/[\\\\\/[\]*:?\'"]/', '', $sheet), 0, 31)) ?: 'Table';
        fwrite($out, '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">'
            . '<meta http-equiv="content-type" content="application/vnd.ms-excel; charset=UTF-8"><head><!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>'
            . '<x:Name>' . $sheet . '</x:Name><x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->'
            . '<style>@page { size:portrait; mso-page-orientation:portrait; }@page Section1 {size:595.28pt 841.89pt; margin:1.0in 1.25in 1.0in 1.25in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            . 'div.Section1 {page:Section1;}@page Section2 {size:841.89pt 595.28pt;mso-page-orientation:portrait;margin:1.25in 1.0in 1.25in 1.0in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            . 'div.Section2 {page:Section2;}br {mso-data-placement:same-cell;}</style></head><body><div class="Section1"><table><thead><tr>');
        foreach ($titles as $title) {
            fwrite($out, '<th>' . self::text($title) . '</th>');
        }
        fwrite($out, '</tr></thead><tbody>');
        $td = static fn (string $cell, string $attributes = ''): string => '<td' . $attributes . '>' . str_replace("\n", '<br>', self::guarded(self::text($cell))) . '</td>';
        foreach ($rows as $row) {
            $cells = '';
            if (isset($row[self::SPAN])) {
                // the message row: its one cell with its colspan, the columns it covers written as nothing
                $cells = $td((string) $row[0], ' colspan="' . (int) $row[self::SPAN] . '"');
            } else {
                foreach (self::cells($row) as $cell) {
                    $cells .= $td((string) $cell);
                }
            }
            if ($cells !== '') {
                fwrite($out, '<tr>' . $cells . '</tr>');
            }
        }
        fwrite($out, '</tbody></table></div></body></html>');
    }
}

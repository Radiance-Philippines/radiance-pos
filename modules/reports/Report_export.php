<?php
/**
 * A report's Export menu (RadOSPOS: bootstrap-table's export with exportDataType 'all', made in the browser by
 * tableExport.jquery.plugin): every row of the report in its current order, the columns the person shows, each
 * figure as the page prints it. Here the server writes the file, in the same shapes tableExport wrote them:
 *   JSON   {"header": [[titles]], "data": [{title: value}]}
 *   XML    <tabledata><fields><field>…</field></fields><data><row id="1"><column-1>…</column-1></row></data></tabledata>
 *   CSV    UTF-8 with a BOM (Excel reads ₱ and ñ), quoted where needed, formula-like cells guarded
 *   TXT    the same lines as CSV, plain text
 *   SQL    INSERT INTO `Table` (`title`, …) VALUES ('…', …), (…);
 *   MS-Excel  the Excel 2000 HTML workbook (.xls) tableExport made
 *   PDF    the print view (the browser saves it as a PDF; tableExport's jsPDF had no ₱ in its fonts)
 * A detailed report exports its rows, not their lines, as RadOSPOS did. Plain PHP, unit-tested.
 */
final class Report_export
{
    public const TYPES = ['json' => 'JSON', 'xml' => 'XML', 'csv' => 'CSV', 'txt' => 'TXT', 'sql' => 'SQL', 'excel' => 'MS-Excel', 'pdf' => 'PDF'];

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
     * @param iterable<list<string>> $rows
     */
    public static function write($out, string $type, array $titles, iterable $rows, string $sheet = 'Table'): void
    {
        match ($type) {
            'csv', 'txt' => self::csv($out, $titles, $rows, $type === 'csv'),
            'json' => self::json($out, $titles, $rows),
            'xml' => self::xml($out, $titles, $rows),
            'sql' => self::sql($out, $titles, $rows),
            'excel' => self::excel($out, $titles, $rows, $sheet),
            default => throw new InvalidArgumentException('radiance-pos reports: no export type ' . $type),
        };
    }

    /** @param resource $out */
    private static function csv($out, array $titles, iterable $rows, bool $bom): void
    {
        if ($bom) {
            fwrite($out, "\xEF\xBB\xBF");
        }
        fputcsv($out, Table_list::csv_safe($titles), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, Table_list::csv_safe($row), ',', '"', '');
        }
    }

    /** @param resource $out */
    private static function json($out, array $titles, iterable $rows): void
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        fwrite($out, '{"header":' . json_encode([$titles], $flags) . ',"data":[');
        $first = true;
        foreach ($rows as $row) {
            $object = [];
            foreach ($titles as $i => $title) {
                $object[$title] = self::json_value($row[$i] ?? '');
            }
            fwrite($out, ($first ? '' : ',') . json_encode((object) $object, $flags));
            $first = false;
        }
        fwrite($out, ']}');
    }

    /**
     * tableExport's JSON cell: a figure that reads as a number once its thousands commas go is a JSON number;
     * anything else, an empty cell too, stays text ("₱635.00", "")
     */
    public static function json_value(string $text): int|float|string
    {
        $plain = str_replace(',', '', trim($text));
        if ($plain === '') {
            return $text;
        }
        if (!is_numeric($plain) || !is_finite((float) $plain)) {
            return $text;
        }
        $number = (float) $plain;

        return floor($number) === $number && abs($number) < 2 ** 53 ? (int) $number : $number;
    }

    private static function x(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param resource $out */
    private static function xml($out, array $titles, iterable $rows): void
    {
        fwrite($out, '<?xml version="1.0" encoding="utf-8"?><tabledata><fields>');
        foreach ($titles as $title) {
            fwrite($out, '<field>' . self::x($title) . '</field>');
        }
        fwrite($out, '</fields><data>');
        $n = 1;
        foreach ($rows as $row) {
            $cells = '';
            foreach (array_values($row) as $i => $cell) {
                $cells .= '<column-' . ($i + 1) . '>' . self::x($cell) . '</column-' . ($i + 1) . '>';
            }
            fwrite($out, '<row id="' . $n++ . '">' . $cells . '</row>');
        }
        fwrite($out, '</data></tabledata>');
    }

    /** @param resource $out */
    private static function sql($out, array $titles, iterable $rows): void
    {
        $names = array_map(static fn (string $t): string => '`' . str_replace('`', '``', $t) . '`', $titles);
        fwrite($out, 'INSERT INTO `Table` (' . implode(',', $names) . ') VALUES ');
        $first = true;
        foreach ($rows as $row) {
            $values = array_map(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'", array_values($row));
            fwrite($out, ($first ? '' : ',') . '(' . implode(',', $values) . ')');
            $first = false;
        }
        fwrite($out, ';');
    }

    /** @param resource $out */
    private static function excel($out, array $titles, iterable $rows, string $sheet): void
    {
        $sheet = trim(substr((string) preg_replace('/[\\\\\/[\]*:?\'"]/', '', $sheet), 0, 31)) ?: 'Table';
        $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        fwrite($out, '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">'
            . '<meta http-equiv="content-type" content="application/vnd.ms-excel; charset=UTF-8"><head><!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>'
            . '<x:Name>' . $e($sheet) . '</x:Name><x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->'
            . '<style>@page { size:portrait; mso-page-orientation:portrait; }@page Section1 {size:595.28pt 841.89pt; margin:1.0in 1.25in 1.0in 1.25in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            . 'div.Section1 {page:Section1;}@page Section2 {size:841.89pt 595.28pt;mso-page-orientation:portrait;margin:1.25in 1.0in 1.25in 1.0in;mso-header-margin:.5in;mso-footer-margin:.5in;mso-paper-source:0;}'
            . 'div.Section2 {page:Section2;}br {mso-data-placement:same-cell;}</style></head><body><div class="Section1"><table><thead><tr>');
        foreach ($titles as $title) {
            fwrite($out, '<th>' . $e($title) . '</th>');
        }
        fwrite($out, '</tr></thead><tbody>');
        foreach ($rows as $row) {
            fwrite($out, '<tr>');
            foreach ($row as $cell) {
                fwrite($out, '<td>' . $e($cell) . '</td>');
            }
            fwrite($out, '</tr>');
        }
        fwrite($out, '</tbody></table></div></body></html>');
    }
}

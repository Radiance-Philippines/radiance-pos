<?php
/**
 * How the BIR forms write figures: amounts with two decimals and thousands commas ("1,206.00", "-6.02"), as BIR's
 * samples print them, without a currency sign; in the CSV files two decimals and no comma ("1206.00", BIR's eSales
 * convention), so a spreadsheet reads them as numbers. Dates are MM/DD/YYYY, as on every BIR form. An amount BIR asks
 * for that radiance-pos does not record is null: "—" on the page and the print, an empty cell in the CSV.
 * Plain PHP, unit-tested.
 */
final class Bir_format
{
    public const NOT_RECORDED = '—';

    public static function amount(?int $centavos): string
    {
        if ($centavos === null) {
            return self::NOT_RECORDED;
        }
        $text = \Radiance\Money::to_decimal(abs($centavos), 2);
        [$whole, $fraction] = explode('.', $text);

        return ($centavos < 0 ? '-' : '') . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . $fraction;
    }

    public static function csv(?int $centavos): string
    {
        return $centavos === null ? '' : \Radiance\Money::to_decimal($centavos, 2);
    }

    /** "1.60+" over, "0.86-" short, "0.00" even (Annex D-1's SHORT/OVER) */
    public static function short_over(int $centavos): string
    {
        return self::amount(abs($centavos)) . ($centavos > 0 ? '+' : ($centavos < 0 ? '-' : ''));
    }

    /** 'Y-m-d' (or 'Y-m-d H:i:s') -> MM/DD/YYYY */
    public static function date(?string $day): string
    {
        if ($day === null || strlen($day) < 10) {
            return '';
        }

        return substr($day, 5, 2) . '/' . substr($day, 8, 2) . '/' . substr($day, 0, 4);
    }

    /** 'Y-m-d H:i:s' -> MM/DD/YYYY hh:mm AM */
    public static function date_time(?string $time): string
    {
        if ($time === null || strlen($time) < 16) {
            return self::date($time);
        }
        $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($time, 0, 19)) ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', substr($time, 0, 16));

        return $t !== false ? $t->format('m/d/Y h:i A') : self::date($time);
    }

    /** Thousandths as a quantity: "12", "1.5" */
    public static function quantity(int $thousandths): string
    {
        $text = \Radiance\Money::to_decimal($thousandths, 3);

        return rtrim(rtrim($text, '0'), '.');
    }

    /**
     * A CSV file's bytes (RFC 4180: commas, quotes doubled, CRLF), UTF-8 without a BOM as the reports' CSV export
     * (DECISIONS: report CSVs lost their BOM, owner: match OSPOS). A text cell a spreadsheet would run as a formula
     * (= + - @ first) gets a ' in front, as the reports' export does; a plain number ("-6.02") stays a number.
     * @param list<list<string>> $rows
     */
    public static function csv_text(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            $cells = array_map(static function ($cell): string {
                $cell = (string) $cell;

                return $cell !== '' && str_contains("=+-@\t\r", $cell[0]) && !preg_match('/^-?\d+(\.\d+)?$/', $cell) ? "'" . $cell : $cell;
            }, $row);
            fputcsv($out, $cells, ',', '"', '', "\r\n");
        }
        rewind($out);
        $text = (string) stream_get_contents($out);
        fclose($out);

        return $text;
    }
}

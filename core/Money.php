<?php
namespace Radiance;

/**
 * Money and quantities as whole numbers (DECISIONS.md: SQLite). A shop's file holds every DECIMAL(p,s) column as an
 * INTEGER of value x 10^s (core/schema_map.php gives each column's scale): money in centavos (scale 2), quantities in
 * thousandths (3), tax rates in ten-thousandths (4). Arithmetic is done on integers; text exists only for display and
 * input. Rounding is half up (away from zero), as MySQL ROUND and the fixed OSPOS (RadOSPOS fb1918e) round.
 * DISPLAY is the exception: OSPOS shows amounts and quantities through ICU (to_currency, to_quantity_decimals), which
 * rounds half to even, so format() and format_quantity() do too (8.5 with no quantity decimals shows "8", as in OSPOS).
 */
final class Money
{
    /** "1234.5" / "-0.50" / "1,234.50" -> scaled integer (thousands commas allowed); refuses more decimals than $scale */
    public static function parse(string $text, int $scale = 2): int
    {
        $clean = str_replace([',', ' '], '', trim($text));
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $clean, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new \InvalidArgumentException('radiance-pos: not an amount: ' . $text);
        }
        $fraction = $m[3] ?? '';
        if (strlen(rtrim($fraction, '0')) > $scale) {
            throw new \InvalidArgumentException('radiance-pos: more than ' . $scale . ' decimals: ' . $text);
        }
        $fraction = substr(str_pad($fraction, $scale, '0'), 0, $scale);
        $value = (int) (($m[2] === '' ? '0' : $m[2]) . $fraction);

        return $m[1] === '-' ? -$value : $value;
    }

    /** Scaled integer -> plain decimal text ("-1234.50"), no symbol, no grouping */
    public static function to_decimal(int $value, int $scale = 2): string
    {
        if ($scale === 0) {
            return (string) $value;
        }
        $sign = $value < 0 ? '-' : '';
        $abs = str_pad((string) abs($value), $scale + 1, '0', STR_PAD_LEFT);

        return $sign . substr($abs, 0, -$scale) . '.' . substr($abs, -$scale);
    }

    /**
     * $a / $b rounded half up (away from zero), on integers only: the building block for every rescale, percentage
     * and tax (round_div(1543, 10) = 154, round_div(-1545, 10) = -155)
     */
    public static function round_div(int $a, int $b): int
    {
        if ($b === 0) {
            throw new \DivisionByZeroError('radiance-pos: round_div by zero');
        }
        if ($b < 0) {
            $a = -$a;
            $b = -$b;
        }
        $q = intdiv(abs($a), $b);
        if ((abs($a) % $b) * 2 >= $b) {
            $q++;
        }

        return $a < 0 ? -$q : $q;
    }

    /** $a / $b rounded half to even, for display only (ICU's default, as OSPOS shows numbers): 85 / 10 = 8, 95 / 10 = 10 */
    private static function round_div_half_even(int $a, int $b): int
    {
        $q = intdiv($a, $b);
        $r = abs($a % $b) * 2;
        if ($r > $b || ($r === $b && $q % 2 !== 0)) {
            $q += $a < 0 ? -1 : 1;
        }

        return $q;
    }

    /** Display rescale (half to even); arithmetic uses rescale() */
    private static function rescale_for_display(int $value, int $from, int $to): int
    {
        return $to >= $from ? $value * (10 ** ($to - $from)) : self::round_div_half_even($value, 10 ** ($from - $to));
    }

    /** A value at scale $from expressed at scale $to, half up (e.g. 15425 thousandths of a peso -> 1543 centavos) */
    public static function rescale(int $value, int $from, int $to): int
    {
        if ($to >= $from) {
            return $value * (10 ** ($to - $from));
        }

        return self::round_div($value, 10 ** ($from - $to));
    }

    /**
     * Centavos as the shop shows money (Settings > Wika at rehiyon): currency symbol, currency decimals, thousands
     * separator; negative as "-₱32.14" like OSPOS
     */
    public static function format(int $centavos): string
    {
        $decimals = max(0, min(2, (int) AppConfig::get('currency_decimals', '2')));
        $value = self::rescale_for_display($centavos, 2, $decimals);
        $text = self::to_decimal(abs($value), $decimals);
        if (AppConfig::get('thousands_separator', '1') !== '0' && AppConfig::get('thousands_separator', '1') !== '') {
            $parts = explode('.', $text);
            $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = implode('.', $parts);
        }

        return ($value < 0 ? '-' : '') . AppConfig::get('currency_symbol', '₱') . $text;
    }

    /** Thousandths as the shop shows quantities (quantity decimals, trailing zeros kept to that many; half to even) */
    public static function format_quantity(int $thousandths): string
    {
        $decimals = max(0, min(3, (int) AppConfig::get('quantity_decimals', '0')));

        return self::to_decimal(self::rescale_for_display($thousandths, 3, $decimals), $decimals);
    }
}

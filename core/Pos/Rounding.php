<?php
namespace Radiance\Pos;

/**
 * OSPOS's rounding modes (models/enums/Rounding_mode.php) and the two places that apply them, kept with their odd
 * behaviours on purpose (tests/golden/README.md, behaviours 4 and 5; recorded, not fixed):
 *   - round_number(): one line's tax and the cash total. Round up / round down run in floating point, so an exact
 *     0.07 becomes 0.08 (ceil(100 x 0.07) = 8) and an exact 0.29 rounded down becomes 0.28.
 *   - round_group(): a tax group's total (Tax_lib::round_taxes). Round up / down scale by 10^(decimals - 1) (one
 *     decimal less than asked), half odd rounds half up, half five rounds the tax to a multiple of 5.
 */
final class Rounding
{
    public const HALF_UP = 1;
    public const HALF_DOWN = 2;
    public const HALF_EVEN = 3;
    public const HALF_ODD = 4;
    public const ROUND_UP = 5;
    public const ROUND_DOWN = 6;
    public const HALF_FIVE = 7;

    /** Rounding_mode::round_number($mode, $amount, $decimals); the result is the float OSPOS gets, as text */
    public static function round_number(int $mode, Num $amount, int $decimals): Num
    {
        if ($mode === self::ROUND_UP || $mode === self::ROUND_DOWN) {
            $fig = $decimals >= 0 ? (float) (10 ** $decimals) : 10.0 ** $decimals;
            $x = $fig * $amount->to_float();
            if ($mode === self::ROUND_UP) {
                $r = (ceil($x) + ceil($x - ceil($x))) / $fig;
            } else {
                $r = (floor($x) + floor($x - floor($x))) / $fig;
            }

            return Num::of($r);
        }
        if ($mode === self::HALF_FIVE) {
            return $amount->div(5)->round($decimals, Num::HALF_EVEN)->mul(5);
        }

        return $amount->round($decimals, self::php_mode($mode))->float14();
    }

    /** Tax_lib::round_taxes for one group total ($decimals: tax decimals if tax_included, else currency decimals) */
    public static function round_group(int $mode, Num $amount, int $decimals): Num
    {
        switch ($mode) {
            case self::HALF_UP:
            case self::HALF_ODD:
                return $amount->round($decimals, Num::HALF_UP)->float14();
            case self::HALF_DOWN:
                return $amount->round($decimals, Num::HALF_DOWN)->float14();
            case self::HALF_EVEN:
                return $amount->round($decimals, Num::HALF_EVEN)->float14();
            case self::ROUND_UP:
            case self::ROUND_DOWN:
                $fig = (float) (int) str_pad('1', $decimals, '0');
                $x = $amount->to_float() * $fig;

                return Num::of(($mode === self::ROUND_UP ? ceil($x) : floor($x)) / $fig);
            case self::HALF_FIVE:
                return $amount->div(5)->round(0, Num::HALF_UP)->mul(5);
            default:
                return $amount;
        }
    }

    /** PHP's round() mode for a Rounding_mode code (codes 1-4 are PHP_ROUND_HALF_*) */
    private static function php_mode(int $mode): int
    {
        return match ($mode) {
            self::HALF_DOWN => Num::HALF_DOWN,
            self::HALF_EVEN => Num::HALF_EVEN,
            self::HALF_ODD => Num::HALF_ODD,
            default => Num::HALF_UP,
        };
    }
}

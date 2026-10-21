<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Rounding;
use Radiance\Pos\Shop;

/** OSPOS's rounding modes with the behaviours the golden master recorded (tests/golden/README.md 4, 5, 10, 13) */
final class RoundingEngineTest extends TestCase
{
    public function test_line_tax_round_up_and_down_run_in_floating_point(): void
    {
        // ceil(100 x 0.07) = 8 in floating point: an exact 0.07 becomes 0.08; floor(100 x 0.29) = 28
        $this->assertSame('0.08', Rounding::round_number(Rounding::ROUND_UP, Num::of('0.0700'), 2)->text());
        $this->assertSame('0.28', Rounding::round_number(Rounding::ROUND_DOWN, Num::of('0.2900'), 2)->text());
        $this->assertSame('1.13', Rounding::round_number(Rounding::ROUND_UP, Num::of('1.1201'), 2)->text());
        $this->assertSame('112.45', Rounding::round_number(Rounding::HALF_UP, Num::of('112.4450'), 2)->text());
        $this->assertSame('112.44', Rounding::round_number(Rounding::HALF_DOWN, Num::of('112.4450'), 2)->text());
        $this->assertSame('112.44', Rounding::round_number(Rounding::HALF_EVEN, Num::of('112.4450'), 2)->text());
        $this->assertSame('112.45', Rounding::round_number(Rounding::HALF_ODD, Num::of('112.4450'), 2)->text());
    }

    public function test_cash_rounding_half_five_and_negative_decimals(): void
    {
        // half five: to 0.05 at 2 decimals, to 5 pesos at 0 decimals
        $this->assertSame('112.45', Rounding::round_number(Rounding::HALF_FIVE, Num::of('112.4700'), 2)->text());
        $this->assertSame('110', Rounding::round_number(Rounding::HALF_FIVE, Num::of('112.4500'), 0)->text());
        $this->assertSame('1260', Rounding::round_number(Rounding::HALF_UP, Num::of('1257.87'), -1)->text());
        $this->assertSame('1260', Rounding::round_number(Rounding::ROUND_UP, Num::of('1251.00'), -1)->text());
    }

    public function test_group_rounding_quirks(): void
    {
        // round up / down scale by 10^(decimals - 1): at 2 decimals they round to one decimal
        $this->assertSame('1.1', Rounding::round_group(Rounding::ROUND_UP, Num::of('1.03'), 2)->text());
        $this->assertSame('1', Rounding::round_group(Rounding::ROUND_DOWN, Num::of('1.02'), 2)->text());
        // half odd rounds half up; half five makes the tax a multiple of 5 (1.42 -> 0)
        $this->assertSame('1.03', Rounding::round_group(Rounding::HALF_ODD, Num::of('1.025'), 2)->text());
        $this->assertSame('0', Rounding::round_group(Rounding::HALF_FIVE, Num::of('1.42'), 2)->text());
        $this->assertSame('10', Rounding::round_group(Rounding::HALF_FIVE, Num::of('7.6'), 2)->text());
    }

    public function test_display_rounds_half_even_and_reads_typed_amounts_like_ospos(): void
    {
        $display = new Display(new Shop(['currency_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1', 'quantity_decimals' => '0']));
        $this->assertSame('₱15.42', $display->currency(Num::of('15.425')));
        $this->assertSame('-₱1,234.50', $display->currency(Num::of('-1234.5')));
        $this->assertSame('-₱0.00', $display->currency(Num::zero(), true));
        $this->assertSame('2', $display->quantity(Num::of('1.5')));
        $this->assertSame('1234.5', $display->parse('1,234.50')->text());
        $this->assertNull($display->parse('abc'));
        $off = new Display(new Shop(['currency_decimals' => '2', 'thousands_separator' => '0']));
        $this->assertSame('1', $off->parse('1,234.50')->text());
        $this->assertSame('1234.50', $off->currency_no_money(Num::of('1234.5')));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;

/** The engine's exact decimal: bcmath truncation and PHP 7.4 float behaviour, on integers */
final class NumEngineTest extends TestCase
{
    public function test_bc_operations_truncate_like_bcmath(): void
    {
        // the VAT inside 75.00 at scale 4: 75 / 1.12 is cut to 66.9642 (README behaviour 9)
        $this->assertSame('66.9642', Num::bc_div('75', '1.12', 4)->text(4));
        $this->assertSame('8.0358', Num::bc_sub('75', Num::bc_div('75', '1.12', 4), 4)->text(4));
        $this->assertSame('-178.5714', Num::bc_div('-200', '1.12', 4)->text(4));
        $this->assertSame('0.1055', Num::bc_div('10.555', '100', 4)->text(4));
        $this->assertSame('15.4250', Num::bc_mul('1.25', '12.34', 4)->text(4));
        $this->assertSame('15.42', Num::bc_mul('1.25', '12.34', 2)->text(2));
        $this->assertSame('-1.1100', Num::bc_sub('0.01', '1.12', 4)->text(4));
        $this->assertSame(0, Num::bc_comp('0.0049', '0', 2));
    }

    public function test_bc_operations_agree_with_bcmath_on_many_values(): void
    {
        if (!extension_loaded('bcmath')) {
            $this->markTestSkipped('bcmath is only the reference here');
        }
        $values = ['0', '0.01', '1.12', '-3.3333', '112.45', '9999.99', '-0.005', '12.000', '75', '0.0700', '999999.99'];
        foreach ([2, 4, 6] as $scale) {
            foreach ($values as $a) {
                foreach ($values as $b) {
                    $this->assertSame(bcadd($a, $b, $scale), Num::bc_add($a, $b, $scale)->text($scale), "$a + $b at $scale");
                    $this->assertSame(bcmul($a, $b, $scale), Num::bc_mul($a, $b, $scale)->text($scale), "$a * $b at $scale");
                    if ((float) $b != 0.0) {
                        $this->assertSame(bcdiv($a, $b, $scale), Num::bc_div($a, $b, $scale)->text($scale), "$a / $b at $scale");
                    }
                }
            }
        }
    }

    public function test_floats_are_written_as_php_7_4_writes_them(): void
    {
        $this->assertSame('0.3', Num::float_text(0.1 + 0.2));
        $this->assertSame('10000000000000', Num::float_text(9999999999999.99));
        $this->assertSame('1.0E+14', Num::float_text(1e14));
        $this->assertSame('1.0E-5', Num::float_text(0.00001));
        $this->assertSame('-0.45', Num::float_text(112.0 - 112.45));
        $this->assertSame('1071428571428.6', Num::of(1071428571428.5704)->text());
        $this->assertSame('0.33333333333333', Num::int(1)->div(3)->text());
    }

    public function test_round_is_phps_round_on_the_decimal_value(): void
    {
        $this->assertSame('1.05', Num::of('1.045')->round(2)->text());
        $this->assertSame('-3', Num::of('-2.5')->round(0)->text());
        $this->assertSame('-2', Num::of('-2.5')->round(0, Num::HALF_DOWN)->text());
        $this->assertSame('2', Num::of('2.5')->round(0, Num::HALF_EVEN)->text());
        $this->assertSame('3', Num::of('2.5')->round(0, Num::HALF_ODD)->text());
        $this->assertSame('20', Num::of('22.49')->round(-1)->text());
        $this->assertSame(1543, Num::of('15.425')->to_scaled(2));
        $this->assertSame(-1543, Num::of('-15.425')->to_scaled(2));
    }

    public function test_values_beyond_64_bits_in_between_still_come_out_exact(): void
    {
        // 9,999,999,999,999.99 x 999 at scale 4: the product of the scaled integers needs more than 64 bits
        $this->assertSame('9989999999999990.0100', Num::bc_mul('9999999999999.99', '999', 4)->text(4));
        $this->assertSame('8928571428571.4196', Num::bc_div('9999999999999.99', '1.12', 4)->text(4));
        $this->assertSame(1, Num::of('9999999999999.99')->cmp('9999999999999.98'));
    }

    public function test_php_conversions_of_text(): void
    {
        $this->assertTrue(Num::of('')->is_zero());
        $this->assertTrue(Num::of(null)->is_zero());
        $this->assertSame('12', Num::of('12abc')->text());
        $this->assertSame('-0.5', Num::of('-.50')->text());
        $this->assertSame('112', Num::of('112.0000')->text());
    }
}

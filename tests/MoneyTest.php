<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Money;

final class MoneyTest extends TestCase
{
    protected function setUp(): void
    {
        AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'thousands_separator' => '1', 'quantity_decimals' => '0']);
    }

    public function test_parse_is_exact_and_refuses_extra_decimals(): void
    {
        $this->assertSame(123450, Money::parse('1,234.50'));
        $this->assertSame(-50, Money::parse('-0.50'));
        $this->assertSame(1200, Money::parse('12'));
        $this->assertSame(1250, Money::parse('12.5'));
        $this->assertSame(1250, Money::parse('12.500'));
        $this->assertSame(1500, Money::parse('1.5', 3));
        $this->expectException(InvalidArgumentException::class);
        Money::parse('10.555');
    }

    public function test_round_div_is_half_up_away_from_zero(): void
    {
        $this->assertSame(1543, Money::round_div(15425, 10));
        $this->assertSame(-1543, Money::round_div(-15425, 10));
        $this->assertSame(1542, Money::round_div(15424, 10));
        $this->assertSame(0, Money::round_div(4, 10));
        $this->assertSame(1, Money::round_div(5, 10));
    }

    public function test_rescale_between_quantities_money_and_rates(): void
    {
        // 1.25 x 12.34 = 15.425 (thousandths x centavos = 1e-5) -> 15.43
        $this->assertSame(1543, Money::rescale(1250 * 1234, 5, 2));
        $this->assertSame(1200, Money::rescale(120000, 4, 2)); // 12.0000 -> 12.00
        $this->assertSame(1000, Money::rescale(10, 0, 2));
    }

    public function test_format_follows_the_shop_settings(): void
    {
        $this->assertSame('₱1,234.50', Money::format(123450));
        $this->assertSame('-₱32.14', Money::format(-3214));
        $this->assertSame('₱0.00', Money::format(0));
        AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '0', 'thousands_separator' => '0']);
        $this->assertSame('₱89', Money::format(8888));
        // display rounds half to even, as OSPOS's ICU formatting: 1234.50 -> 1234, 1235.50 -> 1236, -0.50 -> -0
        $this->assertSame('₱1234', Money::format(123450));
        $this->assertSame('₱1236', Money::format(123550));
        $this->assertSame('₱1', Money::format(51));
    }

    public function test_quantities(): void
    {
        $this->assertSame('2', Money::format_quantity(1500));
        $this->assertSame('8', Money::format_quantity(8500)); // half to even, as OSPOS shows it
        $this->assertSame('10', Money::format_quantity(9500));
        $this->assertSame('-8', Money::format_quantity(-8500));
        AppConfig::set_all(['quantity_decimals' => '2']);
        $this->assertSame('1.50', Money::format_quantity(1500));
        $this->assertSame('0.00', Money::format_quantity(5));  // 0.005: half to even
        $this->assertSame('0.02', Money::format_quantity(15)); // 0.015
    }
}

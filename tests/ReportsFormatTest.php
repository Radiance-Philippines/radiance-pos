<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_format.php: the engine's whole numbers written as the shops' reports print them (to_currency,
 * to_currency_tax, to_quantity_decimals, MySQL's text, percents, line discounts, the shop's date formats).
 */
require_once __DIR__ . '/../modules/reports/Report_format.php';

final class ReportsFormatTest extends TestCase
{
    private static function format(array $config = []): Report_format
    {
        return new Report_format($config + ['currency_symbol' => '₱', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A']);
    }

    /** @return array<string, array{array<string, mixed>, mixed, string, array<string, mixed>}> */
    public static function cells(): array
    {
        $money = ['key' => 'total', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'];
        return [
            'money' => [$money, 123456, '₱1,234.56', []],
            'negative money' => [$money, -2250, '-₱22.50', []],
            'zero' => [$money, 0, '₱0.00', []],
            'cents only' => [$money, 5, '₱0.05', []],
            'negative cents' => [$money, -5, '-₱0.05', []],
            'big money as text (JSON_BIGINT_AS_STRING)' => [$money, '92233720368547758070', '₱922,337,203,685,477,580.70', []],
            'null prints nothing' => [$money, null, '', []],
            'money tax at 3 decimals' => [['key' => 'tax', 'kind' => 'money', 'scale' => 3, 'format' => 'currency_tax'], 12345, '₱12.345', []],
            'quantity grouped' => [['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity'], 15529, '15,529', []],
            'quantity decimals' => [['key' => 'quantity', 'kind' => 'quantity', 'scale' => 2, 'format' => 'quantity'], -650, '-6.50', []],
            'count' => [['key' => 'sales', 'kind' => 'int', 'scale' => 0, 'format' => 'quantity'], 2541, '2,541', []],
            'plain count' => [['key' => 'count', 'kind' => 'int', 'format' => 'plain'], 12, '12', []],
            'MySQL text of a price' => [['key' => 'unit_price', 'kind' => 'money', 'scale' => 2, 'format' => 'plain'], 10500, '105.00', []],
            'MySQL text of a rate' => [['key' => 'tax_rate', 'kind' => 'percent', 'scale' => 4, 'format' => 'plain'], 120000, '12.0000', []],
            'percent' => [['key' => 'item_rating_percentage', 'kind' => 'percent', 'scale' => 2, 'format' => 'percent'], 9836, '98.36%', []],
            'percent discount' => [['key' => 'discount', 'kind' => 'money', 'scale' => 2, 'format' => 'discount'], 1000, '10.00%', ['discount_type' => 0]],
            'fixed discount' => [['key' => 'discount', 'kind' => 'money', 'scale' => 2, 'format' => 'discount'], 1000, '₱10.00', ['discount_type' => 1]],
            'text' => [['key' => 'name', 'kind' => 'text', 'format' => 'text'], 'BL CREAM <b>', 'BL CREAM <b>', []],
            'text already a figure' => [['key' => 'tax_percent', 'kind' => 'text', 'format' => 'text'], '12.00%', '12.00%', []],
            'date' => [['key' => 'sale_date', 'kind' => 'date', 'format' => 'date'], '2025-03-01', '03/01/2025', []],
            'date and time' => [['key' => 'sale_time', 'kind' => 'date', 'format' => 'datetime'], '2025-03-31 19:00:53', '03/31/2025 07:00:53 PM', []],
        ];
    }

    #[DataProvider('cells')]
    public function testCell(array $column, mixed $value, string $expected, array $row): void
    {
        $this->assertSame($expected, self::format()->cell($column, $value, $row));
    }

    public function testShopSettings(): void
    {
        $f = self::format(['thousands_separator' => '0', 'currency_symbol' => 'PHP ', 'dateformat' => 'd/m/Y', 'timeformat' => 'H:i']);
        $this->assertSame('PHP 1234.56', $f->currency(123456, 2));
        $this->assertSame('-PHP 1234.56', $f->currency(-123456, 2));
        $this->assertSame('15529', $f->cell(['key' => 'q', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity'], 15529));
        $this->assertSame('31/03/2025 19:00', $f->date('2025-03-31 19:00:53', true));
        $this->assertSame('₱1,235', self::format()->currency(1235, 0), 'no currency decimals: the engine gives whole pesos');
    }

    public function testSummaryFigures(): void
    {
        $f = self::format();
        $this->assertSame('15529', $f->summary(['key' => 'total_quantity', 'kind' => 'quantity', 'scale' => 3, 'format' => 'plain'], 15529000), 'Total quantity: PHP\'s float text');
        $this->assertSame('12.5', $f->summary(['key' => 'total_quantity', 'kind' => 'quantity', 'scale' => 3, 'format' => 'plain'], 12500));
        $this->assertSame('₱2,298.27', $f->summary(['key' => 'profit', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'], 229827));
        $this->assertSame('₱0.00', $f->summary(['key' => 'profit', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'], null));
        $this->assertSame('-₱0.15', $f->summary(['key' => 'profit_after_tax', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'], -15));
    }

    public function testDecimalText(): void
    {
        $f = self::format();
        $this->assertSame('0.000', $f->decimal(0, 3));
        $this->assertSame('-0.001', $f->decimal(-1, 3));
        $this->assertSame('0.00', $f->decimal(-0, 2));
        $this->assertSame('1,000,000', $f->decimal(1000000, 0, true));
        $this->assertSame('x', $f->decimal('x', 2), 'not a number: as it is');
    }
}

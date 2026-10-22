<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_filters.php: RadOSPOS's report inputs (helpers/report_helper.php report_filter_*): the URL
 * shape, the defaults a bare link opens with, what a URL may carry, the engine's params per report.
 */
require_once __DIR__ . '/../modules/reports/Report_filters.php';

final class ReportsFiltersTest extends TestCase
{
    private static function line(): callable
    {
        return static fn (string $key): string => $key;
    }

    public function testLayoutsAndVisibleInputs(): void
    {
        $this->assertSame(['start', 'end', 'type', 'location', 'discount_type'], Report_filters::layout('sales'));
        $this->assertSame(['start', 'end', 'entity', 'type', 'payment_type'], Report_filters::layout('customer'));
        $this->assertSame(['location', 'item_count'], Report_filters::layout('inventory'));
        $this->assertSame([], Report_filters::layout(''));
        $this->assertSame(['dates', 'type', 'discount_type', 'location'], Report_filters::visible('discounts'));
        $this->assertSame(['dates'], Report_filters::visible('date_only'));
    }

    public function testSaleTypes(): void
    {
        $this->assertSame(['complete', 'sales', 'canceled', 'returns'], array_keys(Report_filters::type_options('sales', false, true, self::line())));
        $this->assertSame(['complete', 'sales', 'quotes', 'canceled', 'returns'], array_keys(Report_filters::type_options('specific', true, false, self::line())));
        $this->assertSame(['complete', 'sales', 'quotes', 'work_orders', 'canceled', 'returns'], array_keys(Report_filters::type_options('customer', true, true, self::line())));
        $this->assertSame(['all', 'receiving', 'returns', 'requisitions'], array_keys(Report_filters::type_options('receivings', true, true, self::line())));
        $this->assertSame([], Report_filters::type_options('date_only', true, true, self::line()));
    }

    public function testLocationsAllFirstThenReversed(): void
    {
        $this->assertSame(['all' => 'All', '3' => 'C', '1' => 'A'], Report_filters::location_options([1 => 'A', 3 => 'C'], 'All'));
        $this->assertSame('sales', Report_filters::location_module('discounts'));
        $this->assertSame('receivings', Report_filters::location_module('receivings'));
        $this->assertSame('items', Report_filters::location_module('inventory'));
        $this->assertNull(Report_filters::location_module('specific'));
    }

    public function testDefaultsAreTodayAndTheFirstChoices(): void
    {
        $today = Report_filters::today(new DateTimeImmutable('2026-10-23 15:00:00'), false);
        $this->assertSame(['2026-10-23', '2026-10-23'], $today);
        $this->assertSame(['2026-10-23 00:00:00', '2026-10-23 23:59:59'], Report_filters::today(new DateTimeImmutable('2026-10-23 15:00:00'), true));
        $sales = Report_filters::defaults('sales', [], $today, 1);
        $this->assertSame(['2026-10-23', '2026-10-23', 'complete', 'all', '0'], [$sales['start'], $sales['end'], $sales['type'], $sales['location'], $sales['discount_type']]);
        $this->assertSame('1', Report_filters::defaults('discounts', [], $today, 1)['discount_type'], 'the shop\'s default sales discount type');
        $this->assertSame('0', Report_filters::defaults('date_only', [], $today, 0)['type']);
        $this->assertSame('all', Report_filters::defaults('receivings', [], $today, 0)['type']);
        $this->assertSame('20', Report_filters::defaults('customer', ['entity' => ['20' => 'Zz', '7' => 'Ro']], $today, 0)['entity']);
        $this->assertSame('0', Report_filters::defaults('customer', [], $today, 0)['entity'], 'no customer: 0, as report_filter_defaults');
    }

    public function testUrlsAsRadOsposBuiltThem(): void
    {
        $values = Report_filters::defaults('sales', [], ['2025-03-01', '2025-03-31'], 0);
        $this->assertSame('reports/summary_sales/2025-03-01/2025-03-31/complete/all/0', Report_filters::path('summary_sales', 'sales', $values));
        $values = Report_filters::defaults('customer', [], ['2025-03-01 00:00:00', '2025-03-31 23:59:59'], 0);
        $values['entity'] = '7';
        $this->assertSame('reports/specific_customer/2025-03-01%2000%3A00%3A00/2025-03-31%2023%3A59%3A59/7/complete/all', Report_filters::path('specific_customer', 'customer', $values));
        $this->assertSame('reports/inventory_summary/all/all', Report_filters::path('inventory_summary', 'inventory', Report_filters::defaults('inventory', [], ['x', 'y'], 0)));
        $this->assertSame('reports/inventory_low', Report_filters::path('inventory_low', '', []));
    }

    /** @return array<string, array{string, list<string>, ?string, array<string, string>}> */
    public static function urls(): array
    {
        return [
            'full sales URL' => ['sales', ['2025-03-01', '2025-03-31', 'sales', '1', '0'], null, ['start' => '2025-03-01', 'end' => '2025-03-31', 'type' => 'sales', 'location' => '1']],
            'RadOSPOS method without the location' => ['sales', ['2025-03-01', '2025-03-31', 'complete'], null, ['location' => 'all', 'discount_type' => '0']],
            'a date that is not a date' => ['sales', ['2025-02-30', '2025-03-31', 'complete', 'all', '0'], 'rpos_reports_bad_date', []],
            'text as a date' => ['sales', ['yesterday', '2025-03-31', 'complete', 'all', '0'], 'rpos_reports_bad_date', []],
            'another person\'s location' => ['sales', ['2025-03-01', '2025-03-31', 'complete', '2', '0'], 'rpos_reports_location_refused', []],
            'an odd sale type goes to the engine as OSPOS passed it' => ['sales', ['2025-03-01', '2025-03-31', 'everything', 'all', '0'], null, ['type' => 'everything']],
            'a sale type with markup falls back' => ['sales', ['2025-03-01', '2025-03-31', '<b>', 'all', '0'], null, ['type' => 'complete']],
            'discount type other than 1 is 0' => ['discounts', ['2025-03-01', '2025-03-31', 'complete', 'all', '7'], null, ['discount_type' => '0']],
            'customer and payment type' => ['customer', ['2025-03-01', '2025-03-31', '7', 'complete', 'cash'], null, ['entity' => '7', 'payment_type' => 'cash']],
            'unknown payment type' => ['customer', ['2025-03-01', '2025-03-31', '7', 'complete', 'bitcoin'], null, ['payment_type' => 'all']],
            'entity not a number' => ['specific', ['2025-03-01', '2025-03-31', '7 OR 1=1', 'complete', '0'], 'rpos_reports_bad_input', []],
            'inventory' => ['inventory', ['1', 'zero_and_less'], null, ['location' => '1', 'item_count' => 'zero_and_less']],
            'inventory unknown count' => ['inventory', ['all', 'some'], null, ['item_count' => 'all']],
        ];
    }

    #[DataProvider('urls')]
    public function testValuesOfAUrl(string $kind, array $segments, ?string $error, array $expected): void
    {
        $options = ['location' => ['all' => 'All', '1' => 'stock'], 'entity' => ['7' => 'Ro']];
        $defaults = Report_filters::defaults($kind, $options, ['2026-10-23', '2026-10-23'], 0);
        $checked = Report_filters::values($kind, $segments, $defaults, $options, false);
        $this->assertSame($error, $checked['error']);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $checked['values'][$key], $key);
        }
    }

    public function testDatesWithTime(): void
    {
        $this->assertSame('2025-03-01 00:00:00', Report_filters::date_value('2025-03-01', true, false));
        $this->assertSame('2025-03-31 23:59:59', Report_filters::date_value('2025-03-31', true, true));
        $this->assertSame('2025-03-01 08:30:00', Report_filters::date_value('2025-03-01T08:30', true, false));
        $this->assertSame('2025-03-01 08:30:15', Report_filters::date_value('2025-03-01 08:30:15', true, false));
        $this->assertNull(Report_filters::date_value('2025-03-01 25:00:00', true, false));
        $this->assertNull(Report_filters::date_value('2025-03-01 08:30:00', false, false), 'a time only where the shop reports by date and time');
        $this->assertSame('2025-03-01', Report_filters::date_value('2025-03-01', false, false));
    }

    public function testEngineParamsAsEachMethodPassedThem(): void
    {
        $v = ['start' => '2025-03-01', 'end' => '2025-03-31', 'type' => 'sales', 'location' => '1', 'discount_type' => '1', 'entity' => '9', 'payment_type' => 'cash', 'item_count' => 'all'];
        $d = ['start_date' => '2025-03-01', 'end_date' => '2025-03-31'];
        $this->assertSame($d + ['sale_type' => 'sales', 'location_id' => '1'], Report_filters::engine_params('summary_sales', 'sales', $v, 'now'));
        $this->assertSame($d + ['sale_type' => 'complete', 'location_id' => 'all'], Report_filters::engine_params('summary_payments', 'date_only', $v, 'now'), 'Summary payments: completed sales, every location');
        $this->assertSame($d + ['sale_type' => 'sales', 'location_id' => '1'], Report_filters::engine_params('graphical_summary_payments', 'sales', $v, 'now'));
        $this->assertSame($d, Report_filters::engine_params('summary_dashboards', 'sales', $v, 'now'), 'My Dashboard reads the dates only');
        $this->assertSame($d + ['sale_type' => 'sales'], Report_filters::engine_params('summary_expenses_categories', 'date_only', $v, 'now'));
        $this->assertSame($d + ['sale_type' => 'sales', 'location_id' => '1', 'discount_type' => 1], Report_filters::engine_params('summary_discounts', 'discounts', $v, 'now'));
        $this->assertSame($d + ['receiving_type' => 'sales', 'location_id' => '1'], Report_filters::engine_params('detailed_receivings', 'receivings', $v, 'now'));
        $this->assertSame($d + ['customer_id' => 9, 'sale_type' => 'sales', 'payment_type' => 'cash'], Report_filters::engine_params('specific_customer', 'customer', $v, 'now'));
        $this->assertSame($d + ['employee_id' => 9, 'sale_type' => 'sales'], Report_filters::engine_params('specific_employee', 'specific', $v, 'now'));
        $this->assertSame($d + ['supplier_id' => 9, 'sale_type' => 'sales'], Report_filters::engine_params('specific_supplier', 'specific', $v, 'now'));
        $this->assertSame($d + ['discount' => 9, 'sale_type' => 'sales', 'discount_type' => 1], Report_filters::engine_params('specific_discount', 'specific_discount', $v, 'now'));
        $this->assertSame(['location_id' => '1', 'item_count' => 'all'], Report_filters::engine_params('inventory_summary', 'inventory', $v, 'now'));
        $this->assertSame(['location_id' => '1', 'item_count' => 'all', 'now' => '2026-10-23 10:00:00'], Report_filters::engine_params('inventory_rating', 'inventory', $v, '2026-10-23 10:00:00'));
        $this->assertSame([], Report_filters::engine_params('inventory_low', '', $v, 'now'));
    }
}

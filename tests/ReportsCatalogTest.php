<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_catalog.php: every report of the engine has its page; the grants, inputs and columns are
 * RadOSPOS's (Reports controller, report models' getDataColumns, views/reports/listing.php).
 */
require_once __DIR__ . '/../modules/reports/Report_catalog.php';

final class ReportsCatalogTest extends TestCase
{
    /** rpos-report --list (reports/README.md) */
    private const ENGINE = ['summary_sales', 'summary_categories', 'summary_expenses_categories', 'summary_customers', 'summary_suppliers',
        'summary_items', 'summary_employees', 'summary_taxes', 'summary_sales_taxes', 'summary_discounts', 'summary_payments', 'summary_dashboards',
        'graphical_summary_sales', 'graphical_summary_categories', 'graphical_summary_expenses_categories', 'graphical_summary_customers',
        'graphical_summary_suppliers', 'graphical_summary_items', 'graphical_summary_employees', 'graphical_summary_taxes',
        'graphical_summary_sales_taxes', 'graphical_summary_discounts', 'graphical_summary_payments', 'specific_customer', 'specific_employee',
        'specific_discount', 'specific_supplier', 'detailed_sales', 'detailed_receivings', 'inventory_low', 'inventory_summary', 'inventory_rating'];

    public function testEveryEngineReportHasAPage(): void
    {
        $names = Report_catalog::names();
        sort($names);
        $engine = self::ENGINE;
        sort($engine);
        $this->assertSame($engine, $names);
    }

    public function testGrantsAreTheReportsOwn(): void
    {
        $this->assertSame('reports_sales', Report_catalog::permission('summary_sales'));
        $this->assertSame('reports_sales', Report_catalog::permission('detailed_sales'));
        $this->assertSame('reports_sales_taxes', Report_catalog::permission('graphical_summary_sales_taxes'));
        $this->assertSame('reports_expenses_categories', Report_catalog::permission('summary_expenses_categories'));
        $this->assertSame('reports_customers', Report_catalog::permission('specific_customer'));
        $this->assertSame('reports_employees', Report_catalog::permission('specific_employee'));
        $this->assertSame('reports_discounts', Report_catalog::permission('specific_discount'));
        $this->assertSame('reports_suppliers', Report_catalog::permission('specific_supplier'));
        $this->assertSame('reports_receivings', Report_catalog::permission('detailed_receivings'));
        $this->assertSame('reports_dashboards', Report_catalog::permission('summary_dashboards'));
        foreach (['inventory_low', 'inventory_summary', 'inventory_rating'] as $report) {
            $this->assertSame('reports_inventory', Report_catalog::permission($report));
        }
        $this->assertNull(Report_catalog::permission('summary_remittances'));
    }

    public function testInputKindsAsReportFilterKind(): void
    {
        $kind = static fn (string $r): string => (string) Report_catalog::get($r)['kind'];
        $this->assertSame('date_only', $kind('summary_payments'));
        $this->assertSame('date_only', $kind('summary_expenses_categories'));
        $this->assertSame('date_only', $kind('graphical_summary_expenses_categories'));
        $this->assertSame('sales', $kind('graphical_summary_payments'), 'the payments chart is not in report_filter_kind()\'s date-only list');
        $this->assertSame('discounts', $kind('graphical_summary_discounts'));
        $this->assertSame('sales', $kind('summary_dashboards'));
        $this->assertSame('sales', $kind('detailed_sales'));
        $this->assertSame('receivings', $kind('detailed_receivings'));
        $this->assertSame('customer', $kind('specific_customer'));
        $this->assertSame('specific', $kind('specific_supplier'));
        $this->assertSame('specific_discount', $kind('specific_discount'));
        $this->assertSame('inventory', $kind('inventory_rating'));
        $this->assertSame('', $kind('inventory_low'));
    }

    public function testColumnsAsTheModelsGiveThem(): void
    {
        $columns = Report_catalog::get('detailed_sales')['columns'];
        $this->assertSame(['id', 'type_code', 'sale_time', 'quantity', 'employee_name', 'customer_name', 'subtotal', 'tax', 'total', 'cost', 'profit', 'payment_type', 'comment'], array_column($columns, 'key'));
        $by = array_column($columns, null, 'key');
        $this->assertSame('date', $by['sale_time']['sorter']);
        $this->assertSame('number', $by['profit']['sorter']);
        $this->assertNull($by['quantity']['sorter']);
        $this->assertFalse($by['payment_type']['sortable']);
        $this->assertFalse($by['comment']['visible'], 'Comments start hidden (8496173)');
        $this->assertTrue($by['comment']['sortable']);
        $this->assertSame(['discount', 'count', 'total'], array_column(Report_catalog::get('summary_discounts')['columns'], 'key'), 'the page\'s order, not the engine\'s');
        $this->assertFalse(array_column(Report_catalog::get('detailed_receivings')['columns'], null, 'key')['comment']['visible']);
        $this->assertNotContains('profit', array_column(Report_catalog::get('detailed_receivings')['columns'], 'key'), 'RadOSPOS shows no profit column there');
        $this->assertSame('reports_dashboards_branch', Report_catalog::get('summary_dashboards')['columns'][0]['title']);
        $this->assertSame('hbar', Report_catalog::get('graphical_summary_items')['chart']['type']);
        $this->assertFalse(Report_catalog::get('graphical_summary_discounts')['chart']['currency']);
    }

    public function testTheReportsPageListsByGrant(): void
    {
        $line = static fn (string $key): string => match ($key) {
            'reports_categories' => 'Categories', 'reports_customers' => 'Customers', 'reports_sales' => 'Transactions',
            'reports_receivings' => 'Receivings', 'reports_dashboards' => 'My Dashboard', 'reports_remittances' => 'My Employee Remittance',
            'reports_inventory_low' => 'Low Inventory', 'reports_inventory_rating' => 'Item Ratings', 'reports_inventory_summary' => 'Inventory Summary',
            'reports_unknown' => 'reports_unknown (TBD)',
            default => '',
        };
        $groups = Report_catalog::listing(['home', 'reports', 'reports_categories', 'reports_customers', 'reports_dashboards', 'reports_receivings',
            'reports_remittances', 'reports_sales', 'reports_unknown', 'reports_taxes'], $line);
        $this->assertSame([['graphical_summary_categories', 'Categories'], ['graphical_summary_customers', 'Customers'], ['graphical_summary_sales', 'Transactions']], $groups['graphical']);
        $this->assertSame([['summary_categories', 'Categories'], ['summary_customers', 'Customers'], ['summary_sales', 'Transactions']], $groups['summary']);
        $this->assertSame([['summary_dashboards', 'My Dashboard'], ['detailed_sales', 'Transactions'], ['detailed_receivings', 'Receivings'], ['specific_customer', 'Customers']], $groups['detailed'],
            'no My Employee Remittance (C-039, Q12); reports_taxes has no wording here, so it is left out as show_report() does');
        $this->assertNull($groups['inventory']);
        $with = Report_catalog::listing(['reports_inventory'], $line);
        $this->assertSame([['inventory_low', 'Low Inventory'], ['inventory_rating', 'Item Ratings'], ['inventory_summary', 'Inventory Summary']], $with['inventory']);
        $this->assertSame([], $with['graphical'], 'inventory is not a graphical or summary report');
    }

    public function testWhatShowsTheShopsSales(): void
    {
        // #96: every report adds up the shop's sales but expenses, receivings and inventory; the employee report is the
        // one a person who sees only their own opens for themselves
        $none = ['summary_expenses_categories', 'graphical_summary_expenses_categories', 'detailed_receivings', 'inventory_low', 'inventory_summary', 'inventory_rating'];
        foreach (Report_catalog::names() as $report) {
            $expected = in_array($report, $none, true) ? 'none' : ($report === 'specific_employee' ? 'own' : 'shop');
            $this->assertSame($expected, Report_catalog::sales_scope($report), $report);
        }
        $this->assertSame('none', Report_catalog::sales_scope('no_such_report'));
    }

    public function testWhoSeesOnlyTheirOwnSalesOpensOnlyThem(): void
    {
        // the jvmpharmacy cashiers' grants (OSPOS: Reports > Transactions, Customers), and a manager's
        $cashier = ['home', 'reports', 'reports_customers', 'reports_sales', 'sales', 'sales_stock'];
        $all = ['reports', 'reports_categories', 'reports_customers', 'reports_dashboards', 'reports_discounts', 'reports_employees', 'reports_expenses_categories',
            'reports_inventory', 'reports_items', 'reports_payments', 'reports_receivings', 'reports_sales', 'reports_sales_taxes', 'reports_suppliers', 'reports_taxes'];
        foreach (Report_catalog::names() as $report) {
            // who may see the shop's sales: exactly the report's own grant, as before
            $this->assertSame(in_array(Report_catalog::permission($report), $all, true), Report_catalog::may_open($report, $all, true), $report);
            $this->assertSame(in_array(Report_catalog::permission($report), $cashier, true), Report_catalog::may_open($report, $cashier, true), $report);
            // without it: nothing of the shop's sales, whatever the grants
            if (Report_catalog::sales_scope($report) === 'shop') {
                $this->assertFalse(Report_catalog::may_open($report, $all, false), $report);
            }
        }
        // their own sales (the employee report, for themselves) with Transactions' grant or its own; the rest as before
        $this->assertTrue(Report_catalog::may_open('specific_employee', $cashier, false));
        $this->assertTrue(Report_catalog::may_open('specific_employee', ['reports', 'reports_employees'], false));
        $this->assertFalse(Report_catalog::may_open('specific_employee', ['reports', 'reports_customers'], false));
        $this->assertTrue(Report_catalog::may_open('inventory_low', $all, false));
        $this->assertTrue(Report_catalog::may_open('detailed_receivings', $all, false));
        $this->assertTrue(Report_catalog::may_open('summary_expenses_categories', $all, false));
        $this->assertFalse(Report_catalog::may_open('inventory_low', $cashier, false));
        $this->assertFalse(Report_catalog::may_open('summary_remittances', $all, true));

        $line = static fn (string $key): string => match ($key) {
            'reports_customers' => 'Customers', 'reports_sales' => 'Transactions', 'reports_employees' => 'Employees', 'reports_receivings' => 'Receivings',
            'reports_expenses_categories' => 'Expenses', 'reports_inventory_low' => 'Low Inventory', 'rpos_reports_my_sales' => 'My sales',
            default => '',
        };
        // the cashier's Reports page: My sales only (no Transactions, no Customers' charts, summaries or specific report)
        $this->assertSame(['graphical' => [], 'summary' => [], 'detailed' => [['specific_employee', 'My sales']], 'inventory' => null], Report_catalog::listing($cashier, $line, false));
        // the same grants with the shop's sales: OSPOS's page, as before
        $this->assertSame(Report_catalog::listing($cashier, $line), Report_catalog::listing($cashier, $line, true));
        $this->assertSame([['detailed_sales', 'Transactions'], ['specific_customer', 'Customers']], Report_catalog::listing($cashier, $line, true)['detailed']);
        // a manager limited to their own: My sales once, then receivings; expenses and inventory stay
        $limited = Report_catalog::listing($all, $line, false);
        $this->assertSame([['specific_employee', 'My sales'], ['detailed_receivings', 'Receivings']], $limited['detailed']);
        $this->assertSame([['graphical_summary_expenses_categories', 'Expenses']], $limited['graphical']);
        $this->assertSame([['summary_expenses_categories', 'Expenses']], $limited['summary']);
        $this->assertSame([['inventory_low', 'Low Inventory']], $limited['inventory']);
    }
}

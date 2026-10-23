<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The register's dialogs, drawn as RadOSPOS draws them in its slide-over (bootstrap3-dialog): Suspended keeps its table
 * headers when empty and says "No records to display."; Shortcuts has the System / Helpful tabs; New Customer is the
 * customers module's own form (customers/view), no quick form of the register's own.
 */
final class SalesDialogsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'radiance', 'customers'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    public function test_an_empty_suspended_list_keeps_its_headers_and_says_so(): void
    {
        $html = $this->render('suspended', ['suspended_sales' => [], 'dateformat' => 'm/d/Y', 'dinner_tables' => false]);
        foreach (['sales_suspended_doc_id', 'sales_date', 'sales_customer', 'sales_employee', 'sales_comments', 'sales_unsuspend_and_delete'] as $key) {
            $this->assertStringContainsString('<th>' . Lang::line($key) . '</th>', $html);
        }
        $this->assertStringNotContainsString('<th>' . Lang::line('sales_table') . '</th>', $html);
        $this->assertStringContainsString('<tr class="radiance-empty-row"><td colspan="6">' . Lang::line('radiance_no_records') . '</td></tr>', $html);
        $this->assertStringContainsString('width: 750px !important;', $html, "RadOSPOS's own style: 750 px from 768 px up");
    }

    public function test_a_suspended_sale_unsuspends_into_the_register_and_a_table_shop_shows_its_table(): void
    {
        $sale = ['sale_id' => 41, 'doc_id' => '41', 'sale_time' => '2026-10-23 09:15:00', 'customer_id' => 7, 'c_first' => 'Juan', 'c_last' => 'Cruz',
            'employee_id' => 1, 'e_first' => 'Ana', 'e_last' => 'Reyes', 'comment' => '<b>later</b>', 'dinner_table' => 'Table 3'];
        $html = $this->render('suspended', ['suspended_sales' => [$sale], 'dateformat' => 'm/d/Y', 'dinner_tables' => true]);
        $this->assertStringContainsString('<th>' . Lang::line('sales_table') . '</th>', $html);
        $this->assertStringContainsString('<td>Table 3</td>', $html);
        $this->assertStringContainsString('<td>10/23/2026</td>', $html);
        $this->assertStringContainsString('&lt;b&gt;later&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('radiance-empty-row', $html);
        $this->assertMatchesRegularExpression('#data-dialog-close-after\s+hx-post="[^"]*sales/unsuspend" hx-vals=\'\{&quot;suspended_sale_id&quot;:&quot;41&quot;\}\'\s+hx-target="\#rpos-register"#', $html);
    }

    public function test_the_shortcuts_have_ospos_system_and_helpful_tabs(): void
    {
        $html = $this->render('help', []);
        $this->assertStringContainsString('<ul class="tw-tabs" id="SCTabs" data-toggle="tab">', $html);
        $this->assertStringContainsString('<li class="active"><a href="#system_shortcuts" data-toggle="tab"', $html);
        $this->assertStringContainsString('<li><a href="#browser_shortcuts" data-toggle="tab"', $html);
        $this->assertStringContainsString('<div class="tab-pane active" id="system_shortcuts">', $html);
        $this->assertStringContainsString('<div class="tab-pane" id="browser_shortcuts">', $html);
        $this->assertSame(16, substr_count($html, '<code>'), '10 system keys, 6 browser keys');
    }

    public function test_new_customer_is_the_customers_modules_form_in_the_slide_over(): void
    {
        $register = (string) file_get_contents(dirname(__DIR__) . '/modules/sales/views/register.php');
        $this->assertMatchesRegularExpression("#id=\"new_customer_button\"', Table_list::dialog_link\(\s*rpos_url\('customers/view'\)#", $register);
        $this->assertMatchesRegularExpression("#id=\"show_suspended_sales_button\"', Table_list::dialog_link\(\s*rpos_url\('sales/suspended'\)#", $register);
        $this->assertMatchesRegularExpression("#id=\"show_keyboard_help\"', Table_list::dialog_link\(\s*rpos_url\('sales/help'\)#", $register);
        $this->assertStringNotContainsString('rpos-sales-dialog', $register . file_get_contents(dirname(__DIR__) . '/modules/sales/views/register_page.php'));
        $this->assertFileDoesNotExist(dirname(__DIR__) . '/modules/sales/views/new_customer.php');
        $sales = (string) file_get_contents(dirname(__DIR__) . '/modules/sales/Sales.php');
        $this->assertStringNotContainsString('function new_customer', $sales);
        $this->assertStringNotContainsString('function save_customer', $sales);
    }

    private function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/modules/sales/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}

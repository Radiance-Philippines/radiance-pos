<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;

require_once dirname(__DIR__) . '/modules/sales/lang.php';

/*
 * The printouts' BIR wording (owner, 2026-10-25: "do all that"; #84): the BIR receipt is an invoice (RR 7-2024, the
 * EOPT Act) with RR 7-2024's VAT labels and no five-year line (RR 6-2022); every receipt shows a buyer's withholding
 * tax as "Less: Withholding Tax" (RR 6-2026), the BIR receipt and the A4 invoice always (0.00 without one).
 */
final class SalesReceiptsTest extends TestCase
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

    /** A 300.00 VAT-inclusive sale to a company that withheld 3.00 (1%) and paid 297.00 cash, as Sales_receipt builds it */
    private function sale(Num $withheld, string $vat_status = 'vat'): array
    {
        $display = new Display(new Shop(['currency_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1']));
        $payments = [['withholding' => false, 'type' => 'Cash', 'amount' => '-₱297.00', 'paid' => '₱297.00', 'paid_negated' => '-₱297.00']];
        if ($withheld->gt(0)) {
            array_unshift($payments, ['withholding' => true, 'type' => 'Less: Withholding Tax', 'amount' => '-₱3.00', 'paid' => '₱3.00', 'paid_negated' => '-₱3.00']);
        }
        $n = static fn (string $v): Num => Num::of($v);

        return [
            'page' => ['total' => $n('300'), 'discount' => Num::zero(), 'display' => ['total' => '₱300.00', 'subtotal' => '₱267.86', 'amount_change' => '₱0.00']],
            'display' => $display, 'title' => 'Sales Receipt', 'number' => 'POS 7', 'sale_id' => 7, 'is_document' => false,
            'company' => 'Botika', 'show_company' => true, 'logo' => '', 'address' => 'Lipa', 'phone' => '0917', 'company_info' => 'Lipa',
            'font_size' => 12, 'time' => '10/25/2026 10:00:00 AM', 'date' => '10/25/2026', 'employee' => 'Ana R', 'customer' => 'ACME Corp',
            'customer_info' => 'ACME Corp', 'comments' => '', 'invoice_number' => 'INV 7', 'quote_number' => null, 'work_order_number' => null,
            'lines' => [], 'taxes' => [], 'payments' => $payments, 'withholding' => $withheld, 'only_check' => false, 'amount_change' => Num::zero(),
            'giftcard_balance' => null, 'print_price_info' => true, 'return_policy' => '', 'payment_message' => '', 'invoice_default_comments' => '',
            'quote_default_comments' => '', 'include_hsn' => false, 'show_taxes' => false, 'show_total_discount' => false, 'show_tax_ind' => false,
            'show_description' => false, 'show_serialnumber' => false, 'units' => '1', 'barcode' => '',
            'bir' => ['vat_sales' => $n('267.86'), 'non_vat' => Num::zero(), 'zero_rated' => Num::zero(), 'total_sales' => $n('267.86'), 'vat' => $n('32.14'),
                'total' => $n('300'), 'discount' => Num::zero(), 'vat_exemption' => Num::zero()],
            'bir_settings' => ['business_tin' => '123-456-789-00000', 'business_min' => 'M1', 'business_sn' => 'S1', 'provider_name' => 'Radiance', 'provider_address' => '',
                'provider_tin' => '', 'provider_accreditation' => '', 'provider_issue_date' => '', 'provider_expire_date' => '', 'provider_ptu_no' => '', 'bir_vat_status' => $vat_status],
        ];
    }

    private function render(string $view, array $r): string
    {
        ob_start();
        require dirname(__DIR__) . '/modules/sales/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    public function test_the_bir_receipt_is_an_invoice_in_rr_7_2024_words(): void
    {
        $html = $this->render('receipt_bir', $this->sale(Num::zero()));
        foreach (['VATable Sales', 'VAT-Exempt Sales', 'Zero-Rated Sales', 'VAT Amount (12%)', 'THIS SERVES AS YOUR INVOICE', 'INVOICE #POS 7', 'VAT Reg. TIN: 123-456-789-00000'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
        foreach (['OFFICIAL RECEIPT', 'FIVE (5) YEARS', 'VAT Sales<', 'Non-VAT Sales', 'SALES #'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertStringContainsString('NON-VAT Reg. TIN: 123-456-789-00000', $this->render('receipt_bir', $this->sale(Num::zero(), 'non_vat')));
    }

    public function test_the_bir_receipt_always_has_the_withholding_line(): void
    {
        $none = $this->render('receipt_bir', $this->sale(Num::zero()));
        $this->assertMatchesRegularExpression('#Less: Withholding Tax</td>\s*<td class="total-value" id="rpos-bir-withholding">₱0.00</td>#', $none);
        $this->assertStringNotContainsString('rpos-bir-amount-due', $none);

        $html = $this->render('receipt_bir', $this->sale(Num::of('3')));
        $this->assertMatchesRegularExpression('#id="rpos-bir-withholding">₱3.00</td>#', $html);
        $this->assertMatchesRegularExpression('#Total Amount Due</td>\s*<td class="total-value" style="font-weight: bold;" id="rpos-bir-amount-due">₱297.00</td>#', $html);
        $this->assertSame(1, substr_count($html, 'class="rpos-receipt-payment"'), 'the withholding is not listed again as a payment');
        $this->assertStringContainsString('Cash Payment', $html);
    }

    public function test_every_receipt_names_the_withholding_in_birs_words(): void
    {
        foreach (['receipt_default', 'receipt_tablet_long', 'receipt_tablet_short', 'receipt_short'] as $view) {
            $html = $this->render($view, $this->sale(Num::of('3')));
            $this->assertStringContainsString('Less: Withholding Tax', $html, $view);
            $this->assertStringNotContainsString('Less: Withholding Tax Payment', $html, $view);
            $this->assertStringNotContainsString('Withholding Tax Payment', $html, $view);
        }
    }

    public function test_the_default_receipt_is_c1(): void
    {
        // owner, 2026-11-18 (#404): picked sample C1 and "Palitan ang Default" ("yun ang gaweng default sa mga botika")
        $r = $this->sale(Num::zero());
        $text = static fn (string $html): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $plain = $text($this->render('receipt_default', $r));
        $this->assertStringContainsString("TOTAL\u{a0} 0 Items ₱300.00 CASH ₱297.00 CHANGE ₱0.00", $plain, 'TOTAL and the items on one line, the payment positive and upper case');
        $this->assertStringNotContainsString('Cash Payment', $plain);
        $this->assertStringNotContainsString('-₱297.00', $plain);
        foreach (['Item', 'Price', 'Qty', 'Amount'] as $title) {
            $this->assertDoesNotMatchRegularExpression('#<th[^>]*>\s*' . $title . '\s*</th>#', $this->render('receipt_default', $r), 'no column titles');
        }
        $this->assertStringNotContainsString('VATable Sales', $plain, 'no breakdown without its rows (a non-VAT shop, or taxes not shown)');

        $r['vat_breakdown'] = [['VATable Sales', '₱267.86', 'rpos-receipt-vat-sales'], ['VAT Amount (12%)', '₱32.14', 'rpos-receipt-vat'],
            ['VAT-Exempt Sales', '₱0.00', 'rpos-receipt-non-vat'], ['Zero-Rated Sales', '₱0.00', 'rpos-receipt-zero-rated']];
        $r['show_taxes'] = true;
        $r['taxes'] = [['label' => '12% VAT', 'amount' => '₱32.14']];
        $plain = $text($this->render('receipt_default', $r));
        $this->assertStringContainsString('CHANGE ₱0.00 VATable Sales ₱267.86 VAT Amount (12%) ₱32.14 VAT-Exempt Sales ₱0.00 Zero-Rated Sales ₱0.00', $plain);
        $this->assertStringNotContainsString('12% VAT', $plain, 'the breakdown takes the place of the tax lines');
    }

    public function test_a_receipt_prints_in_english_on_a_filipino_page(): void
    {
        // owner, 2026-11-18 (#404): "english lang ang resibo"; dialog: "Lahat ng resibo, English"
        Lang::within('tl-PH', function (): void {
            $this->assertSame('SUKLI', Lang::line('rpos_sales_receipt_change'), 'the page is in Filipino');
            $html = Lang::within(Sales_receipt::LANGUAGE, fn (): string => $this->render('receipt_default', $this->sale(Num::zero())));
            $this->assertStringContainsString('CHANGE', $html);
            $this->assertStringContainsString('Cashier: Ana R', $html);
            $this->assertStringNotContainsString('SUKLI', $html);
            $this->assertStringNotContainsString('Kahera', $html);
            $this->assertSame('SUKLI', Lang::line('rpos_sales_receipt_change'), 'the page keeps its own words after the receipt');
        });
        $this->assertSame('CHANGE', Lang::line('rpos_sales_receipt_change'));
    }

    public function test_the_vat_breakdown_names_birs_rows_and_an_exemption_only_when_there_is_one(): void
    {
        $display = new Display(new Shop(['currency_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1']));
        $b = $this->sale(Num::zero())['bir'];
        $this->assertSame(['VATable Sales', 'VAT Amount (12%)', 'VAT-Exempt Sales', 'Zero-Rated Sales'], array_column(Sales_print::vat_breakdown($b, $display), 0));
        $this->assertSame(['₱267.86', '₱32.14', '₱0.00', '₱0.00'], array_column(Sales_print::vat_breakdown($b, $display), 1));
        $b['vat_exemption'] = Num::of('12');
        $this->assertSame(['VAT Exemption', '₱12.00'], array_slice(Sales_print::vat_breakdown($b, $display)[4], 0, 2));
    }

    public function test_the_invoice_always_has_the_withholding_line_under_its_total(): void
    {
        $r = $this->sale(Num::zero()) + ['kind' => 'invoice'];
        $html = $this->render('document_page', $r);
        $this->assertMatchesRegularExpression('#id="total">₱300.00</td>\s*</tr>\s*<tr>\s*<td colspan="\d+" class="blank"> </td>\s*<td colspan="2" class="total-line">Less: Withholding Tax</td>\s*<td class="total-value" id="withholding">₱0.00</td>#', $html);

        $r = $this->sale(Num::of('3')) + ['kind' => 'invoice'];
        $html = $this->render('document_page', $r);
        $this->assertStringContainsString('id="withholding">₱3.00</td>', $html);
        $this->assertSame(1, substr_count($html, 'Less: Withholding Tax'), 'once, under the total');

        $quote = $this->render('document_page', $this->sale(Num::zero()) + ['kind' => 'quote']);
        $this->assertStringNotContainsString('Withholding', $quote, 'a quote is not an invoice');
    }

    public function test_the_footer_line_is_on_the_receipt_and_invoice_emails_only(): void
    {
        $r = ['return_policy' => "THIS RECEIPT SERVES AS A SALES INVOICE.\nSALAMAT PO!"] + $this->sale(Num::zero());
        foreach (['receipt' => true, 'invoice' => true, 'tax_invoice' => true, 'quote' => false, 'work_order' => false] as $kind => $has) {
            $html = Sales_receipt::render_email(['r' => $r + ['kind' => $kind], 'kind' => $kind, 'intro' => 'Hi']);
            $this->assertSame($has, str_contains($html, 'SERVES AS A SALES INVOICE'), $kind . ': as it prints (#76)');
            $this->assertStringContainsString('Lipa', $html, $kind . ': the address stays');
        }
    }
}

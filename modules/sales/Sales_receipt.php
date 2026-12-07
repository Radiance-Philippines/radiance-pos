<?php
require_once __DIR__ . '/Code128.php';
require_once __DIR__ . '/Sales_print.php';
require_once __DIR__ . '/Sales_mail.php';
require_once dirname(__DIR__) . '/reports/bir/Bir_machines.php';

use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Pos\DiscountBuyer;
use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\Register;
use Radiance\Pos\SqliteStore;

/**
 * A saved sale as it prints and as it is emailed, apart from the request: the receipt and document pages (Sales), the
 * Send and Preview email buttons (Sales), and tools/shop-views.php (each shop's sample emails for the admin, owner
 * 2026-10-25: "pa preview ng mga invoice / receipts per client"; #79) all build it here.
 */
final class Sales_receipt
{
    /** The language every receipt prints in, whatever the shop's or the person's (owner, 2026-11-18: "english lang ang resibo", #404) */
    public const LANGUAGE = 'en-US';

    /** @param object $db modules/db Db */
    public function __construct(private object $db, private SqliteStore $store, private Register $register, private int $person_id)
    {
    }

    /**
     * A printout's data: the engine's page plus the shop, the customer, the cashier, the barcode, the special-discount
     * buyer the sale keeps (null: none), and what the BIR, tablet, invoice, quote and work order layouts print besides
     * (Sales::_load_sale_data / complete())
     */
    public function data(array $page, array $sale, string $time, int $employee_id): array
    {
        $display = $this->register->display();
        $shop = $this->register->shop;
        $employee = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $employee_id]) ?? ['first_name' => '', 'last_name' => ''];
        $customer = isset($page['customer_id']) ? $this->store->customer($page['customer_id']) : null;
        $stamp = strtotime($time) ?: time();
        $sale_id = (int) $sale['sale_id'];
        $number = 'POS ' . $sale_id; // DECISIONS Q4: "POS 123" on every print, scannable for a return
        $view = (string) ($page['view'] ?? 'sales/receipt');
        $title = match (true) {
            str_contains($view, 'quote') => Lang::line('sales_quote'),
            str_contains($view, 'work_order') => Lang::line('sales_work_order'),
            str_contains($view, 'tax_invoice') => Lang::line('sales_tax_invoice'),
            str_contains($view, 'invoice') => Lang::line('sales_invoice'),
            default => Lang::line('sales_receipt'),
        };
        $payments = [];
        $giftcard = false;
        $only_check = false;
        $withholding = Num::zero();
        foreach ($page['payments'] ?? [] as $i => $payment) {
            $shown = (string) ($page['display']['payments'][$i] ?? '');
            $type = (string) $payment['payment_type'];
            // RR 6-2026: the tax the buyer withholds is its own line, in BIR's words (English in both languages, #84)
            $withheld = $type === Payment::WITHHOLDING;
            if ($withheld) {
                $withholding = $withholding->add($payment['payment_amount']);
            }
            $payments[] = [
                'withholding' => $withheld,
                'type' => $withheld ? 'Less: Withholding Tax' : explode(':', $type)[0],
                'amount' => (string) substr($shown, (int) strrpos($shown, ' ') + 1), // negated, as the default receipt prints it
                'paid' => $display->currency($payment['payment_amount']),          // as the BIR, tablet, quote and work order print it
                'paid_negated' => $display->currency($payment['payment_amount']->neg(), $payment['payment_amount']->is_zero()),
            ];
            $giftcard = $giftcard || str_starts_with($type, Payment::GIFT_CARD);
            $only_check = $only_check || $type === Lang::line('sales_check');
        }
        // first under the total, as BIR's sample invoice has it (RMC 77-2024), the other payments in their order
        usort($payments, static fn (array $a, array $b): int => (int) $b['withholding'] <=> (int) $a['withholding']);
        $taxes = [];
        foreach ($page['taxes'] ?? [] as $tax) {
            $taxes[] = [
                'label' => $tax['tax_rate']->float14()->text() . '% ' . $tax['tax_group'],
                'amount' => $display->currency_tax($tax['sale_tax_amount']),
                'vatable' => $display->currency(($page['prediscount_subtotal'] ?? Num::zero())->sub($tax['sale_tax_amount'])), // C-013
            ];
        }
        $hsn = [];
        if (AppConfig::get('include_hsn') === '1' || AppConfig::get('invoice_type') === 'tax_invoice') {
            foreach ($page['lines'] as $line) {
                $hsn[(int) $line['item_id']] ??= (string) ($this->store->item((int) $line['item_id'])['hsn_code'] ?? '');
            }
        }
        $lines = [];
        foreach ($page['lines'] as $i => $line) {
            $lines[] = $line + [
                'shown' => $page['display']['lines'][$i],
                'hsn_code' => $hsn[(int) $line['item_id']] ?? '',
                'unit_after_discount' => $display->currency(Sales_print::unit_after_discount($line)),
                'discount_shown' => (int) $line['discount_type'] === Line::FIXED ? $display->currency($line['discount']) : $display->decimals($line['discount']) . '%',
            ];
        }
        $template = AppConfig::get('receipt_template', 'receipt_default');
        // a free shop (core/Plan) has no BIR: its receipt is never the BIR one, and says it is not an official receipt (receipt.php)
        if (\Radiance\Plan::free() && $template === 'receipt_bir') {
            $template = 'receipt_default';
        }
        // a sale whose special discount did not cover every line (#99) is printed as it was rung: its own lines' VAT
        $rung = $this->store->sale_coverage($sale_id);
        if ($rung !== []) {
            $page['vat_exempt'] = in_array(true, array_column($rung, 'vat_exempt'), true);
        }
        $vat_exempt = !empty($page['vat_exempt']) || Sales_print::was_vat_exempt($this->store, $shop, $sale_id, $customer);
        $customer_name = $customer === null ? null : (!empty($customer['company_name']) ? (string) $customer['company_name'] : $customer['first_name'] . ' ' . $customer['last_name']);
        $company_info = implode("\n", [AppConfig::get('address'), AppConfig::get('phone')]);
        if (AppConfig::get('account_number') !== '') {
            $company_info .= "\n" . Lang::line('sales_account_number') . ': ' . AppConfig::get('account_number');
        }
        if (AppConfig::get('tax_id') !== '') {
            $company_info .= "\n" . Lang::line('sales_tax_id') . ': ' . AppConfig::get('tax_id');
        }
        $customer_info = '';
        if ($customer !== null) {
            $location = (!empty($customer['zip']) || !empty($customer['city'])) ? $customer['zip'] . ' ' . $customer['city'] . "\n" . $customer['state'] : '';
            $customer_info = implode("\n", [$customer_name, (string) $customer['address_1'], $location]);
            if (!empty($customer['account_number'])) {
                $customer_info .= "\n" . Lang::line('sales_account_number') . ': ' . $customer['account_number'];
            }
            if ((string) ($customer['tax_id'] ?? '') !== '') {
                $customer_info .= "\n" . Lang::line('sales_tax_id') . ': ' . $customer['tax_id'];
            }
        }
        $email = $customer === null ? '' : (string) ($customer['email'] ?? '');
        $amount_change = ($page['amount_change'] ?? null) instanceof Num ? $page['amount_change'] : Num::zero();
        // the BIR machine the sale was numbered on (#86): its invoice (or return) number, and its MIN, serial no. and PTU
        // in place of the shop's on the BIR receipt; null: no machine, every receipt as before
        $machine = (new Bir_machines($this->db))->receipt($sale_id);
        $bir_settings = $template === 'receipt_bir' ? array_map(static fn (string $key): string => AppConfig::get($key), [
            'business_tin' => 'business_tin', 'business_min' => 'business_min', 'business_sn' => 'business_sn',
            'provider_name' => 'provider_name', 'provider_address' => 'provider_address', 'provider_tin' => 'provider_tin',
            'provider_accreditation' => 'provider_accreditation', 'provider_issue_date' => 'provider_issue_date',
            'provider_expire_date' => 'provider_expire_date', 'provider_ptu_no' => 'provider_ptu_no', 'bir_vat_status' => 'bir_vat_status',
        ]) : [];
        if ($bir_settings !== [] && $machine !== null) {
            $bir_settings = ['business_min' => $machine['min'], 'business_sn' => $machine['serial_no'], 'provider_ptu_no' => $machine['ptu_no']] + $bir_settings;
        }
        // who the sale's special discount was given to (#85): the receipts print its ID, the BIR receipt fills its blanks
        $buyer = $this->store->discount_buyer($sale_id);
        if ($buyer !== null) {
            $buyer['id_label'] = DiscountBuyer::id_label((string) $buyer['code']);
        }
        // #99: such a sale marks the lines its code covered ("[SC]", Sales_print::mark) and says what the discount and
        // the VAT exemption were on (RR 7-2024 Sec. 6(B)(18): the 20% and the 12% VAT exemption broken down); null for
        // every other sale, which prints exactly as before
        $special = null;
        if ($rung !== [] && isset($page['special']['code'])) {
            $parts = Sales_print::bir($this->store, $shop, $sale_id, $page, $vat_exempt);
            $special = ['code' => (string) $page['special']['code'], 'vat_exempt' => !empty($page['vat_exempt']),
                'exempt_sales' => $display->currency($parts['non_vat']), 'exemption' => $display->currency($parts['vat_exemption'])];
        }

        return [
            'page' => $page,
            'display' => $display,
            'title' => $title,
            'number' => $number,
            'sale_id' => $sale_id,
            'is_document' => $view !== 'sales/receipt',
            'company' => AppConfig::get('company'),
            'show_company' => AppConfig::enabled('receipt_show_company_name'),
            'logo' => AppConfig::get('company_logo'),
            'address' => AppConfig::get('address'),
            'phone' => AppConfig::get('phone'),
            'company_info' => $company_info,
            'font_size' => (int) AppConfig::get('receipt_font_size', '12'),
            'time' => date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'), $stamp),
            'date' => date(AppConfig::get('dateformat', 'm/d/Y'), $stamp),
            'employee' => trim($employee['first_name'] . ' ' . mb_substr((string) $employee['last_name'], 0, 1)),
            'customer' => $customer_name,
            'customer_info' => $customer_info,
            'customer_email' => $email,
            'comments' => (string) ($sale['comment'] ?? ''),
            'invoice_number' => $page['invoice_number'] ?? null,
            'quote_number' => $page['quote_number'] ?? null,
            'work_order_number' => $page['work_order_number'] ?? ($sale['work_order_number'] ?? null),
            'lines' => $lines,
            'taxes' => $taxes,
            'payments' => $payments,
            'withholding' => $withholding,
            'only_check' => $only_check,
            'amount_change' => $amount_change,
            'giftcard_balance' => $giftcard && ($page['cur_giftcard_value'] ?? null) instanceof Num ? $display->currency($page['cur_giftcard_value']) : null,
            'print_price_info' => ($page['print_price_info'] ?? true) !== false,
            'return_policy' => \Radiance\ReturnPolicy::for_shop(),
            'payment_message' => AppConfig::get('payment_message'),
            'invoice_default_comments' => AppConfig::get('invoice_default_comments'),
            'quote_default_comments' => AppConfig::get('quote_default_comments'),
            'include_hsn' => AppConfig::get('include_hsn') === '1',
            'show_taxes' => AppConfig::enabled('receipt_show_taxes'),
            'show_total_discount' => AppConfig::enabled('receipt_show_total_discount'),
            'show_tax_ind' => AppConfig::enabled('receipt_show_tax_ind'),
            'show_description' => AppConfig::enabled('receipt_show_description'),
            'show_serialnumber' => AppConfig::enabled('receipt_show_serialnumber'),
            'barcode' => Code128::svg($number, max(30, min(120, (int) AppConfig::get('barcode_height', '50')))),
            'template' => $template,
            'units' => Sales_print::units($page['lines']),
            'vat_exempt' => $vat_exempt,
            'buyer' => $buyer,
            'special' => $special,
            // #350: a return names the receipt it returns and why ("Return for POS 40658", the reason)
            'return_mark' => \Radiance\Pos\Returns::mark($this->db, $sale_id),
            'bir' => $template === 'receipt_bir' ? Sales_print::bir($this->store, $shop, $sale_id, $page, $vat_exempt) : null,
            'bir_settings' => $bir_settings,
            // the default receipt's VAT breakdown (C1, #404): a VAT shop (Settings > Buwis) that shows taxes; null prints
            // each tax as before
            'vat_breakdown' => $template === 'receipt_default' && AppConfig::enabled('receipt_show_taxes') && AppConfig::get('bir_vat_status') !== 'non_vat'
                ? Sales_print::vat_breakdown(Sales_print::bir($this->store, $shop, $sale_id, $page, $vat_exempt), $display) : null,
            // a reprint of a machine's invoice says so, with when (RR 7-2024 Sec. 6(B)(20)): Sales::receipt sets it
            'machine' => $machine !== null ? $machine + ['reprint' => null] : null,
            'can_takings' => Grants::has($this->db, $this->person_id, 'reports_sales'),
            'can_send' => $email !== '' && Sales_mail::from_settings()->configured(),
        ];
    }

    /**
     * One email for every kind (owner, 2026-10-25: "make it more beaiutiful", "so as the invoice", #79):
     * [to, subject, html] of a saved sale, or null when there is no such sale.
     * $fresh: the sale just completed (Sales::fresh_receipt), else it is read back. $sample: a made-up customer in place
     * of the sale's own (tools/shop-views.php: the admin sees a shop's email, never its customers):
     * ['name' => ..., 'first' => ..., 'email' => ..., 'as_document' => bool]; as_document: a sale shown as the quote or
     * work order the shop has not made yet (#76), so it keeps no payments, as neither does (Register::complete)
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function email(int $sale_id, string $type, ?array $fresh = null, ?array $sample = null): ?array
    {
        $sale = $sale_id > 0 ? ($this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null) : null;
        if ($sale === null) {
            return null;
        }
        $page = $fresh !== null ? $fresh['page'] : $this->register->receipt($sale_id);
        $data = $this->data($page, $sale, $fresh !== null ? $fresh['time'] : (string) $sale['sale_time'], $fresh !== null ? $this->person_id : (int) $sale['employee_id']);
        $kind = $type === 'invoice' && AppConfig::get('invoice_type') === 'tax_invoice' ? 'tax_invoice' : $type;
        $first = (string) ($this->store->rows('people', ['person_id' => (int) ($sale['customer_id'] ?? 0)])[0]['first_name'] ?? '');
        if ($sample !== null) {
            $first = (string) $sample['first'];
            $data['customer'] = (string) $sample['name'];
            $data['customer_info'] = (string) $sample['name'];
            $data['customer_email'] = (string) $sample['email'];
            if (!empty($sample['as_document'])) {
                $data['payments'] = [];
                $data['giftcard_balance'] = null;
            }
        }
        $total = (string) ($data['page']['display']['total'] ?? '');
        if ($type === 'receipt') {
            $subject = Lang::line('rpos_sales_email_receipt_subject', (string) $data['company'], (string) $data['number'], $total);
            $intro = $first !== '' ? Lang::line('rpos_sales_email_receipt_hello', $first) : Lang::line('rpos_sales_email_receipt_thanks');
        } else {
            $title = Lang::line($kind === 'tax_invoice' ? 'sales_tax_invoice' : 'sales_' . $type);
            $number = (string) ($data[$type . '_number'] ?? '') ?: (string) $data['number'];
            $subject = Lang::line('rpos_sales_email_document_subject', $title, $number, (string) $data['company'], $total);
            // the shop's own message, unless it is still the stock one (it speaks of an attachment there is none of)
            $message = (string) AppConfig::get('invoice_email_message');
            $intro = Sales_mail::is_default_message($message)
                ? Lang::line('rpos_sales_email_document_hello', $first !== '' ? $first : (string) ($data['customer'] ?? ''), mb_strtolower($title), (string) $data['company'])
                : Sales_mail::invoice_text($message, $data['invoice_number'], $sale_id, (string) ($data['customer'] ?? ''));
        }

        return [(string) $data['customer_email'], $subject, self::render_email(['r' => $data + ['kind' => $kind], 'kind' => $kind, 'intro' => trim($intro)])];
    }

    /** views/email_message.php with its data, as HTML */
    public static function render_email(array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/email_message.php';

        return (string) ob_get_clean();
    }
}

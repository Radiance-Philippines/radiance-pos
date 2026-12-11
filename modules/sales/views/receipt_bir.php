<?php
/*
 * The BIR receipt (C-011): VAT Reg. TIN (NON-VAT Reg. TIN for a shop set as
 * non-VAT in Settings > Buwis), MIN and SN under the address, each item on its own row then price / qty / amount,
 * "TOTAL: n Items" (n = the quantities), "Less: Withholding Tax" (RR 6-2026; the buyer's Withholding Tax payment, 0.00
 * without one) and the amount due after it, each other payment as "<type> Payment", CHANGE, then the VAT block worked
 * out from the sale's own tax rows (Sales_print::bir, DECISIONS Q5) in RR 7-2024's words, "INVOICE #POS 123", the
 * customer blanks, the POS provider's accreditation (Settings > Buwis) and the barcode. Owner, 2026-10-25 ("do all
 * that"; #84): an invoice, not an "official receipt", since the EOPT Act (RR 7-2024), and no five-year line since
 * RR 6-2022. The words the default receipt shares follow the language; the BIR wording stays English (DECISIONS Q21).
 */
$p = $r['page'];
$d = $r['display'];
$b = $r['bir'];
$s = $r['bir_settings'];
$money = static fn ($n): string => rpos_e($d->currency($n));
?>
<div id="receipt_wrapper" class="rpos-receipt-bir" style="font-size:<?php echo (int) $r['font_size']; ?>px">
    <?php require __DIR__ . '/void_mark.php'; /* a voided sale printed again says VOID, on the paper (#97) */ ?>
    <div id="receipt_header">
        <?php if ($r['logo'] !== '') : ?>
            <div id="company_name"><img id="image" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($r['logo']))); ?>" alt="company_logo" /></div>
        <?php endif; ?>
        <?php if ($r['show_company']) : ?>
            <div id="company_name"><?php echo rpos_e($r['company']); ?></div>
        <?php endif; ?>
        <div id="company_address"><?php echo nl2br(rpos_e($r['address'])); ?></div>
        <div id="vat_reg_tin"><?php echo ($s['bir_vat_status'] ?? '') === 'non_vat' ? 'NON-VAT Reg. TIN' : 'VAT Reg. TIN'; ?>: <?php echo nl2br(rpos_e($s['business_tin'])); ?></div>
        <div id="min">MIN: <?php echo nl2br(rpos_e($s['business_min'])); ?></div>
        <div id="sn">SN: <?php echo nl2br(rpos_e($s['business_sn'])); ?></div>
        &nbsp;
    </div>

    <div id="receipt_general_info">
        <?php if ($r['customer'] !== null) : ?>
            <div id="customer"><?php echo rpos_e(\Radiance\Lang::line('customers_customer') . ': ' . $r['customer']); ?></div>
        <?php endif; ?>
        <div id="employee"><?php echo rpos_t('rpos_sales_receipt_cashier'); ?>: <?php echo rpos_e($r['employee']); ?></div>
        <div id="sale_id"><?php echo rpos_e($r['number']); ?></div>
        <?php if (!empty($r['invoice_number'])) : ?>
            <div id="invoice_number"><?php echo rpos_e(\Radiance\Lang::line('sales_invoice_number') . ': ' . $r['invoice_number']); ?></div>
        <?php endif; ?>
        <?php // the BIR machine's own number (#86; its MIN, SN and PTU above and below are the machine's), and REPRINT on a reprint ?>
        <?php if (($r['machine'] ?? null) !== null) : ?>
            <div id="machine_invoice"><?php echo rpos_e($r['machine']['text']); ?></div>
            <?php if ($r['machine']['reprint'] !== null) : ?>
                <div id="machine_reprint">REPRINT <?php echo rpos_e($r['machine']['reprint']); ?></div>
            <?php endif; ?>
        <?php endif; ?>
        <?php require __DIR__ . '/return_mark.php'; /* a return names the receipt it returns and why (#350) */ ?>
    </div>

    <table id="receipt_items">
        <tr style="border-top: 2px dashed #000000; border-bottom: 2px dashed #000000;">
            <th style="width:40%;"><?php echo rpos_t('rpos_sales_receipt_item'); ?></th>
            <th style="width:20%;"><?php echo rpos_t('sales_price'); ?></th>
            <th style="width:20%;"><?php echo rpos_t('sales_quantity'); ?></th>
            <th style="width:20%;" class="total-value"><?php echo rpos_t('rpos_sales_receipt_amount'); ?></th>
            <?php if ($r['show_tax_ind']) : ?>
                <th style="width:20%;"></th>
            <?php endif; ?>
        </tr>
        <?php foreach ($r['lines'] as $item) : ?>
            <?php if ((int) $item['print_option'] !== \Radiance\Pos\Line::PRINT_YES) {
                continue;
            } ?>
            <tr class="rpos-receipt-line">
                <td colspan="5"><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
            </tr>
            <tr>
                <td></td>
                <td><?php echo rpos_e($item['shown']['price']); ?></td>
                <td><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td class="total-value"><?php echo rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']); ?></td>
                <?php if ($r['show_tax_ind']) : ?>
                    <td><?php echo rpos_e((string) ($item['taxed_flag'] ?? '')); ?></td>
                <?php endif; ?>
            </tr>
            <tr>
                <?php if ($r['show_description']) : ?>
                    <td colspan="2"><?php echo rpos_e((string) $item['description']); ?></td>
                <?php endif; ?>
                <?php if ($r['show_serialnumber']) : ?>
                    <td><?php echo rpos_e((string) $item['serialnumber']); ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>

        <?php if ($r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_sub_total'); ?></td>
                <td style="text-align:right;"><?php echo rpos_e($p['display']['prediscount_subtotal'] ?? ''); ?></td>
            </tr>
            <tr>
                <td colspan="3" class="total-value"><?php echo rpos_t('sales_customer_discount'); ?></td>
                <td class="total-value"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ($r['show_taxes']) : ?>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr>
                    <td colspan="3" class="total-value"><?php echo rpos_e($tax['label']); ?>:</td>
                    <td class="total-value"><?php echo rpos_e($tax['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>

        <tr>
        </tr>

        <tr>
            <td style="font-weight: bold;text-align:left;border-top: 2px dashed black;"><?php echo rpos_t('rpos_sales_receipt_total'); ?></td>
            <td style="font-weight: bold;text-align:left;border-top: 2px dashed black;"><?php echo rpos_sales_t('rpos_sales_receipt_items', $r['units']); ?></td>
            <td colspan="2" style="font-weight: bold;text-align:right;border-top: 2px dashed black;" id="rpos-receipt-total"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
        </tr>
        <tr>
            <td colspan="3" style="text-align:left;">Less: Withholding Tax</td>
            <td class="total-value" id="rpos-bir-withholding"><?php echo $money($r['withholding']); ?></td>
        </tr>
        <?php if ($r['withholding']->gt(0) && ($p['total'] ?? null) instanceof \Radiance\Pos\Num) : ?>
            <tr>
                <td colspan="3" style="font-weight: bold;text-align:left;">Total Amount Due</td>
                <td class="total-value" style="font-weight: bold;" id="rpos-bir-amount-due"><?php echo $money($p['total']->sub($r['withholding'])); ?></td>
            </tr>
        <?php endif; ?>

        <?php foreach ($r['payments'] as $payment) : ?>
            <?php if ($payment['withholding']) {
                continue;
            } ?>
            <tr class="rpos-receipt-payment">
                <td colspan="3" style="text-align:left;"><?php echo rpos_sales_t('rpos_sales_receipt_payment', $payment['type']); ?></td>
                <td class="total-value"><?php echo rpos_e($payment['paid']); ?></td>
            </tr>
        <?php endforeach; ?>

        <?php if ($r['giftcard_balance'] !== null) : ?>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                <td class="total-value"><?php echo rpos_e($r['giftcard_balance']); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <td colspan="3" style="font-weight: bold;text-align:left;border-top: 2px dashed black;"><?php echo rpos_t('rpos_sales_receipt_change'); ?></td>
            <td class="total-value" style="font-weight: bold;text-align:right;border-top: 2px dashed black;" id="rpos-receipt-change"><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></td>
        </tr>
    </table>
    <?php if (($r['special'] ?? null) !== null) : ?>
        <?php // the lines marked [SC] are the ones the special discount and its VAT exemption were on (#99) ?>
        <p id="rpos-receipt-special" class="rpos-receipt-special" style="font-size:90%;"><?php echo rpos_sales_t('rpos_sales_receipt_special_note', $r['special']['code']); ?></p>
    <?php endif; ?>
    <table role="presentation" id="receipt_vats" style="width:70%;">
        <?php foreach ([
            ['VATable Sales', $b['vat_sales'], 'rpos-bir-vat-sales'],
            ['VAT-Exempt Sales', $b['non_vat'], 'rpos-bir-non-vat'],
            ['Zero-Rated Sales', $b['zero_rated'], 'rpos-bir-zero-rated'],
            ['Total Sales', $b['total_sales'], 'rpos-bir-total-sales'],
            ['VAT Amount (12%)', $b['vat'], 'rpos-bir-vat'],
            ['Total Amount', $b['total'], 'rpos-bir-total'],
            ['Total Discount', $b['discount'], 'rpos-bir-discount'],
            ['VAT Exemption', $b['vat_exemption'], 'rpos-bir-vat-exemption'],
        ] as [$label, $amount, $id]) : ?>
            <tr>
                <td style="width:35%;"><?php echo $label; ?></td>
                <td style="width:10%;">:</td>
                <td style="width:15%;text-align:right;" id="<?php echo $id; ?>"><?php echo $money($amount); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    &nbsp;
    <div style="font-weight:bold;text-align:center;">INVOICE #<?php echo rpos_e($r['number']); ?> - <?php echo rpos_e($r['time']); ?></div>
    &nbsp;
    <div style="text-align:center;" id="rpos-bir-invoice-line">THIS SERVES AS YOUR INVOICE</div>
    &nbsp;
    <div style="text-align:center;">for concerns and inquiries reach us at <?php echo rpos_e($r['phone']); ?></div>
    &nbsp;
    <div style="text-align:center;">THANK YOU FOR CHOOSING US, PLEASE COME AGAIN!</div>

    <?php
    // the buyer's blanks; a special-discount sale's own buyer fills its name, TIN and ID, named for its code (#85)
    $buyer = $r['buyer'] ?? null;
    $blanks = $buyer === null
        ? [['Customer', ''], ['Address', ''], ['TIN', ''], ['SC ID No', ''], ['Signature', '']]
        : [['Customer', (string) $buyer['name']], ['Address', ''], ['TIN', (string) $buyer['tin']], [rtrim((string) $buyer['id_label'], '.'), (string) $buyer['id_number']], ['Signature', '']];
    ?>
    <table role="presentation" style="width:100%;" class="rpos-bir-blanks">
        <?php foreach ($blanks as [$blank, $filled]) : ?>
            <tr>
                <td style="width:10%;"><?php echo $blank; ?>: </td>
                <td style="width:90%;border-bottom: 1px solid black;"><?php echo rpos_e($filled); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    &nbsp;
    <div style="text-align:center;">POS System Provider:</div>
    <div style="text-align:center;"><?php echo nl2br(rpos_e($s['provider_name'])); ?></div>
    <div style="text-align:center;"><?php echo nl2br(rpos_e($s['provider_address'])); ?></div>
    <div style="text-align:center;">TIN <?php echo nl2br(rpos_e($s['provider_tin'])); ?></div>
    <div style="text-align:center;">BIR Accreditation <?php echo nl2br(rpos_e($s['provider_accreditation'])); ?></div>
    <div style="text-align:center;">Issued: <?php echo nl2br(rpos_e($s['provider_issue_date'])); ?> - Until: <?php echo nl2br(rpos_e($s['provider_expire_date'])); ?></div>
    <div style="text-align:center;">PTU No. <?php echo nl2br(rpos_e($s['provider_ptu_no'])); ?></div>
    &nbsp;

    <div id="barcode"><?php echo $r['barcode']; ?><br></div>
</div>

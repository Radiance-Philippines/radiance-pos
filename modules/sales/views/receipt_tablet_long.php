<?php
/*
 * "Tablet (Long)" receipt (C-013): the default receipt's header, the
 * sale number, invoice number and employee, Item / Price / Qty / Total with "price X" and the quantity, the discount
 * row, per tax group "VATable sales" (pre-discount subtotal - tax), the tax and the subtotal, "TOTAL:
 * n Items", each payment, CHANGE, the return policy, the barcode. Its English words follow the
 * language (DECISIONS Q21).
 */
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
?>
<div id="receipt_wrapper" class="rpos-receipt-tablet" style="font-size:<?php echo (int) $r['font_size']; ?>px">
    <?php require __DIR__ . '/void_mark.php'; /* a voided sale printed again says VOID, on the paper (#97) */ ?>
    <div id="receipt_header">
        <?php if ($r['show_company']) : ?>
            <div id="company_name"><?php echo rpos_e($r['company']); ?></div>
        <?php endif; ?>
        <div id="company_address"><?php echo nl2br(rpos_e($r['address'])); ?></div>
        <div id="company_phone"><?php echo rpos_e($r['phone']); ?></div>
        <div id="sale_receipt"><?php echo rpos_t('sales_receipt'); ?></div>
        <div id="sale_time"><?php echo rpos_e($r['time']); ?></div>
    </div>

    <div>&nbsp;</div>

    <div id="receipt_general_info">
        <?php if ($r['customer'] !== null) : ?>
            <div id="customer"><?php echo rpos_e(\Radiance\Lang::line('customers_customer') . ': ' . $r['customer']); ?></div>
        <?php endif; ?>
        <?php if (!empty($r['buyer'])) : ?>
            <?php // the special-discount buyer's ID, BIR's wording (#85) ?>
            <div id="rpos-receipt-buyer-id"><?php echo rpos_e($r['buyer']['id_label'] . ': ' . $r['buyer']['id_number']); ?></div>
        <?php endif; ?>
        <div id="sale_id"><?php echo rpos_e(\Radiance\Lang::line('sales_id') . ': ' . $r['number']); ?></div>
        <?php if (!empty($r['invoice_number'])) : ?>
            <div id="invoice_number"><?php echo rpos_e(\Radiance\Lang::line('sales_invoice_number') . ': ' . $r['invoice_number']); ?></div>
        <?php endif; ?>
        <?php if (($r['machine'] ?? null) !== null) : ?>
            <div id="machine_invoice"><?php echo rpos_e($r['machine']['text']); ?></div>
        <?php endif; ?>
        <?php require __DIR__ . '/return_mark.php'; /* a return names the receipt it returns and why (#350) */ ?>
        <div id="employee"><?php echo rpos_e(\Radiance\Lang::line('employees_employee') . ': ' . $r['employee']); ?></div>
    </div>

    <table id="receipt_items">
        <tr style="border-top: 2px dashed #000000; border-bottom: 2px dashed #000000;">
            <th><?php echo rpos_t('rpos_sales_receipt_item'); ?></th>
            <th><?php echo rpos_t('sales_price'); ?></th>
            <th style="width:10%;"><?php echo rpos_t('rpos_sales_receipt_qty'); ?></th>
            <th style="width:30%;" class="total-value"><?php echo rpos_t('sales_total'); ?></th>
        </tr>
        <?php foreach ($r['lines'] as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr class="rpos-receipt-line">
                <td colspan="5"><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
            </tr>
            <tr>
                <td>&nbsp;</td>
                <td><?php echo rpos_e($item['shown']['price']); ?> X </td>
                <td><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td class="total-value">
                    <?php echo rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']); ?>
                    <?php if ($r['show_tax_ind']) : ?>
                        <?php echo rpos_e((string) ($item['taxed_flag'] ?? '')); ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($item['discount']->gt(0)) : ?>
                <tr>
                    <?php if ((int) $item['discount_type'] === Line::FIXED) : ?>
                        <td colspan="3" class="discount"><?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                    <?php else : ?>
                        <td colspan="3" class="discount" style="text-align:right;"><?php echo rpos_e($d->decimals($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount_included')); ?></td>
                    <?php endif; ?>
                    <td class="total-value"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td colspan="5">&nbsp;</td>
            </tr>
        <?php endforeach; ?>

        <?php $rpos_span = 3; require __DIR__ . '/receipt_special.php'; ?>
        <?php if ($r['show_taxes']) : ?>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr style="text-align:right;border-top:2px dashed #000000;">
                    <td colspan="3"><?php echo rpos_t('rpos_sales_receipt_vatable'); ?>:</td>
                    <td><?php echo rpos_e($tax['vatable']); ?></td>
                </tr>
                <tr>
                    <td colspan="3" class="total-value"><?php echo rpos_e($tax['label']); ?>:</td>
                    <td class="total-value"><?php echo rpos_e($tax['amount']); ?></td>
                </tr>
                <tr>
                    <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_sub_total'); ?>:</td>
                    <td style="text-align:right;"><?php echo rpos_e($p['display']['prediscount_subtotal'] ?? ''); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td colspan="3" class="total-value"><?php echo rpos_t('sales_customer_discount'); ?>:</td>
                <td class="total-value"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <td colspan="5">&nbsp;</td>
        </tr>
        <tr>
            <td style="font-weight: bold;text-align:left;border-top: 2px dashed black;"><?php echo rpos_t('rpos_sales_receipt_total'); ?></td>
            <td style="font-weight: bold;text-align:left;border-top: 2px dashed black;"><?php echo rpos_sales_t('rpos_sales_receipt_items', $r['units']); ?></td>
            <td colspan="2" style="font-weight: bold;text-align:right;border-top: 2px dashed black;" id="rpos-receipt-total"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
        </tr>

        <?php foreach ($r['payments'] as $payment) : ?>
            <tr class="rpos-receipt-payment">
                <td colspan="3" style="text-align:left;"><?php echo ($payment['withholding'] ? rpos_e($payment['type']) : rpos_sales_t('rpos_sales_receipt_payment', $payment['type'])); ?></td>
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

    <div>&nbsp;</div>
    <div id="sale_return_policy"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>

    <div id="barcode"><?php echo $r['barcode']; ?><br></div>
</div>

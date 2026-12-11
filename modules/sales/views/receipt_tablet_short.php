<?php
/*
 * "Tablet (Short) - Lenovo M9" receipt (C-013): the shop centred in a
 * table, the sale number and employee, one bold row per item then "price X qty total", the discount on its own row,
 * dashed rules, per tax group "VATable sales: <pre-discount subtotal - tax>", the tax and
 * the subtotal, "TOTAL: (n Items)", each payment, CHANGE, the return policy in bold, the barcode. Its English
 * words follow the language (DECISIONS Q21).
 */
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
$rule = '<tr><td style="font-weight: bold;text-align:center;">-------------------------------</td></tr>';
?>
<div id="receipt_wrapper" class="rpos-receipt-tablet" style="font-size:<?php echo (int) $r['font_size']; ?>px">
    <?php require __DIR__ . '/void_mark.php'; /* a voided sale printed again says VOID, on the paper (#97) */ ?>
    <div id="receipt_header">
        <table role="presentation" style="margin-left: auto; margin-right: auto;">
            <?php if ($r['show_company']) : ?>
                <?php foreach ([rpos_e($r['company']), nl2br(rpos_e($r['address'])), nl2br(rpos_e($r['phone'])), rpos_t('sales_receipt'), rpos_e($r['time'])] as $head) : ?>
                    <tr>
                        <td>&nbsp;</td>
                        <td style="font-weight: bold;text-align:center;"><?php echo $head; ?></td>
                        <td>&nbsp;</td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </table>
    </div>

    <table role="presentation">
        <?php if ($r['customer'] !== null) : ?>
            <tr>
                <td id="customer"><?php echo rpos_t('customers_customer'); ?>:</td>
                <td style="font-weight: bold;text-align:center;"><?php echo rpos_e($r['customer']); ?></td>
            </tr>
        <?php endif; ?>
        <?php if (!empty($r['buyer'])) : ?>
            <?php // the special-discount buyer's ID, BIR's wording (#85) ?>
            <tr style="text-align:left;">
                <td id="rpos-receipt-buyer-id" style="font-weight: bold;"><?php echo rpos_e($r['buyer']['id_label']); ?>:</td>
                <td><?php echo rpos_e($r['buyer']['id_number']); ?></td>
            </tr>
        <?php endif; ?>
        <tr style="text-align:left;">
            <td id="sale_id" style="font-weight: bold;"><?php echo rpos_t('sales_id'); ?>:</td>
            <td><?php echo rpos_e($r['number']); ?></td>
        </tr>
        <?php if (($r['machine'] ?? null) !== null) : ?>
            <tr style="text-align:left;">
                <td style="font-weight: bold;"><?php echo rpos_e($r['machine']['label']); ?></td>
                <td id="machine_invoice"><?php echo rpos_e($r['machine']['value']); ?></td>
            </tr>
        <?php endif; ?>
        <tr style="text-align:left;">
            <td id="employee" style="font-weight: bold;"><?php echo rpos_t('employees_employee'); ?>:</td>
            <td><?php echo rpos_e($r['employee']); ?></td>
        </tr>
    </table>
    <?php require __DIR__ . '/return_mark.php'; /* a return names the receipt it returns and why (#350) */ ?>

    <div>&nbsp;</div>

    <table id="receipt_items">
        <?php echo $rule; ?>
        <tr>
            <th style="text-align:center;"><?php echo rpos_e(\Radiance\Lang::line('rpos_sales_receipt_item') . ' ' . \Radiance\Lang::line('sales_price') . ' X ' . \Radiance\Lang::line('rpos_sales_receipt_qty') . ' ' . \Radiance\Lang::line('sales_total')); ?></th>
            <th colspan="2" style="width:30%;">&nbsp;</th>
        </tr>
        <?php echo $rule; ?>
        <?php foreach ($r['lines'] as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr style="font-weight: bold;" class="rpos-receipt-line">
                <td><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
            </tr>
            <tr>
                <td class="total-value">
                    <?php echo rpos_e($item['shown']['price']); ?> X <?php echo rpos_e($item['shown']['quantity']); ?>
                    <b>
                        <?php echo rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']); ?>
                        <?php if ($r['show_tax_ind']) : ?>
                            <?php echo rpos_e((string) ($item['taxed_flag'] ?? '')); ?>
                        <?php endif; ?>
                    </b>
                </td>
            </tr>
            <?php if ($item['discount']->gt(0)) : ?>
                <tr>
                    <?php if ((int) $item['discount_type'] === Line::FIXED) : ?>
                        <td class="discount"><?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                    <?php else : ?>
                        <td class="discount" style="text-align:right;"><?php echo rpos_e($d->decimals($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount_included')); ?></td>
                    <?php endif; ?>
                    <td class="total-value"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td>&nbsp;</td>
            </tr>
        <?php endforeach; ?>

        <?php $rpos_stack = true; require __DIR__ . '/receipt_special.php'; ?>
        <?php if ($r['show_taxes']) : ?>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <?php echo $rule; ?>
                <tr style="font-weight: bold;text-align:left;">
                    <td><?php echo rpos_t('rpos_sales_receipt_vatable'); ?>: <?php echo rpos_e($tax['vatable']); ?></td>
                </tr>
                <tr>
                    <td style="font-weight: bold;text-align:left;"><?php echo rpos_e($tax['label']); ?>: <?php echo rpos_e($tax['amount']); ?></td>
                </tr>
                <tr>
                    <td style="font-weight: bold;text-align:left;"><?php echo rpos_t('sales_sub_total'); ?>: <?php echo rpos_e($p['display']['prediscount_subtotal'] ?? ''); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td class="total-value"><?php echo rpos_t('sales_customer_discount'); ?>: <?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
        <?php echo $rule; ?>
        <tr>
            <td style="font-weight: bold;text-align:left;" id="rpos-receipt-total"><?php echo rpos_t('rpos_sales_receipt_total'); ?> &nbsp; (<?php echo rpos_sales_t('rpos_sales_receipt_items', $r['units']); ?>) &nbsp; <?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
        </tr>

        <?php foreach ($r['payments'] as $payment) : ?>
            <tr class="rpos-receipt-payment">
                <td style="font-weight: bold;text-align:left;"><?php echo ($payment['withholding'] ? rpos_e($payment['type']) : rpos_sales_t('rpos_sales_receipt_payment', $payment['type'])); ?>: &nbsp; <?php echo rpos_e($payment['paid']); ?></td>
            </tr>
        <?php endforeach; ?>

        <?php if ($r['giftcard_balance'] !== null) : ?>
            <tr>
                <td style="text-align:right;"><?php echo rpos_t('sales_giftcard_balance'); ?>: &nbsp; <?php echo rpos_e($r['giftcard_balance']); ?></td>
            </tr>
        <?php endif; ?>
        <?php echo $rule; ?>
        <tr style="font-weight: bold;text-align:left;">
            <td id="rpos-receipt-change"><?php echo rpos_t('rpos_sales_receipt_change'); ?>: &nbsp;&nbsp;&nbsp; <?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></td>
        </tr>
        <?php echo $rule; ?>
    </table>

    <div id="sale_return_policy">
        <b><?php echo nl2br(rpos_e($r['return_policy'])); ?></b>
    </div>

    <div id="barcode"><?php echo $r['barcode']; ?><br></div>
</div>

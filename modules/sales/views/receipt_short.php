<?php
/*
 * The short receipt: description / qty / total
 * per line, the subtotal and taxes, each payment, then the change (or what is still due). Every line of the sale
 * is listed, as the cart gives it. The sale number is "POS 123" (DECISIONS Q4).
 */
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
$change = $p['amount_change'] ?? null;
?>
<div id="receipt_wrapper" style="font-size:<?php echo (int) $r['font_size']; ?>px">
    <?php require __DIR__ . '/void_mark.php'; /* a voided sale printed again says VOID, on the paper (#97) */ ?>
    <div id="receipt_header">
        <?php if ($r['logo'] !== '') : ?>
            <div id="company_name"><img id="image" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($r['logo']))); ?>" alt="company_logo" /></div>
        <?php endif; ?>
        <?php if ($r['show_company']) : ?>
            <div id="company_name"><?php echo rpos_e($r['company']); ?></div>
        <?php endif; ?>
        <div id="company_address"><?php echo nl2br(rpos_e($r['address'])); ?></div>
        <div id="company_phone"><?php echo rpos_e($r['phone']); ?></div>
        <div id="sale_receipt"><?php echo rpos_e($r['title']); ?></div>
        <div id="sale_time"><?php echo rpos_e($r['time']); ?></div>
    </div>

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
        <tr>
            <th style="width:50%;"><?php echo rpos_t('sales_description_abbrv'); ?></th>
            <th style="width:25%;"><?php echo rpos_t('sales_quantity'); ?></th>
            <th colspan="4" style="width:25%;" class="total-value"><?php echo rpos_t('sales_total'); ?></th>
        </tr>
        <?php foreach ($r['lines'] as $item) : ?>
            <tr>
                <td><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
                <td><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td class="total-value"><?php echo $r['print_price_info'] ? rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']) : ''; ?></td>
            </tr>
            <tr>
                <?php if ($r['show_description']) : ?>
                    <td colspan="2"><?php echo rpos_e((string) $item['description']); ?></td>
                <?php endif; ?>
                <?php if ($r['show_serialnumber']) : ?>
                    <td><?php echo rpos_e((string) $item['serialnumber']); ?></td>
                <?php endif; ?>
            </tr>
            <?php if ($item['discount']->gt(0) && $r['print_price_info']) : ?>
                <tr>
                    <?php if ((int) $item['discount_type'] === Line::FIXED) : ?>
                        <td colspan="2" class="discount"><?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                    <?php else : ?>
                        <td colspan="2" class="discount"><?php echo rpos_e($d->decimals($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount_included')); ?></td>
                    <?php endif; ?>
                    <td class="total-value"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if ($r['print_price_info']) : ?>
            <?php $rpos_span = 2; require __DIR__ . '/receipt_special.php'; ?>
            <?php $has_discount = isset($p['discount']) && $p['discount']->gt(0); ?>
            <?php if ($r['show_total_discount'] && $has_discount) : ?>
                <tr>
                    <td colspan="2" style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_t('sales_sub_total'); ?></td>
                    <td style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_e($p['display']['subtotal'] ?? ''); ?></td>
                </tr>
                <tr>
                    <td colspan="2" class="total-value"><?php echo rpos_t('sales_discount'); ?>:</td>
                    <td class="total-value"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
                </tr>
            <?php endif; ?>
            <?php if ($r['show_taxes']) : ?>
                <tr>
                    <td colspan="2" style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_t('sales_sub_total'); ?></td>
                    <td style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_e($p['display']['subtotal'] ?? ''); ?></td>
                </tr>
                <?php if (!empty($p['vat_exempt'])) : ?>
                    <tr><td colspan="3" class="total-value"><?php echo rpos_t('rpos_sales_vat_exempt'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($r['taxes'] as $tax) : ?>
                    <tr>
                        <td colspan="2" class="total-value"><?php echo rpos_e($tax['label']); ?>:</td>
                        <td class="total-value"><?php echo rpos_e($tax['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php $border = !$r['show_taxes'] && !($r['show_total_discount'] && $has_discount); ?>
            <tr>
                <td colspan="2" style="text-align:right;<?php echo $border ? 'border-top: 2px solid black;' : ''; ?>"><?php echo rpos_t('sales_total'); ?></td>
                <td style="text-align:right;<?php echo $border ? 'border-top: 2px solid black;' : ''; ?>"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
            </tr>
            <?php foreach ($r['payments'] as $payment) : ?>
                <tr>
                    <td colspan="2" style="text-align:right;"><?php echo rpos_e($payment['type']); ?> </td>
                    <td class="total-value"><?php echo rpos_e($payment['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($r['giftcard_balance'] !== null) : ?>
                <tr>
                    <td colspan="2" style="text-align:right;"><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                    <td class="total-value"><?php echo rpos_e($r['giftcard_balance']); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td colspan="2" style="text-align:right;"> <?php echo rpos_t($change !== null && $change->sign() >= 0 ? 'sales_change_due' : 'sales_amount_due'); ?> </td>
                <td class="total-value"><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
    </table>

    <div id="sale_return_policy"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>

    <div id="barcode"><?php echo $r['barcode']; ?><br><?php echo rpos_e($r['number']); ?></div>
</div>

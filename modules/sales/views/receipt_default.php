<?php
/*
 * Radiance's default receipt (AV336IV10 - R1, C-008/C-009): Cashier and
 * "POS 123" at the top (with the special-discount buyer's ID under the customer), each item on its own row then
 * price / qty / amount, the discount code on a percent discount,
 * "TOTAL: n Items" (lines, not units), each payment negative, always CHANGE, the barcode of "POS 123". A sale whose
 * special discount did not cover every line marks the lines it did ("[SC]") and says what it was on (#99). Its English
 * words follow the language (DECISIONS Q21). Amounts are what the engine's page prints.
 */
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
$lines = $r['lines'];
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
        <?php if ($r['customer'] !== null) : ?>
            <div>&nbsp;</div>
        <?php endif; ?>
        <div id="employee"><?php echo rpos_t('rpos_sales_receipt_cashier'); ?>: <?php echo rpos_e($r['employee']); ?></div>
        <div id="sale_id"><?php echo rpos_e($r['number']); ?></div>
        <?php if (!empty($r['invoice_number'])) : ?>
            <div id="invoice_number"><?php echo rpos_e(\Radiance\Lang::line('sales_invoice_number') . ': ' . $r['invoice_number']); ?></div>
        <?php endif; ?>
        <?php if (($r['machine'] ?? null) !== null) : ?>
            <div id="machine_invoice"><?php echo rpos_e($r['machine']['text']); ?></div>
        <?php endif; ?>
        <?php require __DIR__ . '/return_mark.php'; /* a return names the receipt it returns and why (#350) */ ?>
        <?php if ($r['is_document'] && !empty($r['quote_number'])) : ?>
            <div id="quote_number"><?php echo rpos_e(\Radiance\Lang::line('sales_quote_number') . ': ' . $r['quote_number']); ?></div>
        <?php endif; ?>
        <?php if ($r['is_document'] && !empty($r['work_order_number'])) : ?>
            <div id="work_order_number"><?php echo rpos_e(\Radiance\Lang::line('sales_work_order_number') . ': ' . $r['work_order_number']); ?></div>
        <?php endif; ?>
    </div>

    <table id="receipt_items">
        <tr>
            <th style="width:40%;border-top: 2px solid black;border-bottom: 2px solid black;"><?php echo rpos_t('rpos_sales_receipt_item'); ?></th>
            <th style="width:20%;border-top: 2px solid black;border-bottom: 2px solid black;"><?php echo rpos_t('sales_price'); ?></th>
            <th style="width:20%;border-top: 2px solid black;border-bottom: 2px solid black;"><?php echo rpos_t('sales_quantity'); ?></th>
            <th style="width:20%;border-top: 2px solid black;border-bottom: 2px solid black;" class="total-value"><?php echo rpos_t('rpos_sales_receipt_amount'); ?></th>
            <?php if ($r['show_tax_ind']) : ?>
                <th style="width:20%;"></th>
            <?php endif; ?>
        </tr>
        <?php foreach ($lines as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr class="rpos-receipt-line">
                <td colspan="4"><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
            </tr>
            <tr>
                <td></td>
                <td><?php echo $r['print_price_info'] ? rpos_e($item['shown']['price']) : ''; ?></td>
                <td><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td class="total-value"><?php echo $r['print_price_info'] ? rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']) : ''; ?></td>
                <?php if ($r['show_tax_ind']) : ?>
                    <td><?php echo rpos_e((string) ($item['taxed_flag'] ?? '')); ?></td>
                <?php endif; ?>
            </tr>
            <?php if ($r['show_description']) : ?>
                <tr><td colspan="2"><?php echo rpos_e((string) $item['description']); ?></td></tr>
            <?php endif; ?>
            <?php if ($r['show_serialnumber']) : ?>
                <tr><td><?php echo rpos_e((string) $item['serialnumber']); ?></td></tr>
            <?php endif; ?>
            <?php if ($item['discount']->gt(0) && $r['print_price_info']) : ?>
                <tr>
                    <?php if ((int) $item['discount_type'] === Line::FIXED) : ?>
                        <td colspan="3" class="discount"><?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                    <?php else : ?>
                        <td colspan="2"></td>
                        <td class="discount" style="text-align:right;"><?php echo rpos_e(trim(Sales_print::discount_code($r, $item, (string) ($p['discount_code'] ?? '')) . ' ' . \Radiance\Lang::line('sales_discount'))); ?></td>
                    <?php endif; ?>
                    <td class="total-value"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>
        <?php if ($r['print_price_info']) {
            $rpos_span = 3;
            require __DIR__ . '/receipt_special.php';
        } ?>
        <?php if ($r['print_price_info'] && $r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_sub_total'); ?></td>
                <td style="text-align:right;"><?php echo rpos_e($p['display']['prediscount_subtotal'] ?? ''); ?></td>
            </tr>
            <tr>
                <td colspan="3" class="total-value"><?php echo rpos_t('sales_customer_discount'); ?>:</td>
                <td class="total-value"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>

        <?php if ($r['print_price_info'] && $r['show_taxes']) : ?>
            <?php if (!empty($p['vat_exempt'])) : ?>
                <tr><td colspan="4" class="total-value" id="rpos-receipt-vat-exempt"><?php echo rpos_t('rpos_sales_vat_exempt'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr>
                    <td colspan="3" class="total-value"><?php echo rpos_e($tax['label']); ?>:</td>
                    <td class="total-value"><?php echo rpos_e($tax['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>

        <tr>
        </tr>

        <?php if ($r['print_price_info']) : ?>
            <tr>
                <td style="text-align:left;border-top: 2px solid black;"><b><?php echo rpos_t('rpos_sales_receipt_total'); ?></b></td>
                <td colspan="2" style="text-align:left;border-top: 2px solid black;"><b><?php echo rpos_sales_t('rpos_sales_receipt_items', (string) count($lines)); ?></b></td>
                <td style="text-align:right;border-top: 2px solid black;" id="rpos-receipt-total"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
            </tr>
            <?php foreach ($r['payments'] as $payment) : ?>
                <tr class="rpos-receipt-payment">
                    <td><?php echo ($payment['withholding'] ? rpos_e($payment['type']) : rpos_sales_t('rpos_sales_receipt_payment', $payment['type'])); ?></td>
                    <td colspan="2"></td>
                    <td class="total-value"><?php echo rpos_e($payment['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($r['giftcard_balance'] !== null) : ?>
                <tr>
                    <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                    <td class="total-value"><?php echo rpos_e($r['giftcard_balance']); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td style="text-align:left;border-top: 2px solid black;"><b><?php echo rpos_t('rpos_sales_receipt_change'); ?></b></td>
                <td colspan="2" style="border-top: 2px solid black;"></td>
                <td class="total-value" style="border-top: 2px solid black;" id="rpos-receipt-change"><b><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></b></td>
            </tr>
        <?php endif; ?>
    </table>

    <div id="sale_return_policy"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>

    <div id="barcode"><?php echo $r['barcode']; ?><br></div>
</div>

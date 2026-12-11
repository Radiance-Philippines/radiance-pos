<?php
/*
 * Radiance's default receipt (AV336IV10 - R1, C-008/C-009; C1 since 2026-11-18, #404): Cashier and "POS 123" at the
 * top (with the special-discount buyer's ID under the customer), a rule, each item's name then "qty x price" and its
 * amount under it, the discount code on a percent discount, "TOTAL  n Items" (lines, not units) and the total on one
 * line, each payment as what was paid (CASH, positive), always CHANGE, then for a VAT shop that shows taxes the VAT
 * breakdown in BIR's words, and the barcode of "POS 123". A sale whose special discount did not cover every line marks
 * the lines it did ("[SC]") and says what it was on (#99). Its English words follow the language (DECISIONS Q21).
 * Amounts are what the engine's page prints. The same table prints on 58 mm paper (ts/rpos-escpos.ts): two columns,
 * three with the taxed mark, so every amount ends in the same place.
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

    <?php // owner, 2026-11-18 (#404): a blank line between the date and time and the cashier ?>
    <div class="rpos-receipt-gap">&nbsp;</div>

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

    <?php
    // C1 (owner, 2026-11-18, #404): no column titles; each item's name, then "qty x price" with its amount (and the
    // taxed mark) under it; "TOTAL  n Items" and the amount on one line; each payment as what was paid, upper case;
    // CHANGE; then, for a VAT shop that shows taxes, the VAT breakdown (Sales_receipt 'vat_breakdown'). Two columns,
    // three with the taxed mark, so every amount ends in the same place on screen and on paper.
    $rpos_cols = $r['show_tax_ind'] ? 3 : 2;
    $rpos_mark = static fn (): string => $r['show_tax_ind'] ? '<td></td>' : '';
    $rpos_rule = 'border-top: 2px solid black;';
    $rpos_vat = $r['print_price_info'] ? ($r['vat_breakdown'] ?? null) : null;
    $rpos_first = true; // the rule under the header sits on the first item's name
    ?>
    <table role="presentation" id="receipt_items" class="rpos-receipt-c1">
        <?php foreach ($lines as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr class="rpos-receipt-line">
                <td colspan="<?php echo $rpos_cols; ?>"<?php echo $rpos_first ? ' style="' . $rpos_rule . '"' : ''; ?>><?php echo rpos_e(ucfirst((string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
            </tr>
            <?php $rpos_first = false; ?>
            <tr class="rpos-receipt-qty">
                <td>&nbsp;&nbsp;<?php echo rpos_e($item['shown']['quantity'] . ($r['print_price_info'] ? ' x ' . $item['shown']['price'] : '')); ?></td>
                <td class="total-value"><?php echo $r['print_price_info'] ? rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']) : ''; ?></td>
                <?php if ($r['show_tax_ind']) : ?>
                    <td><?php echo rpos_e((string) ($item['taxed_flag'] ?? '')); ?></td>
                <?php endif; ?>
            </tr>
            <?php if ($r['show_description'] && trim((string) $item['description']) !== '') : ?>
                <tr><td colspan="<?php echo $rpos_cols; ?>">&nbsp;&nbsp;<?php echo rpos_e((string) $item['description']); ?></td></tr>
            <?php endif; ?>
            <?php if ($r['show_serialnumber'] && trim((string) $item['serialnumber']) !== '') : ?>
                <tr><td colspan="<?php echo $rpos_cols; ?>">&nbsp;&nbsp;<?php echo rpos_e((string) $item['serialnumber']); ?></td></tr>
            <?php endif; ?>
            <?php if ($item['discount']->gt(0) && $r['print_price_info']) : ?>
                <tr class="rpos-receipt-discount">
                    <?php if ((int) $item['discount_type'] === Line::FIXED) : ?>
                        <td>&nbsp;&nbsp;<?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                    <?php else : ?>
                        <td>&nbsp;&nbsp;<?php echo rpos_e(trim(Sales_print::discount_code($r, $item, (string) ($p['discount_code'] ?? '')) . ' ' . \Radiance\Lang::line('sales_discount'))); ?></td>
                    <?php endif; ?>
                    <td class="total-value"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                    <?php echo $rpos_mark(); ?>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($r['print_price_info']) {
            $rpos_span = 1;
            $rpos_note_only = $rpos_vat !== null; // its VAT-exempt sales and exemption are in the breakdown below
            $rpos_left = true;
            require __DIR__ . '/receipt_special.php';
        } ?>
        <?php if ($r['print_price_info'] && $r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td><?php echo rpos_t('sales_sub_total'); ?></td>
                <td class="total-value"><?php echo rpos_e($p['display']['prediscount_subtotal'] ?? ''); ?></td>
                <?php echo $rpos_mark(); ?>
            </tr>
            <tr>
                <td><?php echo rpos_t('sales_customer_discount'); ?></td>
                <td class="total-value"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
                <?php echo $rpos_mark(); ?>
            </tr>
        <?php endif; ?>

        <?php if ($r['print_price_info'] && $r['show_taxes'] && $rpos_vat === null) : ?>
            <?php // a non-VAT shop that shows taxes: each tax as before ?>
            <?php if (!empty($p['vat_exempt'])) : ?>
                <tr><td colspan="<?php echo $rpos_cols; ?>" class="total-value" id="rpos-receipt-vat-exempt"><?php echo rpos_t('rpos_sales_vat_exempt'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr>
                    <td><?php echo rpos_e($tax['label']); ?></td>
                    <td class="total-value"><?php echo rpos_e($tax['amount']); ?></td>
                    <?php echo $rpos_mark(); ?>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($r['print_price_info']) : ?>
            <tr id="rpos-receipt-total-row">
                <td style="<?php echo $rpos_rule; ?>"><b><?php echo rpos_e(rtrim(\Radiance\Lang::line('rpos_sales_receipt_total'), ': ')); ?>&nbsp; <?php echo rpos_sales_t('rpos_sales_receipt_items', (string) count($lines)); ?></b></td>
                <td class="total-value" style="<?php echo $rpos_rule; ?>" id="rpos-receipt-total"><b><?php echo rpos_e($p['display']['total'] ?? ''); ?></b></td>
                <?php if ($r['show_tax_ind']) : ?><td style="<?php echo $rpos_rule; ?>"></td><?php endif; ?>
            </tr>
            <?php foreach ($r['payments'] as $payment) : ?>
                <tr class="rpos-receipt-payment">
                    <td><?php echo rpos_e($payment['withholding'] ? $payment['type'] : mb_strtoupper($payment['type'])); ?></td>
                    <td class="total-value"><?php echo rpos_e($payment['paid']); ?></td>
                    <?php echo $rpos_mark(); ?>
                </tr>
            <?php endforeach; ?>
            <?php if ($r['giftcard_balance'] !== null) : ?>
                <tr>
                    <td><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                    <td class="total-value"><?php echo rpos_e($r['giftcard_balance']); ?></td>
                    <?php echo $rpos_mark(); ?>
                </tr>
            <?php endif; ?>
            <tr>
                <td><b><?php echo rpos_t('rpos_sales_receipt_change'); ?></b></td>
                <td class="total-value" id="rpos-receipt-change"><b><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></b></td>
                <?php echo $rpos_mark(); ?>
            </tr>
            <?php if ($rpos_vat !== null) : ?>
                <?php // the VAT breakdown, in BIR's words (English in both languages, DECISIONS Q21) ?>
                <?php foreach ($rpos_vat as $rpos_i => [$rpos_label, $rpos_amount, $rpos_id]) : ?>
                    <tr class="rpos-receipt-vat">
                        <td<?php echo $rpos_i === 0 ? ' style="' . $rpos_rule . '"' : ''; ?>><?php echo rpos_e($rpos_label); ?></td>
                        <td class="total-value" id="<?php echo $rpos_id; ?>"<?php echo $rpos_i === 0 ? ' style="' . $rpos_rule . '"' : ''; ?>><?php echo rpos_e($rpos_amount); ?></td>
                        <?php if ($r['show_tax_ind']) : ?><td<?php echo $rpos_i === 0 ? ' style="' . $rpos_rule . '"' : ''; ?>></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </table>

    <?php // owner, 2026-11-18 (#404): a blank line after the totals, and between the return policy and the barcode ?>
    <div class="rpos-receipt-gap">&nbsp;</div>
    <?php // #sale_return_policy stays even when empty (ReturnPolicyTest, #414 mode "none"): an empty div prints nothing ?>
    <div id="sale_return_policy"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>
    <?php if (trim((string) $r['return_policy']) !== '') : ?>
        <div class="rpos-receipt-gap">&nbsp;</div>
    <?php endif; ?>

    <div id="barcode"><?php echo $r['barcode']; ?><br></div>
</div>

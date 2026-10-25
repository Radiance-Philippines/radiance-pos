<?php
/*
 * The printed invoice / tax invoice / quote / work order (#page-wrap of RadOSPOS views/sales/invoice.php,
 * tax_invoice.php, quote.php, work_order.php), shared by the page and the email. $r: Sales::receipt_data() + kind.
 * An invoice line shows its typed description when the item allows one (RadOSPOS also added the item's attribute
 * values, which the register does not carry here). A work order prints prices only when "Include prices" was ticked.
 * An invoice always has the "Less: Withholding Tax" line under its total (RR 6-2026, 0.00 when the buyer withheld
 * nothing; #84); the Withholding Tax payment is that line, not one of the payments under it.
 */
use Radiance\Pos\Line;

$p = $r['page'];
$d = $r['display'];
$kind = $r['kind'];
$is_invoice = $kind === 'invoice' || $kind === 'tax_invoice';
$prices = $kind !== 'work_order' || $r['print_price_info'];
$discounted = $kind !== 'work_order' && isset($p['discount']) && $p['discount']->gt(0);
$hsn = $is_invoice && $r['include_hsn'];
$columns = 6 + ($hsn ? 1 : 0) + ($discounted ? 1 : 0);
$header = ['invoice' => 'sales_invoice', 'tax_invoice' => 'sales_tax_invoice', 'quote' => 'sales_quote', 'work_order' => 'sales_work_order'][$kind];
[$number_label, $number] = match ($kind) {
    'quote' => ['sales_quote_number', (string) ($r['quote_number'] ?? '')],
    'work_order' => ['sales_work_order_number', (string) ($r['work_order_number'] ?? '')],
    default => ['sales_invoice_number', (string) ($r['invoice_number'] ?? '')],
};
$blank = static fn (int $span, string $class = 'blank'): string => '<td colspan="' . $span . '" class="' . $class . '"> </td>';
$change = $r['amount_change'];
?>
<div id="page-wrap" class="rpos-document rpos-document-<?php echo rpos_e($kind); ?>">
    <div id="header"><?php echo rpos_t($header); ?></div>
    <div id="block1">
        <div id="customer-title">
            <?php if ($r['customer'] !== null) : ?>
                <div id="customer"><?php echo nl2br(rpos_e($r['customer_info'])); ?></div>
            <?php endif; ?>
            <?php if (!empty($r['buyer'])) : ?>
                <?php // the special-discount buyer's ID, BIR's wording (#85) ?>
                <div id="rpos-receipt-buyer-id"><?php echo rpos_e($r['buyer']['id_label'] . ': ' . $r['buyer']['id_number']); ?></div>
            <?php endif; ?>
        </div>

        <div id="logo">
            <?php if ($r['logo'] !== '') : ?>
                <img id="image" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($r['logo']))); ?>" alt="company_logo" />
            <?php endif; ?>
            <div>&nbsp;</div>
            <?php if ($r['show_company']) : ?>
                <div id="company_name"><?php echo rpos_e($r['company']); ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div id="block2">
        <div id="company-title"><?php echo nl2br(rpos_e($r['company_info'])); ?></div>
        <table id="meta">
            <tr>
                <td class="meta-head"><?php echo rpos_t($number_label); ?></td>
                <td id="rpos-document-number"><?php echo rpos_e($number); ?></td>
            </tr>
            <?php // the BIR machine's own number (#86) ?>
            <?php if (($r['machine'] ?? null) !== null) : ?>
                <tr>
                    <td class="meta-head"><?php echo rpos_e($r['machine']['label']); ?></td>
                    <td id="machine_invoice"><?php echo rpos_e($r['machine']['value']); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td class="meta-head"><?php echo rpos_t('common_date'); ?></td>
                <td><?php echo rpos_e($r['date']); ?></td>
            </tr>
            <?php if ($prices) : ?>
                <tr>
                    <td class="meta-head"><?php echo rpos_t($kind === 'invoice' || $kind === 'quote' ? 'sales_invoice_total' : 'sales_amount_due'); ?></td>
                    <td><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
                </tr>
            <?php endif; ?>
        </table>
    </div>

    <table id="items">
        <tr>
            <th><?php echo rpos_t('sales_item_number'); ?></th>
            <?php if ($hsn) : ?>
                <th><?php echo rpos_t('sales_hsn'); ?></th>
            <?php endif; ?>
            <th><?php echo rpos_t('sales_item_name'); ?></th>
            <th><?php echo rpos_t('sales_quantity'); ?></th>
            <th><?php echo rpos_t('sales_price'); ?></th>
            <th><?php echo rpos_t('sales_discount'); ?></th>
            <?php if ($discounted) : ?>
                <th><?php echo rpos_t('sales_customer_discount'); ?></th>
            <?php endif; ?>
            <th><?php echo rpos_t('sales_total'); ?></th>
        </tr>

        <?php foreach ($r['lines'] as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr class="item-row">
                <td><?php echo rpos_e((string) ($item['item_number'] ?? '')); ?></td>
                <?php if ($hsn) : ?>
                    <td style="text-align:center;"><?php echo rpos_e($item['hsn_code']); ?></td>
                <?php endif; ?>
                <td class="item-name"><?php echo rpos_e(($kind === 'invoice' ? Sales_print::invoice_name($item) : (string) $item['name']) . Sales_print::mark($r, $item)); ?></td>
                <td style="text-align:center;"><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td><?php echo $prices ? rpos_e($item['shown']['price']) : ''; ?></td>
                <td style="text-align:center;"><?php echo rpos_e($item['discount_shown']); ?></td>
                <?php if ($discounted) : ?>
                    <td style="text-align:center;"><?php echo rpos_e($item['unit_after_discount']); ?></td>
                <?php endif; ?>
                <td style="border-right: solid 1px; text-align:right;"><?php echo $prices ? rpos_e($item['shown']['discounted_total']) : ''; ?></td>
            </tr>
            <?php if ($kind === 'work_order' || $kind === 'tax_invoice') : ?>
                <?php if ((int) $item['is_serialized'] === 1 || ((int) $item['allow_alt_description'] === 1 && (string) $item['description'] !== '')) : ?>
                    <tr class="item-row">
                        <?php if ($kind === 'work_order') : ?>
                            <td></td>
                            <td class="item-name" colspan="4"><?php echo rpos_e((string) $item['description']); ?></td>
                            <td style="text-align:center;"><?php echo rpos_e((string) $item['serialnumber']); ?></td>
                        <?php else : ?>
                            <td><?php echo rpos_e($item['hsn_code']); ?></td>
                            <td class="item-description" colspan="<?php echo $columns - 2; ?>"><?php echo rpos_e((string) $item['description']); ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endif; ?>
            <?php elseif ((int) $item['is_serialized'] === 1) : ?>
                <tr class="item-row">
                    <td class="<?php echo $kind === 'quote' ? 'item-name' : 'item-description'; ?>" colspan="<?php echo $columns - 1; ?>"></td>
                    <td style="text-align:center;"><?php echo rpos_e((string) $item['serialnumber']); ?></td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>

        <tr>
            <td class="blank" colspan="<?php echo $kind === 'work_order' ? 6 : $columns; ?>" align="center">&nbsp;</td>
        </tr>

        <?php if ($prices) : ?>
            <?php $lead = $kind === 'work_order' ? 3 : $columns - 3; ?>
            <tr>
                <?php echo $blank($lead, 'blank-bottom'); ?>
                <td colspan="2" class="total-line"><?php echo rpos_t('sales_sub_total'); ?></td>
                <td class="total-value" id="subtotal"><?php echo rpos_e($p['display']['subtotal'] ?? ''); ?></td>
            </tr>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr>
                    <?php echo $blank($lead); ?>
                    <td colspan="2" class="total-line"><?php echo rpos_e($tax['label']); ?></td>
                    <td class="total-value" id="taxes"><?php echo rpos_e($tax['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (($r['special'] ?? null) !== null && $r['special']['vat_exempt']) : ?>
                <?php // a sale whose special discount did not cover every line (#99): what its VAT exemption was on ?>
                <?php foreach ([['VAT-Exempt Sales', $r['special']['exempt_sales'], 'rpos-special-exempt'], ['VAT Exemption', $r['special']['exemption'], 'rpos-special-exemption']] as [$rpos_label, $rpos_amount, $rpos_id]) : ?>
                    <tr>
                        <?php echo $blank($lead); ?>
                        <td colspan="2" class="total-line"><?php echo $rpos_label; ?></td>
                        <td class="total-value" id="<?php echo $rpos_id; ?>"><?php echo rpos_e($rpos_amount); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            <tr>
                <?php echo $blank($lead); ?>
                <td colspan="2" class="total-line"><?php echo rpos_t('sales_total'); ?></td>
                <td class="total-value" id="total"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
            </tr>
            <?php if ($is_invoice) : ?>
                <tr>
                    <?php echo $blank($lead); ?>
                    <td colspan="2" class="total-line">Less: Withholding Tax</td>
                    <td class="total-value" id="withholding"><?php echo rpos_e($d->currency($r['withholding'])); ?></td>
                </tr>
            <?php endif; ?>
        <?php endif; ?>

        <?php foreach ($r['payments'] as $payment) : ?>
            <?php if ($is_invoice && $payment['withholding']) {
                continue;
            } ?>
            <tr>
                <?php echo $blank($kind === 'work_order' ? 3 : $columns - 3); ?>
                <td colspan="2" class="total-line"><?php echo rpos_e($payment['type']); ?></td>
                <td class="total-value" id="paid"><?php echo rpos_e($is_invoice ? $payment['paid_negated'] : $payment['paid']); ?></td>
            </tr>
        <?php endforeach; ?>

        <?php if ($is_invoice && $r['giftcard_balance'] !== null) : ?>
            <tr>
                <?php echo $blank($columns - 3); ?>
                <td colspan="2" class="total-line"><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                <td class="total-value" id="giftcard"><?php echo rpos_e($r['giftcard_balance']); ?></td>
            </tr>
        <?php endif; ?>

        <?php if ($is_invoice && $r['payments'] !== []) : ?>
            <tr>
                <?php if ($kind === 'tax_invoice') : ?>
                    <td colspan="<?php echo $columns - 3; ?>"><?php echo rpos_t('sales_authorized_signature'); ?>:</td>
                <?php else : ?>
                    <?php echo $blank($columns - 3); ?>
                <?php endif; ?>
                <td colspan="2" class="total-line"><?php echo rpos_t($change->sign() >= 0 ? ($r['only_check'] ? 'sales_check_balance' : 'sales_change_due') : 'sales_amount_due'); ?></td>
                <td class="total-value" id="change"><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
    </table>
    <?php if (($r['special'] ?? null) !== null) : ?>
        <p id="rpos-receipt-special" class="rpos-receipt-special"><?php echo rpos_sales_t('rpos_sales_receipt_special_note', $r['special']['code']); ?></p>
    <?php endif; ?>

    <div id="terms">
        <div id="sale_return_policy">
            <h5>
                <?php if ($is_invoice) : ?>
                    <div><?php echo nl2br(rpos_e($r['payment_message'])); ?></div>
                <?php endif; ?>
                <div style="padding:4%;"><?php echo $r['comments'] === '' ? '' : rpos_e(\Radiance\Lang::line('sales_comments') . ': ' . $r['comments']); ?></div>
                <?php if ($kind !== 'work_order') : ?>
                    <div style="padding:4%;"><?php echo rpos_e($is_invoice ? $r['invoice_default_comments'] : $r['quote_default_comments']); ?></div>
                <?php endif; ?>
            </h5>
            <?php if ($is_invoice) : ?>
                <div style="padding:2%;"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>
            <?php endif; ?>
        </div>
        <?php if ($is_invoice) : ?>
            <div id="barcode">
                <div style="padding-top:4%;"><?php echo $r['barcode']; ?></div>
                <?php echo rpos_e($r['number']); ?>
            </div>
        <?php endif; ?>
    </div>
</div>

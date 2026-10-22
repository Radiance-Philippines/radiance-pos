<?php
/*
 * The receipt by email (RadOSPOS views/sales/receipt_email.php): inline styles only, the shop's logo as a picture in
 * the mail, the items with their discounts, the subtotal / discount / taxes, the total, the payments, the change,
 * the return policy and the receipt number (the barcode as a picture in the mail).
 */
use Radiance\Pos\Line;

$r = $receipt;
$p = $r['page'];
$d = $r['display'];
$logo = '';
if ($r['logo'] !== '' && defined('RPOS_TENANT_DIR')) {
    foreach ([RPOS_TENANT_DIR . '/uploads/' . $r['logo']] as $file) {
        if (is_file($file) && preg_match('/\.(png|jpe?g|gif|webp)$/i', $file, $m)) {
            $logo = 'data:image/' . strtolower(str_replace('jpg', 'jpeg', $m[1])) . ';base64,' . base64_encode((string) file_get_contents($file));
        }
    }
}
$border = !$r['show_taxes'] && !($r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0));
$change = $r['amount_change'];
?>
<div id="receipt_wrapper" style="width:100%;font-family:Arial,Helvetica,sans-serif;">
    <div id="receipt_header" style="text-align:center;">
        <?php if ($logo !== '') : ?>
            <div id="company_name"><img id="image" src="<?php echo $logo; ?>" alt="company_logo" style="max-width:150px;max-height:150px;" /></div>
        <?php endif; ?>
        <?php if ($r['show_company']) : ?>
            <div id="company_name" style="font-size:150%; font-weight:bold;"><?php echo rpos_e($r['company']); ?></div>
        <?php endif; ?>
        <div id="company_address"><?php echo nl2br(rpos_e($r['address'])); ?></div>
        <div id="company_phone"><?php echo rpos_e($r['phone']); ?></div>
        <br>
        <div id="sale_receipt"><?php echo rpos_t('sales_receipt'); ?></div>
        <div id="sale_time"><?php echo rpos_e($r['time']); ?></div>
    </div>
    <br>
    <div id="receipt_general_info" style="text-align:left;">
        <?php if ($r['customer'] !== null) : ?>
            <div id="customer"><?php echo rpos_e(\Radiance\Lang::line('customers_customer') . ': ' . $r['customer']); ?></div>
        <?php endif; ?>
        <div id="sale_id"><?php echo rpos_e(\Radiance\Lang::line('sales_id') . ': ' . $r['number']); ?></div>
        <div id="employee"><?php echo rpos_e(\Radiance\Lang::line('employees_employee') . ': ' . $r['employee']); ?></div>
    </div>
    <br>
    <table id="receipt_items" style="text-align:left;width:100%;">
        <tr>
            <th style="width:40%;"><?php echo rpos_t('sales_description_abbrv'); ?></th>
            <th style="width:20%;"><?php echo rpos_t('sales_price'); ?></th>
            <th style="width:20%;"><?php echo rpos_t('sales_quantity'); ?></th>
            <th style="width:20%;text-align:right;"><?php echo rpos_t('sales_total'); ?></th>
        </tr>
        <?php foreach ($r['lines'] as $item) : ?>
            <?php if ((int) $item['print_option'] !== Line::PRINT_YES) {
                continue;
            } ?>
            <tr>
                <td><?php echo rpos_e(ucfirst((string) $item['name'])); ?></td>
                <td><?php echo rpos_e($item['shown']['price']); ?></td>
                <td><?php echo rpos_e($item['shown']['quantity']); ?></td>
                <td style="text-align:right;"><?php echo rpos_e($item['shown'][$r['show_total_discount'] ? 'total' : 'discounted_total']); ?></td>
            </tr>
            <tr>
                <?php if ($r['show_description']) : ?>
                    <td colspan="2"><?php echo rpos_e((string) $item['description']); ?></td>
                <?php endif; ?>
                <?php if ($r['show_serialnumber']) : ?>
                    <td><?php echo rpos_e((string) $item['serialnumber']); ?></td>
                <?php endif; ?>
            </tr>
            <?php if ($item['discount']->gt(0)) : ?>
                <tr>
                    <td colspan="3" style="font-weight:bold;text-align:right;"><?php echo rpos_e(((int) $item['discount_type'] === Line::FIXED ? $d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount') : $d->decimals($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount_included'))); ?></td>
                    <td style="text-align:right;"><?php echo rpos_e($item['shown']['discounted_total']); ?></td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if ($r['show_total_discount'] && isset($p['discount']) && $p['discount']->gt(0)) : ?>
            <tr>
                <td colspan="3" style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_t('sales_sub_total'); ?></td>
                <td style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_e($p['display']['subtotal'] ?? ''); ?></td>
            </tr>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_discount'); ?>:</td>
                <td style="text-align:right;"><?php echo rpos_e($p['display']['discount_negated'] ?? ''); ?></td>
            </tr>
        <?php endif; ?>
        <?php if ($r['show_taxes']) : ?>
            <tr>
                <td colspan="3" style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_t('sales_sub_total'); ?></td>
                <td style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_e($p['display']['subtotal'] ?? ''); ?></td>
            </tr>
            <?php foreach ($r['taxes'] as $tax) : ?>
                <tr>
                    <td colspan="3" style="text-align:right;"><?php echo rpos_e($tax['label']); ?>:</td>
                    <td style="text-align:right;"><?php echo rpos_e($tax['amount']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        <tr>
            <td colspan="3" style="<?php echo $border ? 'border-top: 2px solid black;' : ''; ?>text-align:right;"><?php echo rpos_t('sales_total'); ?></td>
            <td style="<?php echo $border ? 'border-top: 2px solid black;' : ''; ?>text-align:right"><?php echo rpos_e($p['display']['total'] ?? ''); ?></td>
        </tr>
        <tr><td colspan="4">&nbsp;</td></tr>
        <?php foreach ($r['payments'] as $payment) : ?>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_e($payment['type']); ?> </td>
                <td style="text-align:right;"><?php echo rpos_e($payment['paid_negated']); ?></td>
            </tr>
        <?php endforeach; ?>
        <tr><td colspan="4">&nbsp;</td></tr>
        <?php if ($r['giftcard_balance'] !== null) : ?>
            <tr>
                <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_giftcard_balance'); ?></td>
                <td style="text-align:right"><?php echo rpos_e($r['giftcard_balance']); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <td colspan="3" style="text-align:right;"> <?php echo rpos_t($change->sign() >= 0 ? ($r['only_check'] ? 'sales_check_balance' : 'sales_change_due') : 'sales_amount_due'); ?> </td>
            <td style="text-align:right"><?php echo rpos_e($p['display']['amount_change'] ?? ''); ?></td>
        </tr>
        <tr><td colspan="4">&nbsp;</td></tr>
    </table>

    <div id="sale_return_policy" style="text-align:center"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>
    <br>
    <div id="barcode" style="text-align:center">
        <?php $png = Code128::png($r['number'], max(30, min(120, (int) \Radiance\AppConfig::get('barcode_height', '50')))); ?>
        <?php if ($png !== null) : ?>
            <img src="data:image/png;base64,<?php echo base64_encode($png); ?>" alt="<?php echo rpos_e($r['number']); ?>" /><br>
        <?php endif; ?>
        <?php echo rpos_e($r['number']); ?>
    </div>
</div>

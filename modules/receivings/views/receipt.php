<?php
/*
 * The receivings receipt: Print and back to the receiving screen
 * (the Edit dialog is opened from Detailed Receivings); print_hide keeps them off the paper. The shop, "Receivings
 * Receipt", the time, the supplier, RECV n, the reference, the employee, then each line at its SRP with "qty [location]
 * x pack" and its total, the receiving's total, and the payment (not for a requisition). Every line is printed: a
 * return's or a requisition's negative lines too (DECISIONS Q6: none left out while counted in the
 * total). With "Print After Sale" the browser prints at once, then goes back to the receiving screen.
 * Below the receipt (never on the paper), the receiving's DR (#205, receiving_drafts/views/dr_panel.php): its pages,
 * lines and draft, or Attach its DR. The button at the top is the next step after Finish when it has none yet.
 */
use Radiance\Pos\Line;

$r = $receipt;
$d = $r['display'];
$receipt_btn = 'tw-btn tw-btn-info tw-btn-sm phone:tw-block phone:tw-w-full'; // the receipt's buttons
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-receivings.css'); ?>">

<div class="rpos-receipt-page rpos-recv-receipt" id="rpos-receipt-page" data-rpos-direct-failed="<?php echo rpos_t('common_direct_print_failed'); ?>" data-rpos-direct-reasons="<?php echo rpos_e((string) json_encode(['usb_held' => \Radiance\Lang::line('common_direct_print_usb_held'), 'usb_busy' => \Radiance\Lang::line('common_direct_print_usb_busy'), 'no_bluetooth' => \Radiance\Lang::line('common_direct_print_no_bluetooth'), 'serial_open' => \Radiance\Lang::line('common_direct_print_serial_open')], JSON_UNESCAPED_UNICODE)); ?>" data-print-after-sale="<?php echo $r['print_after_sale'] ? '1' : '0'; ?>"
     data-autoreturn="<?php echo (int) $r['autoreturn']; ?>" data-receivings-url="<?php echo rpos_e(rpos_url('receivings')); ?>" data-receiving-id="<?php echo (int) $r['receiving_id']; ?>">
    <div class="print_hide phone:tw-mx-2 phone:tw-mb-3 phone:tw-flex phone:tw-flex-wrap phone:tw-gap-2 phone:[&>a]:tw-flex-[1_1_40%]" id="control_buttons" style="text-align:right">
        <a href="#" data-print><div class="<?php echo $receipt_btn; ?>" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></div></a>
        <?php \Radiance\Lang::load('rpos_chat'); /* Share in chat (#62): the card goes into a conversation the person chooses */ ?>
        <?php if (\Radiance\Features::on('chat')) { echo Table_list::dialog_link(rpos_url('chat/share') . '?ref=receiving:' . (int) $r['receiving_id'], \Radiance\Lang::line('rpos_chat_share'), '<span class="glyphicon glyphicon-share">&nbsp;</span>' . rpos_t('rpos_chat_share'), ['submit' => \Radiance\Lang::line('rpos_chat_share_send')], 'button', $receipt_btn); } /* only while the admin has the chat on (#326) */ ?>
        <?php if (!empty($dr_panel['can_attach']) && $dr_panel['links'] === [] && empty($dr_panel['error'])) : /* the next step (#205): its DR on the receiving itself */ ?>
        <a href="<?php echo rpos_e($dr_panel['attach_url']); ?>" class="<?php echo $receipt_btn; ?> rpos-recv-attach-dr" id="rpos-recv-attach-dr"><span class="glyphicon glyphicon-paperclip">&nbsp;</span><?php echo rpos_t('rpos_drafts_panel_attach'); ?></a>
        <?php endif; ?>
        <a href="<?php echo rpos_url('receivings'); ?>" class="<?php echo $receipt_btn; ?>" id="show_sales_button"><span class="glyphicon glyphicon-save">&nbsp;</span><?php echo rpos_t('receivings_register'); ?></a>
    </div>

    <?php /* the receipt comes out of a printer on screen, as the sales receipt (owner, 2026-10-23: "wheres the print effect on receiving???") */ ?>
    <div class="phone:tw-px-3">
    <div class="radiance-printer">
    <div class="radiance-printer-head print_hide" aria-hidden="true"><span class="radiance-printer-led"></span><span class="radiance-printer-slit"></span></div>
    <div class="radiance-printer-feed">
    <div id="receipt_wrapper">
        <div id="receipt_header">
            <?php if ($r['logo'] !== '') : ?>
                <div id="company_name"><img id="image" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode($r['logo']))); ?>" alt="company_logo" /></div>
            <?php endif; ?>
            <?php if ($r['show_company']) : ?>
                <div id="company_name"><?php echo rpos_e($r['company']); ?></div>
            <?php endif; ?>
            <div id="company_address"><?php echo nl2br(rpos_e($r['address'])); ?></div>
            <div id="company_phone"><?php echo rpos_e($r['phone']); ?></div>
            <div id="sale_receipt"><?php echo rpos_t('receivings_receipt'); ?></div>
            <div id="sale_time"><?php echo rpos_e($r['time']); ?></div>
        </div>

        <div id="receipt_general_info">
            <?php if ($r['supplier'] !== null) : ?>
                <div id="customer"><?php echo rpos_e(\Radiance\Lang::line('suppliers_supplier') . ': ' . $r['supplier']); ?></div>
            <?php endif; ?>
            <div id="sale_id"><?php echo rpos_e(\Radiance\Lang::line('receivings_id') . ': ' . $r['number']); ?></div>
            <?php if ($r['reference'] !== '') : ?>
                <div id="reference"><?php echo rpos_e(\Radiance\Lang::line('receivings_reference') . ': ' . $r['reference']); ?></div>
            <?php endif; ?>
            <div id="employee"><?php echo rpos_e(\Radiance\Lang::line('employees_employee') . ': ' . $r['employee']); ?></div>
        </div>

        <table id="receipt_items">
            <tr>
                <th style="width:40%;"><?php echo rpos_t('items_item'); ?></th>
                <th style="width:20%;"><?php echo rpos_t('common_price'); ?></th>
                <th style="width:20%;"><?php echo rpos_t('sales_quantity'); ?></th>
                <th style="width:15%;text-align:right;"><?php echo rpos_t('sales_total'); ?></th>
            </tr>
            <?php foreach ($r['lines'] as $item) : ?>
                <tr>
                    <td><?php echo rpos_e($item['name']); ?></td>
                    <td><?php echo rpos_e($item['srp']); ?></td>
                    <td><?php echo rpos_e($item['quantity'] . ($r['show_locations'] ? '  [' . $item['location'] . ']' : '')); ?>&nbsp;&nbsp;&nbsp;<span class="rpos-recv-pack">x <?php echo rpos_e($item['pack']); ?></span></td>
                    <td><div class="total-value"><?php echo rpos_e($item['total']); ?></div></td>
                </tr>
                <tr>
                    <td><?php echo rpos_e($item['serialnumber']); ?></td>
                </tr>
                <?php if ($item['discount']->gt(0)) : ?>
                    <tr>
                        <?php if ($item['discount_type'] === Line::FIXED) : ?>
                            <td colspan="3" class="discount"><?php echo rpos_e($d->currency($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount')); ?></td>
                        <?php else : ?>
                            <td colspan="3" class="discount"><?php echo rpos_e($d->decimals($item['discount']) . ' ' . \Radiance\Lang::line('sales_discount_included')); ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            <tr>
                <td colspan="3" style="text-align:right;border-top:2px solid #000000;"><?php echo rpos_t('sales_total'); ?></td>
                <td style="border-top:2px solid #000000;"><div class="total-value"><?php echo rpos_e($r['total']); ?></div></td>
            </tr>
            <?php if ($r['show_payment']) : ?>
                <tr>
                    <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_payment'); ?></td>
                    <td><div class="total-value"><?php echo rpos_e($r['payment_type']); ?></div></td>
                </tr>
                <?php if ($r['amount_change'] !== null) : ?>
                    <tr>
                        <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_amount_tendered'); ?></td>
                        <td><div class="total-value"><?php echo rpos_e((string) $r['amount_tendered']); ?></div></td>
                    </tr>
                    <tr>
                        <td colspan="3" style="text-align:right;"><?php echo rpos_t('sales_change_due'); ?></td>
                        <td><div class="total-value"><?php echo rpos_e($r['amount_change']); ?></div></td>
                    </tr>
                <?php endif; ?>
            <?php endif; ?>
        </table>

        <div id="sale_return_policy"><?php echo nl2br(rpos_e($r['return_policy'])); ?></div>

        <div id="barcode">
            <?php echo $r['barcode']; ?><br>
            <?php echo rpos_e($r['number']); ?>
        </div>
    </div>
    </div>
    </div>
    </div>
    <?php if (isset($dr_panel)) { require dirname(__DIR__, 2) . '/receiving_drafts/views/dr_panel.php'; } ?>
</div>

<?php echo $dialog_html ?? ''; ?>

<?php /* a print after the sale that goes to this device's thermal printer: the feed waits (public/css/rpos-sales.css, #388) */ ?>
<script>try{var p=document.getElementById('rpos-receipt-page');if(p&&p.dataset.printAfterSale==='1'&&localStorage.getItem('rpos_direct_printer')){document.querySelector('.radiance-printer').classList.add('rpos-sync-wait')}}catch(e){}</script>
<script src="<?php echo rpos_asset('js/rpos-escpos.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-printer.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-receivings.js'); ?>" defer></script>

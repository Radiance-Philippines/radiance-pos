<?php
/*
 * The receipt page: Print, Send Receipt (the customer has an email and the shop
 * sends mail), back to the register, Daily Sales (reports_sales); print_hide keeps them off the paper. The receipt
 * comes out of a printer on screen (owner, 2026-10-21; still with reduced motion, never printed), in the shop's
 * template (Settings > Resibo: default, short, BIR, tablet short / long). With "print after sale" the browser
 * prints at once and goes back to the register; with "Email Receipt" ticked the mail goes as the page opens.
 */
$r = $receipt;
$receipt_btn = 'tw-btn tw-btn-info tw-btn-sm touch:tw-py-[11px] phone:tw-block phone:tw-w-full phone:tw-px-1.5';
$templates = ['receipt_default', 'receipt_short', 'receipt_bir', 'receipt_tablet_short', 'receipt_tablet_long'];
$template = in_array($r['template'], $templates, true) ? $r['template'] : 'receipt_default';
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">

<div class="rpos-receipt-page" id="rpos-receipt-page" data-rpos-direct-failed="<?php echo rpos_t('common_direct_print_failed'); ?>" data-print-after-sale="<?php echo $r['print_after_sale'] ? '1' : '0'; ?>"
     data-autoreturn="<?php echo (int) \Radiance\AppConfig::get('print_delay_autoreturn', '0'); ?>" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <div class="print_hide phone:tw-mx-2 phone:tw-mb-3 phone:tw-flex phone:tw-flex-wrap phone:tw-gap-2 phone:[&>a]:tw-flex-[1_1_30%] phone:[&>button]:tw-flex-[1_1_30%]" id="control_buttons" style="text-align:right">
        <a href="#" data-print><div class="<?php echo $receipt_btn; ?>" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></div></a>
        <?php \Radiance\Lang::load('rpos_chat'); /* Share in chat (#62): the card goes into a conversation the person chooses */ ?>
        <?php if (\Radiance\Features::on('chat')) { echo Table_list::dialog_link(rpos_url('chat/share') . '?ref=sale:' . (int) $r['sale_id'], \Radiance\Lang::line('rpos_chat_share'), '<span class="glyphicon glyphicon-share">&nbsp;</span>' . rpos_t('rpos_chat_share'), ['submit' => \Radiance\Lang::line('rpos_chat_share_send')], 'button', $receipt_btn); } /* only while the admin has the chat on (#326) */ ?>
        <?php if ($r['can_send']) : ?>
            <button type="button" class="<?php echo $receipt_btn; ?>" id="show_email_button" hx-post="<?php echo rpos_e(rpos_url('sales/send_receipt/' . (int) $r['sale_id'])); ?>" hx-swap="none"<?php echo $r['auto_email'] ? ' hx-trigger="click, load"' : ''; ?>>
                <span class="glyphicon glyphicon-envelope">&nbsp;</span><?php echo rpos_t('sales_send_receipt'); ?>
            </button>
        <?php endif; ?>
        <?php /* the customer email as it would go, in a new tab, sent to no one (#79) */ ?>
        <a href="<?php echo rpos_e(rpos_url('sales/email_preview/' . (int) $r['sale_id'] . '/receipt')); ?>" target="_blank" rel="noopener" class="<?php echo $receipt_btn; ?>" id="show_email_preview"><span class="glyphicon glyphicon-eye-open">&nbsp;</span><?php echo rpos_t('rpos_sales_email_preview_button'); ?></a>
        <a href="<?php echo rpos_url('sales'); ?>" class="<?php echo $receipt_btn; ?>" id="show_sales_button"><span class="glyphicon glyphicon-shopping-cart">&nbsp;</span><?php echo rpos_t('sales_register'); ?></a>
        <?php if ($r['can_takings']) : ?>
            <a href="<?php echo rpos_url('sales/manage'); ?>" class="<?php echo $receipt_btn; ?>" id="show_takings_button"><span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('sales_takings'); ?></a>
        <?php endif; ?>
    </div>

    <div class="phone:tw-px-3">
        <div class="radiance-printer">
            <div class="radiance-printer-head print_hide" aria-hidden="true"><span class="radiance-printer-led"></span><span class="radiance-printer-slit"></span></div>
            <div class="radiance-printer-feed<?php echo !empty($r['void']) ? ' rpos-voided' : ''; ?>">
                <?php // a receipt prints in English whatever the language (owner, 2026-11-18, #404); the page around it does not
                $rpos_filipino = str_starts_with(\Radiance\Lang::code(), 'tl') ? \Radiance\Lang::in('tl-PH', 'rpos_plan', 'rpos_plan_not_official') : ''; // a Filipino page adds the line in Filipino under the English one
                \Radiance\Lang::within(Sales_receipt::LANGUAGE, static function () use ($r, $template, $rpos_filipino): void {
                    require __DIR__ . '/' . $template . '.php';
                    // a free shop's receipt is not an official one (core/Plan; owner, 2026-12-07: BIR only on a paid plan)
                    if (\Radiance\Plan::free()) {
                        echo '<div id="sale_not_official" class="rpos-not-official" style="text-align:center;margin-top:8px;font-weight:bold">' . rpos_e(\Radiance\Plan::not_official()) . ($rpos_filipino !== '' ? '<br>' . rpos_e($rpos_filipino) : '') . '</div>';
                    }
                }); ?>
            </div>
        </div>
    </div>
</div>

<?php /* a print after the sale that goes to this device's thermal printer: the feed waits (public/css/rpos-sales.css, #388) */ ?>
<script>try{var p=document.getElementById('rpos-receipt-page');if(p&&p.dataset.printAfterSale==='1'&&localStorage.getItem('rpos_direct_printer')){document.querySelector('.radiance-printer').classList.add('rpos-sync-wait')}}catch(e){}</script>
<?php echo $dialog_html ?? ''; ?>

<script src="<?php echo rpos_asset('js/rpos-escpos.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-printer.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>

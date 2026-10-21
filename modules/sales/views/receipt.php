<?php
/*
 * The receipt page (RadOSPOS views/sales/receipt.php): Print and back-to-register buttons (print_hide keeps them
 * off the paper), and the receipt coming out of a printer on screen (owner, 2026-10-21; still with reduced motion,
 * never printed). With "print after sale" the browser prints at once and goes back to the register, as RadOSPOS.
 */
$r = $receipt;
$receipt_btn = 'tw-btn tw-btn-info tw-btn-sm touch:tw-py-[11px] phone:tw-block phone:tw-w-full phone:tw-px-1.5';
$template = in_array($r['template'], ['receipt_default', 'receipt_short'], true) ? $r['template'] : 'receipt_default';
$rpos_css = APPPATH . 'modules/sales/css/rpos-sales.css';
?>
<style><?php readfile($rpos_css); ?></style>

<div class="rpos-receipt-page" id="rpos-receipt-page" data-print-after-sale="<?php echo $r['print_after_sale'] ? '1' : '0'; ?>"
     data-autoreturn="<?php echo (int) \Radiance\AppConfig::get('print_delay_autoreturn', '0'); ?>" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <div class="print_hide phone:tw-mx-2 phone:tw-mb-3 phone:tw-flex phone:tw-flex-wrap phone:tw-gap-2 phone:[&>a]:tw-flex-[1_1_30%]" id="control_buttons" style="text-align:right">
        <a href="#" data-print><div class="<?php echo $receipt_btn; ?>" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></div></a>
        <a href="<?php echo rpos_url('sales'); ?>" class="<?php echo $receipt_btn; ?>" id="show_sales_button"><span class="glyphicon glyphicon-shopping-cart">&nbsp;</span><?php echo rpos_t('sales_register'); ?></a>
    </div>

    <div class="phone:tw-px-3">
        <div class="radiance-printer">
            <div class="radiance-printer-head print_hide" aria-hidden="true"><span class="radiance-printer-led"></span><span class="radiance-printer-slit"></span></div>
            <div class="radiance-printer-feed">
                <?php require __DIR__ . '/' . $template . '.php'; ?>
            </div>
        </div>
    </div>
</div>

<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>

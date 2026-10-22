<?php
/*
 * Daily Sales / Arawang benta (RadOSPOS views/sales/manage.php): Sales Register and Print above the list, the list
 * (modules/table) with its toolbar, the payments summary under it, the slide-over dialog (Update).
 * public/js/rpos-sales-manage.js: the dialog's Delete / Restore button, the customer and employee boxes, Print.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">

<div id="title_bar" class="print_hide tw-btn-toolbar touch:tw-h-auto rpos-takings-bar">
    <button type="button" class="tw-btn tw-btn-info tw-btn-sm tw-float-right" data-rpos-print>
        <span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?>
    </button>
    <a href="<?php echo rpos_url('sales'); ?>" class="tw-btn tw-btn-info tw-btn-sm tw-float-right" id="show_sales_button">
        <span class="glyphicon glyphicon-shopping-cart">&nbsp;</span><?php echo rpos_t('sales_register'); ?>
    </a>
</div>

<div id="table_holder" class="rpos-takings">
    <?php echo $table_html; ?>
</div>

<?php echo $summary_html; ?>

<?php echo $dialog_html; ?>

<script src="<?php echo rpos_asset('js/rpos-sales-manage.js'); ?>" defer></script>

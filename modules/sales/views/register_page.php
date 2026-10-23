<?php
/*
 * The register page inside the Radiance layout: the register itself (views/register.php, redrawn by HTMX into
 * #rpos-register after every action), one dialog for Suspended / Shortcuts / New customer (#rpos-sales-dialog), the
 * slide-over of modules/table for New Item (the items module's form), the cashier's CSS
 * (public/css/rpos-sales.css, versioned by rpos_asset) and behaviour (public/js/rpos-sales.js: suggestions, payment type, shortcuts, dialog).
 */
?>
<?php // the pickers: bootstrap-select's own CSS, as RadOSPOS bundles it (core/Picker.php draws them, public/js/rpos-picker.js opens them) ?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/lib/bootstrap-select.min.css'); ?>">
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">

<div id="rpos-register" class="rpos-register tw-clearfix" hx-target="this" hx-swap="innerHTML" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <?php echo $register_html; ?>
</div>

<dialog id="rpos-sales-dialog" class="rpos-dialog" aria-labelledby="rpos-sales-dialog-title">
    <div class="rpos-dialog-card">
        <div class="rpos-dialog-head">
            <h2 id="rpos-sales-dialog-title" class="rpos-dialog-title"></h2>
            <button type="button" class="rpos-dialog-close" data-dialog-close aria-label="<?php echo rpos_t('common_close'); ?>" title="<?php echo rpos_t('common_close'); ?>">&times;</button>
        </div>
        <div id="rpos-sales-dialog-body" class="rpos-dialog-body" hx-target="this" hx-swap="innerHTML"></div>
    </div>
</dialog>

<?php // the slide-over and the toasts of modules/table, for the New Item form ?>
<?php echo $dialog_html; ?>

<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-picker.js'); ?>" defer></script>

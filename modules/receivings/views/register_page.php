<?php
/*
 * The receiving screen inside the Radiance layout: the screen itself (views/register.php, redrawn by HTMX into
 * #rpos-register after every action), the slide-over of modules/table for New Item and New Supplier (the items and
 * suppliers modules' forms), the module's CSS (public/css/rpos-receivings.css) and behaviour
 * (public/js/rpos-receivings.js: suggestions, the line edits, the new item / supplier going into the receiving).
 */
?>
<?php // the pickers: bootstrap-select's own CSS, as RadOSPOS bundles it (core/Picker.php draws them, public/js/rpos-picker.js opens them) ?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/lib/bootstrap-select.min.css'); ?>">
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-receivings.css'); ?>">

<div id="rpos-register" data-rpos-now="<?php echo time(); ?>" class="rpos-register rpos-recv tw-clearfix" hx-target="this" hx-swap="innerHTML" data-receivings-url="<?php echo rpos_e(rpos_url('receivings')); ?>">
    <?php echo $register_html; ?>
</div>

<?php // the slide-over and the toasts of modules/table, for the New Item and New Supplier forms ?>
<?php echo $dialog_html; ?>

<?php // the New Supplier / New Item forms' floating labels, as on the Suppliers page (rpos-float.js, RadOSPOS's radiance-float.js) ?>
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<?php // no scan is lost: the scans are queued and sent in order (#47); before the register's own script ?>
<script src="<?php echo rpos_asset('js/rpos-scan.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-receivings.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-picker.js'); ?>" defer></script>

<?php
/*
 * The register page inside the Radiance layout: the register itself (views/register.php, redrawn by HTMX into
 * #rpos-register after every action), the slide-over of modules/table for every dialog the register opens (Suspended,
 * Shortcuts, New Customer = the customers module's form, New Item = the items module's form), the cashier's CSS
 * (public/css/rpos-sales.css, versioned by rpos_asset) and behaviour (public/js/rpos-sales.js: suggestions, payment
 * type, shortcuts, the new customer / item going into the sale). The forms' floating labels (rpos-float.js)
 * and the customer form's tabs and discount code (rpos-people.js) as on the Customers page.
 * The Tiles view (#188): its tiles and the sale's line cards (public/css/rpos-tiles.css), its panel's loading, tabs,
 * search and taps (public/js/rpos-tiles.js, after rpos-scan.js: a tap joins the scans' queue); inert in the List view.
 */
?>
<?php // the pickers: bootstrap-select's own CSS (core/Picker.php draws them, public/js/rpos-picker.js opens them) ?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/lib/bootstrap-select.min.css'); ?>">
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">
<?php // the Tiles view (#188): the tiles, and the sale's lines as cards in the sale's column ?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-tiles.css'); ?>">
<?php if (!empty($ewallet_assets)) : /* #212: Cash count's Cash-in / Cash-out dialog opens over the register */ ?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-office.css'); ?>">
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-ewallet.css'); ?>">
<?php endif; ?>

<div id="rpos-register" data-rpos-now="<?php echo time(); ?>" class="rpos-register tw-clearfix" hx-target="this" hx-swap="innerHTML" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <?php echo $register_html; ?>
</div>

<?php // the slide-over and the toasts of modules/table ?>
<?php echo $dialog_html; ?>

<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-people.js'); ?>" defer></script>
<?php // no scan is lost: the scans are queued and sent in order (#47); before the register's own script ?>
<script src="<?php echo rpos_asset('js/rpos-scan.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-tiles.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-picker.js'); ?>" defer></script>

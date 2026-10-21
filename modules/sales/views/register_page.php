<?php
/*
 * The register page inside the Radiance layout: the register itself (views/register.php, redrawn by HTMX into
 * #rpos-register after every action), one dialog for Suspended / Shortcuts / New customer, the cashier's CSS
 * (inlined: a module asset URL cannot carry a ?v= version, so a new release could be served from an old cache)
 * and behaviour (public/js/rpos-sales.js: suggestions, payment type, shortcuts, dialog).
 */
$rpos_css = APPPATH . 'modules/sales/css/rpos-sales.css';
?>
<style><?php readfile($rpos_css); ?></style>

<div id="rpos-register" class="rpos-register tw-clearfix" hx-target="this" hx-swap="innerHTML" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <?php echo $register_html; ?>
</div>

<dialog id="rpos-dialog" class="rpos-dialog" aria-labelledby="rpos-dialog-title">
    <div class="rpos-dialog-card">
        <div class="rpos-dialog-head">
            <h2 id="rpos-dialog-title" class="rpos-dialog-title"></h2>
            <button type="button" class="rpos-dialog-close" data-dialog-close aria-label="<?php echo rpos_t('common_close'); ?>" title="<?php echo rpos_t('common_close'); ?>">&times;</button>
        </div>
        <div id="rpos-dialog-body" class="rpos-dialog-body" hx-target="this" hx-swap="innerHTML"></div>
    </div>
</dialog>

<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>

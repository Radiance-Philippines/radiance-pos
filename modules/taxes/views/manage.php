<?php
/*
 * The Taxes page (RadOSPOS views/taxes/manage.php): the four tabs, each tab's content in the page (OSPOS loaded them
 * all at once and switched with Bootstrap's tabs; public/js/rpos-catalogue.js switches them here and keeps the open
 * one in the address's #fragment), and the slide-over dialog of the tax rate form. rpos-float.js puts the labels
 * into the fields as RadOSPOS's radiance-float.js does.
 */
?>
<?php /* a module asset (Trongate serves modules/taxes/css/ at taxes_module/css/); it takes no ?v= query */ ?>
<link rel="stylesheet" href="<?= rpos_e(rpos_url('taxes_module/css/taxes.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-catalogue.js') ?>" defer></script>

<div class="rpos-taxes">
<ul class="tw-tabs" data-tabs="tabs" role="tablist" data-rpos-cat-tabs>
    <?php $rpos_first = true; foreach (Taxes::TABS as $rpos_pane => [$rpos_name, $rpos_title]) : ?>
    <li class="<?= $rpos_first ? 'active' : '' ?>" role="presentation">
        <a data-toggle="tab" href="#<?= rpos_e($rpos_pane) ?>" role="tab" aria-controls="<?= rpos_e($rpos_pane) ?>" aria-selected="<?= $rpos_first ? 'true' : 'false' ?>" title="<?= rpos_t($rpos_title) ?>"><?= rpos_t($rpos_name) ?></a>
    </li>
    <?php $rpos_first = false; endforeach; ?>
</ul>

<div class="tab-content">
    <div class="tab-pane fade in active" id="tax_codes_tab" role="tabpanel">
        <?php require __DIR__ . '/tax_codes.php'; ?>
    </div>
    <div class="tab-pane fade" id="tax_jurisdictions_tab" role="tabpanel">
        <?php require __DIR__ . '/tax_jurisdictions.php'; ?>
    </div>
    <div class="tab-pane fade" id="tax_categories_tab" role="tabpanel">
        <?php require __DIR__ . '/tax_categories.php'; ?>
    </div>
    <div class="tab-pane fade" id="tax_rates_tab" role="tabpanel">
        <?php require __DIR__ . '/tax_rates.php'; ?>
    </div>
</div>
</div>

<?= $dialog_html ?>

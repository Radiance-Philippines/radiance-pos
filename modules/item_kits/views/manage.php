<?php
/*
 * The item kits screen (RadOSPOS views/item_kits/manage.php): the New Item Kit button, the list (modules/table) with
 * its toolbar, the slide-over dialog the kit form opens in. rpos-float.js puts the form's labels into its fields as
 * RadOSPOS's radiance-float.js does; rpos-catalogue.js runs the form (suggestions, item rows).
 */
?>
<?php /* a module asset (Trongate serves modules/item_kits/css/ at item_kits_module/css/); it takes no ?v= query */ ?>
<link rel="stylesheet" href="<?= rpos_e(rpos_url('item_kits_module/css/item_kits.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-catalogue.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('item_kits/view'),
        \Radiance\Lang::line('item_kits_new'),
        '<span class="glyphicon glyphicon-tags">&nbsp;</span>' . rpos_t('item_kits_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

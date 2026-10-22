<?php
/*
 * The attributes screen (RadOSPOS views/attributes/manage.php): the New Attribute button, the list (modules/table)
 * with its toolbar, the slide-over dialog the definition form opens in. rpos-float.js puts the form's labels into its
 * fields as RadOSPOS's radiance-float.js does; rpos-catalogue.js runs the form.
 */
?>
<?php /* a module asset (Trongate serves modules/attributes/css/ at attributes_module/css/); it takes no ?v= query */ ?>
<link rel="stylesheet" href="<?= rpos_e(rpos_url('attributes_module/css/attributes.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-catalogue.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar print_hide touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('attributes/view'),
        \Radiance\Lang::line('attributes_new'),
        '<span class="glyphicon glyphicon-star">&nbsp;</span>' . rpos_t('attributes_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

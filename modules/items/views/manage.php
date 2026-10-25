<?php
/*
 * The items screen (RadOSPOS views/items/manage.php): the New Item button, the list (modules/table) with its toolbar,
 * the slide-over dialog the forms open in.
 */
?>
<div id="title_bar" class="tw-btn-toolbar print_hide touch:tw-h-auto">
    <a href="<?= rpos_e(rpos_url('items/categories')) ?>" id="rpos-items-categories" class="tw-btn tw-btn-sm tw-btn-default tw-float-right" title="<?= rpos_t('rpos_items_cover_title') ?>"><span class="glyphicon glyphicon-tags">&nbsp;</span><?= rpos_t('rpos_items_categories') ?></a>
    <?= Table_list::dialog_link(
        rpos_url('items/csv_import'),
        \Radiance\Lang::line('items_import_items_csv'),
        '<span class="glyphicon glyphicon-import">&nbsp;</span>' . rpos_t('common_import_csv'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>

    <?= Table_list::dialog_link(
        rpos_url('items/view'),
        \Radiance\Lang::line('items_new'),
        '<span class="glyphicon glyphicon-tag">&nbsp;</span>' . rpos_t('items_new'),
        ['submit' => \Radiance\Lang::line('common_submit'), 'new' => \Radiance\Lang::line('common_new')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-vat-exempt.css')) ?>">
<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

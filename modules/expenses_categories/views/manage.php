<?php
/*
 * The expense categories screen (RadOSPOS views/expenses_categories/manage.php): the New Category button, the list
 * (modules/table) with its toolbar (Delete), the slide-over dialog the category form opens in.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-office.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-office.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('expenses_categories/view'),
        \Radiance\Lang::line('expenses_categories_new'),
        '<span class="glyphicon glyphicon-list">&nbsp;</span>' . rpos_t('expenses_categories_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder" class="rpos-office-list">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

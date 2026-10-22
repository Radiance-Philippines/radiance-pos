<?php
/*
 * The cash-ups screen (RadOSPOS views/cashups/manage.php): Print and New Cashup above the list, the list
 * (modules/table) with its toolbar (Delete, the date range, the Deleted filter), the slide-over dialog the cash-up
 * form opens in. rpos-office.js: Print, the date pickers, the Total as the amounts are typed.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-office.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-office.js') ?>" defer></script>

<div id="title_bar" class="print_hide tw-btn-toolbar touch:tw-h-auto">
    <button type="button" class="tw-btn tw-btn-info tw-btn-sm tw-float-right" data-rpos-office-print>
        <span class="glyphicon glyphicon-print">&nbsp;</span><?= rpos_t('common_print') ?>
    </button>
    <?= Table_list::dialog_link(
        rpos_url('cashups/view'),
        \Radiance\Lang::line('cashups_new'),
        '<span class="glyphicon glyphicon-tags">&nbsp;</span>' . rpos_t('cashups_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder" class="rpos-office-list">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

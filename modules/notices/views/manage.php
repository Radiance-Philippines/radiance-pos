<?php
/*
 * The notices screen (RadOSPOS views/notices/manage.php): the New Notice button, the list (modules/table) with its
 * Delete toolbar, the slide-over dialog the notice form opens in. rpos-float.js puts the form's labels into its fields
 * as RadOSPOS's radiance-float.js does; the form's own behaviour is in rpos-home.js (loaded by the layout).
 */
?>
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar print_hide touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('notices/view'),
        \Radiance\Lang::line('notices_new'),
        '<span class="glyphicon glyphicon-bullhorn">&nbsp;</span>' . rpos_t('notices_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

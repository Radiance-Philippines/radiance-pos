<?php
/*
 * The gift cards screen (RadOSPOS views/giftcards/manage.php): the New Gift Card button, the list (modules/table) with
 * its toolbar (Delete), the slide-over dialog the gift card form opens in. rpos-float.js puts the form's labels into
 * its fields as RadOSPOS's radiance-float.js does; rpos-office.js runs the Customer box.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-office.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-office.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('giftcards/view'),
        \Radiance\Lang::line('giftcards_new'),
        '<span class="glyphicon glyphicon-heart">&nbsp;</span>' . rpos_t('giftcards_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder" class="rpos-office-list">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

<?php
/*
 * The gift cards list's toolbar (RadOSPOS views/giftcards/manage.php #toolbar): Delete the ticked cards, after
 * OSPOS's question.
 */
?>
<div id="toolbar">
    <div class="tw-float-left tw-btn-toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('giftcards/delete')) ?>" hx-include="#giftcards-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('giftcards_confirm_delete') ?>" hx-target="#giftcards-body" hx-swap="outerHTML"
            hx-sync="#giftcards-table:replace" hx-indicator="#giftcards-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
</div>

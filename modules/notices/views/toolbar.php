<?php
/*
 * The notices list's toolbar (RadOSPOS views/notices/manage.php #toolbar): Delete the ticked notices, after OSPOS's
 * question (notices_confirm_delete)
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('notices/delete')) ?>" hx-include="#notices-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('notices_confirm_delete') ?>" hx-target="#notices-body" hx-swap="outerHTML"
            hx-sync="#notices-table:replace" hx-indicator="#notices-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
</div>

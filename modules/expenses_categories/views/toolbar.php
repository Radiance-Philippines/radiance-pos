<?php
/*
 * The expense categories list's toolbar (RadOSPOS views/expenses_categories/manage.php #toolbar): Delete the ticked
 * categories, after OSPOS's question.
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('expenses_categories/delete')) ?>" hx-include="#expenses_categories-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('expenses_categories_confirm_delete') ?>" hx-target="#expenses_categories-body" hx-swap="outerHTML"
            hx-sync="#expenses_categories-table:replace" hx-indicator="#expenses_categories-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
</div>

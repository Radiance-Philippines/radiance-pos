<?php
/*
 * The attributes list's toolbar (#toolbar): Delete the ticked definitions, after a question; the system user's alone
 * ($system, core/Support::SYSTEM_ONLY)
 */
?>
<div id="toolbar">
    <?php if (!empty($system)) : ?>
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('attributes/delete')) ?>" hx-include="#attributes-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('attributes_confirm_delete') ?>" hx-target="#attributes-body" hx-swap="outerHTML"
            hx-sync="#attributes-table:replace" hx-indicator="#attributes-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
    <?php endif; ?>
</div>

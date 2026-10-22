<?php
/*
 * The tax rates list's toolbar (RadOSPOS views/taxes/tax_rates.php #toolbar): Delete the ticked rates, after OSPOS's
 * question (taxes_confirm_delete)
 */
?>
<div id="toolbar">
    <div class="tw-float-left tw-btn-toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('taxes/delete')) ?>" hx-include="#tax_rates-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('taxes_confirm_delete') ?>" hx-target="#tax_rates-body" hx-swap="outerHTML"
            hx-sync="#tax_rates-table:replace" hx-indicator="#tax_rates-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
</div>

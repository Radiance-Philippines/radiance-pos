<?php
/*
 * The item kits list's toolbar (RadOSPOS views/item_kits/manage.php #toolbar): Delete the ticked kits, after OSPOS's
 * question. Generate Barcodes comes later (barcode sheets, as for items).
 */
?>
<div id="toolbar">
    <div class="tw-float-left tw-btn-toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('item_kits/delete')) ?>" hx-include="#item_kits-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('item_kits_confirm_delete') ?>" hx-target="#item_kits-body" hx-swap="outerHTML"
            hx-sync="#item_kits-table:replace" hx-indicator="#item_kits-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
    </div>
</div>

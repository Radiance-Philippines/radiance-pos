<?php
/*
 * The item kits list's toolbar (RadOSPOS views/item_kits/manage.php #toolbar): Delete the ticked kits, after OSPOS's
 * question; Generate Barcodes opens their barcode sheet in a new tab (modules/barcodes, public/js/rpos-barcodes.js).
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
        <button type="button" id="generate_barcodes" class="tw-btn tw-btn-sm" disabled data-rpos-needs-selection
            data-rpos-barcodes="<?= rpos_e(rpos_url('barcodes/item_kits')) ?>" data-rpos-barcodes-rows="#item_kits-body">
            <span class="glyphicon glyphicon-barcode">&nbsp;</span><?= rpos_t('items_generate_barcodes') ?>
        </button>
        <script src="<?= rpos_asset('js/rpos-barcodes.js') ?>" defer></script>
    </div>
</div>

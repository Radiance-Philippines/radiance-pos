<?php
/*
 * The items list's toolbar (#toolbar): Delete the ticked items, the date range
 * (items with stock moves in it), the "[Select]" filters, the stock location (only when the person has more than one).
 * Drawn inside the list's form, so each of them goes with every request. Generate Barcodes opens the ticked items'
 * barcode sheet in a new tab (modules/barcodes, public/js/rpos-barcodes.js).
 */
$rpos_ranges = [];
foreach ($ranges as $key => $range) {
    $rpos_ranges[\Radiance\Lang::line($key)] = $range;
}
$rpos_filter_labels = array_map(static fn (string $key): string => \Radiance\Lang::line($key), Items_list::FILTERS);
// "Search attributes" only while the shop shows item attributes (#155)
if (!\Radiance\ItemAttributes::shown()) {
    unset($rpos_filter_labels['search_custom']);
}
$rpos_filter_on = array_keys(array_filter($filters['flags']));
// #101: "Suggested VAT-exempt", where the shop gets those suggestions (Vat_exempt_store::enabled)
if (!empty($vat_exempt)) {
    $rpos_filter_labels[Items_list::VAT_EXEMPT] = \Radiance\Lang::line('rpos_vat_exempt_filter');
    if (!empty($filters['vat_exempt'])) {
        $rpos_filter_on[] = Items_list::VAT_EXEMPT;
    }
}
?>
<?php \Radiance\Lang::load('rpos_table'); ?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-archive
            hx-post="<?= rpos_e(rpos_url('items/delete')) ?>" hx-include="#items-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_archive') ?>" hx-target="#items-body" hx-swap="outerHTML"
            hx-sync="#items-table:replace" hx-indicator="#items-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <button type="button" id="restore" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-restore
            hx-post="<?= rpos_e(rpos_url('items/restore')) ?>" hx-include="#items-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_restore') ?>" hx-target="#items-body" hx-swap="outerHTML"
            hx-sync="#items-table:replace" hx-indicator="#items-table">
            <span class="glyphicon glyphicon-refresh">&nbsp;</span><?= rpos_t('rpos_table_restore') ?>
        </button>
        <button type="button" id="bulk_edit" class="tw-btn tw-btn-sm modal-dlg print_hide" disabled data-rpos-needs-selection data-rpos-dialog
            title="<?= rpos_t('items_edit_multiple_items') ?>" data-btn-submit="<?= rpos_t('common_submit') ?>"
            hx-get="<?= rpos_e(rpos_url('items/bulk_edit')) ?>" hx-include="#items-body input[name='ids[]']:checked"
            hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="this">
            <span class="glyphicon glyphicon-edit">&nbsp;</span><?= rpos_t('items_bulk_edit') ?>
        </button>
        <button type="button" id="generate_barcodes" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            title="<?= rpos_t('items_generate_barcodes') ?>" data-rpos-barcodes="<?= rpos_e(rpos_url('barcodes/items')) ?>" data-rpos-barcodes-rows="#items-body">
            <span class="glyphicon glyphicon-barcode">&nbsp;</span><?= rpos_t('items_generate_barcodes') ?>
        </button>
        <?php if (!empty($vat_exempt)) : ?>
        <button type="button" id="vat_exempt_bulk" class="tw-btn tw-btn-sm modal-dlg print_hide" disabled data-rpos-needs-selection data-rpos-dialog
            title="<?= rpos_t('rpos_vat_exempt_bulk_title') ?>" data-btn-submit="<?= rpos_t('rpos_vat_exempt_cta') ?>"
            hx-get="<?= rpos_e(rpos_url('items/vat_exempt_bulk')) ?>" hx-include="#items-body input[name='ids[]']:checked"
            hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="this">
            <span class="glyphicon glyphicon-ok-sign">&nbsp;</span><?= rpos_t('rpos_vat_exempt_bulk_button') ?>
        </button>
        <?php endif; ?>
        <script src="<?= rpos_asset('js/rpos-barcodes.js') ?>" defer></script>
        <?= Table_list::date_range($filters['start_date'], $filters['end_date'], $rpos_ranges, $date_format) ?>
        <?= Table_list::status_control($filters['status'] ?? 'active') ?>
        <?= Table_list::multiselect('filters', 'filters', $rpos_filter_labels, $rpos_filter_on, \Radiance\Lang::line('common_none_selected_text')) ?>
        <?php if (count($locations) > 1) : ?>
        <select name="stock_location" id="stock_location" class="tw-input tw-input-sm rpos-location" aria-label="<?= rpos_t('items_stock_location') ?>">
            <?php foreach ($locations as $location_id => $location_name) : ?>
            <option value="<?= (int) $location_id ?>"<?= (int) $location_id === $filters['location_id'] ? ' selected' : '' ?>><?= rpos_e($location_name) ?></option>
            <?php endforeach; ?>
        </select>
        <?php else : ?>
        <input type="hidden" name="stock_location" value="<?= (int) $filters['location_id'] ?>">
        <?php endif; ?>
    </div>
</div>

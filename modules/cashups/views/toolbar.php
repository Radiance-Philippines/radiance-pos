<?php
/*
 * The cash-ups list's toolbar (RadOSPOS views/cashups/manage.php #toolbar): Delete the ticked cash-ups, the date range
 * (today at first), the "[Select]" filter (Deleted). Drawn inside the list's form.
 * @var array{start_date: string, end_date: string, flags: array<string, bool>} $filters
 * @var array<string, array{0: string, 1: string}> $ranges
 * @var string $date_format
 * @var array<string, string> $filter_labels
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('cashups/delete')) ?>" hx-include="#cashups-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('cashups_confirm_delete') ?>" hx-target="#cashups-body" hx-swap="outerHTML"
            hx-sync="#cashups-table:replace" hx-indicator="#cashups-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <?= Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format) ?>
        <?= Table_list::multiselect('filters', 'filters', $filter_labels, array_keys(array_filter($filters['flags'])), \Radiance\Lang::line('common_none_selected_text')) ?>
    </div>
</div>

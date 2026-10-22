<?php
/*
 * The expenses list's toolbar (RadOSPOS views/expenses/manage.php #toolbar): Delete the ticked expenses, the date range
 * (today at first), the "[Select]" filters (Cash, Due, Check, Credit Card, Debit Card, Deleted). Drawn inside the
 * list's form, so each of them goes with every request.
 * @var array{start_date: string, end_date: string, flags: array<string, bool>} $filters
 * @var array<string, array{0: string, 1: string}> $ranges
 * @var string $date_format
 * @var array<string, string> $filter_labels
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url('expenses/delete')) ?>" hx-include="#expenses-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('expenses_confirm_delete') ?>" hx-target="#expenses-body" hx-swap="outerHTML"
            hx-sync="#expenses-table:replace" hx-indicator="#expenses-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <?= Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format) ?>
        <?= Table_list::multiselect('filters', 'filters', $filter_labels, array_keys(array_filter($filters['flags'])), \Radiance\Lang::line('common_none_selected_text')) ?>
    </div>
</div>

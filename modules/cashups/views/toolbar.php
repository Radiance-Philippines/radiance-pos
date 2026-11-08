<?php
/*
 * The cash-ups list's toolbar (#toolbar): Delete (to Archived) and Restore the ticked cash-ups, the date range
 * (today at first), Active / Archived / All (Table_list::status_control). Drawn inside the list's form.
 * @var array{start_date: string, end_date: string, flags: array<string, bool>} $filters
 * @var array<string, array{0: string, 1: string}> $ranges
 * @var string $date_format
 * @var array<string, string> $filter_labels
 */
?>
<?php \Radiance\Lang::load('rpos_table'); ?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-archive
            hx-post="<?= rpos_e(rpos_url('cashups/delete')) ?>" hx-include="#cashups-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_archive') ?>" hx-target="#cashups-body" hx-swap="outerHTML"
            hx-sync="#cashups-table:replace" hx-indicator="#cashups-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <button type="button" id="restore" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-restore
            hx-post="<?= rpos_e(rpos_url('cashups/restore')) ?>" hx-include="#cashups-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_restore') ?>" hx-target="#cashups-body" hx-swap="outerHTML"
            hx-sync="#cashups-table:replace" hx-indicator="#cashups-table">
            <span class="glyphicon glyphicon-refresh">&nbsp;</span><?= rpos_t('rpos_table_restore') ?>
        </button>
        <?= Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format) ?>
        <?= Table_list::status_control($filters['status'] ?? 'active') ?>
    </div>
</div>

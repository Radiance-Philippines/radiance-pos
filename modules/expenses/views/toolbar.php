<?php
/*
 * The expenses list's toolbar (#toolbar): Delete the ticked expenses, the date range
 * (today at first), the "[Select]" filters (Cash, Due, Check, Credit Card, Debit Card, Deleted), and with two branches
 * or more the branch (#211: every branch, the shop-wide expenses, or one branch's). Drawn inside the list's form, so
 * each of them goes with every request.
 * @var array{start_date: string, end_date: string, flags: array<string, bool>, location: string} $filters
 * @var array<string, array{0: string, 1: string}> $ranges
 * @var string $date_format
 * @var array<string, string> $filter_labels
 * @var array<int, string> $branches the shop's branches (none: no branch filter)
 */
?>
<?php \Radiance\Lang::load('rpos_table'); ?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-archive
            hx-post="<?= rpos_e(rpos_url('expenses/delete')) ?>" hx-include="#expenses-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_archive') ?>" hx-target="#expenses-body" hx-swap="outerHTML"
            hx-sync="#expenses-table:replace" hx-indicator="#expenses-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <button type="button" id="restore" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-restore
            hx-post="<?= rpos_e(rpos_url('expenses/restore')) ?>" hx-include="#expenses-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t('rpos_table_confirm_restore') ?>" hx-target="#expenses-body" hx-swap="outerHTML"
            hx-sync="#expenses-table:replace" hx-indicator="#expenses-table">
            <span class="glyphicon glyphicon-refresh">&nbsp;</span><?= rpos_t('rpos_table_restore') ?>
        </button>
        <?= Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format) ?>
        <?= Table_list::status_control($filters['status'] ?? 'active') ?>
        <?= Table_list::multiselect('filters', 'filters', $filter_labels, array_keys(array_filter($filters['flags'])), \Radiance\Lang::line('common_none_selected_text')) ?>
        <?php if ($branches !== []) : ?>
        <select name="location" id="expenses_location" class="tw-input tw-input-sm rpos-location" aria-label="<?= rpos_t('rpos_expenses_branch_filter') ?>">
            <option value=""<?= $filters['location'] === '' ? ' selected' : '' ?>><?= rpos_t('rpos_expenses_branch_all') ?></option>
            <option value="shop"<?= $filters['location'] === 'shop' ? ' selected' : '' ?>><?= rpos_t('rpos_expenses_branch_shop') ?></option>
            <?php foreach ($branches as $rpos_id => $rpos_name) : ?>
            <option value="<?= (int) $rpos_id ?>"<?= $filters['location'] === (string) $rpos_id ? ' selected' : '' ?>><?= rpos_e($rpos_name) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
    </div>
</div>

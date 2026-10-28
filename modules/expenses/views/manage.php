<?php
/*
 * The expenses screen (RadOSPOS views/expenses/manage.php): Print and New Expense above the list, the list
 * (modules/table) with its toolbar (Delete, the date range, the "[Select]" filters), the payments summary under it,
 * the slide-over dialog the expense form opens in. rpos-office.js: Print, the Supplier box, the date picker.
 * Recurring expenses (#167): the "Expenses due" card above the list, the recurring ones under it, New recurring.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-office.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-office.js') ?>" defer></script>

<div id="title_bar" class="print_hide tw-btn-toolbar touch:tw-h-auto">
    <button type="button" class="tw-btn tw-btn-info tw-btn-sm tw-float-right" data-rpos-office-print>
        <span class="glyphicon glyphicon-print">&nbsp;</span><?= rpos_t('common_print') ?>
    </button>
    <?= Table_list::dialog_link(
        rpos_url('expenses/view'),
        \Radiance\Lang::line('expenses_new'),
        '<span class="glyphicon glyphicon-tags">&nbsp;</span>' . rpos_t('expenses_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
    <?= Table_list::dialog_link(
        rpos_url('expenses/recurring_form'),
        \Radiance\Lang::line('rpos_expenses_recurring_new'),
        '<span class="glyphicon glyphicon-refresh">&nbsp;</span>' . rpos_t('rpos_expenses_recurring'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-default tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<?= $due_html ?? '' ?>

<div id="table_holder" class="rpos-office-list">
    <?= $table_html ?>
</div>

<?= $summary_html ?>

<?= $recurring_html ?? '' ?>

<?= $dialog_html ?>

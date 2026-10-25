<?php
/*
 * The cash-ups screen (RadOSPOS views/cashups/manage.php), made plain (#110; owner, 2026-10-25: "gawing madali at
 * straight forward ang pag gamit ng cash count. masyado itong kumplikado"): on top today's shifts with the one
 * button that is due (views/today.php: "I-verify ang opening cash - Shift 1" ... "I-verify ang closing cash - Shift
 * 2"), then the list (modules/table) as the history, with its toolbar (Delete, the date range, the Deleted filter)
 * and Print; no New Cashup (a shift is opened with its button, or from the register). The slide-over dialog the forms
 * open in. rpos-office.js: Print, the date pickers, the Total and "Check the drawer" as the amounts are typed.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-office.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-office.js') ?>" defer></script>

<?= $today_html ?>

<div id="title_bar" class="print_hide tw-btn-toolbar touch:tw-h-auto rpos-cashup-history-bar">
    <h2 class="rpos-cashup-history-title"><?= rpos_t('rpos_cashups_history') ?></h2>
    <button type="button" class="tw-btn tw-btn-info tw-btn-sm tw-float-right" data-rpos-office-print>
        <span class="glyphicon glyphicon-print">&nbsp;</span><?= rpos_t('common_print') ?>
    </button>
</div>

<div id="table_holder" class="rpos-office-list">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

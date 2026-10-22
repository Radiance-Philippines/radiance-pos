<?php
/*
 * A people list's #toolbar (RadOSPOS views/people/manage.php): Delete the ticked people (after OSPOS's question),
 * Email them (a mailto: with every ticked address; on only while a ticked row has an email, as enableActions there).
 * Drawn inside the list's form.
 */
$rpos_id = $controller_name;
?>
<div id="toolbar">
    <div class="tw-float-left tw-btn-toolbar">
        <button type="button" id="delete" class="tw-btn tw-btn-sm" disabled data-rpos-needs-selection
            hx-post="<?= rpos_e(rpos_url($rpos_id . '/delete')) ?>" hx-include="#<?= $rpos_id ?>-body input[name='ids[]']:checked"
            hx-confirm="<?= rpos_t($rpos_id . '_confirm_delete') ?>" hx-target="#<?= $rpos_id ?>-body" hx-swap="outerHTML"
            hx-sync="#<?= $rpos_id ?>-table:replace" hx-indicator="#<?= $rpos_id ?>-table">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= rpos_t('common_delete') ?>
        </button>
        <?php /* OSPOS's id="email" is the form's email field too (its label then pointed at this button) */ ?>
        <button type="button" id="email_selected" class="tw-btn tw-btn-sm" disabled data-rpos-email="#<?= $rpos_id ?>-table">
            <span class="glyphicon glyphicon-envelope">&nbsp;</span><?= rpos_t('common_email') ?>
        </button>
    </div>
</div>

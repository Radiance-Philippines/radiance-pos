<?php
/*
 * The Tax Rates tab (RadOSPOS views/taxes/tax_rates.php): the New Tax button and the list (modules/table)
 */
?>
<div id="title_bar" class="tw-btn-toolbar touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('taxes/view'),
        \Radiance\Lang::line('taxes_new'),
        '<span class="glyphicon glyphicon-usd">&nbsp;</span>' . rpos_t('taxes_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

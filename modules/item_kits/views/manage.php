<?php
/*
 * The item kits screen: the New Item Kit button, the list (modules/table) with
 * its toolbar, the slide-over dialog the kit form opens in. rpos-float.js puts the form's labels into its fields;
 * rpos-catalogue.js runs the form (suggestions, item rows).
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-item-kits.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-catalogue.js') ?>" defer></script>

<div id="title_bar" class="tw-btn-toolbar touch:tw-h-auto">
    <?php if (!empty($system)) : /* the Kits v2 report (#256): Radiance support's, who turns the shop's kits_v2 on */ ?>
    <a class="tw-btn tw-btn-default tw-btn-sm tw-float-right rpos-kits-report-open" href="<?= rpos_e(rpos_url('item_kits/report')) ?>"><?= rpos_icon('list-checks') ?><?= rpos_t('rpos_kits_report_open') ?></a>
    <?php endif; ?>
    <?= Table_list::dialog_link(
        rpos_url('item_kits/view'),
        \Radiance\Lang::line('item_kits_new'),
        '<span class="glyphicon glyphicon-tags">&nbsp;</span>' . rpos_t('item_kits_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

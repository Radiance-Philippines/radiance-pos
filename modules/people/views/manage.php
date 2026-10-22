<?php
/*
 * A people list (RadOSPOS views/people/manage.php): the New <person> button (and CSV Import for customers), the list
 * (modules/table) with the Delete / Email toolbar, the slide-over dialog the forms open in. The floating labels
 * (rpos-float.js, RadOSPOS's radiance-float.js) and the people helpers (rpos-people.js) are this page's own scripts.
 */
?>
<?php /* a module asset (Trongate serves modules/people/css/ at people_module/css/); it takes no ?v= query */ ?>
<link rel="stylesheet" href="<?= rpos_e(rpos_url('people_module/css/people.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-people.js') ?>" defer></script>
<div id="title_bar" class="tw-btn-toolbar phone:tw-px-2 touch:tw-h-auto">
    <?php if ($csv_import) : ?>
    <?= Table_list::dialog_link(
        rpos_url($controller_name . '/csv_import'),
        \Radiance\Lang::line('customers_import_items_csv'),
        '<span class="glyphicon glyphicon-import">&nbsp;</span>' . rpos_t('common_import_csv'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
    <?php endif; ?>
    <?= Table_list::dialog_link(
        rpos_url($controller_name . '/view'),
        \Radiance\Lang::line($controller_name . '_new'),
        '<span class="glyphicon glyphicon-user">&nbsp;</span>' . rpos_t($controller_name . '_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

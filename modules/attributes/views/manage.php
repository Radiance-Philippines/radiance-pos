<?php
/*
 * The attributes screen: the New Attribute button, the list (modules/table)
 * with its toolbar, the slide-over dialog the definition form opens in. rpos-float.js puts the form's labels into its
 * fields; rpos-catalogue.js runs the form.
 */
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-attributes.css')) ?>">
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>
<script src="<?= rpos_asset('js/rpos-catalogue.js') ?>" defer></script>

<?php if (empty($system)) : /* the system user's to change (core/Support::SYSTEM_ONLY): the rest see the list */ ?>
<p class="rpos-note rpos-system-only" role="note"><?= rpos_t('common_system_only_note') ?></p>
<?php else : ?>
<div id="title_bar" class="tw-btn-toolbar print_hide touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('attributes/view'),
        \Radiance\Lang::line('attributes_new'),
        '<span class="glyphicon glyphicon-star">&nbsp;</span>' . rpos_t('attributes_new'),
        ['submit' => \Radiance\Lang::line('common_submit')],
        'button',
        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
    ) ?>
</div>
<?php endif; ?>

<div id="table_holder">
    <?= $table_html ?>
</div>

<?= $dialog_html ?>

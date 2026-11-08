<?php
/*
 * The notices screen: the New Notice button, the list (modules/table) with its
 * Delete toolbar, the slide-over dialog the notice form opens in. rpos-float.js puts the form's labels into its fields;
 * the form's own behaviour is in rpos-home.js (loaded by the layout).
 */
?>
<script src="<?= rpos_asset('js/rpos-float.js') ?>" defer></script>

<?php if (empty($system)) : /* the system user's to write (core/Support::SYSTEM_ONLY): the rest read them */ ?>
<p class="rpos-note rpos-system-only" role="note"><?= rpos_t('common_system_only_note') ?></p>
<?php else : ?>
<div id="title_bar" class="tw-btn-toolbar print_hide touch:tw-h-auto">
    <?= Table_list::dialog_link(
        rpos_url('notices/view'),
        \Radiance\Lang::line('notices_new'),
        '<span class="glyphicon glyphicon-bullhorn">&nbsp;</span>' . rpos_t('notices_new'),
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

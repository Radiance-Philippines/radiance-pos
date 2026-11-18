<?php
/*
 * The Table list's toolbar (#toolbar, drawn inside the list's form so every field goes with every request): the areas strip
 * (chips that filter the list), then Move to area, Archive and Restore for the ticked rows, and Active / Archived / All.
 * @var string $status
 * @var string $strip the areas strip (views/mesa_strip.php)
 */
\Radiance\Lang::load('rpos_table');
$rpos_ids = "#mesa-body input[name='ids[]']:checked";
?>
<div id="toolbar">
    <?php echo $strip; ?>
    <div class="tw-float-left form-inline tw-form-inline rpos-mesa-bulk" role="toolbar">
        <?php echo str_replace('<button type="button"', '<button type="button" id="mesa-move" disabled data-rpos-needs-selection hx-include="' . rpos_e($rpos_ids) . '"', Table_list::dialog_link(rpos_url('config/mesa_move'), \Radiance\Lang::line('rpos_mesa_move'),
            rpos_icon('folder-input') . rpos_t('rpos_mesa_move'), ['submit' => \Radiance\Lang::line('rpos_mesa_move')], 'button', 'tw-btn tw-btn-sm print_hide modal-dlg')); ?>
        <button type="button" id="delete" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-archive
            hx-post="<?php echo rpos_e(rpos_url('config/archive_mesa_tables')); ?>" hx-include="<?php echo rpos_e($rpos_ids); ?>"
            hx-confirm="<?php echo rpos_t('rpos_table_confirm_archive'); ?>" hx-target="#mesa-body" hx-swap="outerHTML"
            hx-sync="#mesa-table:replace" hx-indicator="#mesa-table"><?php echo rpos_icon('archive'); ?><?php echo rpos_t('rpos_mesa_archive'); ?></button>
        <button type="button" id="restore" class="tw-btn tw-btn-sm print_hide" disabled data-rpos-needs-selection data-rpos-restore
            hx-post="<?php echo rpos_e(rpos_url('config/restore_mesa_tables')); ?>" hx-include="<?php echo rpos_e($rpos_ids); ?>"
            hx-confirm="<?php echo rpos_t('rpos_table_confirm_restore'); ?>" hx-target="#mesa-body" hx-swap="outerHTML"
            hx-sync="#mesa-table:replace" hx-indicator="#mesa-table"><?php echo rpos_icon('archive-restore'); ?><?php echo rpos_t('rpos_table_restore'); ?></button>
        <?php echo Table_list::status_control($status); ?>
    </div>
</div>

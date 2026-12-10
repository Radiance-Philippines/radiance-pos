<?php
/*
 * The areas strip (#392, T2): a chip for each active area with its number of tables (a radio group named "area", so a change
 * reloads the list narrowed to it; "All" first), then Add area, Manage areas and Add Mesa, each with its icon. Redrawn out
 * of band after an area or a table changes ($oob), keeping the chip the list is on.
 * @var list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}> $areas
 * @var int $area the area the list shows (0: all)
 * @var int $total the active tables
 * @var bool $oob
 */
$rpos_chip = static function (int $id, string $label, int $count, bool $on): string {
    return '<label class="rpos-mesa-chip"><input type="radio" name="area" value="' . ($id > 0 ? $id : '') . '"' . ($on ? ' checked' : '') . '><span>' . rpos_e($label)
        . ' <b>' . $count . '</b></span></label>';
};
?>
<div id="rpos-mesa-areas" class="rpos-mesa-areas"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <div class="rpos-mesa-chips" role="radiogroup" aria-label="<?php echo rpos_t('rpos_mesa_areas'); ?>">
        <?php echo $rpos_chip(0, \Radiance\Lang::line('rpos_mesa_all_areas'), $total, $area === 0); ?>
        <?php foreach ($areas as $rpos_a) : ?>
            <?php echo $rpos_chip($rpos_a['area_id'], $rpos_a['name'], $rpos_a['tables'], $area === $rpos_a['area_id']); ?>
        <?php endforeach; ?>
    </div>
    <div class="rpos-mesa-area-actions">
        <?php echo Table_list::dialog_link(rpos_url('config/mesa_table/0'), \Radiance\Lang::line('rpos_mesa_add'), rpos_icon('plus') . rpos_t('rpos_mesa_add'), ['submit' => \Radiance\Lang::line('rpos_mesa_save')], 'button', 'tw-btn tw-btn-primary tw-btn-sm modal-dlg'); ?>
        <?php echo Table_list::dialog_link(rpos_url('config/mesa_area/0'), \Radiance\Lang::line('rpos_mesa_area_add'), rpos_icon('folder-plus') . rpos_t('rpos_mesa_area_add'), ['submit' => \Radiance\Lang::line('rpos_mesa_save')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg'); ?>
        <?php echo Table_list::dialog_link(rpos_url('config/mesa_areas'), \Radiance\Lang::line('rpos_mesa_areas_manage'), rpos_icon('sliders-horizontal') . rpos_t('rpos_mesa_areas_manage'), [], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg'); ?>
    </div>
</div>

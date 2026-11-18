<?php
/*
 * Move to area (#392, T2), in the slide-over: the ticked tables (ids[]) into one area, last in its order.
 * POST config/move_mesa_tables.
 * @var list<int> $ids
 * @var list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}> $areas
 * @var string|null $error
 */
use RposConfig\Form;

$rpos_action = rpos_url('config/move_mesa_tables');
$rpos_options = ['' => \Radiance\Lang::line('rpos_mesa_area_pick')];
foreach ($areas as $rpos_a) {
    $rpos_options[(string) $rpos_a['area_id']] = $rpos_a['name'];
}
?>
<div id="rpos-mesa-move-wrap" class="rpos-office-form rpos-mesa-form" data-rpos-dialog-default="submit">
    <ul id="error_message_box" class="error_message_box"<?php echo $error !== null ? ' role="alert"' : ' hidden'; ?>>
        <?php if ($error !== null) : ?><li><label class="has-error" for="mesa-move-area"><?php echo rpos_e($error); ?></label></li><?php endif; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-mesa-move-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-mesa-move-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <?php foreach ($ids as $rpos_id) : ?><input type="hidden" name="ids[]" value="<?php echo (int) $rpos_id; ?>"><?php endforeach; ?>
        <fieldset>
            <p class="rpos-mesa-help"><?php echo rpos_t('rpos_mesa_move_lead', (string) count($ids)); ?></p>
            <div class="<?php echo Form::ROW . ($error !== null ? ' has-error' : ''); ?>">
                <label for="mesa-move-area" class="tw-form-label tw-col-3 required"><?php echo rpos_t('rpos_mesa_col_area'); ?></label>
                <div class="tw-col-8"><?php echo Form::select('area_id', $rpos_options, '', ['id' => 'mesa-move-area']); ?></div>
            </div>
        </fieldset>
    </form>
</div>

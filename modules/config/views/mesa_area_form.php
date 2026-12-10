<?php
/*
 * The Add area form (#392, T2), in the slide-over: one name (30 characters, one of each). Renaming, ordering and archiving
 * are in Manage areas (views/mesa_areas.php). POST config/save_mesa_area/0.
 * @var string $name
 * @var string|null $error
 */
use RposConfig\Form;
use RposConfig\Mesa;

$rpos_action = rpos_url('config/save_mesa_area/0');
?>
<div id="rpos-mesa-area-wrap" class="rpos-office-form rpos-mesa-form" data-rpos-dialog-default="submit">
    <div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>
    <ul id="error_message_box" class="error_message_box"<?php echo $error !== null ? ' role="alert"' : ' hidden'; ?>>
        <?php if ($error !== null) : ?><li><label class="has-error" for="mesa-area-name"><?php echo rpos_e($error); ?></label></li><?php endif; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-mesa-area-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-mesa-area-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <fieldset>
            <div class="<?php echo Form::ROW . ($error !== null ? ' has-error' : ''); ?>">
                <label for="mesa-area-name" class="tw-form-label tw-col-3 required"><?php echo rpos_t('rpos_mesa_area_name'); ?></label>
                <div class="tw-col-8">
                    <?php echo Form::input('name', $name, ['id' => 'mesa-area-name', 'maxlength' => (string) Mesa::NAME_MAX, 'required' => true, 'autocomplete' => 'off']); ?>
                    <p class="rpos-mesa-help"><?php echo rpos_t('rpos_mesa_area_help'); ?></p>
                </div>
            </div>
        </fieldset>
    </form>
</div>

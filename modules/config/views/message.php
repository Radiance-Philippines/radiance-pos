<?php
/*
 * Settings > Setup at settings > Mensahe (RadOSPOS views/configs/message_config.php: the SMS gateway). The password is
 * never sent to the page; blank keeps the saved one (it is required only while none is saved).
 */
use RposConfig\Form;

$rpos_has_password = $v('msg_pwd') !== '';
echo Form::open('save_message', 'message_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('message'); ?>

            <?php echo Form::text_row('config_msg_uid', 'msg_uid', $v('msg_uid'), 'tw-col-4', true, ['autocomplete' => 'off'], 'user'); ?>
            <?php echo Form::text_row('config_msg_pwd', 'msg_pwd', '', 'tw-col-4', !$rpos_has_password, ['type' => 'password', 'autocomplete' => 'new-password', 'placeholder' => $rpos_has_password ? \Radiance\Lang::line('rpos_config_password_saved') : ''], 'lock'); ?>
            <?php echo Form::text_row('config_msg_src', 'msg_src', $v('msg_src') === '' ? $v('company') : $v('msg_src'), 'tw-col-4', true, [], 'bullhorn'); ?>
            <?php echo Form::textarea_row('config_msg_msg', 'msg_msg', $v('msg_msg'), 'tw-col-4', false, ['placeholder' => \Radiance\Lang::line('config_msg_msg_placeholder')]); ?>

            <?php echo Form::submit('submit_message'); ?>
        </fieldset>
    </div>
</form>

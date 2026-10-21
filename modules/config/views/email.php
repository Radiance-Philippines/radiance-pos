<?php
/*
 * Settings > Setup at settings > Email (RadOSPOS views/configs/email_config.php). The protocol enables the fields it
 * uses. The SMTP password is never sent to the page: leave it blank to keep the saved one.
 */
use RposConfig\Form;
use RposConfig\Options;

echo Form::open('save_email', 'email_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('email'); ?>

            <?php echo Form::select_row('config_email_protocol', 'protocol', Options::PROTOCOLS, $v('protocol')); ?>
            <?php echo Form::text_row('config_email_mailpath', 'mailpath', $v('mailpath'), 'tw-col-4'); ?>
            <?php echo Form::text_row('config_email_smtp_host', 'smtp_host', $v('smtp_host')); ?>
            <?php echo Form::text_row('config_email_smtp_port', 'smtp_port', $v('smtp_port'), 'tw-col-2', false, ['inputmode' => 'numeric']); ?>
            <?php echo Form::select_row('config_email_smtp_crypto', 'smtp_crypto', Options::SMTP_CRYPTO, $v('smtp_crypto')); ?>
            <?php echo Form::text_row('config_email_smtp_timeout', 'smtp_timeout', $v('smtp_timeout'), 'tw-col-2', false, ['inputmode' => 'numeric']); ?>
            <?php echo Form::text_row('config_email_smtp_user', 'smtp_user', $v('smtp_user'), 'tw-col-4', false, ['autocomplete' => 'off'], 'user'); ?>
            <?php echo Form::text_row('config_email_smtp_pass', 'smtp_pass', '', 'tw-col-4', false, ['type' => 'password', 'autocomplete' => 'new-password', 'placeholder' => $v('smtp_pass') !== '' ? \Radiance\Lang::line('rpos_config_password_saved') : ''], 'asterisk'); ?>

            <?php echo Form::submit('submit_email'); ?>
        </fieldset>
    </div>
</form>

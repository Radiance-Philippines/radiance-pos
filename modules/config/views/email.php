<?php
/*
 * Settings > Setup at settings > Email. The protocol enables the fields it
 * uses. The SMTP password is never sent to the page: leave it blank to keep the saved one.
 * What Radiance Flow deploys for the shop (core/DeployedConfig, #393) shows as it is, greyed and "Set by Radiance"
 * ($deployed: the app_config keys it covers, $deployed_values: their values, never the password's, $deployed_from: the sender).
 * A greyed field is not posted, and a save leaves the shop's own value in the database as it was.
 */
use RposConfig\Form;
use RposConfig\Options;

$deployed = $deployed ?? [];
$deployed_values = $deployed_values ?? [];
$deployed_from = $deployed_from ?? '';
/** The field's value (the deployed one when Radiance sets it) and its attributes (greyed, "Set by Radiance") */
$d = static fn (string $key, string $value): string => isset($deployed[$key], $deployed_values[$key]) ? $deployed_values[$key] : $value;
$lock = static fn (string $key, array $attrs = []): array => isset($deployed[$key]) ? $attrs + ['disabled' => true, 'data-rpos-locked' => true] : $attrs;
$set_by = static fn (string $key): ?string => isset($deployed[$key]) ? 'rpos_config_set_by_radiance' : null;

echo Form::open('save_email', 'email_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('email'); ?>
            <?php if ($deployed !== []) : ?>
            <p class="rpos-note rpos-note-info" role="note"><?php echo rpos_t('rpos_config_set_by_radiance_note'); ?></p>
            <?php endif; ?>

            <?php echo Form::select_row('config_email_protocol', 'protocol', Options::PROTOCOLS, $d('protocol', $v('protocol')), 'tw-col-2', $lock('protocol'), $set_by('protocol')); ?>
            <?php echo Form::text_row('config_email_mailpath', 'mailpath', $v('mailpath'), 'tw-col-4'); ?>
            <?php echo Form::text_row('config_email_smtp_host', 'smtp_host', $d('smtp_host', $v('smtp_host')), 'tw-col-2', false, $lock('smtp_host'), null, null, $set_by('smtp_host')); ?>
            <?php echo Form::text_row('config_email_smtp_port', 'smtp_port', $d('smtp_port', $v('smtp_port')), 'tw-col-2', false, $lock('smtp_port', ['inputmode' => 'numeric']), null, null, $set_by('smtp_port')); ?>
            <?php echo Form::select_row('config_email_smtp_crypto', 'smtp_crypto', Options::SMTP_CRYPTO, $d('smtp_crypto', $v('smtp_crypto')), 'tw-col-2', $lock('smtp_crypto'), $set_by('smtp_crypto')); ?>
            <?php echo Form::text_row('config_email_smtp_timeout', 'smtp_timeout', $v('smtp_timeout'), 'tw-col-2', false, ['inputmode' => 'numeric']); ?>
            <?php echo Form::text_row('config_email_smtp_user', 'smtp_user', $d('smtp_user', $v('smtp_user')), 'tw-col-4', false, $lock('smtp_user', ['autocomplete' => 'off']), 'user', null, $set_by('smtp_user')); ?>
            <?php /* the password: never a value in the page, set by Radiance or the shop's own */
            echo Form::text_row('config_email_smtp_pass', 'smtp_pass', '', 'tw-col-4', false, $lock('smtp_pass', ['type' => 'password', 'autocomplete' => 'new-password', 'placeholder' => isset($deployed['smtp_pass']) ? \Radiance\Lang::line('rpos_config_set_by_radiance') : ($v('smtp_pass') !== '' ? \Radiance\Lang::line('rpos_config_password_saved') : '')]), 'asterisk', null, $set_by('smtp_pass')); ?>
            <?php if ($deployed_from !== '') : /* the sender is Radiance's too: shown, not a field to save */
                echo Form::text_row('rpos_config_email_sent_from', 'smtp_from_shown', $deployed_from, 'tw-col-4', false, ['disabled' => true, 'readonly' => true], 'envelope', null, 'rpos_config_set_by_radiance');
            endif; ?>

            <?php echo Form::submit('submit_email'); ?>
        </fieldset>
    </div>
</form>

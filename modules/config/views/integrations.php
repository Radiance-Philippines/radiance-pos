<?php
/*
 * Settings > Setup at settings > Mga integration (RadOSPOS views/configs/integrations_config.php: Mailchimp). Typing a
 * key asks Mailchimp for its lists (config/check_mailchimp_api_key) and fills the list choice.
 */
use RposConfig\Form;

$rpos_lists = $mailchimp_lists;
if ($mailchimp_list_id !== '' && !isset($rpos_lists[$mailchimp_list_id])) {
    $rpos_lists = [$mailchimp_list_id => $mailchimp_list_id] + $rpos_lists;
}
echo Form::open('save_mailchimp', 'mailchimp_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>
            <div id="integrations_header"><?php echo rpos_t('config_mailchimp_configuration'); ?></div>
            <?php echo Form::errors('integrations', []); ?>

            <?php echo Form::row(
                Form::label('config_mailchimp_api_key', 'mailchimp_api_key'),
                Form::col('tw-col-4', '<div class="input-group tw-input-group"><span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-cloud"></span></span>' . Form::input('mailchimp_api_key', $mailchimp_api_key, ['autocomplete' => 'off', 'spellcheck' => 'false', 'data-rpos-mailchimp-key' => true]) . '</div>'),
                Form::col('tw-col-1', Form::tip('config_mailchimp_tooltip', 'info-sign', 'http://eepurl.com/b9a05b'))
            ); ?>

            <?php echo Form::row(
                Form::label('config_mailchimp_lists', 'mailchimp_list_id'),
                Form::col('tw-col-4', '<div class="input-group tw-input-group"><span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-user"></span></span>' . Form::select('mailchimp_list_id', $rpos_lists, $mailchimp_list_id) . '</div>')
            ); ?>

            <?php echo Form::submit('submit_mailchimp'); ?>
        </fieldset>
    </div>
</form>

<?php
/* Settings > Impormasyon (RadOSPOS views/configs/info_config.php) */
use RposConfig\Form;

echo Form::open('save_info', 'info_config_form', true);
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('info'); ?>

            <?php echo Form::text_row('config_company', 'company', $v('company'), 'tw-col-6', true, [], 'home'); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_company_logo', 'company_logo'); ?>
                <div class="tw-col-6">
                    <?php $logo = $v('company_logo'); $oob = false; require __DIR__ . '/logo.php'; ?>
                </div>
            </div>

            <?php echo Form::textarea_row('config_address', 'address', $v('address'), 'tw-col-6', true); ?>
            <?php echo Form::text_row('config_website', 'website', $v('website'), 'tw-col-6', false, [], 'globe'); ?>
            <?php echo Form::text_row('common_email', 'email', $v('email'), 'tw-col-6', false, ['type' => 'email'], 'envelope'); ?>
            <?php echo Form::text_row('config_phone', 'phone', $v('phone'), 'tw-col-6', true, [], 'phone-alt'); ?>
            <?php echo Form::text_row('config_fax', 'fax', $v('fax'), 'tw-col-6', false, [], 'phone-alt'); ?>
            <?php echo Form::textarea_row('common_return_policy', 'return_policy', $v('return_policy'), 'tw-col-6', true); ?>

            <?php echo Form::submit('submit_info'); ?>
        </fieldset>
    </div>
</form>

<?php
/*
 * The "Cash count" block of a settings form (#94): Settings > General and the new-shop setup wizard both draw it with
 * Cashup_settings::render() and save what it posts with Cashup_settings::parse(). Two fields, named as their
 * app_config keys:
 *   rpos_cash_open_required  the tick box (a hidden '' first, so an unticked box posts '' and saves '0')
 *   rpos_cash_open_default   the default opening cash, in the shop's number format ("1,500.00"); empty = none
 * Each has one plain-words help line under it. Settings' markup and classes (RposConfig\Form), so it lines up with the
 * rows around it; a refused value is said under its field as well as in the tab's list.
 * @var bool $required
 * @var string $default_text
 * @var array<string, string> $errors
 * @var string $currency_symbol
 */
require_once dirname(__DIR__, 2) . '/config/lib/Form.php';

use RposConfig\Form;

$rpos_cash_err = static fn (string $field): string => isset($errors[$field])
    ? '<p class="rpos-config-cash-error" role="alert">' . rpos_e($errors[$field]) . '</p>' : '';
?>
<div class="rpos-config-cash" id="rpos-config-cash">
    <h4 class="rpos-config-cash-title"><?php echo rpos_t('rpos_cashups_settings_heading'); ?></h4>
    <p class="rpos-config-cash-help"><?php echo rpos_t('rpos_cashups_settings_help'); ?></p>

    <div class="<?php echo Form::ROW . (isset($errors[Cashup_settings::REQUIRED]) ? ' has-error' : ''); ?>">
        <?php echo Form::label('rpos_cashups_setting_required', Cashup_settings::REQUIRED); ?>
        <div class="tw-col-8">
            <?php echo Form::checkbox(Cashup_settings::REQUIRED, $required, ['aria-describedby' => 'rpos_cash_open_required_help'], '1'); ?>
            <p class="rpos-config-cash-note" id="rpos_cash_open_required_help"><?php echo rpos_t('rpos_cashups_setting_required_help'); ?></p>
            <?php echo $rpos_cash_err(Cashup_settings::REQUIRED); ?>
        </div>
    </div>

    <div class="<?php echo Form::ROW . (isset($errors[Cashup_settings::DEFAULT]) ? ' has-error' : ''); ?>">
        <?php echo Form::label('rpos_cashups_setting_default', Cashup_settings::DEFAULT); ?>
        <div class="tw-col-8">
            <div class="input-group tw-input-group rpos-config-cash-amount">
                <span class="tw-input-group-addon tw-input-group-addon-sm"><b><?php echo rpos_e($currency_symbol); ?></b></span>
                <?php echo Form::input(Cashup_settings::DEFAULT, $default_text, ['inputmode' => 'decimal', 'autocomplete' => 'off', 'placeholder' => '0.00', 'aria-describedby' => 'rpos_cash_open_default_help']); ?>
            </div>
            <p class="rpos-config-cash-note" id="rpos_cash_open_default_help"><?php echo rpos_t('rpos_cashups_setting_default_help'); ?></p>
            <?php echo $rpos_cash_err(Cashup_settings::DEFAULT); ?>
        </div>
    </div>
</div>

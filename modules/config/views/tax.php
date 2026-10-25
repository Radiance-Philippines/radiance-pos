<?php
/*
 * Settings > Buwis (RadOSPOS views/configs/tax_config.php): the default taxes, destination-based tax, the SC/PWD VAT
 * exemption (owner, 2026-10-21: off unless the shop ticks it), the BIR POS accreditation fields and, under them, what
 * the BIR forms need (#74: registered name, VAT or non-VAT, branch code, RDO code ...; Bir_shop), and the shop's BIR
 * machines (#86, views/machines.php: a machine's own MIN, serial no. and PTU take the place of the shop's above on
 * what it prints; the shop's stay for a shop, or a device, without a machine). As on OSPOS,
 * destination-based tax disables the default rates and "tax included", and enables the default code / category /
 * jurisdiction; a disabled field is not posted, so it keeps its value (OSPOS saved it empty).
 */
use RposConfig\Form;
use RposConfig\NumberLocale;

// to_tax_decimals(): an empty or 0 rate is shown as it is, others with the shop's tax decimals
$rpos_rate = static function (string $rate) use ($v): string {
    if ($rate === '' || (float) $rate == 0.0 || !is_numeric($rate)) {
        return $rate;
    }
    $decimals = max(0, min(4, (int) $v('tax_decimals', '2')));
    $grouping = !in_array($v('thousands_separator', '1'), ['', '0'], true);
    if (class_exists(\NumberFormatter::class) && NumberLocale::valid($v('number_locale', 'en_PH'))) {
        $fmt = new \NumberFormatter($v('number_locale', 'en_PH'), \NumberFormatter::DECIMAL);
        $fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
        $fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
        if (!$grouping) {
            $fmt->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        }

        return (string) $fmt->format((float) $rate);
    }

    return number_format((float) $rate, $decimals, '.', $grouping ? ',' : '');
};
$rpos_tax_row = static function (string $n) use ($v, $rpos_rate): string {
    // OSPOS: config->item() is NULL (not false) for a missing key, so its items_sales_tax_n fallback never shows
    $name = $v('default_tax_' . $n . '_name');

    return Form::row(
        Form::label('config_default_tax_rate_' . $n, 'default_tax_' . $n . '_rate'),
        Form::col('tw-col-2', Form::input('default_tax_' . $n . '_name', $name, ['aria-label' => \Radiance\Lang::line('config_default_tax_rate_' . $n)])),
        '<div class="tw-col-1 input-group tw-input-group">'
            . Form::input('default_tax_' . $n . '_rate', $rpos_rate($v('default_tax_' . $n . '_rate')), ['inputmode' => 'decimal', 'aria-label' => \Radiance\Lang::line('config_default_tax_rate_' . $n) . ' %'])
            . '<span class="tw-input-group-addon tw-input-group-addon-sm">%</span></div>'
    );
};

echo Form::open('save_tax', 'tax_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('tax'); ?>

            <?php echo Form::text_row('config_tax_id', 'tax_id', $v('tax_id')); ?>
            <?php echo Form::checkbox_row('config_tax_included', 'tax_included', $v('tax_included') === '1', null, 'tw-col-2'); ?>
            <?php // RadOSPOS tax_config.php: the box, then the (i) itself (no label around it, unlike the other tabs' rows) ?>
            <?php echo Form::row(Form::label('config_sc_pwd_vat_exempt', 'sc_pwd_vat_exempt'), Form::col('tw-col-2', Form::checkbox('sc_pwd_vat_exempt', $v('sc_pwd_vat_exempt') === '1') . "\n"
                . '<span class="glyphicon glyphicon-info-sign" data-toggle="tooltip" data-placement="right" tabindex="0" role="img" aria-label="' . rpos_t('config_sc_pwd_vat_exempt_tooltip') . '" title="' . rpos_t('config_sc_pwd_vat_exempt_tooltip') . '"></span>')); ?>

            <?php echo $rpos_tax_row('1'); ?>
            <?php echo $rpos_tax_row('2'); ?>

            <?php echo Form::checkbox_row('config_use_destination_based_tax', 'use_destination_based_tax', $v('use_destination_based_tax') === '1', null, 'tw-col-2'); ?>

            <?php echo Form::select_row('config_default_tax_code', 'default_tax_code', $tax_codes, $v('default_tax_code')); ?>
            <?php echo Form::select_row('config_default_tax_category', 'default_tax_category', $tax_categories, $v('default_tax_category')); ?>
            <?php echo Form::select_row('config_default_tax_jurisdiction', 'default_tax_jurisdiction', $tax_jurisdictions, $v('default_tax_jurisdiction')); ?>

            <?php echo Form::text_row('config_provider_name', 'provider_name', $v('provider_name'), 'tw-col-3'); ?>
            <?php echo Form::textarea_row('config_provider_address', 'provider_address', $v('provider_address'), 'tw-col-3'); ?>
            <?php foreach (['provider_tin', 'provider_accreditation', 'provider_issue_date', 'provider_expire_date', 'provider_ptu_no', 'business_tin', 'business_min', 'business_sn'] as $rpos_key) : ?>
                <?php echo Form::text_row('config_' . $rpos_key, $rpos_key, $v($rpos_key), 'tw-col-3'); ?>
            <?php endforeach; ?>

            <?php // the BIR forms (#74, Reports > BIR): what they print that the receipt settings above do not hold ?>
            <div class="rpos-config-bir" id="rpos-config-bir">
                <h4 class="rpos-config-bir-title"><?php echo rpos_t('rpos_bir_settings_heading'); ?></h4>
                <p class="rpos-config-bir-help"><?php echo rpos_t('rpos_bir_settings_help'); ?></p>
                <?php echo Form::text_row('rpos_bir_setting_registered_name', 'bir_registered_name', $v('bir_registered_name'), 'tw-col-3', false, ['placeholder' => $v('company')]); ?>
                <?php echo Form::select_row('rpos_bir_setting_vat_status', 'bir_vat_status', array_map(static fn (string $k): string => \Radiance\Lang::line($k), Bir_shop::VAT_STATUSES), $v('bir_vat_status'), 'tw-col-3'); ?>
                <?php echo Form::text_row('rpos_bir_setting_branch_code', 'bir_branch_code', $v('bir_branch_code'), 'tw-col-2', false, ['inputmode' => 'numeric', 'maxlength' => '5', 'placeholder' => '00000']); ?>
                <?php echo Form::text_row('rpos_bir_setting_rdo_code', 'bir_rdo_code', $v('bir_rdo_code'), 'tw-col-2', false, ['maxlength' => '4']); ?>
                <?php echo Form::text_row('rpos_bir_setting_zip_code', 'bir_zip_code', $v('bir_zip_code'), 'tw-col-2', false, ['inputmode' => 'numeric', 'maxlength' => '4']); ?>
                <?php echo Form::select_row('rpos_bir_setting_taxpayer_class', 'bir_taxpayer_class', array_map(static fn (string $k): string => \Radiance\Lang::line($k), Bir_shop::CLASSES), $v('bir_taxpayer_class'), 'tw-col-3'); ?>
                <?php echo Form::select_row('rpos_bir_setting_income_tax', 'bir_income_tax_option', array_map(static fn (string $k): string => \Radiance\Lang::line($k), Bir_shop::INCOME_TAX), $v('bir_income_tax_option'), 'tw-col-3'); ?>
                <?php echo Form::text_row('rpos_bir_setting_terminal_no', 'bir_terminal_no', $v('bir_terminal_no'), 'tw-col-2'); ?>
                <?php echo Form::text_row('rpos_bir_setting_ptu_date', 'bir_ptu_date', $v('bir_ptu_date'), 'tw-col-2'); ?>
                <?php echo Form::checkbox_row('rpos_bir_setting_twa', 'bir_twa', $v('bir_twa') === '1', 'rpos_bir_setting_twa_tooltip', 'tw-col-2'); ?>
                <?php echo Form::text_row('rpos_bir_setting_twa_since', 'bir_twa_since', $v('bir_twa_since'), 'tw-col-2', false, ['type' => 'date']); ?>
                <?php echo Form::text_row('rpos_bir_setting_signatory_name', 'bir_signatory_name', $v('bir_signatory_name'), 'tw-col-3'); ?>
                <?php echo Form::text_row('rpos_bir_setting_signatory_title', 'bir_signatory_title', $v('bir_signatory_title'), 'tw-col-3'); ?>
                <?php echo Form::text_row('rpos_bir_setting_signatory_tin', 'bir_signatory_tin', $v('bir_signatory_tin'), 'tw-col-3'); ?>
                <?php echo Form::select_row('rpos_bir_setting_inventory_method', 'bir_inventory_method', array_map(static fn (string $k): string => \Radiance\Lang::line($k), Bir_shop::METHODS), $v('bir_inventory_method'), 'tw-col-3'); ?>

                <?php // the shop's BIR machines (#86): each with its own MIN, PTU and counters, set on the device that is it ?>
                <?php $oob = false; require __DIR__ . '/machines.php'; ?>
            </div>

            <?php echo Form::submit('submit_tax'); ?>
        </fieldset>
    </div>
</form>

<?php
/*
 * Settings > Buwis (RadOSPOS views/configs/tax_config.php): the default taxes, destination-based tax, the SC/PWD VAT
 * exemption (owner, 2026-10-21: off unless the shop ticks it) and the BIR POS accreditation fields. As on OSPOS,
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

            <?php echo Form::submit('submit_tax'); ?>
        </fieldset>
    </div>
</form>

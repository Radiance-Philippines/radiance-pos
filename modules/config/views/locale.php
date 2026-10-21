<?php
/*
 * Settings > Wika at rehiyon (RadOSPOS views/configs/locale_config.php). The language list preselects the shop's stored
 * language (register C-057: OSPOS showed English on a Taglish shop and saving switched it). Changing the locale, the
 * symbol, the code or the separator asks config/check_number_locale for the example (OSPOS ajax_check_number_locale).
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_digits = static fn (int $from, int $to): array => array_combine(array_map('strval', range($from, $to)), array_map('strval', range($from, $to)));
$rpos_timezone = $v('timezone') !== '' ? $v('timezone') : date_default_timezone_get();
// a zone the shop saved that the list lacks stays chosen, so saving the tab does not move the shop's clock
$rpos_timezones = Options::timezones();
if (!isset($rpos_timezones[$rpos_timezone])) {
    $rpos_timezones = [$rpos_timezone => $rpos_timezone] + $rpos_timezones;
}

echo Form::open('save_locale', 'locale_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('locale'); ?>

            <div class="<?php echo Form::ROW; ?>">
                <?php echo Form::label('config_number_locale', 'number_locale'); ?>
                <div class="tw-row mobile:tw-mx-0">
                    <div class="tw-col-1">
                        <?php echo Form::input('number_locale', $v('number_locale'), ['data-rpos-number-locale' => true, 'autocapitalize' => 'off', 'spellcheck' => 'false']); ?>
                        <input type="hidden" name="save_number_locale" value="<?php echo rpos_e($v('number_locale')); ?>">
                    </div>
                    <div class="tw-col-2">
                        <label class="tw-form-label rpos-tip">
                            <a href="https://github.com/opensourcepos/opensourcepos/wiki/Localisation-support" target="_blank" rel="noopener"><span class="glyphicon glyphicon-info-sign" data-toggle="tooltip" data-placement="right" tabindex="0" role="img" aria-label="<?php echo rpos_t('config_number_locale_tooltip'); ?>" title="<?php echo rpos_t('config_number_locale_tooltip'); ?>"></span></a>
                            <span id="number_locale_example">&nbsp;&nbsp;<?php echo rpos_e($example); ?></span>
                        </label>
                    </div>
                </div>
            </div>

            <?php echo Form::checkbox_row('config_thousands_separator', 'thousands_separator', !in_array($v('thousands_separator', '1'), ['', '0'], true), null, 'tw-col-2'); ?>
            <?php echo Form::text_row('config_currency_symbol', 'currency_symbol', $v('currency_symbol'), 'tw-col-1', false, ['class' => 'tw-input tw-input-sm number_locale']); ?>
            <?php echo Form::text_row('config_currency_code', 'currency_code', $v('currency_code'), 'tw-col-1', false, ['class' => 'tw-input tw-input-sm number_locale']); ?>
            <?php echo Form::select_row('config_currency_decimals', 'currency_decimals', $rpos_digits(0, 2), $v('currency_decimals')); ?>
            <?php echo Form::select_row('config_tax_decimals', 'tax_decimals', $rpos_digits(0, 4), $v('tax_decimals')); ?>
            <?php echo Form::select_row('config_quantity_decimals', 'quantity_decimals', $rpos_digits(0, 3), $v('quantity_decimals')); ?>

            <?php echo Form::row(
                Form::label('config_cash_decimals', 'cash_decimals'),
                Form::col('tw-col-2', Form::select('cash_decimals', $rpos_digits(-1, 2), $v('cash_decimals'))),
                Form::col('tw-col-1', Form::tip('config_cash_decimals_tooltip'))
            ); ?>

            <?php echo Form::select_row('config_cash_rounding', 'cash_rounding_code', Options::rounding(), $v('cash_rounding_code')); ?>
            <?php echo Form::select_row('config_payment_options_order', 'payment_options_order', Options::payment_orders(), $v('payment_options_order'), 'tw-col-4'); ?>

            <?php echo Form::row(
                Form::label('config_country_codes', 'country_codes'),
                Form::col('tw-col-1', Form::input('country_codes', $v('country_codes'))),
                Form::col('tw-col-1', Form::tip('config_country_codes_tooltip', 'info-sign', 'http://wiki.openstreetmap.org/wiki/Nominatim/Country_Codes'))
            ); ?>

            <?php echo Form::select_row('config_language', 'language', Options::LANGUAGES, Options::language_choice($v('language_code', 'en-US'), $v('language', 'english')), 'tw-col-4'); ?>
            <?php echo Form::select_row('config_timezone', 'timezone', $rpos_timezones, $rpos_timezone, 'tw-col-4'); ?>

            <?php echo Form::row(
                Form::label('config_datetimeformat', 'dateformat'),
                Form::col('tw-col-sm-2', Form::select('dateformat', Options::DATEFORMATS, $v('dateformat'), ['aria-label' => \Radiance\Lang::line('config_datetimeformat')])),
                Form::col('tw-col-sm-2', Form::select('timeformat', Options::TIMEFORMATS, $v('timeformat'), ['aria-label' => \Radiance\Lang::line('config_datetimeformat')]))
            ); ?>

            <?php echo Form::checkbox_row('config_date_or_time_format', 'date_or_time_format', !in_array($v('date_or_time_format'), ['', '0'], true), null, 'tw-col-2'); ?>
            <?php echo Form::select_row('config_financial_year', 'financial_year', Options::financial_years(), $v('financial_year')); ?>

            <?php echo Form::submit('submit_locale'); ?>
        </fieldset>
    </div>
</form>

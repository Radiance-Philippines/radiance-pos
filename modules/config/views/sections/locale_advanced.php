<?php
/*
 * "Advanced: number format and currency" (#90; Settings > Wika at rehiyon, collapsed): OSPOS's free-text number
 * locale (en_PH) with its link to OSPOS's wiki and the example beside it (changing the locale, the symbol, the code
 * or the separator asks config/check_number_locale, as OSPOS's ajax_check_number_locale), the currency symbol and
 * code, tax and quantity decimals, and the country codes. Unchanged in behaviour.
 */
use RposConfig\Form;

$rpos_digits = static fn (int $from, int $to): array => array_combine(array_map('strval', range($from, $to)), array_map('strval', range($from, $to)));

$rpos_body = '<div class="' . Form::ROW . '">'
    . Form::label('config_number_locale', 'number_locale')
    . '<div class="tw-row mobile:tw-mx-0">'
    . '<div class="tw-col-1">'
    . Form::input('number_locale', $v('number_locale'), ['data-rpos-number-locale' => true, 'autocapitalize' => 'off', 'spellcheck' => 'false', 'aria-describedby' => 'number_locale_help'])
    . '<input type="hidden" name="save_number_locale" value="' . rpos_e($v('number_locale')) . '">'
    . '</div>'
    . '<div class="tw-col-2">'
    . '<label class="tw-form-label rpos-tip">'
    . '<a href="https://github.com/opensourcepos/opensourcepos/wiki/Localisation-support" target="_blank" rel="noopener"><span class="glyphicon glyphicon-info-sign" data-toggle="tooltip" data-placement="right" tabindex="0" role="img" aria-label="' . rpos_t('config_number_locale_tooltip') . '" title="' . rpos_t('config_number_locale_tooltip') . '"></span></a>'
    . '<span id="number_locale_example">&nbsp;&nbsp;' . rpos_e((string) ($example ?? '')) . '</span>'
    . '</label>'
    . '</div>'
    . '</div>'
    . Form::col('tw-col-6 rpos-help-col', Form::help('rpos_setup_help_number_locale', 'number_locale'))
    . '</div>'
    . Form::checkbox_row('config_thousands_separator', 'thousands_separator', !in_array($v('thousands_separator', '1'), ['', '0'], true), null, 'tw-col-6', help: 'rpos_setup_help_thousands_separator')
    . Form::text_row('config_currency_symbol', 'currency_symbol', $v('currency_symbol'), 'tw-col-1', false, ['class' => 'tw-input tw-input-sm number_locale'], help: 'rpos_setup_help_currency_symbol')
    . Form::text_row('config_currency_code', 'currency_code', $v('currency_code'), 'tw-col-1', false, ['class' => 'tw-input tw-input-sm number_locale'], help: 'rpos_setup_help_currency_code')
    . Form::select_row('config_tax_decimals', 'tax_decimals', Form::keep($rpos_digits(0, 4), $v('tax_decimals')), $v('tax_decimals'), 'tw-col-2', help: 'rpos_setup_help_tax_decimals')
    . Form::select_row('config_quantity_decimals', 'quantity_decimals', Form::keep($rpos_digits(0, 3), $v('quantity_decimals')), $v('quantity_decimals'), 'tw-col-2', help: 'rpos_setup_help_quantity_decimals')
    . Form::text_row('config_country_codes', 'country_codes', $v('country_codes'), 'tw-col-1', false, ['autocapitalize' => 'off'], help: 'rpos_setup_help_country_codes');

echo Form::section('locale_advanced', 'rpos_setup_locale_advanced', 'rpos_setup_locale_advanced_intro', $rpos_body, false);

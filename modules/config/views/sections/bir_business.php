<?php
/*
 * "Your business with BIR" (#89; Settings > Buwis, and the setup wizard's BIR step, #91): the shop as its BIR
 * Certificate of Registration (Form 2303) names it, each field with where to find it. The TIN line BIR's documents
 * print is shown as it is typed (public/js/rpos-config.js keeps it current). Reads $v / $c (the settings).
 */
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Form;

$rpos_choices = static fn (array $keys): array => array_map(static fn (string $k): string => Lang::line($k), $keys);
$rpos_tin_line = Checks::tin_line($c);
$rpos_preview = '<p class="rpos-preview" id="rpos_tin_preview" data-rpos-tin-preview'
    . ' data-rpos-vat="VAT REG TIN" data-rpos-non-vat="NON-VAT REG TIN" data-rpos-none="TIN" aria-live="polite">'
    . '<span>' . rpos_t('rpos_setup_tin_prints_as') . '</span> <strong data-rpos-tin-line>' . ($rpos_tin_line !== '' ? rpos_e($rpos_tin_line) : '—') . '</strong></p>';
$rpos_trade = $v('company') !== ''
    ? rpos_e($v('company'))
    : '<span class="rpos-muted">' . rpos_t('rpos_setup_not_typed') . '</span>';
$rpos_trade .= ' <a href="' . rpos_e(rpos_url('config/tab/info')) . '" class="rpos-shown-link">' . rpos_t('rpos_setup_change_in_info') . '</a>';

$rpos_body = Form::text_row('rpos_bir_setting_registered_name', 'bir_registered_name', $v('bir_registered_name'), 'tw-col-6', false, ['placeholder' => $v('company'), 'autocomplete' => 'organization'], help: 'rpos_setup_help_registered_name')
    . Form::shown_row('rpos_setup_trade_name', 'rpos_trade_name', $rpos_trade, 'rpos_setup_help_trade_name')
    . Form::text_row('config_business_tin', 'business_tin', $v('business_tin'), 'tw-col-3', false, ['inputmode' => 'numeric', 'autocomplete' => 'off', 'placeholder' => '000-000-000-00000', 'maxlength' => '20', 'data-rpos-tin' => true], help: 'rpos_setup_help_business_tin')
    . Form::text_row('rpos_bir_setting_branch_code', 'bir_branch_code', $v('bir_branch_code'), 'tw-col-2', false, ['inputmode' => 'numeric', 'maxlength' => '5', 'placeholder' => '00000', 'data-rpos-tin-branch' => true], help: 'rpos_setup_help_branch_code', after: $rpos_preview)
    . Form::text_row('config_tax_id', 'tax_id', $v('tax_id'), 'tw-col-3', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_tax_id')
    . Form::text_row('rpos_bir_setting_rdo_code', 'bir_rdo_code', $v('bir_rdo_code'), 'tw-col-2', false, ['maxlength' => '4', 'autocapitalize' => 'characters'], help: 'rpos_setup_help_rdo_code')
    . Form::text_row('rpos_bir_setting_zip_code', 'bir_zip_code', $v('bir_zip_code'), 'tw-col-2', false, ['inputmode' => 'numeric', 'maxlength' => '4', 'autocomplete' => 'postal-code'], help: 'rpos_setup_help_zip_code')
    . Form::select_row('rpos_bir_setting_vat_status', 'bir_vat_status', $rpos_choices(Bir_shop::VAT_STATUSES), $v('bir_vat_status'), 'tw-col-3', ['data-rpos-vat-status' => true], help: 'rpos_setup_help_vat_status',
        after: Form::choices('bir_vat_status', [
            Lang::line('rpos_bir_vat_registered') => 'rpos_setup_choice_vat',
            Lang::line('rpos_bir_non_vat') => 'rpos_setup_choice_non_vat',
            Lang::line('rpos_bir_not_set') => 'rpos_setup_choice_vat_not_set',
        ]))
    . Form::select_row('rpos_bir_setting_taxpayer_class', 'bir_taxpayer_class', $rpos_choices(Bir_shop::CLASSES), $v('bir_taxpayer_class'), 'tw-col-3', help: 'rpos_setup_help_taxpayer_class')
    . Form::checkbox_row('rpos_bir_setting_twa', 'bir_twa', $v('bir_twa') === '1', null, 'tw-col-6', help: 'rpos_bir_setting_twa_tooltip')
    . Form::text_row('rpos_bir_setting_twa_since', 'bir_twa_since', $v('bir_twa_since'), 'tw-col-2', false, ['type' => 'date'], help: 'rpos_setup_help_twa_since');

echo Form::section('bir_business', 'rpos_setup_bir_business', 'rpos_setup_bir_business_intro', $rpos_body);

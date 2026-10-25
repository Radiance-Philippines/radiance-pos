<?php
/*
 * "Advanced: OSPOS's tax engine" (#89; Settings > Buwis, collapsed): RadOSPOS tax_config.php's generic fields, unchanged
 * in behaviour: Tax 1 / Tax 2 (a new item's own taxes), destination-based tax and its default tax code / category /
 * jurisdiction. As on OSPOS, destination-based tax disables the rates and "prices include VAT", and enables the
 * default code / category / jurisdiction (rpos-config.js); a disabled field is not posted, so it keeps its value.
 * Reads $lists (tax_codes, tax_categories, jurisdictions: Store::tax_*_options).
 */
use RposConfig\Form;
use RposConfig\NumberLocale;

// to_tax_decimals(): an empty or 0 rate is shown as it is, others with the shop's tax decimals
$rpos_rate = static function (string $rate) use ($v): string {
    if ($rate === '' || !is_numeric($rate) || (float) $rate == 0.0) {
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
    $help = 'default_tax_' . $n . '_rate_help';

    return Form::row(
        Form::label('config_default_tax_rate_' . $n, 'default_tax_' . $n . '_rate'),
        Form::col('tw-col-2', Form::input('default_tax_' . $n . '_name', $name, ['aria-label' => \Radiance\Lang::line('config_default_tax_rate_' . $n), 'aria-describedby' => $help])),
        '<div class="tw-col-1 input-group tw-input-group">'
            . Form::input('default_tax_' . $n . '_rate', $rpos_rate($v('default_tax_' . $n . '_rate')), ['inputmode' => 'decimal', 'aria-label' => \Radiance\Lang::line('config_default_tax_rate_' . $n) . ' %', 'aria-describedby' => $help])
            . '<span class="tw-input-group-addon tw-input-group-addon-sm">%</span></div>',
        Form::col('tw-col-6 rpos-help-col', Form::help($n === '1' ? 'rpos_setup_help_default_tax_1' : 'rpos_setup_help_default_tax_2', 'default_tax_' . $n . '_rate'))
    );
};

$rpos_body = $rpos_tax_row('1')
    . $rpos_tax_row('2')
    . Form::checkbox_row('config_use_destination_based_tax', 'use_destination_based_tax', $v('use_destination_based_tax') === '1', null, 'tw-col-6', help: 'rpos_setup_help_destination_tax')
    . Form::select_row('config_default_tax_code', 'default_tax_code', $lists['tax_codes'] ?? [], $v('default_tax_code'), 'tw-col-3', help: 'rpos_setup_help_default_tax_code')
    . Form::select_row('config_default_tax_category', 'default_tax_category', $lists['tax_categories'] ?? [], $v('default_tax_category'), 'tw-col-3', help: 'rpos_setup_help_default_tax_category')
    . Form::select_row('config_default_tax_jurisdiction', 'default_tax_jurisdiction', $lists['jurisdictions'] ?? [], $v('default_tax_jurisdiction'), 'tw-col-3', help: 'rpos_setup_help_default_tax_jurisdiction');

echo Form::section('tax_advanced', 'rpos_setup_tax_advanced', 'rpos_setup_tax_advanced_intro', $rpos_body, false);

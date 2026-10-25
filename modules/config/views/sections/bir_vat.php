<?php
/*
 * "VAT and SC/PWD discounts" (#89; Settings > Buwis, and the setup wizard's VAT step, #91). How tax is charged now,
 * read from the shop's taxes ($vat: Store::vat_facts), then what the VAT registration means: a VAT-registered shop's
 * "prices include VAT" and the SC/PWD VAT exemption (on by default, migrations/0008); a non-VAT shop is told plainly
 * that no VAT may be charged. The blocks follow the VAT registration chosen (rpos-config.js, data-rpos-vat-shows);
 * hidden fields are still posted, so they keep their values. With destination-based tax (Advanced) "prices include
 * VAT" is the tax jurisdiction's, so the box is disabled and not posted (as OSPOS's tax_config.php).
 */
use RposConfig\Checks;
use RposConfig\Form;

$rpos_status = $v('bir_vat_status');
$rpos_destination = in_array($v('use_destination_based_tax'), ['1', 'use_destination_based_tax'], true);
$rpos_now = '';
if (isset($vat) && is_array($vat)) {
    $rpos_now = '<ul class="rpos-summary">';
    foreach (Checks::summary($vat) as $rpos_line) {
        $rpos_now .= '<li>' . rpos_e($rpos_line) . '</li>';
    }
    $rpos_now .= '</ul>';
}
$rpos_shows = static fn (string $status): string => ' data-rpos-vat-shows="' . $status . '"' . ($rpos_status === $status ? '' : ' hidden');

$rpos_body = ($rpos_now !== '' ? Form::shown_row('rpos_setup_vat_now', 'rpos_vat_now', $rpos_now, 'rpos_setup_help_vat_now') : '')
    . '<div class="rpos-vat-block"' . $rpos_shows('vat') . '>'
    . '<p class="rpos-note rpos-note-ok">' . rpos_t('rpos_setup_vat_rule') . '</p>'
    . Form::checkbox_row('rpos_setup_tax_included', 'tax_included', $v('tax_included') === '1', null, 'tw-col-6', help: $rpos_destination ? 'rpos_setup_help_tax_included_destination' : 'rpos_setup_help_tax_included', attrs: $rpos_destination ? ['disabled' => true] : [])
    . Form::checkbox_row('config_sc_pwd_vat_exempt', 'sc_pwd_vat_exempt', $v('sc_pwd_vat_exempt') === '1', null, 'tw-col-6', help: 'rpos_setup_help_sc_pwd_vat_exempt')
    . '</div>'
    . '<div class="rpos-vat-block"' . $rpos_shows('non_vat') . '>'
    . '<p class="rpos-note rpos-note-danger">' . rpos_t('rpos_setup_non_vat_rule') . '</p>'
    . '<p class="rpos-note">' . rpos_t('rpos_setup_non_vat_sc_pwd') . '</p>'
    . '</div>'
    . '<div class="rpos-vat-block"' . $rpos_shows('') . '>'
    . '<p class="rpos-note rpos-note-warn">' . rpos_t('rpos_setup_vat_choose_first') . '</p>'
    . '</div>';

echo Form::section('bir_vat', 'rpos_setup_bir_vat', 'rpos_setup_bir_vat_intro', $rpos_body);

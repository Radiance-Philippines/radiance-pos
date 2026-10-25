<?php
/*
 * "The cash drawer" (owner, 2026-10-25: "we should make the opening cash before operating.", the setup's cash step):
 * whether the opening cash is counted before the first sale, and the usual opening amount. The two settings are the
 * opening-cash feature's own (#94: rpos_cash_open_required '1' on, rpos_cash_open_default in centavos, '' none); this
 * one small part is swapped for that feature's settings part when they meet. Saved by Rules::section('cash_open').
 */
use RposConfig\Form;

$rpos_default = $v('rpos_cash_open_default');
$rpos_shown = ctype_digit($rpos_default) ? number_format((int) $rpos_default / 100, 2, '.', '') : $rpos_default;

$rpos_body = Form::checkbox_row('rpos_setup_cash_open_required', 'rpos_cash_open_required', $v('rpos_cash_open_required') === '1', null, 'tw-col-6', help: 'rpos_setup_help_cash_open_required')
    . Form::text_row('rpos_setup_cash_open_default', 'rpos_cash_open_default', $rpos_shown, 'tw-col-3', false, ['inputmode' => 'decimal', 'placeholder' => '0.00', 'autocomplete' => 'off'], null, null, help: 'rpos_setup_help_cash_open_default');

echo Form::section('cash_open', 'rpos_setup_cash_open', 'rpos_setup_cash_open_intro', $rpos_body);

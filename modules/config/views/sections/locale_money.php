<?php
/*
 * "Peso and rounding" (#90; Settings > Wika at rehiyon): money as the shop shows it (the number format and currency
 * themselves are under Advanced), the peso's decimals and cash rounding, each choice with an example. Reads $example
 * (NumberLocale::example of the stored format).
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_digits = static fn (int $from, int $to): array => array_combine(array_map('strval', range($from, $to)), array_map('strval', range($from, $to)));
$rpos_cash = [
    '-1' => \Radiance\Lang::line('rpos_setup_cash_decimals_tens'),
    '0' => \Radiance\Lang::line('rpos_setup_cash_decimals_peso'),
    '1' => \Radiance\Lang::line('rpos_setup_cash_decimals_ten_centavos'),
    '2' => \Radiance\Lang::line('rpos_setup_cash_decimals_centavo'),
];
$rpos_rounding = Options::rounding();

$rpos_body = Form::shown_row('rpos_setup_money_shown', 'rpos_money_shown', '<strong>' . rpos_e((string) ($example ?? '')) . '</strong>', 'rpos_setup_help_money_shown')
    . Form::select_row('config_currency_decimals', 'currency_decimals', Form::keep($rpos_digits(0, 2), $v('currency_decimals')), $v('currency_decimals'), 'tw-col-2', help: 'rpos_setup_help_currency_decimals')
    . Form::select_row('config_cash_decimals', 'cash_decimals', Form::keep($rpos_cash, $v('cash_decimals')), $v('cash_decimals'), 'tw-col-3', help: 'rpos_setup_help_cash_decimals')
    . Form::select_row('config_cash_rounding', 'cash_rounding_code', Form::keep($rpos_rounding, $v('cash_rounding_code')), $v('cash_rounding_code'), 'tw-col-3', help: 'rpos_setup_help_cash_rounding',
        after: Form::choices('cash_rounding_code', [
            $rpos_rounding[1] => 'rpos_setup_choice_round_half_up',
            $rpos_rounding[2] => 'rpos_setup_choice_round_half_down',
            $rpos_rounding[3] => 'rpos_setup_choice_round_half_even',
            $rpos_rounding[4] => 'rpos_setup_choice_round_half_odd',
            $rpos_rounding[5] => 'rpos_setup_choice_round_up',
            $rpos_rounding[6] => 'rpos_setup_choice_round_down',
            $rpos_rounding[7] => 'rpos_setup_choice_round_half_five',
        ]));

echo Form::section('locale_money', 'rpos_setup_locale_money', 'rpos_setup_locale_money_intro', $rpos_body);

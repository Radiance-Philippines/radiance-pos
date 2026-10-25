<?php
/*
 * "Payments at the register" (#90; Settings > Wika at rehiyon): OSPOS's payment_options_order, the stored keys kept
 * (cashgcash: RadOSPOS's Cash / GCash, register C-001). It decides WHICH payment types the register offers, not only
 * their order (Sales::payment_options): Cash / GCash offers no cards; the others offer Cash, Debit Card and Credit
 * Card, no GCash. Gift Card, Withholding Tax (#84) and Reward Points follow on their own rules.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_orders = Options::payment_orders();

echo Form::section('locale_payments', 'rpos_setup_locale_payments', null,
    Form::select_row('config_payment_options_order', 'payment_options_order', Form::keep($rpos_orders, $v('payment_options_order')), $v('payment_options_order'), 'tw-col-4', help: 'rpos_setup_help_payment_options_order',
        after: Form::choices('payment_options_order', [
            $rpos_orders['cashgcash'] => 'rpos_setup_choice_pay_cashgcash',
            $rpos_orders['cashdebitcredit'] => 'rpos_setup_choice_pay_cards',
            $rpos_orders['debitcreditcash'] . ', ' . $rpos_orders['debitcashcredit'] . ', ' . $rpos_orders['creditdebitcash'] . ', ' . $rpos_orders['creditcashdebit'] => 'rpos_setup_choice_pay_cards_first',
        ])));

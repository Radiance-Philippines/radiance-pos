<?php
/*
 * "The receipt" (#91; Settings > Resibo's template and Impormasyon's bottom message, the setup wizard's receipt step):
 * which receipt the register prints, each template said plainly (only the BIR one is a BIR invoice), and the message
 * at its bottom. The BIR receipt can be chosen only with the TIN, VAT registration, MIN, serial no. and PTU no. it
 * prints (Checks: a refusal).
 */
use Radiance\Lang;
use RposConfig\Form;
use RposConfig\Options;

$rpos_templates = Options::receipt_templates();

$rpos_body = Form::select_row('config_receipt_template', 'receipt_template', Form::keep($rpos_templates, $v('receipt_template')), $v('receipt_template'), 'tw-col-4', help: 'rpos_setup_help_receipt_template',
        after: Form::choices('receipt_template', [
            Lang::line('config_receipt_bir') => 'rpos_setup_choice_receipt_bir',
            Lang::line('config_receipt_default') => 'rpos_setup_choice_receipt_default',
            Lang::line('config_receipt_short') => 'rpos_setup_choice_receipt_short',
            Lang::line('config_receipt_tablet_long') . ', ' . Lang::line('config_receipt_tablet_short') => 'rpos_setup_choice_receipt_tablet',
        ]))
    . Form::textarea_row('common_return_policy', 'return_policy', $v('return_policy'), 'tw-col-6', true, ['rows' => '3'], help: 'rpos_setup_help_return_policy');

echo Form::section('receipt_basics', 'rpos_setup_receipt_basics', 'rpos_setup_receipt_basics_intro', $rpos_body);

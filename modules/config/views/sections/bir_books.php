<?php
/*
 * "Books and returns" (#89; Settings > Buwis): what Reports > BIR prints on the forms and lists the shop signs or
 * files. The inventory valuation method says what each method means and what the POS itself does (owner, 2026-10-25:
 * "paraan ng pag kuwenta ng stock?? ano to? … para saan ano ginagawa ng bawat isang option"): the BIR inventory list
 * multiplies the stock by each item's cost price today, the cost of its latest receiving (DECISIONS "Inventory list";
 * receiving overwrites the cost, CUSTOMIZATIONS C-016).
 */
use Radiance\Lang;
use RposConfig\Form;

$rpos_choices = static fn (array $keys): array => array_map(static fn (string $k): string => Lang::line($k), $keys);

$rpos_body = Form::text_row('rpos_bir_setting_signatory_name', 'bir_signatory_name', $v('bir_signatory_name'), 'tw-col-6', false, ['autocomplete' => 'name'], help: 'rpos_setup_help_signatory_name')
    . Form::text_row('rpos_bir_setting_signatory_title', 'bir_signatory_title', $v('bir_signatory_title'), 'tw-col-3', false, [], help: 'rpos_setup_help_signatory_title')
    . Form::text_row('rpos_bir_setting_signatory_tin', 'bir_signatory_tin', $v('bir_signatory_tin'), 'tw-col-3', false, ['inputmode' => 'numeric', 'autocomplete' => 'off', 'placeholder' => '000-000-000-00000'], help: 'rpos_setup_help_signatory_tin')
    . Form::select_row('rpos_bir_setting_inventory_method', 'bir_inventory_method', $rpos_choices(Bir_shop::METHODS), $v('bir_inventory_method'), 'tw-col-3', help: 'rpos_setup_help_inventory_method',
        after: Form::choices('bir_inventory_method', [
            Lang::line('rpos_bir_method_weighted_average') => 'rpos_setup_choice_method_weighted_average',
            Lang::line('rpos_bir_method_fifo') => 'rpos_setup_choice_method_fifo',
            Lang::line('rpos_bir_method_standard') => 'rpos_setup_choice_method_standard',
            Lang::line('rpos_bir_method_specific') => 'rpos_setup_choice_method_specific',
            Lang::line('rpos_bir_not_set') => 'rpos_setup_choice_method_not_set',
        ], 'rpos_setup_method_pos'))
    . Form::select_row('rpos_bir_setting_income_tax', 'bir_income_tax_option', $rpos_choices(Bir_shop::INCOME_TAX), $v('bir_income_tax_option'), 'tw-col-3', help: 'rpos_setup_help_income_tax',
        after: Form::choices('bir_income_tax_option', [
            Lang::line('rpos_bir_income_graduated') => 'rpos_setup_choice_income_graduated',
            Lang::line('rpos_bir_income_eight_percent') => 'rpos_setup_choice_income_eight_percent',
            Lang::line('rpos_bir_not_set') => 'rpos_setup_choice_income_not_set',
        ]));

echo Form::section('bir_books', 'rpos_setup_bir_books', 'rpos_setup_bir_books_intro', $rpos_body);

<?php
/*
 * "The POS provider" (#89; Settings > Buwis): the accredited supplier of this POS software (Radiance), printed at the
 * bottom of every BIR receipt (RMO 24-2023: name, address, TIN with branch code, accreditation number, date issued
 * and valid until).
 */
use RposConfig\Form;

$rpos_body = Form::text_row('config_provider_name', 'provider_name', $v('provider_name'), 'tw-col-6', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_provider_name')
    . Form::textarea_row('config_provider_address', 'provider_address', $v('provider_address'), 'tw-col-6', false, ['rows' => '3'], help: 'rpos_setup_help_provider_address')
    . Form::text_row('config_provider_tin', 'provider_tin', $v('provider_tin'), 'tw-col-3', false, ['inputmode' => 'numeric', 'autocomplete' => 'off', 'placeholder' => '000-000-000-00000'], help: 'rpos_setup_help_provider_tin')
    . Form::text_row('config_provider_accreditation', 'provider_accreditation', $v('provider_accreditation'), 'tw-col-3', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_provider_accreditation')
    . Form::text_row('config_provider_issue_date', 'provider_issue_date', $v('provider_issue_date'), 'tw-col-2', false, ['autocomplete' => 'off', 'placeholder' => 'mm/dd/yyyy'], help: 'rpos_setup_help_provider_issue_date')
    . Form::text_row('config_provider_expire_date', 'provider_expire_date', $v('provider_expire_date'), 'tw-col-2', false, ['autocomplete' => 'off', 'placeholder' => 'mm/dd/yyyy'], help: 'rpos_setup_help_provider_expire_date');

echo Form::section('bir_provider', 'rpos_setup_bir_provider', 'rpos_setup_bir_provider_intro', $rpos_body);

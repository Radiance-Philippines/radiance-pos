<?php
/*
 * "The POS machine and its permit" (#89; Settings > Buwis, and the setup wizard's BIR step, #91): what BIR's Permit
 * to Use (PTU) for this POS says. The BIR receipt (invoice) prints the MIN and serial at its top and the PTU number at
 * its bottom (RR 7-2024 Sec. 6(B) item 20). provider_ptu_no keeps its name (it was grouped under the provider; the PTU
 * is the machine's). The machines list (#86) is added at the end of this section.
 */
use RposConfig\Form;

$rpos_body = '<p class="rpos-note">' . rpos_t('rpos_setup_machine_when') . '</p>'
    . Form::text_row('config_business_min', 'business_min', $v('business_min'), 'tw-col-3', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_business_min')
    . Form::text_row('config_business_sn', 'business_sn', $v('business_sn'), 'tw-col-3', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_business_sn')
    . Form::text_row('config_provider_ptu_no', 'provider_ptu_no', $v('provider_ptu_no'), 'tw-col-3', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_provider_ptu_no')
    . Form::text_row('rpos_bir_setting_ptu_date', 'bir_ptu_date', $v('bir_ptu_date'), 'tw-col-2', false, ['autocomplete' => 'off', 'placeholder' => 'mm/dd/yyyy'], help: 'rpos_setup_help_ptu_date')
    . Form::text_row('rpos_bir_setting_terminal_no', 'bir_terminal_no', $v('bir_terminal_no'), 'tw-col-2', false, ['autocomplete' => 'off'], help: 'rpos_setup_help_terminal_no');
ob_start();
?>
<?php // the machines (#86), their own view; not in the setup wizard, which has no machine list; drawn after the read-only
// tab instead for the shop's people, whose "Use on this device" stays usable (views/page.php)
if (isset($machines) && empty($machines_outside)) {
    $oob = false;
    require dirname(__DIR__) . '/machines.php';
} ?>
<?php
$rpos_body .= (string) ob_get_clean();

echo Form::section('bir_machine', 'rpos_setup_bir_machine', 'rpos_setup_bir_machine_intro', $rpos_body);

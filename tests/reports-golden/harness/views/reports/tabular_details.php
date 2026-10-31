<?php
// Recorder for views/reports/tabular_details.php: keeps the data, and the summary figures as the template prints
// them (every overall summary value through to_currency).
$rg_vars = get_defined_vars();
rg_capture('reports/tabular_details', $rg_vars);
$rg_summary = array();
foreach (isset($overall_summary_data) ? $overall_summary_data : array() as $rg_name => $rg_value) {
    $rg_summary[$rg_name] = to_currency($rg_value);
}
// The reference app at 17ace1a: the smaller "After tax" figure under the Profit total (the template calls the helper
// when the summary has a profit); null when this build of the reference app has no such helper
$rg_after = null;
if (function_exists('report_profit_after_tax_html')) {
    $rg_after = array('html' => isset($overall_summary_data['profit']) ? report_profit_after_tax_html($overall_summary_data) : '',
        'label' => get_instance()->lang->line('radiance_profit_after_tax'));
}
$GLOBALS['rg']['display'] = array('summary' => $rg_summary, 'profit_after_tax' => $rg_after);

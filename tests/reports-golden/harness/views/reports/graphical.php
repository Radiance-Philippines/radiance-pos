<?php
// Recorder for views/reports/graphical.php: keeps the chart data, and the summary figures as the template prints
// them (every value through to_currency).
$rg_vars = get_defined_vars();
rg_capture('reports/graphical', $rg_vars);
$rg_summary = array();
foreach (isset($summary_data_1) ? $summary_data_1 : array() as $rg_name => $rg_value) {
    $rg_summary[$rg_name] = to_currency($rg_value);
}
// The reference app at 17ace1a: the smaller "After tax" figure under the Profit total (the template calls the helper
// when the summary has a profit); null when this build of the reference app has no such helper
$rg_after = null;
if (function_exists('report_profit_after_tax_html')) {
    $rg_after = array('html' => isset($summary_data_1['profit']) ? report_profit_after_tax_html($summary_data_1) : '',
        'label' => get_instance()->lang->line('radiance_profit_after_tax'));
}
$GLOBALS['rg']['display'] = array('summary' => $rg_summary, 'profit_after_tax' => $rg_after);

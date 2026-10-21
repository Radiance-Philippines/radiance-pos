<?php
// Recorder for views/reports/tabular_details.php: keeps the data, and the summary figures as the template prints
// them (every overall summary value through to_currency).
$rg_vars = get_defined_vars();
rg_capture('reports/tabular_details', $rg_vars);
$rg_summary = array();
foreach (isset($overall_summary_data) ? $overall_summary_data : array() as $rg_name => $rg_value) {
    $rg_summary[$rg_name] = to_currency($rg_value);
}
$GLOBALS['rg']['display'] = array('summary' => $rg_summary);

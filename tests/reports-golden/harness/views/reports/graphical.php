<?php
// Recorder for views/reports/graphical.php: keeps the chart data, and the summary figures as the template prints
// them (every value through to_currency).
$rg_vars = get_defined_vars();
rg_capture('reports/graphical', $rg_vars);
$rg_summary = array();
foreach (isset($summary_data_1) ? $summary_data_1 : array() as $rg_name => $rg_value) {
    $rg_summary[$rg_name] = to_currency($rg_value);
}
$GLOBALS['rg']['display'] = array('summary' => $rg_summary);

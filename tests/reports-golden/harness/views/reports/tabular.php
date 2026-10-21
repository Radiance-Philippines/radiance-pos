<?php
// Recorder for views/reports/tabular.php: keeps the data, and the summary figures as the template prints them
// ("total_quantity" is echoed as it is, every other summary value through to_currency).
$rg_vars = get_defined_vars();
rg_capture('reports/tabular', $rg_vars);
$rg_summary = array();
foreach (isset($summary_data) ? $summary_data : array() as $rg_name => $rg_value) {
    $rg_summary[$rg_name] = $rg_name == 'total_quantity' ? (string) $rg_value : to_currency($rg_value);
}
$GLOBALS['rg']['display'] = array('summary' => $rg_summary);

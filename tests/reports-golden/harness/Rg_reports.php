<?php
/*
 * Report golden master: the real Reports controller, watched. Copied into the scratch reference app by
 * tests/reports-golden/setup.sh; never part of radiance-pos or the reference app. The route rg_reports/run runs ONE report
 * method of Reports (summary_sales, detailed_sales, ...) unchanged with the request's arguments:
 *   - the report's model is loaded first and replaced by Rg_model_proxy, so every value the model handed the
 *     controller is recorded with its timing;
 *   - the report templates are recorders (views/reports/*.php), so the data the controller passed to the page is
 *     recorded, with the summary figures as the template prints them (to_currency).
 * The session's employee must hold the report's grant (Reports::__construct checks it for the real route; here the
 * check is repeated for the report's name). "now" fixes MySQL's clock (SET TIMESTAMP) for date-relative reports.
 */
if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once APPPATH . 'controllers/Reports.php';

class Rg_reports extends Reports
{
    public function __construct()
    {
        parent::__construct();
        rg_attach($this);
    }

    public function _remap($method, $params = array())
    {
        if ($method !== 'run') {
            show_404();
        }
        $this->rg_run();
    }

    private function rg_run()
    {
        $req = $GLOBALS['rg']['req'];
        $report = $req['report'];
        if (!preg_match('/^(graphical_)?(summary|specific|detailed|inventory)_[a-z_]+$/', $report) || !method_exists('Reports', $report)) {
            $GLOBALS['rg']['fatal_request'] = 'unknown report ' . $report;
            return;
        }
        $source = $req['app'] . '/RG_SOURCE.json';
        $GLOBALS['rg']['source'] = is_file($source) ? json_decode(file_get_contents($source), true) : null;

        // the same grant check Reports::__construct makes for the report's own route
        $exploder = explode('_', $report);
        if (sizeof($exploder) > 1) {
            preg_match('/(?:inventory)|([^_.]*)(?:_graph|_row)?$/', $report, $matches);
            preg_match('/^(.*?)([sy])?$/', array_pop($matches), $matches);
            $submodule_id = $matches[1] . ((count($matches) > 2) ? $matches[2] : 's');
            if (!$this->Employee->has_grant('reports_' . $submodule_id, $this->session->userdata('person_id'))) {
                $GLOBALS['rg']['fatal_request'] = 'person ' . $this->session->userdata('person_id') . ' lacks reports_' . $submodule_id;
                return;
            }
        }

        if (!empty($req['now'])) {
            $this->db->query('SET TIMESTAMP = UNIX_TIMESTAMP(' . $this->db->escape($req['now']) . ')');
        }
        // a run may raise MariaDB's session limits for the reference app's MEMORY temporary tables (16 MB by default: a long
        // range on a big shop fails with "The table ... is full"); recorded in the fixture's config
        foreach (isset($req['mysql_session']) ? $req['mysql_session'] : array() as $var => $value) {
            if (in_array($var, array('max_heap_table_size', 'tmp_table_size', 'tmp_memory_table_size'), true)) {
                $this->db->query('SET SESSION ' . $var . ' = ' . (int) $value);
            }
        }
        foreach (isset($req['config']) ? $req['config'] : array() as $key => $value) {
            $this->config->set_item($key, $value);
        }
        $config = array();
        foreach (array('currency_decimals', 'tax_decimals', 'quantity_decimals', 'tax_included', 'date_or_time_format',
            'multi_pack_enabled', 'number_locale', 'thousands_separator', 'currency_symbol', 'dateformat', 'timeformat',
            'language_code', 'invoice_enable', 'work_order_enable', 'customer_reward_enable', 'timezone') as $key) {
            $config[$key] = $this->config->item($key);
        }
        $config['mysql_now'] = $this->db->query('SELECT NOW() AS now, CURDATE() AS today, @@session.time_zone AS tz, @@session.max_heap_table_size AS max_heap_table_size')->row_array();
        $GLOBALS['rg']['config'] = $config;

        // the report's model, watched (Reports loads it again with $this->load->model, which keeps this instance)
        $model_name = ucfirst(preg_replace('/^graphical_/', '', $report));
        $this->load->model('reports/' . $model_name);
        $this->$model_name = new Rg_model_proxy($this->$model_name);

        $start = microtime(true);
        call_user_func_array(array($this, $report), $req['args']);
        $controller_ms = (microtime(true) - $start) * 1000;

        $model_ms = 0;
        foreach ($GLOBALS['rg']['calls'] as $call) {
            $model_ms += $call['ms'];
        }
        $GLOBALS['rg']['timing'] = array('controller_ms' => round($controller_ms, 3), 'model_ms' => round($model_ms, 3),
            'php_peak_mb' => round(memory_get_peak_usage(true) / 1048576));
    }
}

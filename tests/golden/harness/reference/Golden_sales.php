<?php
/*
 * Golden master: the real Sales controller, watched. Copied into the scratch reference app by harness/setup.sh; never
 * part of radiance-pos or the reference app. A route such as golden_sales/edit_item/2 runs Sales::edit_item(2) unchanged;
 * _remap only lets the harness record what the action produced (lib/golden.php).
 */
if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once APPPATH . 'controllers/Sales.php';

class Golden_sales extends Sales
{
    public function __construct()
    {
        parent::__construct();
        golden_attach($this);
    }

    public function _remap($method, $params = array())
    {
        if ($method === 'golden_takings') {
            $this->golden_takings($params[0]);
        } else {
            call_user_func_array(array($this, $method), $params);
        }
        golden_after($this, $method, $params);
    }

    /** The takings (sales/manage) row of a saved sale: Sale::get_info, the amounts as MySQL computes them. */
    private function golden_takings($sale_id)
    {
        $row = $this->Sale->get_info($sale_id)->row_array();
        $GLOBALS['golden']['result']['takings'] = golden_pick($row, array('sale_id', 'sale_status', 'invoice_number', 'quote_number', 'customer_id', 'cash_adjustment', 'cash_refund', 'amount_due', 'amount_tendered', 'change_due', 'payment_type'));
    }
}

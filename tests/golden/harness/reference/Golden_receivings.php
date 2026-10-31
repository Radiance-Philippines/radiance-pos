<?php
/*
 * Golden master: the real Receivings controller, watched (see Golden_sales.php). Copied into the scratch reference app
 * by harness/setup.sh.
 */
if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once APPPATH . 'controllers/Receivings.php';

class Golden_receivings extends Receivings
{
    public function __construct()
    {
        parent::__construct();
        golden_attach($this);
    }

    public function _remap($method, $params = array())
    {
        call_user_func_array(array($this, $method), $params);
        golden_after($this, $method, $params);
    }
}

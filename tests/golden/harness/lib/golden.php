<?php
/*
 * Golden master, the reference side: loaded by boot.php into the scratch reference app process (PHP 7.4) before CodeIgniter
 * starts. One process is one browser request. The harness controllers (harness/reference/Golden_*.php) extend the real
 * controllers, so every action runs the reference app's own code; this file only watches:
 *   - the stub views in harness/views/ replace the page templates and hand the data the reference app passed to them to
 *     golden_capture() (nothing is rendered);
 *   - golden_after() turns that data into a snapshot: every amount the reference app computed, as the string the reference app made of it,
 *     plus what the page would show (to_currency() and friends) and the values the page's form fields would post.
 * Must stay PHP 7.4 compatible and lint on PHP 8.5.
 */

/** Every view the reference app loaded during this request, in order. */
function golden_capture($view, $vars)
{
    $GLOBALS['golden']['views'][] = array('view' => $view, 'vars' => $vars);
}

/** A value as the reference app turns it into text (string cast, PHP 7.4 precision 14); arrays recursively; null stays null. */
function golden_str($value)
{
    if (is_array($value)) {
        $out = array();
        foreach ($value as $k => $v) {
            $out[$k] = golden_str($v);
        }
        return $out;
    }
    if (is_object($value)) {
        return golden_str(get_object_vars($value));
    }
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value ? '1' : '';
    }
    return (string) $value;
}

function golden_pick($array, $keys)
{
    $out = array();
    foreach ($keys as $k) {
        if (is_array($array) && array_key_exists($k, $array)) {
            $out[$k] = golden_str($array[$k]);
        }
    }
    return $out;
}

/** Records PHP notices and warnings (CodeIgniter's production mode hides them); the reference app's own handler still runs. */
function golden_error_handler($severity, $message, $file, $line)
{
    $root = defined('FCPATH') ? dirname(rtrim(FCPATH, '/')) . '/' : '';
    $where = ($root !== '' && strpos($file, $root) === 0) ? substr($file, strlen($root)) : basename($file);
    if (strpos($where, 'controllers/Golden_') === false && strpos($file, '/tests/golden/') === false) {
        $GLOBALS['golden']['php_messages'][$where . ':' . $line . ' ' . $message] = true;
    }
    if (isset($GLOBALS['golden']['previous_error_handler']) && is_callable($GLOBALS['golden']['previous_error_handler'])) {
        return call_user_func($GLOBALS['golden']['previous_error_handler'], $severity, $message, $file, $line);
    }
    return false;
}

/** Called by the harness controllers' constructor, after the reference app's own constructor ran. */
function golden_attach($controller)
{
    $controller->load->add_package_path($GLOBALS['golden']['harness'] . '/');
    $GLOBALS['golden']['previous_error_handler'] = set_error_handler('golden_error_handler');
}

const GOLDEN_LINE_KEYS = array('line', 'item_id', 'item_location', 'quantity', 'price', 'cost_price', 'discount',
    'discount_type', 'total', 'discounted_total', 'print_option', 'stock_type', 'item_type', 'is_serialized',
    'in_stock', 'tax_category_id', 'taxed_flag');

const GOLDEN_TAX_KEYS = array('tax_group', 'name', 'tax_type', 'tax_rate', 'sale_tax_basis', 'sale_tax_amount',
    'print_sequence', 'rounding_code', 'sales_tax_code_id', 'jurisdiction_id', 'tax_category_id');

const GOLDEN_ITEM_TAX_KEYS = array('line', 'item_id', 'name', 'percent', 'tax_type', 'rounding_code',
    'cascade_sequence', 'item_tax_amount', 'sales_tax_code_id', 'jurisdiction_id', 'tax_category_id');

const GOLDEN_SALE_KEYS = array('mode', 'subtotal', 'tax_exclusive_subtotal', 'discount', 'discount_code',
    'prediscount_subtotal', 'total', 'non_cash_total', 'cash_total', 'amount_due', 'non_cash_amount_due',
    'cash_amount_due', 'amount_change', 'payments_total', 'payments_cover_total', 'cash_rounding', 'cash_mode',
    'item_count', 'total_units', 'selected_payment_type', 'invoice_number', 'quote_number', 'work_order_number',
    'sale_id', 'sale_id_num', 'sale_status', 'cur_giftcard_value', 'cur_rewards_value', 'customer_id',
    'customer_discount', 'customer_discount_type', 'customer_discount_code', 'customer_total', 'price_work_orders',
    'print_price_info', 'error', 'warning', 'error_message', 'pos_mode');

/**
 * The snapshot of one sales page (register, receipt, quote, work order, invoice): the data the reference app handed the page.
 * $ci is the controller; $vars the page data (already through the reference app's xss_clean, so every value is text).
 */
function golden_sale_snapshot($ci, $view, $vars)
{
    $snap = array('view' => $view);
    $snap += golden_pick($vars, GOLDEN_SALE_KEYS);
    if (isset($vars['customer_rewards'])) {
        $snap['customer_rewards'] = golden_str($vars['customer_rewards']);
    }

    $lines = array();
    $cart = isset($vars['cart']) && is_array($vars['cart']) ? $vars['cart'] : array();
    foreach ($cart as $key => $item) {
        $line = golden_pick($item, GOLDEN_LINE_KEYS);
        $line['cart_key'] = (string) $key;
        // the line discount get_totals() and the receipt use (Sale_lib::get_item_discount, rounded to currency decimals)
        $line['discount_amount'] = golden_str($ci->sale_lib->get_item_discount($item['quantity'], $item['price'], $item['discount'], $item['discount_type']));
        $lines[] = $line;
    }
    $snap['lines'] = $lines;

    $taxes = array();
    if (isset($vars['taxes']) && is_array($vars['taxes'])) {
        foreach ($vars['taxes'] as $key => $tax) {
            $taxes[] = array('key' => (string) $key) + golden_pick($tax, GOLDEN_TAX_KEYS);
        }
    }
    $snap['taxes'] = $taxes;

    $payments = array();
    if (isset($vars['payments']) && is_array($vars['payments'])) {
        foreach ($vars['payments'] as $key => $payment) {
            $payments[] = array('key' => (string) $key) + golden_pick($payment, array('payment_type', 'payment_amount', 'cash_refund', 'cash_adjustment'));
        }
    }
    $snap['payments'] = $payments;

    // What the page shows, formatted by the reference app's own helpers (ICU NumberFormatter, the shop's locale).
    $display = array();
    foreach (array('subtotal', 'total', 'non_cash_total', 'cash_total', 'prediscount_subtotal', 'payments_total', 'amount_due', 'cash_amount_due', 'amount_change') as $k) {
        if (isset($vars[$k]) && $vars[$k] !== '') {
            $display[$k] = to_currency($vars[$k]);
        }
    }
    if (isset($vars['discount']) && $vars['discount'] !== '') {
        $display['discount_negated'] = to_currency($vars['discount'] * -1);
    }
    $display['taxes'] = array();
    foreach ($taxes as $i => $tax) {
        $display['taxes'][] = (float) $tax['tax_rate'] . '% ' . $tax['tax_group'] . ' ' . to_currency_tax($tax['sale_tax_amount']);
    }
    $display['lines'] = array();
    foreach ($cart as $item) {
        $display['lines'][] = array(
            'price' => to_currency($item['price']),
            'quantity' => to_quantity_decimals($item['quantity']),
            'total' => to_currency($item['total']),
            'discounted_total' => to_currency($item['discounted_total']),
        );
    }
    $display['payments'] = array();
    foreach ($payments as $payment) {
        $display['payments'][] = $payment['payment_type'] . ' ' . to_currency($payment['payment_amount'] * -1);
    }
    $snap['display'] = $display;

    if ($view === 'sales/register') {
        // the values the register's forms would post back (the cart line form, the amount tendered field)
        $form = array('lines' => array());
        foreach ($cart as $key => $item) {
            $form['lines'][(string) $key] = array(
                'price' => to_currency_no_money($item['price']),
                'quantity' => $item['is_serialized'] ? $item['quantity'] : to_quantity_decimals($item['quantity']),
                'discount' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']),
                'discount_type' => (string) $item['discount_type'],
                'description' => $item['description'],
                'serialnumber' => $item['serialnumber'],
                'location' => (string) $item['item_location'],
                'discounted_total' => $item['item_type'] == ITEM_AMOUNT_ENTRY ? to_currency_no_money($item['discounted_total']) : null,
            );
        }
        // the amounts as the cashier reads them on the screen (what a typed payment is based on)
        $form['shown'] = array(
            'non_cash_total' => to_currency_no_money($vars['non_cash_total']),
            'cash_total' => to_currency_no_money($vars['cash_total']),
            'payments_total' => to_currency_no_money($vars['payments_total']),
        );
        $form['amount_tendered'] = to_currency_no_money($vars['amount_due']);
        $form['amount_tendered_cash_mode'] = to_currency_no_money($vars['cash_amount_due']);
        // register.php: the payment block (and its Complete button) only shows with something in the cart; in sale
        // and return mode Complete needs the payments to cover the total (and a customer if a "Due" payment is
        // taken); quotes, work orders and invoices need a customer instead
        $has_customer = array_key_exists('customer', $vars);
        $due = false;
        foreach ($payments as $payment) {
            $due = $due || $payment['payment_type'] === $ci->lang->line('sales_due');
        }
        $form['complete_offered'] = count($cart) > 0 && ($vars['pos_mode']
            ? ((bool) $vars['payments_cover_total'] && (!$due || $has_customer))
            : $has_customer);
        $form['payment_options'] = array_keys($vars['payment_options']);
        $snap['form'] = $form;

        // Per line taxes: what Tax_lib computes for the cart now (the page itself only shows the totals).
        $cart_copy = $ci->sale_lib->get_cart();
        $tax_details = $ci->tax_lib->get_taxes($cart_copy);
        $item_taxes = array();
        foreach ($tax_details[1] as $item_tax) {
            $item_taxes[] = golden_pick($item_tax, GOLDEN_ITEM_TAX_KEYS);
        }
        $snap['item_taxes'] = $item_taxes;
    }

    return $snap;
}

/** Snapshot of the receivings pages (receiving register, receiving receipt). */
function golden_receiving_snapshot($ci, $view, $vars)
{
    $snap = array('view' => $view);
    $snap += golden_pick($vars, array('mode', 'total', 'receiving_id', 'payment_type', 'amount_tendered', 'amount_change', 'reference', 'error', 'error_message', 'stock_location'));
    $lines = array();
    $cart = isset($vars['cart']) && is_array($vars['cart']) ? $vars['cart'] : array();
    foreach ($cart as $key => $item) {
        $line = golden_pick($item, array('line', 'item_id', 'item_location', 'quantity', 'receiving_quantity', 'cost', 'srp', 'discount', 'discount_type', 'total', 'in_stock'));
        $line['cart_key'] = (string) $key;
        $lines[] = $line;
    }
    $snap['lines'] = $lines;
    $display = array('total' => isset($vars['total']) ? to_currency($vars['total']) : null, 'lines' => array());
    foreach ($cart as $item) {
        $display['lines'][] = array('cost' => to_currency($item['cost']), 'srp' => to_currency($item['srp']), 'quantity' => to_quantity_decimals($item['quantity']), 'total' => to_currency($item['total']));
    }
    $snap['display'] = $display;
    if ($view === 'receivings/receiving') {
        $form = array('lines' => array());
        foreach ($cart as $key => $item) {
            // the pack dropdown posts the key of the option form_dropdown marks selected (loose ==, as in_array does)
            $pack = null;
            foreach (array_keys($item['receiving_quantity_choices']) as $choice) {
                if ($pack === null && $choice == $item['receiving_quantity']) {
                    $pack = (string) $choice;
                }
            }
            if ($pack === null) {
                $choices = array_keys($item['receiving_quantity_choices']);
                $pack = (string) $choices[0];
            }
            $form['lines'][(string) $key] = array(
                'cost' => to_currency_no_money($item['cost']),
                'srp' => to_currency_no_money($item['srp']),
                'quantity' => to_quantity_decimals($item['quantity']),
                'receiving_quantity' => $pack,
                'description' => $item['description'],
                'serialnumber' => $item['serialnumber'],
                'exp_date' => $item['expiration'],
                'location' => (string) $item['item_location'],
            );
        }
        $snap['form'] = $form;
    }
    return $snap;
}

/** Called by the harness controllers once the reference app action returned. */
function golden_after($ci, $method, $params)
{
    $pages = array();
    foreach ($GLOBALS['golden']['views'] as $captured) {
        if (strpos($captured['view'], 'receivings/') === 0) {
            $pages[] = golden_receiving_snapshot($ci, $captured['view'], $captured['vars']);
        } else {
            $pages[] = golden_sale_snapshot($ci, $captured['view'], $captured['vars']);
        }
    }
    $GLOBALS['golden']['result']['pages'] = $pages;

    // What PHP type the reference app keeps each amount in, in the session after the request (a typed price becomes a float,
    // bcmath results are strings): "quantity integer, price double, ..." per cart line and per payment.
    $session = array();
    $describe = function ($values, $keys) {
        $out = array();
        foreach ($keys as $k) {
            if (array_key_exists($k, $values)) {
                $out[] = $k . ' ' . gettype($values[$k]);
            }
        }
        return implode(', ', $out);
    };
    if (!empty($_SESSION['sales_cart'])) {
        foreach ($_SESSION['sales_cart'] as $key => $item) {
            $session['cart_types'][(string) $key] = $describe($item, array('quantity', 'price', 'discount', 'total', 'discounted_total'));
        }
    }
    if (!empty($_SESSION['sales_payments'])) {
        foreach ($_SESSION['sales_payments'] as $key => $payment) {
            $session['payment_types'][(string) $key] = $describe($payment, array('payment_amount', 'cash_refund'));
        }
    }
    $GLOBALS['golden']['result']['session'] = $session;
}

/** Writes the request's result and the session for the next request (boot.php registers this at shutdown). */
function golden_shutdown()
{
    $g = $GLOBALS['golden'];
    $error = error_get_last();
    $result = isset($g['result']) ? $g['result'] : array();
    $result['php_messages'] = array_keys(isset($g['php_messages']) ? $g['php_messages'] : array());
    $result['db_errors'] = isset($g['db_errors']) ? $g['db_errors'] : array();
    if ($error !== null && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        $result['fatal'] = $error['message'] . ' at ' . basename($error['file']) . ':' . $error['line'];
    }
    if (!isset($g['result'])) {
        $result['incomplete'] = 'the action ended before the harness saw it return (redirect, exit or fatal error)';
        $result['output'] = substr(ob_get_level() > 0 ? (string) ob_get_contents() : '', 0, 2000);
    }
    if (!empty($g['req']['session_out'])) {
        file_put_contents($g['req']['session_out'], serialize(isset($_SESSION) ? $_SESSION : array()));
    }
    file_put_contents($g['req']['out'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

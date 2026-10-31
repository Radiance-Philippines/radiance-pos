<?php
/*
 * Golden master runner internals (run.php): database reset and seeding, the browser emulation (which request each
 * scenario step becomes, with the values the page's form would post), and the fixture writer. PHP 7.4.
 */

/** Tables the reference app writes during the flows covered here: their rows (or the listed columns) end every fixture. */
const GM_DB_SNAPSHOT = array(
    'sales' => null,
    'sales_items' => null,
    'sales_items_taxes' => null,
    'sales_taxes' => null,
    'sales_payments' => null,
    'sales_reward_points' => null,
    'inventory' => null,
    'item_quantities' => null,
    'items' => array('item_id', 'cost_price', 'unit_price', 'deleted'),
    'giftcards' => array('giftcard_id', 'giftcard_number', 'value', 'deleted', 'person_id'),
    'customers' => array('person_id', 'points'),
    'receivings' => null,
    'receivings_items' => null,
);

const GM_ORDER = array(
    'sales' => 'sale_id', 'sales_items' => 'sale_id, line', 'sales_items_taxes' => 'sale_id, line, name',
    'sales_taxes' => 'sales_taxes_id', 'sales_payments' => 'payment_id', 'sales_reward_points' => 'id',
    'inventory' => 'trans_id', 'item_quantities' => 'item_id, location_id', 'items' => 'item_id',
    'giftcards' => 'giftcard_id', 'customers' => 'person_id', 'receivings' => 'receiving_id',
    'receivings_items' => 'receiving_id, line',
);

function gm_db()
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(null, 'root', '', BASE_DB, null, GM_SOCKET);
    $db->set_charset('utf8');
    return $db;
}

function gm_q($db, $sql)
{
    return $db->query($sql);
}

function gm_esc($db, $value)
{
    if ($value === null) {
        return 'NULL';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    return "'" . $db->real_escape_string((string) $value) . "'";
}

function gm_insert($db, $table, $row)
{
    $cols = array();
    $vals = array();
    foreach ($row as $k => $v) {
        $cols[] = "`$k`";
        $vals[] = gm_esc($db, $v);
    }
    gm_q($db, "INSERT INTO `" . GM_PREFIX . "$table` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')');
}

/** The base tables, which hold rows, and which have an AUTO_INCREMENT column (read once per runner). */
function gm_base_layout($db)
{
    $layout = array('tables' => array(), 'with_rows' => array(), 'auto' => array());
    $res = gm_q($db, "SELECT table_name AS t, auto_increment AS a FROM information_schema.tables WHERE table_schema = '" . BASE_DB . "' AND table_type = 'BASE TABLE' ORDER BY table_name");
    while ($r = $res->fetch_assoc()) {
        $layout['tables'][] = $r['t'];
        if ($r['a'] !== null) {
            $layout['auto'][] = $r['t'];
        }
        $n = gm_q($db, 'SELECT COUNT(*) AS n FROM `' . BASE_DB . '`.`' . $r['t'] . '`')->fetch_assoc();
        if ((int) $n['n'] > 0) {
            $layout['with_rows'][] = $r['t'];
        }
    }
    return $layout;
}

/** Runner database = golden_base again (same rows, AUTO_INCREMENT back to 1). Only golden_ databases. */
function gm_reset($db, $target, $layout)
{
    if (strpos($target, 'golden_') !== 0 || $target === BASE_DB) {
        throw new RuntimeException("refusing to reset $target");
    }
    $db->select_db($target);
    gm_q($db, 'SET FOREIGN_KEY_CHECKS = 0');
    foreach ($layout['tables'] as $t) {
        gm_q($db, "DELETE FROM `$t`");
    }
    foreach ($layout['with_rows'] as $t) {
        gm_q($db, "INSERT INTO `$t` SELECT * FROM `" . BASE_DB . "`.`$t`");
    }
    foreach ($layout['auto'] as $t) {
        gm_q($db, "ALTER TABLE `$t` AUTO_INCREMENT = 1");
    }
    gm_q($db, 'SET FOREIGN_KEY_CHECKS = 1');
}

/** Writes the baseline shop and the scenario's own data; returns the ids the scenario's keys became. */
function gm_seed($db, $baseline, $scenario)
{
    $ids = array('item' => array(), 'kit' => array(), 'customer' => array(), 'supplier' => array(), 'giftcard' => array());
    $config = $baseline['config'];
    if (!empty($scenario['config'])) {
        foreach ($scenario['config'] as $k => $v) {
            $config[$k] = $v;
        }
    }
    foreach ($config as $k => $v) {
        gm_q($db, 'REPLACE INTO ' . GM_PREFIX . 'app_config (`key`, value) VALUES (' . gm_esc($db, $k) . ', ' . gm_esc($db, $v) . ')');
    }

    $tax = isset($scenario['tax_setup']) ? $scenario['tax_setup'] : $baseline['tax_setup'];
    gm_q($db, 'SET FOREIGN_KEY_CHECKS = 0');
    foreach (array('tax_rates', 'tax_codes', 'tax_categories', 'tax_jurisdictions') as $t) {
        gm_q($db, "DELETE FROM " . GM_PREFIX . $t);
    }
    foreach ($tax['codes'] as $c) {
        gm_insert($db, 'tax_codes', array('tax_code_id' => $c['id'], 'tax_code' => $c['code'], 'tax_code_name' => isset($c['name']) ? $c['name'] : $c['code'], 'city' => isset($c['city']) ? $c['city'] : '', 'state' => isset($c['state']) ? $c['state'] : '', 'deleted' => 0));
    }
    foreach ($tax['categories'] as $c) {
        gm_insert($db, 'tax_categories', array('tax_category_id' => $c['id'], 'tax_category' => $c['name'], 'tax_group_sequence' => $c['sequence'], 'deleted' => 0));
    }
    foreach ($tax['jurisdictions'] as $j) {
        gm_insert($db, 'tax_jurisdictions', array('jurisdiction_id' => $j['id'], 'jurisdiction_name' => $j['name'], 'tax_group' => $j['group'], 'tax_type' => $j['type'], 'reporting_authority' => isset($j['authority']) ? $j['authority'] : '', 'tax_group_sequence' => $j['sequence'], 'cascade_sequence' => $j['cascade'], 'deleted' => 0));
    }
    foreach ($tax['rates'] as $i => $r) {
        gm_insert($db, 'tax_rates', array('tax_rate_id' => isset($r['id']) ? $r['id'] : $i + 1, 'rate_tax_code_id' => $r['code'], 'rate_tax_category_id' => $r['category'], 'rate_jurisdiction_id' => $r['jurisdiction'], 'tax_rate' => $r['rate'], 'tax_rounding_code' => $r['rounding']));
    }
    gm_q($db, 'DELETE FROM ' . GM_PREFIX . 'customers_packages');
    foreach (isset($scenario['reward_packages']) ? $scenario['reward_packages'] : $baseline['reward_packages'] as $p) {
        gm_insert($db, 'customers_packages', array('package_id' => $p['id'], 'package_name' => $p['name'], 'points_percent' => $p['points_percent'], 'deleted' => 0));
    }
    gm_q($db, 'SET FOREIGN_KEY_CHECKS = 1');

    $person = 100;
    foreach (isset($scenario['suppliers']) ? $scenario['suppliers'] : array() as $i => $s) {
        $id = 200 + $i + 1;
        gm_person($db, $id, isset($s['first_name']) ? $s['first_name'] : 'Supplier', isset($s['last_name']) ? $s['last_name'] : (string) ($i + 1), $s);
        gm_insert($db, 'suppliers', array('person_id' => $id, 'company_name' => isset($s['company_name']) ? $s['company_name'] : 'Supplier ' . ($i + 1), 'agency_name' => '', 'account_number' => null, 'tax_id' => '', 'deleted' => 0, 'category' => 0));
        $ids['supplier'][$s['key']] = $id;
    }

    foreach (isset($scenario['items']) ? $scenario['items'] : array() as $i => $it) {
        $id = isset($it['id']) ? $it['id'] : $i + 1;
        gm_insert($db, 'items', array(
            'name' => isset($it['name']) ? $it['name'] : 'Item ' . $it['key'],
            'category' => isset($it['category']) ? $it['category'] : 'Golden',
            'supplier_id' => isset($it['supplier']) ? $ids['supplier'][$it['supplier']] : null,
            'item_number' => isset($it['item_number']) ? $it['item_number'] : null,
            'description' => isset($it['description']) ? $it['description'] : '',
            'cost_price' => isset($it['cost_price']) ? $it['cost_price'] : '0',
            'unit_price' => $it['unit_price'],
            'reorder_level' => isset($it['reorder_level']) ? $it['reorder_level'] : '0',
            'receiving_quantity' => isset($it['receiving_quantity']) ? $it['receiving_quantity'] : '1',
            'item_id' => $id,
            'pic_filename' => null,
            'allow_alt_description' => 0,
            'is_serialized' => isset($it['is_serialized']) ? $it['is_serialized'] : 0,
            'stock_type' => isset($it['stock_type']) ? $it['stock_type'] : 0,
            'item_type' => isset($it['item_type']) ? $it['item_type'] : 0,
            'deleted' => isset($it['deleted']) ? $it['deleted'] : 0,
            'tax_category_id' => array_key_exists('tax_category_id', $it) ? $it['tax_category_id'] : 1,
            'qty_per_pack' => '1',
            'pack_name' => 'Each',
            'low_sell_item_id' => 0,
            'hsn_code' => '',
        ));
        gm_insert($db, 'item_quantities', array('item_id' => $id, 'location_id' => 1, 'quantity' => isset($it['stock']) ? $it['stock'] : '100'));
        foreach (isset($it['taxes']) ? $it['taxes'] : array() as $t) {
            gm_insert($db, 'items_taxes', array('item_id' => $id, 'name' => $t['name'], 'percent' => $t['percent']));
        }
        $ids['item'][$it['key']] = $id;
    }

    foreach (isset($scenario['kits']) ? $scenario['kits'] : array() as $i => $k) {
        $id = $i + 1;
        gm_insert($db, 'item_kits', array('item_kit_id' => $id, 'item_kit_number' => isset($k['number']) ? $k['number'] : null, 'name' => isset($k['name']) ? $k['name'] : 'Kit ' . $k['key'],
            'item_id' => isset($k['item']) ? $ids['item'][$k['item']] : 0, 'kit_discount' => isset($k['discount']) ? $k['discount'] : '0',
            'kit_discount_type' => isset($k['discount_type']) ? $k['discount_type'] : 0, 'price_option' => isset($k['price_option']) ? $k['price_option'] : 0,
            'print_option' => isset($k['print_option']) ? $k['print_option'] : 0, 'description' => ''));
        foreach ($k['components'] as $seq => $c) {
            gm_insert($db, 'item_kit_items', array('item_kit_id' => $id, 'item_id' => $ids['item'][$c['item']], 'quantity' => $c['quantity'], 'kit_sequence' => $seq));
        }
        $ids['kit'][$k['key']] = $id;
    }

    foreach (isset($scenario['customers']) ? $scenario['customers'] : array() as $i => $c) {
        $id = $person + $i + 1;
        gm_person($db, $id, isset($c['first_name']) ? $c['first_name'] : 'Customer', isset($c['last_name']) ? $c['last_name'] : (string) ($i + 1), $c);
        gm_insert($db, 'customers', array('person_id' => $id, 'company_name' => isset($c['company_name']) ? $c['company_name'] : null, 'account_number' => null,
            'taxable' => isset($c['taxable']) ? $c['taxable'] : 1, 'tax_id' => '', 'sales_tax_code_id' => isset($c['sales_tax_code_id']) ? $c['sales_tax_code_id'] : null,
            'discount' => isset($c['discount']) ? $c['discount'] : '0', 'discount_type' => isset($c['discount_type']) ? $c['discount_type'] : 0,
            'discount_code' => isset($c['discount_code']) ? $c['discount_code'] : null, 'package_id' => isset($c['package_id']) ? $c['package_id'] : null,
            'points' => isset($c['points']) ? $c['points'] : null, 'deleted' => 0, 'employee_id' => 1, 'consent' => 1));
        $ids['customer'][$c['key']] = $id;
    }

    foreach (isset($scenario['giftcards']) ? $scenario['giftcards'] : array() as $i => $g) {
        gm_insert($db, 'giftcards', array('giftcard_id' => $i + 1, 'giftcard_number' => $g['number'], 'value' => $g['value'], 'deleted' => 0,
            'person_id' => isset($g['customer']) ? $ids['customer'][$g['customer']] : null));
        $ids['giftcard'][$g['number']] = $i + 1;
    }

    return $ids;
}

function gm_person($db, $id, $first, $last, $extra)
{
    gm_insert($db, 'people', array('first_name' => $first, 'last_name' => $last, 'gender' => null, 'phone_number' => '', 'email' => '',
        'address_1' => '', 'address_2' => '', 'city' => isset($extra['city']) ? $extra['city'] : '', 'state' => isset($extra['state']) ? $extra['state'] : '',
        'zip' => '', 'country' => '', 'comments' => '', 'person_id' => $id));
}

/** The settings and tax tables in force for the scenario, as stored (what the reference app read). */
function gm_effective($db, $baseline)
{
    $config = array();
    $keys = array();
    foreach ($baseline['money_config_keys'] as $k) {
        $keys[] = gm_esc($db, $k);
    }
    $res = gm_q($db, 'SELECT `key`, value FROM ' . GM_PREFIX . 'app_config WHERE `key` IN (' . implode(', ', $keys) . ') ORDER BY `key`');
    while ($r = $res->fetch_assoc()) {
        $config[$r['key']] = $r['value'];
    }
    $tax = array();
    foreach (array('tax_codes' => 'tax_code_id', 'tax_categories' => 'tax_category_id', 'tax_jurisdictions' => 'jurisdiction_id', 'tax_rates' => 'tax_rate_id') as $t => $order) {
        $tax[$t] = gm_rows($db, "SELECT * FROM " . GM_PREFIX . "$t ORDER BY $order");
    }
    $packages = gm_rows($db, 'SELECT package_id, package_name, points_percent FROM ' . GM_PREFIX . 'customers_packages ORDER BY package_id');
    return array('config' => $config, 'tax_tables' => $tax, 'reward_packages' => $packages);
}

function gm_rows($db, $sql)
{
    $rows = array();
    $res = gm_q($db, $sql);
    while ($r = $res->fetch_assoc()) {
        unset($r['deleted_at']);
        $rows[] = $r;
    }
    return $rows;
}

function gm_db_snapshot($db)
{
    $out = array();
    foreach (GM_DB_SNAPSHOT as $table => $cols) {
        $select = $cols === null ? '*' : implode(', ', $cols);
        $rows = gm_rows($db, "SELECT $select FROM " . GM_PREFIX . "$table ORDER BY " . GM_ORDER[$table]);
        if ($rows) {
            $out[$table] = $rows;
        }
    }
    $out['app_config'] = gm_rows($db, "SELECT `key`, value FROM " . GM_PREFIX . "app_config WHERE `key` IN ('last_used_invoice_number', 'last_used_quote_number', 'last_used_work_order_number') ORDER BY `key`");
    return $out;
}

/** One request through boot.php. Returns the decoded result. */
function gm_request($ctx, $route, $method, $post, $persist_session = true)
{
    $dir = $ctx->dir;
    $n = ++$ctx->seq;
    $req = array(
        'app' => GM_ROOT . '/app',
        'db' => $ctx->dbname,
        'route' => $route,
        'method' => $method,
        'post' => $post,
        'session_in' => $ctx->session,
        'session_out' => $persist_session ? $ctx->session : null,
        'out' => "$dir/out-$n.json",
    );
    file_put_contents("$dir/req-$n.json", json_encode($req));
    @unlink($req['out']);
    $env = getenv();
    $env['GM_REQ'] = "$dir/req-$n.json";
    $proc = proc_open(array(PHP74, HARNESS . '/boot.php'), array(1 => array('file', "$dir/stdout-$n.txt", 'w'), 2 => array('file', "$dir/stderr-$n.txt", 'w')), $pipes, GM_ROOT . '/app/public', $env);
    $code = proc_close($proc);
    $result = is_file($req['out']) ? json_decode(file_get_contents($req['out']), true) : null;
    if (!is_array($result)) {
        $result = array('fatal' => "no result (exit $code): " . substr((string) @file_get_contents("$dir/stderr-$n.txt"), 0, 500));
    }
    return $result;
}

function gm_last_page($result)
{
    if (empty($result['pages'])) {
        return null;
    }
    return $result['pages'][count($result['pages']) - 1];
}

/** POST data the register's line form sends for a cart line: what the form shows, with the step's changes typed in. */
function gm_edit_post($form_line, $step, $fields)
{
    $post = array();
    foreach ($fields as $f) {
        if (array_key_exists($f, $form_line) && $form_line[$f] !== null) {
            $post[$f] = $form_line[$f];
        }
        if (array_key_exists($f, $step)) {
            $post[$f] = (string) $step[$f];
        }
    }
    // the discount toggle only posts discount_type when the cashier flips it
    unset($post['discount_type']);
    if (isset($step['discount_type']) && (string) $step['discount_type'] !== (string) $form_line['discount_type']) {
        $post['discount_type'] = (string) $step['discount_type'];
    }
    return $post;
}

/** Plays one scenario; returns the fixture (array) or throws. */
function gm_play($ctx, $scenario)
{
    $ids = $ctx->ids;
    $steps_out = array();
    $register = null;      // the last sales register page (its form values)
    $recv_page = null;     // the last receivings page
    $all_steps = $scenario['steps'];
    $sales_open = false;
    $recv_open = false;

    foreach ($all_steps as $index => $step) {
        $op = $step['op'];
        $is_recv = strpos($op, 'recv_') === 0;
        $ctl = $is_recv ? 'golden_receivings' : 'golden_sales';

        // the cashier opens the register first (and comes back to it after each completed sale)
        if (!$is_recv && !$sales_open) {
            $r = gm_request($ctx, 'golden_sales/index', 'GET', array());
            gm_assert_ok($r, 'opening the register');
            $register = gm_last_page($r);
            $sales_open = true;
        }
        if ($is_recv && !$recv_open) {
            $r = gm_request($ctx, 'golden_receivings/index', 'GET', array());
            gm_assert_ok($r, 'opening receivings');
            $recv_page = gm_last_page($r);
            $recv_open = true;
        }

        $requests = array();
        switch ($op) {
            case 'mode':
                $requests[] = array('change_mode', array('mode' => $step['mode']));
                break;
            case 'customer':
                $requests[] = array('select_customer', array('customer' => (string) $ids['customer'][$step['customer']]));
                break;
            case 'remove_customer':
                $requests[] = array('remove_customer', array());
                break;
            case 'add':
                if (isset($step['item'])) {
                    $what = (string) $ids['item'][$step['item']];
                } elseif (isset($step['kit'])) {
                    $what = 'KIT ' . $ids['kit'][$step['kit']];
                } elseif (isset($step['receipt'])) {
                    $what = $step['receipt'];
                } else {
                    $what = $step['scan'];
                }
                $times = isset($step['times']) ? (int) $step['times'] : 1;
                for ($i = 0; $i < $times; $i++) {
                    $requests[] = array('add', array('item' => $what));
                }
                break;
            case 'edit':
                $requests[] = array('edit_item/' . $step['line'], null);
                break;
            case 'delete_item':
                $requests[] = array('delete_item/' . $step['line'], array());
                break;
            case 'pay':
                $requests[] = array('add_payment', null);
                break;
            case 'delete_payment':
                $requests[] = array('delete_payment/' . rawurlencode($step['type']), array());
                break;
            case 'comment':
                $requests[] = array('set_comment', array('comment' => $step['text']));
                break;
            case 'invoice_number':
                $requests[] = array('set_invoice_number', array('sales_invoice_number' => $step['value']));
                break;
            case 'price_work_orders':
                $requests[] = array('set_price_work_orders', array('price_work_orders' => $step['value']));
                break;
            case 'payment_type':
                $requests[] = array('set_payment_type', array('selected_payment_type' => $step['type']));
                break;
            case 'complete':
                $requests[] = array('complete', array());
                break;
            case 'suspend':
                $requests[] = array('suspend', array());
                break;
            case 'unsuspend':
                $requests[] = array('unsuspend', array('suspended_sale_id' => (string) $step['sale']));
                break;
            case 'cancel':
                $requests[] = array('cancel', array());
                break;
            case 'delete_sale':
                $requests[] = array('delete/' . $step['sale'], array());
                break;
            case 'recv_mode':
                $requests[] = array('change_mode', array('mode' => $step['mode']));
                break;
            case 'recv_supplier':
                $requests[] = array('select_supplier', array('supplier' => (string) $ids['supplier'][$step['supplier']]));
                break;
            case 'recv_add':
                $requests[] = array('add', array('item' => isset($step['item']) ? (string) $ids['item'][$step['item']] : (isset($step['kit']) ? 'KIT ' . $ids['kit'][$step['kit']] : $step['scan'])));
                break;
            case 'recv_edit':
                $requests[] = array('edit_item/' . $step['line'], null);
                break;
            case 'recv_complete':
                $requests[] = array('complete', array('payment_type' => isset($step['payment_type']) ? $step['payment_type'] : 'Cash', 'amount_tendered' => isset($step['amount_tendered']) ? $step['amount_tendered'] : ''));
                break;
            default:
                throw new RuntimeException("step $index: unknown op $op");
        }

        $entry = array('op' => $op, 'input' => $step);
        foreach ($requests as $ri => $rq) {
            list($action, $post) = $rq;
            if ($op === 'edit') {
                $form = $register['form']['lines'];
                $key = (string) $step['line'];
                if (!isset($form[$key])) {
                    throw new RuntimeException("step $index: no cart line $key on the register");
                }
                $post = gm_edit_post($form[$key], $step, array('description', 'serialnumber', 'price', 'quantity', 'discount', 'discount_type', 'location', 'discounted_total'));
            } elseif ($op === 'recv_edit') {
                $form = $recv_page['form']['lines'];
                $key = (string) $step['line'];
                $post = gm_edit_post($form[$key], $step, array('description', 'serialnumber', 'exp_date', 'cost', 'srp', 'quantity', 'receiving_quantity', 'location'));
                if (isset($step['discount'])) {
                    $post['discount'] = (string) $step['discount'];
                }
            } elseif ($op === 'pay') {
                $type = $step['type'];
                if ($type === 'Gift Card') {
                    $amount = $step['giftcard'];
                } elseif (array_key_exists('amount', $step) && is_string($step['amount']) && strpos($step['amount'], '@') === 0) {
                    $amount = gm_amount($step['amount'], $register, $type, (int) $ctx->decimals);
                } elseif (array_key_exists('amount', $step)) {
                    $amount = (string) $step['amount'];
                } elseif ($type === 'Cash' && $register['cash_mode'] === '1') {
                    $amount = $register['form']['amount_tendered_cash_mode'];
                } else {
                    $amount = $register['form']['amount_tendered'];
                }
                $post = array('payment_type' => $type, 'amount_tendered' => $amount);
            }

            if ($op === 'complete' && empty($step['force']) && $register !== null && !$register['form']['complete_offered']) {
                $entry['ui_blocked'] = 'the register does not offer Complete here (payments do not cover the total); add "force": true to post it anyway';
                continue;
            }

            $route = "$ctl/$action";
            $r = gm_request($ctx, $route, 'POST', $post);
            gm_assert_ok($r, "step $index ($op)");
            $req_out = array('route' => preg_replace('/^golden_/', '', $route), 'post' => (object) $post);
            if (count($requests) > 1) {
                $entry['requests'][] = $req_out;
            } else {
                $entry['request'] = $req_out;
            }
            $page = gm_last_page($r);
            if ($page !== null) {
                if (strpos($page['view'], 'sales/register') === 0) {
                    $register = $page;
                }
                if ($page['view'] === 'receivings/receiving') {
                    $recv_page = $page;
                }
            }
            if (count($requests) > 1 && $ri < count($requests) - 1) {
                continue;
            }
            // null: the reference app rendered no page (complete() shows nothing when the sale could not be saved)
            $entry['page'] = gm_strip_form($page);
            if (count($r['pages']) > 1) {
                $entry['pages_before'] = array_map('gm_strip_form', array_slice($r['pages'], 0, -1));
            }
            if (!empty($r['session'])) {
                $entry['session'] = $r['session'];
            }
            if (!empty($r['php_messages'])) {
                $entry['php_messages'] = $r['php_messages'];
            }
            if (!empty($r['db_errors'])) {
                $entry['db_errors'] = $r['db_errors'];
            }

            // after a sale is saved: the reprinted receipt and the takings row, read back from the database
            if (($op === 'complete' || $op === 'suspend') && $page !== null && !empty($page['sale_id_num']) && $page['sale_id_num'] !== '-1') {
                $sale_id = $page['sale_id_num'];
                $rp = gm_request($ctx, "golden_sales/receipt/$sale_id", 'GET', array(), false);
                gm_assert_ok($rp, "reprint of sale $sale_id");
                $entry['reprint'] = gm_strip_form(gm_last_page($rp));
                $tk = gm_request($ctx, "golden_sales/golden_takings/$sale_id", 'GET', array(), false);
                gm_assert_ok($tk, "takings of sale $sale_id");
                $entry['takings'] = $tk['takings'];
            }
            if ($op === 'complete' || $op === 'cancel') {
                $sales_open = false;
            }
            if ($op === 'recv_complete') {
                $recv_open = false;
            }
        }
        $steps_out[] = $entry;
    }
    return $steps_out;
}

/**
 * What the cashier types into "amount tendered" for a symbolic amount, read off the register as it shows it:
 *   @total       the sale total shown for this payment type (the cash-rounded total in cash mode)
 *   @remaining   that total less the payments shown as received
 *   @half        half of the remaining amount (rounded up to the currency's decimals)
 *   @roundup:N   the remaining amount rounded up to a multiple of N (a 100-peso bill for 87.50, ...)
 * Written as a plain number (no thousands separator), as a person types it.
 */
function gm_amount($spec, $register, $type, $decimals)
{
    // read off the screen: to_currency_no_money() of the register's amounts (the shop's locale, ICU rounding)
    $shown = $register['form']['shown'];
    $cash = $type === 'Cash' && $register['cash_mode'] === '1';
    $total = str_replace(',', '', $cash ? $shown['cash_total'] : $shown['non_cash_total']);
    $paid = str_replace(',', '', $shown['payments_total']);
    $remaining = bcsub($total, $paid, $decimals);
    if ($spec === '@total') {
        return $total;
    }
    if ($spec === '@remaining') {
        return $remaining;
    }
    if ($spec === '@half') {
        $unit = $decimals > 0 ? '0.' . str_repeat('0', $decimals - 1) . '1' : '1';
        $half = bcdiv($remaining, '2', $decimals);
        return bccomp(bcmul($half, '2', $decimals), $remaining, $decimals) < 0 ? bcadd($half, $unit, $decimals) : $half;
    }
    if (preg_match('/^@roundup:(\d+)$/', $spec, $m)) {
        return number_format(ceil((float) $remaining / (int) $m[1]) * (int) $m[1], $decimals, '.', '');
    }
    throw new RuntimeException("unknown amount $spec");
}

function gm_strip_form($page)
{
    if ($page === null) {
        return null;
    }
    // the form field values were only needed to build the next request (recorded as 'request'); keep what decides
    if (isset($page['form'])) {
        $page['ui'] = array_intersect_key($page['form'], array_flip(array('complete_offered', 'amount_tendered', 'amount_tendered_cash_mode')));
        unset($page['form']);
    }
    // item facts that are not computed (the stored row keeps the cost; stock is in db.item_quantities)
    foreach ($page['lines'] as $i => $line) {
        unset($page['lines'][$i]['cart_key'], $page['lines'][$i]['item_location'], $page['lines'][$i]['cost_price'], $page['lines'][$i]['in_stock']);
        if (isset($line['is_serialized']) && $line['is_serialized'] !== '1') {
            unset($page['lines'][$i]['is_serialized']);
        }
    }
    return $page;
}

function gm_assert_ok($result, $what)
{
    if (!empty($result['fatal'])) {
        throw new RuntimeException("$what: PHP fatal error: " . $result['fatal']);
    }
    if (!empty($result['incomplete'])) {
        throw new RuntimeException("$what: " . $result['incomplete'] . ' ' . (isset($result['output']) ? trim(strip_tags($result['output'])) : ''));
    }
}

/** Datetimes and today's date become placeholders: they are the clock, not money. */
function gm_normalize($value, $today)
{
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $value[$k] = gm_normalize($v, $today);
        }
        return $value;
    }
    if (is_string($value)) {
        if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $value)) {
            return '{NOW}';
        }
        if ($value === $today) {
            return '{TODAY}';
        }
    }
    return $value;
}

function gm_worker($k, $of, $files, $opts)
{
    $db = gm_db();
    $layout = gm_base_layout($db);
    $baseline = json_decode(file_get_contents(HARNESS . '/baseline.json'), true);
    $source = json_decode(file_get_contents(GM_ROOT . '/app/GOLDEN_SOURCE.json'), true);
    $dbname = "golden_w$k";
    $failures = 0;
    foreach ($files as $i => $file) {
        if ($i % $of !== $k - 1) {
            continue;
        }
        $id = basename($file, '.json');
        $scenario = json_decode(file_get_contents($file), true);
        $started = microtime(true);
        try {
            if (!is_array($scenario) || !isset($scenario['steps'])) {
                throw new RuntimeException('not a scenario (JSON with "steps")');
            }
            $dir = GM_ROOT . "/runs/w$k/$id";
            if (is_dir($dir)) {
                array_map('unlink', glob("$dir/*"));
            } else {
                mkdir($dir, 0777, true);
            }
            gm_reset($db, $dbname, $layout);
            $ids = gm_seed($db, $baseline, $scenario);
            $effective = gm_effective($db, $baseline);
            $tz = new DateTimeZone($effective['config']['timezone']);
            $clock = new DateTime('now', $tz);
            $ctx = (object) array('dir' => $dir, 'seq' => 0, 'dbname' => $dbname, 'session' => "$dir/session.ser", 'ids' => $ids, 'decimals' => $effective['config']['currency_decimals']);
            // signed in as the harness cashier (Employee::login sets exactly this)
            file_put_contents($ctx->session, serialize(array('person_id' => '1')));
            $steps = gm_play($ctx, $scenario);
            $fixture = array(
                'id' => $id,
                'family' => isset($scenario['family']) ? $scenario['family'] : null,
                'title' => isset($scenario['title']) ? $scenario['title'] : null,
                'recorded_from' => $source,
                'clock' => array('date' => '{TODAY}', 'note' => 'sale_time and other datetimes are {NOW}, today is {TODAY}; tokens such as %y in a number format use the recording date ' . $clock->format('Y-m-d')),
                'ids' => $ids,
                'effective' => $effective,
                'steps' => $steps,
                'db' => gm_db_snapshot($db),
            );
            $fixture = gm_normalize($fixture, $clock->format('Y-m-d'));
            $fixture['clock']['recorded'] = $clock->format('Y-m-d');
            $json = gm_json($fixture);
            $target = $opts['out'] . "/$id.json";
            if ($opts['check']) {
                $old = is_file($target) ? json_decode(file_get_contents($target), true) : null;
                $diff = gm_diff($old, json_decode($json, true), '');
                if ($diff !== null) {
                    echo "diff $id: $diff\n";
                    $failures++;
                    continue;
                }
            } else {
                file_put_contents($target, $json);
            }
            printf("ok %s (%d steps, %.1fs)\n", $id, count($steps), microtime(true) - $started);
        } catch (Exception $e) {
            echo "fail $id: " . str_replace("\n", ' ', $e->getMessage()) . "\n";
            $failures++;
        }
    }
    return $failures ? 1 : 0;
}

/** First difference between two decoded fixtures (ignoring the recording date), or null. */
function gm_diff($a, $b, $path)
{
    if ($path === '/clock' || $path === '/recorded_from') {
        return null;
    }
    if (is_array($a) && is_array($b)) {
        foreach ($a as $k => $v) {
            if (!array_key_exists($k, $b)) {
                return "$path/$k missing in the new run";
            }
            $d = gm_diff($v, $b[$k], "$path/$k");
            if ($d !== null) {
                return $d;
            }
        }
        foreach ($b as $k => $v) {
            if (!array_key_exists($k, $a)) {
                return "$path/$k new in this run";
            }
        }
        return null;
    }
    if ($a !== $b) {
        return "$path: " . json_encode($a, JSON_UNESCAPED_UNICODE) . ' became ' . json_encode($b, JSON_UNESCAPED_UNICODE);
    }
    return null;
}

/**
 * Fixture text: JSON indented by two spaces, with every object or list that fits in 300 characters written on one
 * line (a cart line, a tax, a payment, a database row each become one line: small files, readable diffs).
 */
function gm_json($value)
{
    return gm_json_value($value, '') . "\n";
}

function gm_json_value($value, $indent)
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (!is_array($value) && !is_object($value)) {
        return json_encode($value, $flags);
    }
    $flat = json_encode($value, $flags);
    $is_list = is_array($value) && ($value === array() || array_keys($value) === range(0, count($value) - 1));
    if (strlen($flat) + strlen($indent) <= 300 || (is_array($value) && $value === array()) || (is_object($value) && !get_object_vars($value))) {
        // one line, with a space after each comma and colon of the structure
        return preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"|[,:]/u', function ($m) {
            return $m[0] === ',' ? ', ' : ($m[0] === ':' ? ': ' : $m[0]);
        }, $flat);
    }
    $inner = $indent . '  ';
    $parts = array();
    foreach ((array) $value as $k => $v) {
        $parts[] = $inner . ($is_list ? '' : json_encode((string) $k, $flags) . ': ') . gm_json_value($v, $inner);
    }
    return ($is_list ? '[' : '{') . "\n" . implode(",\n", $parts) . "\n" . $indent . ($is_list ? ']' : '}');
}

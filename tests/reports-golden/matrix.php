<?php
/*
 * Report golden master: writes the input matrix of one dataset (tests/reports-golden/matrix/<dataset>.json).
 *
 *   php matrix.php --dataset=pgt --db=<the shop copy> [--socket=<mariadb socket>] [--heavy]
 *
 * Reads the shop's MySQL copy through the read-only account made by setup.sh (SELECT only) to pick inputs that have
 * data: the busiest day, the last day, the busiest calendar month, the last full calendar year and all time
 * (2010-01-01, the reference app's "All Time", to the day before "now"); every sale type; all locations and each location that
 * has sales; both discount types; the 3 customers / employees / suppliers with the most sales; discounts 0/10/20.
 * "now" is the day after the last sale, at noon (a second "now" mid-data for Item ratings). The matrix holds ids
 * and dates only, no names. --heavy (the 300k-sale shop) leaves out the runs the reference app cannot finish in reasonable
 * time: the per-sale loop reports (detailed sales, specific customer/employee/discount) over all time, and over a
 * year for every sale type but "complete" (detailed sales: all locations only; specific employee: the first one).
 * Runs under PHP 7.4 or 8.x (mysqli). Deterministic: the same database gives the same file.
 */
$opts = getopt('', array('dataset:', 'db:', 'heavy', 'out:', 'socket:', 'user:', 'password-file:'));
$dataset = isset($opts['dataset']) ? $opts['dataset'] : null;
$db = isset($opts['db']) ? $opts['db'] : null;
if (!$dataset || !$db || !preg_match('/^[a-z0-9_]+$/', $dataset) || !preg_match('/^[a-z0-9_]+$/', $db)) {
    fwrite(STDERR, "usage: php matrix.php --dataset=pgt --db=<the shop copy> [--socket=<mariadb socket>] [--heavy]\n");
    exit(2);
}
$heavy = isset($opts['heavy']);
$home = getenv('HOME');
$socket = isset($opts['socket']) ? $opts['socket'] : (string) getenv('RG_SOCKET');
$user = isset($opts['user']) ? $opts['user'] : 'rpos_report_ro';
$pass_file = isset($opts['password-file']) ? $opts['password-file'] : $home . '/.local/share/radiance-pos-bench/report-fixtures/.ro-password';
$out = isset($opts['out']) ? $opts['out'] : __DIR__ . '/matrix/' . $dataset . '.json';

$m = new mysqli('localhost', $user, trim((string) @file_get_contents($pass_file)), $db, 0, $socket);
if ($m->connect_errno) {
    fwrite(STDERR, 'connect: ' . $m->connect_error . "\n");
    exit(3);
}
$m->set_charset('utf8');
$m->query('SET SESSION TRANSACTION READ ONLY');
// the copy's table prefix: the name of its app_config table, less "app_config"
$p = (string) one($m, "SELECT LEFT(table_name, LENGTH(table_name) - 10) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '%app\\\\_config' ORDER BY LENGTH(table_name) LIMIT 1");

function rows($m, $sql)
{
    $r = $m->query($sql);
    if ($r === false) {
        fwrite(STDERR, "query failed: $sql\n" . $m->error . "\n");
        exit(3);
    }
    return $r->fetch_all(MYSQLI_ASSOC);
}
function one($m, $sql)
{
    $r = rows($m, $sql);
    return $r ? reset($r[0]) : null;
}

$last_day = one($m, 'SELECT DATE(MAX(sale_time)) FROM ' . $p . 'sales');
$busy_day = one($m, 'SELECT DATE(sale_time) d FROM ' . $p . 'sales WHERE sale_status = 0 GROUP BY d ORDER BY COUNT(*) DESC, d DESC LIMIT 1');
$busy_month = one($m, "SELECT DATE_FORMAT(sale_time, '%Y-%m') mo FROM {$p}sales WHERE sale_status = 0 GROUP BY mo ORDER BY COUNT(*) DESC, mo DESC LIMIT 1");
$years = rows($m, 'SELECT YEAR(sale_time) y, MIN(sale_time) lo, MAX(sale_time) hi FROM ' . $p . 'sales GROUP BY y ORDER BY y');
$now_day = date('Y-m-d', strtotime($last_day . ' +1 day'));
$year = null;
foreach ($years as $y) {
    if ($y['y'] < substr($now_day, 0, 4) && substr($y['lo'], 5, 2) <= '01') {
        $year = $y['y'];
    }
}
if ($year === null) {
    $year = end($years)['y'] - (count($years) > 1 ? 1 : 0);
}
$now = $now_day . ' 12:00:00';
$mid_day = one($m, 'SELECT DATE(sale_time) FROM ' . $p . 'sales ORDER BY sale_id LIMIT 1 OFFSET ' . (int) floor(one($m, 'SELECT COUNT(*) FROM ' . $p . 'sales') / 2));
$now_mid = date('Y-m-d', strtotime($mid_day . ' +1 day')) . ' 12:00:00';

$ranges = array(
    'day_busy' => array($busy_day, $busy_day),
    'day_last' => array($last_day, $last_day),
    'month' => array($busy_month . '-01', date('Y-m-t', strtotime($busy_month . '-01'))),
    'year' => array($year . '-01-01', $year . '-12-31'),
    'all' => array('2010-01-01', $last_day),
);
$sale_types = array('complete', 'sales', 'quotes', 'work_orders', 'canceled', 'returns', 'all');
$sale_locations = array_map('intval', array_column(rows($m, 'SELECT DISTINCT item_location l FROM ' . $p . 'sales_items ORDER BY l'), 'l'));
$recv_locations = array_map('intval', array_column(rows($m, 'SELECT DISTINCT item_location l FROM ' . $p . 'receivings_items ORDER BY l'), 'l'));
$all_locations = array_map('intval', array_column(rows($m, 'SELECT location_id l FROM ' . $p . 'stock_locations ORDER BY l'), 'l'));
$customers = array_map('intval', array_column(rows($m, 'SELECT customer_id c FROM ' . $p . 'sales WHERE customer_id IS NOT NULL GROUP BY customer_id ORDER BY COUNT(*) DESC, customer_id LIMIT 3'), 'c'));
$employees = array_map('intval', array_column(rows($m, 'SELECT employee_id e FROM ' . $p . 'sales GROUP BY employee_id ORDER BY COUNT(*) DESC, employee_id LIMIT 3'), 'e'));
$suppliers = array_map('intval', array_column(rows($m, 'SELECT i.supplier_id s FROM ' . $p . 'sales_items si JOIN ' . $p . 'items i ON i.item_id = si.item_id WHERE i.supplier_id IS NOT NULL GROUP BY i.supplier_id ORDER BY COUNT(*) DESC, i.supplier_id LIMIT 3'), 's'));

$runs = array();
$add = function ($report, $tag, $params) use (&$runs, $now) {
    $params['now'] = isset($params['now']) ? $params['now'] : $now;
    $id = $report . '.' . $tag;
    $runs[$id] = array('id' => $id, 'report' => $report, 'params' => $params);
};
$dates = function ($range) use ($ranges) {
    return array('start_date' => $ranges[$range][0], 'end_date' => $ranges[$range][1]);
};
// the per-sale loop reports on the big shop: no all-time run, and a year only for "complete"
$loop_ok = function ($range, $type) use ($heavy) {
    return !$heavy || ($range !== 'all' && ($range !== 'year' || $type === 'complete'));
};

$summary = array('summary_sales', 'summary_categories', 'summary_customers', 'summary_suppliers', 'summary_items',
    'summary_employees', 'summary_taxes', 'summary_sales_taxes');
foreach (array_merge($summary, array('detailed_sales')) as $report) {
    foreach ($ranges as $range => $_) {
        foreach ($sale_types as $type) {
            if ($report === 'detailed_sales' && !$loop_ok($range, $type)) {
                continue;
            }
            $add($report, "$range.$type.all", $dates($range) + array('sale_type' => $type, 'location_id' => 'all'));
        }
        foreach ($sale_locations as $loc) {
            if ($report === 'detailed_sales' && (!$loop_ok($range, 'complete') || ($heavy && $range === 'year'))) {
                continue;
            }
            $add($report, "$range.complete.loc$loc", $dates($range) + array('sale_type' => 'complete', 'location_id' => $loc));
        }
    }
}
foreach ($ranges as $range => $_) {
    foreach ($sale_types as $type) {
        foreach (array(0, 1) as $dt) {
            $add('summary_discounts', "$range.$type.all.dt$dt", $dates($range) + array('sale_type' => $type, 'location_id' => 'all', 'discount_type' => $dt));
        }
    }
    foreach ($sale_locations as $loc) {
        foreach (array(0, 1) as $dt) {
            $add('summary_discounts', "$range.complete.loc$loc.dt$dt", $dates($range) + array('sale_type' => 'complete', 'location_id' => $loc, 'discount_type' => $dt));
        }
    }
    $add('summary_payments', $range, $dates($range));
    $add('summary_expenses_categories', $range, $dates($range) + array('sale_type' => '0'));
    $add('summary_dashboards', $range, $dates($range));
    foreach (array('all', 'receiving', 'returns', 'requisitions') as $rt) {
        $add('detailed_receivings', "$range.$rt.all", $dates($range) + array('receiving_type' => $rt, 'location_id' => 'all'));
        foreach ($recv_locations as $loc) {
            $add('detailed_receivings', "$range.$rt.loc$loc", $dates($range) + array('receiving_type' => $rt, 'location_id' => $loc));
        }
    }
}
// graphical versions: the same models, the chart series the controller builds
foreach ($ranges as $range => $_) {
    foreach (array('complete', 'all') as $type) {
        foreach (array('sales', 'categories', 'customers', 'suppliers', 'items', 'employees', 'taxes', 'sales_taxes', 'payments') as $g) {
            $add("graphical_summary_$g", "$range.$type.all", $dates($range) + array('sale_type' => $type, 'location_id' => 'all'));
        }
        foreach (array(0, 1) as $dt) {
            $add('graphical_summary_discounts', "$range.$type.all.dt$dt", $dates($range) + array('sale_type' => $type, 'location_id' => 'all', 'discount_type' => $dt));
        }
        $add('graphical_summary_expenses_categories', "$range.$type", $dates($range) + array('sale_type' => $type));
    }
}
// The reference app's graphical payments report with a location (its query names a table it does not join)
$add('graphical_summary_payments', 'month.complete.loc' . $sale_locations[0], $dates('month') + array('sale_type' => 'complete', 'location_id' => $sale_locations[0]));

$payment_types = array('cash', 'due', 'check', 'credit', 'debit', 'invoices');
foreach ($ranges as $range => $_) {
    foreach ($customers as $c) {
        foreach ($sale_types as $type) {
            if ($loop_ok($range, $type)) {
                $add('specific_customer', "$range.c$c.$type.all", $dates($range) + array('customer_id' => $c, 'sale_type' => $type, 'payment_type' => 'all'));
            }
        }
        foreach ($payment_types as $pt) {
            if ($loop_ok($range, 'complete')) {
                $add('specific_customer', "$range.c$c.complete.$pt", $dates($range) + array('customer_id' => $c, 'sale_type' => 'complete', 'payment_type' => $pt));
            }
        }
    }
    foreach ($employees as $ei => $e) {
        foreach ($sale_types as $type) {
            if ($loop_ok($range, $type) && !($heavy && $range === 'year' && $ei > 0)) {
                $add('specific_employee', "$range.e$e.$type", $dates($range) + array('employee_id' => $e, 'sale_type' => $type));
            }
        }
    }
    foreach ($suppliers as $s) {
        foreach ($sale_types as $type) {
            $add('specific_supplier', "$range.s$s.$type", $dates($range) + array('supplier_id' => $s, 'sale_type' => $type));
        }
    }
    foreach (array(0, 10, 20) as $d) {
        foreach (array(0, 1) as $dt) {
            foreach (array('complete', 'sales', 'returns', 'canceled', 'all') as $type) {
                if ($loop_ok($range, $type) && ($d === 0 ? $range !== 'year' || !$heavy : true)) {
                    $add('specific_discount', "$range.d$d.dt$dt.$type", $dates($range) + array('discount' => $d, 'sale_type' => $type, 'discount_type' => $dt));
                }
            }
        }
    }
}
$add('inventory_low', 'all', array());
foreach (array('all', 'zero_and_less', 'more_than_zero') as $count) {
    $add('inventory_summary', "all.$count", array('location_id' => 'all', 'item_count' => $count));
    foreach ($all_locations as $loc) {
        $add('inventory_summary', "loc$loc.$count", array('location_id' => $loc, 'item_count' => $count));
    }
    $add('inventory_rating', "all.$count", array('location_id' => 'all', 'item_count' => $count));
}
$add('inventory_rating', 'all.all.now_mid', array('location_id' => 'all', 'item_count' => 'all', 'now' => $now_mid));
$add('inventory_rating', 'loc' . $all_locations[0] . '.all', array('location_id' => $all_locations[0], 'item_count' => 'all'));

// the other branch of the money settings, on the same rows: prices with tax included, reports by date AND time
foreach (array('summary_sales', 'summary_items', 'summary_taxes', 'detailed_sales', 'summary_payments', 'specific_employee') as $report) {
    $p = $dates('day_busy') + array('sale_type' => 'complete', 'location_id' => 'all', 'config' => array('tax_included' => '1'));
    if ($report === 'specific_employee') {
        $p = $dates('day_busy') + array('employee_id' => $employees[0], 'sale_type' => 'complete', 'config' => array('tax_included' => '1'));
    }
    $add($report, 'day_busy.tax_included', $p);
    $p2 = $dates('month') + array('sale_type' => 'complete', 'location_id' => 'all', 'config' => array('tax_included' => '1'));
    if ($report === 'specific_employee') {
        $p2 = $dates('month') + array('employee_id' => $employees[0], 'sale_type' => 'complete', 'config' => array('tax_included' => '1'));
    }
    $add($report, 'month.tax_included', $p2);
}
foreach (array('summary_sales', 'detailed_sales', 'summary_payments') as $report) {
    $p = array('start_date' => $busy_day . ' 09:00:00', 'end_date' => $busy_day . ' 15:30:00', 'sale_type' => 'complete',
        'location_id' => 'all', 'config' => array('date_or_time_format' => '1'));
    $add($report, 'day_busy.datetime', $p);
}

$matrix = array(
    'dataset' => $dataset,
    'db' => $db,
    'generated_from' => 'tests/reports-golden/matrix.php' . ($heavy ? ' --heavy' : ''),
    'now' => $now,
    'ranges' => $ranges,
    'runs' => array_values($runs),
);
file_put_contents($out, json_encode($matrix, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo count($runs) . " runs -> $out\n";

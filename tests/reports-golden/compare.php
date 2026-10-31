<?php
/*
 * Report golden master, step 3: runs rpos-report (through core/Reports.php) on the SQLite copy of a shop for every
 * recorded the reference app run and compares every figure.
 *
 *   php tests/reports-golden/compare.php --dataset=pgt [--db=pos.sqlite] [--bin=rpos-report] [--filter=text]
 *       [--verbose] [--results]
 *
 * For each fixture (FIXTURES/<dataset>/<run>.json.gz, recorded by record.php from the real reference app):
 *   - DISPLAY: every cell and summary figure the reference app's page shows ("₱1,234.56", "12", "10.00%", "02/17/2026 01:18 PM")
 *     is read back as a number at the column's scale and must EQUAL the engine's integer (the owner: "if .27 then it
 *     must be .27"); texts must be equal (the reference app's NULL shows as "");
 *   - EXACT: the value the reference app model handed the controller (MySQL's DECIMAL text, or PHP's float) must equal the
 *     engine's exact value ("_exact") numerically (bcmath at 40 digits; floats as floats);
 *   - ORDER: rows in the same order; where the reference app's ORDER BY has equal keys (MariaDB orders those its own way) the
 *     rows are matched by content and the engine's sort keys ("_order") must be in order along the reference app's rows.
 * A run where the reference app itself failed (a database error, no page) passes when the engine refuses it too; when the engine
 * answers it is listed as "the reference app failed".
 * Prints a table per report; --results writes tests/reports-golden/RESULTS-<dataset>.md (counts only, no names).
 * The detailed differences (which may contain names) go to FIXTURES/<dataset>/compare-report.json, outside git.
 */
require __DIR__ . '/../../core/autoload.php';

use Radiance\Reports;

$opts = getopt('', array('dataset:', 'db:', 'bin:', 'filter:', 'verbose', 'results', 'fixtures:'));
$recorded_with = array();
$recorded_env = '?';
$dataset = $opts['dataset'] ?? '';
if (!preg_match('/^[a-z0-9_]+$/', $dataset)) {
    fwrite(STDERR, "usage: compare.php --dataset=pgt [--db=pos.sqlite] [--bin=rpos-report] [--filter=text] [--verbose] [--results]\n");
    exit(2);
}
$home = getenv('HOME');
$fix_root = $opts['fixtures'] ?? (getenv('FIXTURES') ?: $home . '/.local/share/radiance-pos-bench/report-fixtures');
$fix_dir = $fix_root . '/' . $dataset;
$default_db = array('pgt' => $fix_root . '/pgt.sqlite', 'hss' => $home . '/.local/share/radiance-pos-bench/hss/pos.sqlite');
$db = $opts['db'] ?? ($default_db[$dataset] ?? '');
$root = dirname(__DIR__, 2);
$bin = $opts['bin'] ?? null;
if ($bin === null) {
    foreach (array($root . '/bin/rpos-report', $root . '/reports/target/release/rpos-report', $root . '/reports/target/debug/rpos-report') as $b) {
        if (is_executable($b)) {
            $bin = $b;
            break;
        }
    }
}
$verbose = isset($opts['verbose']);
$matrix = json_decode((string) file_get_contents(__DIR__ . '/matrix/' . $dataset . '.json'), true);
if (!is_array($matrix) || !$bin || !is_file($db)) {
    fwrite(STDERR, "compare.php: need the matrix, the engine (--bin) and the SQLite copy (--db $db)\n");
    exit(2);
}

/** "₱1,234.56" / "-₱5.00" / "1,234" / "10.00%" / "12.0000" -> integer text at $scale; null when not a number */
function shown_int(?string $s, int $scale, string $symbol): ?string
{
    if ($s === null) {
        return null;
    }
    $t = str_replace(array($symbol, ',', ' ', '%', "\u{a0}"), '', $s);
    if (!preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $t, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
        return null;
    }
    $frac = $m[3] ?? '';
    if (strlen(rtrim($frac, '0')) > $scale) {
        return 'x' . $s; // more decimals than the column: never equal
    }
    $frac = substr(str_pad($frac, $scale, '0'), 0, $scale);
    $v = ltrim(($m[2] === '' ? '0' : $m[2]) . $frac, '0');
    $v = $v === '' ? '0' : $v;
    return ($m[1] === '-' && $v !== '0') ? '-' . $v : $v;
}

/** An engine integer as text ("-12") */
function int_text($v): ?string
{
    if ($v === null) {
        return null;
    }
    return (string) $v;
}

/** Numeric equality of two exact values: decimal texts with bcmath, floats as floats */
function exact_equal($ref, $engine): bool
{
    if ($ref === null || $engine === null) {
        return $ref === $engine || ($ref === '' && $engine === null);
    }
    if (is_float($ref) || is_int($ref)) {
        return (float) $ref == (float) $engine;
    }
    $a = trim((string) $ref);
    $b = trim((string) $engine);
    $num = '/^-?\d+(\.\d+)?$/';
    if (preg_match($num, $a) && preg_match($num, $b)) {
        return bccomp($a, $b, 40) === 0;
    }
    if (is_numeric($a) && is_numeric($b)) {
        return (float) $a == (float) $b;
    }
    return $a === $b;
}

final class Cmp
{
    public array $config;
    public string $symbol;
    public array $cols = array();
    public int $figures = 0;
    public int $exact = 0;
    public int $texts = 0;
    public array $diffs = array();
    public int $tie_reorders = 0;
    /** texts the reference app's page shows altered by xss_clean (tabs, "% 1"...) where the model's own text equals the engine's */
    public int $xss = 0;
    /** payment lists with the same payments in MariaDB's own order */
    public int $pay_order = 0;

    public function __construct(array $config)
    {
        $this->config = $config;
        $this->symbol = (string) ($config['currency_symbol'] ?? '');
    }

    public function diff(string $where, $ref, $engine): void
    {
        if (count($this->diffs) < 200) {
            $this->diffs[] = array('where' => $where, 'ref' => $ref, 'engine' => $engine);
        }
    }

    /** the PHP date() text of an engine date or datetime, as the reference app's to_date / to_datetime print it */
    public function date_text(?string $iso, bool $time): ?string
    {
        if ($iso === null) {
            return null;
        }
        $fmt = $this->config['dateformat'] . ($time ? ' ' . $this->config['timeformat'] : '');
        return date($fmt, strtotime($iso));
    }

    /**
     * Is a displayed cell the engine's value of that column? 1 = equal, 2 = a text equal to the model's own text
     * (the page shows it altered by xss_clean), 3 = a sale's payment list with the same payments in another order
     * (MariaDB's GROUP_CONCAT follows its unstable filesort of all payments by sale), 0 = different
     */
    public function equal(array $col, $shown, $value, $raw = null, bool $has_raw = false): int
    {
        $format = $col['format'];
        $scale = $col['scale'] ?? 0;
        if ($format === 'text' || $col['kind'] === 'text') {
            $b = $value === null ? '' : (string) $value;
            $a = $shown === null ? '' : (string) $shown;
            if ($a === $b) {
                return 1;
            }
            if ($has_raw && ($raw === null ? '' : (string) $raw) === $b) {
                return 2;
            }
            if ($col['key'] === 'payment_type' && strpos($a, ', ') !== false) {
                $x = explode(', ', $a);
                $y = explode(', ', $b);
                sort($x);
                sort($y);
                if ($x === $y) {
                    return 3;
                }
            }
            return 0;
        }
        if ($format === 'date' || $format === 'datetime') {
            return (int) ((string) $shown === (string) $this->date_text($value, $format === 'datetime'));
        }
        if ($shown === null || $shown === '') {
            return (int) ($value === null);
        }
        if ($value === null) {
            return 0;
        }
        return (int) (shown_int((string) $shown, $scale, $this->symbol) === int_text($value));
    }

    /** One displayed cell against the engine's value of that column, counted and recorded */
    public function cell(string $where, array $col, $shown, $value, $raw = null, bool $has_raw = false): bool
    {
        $is_date = $col['format'] === 'date' || $col['format'] === 'datetime';
        if ($is_date || $col['format'] === 'text' || $col['kind'] === 'text') {
            $this->texts++;
        } else {
            $this->figures++;
        }
        $eq = $this->equal($col, $shown, $value, $raw, $has_raw);
        if ($eq === 2) {
            $this->xss++;
        }
        if ($eq === 3) {
            $this->pay_order++;
        }
        if ($eq === 0) {
            $this->diff($where, $shown, $is_date ? $this->date_text($value, $col['format'] === 'datetime') : $value);
            return false;
        }
        return true;
    }

    public function exact_cell(string $where, $ref, $engine): bool
    {
        $this->exact++;
        if (!exact_equal($ref, $engine)) {
            $this->diff($where . ' (exact)', $ref, $engine);
            return false;
        }
        return true;
    }
}

/** engine key => model key, for the exact comparison of a report's rows */
function raw_keys(string $report): array
{
    $base = preg_replace('/^graphical_/', '', $report);
    $money = array('subtotal' => 'subtotal', 'tax' => 'tax', 'total' => 'total', 'cost' => 'cost', 'profit' => 'profit');
    switch ($base) {
        case 'summary_sales':
        case 'summary_customers':
        case 'summary_employees':
            return array('sales' => 'sales', 'quantity' => 'quantity_purchased') + $money;
        case 'summary_categories':
        case 'summary_suppliers':
            return array('quantity' => 'quantity_purchased') + $money;
        case 'summary_items':
            return array('unit_price' => 'unit_price', 'quantity' => 'quantity_purchased') + $money;
        case 'summary_taxes':
            return array('report_count' => 'count', 'subtotal' => 'subtotal', 'tax' => 'tax', 'total' => 'total');
        case 'summary_sales_taxes':
            return array('tax_rate' => 'tax_rate', 'tax' => 'tax');
        case 'summary_discounts':
            return array('total' => 'total', 'count' => 'count');
        case 'summary_payments':
            return array('trans_sales' => 'trans_sales', 'trans_amount' => 'trans_amount', 'trans_payments' => 'trans_payments',
                'trans_refunded' => 'trans_refunded', 'trans_due' => 'trans_due');
        case 'summary_expenses_categories':
            return array('count' => 'count', 'total_amount' => 'total_amount', 'total_tax_amount' => 'total_tax_amount');
        case 'summary_dashboards':
            return array('base_price' => 'base_price', 'sale_price' => 'sale_price', 'profit' => 'profit');
        case 'inventory_low':
            return array('quantity' => 'quantity', 'reorder_level' => 'reorder_level');
        case 'inventory_summary':
            return array('quantity' => 'quantity', 'reorder_level' => 'reorder_level', 'cost_price' => 'cost_price',
                'unit_price' => 'unit_price', 'subtotal' => 'sub_total_value');
        case 'inventory_rating':
            return array('last_week_purchased' => 'last_week_purchased', 'last_month_purchased' => 'last_month_purchased',
                'item_rating_percentage' => 'item_rating_percentage');
        case 'specific_supplier':
            return array('quantity' => 'items_purchased') + $money;
        case 'detailed_receivings':
            return array('quantity' => 'items_purchased', 'total' => 'total', 'profit' => 'profit');
    }
    return array('quantity' => 'items_purchased') + $money; // detailed_sales, specific_*
}

/** The model's key for a displayed text column (the model's own text, before xss_clean) */
function raw_text_key(string $key): string
{
    $map = array('item_name' => 'name', 'customer_name' => 'customer', 'employee_name' => 'employee', 'supplier_name' => 'supplier',
        'tax_name' => 'name', 'tax_percent' => 'percent');
    return $map[$key] ?? $key;
}

/** The raw text of a model row for a display key: [value, found] */
function raw_text(?array $raw, string $key): array
{
    if ($raw === null) {
        return array(null, false);
    }
    foreach (array($key, raw_text_key($key)) as $k) {
        if (array_key_exists($k, $raw)) {
            return array($raw[$k], true);
        }
    }
    return array(null, false);
}

/** The engine row's value for a display key, and its column */
function col_map(array $cols): array
{
    $m = array();
    foreach ($cols as $c) {
        $m[(string) $c['key']] = $c;
    }
    return $m;
}

/**
 * Compares the displayed rows (list of key => shown) with the engine rows; matches by position, or by content where
 * The reference app's order has ties. Returns the pairs (reference index => engine index) or null on a difference.
 */
function match_rows(Cmp $c, string $label, array $shown, array $engine, array $cols, array $skip, array $raws = array()): ?array
{
    $colmap = col_map($cols);
    $row_equal = function (array $s, array $e, string $where, bool $record, ?array $raw) use ($c, $colmap, $skip): bool {
        $ok = true;
        foreach ($s as $k => $v) {
            $k = (string) $k;
            if (in_array($k, $skip, true)) {
                continue;
            }
            if (!empty($e['_separator'])) {
                if ($v !== '--') {
                    $ok = false;
                }
                continue;
            }
            if (!isset($colmap[$k])) {
                if ($record) {
                    $c->diff("$where.$k", $v, '(no such column)');
                }
                $ok = false;
                continue;
            }
            [$rv, $has] = raw_text($raw, $k);
            if ($record) {
                $ok = $c->cell("$where.$k", $colmap[$k], $v, $e[$k] ?? null, $rv, $has) && $ok;
            } elseif ($c->equal($colmap[$k], $v, $e[$k] ?? null, $rv, $has) === 0) {
                return false;
            }
        }
        return $ok;
    };
    if (count($shown) !== count($engine)) {
        $c->diff("$label.rows", count($shown), count($engine));
        return null;
    }
    $pairs = array();
    $positional = true;
    foreach ($shown as $i => $s) {
        if (!$row_equal($s, $engine[$i], "{$label}[$i]", false, $raws[$i] ?? null)) {
            $positional = false;
            break;
        }
    }
    if ($positional) {
        foreach ($shown as $i => $s) {
            $row_equal($s, $engine[$i], "{$label}[$i]", true, $raws[$i] ?? null);
            $pairs[$i] = $i;
        }
        return $pairs;
    }
    // ties: match each the reference app row to an unused engine row with the same content (searching outwards from the same
    // position), then check that the engine's sort keys are in order along the reference app's rows
    $used = array();
    $n = count($engine);
    foreach ($shown as $i => $s) {
        $found = null;
        for ($d = 0; $d < $n && $found === null; $d++) {
            foreach ($d === 0 ? array($i) : array($i - $d, $i + $d) as $j) {
                if ($j >= 0 && $j < $n && !isset($used[$j]) && $row_equal($s, $engine[$j], "{$label}[$i]", false, $raws[$i] ?? null)) {
                    $found = $j;
                    break;
                }
            }
        }
        if ($found === null) {
            // report the difference against the same position
            $c->diff("{$label}[$i].unmatched", $s, $engine[$i] ?? null);
            $row_equal($s, $engine[$i], "{$label}[$i]", true, $raws[$i] ?? null);
            return null;
        }
        $used[$found] = true;
        $pairs[$i] = $found;
    }
    $prev = null;
    foreach ($pairs as $i => $j) {
        $key = $engine[$j]['_order'] ?? null;
        if ($key === null || ($prev !== null && strcmp($prev, $key) > 0)) {
            $c->diff("{$label}[$i].order", array('ref_row' => $i, 'engine_row' => $j, 'key' => $key, 'previous' => $prev), null);
            return null;
        }
        $prev = $key;
    }
    foreach ($pairs as $i => $j) {
        $row_equal($shown[$i], $engine[$j], "{$label}[$i]", true, $raws[$i] ?? null);
    }
    $c->tie_reorders++;
    return $pairs;
}

/** The figures a summary shows against the engine summary */
function compare_summary(Cmp $c, array $display, ?array $engine, array $cols, ?array $after = null): bool
{
    $ok = true;
    $colmap = col_map($cols);
    // The reference app at 17ace1a: the "After tax" figure under the Profit total (html '' = not shown); a fixture recorded by a
    // The reference app without it has null here and nothing to compare
    if ($after !== null) {
        $e = $engine['profit_after_tax'] ?? null;
        $html = (string) ($after['html'] ?? '');
        if ($html === '') {
            if ($e !== null) {
                $c->diff('summary.profit_after_tax', '(not shown)', $e);
                $ok = false;
            }
        } elseif (!isset($colmap['profit_after_tax'])) {
            $c->diff('summary.profit_after_tax', $html, '(no such column)');
            $ok = false;
        } else {
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
            $label = (string) ($after['label'] ?? '');
            if ($label !== '' && strpos($text, $label . ' ') === 0) {
                $text = substr($text, strlen($label) + 1);
            }
            $ok = $c->cell('summary.profit_after_tax', $colmap['profit_after_tax'], $text, $e) && $ok;
        }
    }
    foreach ($display as $k => $v) {
        if (!isset($colmap[$k])) {
            $c->diff("summary.$k", $v, '(no such column)');
            $ok = false;
            continue;
        }
        $col = $colmap[$k];
        if ($col['format'] === 'plain' && $col['kind'] === 'quantity') {
            // total_quantity: echoed as PHP's text of the float
            $c->figures++;
            $e = $engine[$k] ?? null;
            $t = $e === null ? null : rtrim(rtrim(Radiance\Money::to_decimal((int) $e, (int) $col['scale']), '0'), '.');
            if ((string) $v !== (string) $t) {
                $c->diff("summary.$k", $v, $t);
                $ok = false;
            }
            continue;
        }
        $ok = $c->cell("summary.$k", $col, $v, $engine[$k] ?? null) && $ok;
    }
    return $ok;
}

/** a detail line (positional, as Reports.php builds it) as key => shown */
function detail_keys(string $report, array $line, array $engine_line, bool $multi): array
{
    if ($report === 'detailed_receivings') {
        $keys = array('item_number', 'name', 'category', 'quantity', 'total', 'discount');
    } else {
        $keys = array('name', 'category', 'item_number', 'description', 'quantity', 'subtotal', 'tax', 'total', 'cost', 'profit', 'discount');
    }
    $out = array();
    foreach ($keys as $i => $k) {
        $out[$k] = $line[$i] ?? null;
    }
    // "4 [Main]" / "5 x 12 [Main]": the quantity carries the receiving pack size and the location
    if (isset($out['quantity'])) {
        $q = (string) $out['quantity'];
        if ($multi && preg_match('/^(.*) \[(.*)\]$/', $q, $m)) {
            $q = $m[1];
            $out['location_name'] = $m[2];
        }
        if ($report === 'detailed_receivings' && preg_match('/^(.*) x (.*)$/', $q, $m)) {
            $q = $m[1];
            $out['receiving_quantity'] = $m[2];
        }
        $out['quantity'] = $q;
    }
    return $out;
}

$runs = array();
foreach ($matrix['runs'] as $r) {
    if (isset($opts['filter']) && strpos($r['id'], $opts['filter']) === false) {
        continue;
    }
    $runs[] = $r;
}
$per_report = array();
$report_out = array();
$timing = array();
$started = microtime(true);
foreach ($runs as $n => $run) {
    $file = $fix_dir . '/' . $run['id'] . '.json.gz';
    $report = $run['report'];
    $stat = &$per_report[$report];
    $stat = $stat ?? array('runs' => 0, 'equal' => 0, 'figures' => 0, 'exact' => 0, 'texts' => 0, 'xss' => 0, 'pay_order' => 0, 'ties' => 0, 'ref_failed' => 0, 'both_refused' => 0, 'different' => 0, 'missing' => 0);
    $stat['runs']++;
    if (!is_file($file)) {
        $stat['missing']++;
        continue;
    }
    $fx = json_decode(gzdecode((string) file_get_contents($file)), true);
    // which the reference app recorded it (a report whose the reference app code changed is recorded again; the others keep theirs)
    $src = $fx['recorded_from'] ?? array();
    $recorded_with[substr((string) ($src['reference_commit'] ?? '?'), 0, 7)][$report] = true;
    $recorded_env = 'PHP ' . ($src['php'] ?? '?') . ', ' . ($src['database'] ?? '?');
    $config = $fx['config'] ?? array();
    date_default_timezone_set($config['timezone'] ?: 'UTC');
    $c = new Cmp($config);
    $params = $run['params'];
    $params['exact'] = true;
    $engine = null;
    $error = null;
    $t0 = microtime(true);
    try {
        $engine = Reports::run($report, $params, $db, $bin, 600);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    $wall = (microtime(true) - $t0) * 1000;
    $view = $fx['views'][0] ?? null;
    $ref_failed = !empty($fx['fatal']) || !empty($fx['db_errors']) || $view === null;
    $status = 'equal';
    if ($ref_failed) {
        $status = $error !== null ? 'both_refused' : 'ref_failed';
    } elseif ($error !== null) {
        $status = 'different';
        $c->diff('engine', 'the reference app answered', $error);
    } else {
        $vars = $view['vars'];
        $cols = $engine['columns'];
        $ok = true;
        $calls = array();
        foreach ($fx['calls'] as $call) {
            $calls[$call['method']] = $call['result'] ?? null;
        }
        $keys = raw_keys($report);
        if ($view['view'] === 'reports/tabular_details') {
            $model = $calls['getData']['summary'] ?? array();
            $model_details = $calls['getData']['details'] ?? array();
            $pairs = match_rows($c, 'rows', $vars['summary_data'], $engine['rows'], $cols, array('edit'), $model);
            $ok = $pairs !== null && $ok;
            $multi = false;
            foreach ($engine['details'] ?? array() as $lines) {
                foreach ($lines as $l) {
                    if (array_key_exists('location_name', $l)) {
                        $multi = true;
                    }
                }
            }
            if ($pairs !== null) {
                $dcols = $engine['detail_columns'] ?? array();
                $dcolmap = col_map($dcols);
                foreach ($pairs as $i => $j) {
                    $e = $engine['rows'][$j];
                    foreach ($keys as $ek => $mk) {
                        $mv = $model[$i][$mk] ?? null;
                        if ($report === 'detailed_sales' && $ek === 'profit') {
                            $mv = (float) ($model[$i]['total'] ?? 0) - (float) ($model[$i]['cost'] ?? 0);
                        }
                        $ok = $c->exact_cell("rows[$i].$ek", $mv, $e['_exact'][$ek] ?? null) && $ok;
                    }
                    $id = (string) $e['id'];
                    $shown_lines = $vars['details_data'][$id] ?? array();
                    $eng_lines = $engine['details'][$id] ?? array();
                    if (count($shown_lines) !== count($eng_lines)) {
                        $c->diff("details[$id].lines", count($shown_lines), count($eng_lines));
                        $ok = false;
                        continue;
                    }
                    foreach ($shown_lines as $li => $line) {
                        $el = $eng_lines[$li];
                        $sl = detail_keys($report, $line, $el, $multi);
                        $ml = $model_details[$i][$li] ?? array();
                        foreach ($sl as $k => $v) {
                            if (!isset($dcolmap[$k])) {
                                continue;
                            }
                            $col = $dcolmap[$k];
                            if ($k === 'discount') {
                                // "10.00%" for a percent discount, to_currency for a fixed one
                                $col = (int) ($el['discount_type'] ?? 0) === 0 ? array('key' => 'discount', 'kind' => 'money', 'scale' => 2, 'format' => 'plain') : $col;
                            }
                            [$rv, $has] = raw_text($ml, $k);
                            $ok = $c->cell("details[$id][$li].$k", $col, $v, $el[$k] ?? null, $rv, $has) && $ok;
                        }
                        $dkeys = $report === 'detailed_receivings'
                            ? array('quantity' => 'quantity_purchased', 'receiving_quantity' => 'receiving_quantity', 'total' => 'total', 'discount' => 'discount')
                            : array('quantity' => 'quantity_purchased', 'subtotal' => 'subtotal', 'tax' => 'tax', 'total' => 'total', 'cost' => 'cost', 'profit' => 'profit', 'discount' => 'discount');
                        foreach ($dkeys as $ek => $mk) {
                            $mv = $ml[$mk] ?? null;
                            if ($report === 'detailed_sales' && $ek === 'profit') {
                                $mv = (float) ($ml['total'] ?? 0) - (float) ($ml['cost'] ?? 0);
                            }
                            $ok = $c->exact_cell("details[$id][$li].$ek", $mv, $el['_exact'][$ek] ?? null) && $ok;
                        }
                    }
                    $shown_rewards = $vars['details_data_rewards'][$id] ?? array();
                    $eng_rewards = $engine['rewards'][$id] ?? array();
                    foreach ($shown_rewards as $ri => $pair) {
                        $c->texts++;
                        $er = $eng_rewards[$ri] ?? array();
                        if ((string) $pair[0] !== (string) ($er['used'] ?? '') || (string) $pair[1] !== (string) ($er['earned'] ?? '')) {
                            $c->diff("rewards[$id][$ri]", $pair, $er);
                            $ok = false;
                        }
                    }
                }
            }
            $ok = compare_summary($c, $fx['display']['summary'] ?? array(), $engine['summary'], $engine['summary_columns'], $fx['display']['profit_after_tax'] ?? null) && $ok;
            foreach (($calls['getSummaryData'] ?? array()) as $k => $v) {
                $ok = $c->exact_cell("summary.$k", $v, $engine['summary']['_exact'][$k] ?? null) && $ok;
            }
        } elseif ($view['view'] === 'reports/graphical') {
            $chart = $engine['chart'] ?? array('labels' => array(), 'series' => array());
            $model_rows = $calls['getData'] ?? array();
            $raw_labels = array();
            foreach (is_array($model_rows) ? $model_rows : array() as $mr) {
                foreach (array('name', 'customer', 'category', 'supplier', 'employee', 'jurisdiction_name', 'percent', 'discount', 'category_name', 'trans_type') as $lk) {
                    if (is_array($mr) && array_key_exists($lk, $mr)) {
                        $raw_labels[] = (string) $mr[$lk];
                        break;
                    }
                }
            }
            // a chart point: its label and its value (or {meta, value}); the engine's points follow its rows, so a
            // point carries its row's sort key and points with equal keys may come in MariaDB's own order
            $aligned = count($engine['rows']) === count($chart['labels']);
            $same = function ($o, $e) {
                if (is_array($o)) {
                    return is_array($e) && exact_equal($o['value'], $e['value'] ?? null) && (string) $o['meta'] === (string) ($e['meta'] ?? '');
                }
                return !is_array($e) && exact_equal($o, $e);
            };
            $label_ok = fn ($i, $j) => (string) $vars['labels_1'][$i] === (string) $chart['labels'][$j]
                || ((count($raw_labels) === count($chart['labels'])) && ($raw_labels[$i] ?? null) === (string) $chart['labels'][$j]);
            $n_o = count($vars['labels_1']);
            $n_e = count($chart['labels']);
            if ($n_o !== $n_e || count($vars['series_data_1']) !== count($chart['series'])) {
                $c->diff('chart.points', $n_o, $n_e);
                $ok = false;
            } else {
                $match = array();
                $used = array();
                $positional = true;
                for ($i = 0; $i < $n_o; $i++) {
                    if (!$label_ok($i, $i) || !$same($vars['series_data_1'][$i], $chart['series'][$i])) {
                        $positional = false;
                        break;
                    }
                }
                for ($i = 0; $i < $n_o; $i++) {
                    if ($positional) {
                        $match[$i] = $i;
                        continue;
                    }
                    $found = null;
                    for ($d = 0; $d < $n_e && $found === null; $d++) {
                        foreach ($d === 0 ? array($i) : array($i - $d, $i + $d) as $j) {
                            if ($j >= 0 && $j < $n_e && !isset($used[$j]) && $label_ok($i, $j) && $same($vars['series_data_1'][$i], $chart['series'][$j])) {
                                $found = $j;
                                break;
                            }
                        }
                    }
                    if ($found === null) {
                        $c->diff("chart.point[$i]", array($vars['labels_1'][$i], $vars['series_data_1'][$i]), array($chart['labels'][$i] ?? null, $chart['series'][$i] ?? null));
                        $ok = false;
                        break;
                    }
                    $used[$found] = true;
                    $match[$i] = $found;
                }
                if (!$positional && $ok) {
                    $prev = null;
                    foreach ($match as $i => $j) {
                        $key = $aligned ? ($engine['rows'][$j]['_order'] ?? null) : null;
                        if ($key === null || ($prev !== null && strcmp($prev, $key) > 0)) {
                            $c->diff("chart.point[$i].order", $j, $key);
                            $ok = false;
                            break;
                        }
                        $prev = $key;
                    }
                    $c->tie_reorders++;
                }
                foreach ($match as $i => $j) {
                    $c->texts++;
                    $point = $vars['series_data_1'][$i];
                    $ep = $chart['series'][$j];
                    if (is_array($point)) {
                        $c->texts++;
                        $ok = $c->exact_cell("chart.series[$i].value", $point['value'], $ep['value'] ?? null) && $ok;
                    } else {
                        $ok = $c->exact_cell("chart.series[$i]", $point, $ep) && $ok;
                    }
                }
            }
            $ok = compare_summary($c, $fx['display']['summary'] ?? array(), $engine['summary'], $engine['summary_columns'], $fx['display']['profit_after_tax'] ?? null) && $ok;
        } else {
            $model = $calls['getData'] ?? array();
            $pairs = match_rows($c, 'rows', $vars['data'], $engine['rows'], $cols, array(), is_array($model) ? array_values($model) : array());
            $ok = $pairs !== null && $ok;
            if ($pairs !== null && is_array($model)) {
                foreach ($pairs as $i => $j) {
                    $e = $engine['rows'][$j];
                    if (!empty($e['_separator'])) {
                        continue;
                    }
                    $mk_list = $keys;
                    if ($report === 'inventory_rating') {
                        foreach ($e as $k => $_) {
                            if (preg_match('/^\d+$/', (string) $k)) {
                                $mk_list[(string) $k] = 'location_' . $k;
                            }
                        }
                    }
                    foreach ($mk_list as $ek => $mk) {
                        if (!array_key_exists((string) $ek, $e)) {
                            continue;
                        }
                        $ok = $c->exact_cell("rows[$i].$ek", $model[$i][$mk] ?? null, $e['_exact'][$ek] ?? null) && $ok;
                    }
                }
            }
            $ok = compare_summary($c, $fx['display']['summary'] ?? array(), $engine['summary'] ?? array(), $engine['summary_columns'] ?? array(), $fx['display']['profit_after_tax'] ?? null) && $ok;
            $summary_raw = $calls['getSummaryData'] ?? null;
            if ($report === 'summary_dashboards' && is_array($summary_raw)) {
                $summary_raw = $summary_raw[0] ?? array();
            }
            if ($report === 'inventory_summary' && is_array($summary_raw)) {
                foreach ($summary_raw as $k => $v) {
                    $ev = $k === 'total_quantity' ? ($engine['summary']['_exact']['_total_quantity_text'] ?? $engine['summary']['_total_quantity_text'] ?? null) : ($engine['summary']['_exact'][$k] ?? null);
                    $ok = $c->exact_cell("summary.$k", $v, $ev) && $ok;
                }
            } elseif (is_array($summary_raw)) {
                foreach ($summary_raw as $k => $v) {
                    $ok = $c->exact_cell("summary.$k", $v, $engine['summary']['_exact'][$k] ?? null) && $ok;
                }
            }
        }
        $status = $ok && !$c->diffs ? 'equal' : 'different';
    }
    $stat[$status]++;
    $stat['figures'] += $c->figures;
    $stat['exact'] += $c->exact;
    $stat['texts'] += $c->texts;
    $stat['ties'] += $c->tie_reorders;
    $stat['xss'] += $c->xss;
    $stat['pay_order'] += $c->pay_order;
    if ($status !== 'equal' && $status !== 'both_refused') {
        $report_out[$run['id']] = array('status' => $status, 'error' => $error, 'diffs' => $c->diffs);
        if ($verbose) {
            echo "  $status {$run['id']}" . ($error ? " ($error)" : '') . "\n";
            foreach (array_slice($c->diffs, 0, 5) as $d) {
                echo '      ' . $d['where'] . ': the reference app ' . json_encode($d['ref'], JSON_UNESCAPED_UNICODE) . ' engine ' . json_encode($d['engine'], JSON_UNESCAPED_UNICODE) . "\n";
            }
        }
    }
    $timing[$run['id']] = array('report' => $report, 'ref_ms' => $fx['timing']['controller_ms'] ?? null,
        'ref_model_ms' => $fx['timing']['model_ms'] ?? null, 'engine_ms' => $engine['timing_ms'] ?? null, 'engine_wall_ms' => round($wall, 1),
        'rows' => $engine !== null ? count($engine['rows']) : null);
    unset($stat);
    if (($n + 1) % 100 === 0) {
        fprintf(STDERR, "  %d/%d\n", $n + 1, count($runs));
    }
}

ksort($per_report);
$tot = array('runs' => 0, 'equal' => 0, 'figures' => 0, 'exact' => 0, 'texts' => 0, 'xss' => 0, 'pay_order' => 0, 'ties' => 0, 'ref_failed' => 0, 'both_refused' => 0, 'different' => 0, 'missing' => 0);
$lines = array();
$lines[] = sprintf('| %-38s | %5s | %5s | %9s | %9s | %7s | %5s | %5s | %5s | %6s | %5s | %5s |', 'report', 'runs', 'equal', 'figures', 'exact', 'texts', 'xss', 'pays', 'ties', 'REF!', 'both!', 'DIFF');
$lines[] = '|' . str_repeat('-', 40) . '|------:|------:|----------:|----------:|--------:|------:|------:|------:|-------:|------:|------:|';
foreach ($per_report as $r => $s) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $s[$k];
    }
    $lines[] = sprintf('| %-38s | %5d | %5d | %9d | %9d | %7d | %5d | %5d | %5d | %6d | %5d | %5d |', $r, $s['runs'], $s['equal'], $s['figures'], $s['exact'], $s['texts'], $s['xss'], $s['pay_order'], $s['ties'], $s['ref_failed'], $s['both_refused'], $s['different'] + $s['missing']);
}
$lines[] = sprintf('| %-38s | %5d | %5d | %9d | %9d | %7d | %5d | %5d | %5d | %6d | %5d | %5d |', '**total**', $tot['runs'], $tot['equal'], $tot['figures'], $tot['exact'], $tot['texts'], $tot['xss'], $tot['pay_order'], $tot['ties'], $tot['ref_failed'], $tot['both_refused'], $tot['different'] + $tot['missing']);
echo implode("\n", $lines), "\n";
printf("%s: %d runs, %d equal, %d different, %d the reference app failed (engine answered), %d refused by both, %d without fixture; %.1f s\n",
    $dataset, $tot['runs'], $tot['equal'], $tot['different'], $tot['ref_failed'], $tot['both_refused'], $tot['missing'], microtime(true) - $started);
file_put_contents($fix_dir . '/compare-report.json', json_encode(array('per_report' => $per_report, 'runs' => $report_out, 'timing' => $timing),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
echo "details: $fix_dir/compare-report.json\n";

if (isset($opts['results'])) {
    $md = "# Report golden master: $dataset\n\n";
    $with = array();
    ksort($recorded_with);
    foreach ($recorded_with as $commit => $reports) {
        $with[] = "$commit (" . count($reports) . ' reports: ' . implode(', ', array_keys($reports)) . ')';
    }
    $md .= "rpos-report against the reference app " . implode('; ', $with) . ", $recorded_env, on the same shop, " . date('Y-m-d') . ".\n";
    $md .= "Counts only (the fixtures hold client data and stay outside git). figures = displayed numbers compared, exact = model values compared, texts = displayed texts and dates, xss = texts the reference app's page shows altered by its xss_clean (a tab as a space, a percent sign cut) where the model text equals the engine text, pays = payment lists of multi-payment sales with the same payments in another order (MariaDB concatenates them in the order of its unstable filesort), ties = runs where the reference app ordered equal sort keys its own way (rows matched by content), REF! = the reference app failed and the engine answered, both! = both refused, DIFF = differences.\n\n";
    $md .= implode("\n", $lines) . "\n";
    file_put_contents(__DIR__ . "/RESULTS-$dataset.md", $md);
    echo "written: tests/reports-golden/RESULTS-$dataset.md\n";
}
exit($tot['different'] + $tot['missing'] > 0 ? 1 : 0);

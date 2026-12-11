<?php
/*
 * Golden master replay: plays a recorded the reference app scenario (tests/golden/scenarios/<id>.json) through the money engine
 * (core/Pos) and compares what the engine shows and saves with what the reference app showed and saved
 * (tests/golden/fixtures/<id>.json, README.md there).
 *
 * The shop is rebuilt as the harness built it (harness/baseline.json under the scenario's config, the fixture's
 * "effective" settings and tax tables, the scenario's items, kits, customers, gift cards and suppliers with the ids
 * the fixture names). Every step is played with what the browser actually sent (the fixture's request: typed
 * amounts, the line form as shown). Numbers are compared by value: page amounts at 4 decimals (the reference app's working
 * scale; a float such as 0.030000000000001 is 0.03), saved columns at their column's scale, what the page prints
 * ('display', the form's amount) as text.
 *
 * Not compared (UI only, or the reference app internals that no amount depends on): the PHP types the reference app kept in its session
 * ('session'), PHP notices ('php_messages'), failed queries ('db_errors': the engine refuses the same rows, the
 * fixture's db shows the result), the success message of a suspend.
 */

use Radiance\Pos\MemoryStore;
use Radiance\Pos\Num;
use Radiance\Pos\Receiving;
use Radiance\Pos\Register;
use Radiance\Pos\Schema;

final class GoldenReplay
{
    private const DB_ORDER = [
        'sales' => ['sale_id'], 'sales_items' => ['sale_id', 'line'], 'sales_items_taxes' => ['sale_id', 'line', 'name'],
        'sales_taxes' => ['sales_taxes_id'], 'sales_payments' => ['payment_id'], 'sales_reward_points' => ['id'],
        'inventory' => ['trans_id'], 'item_quantities' => ['item_id', 'location_id'], 'items' => ['item_id'],
        'giftcards' => ['giftcard_id'], 'customers' => ['person_id'], 'receivings' => ['receiving_id'],
        'receivings_items' => ['receiving_id', 'line'],
    ];

    /** @var array<string, string>|null */
    private static ?array $lang = null;

    private array $fixture;
    private array $scenario;
    private MemoryStore $store;
    private Register $register;
    private Receiving $receiving;
    /** @var list<string> */
    private array $diffs = [];
    /** Recording (record()): each difference is written into the fixture as the engine has it, instead of listed */
    private bool $recording = false;
    private int $currency_decimals = 2;

    public static function dir(): string
    {
        return __DIR__;
    }

    /** @return list<string> scenario ids */
    public static function ids(): array
    {
        $ids = [];
        foreach (glob(__DIR__ . '/scenarios/*.json') as $file) {
            $ids[] = basename($file, '.json');
        }
        sort($ids);

        return $ids;
    }

    /**
     * The reference app asked for no ID: an SC / PWD customer's sale now completes only with the buyer's ID number typed (#85),
     * so the replay types one as a cashier must. It changes no amount, page figure or the reference app row compared here.
     */
    public static function type_buyer_id(Register $register): void
    {
        $buyer = $register->buyer();
        if ($buyer !== null && $buyer['required'] && $buyer['id_number'] === '') {
            $register->set_buyer(['id_number' => 'GOLDEN-' . $register->customer_id]);
        }
    }

    /** Plays a scenario; returns the differences found (empty = it matches the fixture) */
    /**
     * A recording brought to the engine's own values, for a behaviour the owner decided to change (README, "Changed by
     * the owner"): the scenario played and every value that differs written into its fixture. Returns how many were
     * written. Never run on a fixture whose difference is not such a decision.
     */
    public static function record(string $id): int
    {
        $replay = new self($id);
        $replay->recording = true;
        $replay->play();
        $file = __DIR__ . "/fixtures/$id.json";
        file_put_contents($file, self::fixture_json($replay->fixture, '', null) . "\n");

        return count($replay->diffs);
    }

    public static function run(string $id): array
    {
        $replay = new self($id);
        try {
            $replay->play();
        } catch (\Throwable $e) {
            $replay->diffs[] = 'exception: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        }

        return $replay->diffs;
    }

    private function __construct(string $id)
    {
        $this->fixture = json_decode((string) file_get_contents(__DIR__ . "/fixtures/$id.json"), true);
        $this->scenario = json_decode((string) file_get_contents(__DIR__ . "/scenarios/$id.json"), true);
    }

    // ---- the shop ----

    private function seed(): void
    {
        $baseline = json_decode((string) file_get_contents(__DIR__ . '/harness/baseline.json'), true);
        $config = array_merge($baseline['config'], $this->scenario['config'] ?? [], $this->fixture['effective']['config']);
        $this->currency_decimals = (int) ($config['currency_decimals'] ?: 0);
        $store = new MemoryStore();
        foreach ($config as $key => $value) {
            $store->seed('app_config', ['key' => (string) $key, 'value' => (string) $value]);
        }
        $tax = $this->fixture['effective']['tax_tables'];
        foreach ($tax['tax_codes'] as $row) {
            $store->seed('tax_codes', self::ints($row, ['tax_code_id', 'deleted']));
        }
        foreach ($tax['tax_categories'] as $row) {
            $store->seed('tax_categories', self::ints($row, ['tax_category_id', 'tax_group_sequence', 'deleted']));
        }
        foreach ($tax['tax_jurisdictions'] as $row) {
            $store->seed('tax_jurisdictions', self::ints($row, ['jurisdiction_id', 'tax_type', 'tax_group_sequence', 'cascade_sequence', 'deleted']));
        }
        foreach ($tax['tax_rates'] as $row) {
            $store->seed('tax_rates', self::ints($row, ['tax_rate_id', 'rate_tax_code_id', 'rate_tax_category_id', 'rate_jurisdiction_id', 'tax_rounding_code']));
        }
        foreach ($this->fixture['effective']['reward_packages'] as $row) {
            $store->seed('customers_packages', ['package_id' => (int) $row['package_id'], 'package_name' => $row['package_name'], 'points_percent' => $row['points_percent'], 'deleted' => 0]);
        }
        $store->seed('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
        $ids = ['item' => [], 'supplier' => [], 'customer' => []];
        foreach ($this->scenario['suppliers'] ?? [] as $i => $s) {
            $id = 200 + $i + 1;
            $this->person($store, $id, $s['first_name'] ?? 'Supplier', $s['last_name'] ?? (string) ($i + 1), $s);
            $store->seed('suppliers', ['person_id' => $id, 'company_name' => $s['company_name'] ?? 'Supplier ' . ($i + 1), 'agency_name' => '', 'account_number' => null, 'tax_id' => '', 'deleted' => 0, 'category' => 0]);
            $ids['supplier'][$s['key']] = $id;
        }
        foreach ($this->scenario['items'] ?? [] as $i => $it) {
            $id = $it['id'] ?? $i + 1;
            $store->seed('items', [
                'name' => $it['name'] ?? 'Item ' . $it['key'], 'category' => $it['category'] ?? 'Golden',
                'supplier_id' => isset($it['supplier']) ? $ids['supplier'][$it['supplier']] : null,
                'item_number' => $it['item_number'] ?? null, 'description' => $it['description'] ?? '',
                'cost_price' => $it['cost_price'] ?? '0', 'unit_price' => $it['unit_price'],
                'reorder_level' => $it['reorder_level'] ?? '0', 'receiving_quantity' => $it['receiving_quantity'] ?? '1',
                'item_id' => $id, 'pic_filename' => null, 'allow_alt_description' => 0,
                'is_serialized' => (int) ($it['is_serialized'] ?? 0), 'stock_type' => (int) ($it['stock_type'] ?? 0),
                'item_type' => (int) ($it['item_type'] ?? 0), 'deleted' => (int) ($it['deleted'] ?? 0),
                'tax_category_id' => array_key_exists('tax_category_id', $it) ? $it['tax_category_id'] : 1,
                'qty_per_pack' => '1', 'pack_name' => 'Each', 'low_sell_item_id' => 0, 'hsn_code' => '',
            ]);
            $store->seed('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => $it['stock'] ?? '100']);
            foreach ($it['taxes'] ?? [] as $t) {
                $store->seed('items_taxes', ['item_id' => $id, 'name' => $t['name'], 'percent' => $t['percent']]);
            }
            $ids['item'][$it['key']] = $id;
        }
        foreach ($this->scenario['kits'] ?? [] as $i => $k) {
            $id = $i + 1;
            $store->seed('item_kits', ['item_kit_id' => $id, 'item_kit_number' => $k['number'] ?? null, 'name' => $k['name'] ?? 'Kit ' . $k['key'],
                'item_id' => isset($k['item']) ? $ids['item'][$k['item']] : 0, 'kit_discount' => $k['discount'] ?? '0',
                'kit_discount_type' => (int) ($k['discount_type'] ?? 0), 'price_option' => (int) ($k['price_option'] ?? 0),
                'print_option' => (int) ($k['print_option'] ?? 0), 'description' => '']);
            foreach ($k['components'] as $seq => $c) {
                $store->seed('item_kit_items', ['item_kit_id' => $id, 'item_id' => $ids['item'][$c['item']], 'quantity' => $c['quantity'], 'kit_sequence' => $seq]);
            }
        }
        foreach ($this->scenario['customers'] ?? [] as $i => $c) {
            $id = 100 + $i + 1;
            $this->person($store, $id, $c['first_name'] ?? 'Customer', $c['last_name'] ?? (string) ($i + 1), $c);
            $store->seed('customers', ['person_id' => $id, 'company_name' => $c['company_name'] ?? null, 'account_number' => null,
                'taxable' => (int) ($c['taxable'] ?? 1), 'tax_id' => '', 'sales_tax_code_id' => $c['sales_tax_code_id'] ?? null,
                'discount' => $c['discount'] ?? '0', 'discount_type' => (int) ($c['discount_type'] ?? 0),
                'discount_code' => $c['discount_code'] ?? null, 'package_id' => $c['package_id'] ?? null,
                'points' => isset($c['points']) ? (int) round((float) $c['points']) : null, 'deleted' => 0, 'date' => '2026-01-01 00:00:00', 'employee_id' => 1, 'consent' => 1]);
            $ids['customer'][$c['key']] = $id;
        }
        foreach ($this->scenario['giftcards'] ?? [] as $i => $g) {
            $store->seed('giftcards', ['record_time' => '2026-01-01 00:00:00', 'giftcard_id' => $i + 1, 'giftcard_number' => $g['number'], 'value' => $g['value'], 'deleted' => 0,
                'person_id' => isset($g['customer']) ? $ids['customer'][$g['customer']] : null]);
        }
        $this->store = $store;
        $now = new \DateTimeImmutable(($this->fixture['clock']['recorded'] ?? '2026-10-21') . ' 10:00:00', new \DateTimeZone($config['timezone'] ?? 'Asia/Manila'));
        $this->register = new Register($store, 1, $now);
        $this->receiving = new Receiving($store, 1, $now);
    }

    private function person(MemoryStore $store, int $id, string $first, string $last, array $extra): void
    {
        $store->seed('people', ['first_name' => $first, 'last_name' => $last, 'gender' => null, 'phone_number' => '', 'email' => '',
            'address_1' => '', 'address_2' => '', 'city' => $extra['city'] ?? '', 'state' => $extra['state'] ?? '',
            'zip' => '', 'country' => '', 'comments' => '', 'person_id' => $id]);
    }

    private static function ints(array $row, array $keys): array
    {
        foreach ($keys as $k) {
            if (isset($row[$k])) {
                $row[$k] = (int) $row[$k];
            }
        }

        return $row;
    }

    // ---- playing the steps ----

    private function play(): void
    {
        $this->seed();
        $ids = $this->fixture['ids'];
        $sales_open = false;
        $recv_open = false;
        foreach ($this->fixture['steps'] as $index => $step) {
            $op = $step['op'];
            $input = $step['input'];
            $is_recv = str_starts_with($op, 'recv_');
            if (!$is_recv && !$sales_open) {
                $this->register->index();
                $sales_open = true;
            }
            if ($is_recv && !$recv_open) {
                $this->receiving->index();
                $recv_open = true;
            }
            if (isset($step['ui_blocked'])) {
                continue;
            }
            $post = (array) ($step['request']['post'] ?? []);
            $page = null;
            switch ($op) {
                case 'mode':
                    $page = $this->register->change_mode($post['mode']);
                    break;
                case 'customer':
                    $page = $this->register->select_customer((string) $post['customer']);
                    break;
                case 'remove_customer':
                    $page = $this->register->remove_customer();
                    break;
                case 'add':
                    foreach ($step['requests'] ?? [$step['request']] as $request) {
                        $page = $this->register->add((string) $request['post']['item']);
                    }
                    break;
                case 'edit':
                    $page = $this->register->edit_item((int) $input['line'], $post);
                    break;
                case 'delete_item':
                    $page = $this->register->delete_item((int) $input['line']);
                    break;
                case 'pay':
                    $page = $this->register->add_payment((string) $post['payment_type'], (string) $post['amount_tendered']);
                    break;
                case 'delete_payment':
                    $page = $this->register->delete_payment((string) $input['type']);
                    break;
                case 'comment':
                    $page = $this->register->set_comment((string) $post['comment']);
                    break;
                case 'invoice_number':
                    $page = $this->register->set_invoice_number($post['sales_invoice_number'] ?? null);
                    break;
                case 'price_work_orders':
                    $page = $this->register->set_price_work_orders($post['price_work_orders'] ?? null);
                    break;
                case 'payment_type':
                    $page = $this->register->set_payment_type($post['selected_payment_type'] ?? null);
                    break;
                case 'complete':
                    self::type_buyer_id($this->register);
                    $page = $this->register->complete();
                    break;
                case 'suspend':
                    $page = $this->register->suspend();
                    break;
                case 'unsuspend':
                    $page = $this->register->unsuspend((int) $post['suspended_sale_id']);
                    break;
                case 'cancel':
                    $page = $this->register->cancel();
                    break;
                case 'delete_sale':
                    $page = $this->register->delete_sale((int) $input['sale']);
                    break;
                case 'recv_mode':
                    $page = $this->receiving->change_mode((string) $post['mode']);
                    break;
                case 'recv_supplier':
                    $page = $this->receiving->select_supplier((string) $post['supplier']);
                    break;
                case 'recv_add':
                    $page = $this->receiving->add((string) $post['item']);
                    break;
                case 'recv_edit':
                    $page = $this->receiving->edit_item((int) $input['line'], $post);
                    break;
                case 'recv_complete':
                    $page = $this->receiving->complete($post['payment_type'] ?? null, $post['amount_tendered'] ?? null);
                    break;
                default:
                    throw new \RuntimeException("step $index: unknown op $op");
            }
            $where = "steps/$index($op)";
            $this->compare_page($step['page'] ?? null, $page, "$where/page");
            if (isset($step['reprint']) && $this->recording && ($page['sale_id_num'] ?? null) === null) {
                // the sale no longer completes: no receipt to print again, no takings row
                $this->diffs[] = "$where/reprint: removed";
                unset($this->fixture['steps'][$index]['reprint'], $this->fixture['steps'][$index]['takings']);
            } elseif (isset($step['reprint'])) {
                $sale_id = (int) ($this->recording && isset($page['sale_id_num']) ? $page['sale_id_num'] : $step['reprint']['sale_id_num']);
                if ($this->recording && (int) $step['reprint']['sale_id_num'] !== $sale_id) {
                    $this->fixture['steps'][$index]['reprint']['sale_id_num'] = (string) $sale_id;
                }
                $this->compare_page($step['reprint'], $this->register->receipt($sale_id), "$where/reprint");
                $this->compare_takings($step['takings'], $this->register->takings($sale_id), "$where/takings");
            }
            if ($op === 'complete' || $op === 'cancel') {
                $sales_open = false;
            }
            if ($op === 'recv_complete') {
                $recv_open = false;
            }
        }
        $this->compare_db();
    }

    // ---- comparing ----

    private function compare_page(?array $expected, ?array $actual, string $path): void
    {
        if ($expected === null || $actual === null) {
            if ($expected !== $actual) {
                $this->diff($path, $expected === null ? 'no page' : 'a page', $actual === null ? 'no page' : 'a page (' . ($actual['view'] ?? '?') . ')', $actual);
            }

            return;
        }
        foreach ($expected as $key => $value) {
            if ($key === 'customer_rewards') {
                $this->compare_value($value, $actual[$key] ?? null, "$path/$key");
                continue;
            }
            if (!array_key_exists($key, $actual)) {
                $this->diff("$path/$key", $value, '(missing)');
                continue;
            }
            $this->compare_value($value, $actual[$key], "$path/$key");
        }
    }

    private function compare_value(mixed $expected, mixed $actual, string $path): void
    {
        if (is_array($expected) && !self::is_message($actual)) {
            if (!is_array($actual)) {
                $this->diff($path, json_encode($expected, JSON_UNESCAPED_UNICODE), self::show($actual), $actual);

                return;
            }
            if (array_is_list($expected) && count($expected) !== count($actual)) {
                $this->diff("$path (count)", count($expected), count($actual), array_values($actual));

                return;
            }
            $actual_list = array_is_list($expected) ? array_values($actual) : $actual;
            foreach ($expected as $k => $v) {
                if (!array_key_exists($k, $actual_list)) {
                    $this->diff("$path/$k", $v, '(missing)');
                    continue;
                }
                $this->compare_value($v, $actual_list[$k], "$path/$k");
            }

            return;
        }
        if (!self::equal($expected, $actual, 4)) {
            $this->diff($path, $expected, $actual);
        }
    }

    private function compare_takings(array $expected, ?array $actual, string $path): void
    {
        if ($actual === null) {
            $this->diff($path, 'a row', 'none', null);

            return;
        }
        foreach ($expected as $key => $value) {
            if (!self::equal($value, $actual[$key] ?? null, 4)) {
                $this->diff("$path/$key", $value, $actual[$key] ?? null);
            }
        }
    }

    private function compare_db(): void
    {
        $expected = $this->fixture['db'];
        $dump = $this->store->dump();
        foreach (self::DB_ORDER as $table => $order) {
            $mine = $dump[$table] ?? [];
            if (in_array($table, ['items', 'giftcards', 'customers', 'item_quantities'], true)) {
                $columns = match ($table) {
                    'items' => ['item_id', 'cost_price', 'unit_price', 'deleted'],
                    'giftcards' => ['giftcard_id', 'giftcard_number', 'value', 'deleted', 'person_id'],
                    'customers' => ['person_id', 'points'],
                    default => ['item_id', 'location_id', 'quantity'],
                };
            } else {
                $columns = array_keys(Schema::table($table)['columns']);
            }
            usort($mine, function ($a, $b) use ($order) {
                foreach ($order as $k) {
                    $c = is_string($a[$k]) ? strcmp($a[$k], (string) $b[$k]) : $a[$k] <=> $b[$k];
                    if ($c !== 0) {
                        return $c;
                    }
                }

                return 0;
            });
            $rows = $expected[$table] ?? [];
            if (count($rows) !== count($mine)) {
                $this->diff("db/$table (rows)", count($rows), count($mine), $this->recording ? $this->db_rows($table, $mine, $rows) : null);
                continue;
            }
            foreach ($rows as $i => $row) {
                foreach ($row as $column => $value) {
                    if (!in_array($column, $columns, true)) {
                        continue;
                    }
                    $stored = $mine[$i][$column] ?? null;
                    $text = Schema::text($table, $column, $stored);
                    if (is_string($text) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text)) {
                        $text = '{NOW}';
                    }
                    $def = Schema::column($table, $column);
                    $ok = match ($def['type']) {
                        'decimal' => $value !== null && $text !== null && Num::of($value)->eq(Num::of($text)),
                        'real' => $value !== null && $text !== null && abs((float) $value - (float) $text) <= 1e-6 * max(1.0, abs((float) $value)) * 10,
                        default => (string) $value === (string) $text && ($value === null) === ($text === null),
                    };
                    if (!$ok) {
                        $this->diff("db/$table/$i/$column", $value, $text);
                    }
                }
            }
        }
        $config = $this->store->config();
        foreach ($expected['app_config'] ?? [] as $row) {
            if ((string) ($config[$row['key']] ?? '') !== (string) $row['value']) {
                $this->diff('db/app_config/' . $row['key'], $row['value'], $config[$row['key']] ?? null);
            }
        }
    }

    /** Equal by value: amounts at $places decimals ('' and null are 0 against an amount), the rest as text */
    private static function equal(mixed $expected, mixed $actual, int $places): bool
    {
        if (self::is_message($actual)) {
            $actual = self::message($actual);
        }
        if ($actual instanceof Num) {
            if ($expected === null || $expected === '') {
                return $actual->is_zero();
            }
            $e = Num::parse_text((string) $expected);
            if ($e === null) {
                return false;
            }

            return $e->round($places)->eq($actual->round($places));
        }
        if (is_bool($actual)) {
            if (is_bool($expected)) {
                return $expected === $actual;
            }

            return $actual ? $expected === '1' : ($expected === '' || $expected === null || $expected === '0');
        }
        if ($actual === null || $actual === '') {
            return $expected === null || $expected === '' || $expected === false;
        }
        if (is_bool($expected)) {
            return $expected === (bool) $actual;
        }
        if (is_int($actual) || is_float($actual)) {
            return $expected !== null && $expected !== '' && Num::parse_text((string) $expected) !== null && Num::parse_text((string) $expected)->eq(Num::of($actual));
        }
        $a = (string) $actual;
        $e = (string) $expected;
        if ($a === $e) {
            return true;
        }
        $na = Num::parse_text($a);
        $ne = Num::parse_text($e);

        return $na !== null && $ne !== null && $na->round($places)->eq($ne->round($places));
    }

    private static function is_message(mixed $value): bool
    {
        return is_array($value) && isset($value['key']) && is_string($value['key']) && count(array_diff(array_keys($value), ['key', 'args', 'suffix'])) === 0;
    }

    /**
     * A message key (the reference app language line) in the reference app's wording, as the fixtures recorded it: %1, %2 replaced, then a
     * suffix. Radiance POS V3 words them its own way (#184): the replay checks the same message with the same values
     * came out, from the reference app's English kept for the tests only (retired-wording.json); a line of radiance-pos's own from
     * language/en-US.
     */
    private static function message(array $message): string
    {
        if (self::$lang === null) {
            self::$lang = (array) (json_decode((string) file_get_contents(__DIR__ . '/retired-wording.json'), true)['lines'] ?? []);
            foreach (glob(dirname(__DIR__, 2) . '/language/en-US/*_lang.php') as $file) {
                $lang = [];
                include $file;
                self::$lang += $lang;
            }
        }
        $line = self::$lang[$message['key']] ?? $message['key'];
        foreach ($message['args'] ?? [] as $i => $arg) {
            $line = (string) preg_replace('/\%' . ($i + 1) . '/', str_replace(['\\', '$'], ['\\\\', '\$'], (string) $arg), $line);
        }

        return $line . ($message['suffix'] ?? '');
    }

    /**
     * Fixture text as the recorder writes it (harness/lib/runner.php gm_json): two spaces, every object or list that
     * fits in 300 characters on one line; a request's empty "post" stays an object
     */
    private static function fixture_json(mixed $value, string $indent, ?string $key): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if ($value === [] && $key === 'post') {
            return '{}';
        }
        if (!is_array($value)) {
            return (string) json_encode($value, $flags);
        }
        $is_list = array_is_list($value);
        $flat = self::flat_json($value, $flags);
        if ($value === [] || strlen($flat) + strlen($indent) <= 300) {
            return (string) preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"|[,:]/u', static fn (array $m): string => $m[0] === ',' ? ', ' : ($m[0] === ':' ? ': ' : $m[0]), $flat);
        }
        $inner = $indent . '  ';
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = $inner . ($is_list ? '' : json_encode((string) $k, $flags) . ': ') . self::fixture_json($v, $inner, (string) $k);
        }

        return ($is_list ? '[' : '{') . "\n" . implode(",\n", $parts) . "\n" . $indent . ($is_list ? ']' : '}');
    }

    /** json_encode with a request's empty "post" kept an object */
    private static function flat_json(array $value, int $flags): string
    {
        $fix = static function (mixed $v, ?string $key) use (&$fix): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if ($v === [] && $key === 'post') {
                return new \stdClass();
            }
            $out = [];
            foreach ($v as $k => $item) {
                $out[$k] = $fix($item, (string) $k);
            }

            return $out;
        };

        return (string) json_encode($fix($value, null), $flags);
    }

    /** The engine's rows of a table in a fixture's shape: its columns as text, a moment as {NOW} */
    private function db_rows(string $table, array $mine, array $recorded): array
    {
        $columns = $recorded !== [] ? array_keys($recorded[0]) : array_keys(Schema::table($table)['columns']);
        $out = [];
        foreach ($mine as $row) {
            $kept = [];
            foreach ($columns as $column) {
                $text = array_key_exists($column, $row) ? Schema::text($table, $column, $row[$column]) : null;
                $kept[$column] = is_string($text) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text) ? '{NOW}' : $text;
            }
            $out[] = $kept;
        }

        return $out;
    }

    /** A value of the engine's as a fixture keeps it: amounts as text, a message in its words, true as "1" */
    private static function encoded(mixed $value): mixed
    {
        if ($value instanceof Num) {
            return $value->text();
        }
        if (self::is_message($value)) {
            return self::message($value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (is_array($value)) {
            return array_map([self::class, 'encoded'], $value);
        }

        return $value;
    }

    /** In recording: the fixture's value at a difference's path set to the engine's ($actual given) */
    private function write(string $path, mixed $actual): void
    {
        $keys = [];
        foreach (explode('/', (string) preg_replace('/ \((count|rows)\)$/', '', $path)) as $segment) {
            $keys[] = (string) preg_replace('/\([a-z_]+\)$/', '', $segment);
        }
        $node = &$this->fixture;
        $last = array_pop($keys);
        foreach ($keys as $key) {
            if (!is_array($node)) {
                return;
            }
            $node = &$node[ctype_digit($key) ? (int) $key : $key];
        }
        $last = ctype_digit($last) ? (int) $last : $last;
        if ($actual === '(missing)') {
            unset($node[$last]); // the engine no longer has it

            return;
        }
        $node[$last] = self::encoded($actual);
    }

    private function diff(string $path, mixed $expected, mixed $actual, mixed $raw = '(same)'): void
    {
        if ($this->recording) {
            $this->write($path, $raw === '(same)' ? $actual : $raw);
            $this->diffs[] = $path;

            return;
        }
        if (count($this->diffs) < 40) {
            $this->diffs[] = $path . ': expected ' . self::show($expected) . ', got ' . self::show($actual);
        }
    }

    private static function show(mixed $value): string
    {
        if ($value instanceof Num) {
            return $value->text();
        }
        if (self::is_message($value)) {
            return json_encode(self::message($value), JSON_UNESCAPED_UNICODE);
        }
        if (is_array($value)) {
            return json_encode(array_map(fn ($v) => $v instanceof Num ? $v->text() : $v, $value), JSON_UNESCAPED_UNICODE);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}

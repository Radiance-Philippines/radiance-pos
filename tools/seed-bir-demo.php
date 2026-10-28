#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/seed-bir-demo.php (#111; owner, 2026-10-25: "can you make the test bir setup complete mock data then seed data
 * so i can preview BIR Forms and the BIR Receipt", on the DEMO shop): a complete BIR setup with plainly SAMPLE values,
 * and two weeks of SAMPLE sales rung through the app's own engine, so every BIR form and the BIR receipt show figures.
 *
 *   php tools/seed-bir-demo.php --shop demo --yes          the demo shop on the host (RPOS_HOME/tenants/demo, RPOS_HOME
 *                                                          default ~/radiance-pos); any other shop is refused
 *   php tools/seed-bir-demo.php --file dev/tenants/<x>/pos.sqlite --yes   a local copy inside this repo's dev/tenants
 *   --days 14        how many past days of sales (2 to 31)
 *   --end Y-m-d      the last day (default: yesterday in the shop's time zone)
 *   --again          run on a shop seeded before (rpos_bir_sample is set): the setup is found again, more days are rung
 * Exit 0 done, 1 an error (the day being rung is undone; the days before it stay), 2 refused (nothing written).
 *
 * What it writes, and how (nothing is ever deleted or changed back; every name says SAMPLE):
 * - Settings > Tax and > Resibo: the BIR registration (registered name "Radiance Demo Pharmacy (SAMPLE)", TIN
 *   000-000-000-00000, branch 00000, RDO 041, VAT-registered, micro, a Top Withholding Agent since the first day, the
 *   signatory, FIFO), SC/PWD/Solo Parent sales VAT-exempt, the BIR receipt as the receipt, invoices on, the POS provider
 *   (Radiance, a SAMPLE accreditation); the shop's name and address only when they are still OSPOS's placeholders.
 *   RposConfig\Store::save_config, as Settings saves; the setup checks are printed at the end (RposConfig\Checks).
 * - The taxes, destination-based as a new shop has them: the 12% VAT (code, category, jurisdiction with the VAT inside
 *   the price, rate) found, or added through Tax_store; one VAT-exempt category "VAT-exempt (Sec. 109)" (the name Vat_exempt_store looks for) with no rate.
 * - One BIR machine "SAMPLE Counter 1" (SAMPLE MIN, serial no., PTU; Bir_machines); two SAMPLE cashiers who cannot sign
 *   in (Employee_store, a random password nobody knows, no permission); SC, PWD, NAAC and Solo Parent customers and a
 *   company that withholds 1% (Customer_rules + Customer_store); two suppliers with their BIR details, a VAT-registered
 *   corporation for the VAT items and a non-VAT trader for the medicines (Supplier_rules + Supplier_store); nine SAMPLE
 *   items, three of them VAT-exempt medicines (Item_rules + Item_store, as the item form saves them).
 * - Every past day, as the shop would live it, in one transaction a day: the stock received on the first day and on the
 *   tenth (one receiving per supplier, the money engine's Receiving, with their notices); Shift 1 and Shift 2 each open
 *   a cash count (Cashup_store::open_for), ring their sales on the machine (core/Pos Register + SaveRows + Bir_counter:
 *   the numbers, the grand total, the special buyers' IDs; a sale is completed only once paid in full, as the register
 *   offers Complete), and verify the closing cash (Cashup_store::close_shift, counted by denomination; one day
 *   short, one over, each with its remark); then the day's Z-Reading is closed (Bir_page::close_z). Ordinary sales in
 *   cash (with change), GCash and card, two with a line discount; SC, PWD (VAT-exempt), NAAC (VAT stays), Solo Parent;
 *   a company paying with 1% Withholding Tax; invoices (check and card); two returns by receipt; two voids (one twenty
 *   minutes after the sale, one by the next shift; both before the day's Z: Sales_edit::void with a reason).
 * - app_config rpos_bir_sample: "started <time>" before anything else, "<time> <days> days to <end>" when done.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', ''); // a shop's SQLite file has no table prefix (config/config.php)
}
$rpos_root = dirname(__DIR__);
require_once $rpos_root . '/core/autoload.php';
require_once $rpos_root . '/modules/db/Db.php';
require_once $rpos_root . '/modules/reports/bir/Bir_page.php';
require_once $rpos_root . '/modules/config/lib/Store.php';
require_once $rpos_root . '/modules/config/lib/Checks.php';
require_once $rpos_root . '/modules/taxes/Tax_store.php';
require_once $rpos_root . '/modules/people/lib/People_rules.php';
require_once $rpos_root . '/modules/people/lib/People_namecase.php';
require_once $rpos_root . '/modules/people/lib/People_store.php';
require_once $rpos_root . '/modules/customers/lib/Customer_rules.php';
require_once $rpos_root . '/modules/customers/lib/Customer_store.php';
require_once $rpos_root . '/modules/suppliers/lib/Supplier_rules.php';
require_once $rpos_root . '/modules/suppliers/lib/Supplier_store.php';
require_once $rpos_root . '/modules/employees/lib/Employee_store.php';
require_once $rpos_root . '/modules/items/Item_rules.php';
require_once $rpos_root . '/modules/items/Item_store.php';
require_once $rpos_root . '/modules/receivings/Receivings_rules.php';
require_once $rpos_root . '/modules/receivings/Receivings_store.php';
require_once $rpos_root . '/modules/cashups/lib/Cashup_store.php';
require_once $rpos_root . '/modules/sales/Sales_edit.php';

use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\Receiving;
use Radiance\Pos\Register;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;

/** What the run is refused for: the message and exit 2, before anything is written */
final class Rpos_seed_refusal extends RuntimeException
{
}

/** The marker in app_config: set while seeding and after */
const RPOS_SEED_MARKER = 'rpos_bir_sample';
/** The migrations the seed writes into: the special-discount buyers, the BIR machines, the cash counted */
const RPOS_SEED_MIGRATIONS = [9 => '0009_discount_buyers', 10 => '0010_machines', 13 => '0013_cash_counts'];

/**
 * The shop file this run may write, from the options: --shop demo (nothing else) under $home/tenants, or --file inside
 * $repo/dev/tenants (a local copy), never both; --yes needed. Throws Rpos_seed_refusal with what is wrong.
 * @param array<string, string|bool> $o
 * @return array{file: string, slug: string}
 */
function rpos_seed_target(array $o, string $home, string $repo): array
{
    $shop = $o['shop'] ?? null;
    $file = $o['file'] ?? null;
    if (($shop === null) === ($file === null)) {
        throw new Rpos_seed_refusal('give --shop demo, or --file with a local copy in dev/tenants (one of them)');
    }
    if (!isset($o['yes'])) {
        throw new Rpos_seed_refusal('add --yes: this writes SAMPLE settings, customers, items and two weeks of sales into the shop');
    }
    if ($shop !== null) {
        if ($shop !== 'demo') {
            throw new Rpos_seed_refusal("only the demo shop is seeded (owner, 2026-10-25), not '" . (is_string($shop) ? $shop : '') . "'");
        }
        $path = rtrim($home, '/') . '/tenants/demo/pos.sqlite';
        if (!is_file($path)) {
            throw new Rpos_seed_refusal("no demo shop at $path");
        }

        return ['file' => $path, 'slug' => 'demo'];
    }
    $real = is_string($file) ? realpath($file) : false;
    $dev = realpath(rtrim($repo, '/') . '/dev/tenants');
    if ($real === false || $dev === false || !str_starts_with($real, $dev . '/') || basename($real) !== 'pos.sqlite' || dirname($real) === $dev) {
        throw new Rpos_seed_refusal('--file must be a pos.sqlite inside ' . ($dev !== false ? $dev : $repo . '/dev/tenants') . '/<copy>/ (a local copy, never a live shop)');
    }

    return ['file' => $real, 'slug' => basename(dirname($real))];
}

/** The file has what the seed writes into (tools/migrate.php first), and has not been seeded unless --again */
function rpos_seed_ready(object $db, bool $again): void
{
    $applied = array_map('intval', array_column($db->select('SELECT version FROM {rpos_migrations}'), 'version'));
    $missing = array_diff_key(RPOS_SEED_MIGRATIONS, array_flip($applied));
    if ($missing !== []) {
        throw new Rpos_seed_refusal('the shop file lacks ' . implode(', ', $missing) . ': run tools/migrate.php on it first');
    }
    $marker = $db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_SEED_MARKER]);
    if ($marker !== null && !$again) {
        throw new Rpos_seed_refusal('this shop was seeded already (' . RPOS_SEED_MARKER . ' = ' . $marker . '); add --again to ring more SAMPLE days');
    }
}

/** A small, fixed random series: the same days come out the same on every copy */
final class Rpos_seed_dice
{
    public function __construct(private int $state)
    {
    }

    public function roll(int $sides): int
    {
        $this->state = ($this->state * 1103515245 + 12345) % 2147483648;

        return intdiv($this->state, 65536) % $sides;
    }
}

/**
 * The seeding, on an open shop file (tests call it on their own copy). Returns the counts of what it made.
 * @param array{days?: int, end?: string, now?: string} $opt now: the run's own time (the marker, Item_store's rows)
 * @return array<string, int|string>
 */
function rpos_seed_bir(object $db, array $opt = []): array
{
    $config = rpos_seed_config($db);
    $zone = trim((string) ($config['timezone'] ?? ''));
    date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
    $now = (string) ($opt['now'] ?? date('Y-m-d H:i:s'));
    $days = max(2, min(31, (int) ($opt['days'] ?? 14)));
    $end = (string) ($opt['end'] ?? (new DateTimeImmutable(substr($now, 0, 10)))->modify('-1 day')->format('Y-m-d'));
    if (Bir_period::day($end) === null || $end >= substr($now, 0, 10)) {
        throw new Rpos_seed_refusal('--end must be a day before today');
    }
    $first = (new DateTimeImmutable($end))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    \RposConfig\Store::save_config($db, [RPOS_SEED_MARKER => 'started ' . $now]);
    \Radiance\Lang::use((string) ($config['language_code'] ?? 'en-US') ?: 'en-US');
    foreach (['common', 'sales', 'rpos_sales', 'items', 'receivings', 'customers', 'suppliers', 'employees', 'cashups', 'reports', 'rpos_bir'] as $file) {
        \Radiance\Lang::load($file);
    }

    // ---- the setup (one transaction)
    $setup = $db->transaction(function (object $db) use ($first, $now): array {
        $location = (int) ($db->value('SELECT MIN(location_id) FROM {stock_locations} WHERE deleted = 0') ?? 0);
        if ($location === 0) {
            throw new Rpos_seed_refusal('the shop has no stock location');
        }
        $categories = rpos_seed_taxes($db);
        rpos_seed_settings($db, $first, $categories);
        \Radiance\AppConfig::load($db);
        $owner = (int) ($db->value('SELECT person_id FROM {employees} WHERE deleted = 0' . \Radiance\Support::not_sql($db, 'person_id') . ' ORDER BY person_id LIMIT 1')
            ?? $db->value('SELECT person_id FROM {employees} WHERE deleted = 0 ORDER BY person_id LIMIT 1') ?? 1);
        $cashiers = [rpos_seed_cashier($db, 'sample.cashier1', 'Maria', 'Santos (SAMPLE)', $now), rpos_seed_cashier($db, 'sample.cashier2', 'Jose', 'Cruz (SAMPLE)', $now)];
        $customers = rpos_seed_customers($db, $owner, $now);
        $suppliers = rpos_seed_suppliers($db);
        $items = rpos_seed_items($db, $owner, $location, $categories, $suppliers);
        $machine = rpos_seed_machine($db, $location, $first, $now);

        return ['location' => $location, 'owner' => $owner, 'cashiers' => $cashiers, 'customers' => $customers, 'suppliers' => $suppliers, 'items' => $items, 'machine' => $machine];
    });

    // ---- the days, one transaction each, a pause between them (a cashier on the shop is never kept waiting long)
    $made = ['days' => 0, 'sales' => 0, 'returns' => 0, 'voids' => 0, 'receivings' => 0, 'cash_counts' => 0, 'z_readings' => 0];
    $named = [];
    $dice = new Rpos_seed_dice(111);
    for ($d = 0; $d < $days; $d++) {
        $day = (new DateTimeImmutable($first))->modify('+' . $d . ' days')->format('Y-m-d');
        $db->transaction(function (object $db) use ($d, $days, $day, $setup, &$made, &$named, $dice): void {
            rpos_seed_day($db, $d, $days, $day, $setup, $made, $named, $dice);
        });
        $made['days']++;
        usleep(20000);
    }
    $done = date('Y-m-d H:i:s');
    \RposConfig\Store::save_config($db, [RPOS_SEED_MARKER => $done . ' ' . $days . ' days ' . $first . ' to ' . $end]);

    return $made + ['first' => $first, 'end' => $end, 'machine' => $setup['machine'], 'location' => $setup['location']];
}

/** {app_config} as key => text */
function rpos_seed_config(object $db): array
{
    $config = [];
    foreach ($db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
        $config[(string) $row['key']] = (string) $row['value'];
    }

    return $config;
}

/**
 * The 12% VAT a new shop has (code, category, jurisdiction with the VAT inside the price, rate: deploy/new-shop-seed),
 * found or added, and the VAT-exempt category (no rate: the item is sold without VAT, NIRC Sec. 109)
 * @return array{vat: int, exempt: int, code: int, jurisdiction: int}
 */
function rpos_seed_taxes(object $db): array
{
    $taxes = new Tax_store($db);
    $code = (int) ($db->value("SELECT tax_code_id FROM {tax_codes} WHERE deleted = 0 AND tax_code_id = (SELECT CAST(`value` AS INTEGER) FROM {app_config} WHERE `key` = 'default_tax_code')")
        ?? $db->value('SELECT MIN(tax_code_id) FROM {tax_codes} WHERE deleted = 0') ?? 0);
    if ($code === 0) {
        $rows = array_map(static fn (array $r): array => ['id' => (int) $r['tax_code_id'], 'tax_code' => (string) $r['tax_code'], 'tax_code_name' => (string) $r['tax_code_name'], 'city' => (string) $r['city'], 'state' => (string) $r['state']],
            $db->select('SELECT * FROM {tax_codes} WHERE deleted = 0'));
        $taxes->save_codes(array_merge($rows, [['id' => null, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '']]));
        $code = (int) $db->value("SELECT tax_code_id FROM {tax_codes} WHERE deleted = 0 AND tax_code = 'DEFAULT'");
    }
    $jurisdiction = (int) ($db->value("SELECT jurisdiction_id FROM {tax_jurisdictions} WHERE deleted = 0 AND tax_type = 0 AND UPPER(tax_group) LIKE 'VAT%' ORDER BY jurisdiction_id LIMIT 1") ?? 0);
    if ($jurisdiction === 0) {
        $rows = array_map(static fn (array $r): array => ['id' => (int) $r['jurisdiction_id'], 'jurisdiction_name' => (string) $r['jurisdiction_name'], 'tax_group' => (string) $r['tax_group'], 'tax_type' => (int) $r['tax_type'],
            'reporting_authority' => (string) $r['reporting_authority'], 'tax_group_sequence' => (int) $r['tax_group_sequence'], 'cascade_sequence' => (int) $r['cascade_sequence']], $db->select('SELECT * FROM {tax_jurisdictions} WHERE deleted = 0'));
        $group = (int) $db->value("SELECT COUNT(*) FROM {tax_jurisdictions} WHERE UPPER(tax_group) = 'VAT'") === 0 ? 'VAT' : 'VAT12';
        $taxes->save_jurisdictions(array_merge($rows, [['id' => null, 'jurisdiction_name' => 'Philippines', 'tax_group' => $group, 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1]]));
        $jurisdiction = (int) $db->value('SELECT jurisdiction_id FROM {tax_jurisdictions} WHERE deleted = 0 AND tax_group = :g', ['g' => $group]);
    }
    $category = static fn (string $name): int => (int) ($db->value('SELECT tax_category_id FROM {tax_categories} WHERE deleted = 0 AND UPPER(tax_category) = :n ORDER BY tax_category_id LIMIT 1', ['n' => strtoupper($name)]) ?? 0);
    $add = static function (string $name) use ($db, $taxes, $category): int {
        $rows = array_map(static fn (array $r): array => ['id' => (int) $r['tax_category_id'], 'tax_category' => (string) $r['tax_category'], 'tax_group_sequence' => (int) $r['tax_group_sequence']],
            $db->select('SELECT * FROM {tax_categories} WHERE deleted = 0'));
        $taxes->save_categories(array_merge($rows, [['id' => null, 'tax_category' => $name, 'tax_group_sequence' => 10]]));

        return $category($name);
    };
    $vat = $category('VAT') ?: $add('VAT');
    // the name Items' VAT-exempt suggestion looks for (Vat_exempt_store::CATEGORY, an exact match): one category, not two
    $exempt = $category('VAT-exempt (Sec. 109)') ?: $add('VAT-exempt (Sec. 109)');
    if ($db->value('SELECT 1 FROM {tax_rates} WHERE rate_tax_code_id = :c AND rate_tax_category_id = :k AND rate_jurisdiction_id = :j', ['c' => $code, 'k' => $vat, 'j' => $jurisdiction]) === null) {
        $taxes->save_rate(null, ['rate_tax_code_id' => $code, 'rate_tax_category_id' => $vat, 'rate_jurisdiction_id' => $jurisdiction, 'tax_rate' => 120000, 'tax_rounding_code' => 1]);
    }

    return ['vat' => $vat, 'exempt' => $exempt, 'code' => $code, 'jurisdiction' => $jurisdiction];
}

/** The shop's BIR setup, every value plainly a SAMPLE */
function rpos_seed_settings(object $db, string $first, array $taxes): void
{
    $config = rpos_seed_config($db);
    $tin = '000-000-000-00000';
    $values = [
        'bir_registered_name' => 'Radiance Demo Pharmacy (SAMPLE)', 'business_tin' => $tin, 'tax_id' => $tin, 'bir_branch_code' => '00000', 'bir_rdo_code' => '041',
        'bir_zip_code' => '6100', 'bir_vat_status' => Bir_shop::VAT, 'bir_taxpayer_class' => 'micro', 'bir_income_tax_option' => '',
        'bir_twa' => '1', 'bir_twa_since' => $first,
        'bir_signatory_name' => 'Juana Dela Cruz (SAMPLE)', 'bir_signatory_title' => 'Owner (SAMPLE)', 'bir_signatory_tin' => $tin, 'bir_inventory_method' => 'fifo',
        'sc_pwd_vat_exempt' => '1', 'use_destination_based_tax' => '1', 'default_tax_code' => (string) $taxes['code'], 'default_tax_category' => (string) $taxes['vat'],
        'default_tax_jurisdiction' => (string) $taxes['jurisdiction'], 'receipt_template' => 'receipt_bir', 'invoice_enable' => '1',
        'provider_name' => 'Radiance Innovation Centers (SAMPLE)', 'provider_address' => "SAMPLE: 1 Radiance St., Bacolod City\nNegros Occidental 6100",
        'provider_tin' => $tin, 'provider_accreditation' => 'SAMPLE-ACCR-0000-0000000-00000', 'provider_issue_date' => '01/02/2026', 'provider_expire_date' => '01/01/2031',
    ];
    if ((string) ($config['sales_invoice_format'] ?? '') === '') {
        $values['sales_invoice_format'] = '{CO}';
    }
    // the shop's own name and address stay, unless they are still OSPOS's install placeholders
    if (in_array(strtolower(trim((string) ($config['company'] ?? ''))), ['', 'company name'], true)) {
        $values['company'] = 'Radiance Demo Pharmacy (SAMPLE)';
    }
    if (in_array(strtolower(trim((string) ($config['address'] ?? ''))), ['', 'company address'], true)) {
        $values['address'] = "SAMPLE: 2 Lacson St., Bacolod City\nNegros Occidental 6100";
    }
    \RposConfig\Store::save_config($db, $values);
}

/** A SAMPLE cashier: an employee with no permission and a password nobody knows (found again by username) */
function rpos_seed_cashier(object $db, string $username, string $first, string $last, string $now): int
{
    $found = $db->value('SELECT person_id FROM {employees} WHERE username = :u', ['u' => $username]);
    if ($found !== null) {
        return (int) $found;
    }
    $person = People_rules::parse(['first_name' => $first, 'last_name' => $last, 'comments' => 'SAMPLE cashier made by tools/seed-bir-demo.php on ' . $now . ' (#111)'], false)['person'];

    return (new Employee_store($db))->save(null, $person, ['username' => $username, 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'hash_version' => 2, 'language_code' => '', 'language' => ''], []);
}

/**
 * The special-discount customers and the company that withholds, as the customer form saves them (found again by their
 * account number)
 * @return array<string, array{id: int, buyer: array<string, string>}>
 */
function rpos_seed_customers(object $db, int $owner, string $now): array
{
    $store = new Customer_store($db);
    $out = [];
    foreach ([
        'sc' => ['Remedios', 'Santos (SAMPLE)', 'SC', '', ['id_number' => 'OSCA-SAMPLE-0001', 'tin' => '000-000-010-00000']],
        'pwd' => ['Juan', 'Dela Cruz (SAMPLE)', 'PWD', '', ['id_number' => 'PWD-SAMPLE-0002', 'tin' => '']],
        'naac' => ['Carlo', 'Reyes (SAMPLE)', 'NAAC', '', ['id_number' => 'PNSTM-SAMPLE-0003', 'tin' => '']],
        'sp' => ['Liza', 'Mendoza (SAMPLE)', 'SP', '', ['id_number' => 'SPIC-SAMPLE-0004', 'tin' => '', 'child_name' => 'Mika Mendoza (SAMPLE)', 'child_birth_date' => '2023-03-14']],
        'company' => ['Accounts', 'Payable (SAMPLE)', '', 'SAMPLE Hospital Corp.', []],
    ] as $key => [$first, $last, $code, $company, $buyer]) {
        $account = 'SAMPLE-' . strtoupper($key);
        $found = $db->value('SELECT person_id FROM {customers} WHERE account_number = :a', ['a' => $account]);
        if ($found === null) {
            $parsed = Customer_rules::parse([
                'first_name' => $first, 'last_name' => $last, 'consent' => '1', 'discount_code' => $code,
                'discount' => isset(\Radiance\Pos\DiscountBuyer::PERCENT[$code]) ? (string) (\Radiance\Pos\DiscountBuyer::PERCENT[$code] / 100) : '0',
                'discount_type' => '0', 'tax_id' => $key === 'company' ? '000-000-020-00000' : ($buyer['tin'] ?? ''), 'company_name' => $company, 'account_number' => $account,
                'taxable' => '1', 'address_1' => 'SAMPLE address', 'city' => 'Bacolod City', 'comments' => 'SAMPLE customer made by tools/seed-bir-demo.php (#111)',
            ], ['existing' => null, 'person_id' => $owner, 'now' => $now, 'rewards' => false, 'package_ids' => [], 'destination_tax' => true, 'tax_codes' => [],
                'email_taken' => static fn (): bool => false, 'account_taken' => static fn (): bool => false]);
            if ($parsed['errors'] !== []) {
                throw new RuntimeException('the SAMPLE customer ' . $account . ' was refused: ' . json_encode($parsed['errors']));
            }
            $found = $store->save(null, $parsed['person'], $parsed['customer']);
        }
        $out[$key] = ['id' => (int) $found, 'buyer' => $buyer + ['name' => trim($first . ' ' . $last)]];
    }

    return $out;
}

/**
 * The suppliers, with their BIR details for 2307 and the 2550Q (found again by their account number): a VAT-registered
 * corporation (the VAT items, WC158) and a non-VAT trader (the VAT-exempt medicines, WI158: 2550Q item 48)
 * @return array{vat: int, non_vat: int}
 */
function rpos_seed_suppliers(object $db): array
{
    $out = [];
    foreach ([
        'vat' => ['SAMPLE Pharma Distributor Inc.', 'Sales', 'Desk (SAMPLE)', 'SAMPLE-SUPPLIER', '000-000-030-00000', 'C', 'V', 'WC158', 'SAMPLE: 3 Supply Road'],
        'non_vat' => ['SAMPLE Generics Trading', 'Pedro', 'Garcia (SAMPLE)', 'SAMPLE-SUPPLIER-2', '000-000-040-00000', 'I', 'N', 'WI158', 'SAMPLE: 4 Market St.'],
    ] as $key => [$company, $first, $last, $account, $tin, $payee, $vat, $atc, $address]) {
        $found = $db->value('SELECT person_id FROM {suppliers} WHERE account_number = :a', ['a' => $account]);
        if ($found === null) {
            $parsed = Supplier_rules::parse([
                'company_name' => $company, 'category' => '0', 'first_name' => $first, 'last_name' => $last, 'account_number' => $account, 'tax_id' => $tin,
                'address_1' => $address, 'city' => 'Bacolod City', 'zip' => '6100', 'comments' => 'SAMPLE supplier made by tools/seed-bir-demo.php (#111)',
                'bir_payee_type' => $payee, 'bir_vat_status' => $vat, 'bir_atc' => $atc, 'bir_registered_name' => $payee === 'C' ? $company : '',
                'bir_registered_address' => $address . ', Bacolod City', 'bir_zip' => '6100',
            ], static fn (): bool => false);
            if ($parsed['errors'] !== []) {
                throw new RuntimeException('the SAMPLE supplier ' . $account . ' was refused: ' . json_encode($parsed['errors']));
            }
            $found = (new Supplier_store($db))->save(null, $parsed['person'], $parsed['supplier'], $parsed['bir']);
        }
        $out[$key] = (int) $found;
    }

    return $out;
}

/**
 * The SAMPLE items: key => [name, category, price, cost, VAT-exempt, the units the two receivings bring]: about what
 * two weeks sell, so the stock never goes below 0 and the quarter's VAT on purchases stays under the VAT on sales
 */
const RPOS_SEED_ITEMS = [
    'para' => ['Paracetamol 500mg tablet (SAMPLE)', 'MEDICINE', '6.00', '4.00', false, [150, 70]],
    'vitc' => ['Vitamin C 500mg capsule (SAMPLE)', 'VITAMINS', '9.50', '6.50', false, [600, 300]],
    'alcohol' => ['Isopropyl alcohol 70% 500ml (SAMPLE)', 'SUPPLIES', '85.00', '62.00', false, [40, 24]],
    'mask' => ['Face mask, box of 50 (SAMPLE)', 'SUPPLIES', '150.00', '110.00', false, [45, 20]],
    'diaper' => ['Baby diapers medium x24 (SAMPLE)', 'BABY', '420.00', '330.00', false, [16, 8]],
    'formula' => ['Infant formula 900g (SAMPLE)', 'BABY', '980.00', '790.00', false, [10, 6]],
    'metformin' => ['Metformin 500mg tablet (SAMPLE, VAT-exempt)', 'MEDICINE', '8.00', '5.00', true, [600, 500]],
    'losartan' => ['Losartan 50mg tablet (SAMPLE, VAT-exempt)', 'MEDICINE', '12.00', '7.50', true, [300, 200]],
    'insulin' => ['Insulin glargine pen (SAMPLE, VAT-exempt)', 'MEDICINE', '1450.00', '1100.00', true, [8, 6]],
];

/**
 * The items, as the item form saves them (a new item starts at 0 everywhere; the receivings bring the stock), found
 * again by their item number
 * @return array<string, int> key => item id
 */
function rpos_seed_items(object $db, int $owner, int $location, array $categories, array $suppliers): array
{
    $store = new Item_store($db, $owner);
    $locations = [];
    foreach ($db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0') as $row) {
        $locations[(int) $row['location_id']] = (string) $row['location_name'];
    }
    $out = [];
    $n = 0;
    foreach (RPOS_SEED_ITEMS as $key => [$name, $category, $price, $cost, $exempt]) {
        $number = sprintf('SAMPLE-BIR-%02d', ++$n);
        $supplier = $suppliers[$exempt ? 'non_vat' : 'vat'];
        $found = $db->value('SELECT item_id FROM {items} WHERE item_number = :n', ['n' => $number]);
        if ($found === null) {
            $parsed = Item_rules::parse_item([
                'name' => $name, 'category' => $category, 'item_number' => $number, 'cost_price' => $cost, 'unit_price' => $price, 'receiving_quantity' => '1',
                'reorder_level' => '0', 'supplier_id' => (string) $supplier, 'tax_category_id' => (string) ($exempt ? $categories['exempt'] : $categories['vat']),
                // at most 30 characters: a receiving keeps the item's description on its line, in OSPOS's 30 (Receivings_rules)
                'description' => 'SAMPLE item (seed, #111)',
            ], ['existing' => null, 'locations' => $locations, 'current_quantities' => [], 'destination_tax' => true, 'tax_category_ids' => [$categories['vat'], $categories['exempt']],
                'supplier_ids' => array_values($suppliers), 'item_types' => [Item_rules::ITEM], 'default_pack_name' => 'Each', 'multi_pack' => false, 'include_hsn' => false,
                'barcode_taken' => static fn (string $number): bool => $store->barcode_taken($number, null)]);
            if ($parsed['errors'] !== []) {
                throw new RuntimeException('the SAMPLE item ' . $number . ' was refused: ' . json_encode($parsed['errors']));
            }
            $found = $store->save(null, $parsed, $locations, [], ['destination_tax' => true, 'comment' => 'SAMPLE item (#111)', 'picture' => null, 'remove_picture' => false]);
        }
        $out[$key] = (int) $found;
    }

    return $out;
}

/** The SAMPLE BIR machine (found again by its name) */
function rpos_seed_machine(object $db, int $location, string $first, string $now): int
{
    $machines = new Bir_machines($db);
    foreach ($machines->all() as $id => $machine) {
        if ($machine['name'] === 'SAMPLE Counter 1') {
            return (int) $id;
        }
    }

    return $machines->save(null, ['name' => 'SAMPLE Counter 1', 'location_id' => $location, 'min' => 'SAMPLE-MIN-0000000001', 'serial_no' => 'SAMPLE-SN-0000001',
        'ptu_no' => 'SAMPLE-PTU-FP000000-000-0000001-00000', 'ptu_date' => (new DateTimeImmutable($first))->modify('-30 days')->format('Y-m-d')], $now);
}

/**
 * One day of the shop: the stock received (the first day, and the second week's), Shift 1 and Shift 2 with their cash
 * counts and sales, the voids and returns of the plan, then the day's Z
 */
function rpos_seed_day(object $db, int $d, int $days, string $day, array $setup, array &$made, array &$named, Rpos_seed_dice $dice): void
{
    $store = new SqliteStore($db);
    $at = static fn (string $time): string => $day . ' ' . $time . ':00';
    if ($d === 0 || $d === 9) {
        $made['receivings'] += rpos_seed_receive($db, $store, $setup, $at('07:30'), $d === 0 ? 0 : 1);
    }
    $shifts = [[$setup['cashiers'][0], '08:00', '14:00', 'Shift 1'], [$setup['cashiers'][1], '14:05', '21:00', 'Shift 2']];
    foreach ($shifts as $s => [$cashier, $open, $close, $label]) {
        $counts = new Cashup_store($db);
        $cashup = $counts->open_for($cashier, 200000, $at($open));
        $minute = (int) substr($open, 0, 2) * 60 + (int) substr($open, 3, 2) + 25;
        foreach (rpos_seed_plan($d, $days, $s, $dice) as $event) {
            $minute += 25 + $dice->roll(40);
            $time = $at(sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60));
            rpos_seed_event($db, $store, $setup, $event, $time, $cashier, $made, $named, $d);
        }
        // the drawer counted at the close: as expected, but one day short and one over (each with its remark)
        $variance = ($d === 4 && $s === 1) ? -2000 : (($d === $days - 3 && $s === 0) ? 1000 : 0);
        rpos_seed_close_count($db, $counts, $cashup, $at($close), $cashier, $variance, $label);
        $made['cash_counts']++;
    }
    // the day's Z, closed by the second shift's cashier
    $machines = new Bir_machines($db);
    $machine = $machines->get($setup['machine']);
    $page = new Bir_page('z_reading', $db, rpos_seed_config($db), ['now' => $at('21:30'), 'machines' => $machines->all(true), 'device' => $setup['machine'], 'can_close' => true]);
    $page->close_z($setup['machine'], $machine['z_count'] + 1, $setup['cashiers'][1]);
    $made['z_readings']++;
}

/**
 * What a shift rings, in order: each [kind, basket or name, payment, customer key]. Ordinary sales on every shift; the
 * special ones on their days (the plan says which, so the forms show each kind at least once):
 *   SC: days 1, 9, last; PWD: 2, last-2; NAAC: 5; Solo Parent: 6; a line discount (10%, 5%: E-1's Discount: Others):
 *   2, last-2; Withholding Tax: 3, last-1; invoices: 4 (check),
 *   last-3 (card); returns by receipt: 7 (day 5's first sale), last-3 (day 9's SC sale); voids: 8 (the same day),
 *   10 (the day's last sale so far, by the second shift; both before the day's Z)
 */
function rpos_seed_plan(int $d, int $days, int $shift, Rpos_seed_dice $dice): array
{
    $baskets = [
        [['para', 10]], [['vitc', 30], ['alcohol', 1]], [['mask', 1], ['para', 4]], [['metformin', 30]], [['losartan', 30], ['para', 2]],
        [['alcohol', 2]], [['insulin', 1], ['metformin', 60]], [['vitc', 10], ['mask', 1]], [['diaper', 1]], [['formula', 1], ['vitc', 20]],
    ];
    $payments = ['Cash', 'Cash', 'Cash', 'GCash', 'Credit Card'];
    $plan = [];
    $count = 3 + $dice->roll(2);
    for ($i = 0; $i < $count; $i++) {
        $plan[] = ['sale', $baskets[$dice->roll(count($baskets))], $payments[$dice->roll(count($payments))], null];
    }
    $last = $days - 1;
    $special = [
        // day => shift => events
        1 => [0 => [['sale', [['metformin', 30], ['para', 10]], 'Cash', 'sc']]],
        2 => [0 => [['sale', [['alcohol', 2, 10], ['mask', 1]], 'Cash', null]], 1 => [['sale', [['losartan', 30], ['alcohol', 1]], 'GCash', 'pwd']]],
        3 => [0 => [['withholding', [['mask', 20], ['alcohol', 10]], 'Cash', 'company']]],
        4 => [1 => [['invoice', [['mask', 10], ['vitc', 100]], 'Check', 'company']]],
        5 => [0 => [['sale', [['vitc', 30], ['para', 20]], 'Cash', 'naac']]],
        6 => [1 => [['sale', [['diaper', 2], ['formula', 1]], 'Cash', 'sp']]],
        7 => [0 => [['return', 'd5_first', 'Cash', null]]],
        8 => [0 => [['void_today', [['mask', 2]], 'Cash', null]]],
        9 => [1 => [['sale', [['insulin', 1], ['metformin', 30]], 'Cash', 'sc', 'd9_sc']]],
        // the day's last sale so far voided by the second shift, before the day's Z (#97: a void after its Z is refused)
        10 => [1 => [['void', 'd10_last', null, null]]],
    ];
    $special[$last - 3][1][] = ['invoice', [['alcohol', 6], ['mask', 6]], 'Credit Card', 'company'];
    $special[$last - 3][0][] = ['return', 'd9_sc', 'Cash', null];
    $special[$last - 2][0][] = ['sale', [['losartan', 60]], 'Cash', 'pwd'];
    $special[$last - 2][1][] = ['sale', [['formula', 1, 5], ['vitc', 30]], 'Credit Card', null];
    $special[$last - 1][1][] = ['withholding', [['alcohol', 12]], 'Cash', 'company'];
    $special[$last][0][] = ['sale', [['metformin', 60], ['vitc', 10]], 'GCash', 'sc'];
    foreach ($special[$d][$shift] ?? [] as $event) {
        // in the middle of the shift, among the ordinary sales
        array_splice($plan, 1 + $dice->roll(count($plan)), 0, [$event]);
    }

    return $plan;
}

/** One event of a shift (rpos_seed_plan), at $time, by $cashier */
function rpos_seed_event(object $db, SqliteStore $store, array $setup, array $event, string $time, int $cashier, array &$made, array &$named, int $d): void
{
    $kind = $event[0];
    if ($kind === 'void') {
        // a sale rung earlier today voided by the next shift (Daily Sales > the sale > Void, with its reason)
        if (isset($named[$event[1]])) {
            rpos_seed_void($db, $store, $named[$event[1]], $cashier, $time, 'customer_cancelled', 'SAMPLE: the customer returned before leaving');
            $made['voids']++;
        }

        return;
    }
    if ($kind === 'return') {
        if (isset($named[$event[1]])) {
            rpos_seed_ring($store, $setup, $time, $cashier, [], 'Cash', null, 'return', 'POS ' . $named[$event[1]]);
            $made['returns']++;
        }

        return;
    }
    $mode = $kind === 'invoice' ? 'sale_invoice' : 'sale';
    $id = rpos_seed_ring($store, $setup, $time, $cashier, $event[1], (string) $event[2], $event[3], $mode, null, $kind === 'withholding');
    $made['sales']++;
    if ($kind === 'void_today') {
        // rung by mistake, canceled twenty minutes later the same day
        rpos_seed_void($db, $store, $id, $cashier, (new DateTimeImmutable($time))->modify('+20 minutes')->format('Y-m-d H:i:s'), 'wrong_item', 'SAMPLE: rung by mistake');
        $made['voids']++;
    }
    if (isset($event[4])) {
        $named[$event[4]] = $id;
    }
    $named['d' . $d . '_last'] = $id;
    $named['d' . $d . '_first'] ??= $id;
}

/**
 * A sale rung on the SAMPLE machine through the money engine, saved as the register saves it (one transaction,
 * Bir_counter numbering it): the customer (and the special buyer's ID), the lines, the payment (Cash: tendered to the
 * next round amount, with change; Withholding Tax: 1% of the VAT-exclusive amount, the rest in cash), then Complete
 * @param list<array{0: string, 1: int, 2?: int}> $basket item key, quantity, a line discount in percent
 * @return int the sale id
 */
function rpos_seed_ring(SqliteStore $store, array $setup, string $time, int $cashier, array $basket, string $payment, ?string $customer, string $mode, ?string $receipt = null, bool $withholding = false): int
{
    $register = new Register($store, $cashier, new DateTimeImmutable($time));
    $register->location = $setup['location'];
    $register->machine = new Bir_counter($store->db(), $setup['machine']);
    if ($mode !== 'sale') {
        $register->change_mode($mode);
    }
    if ($customer !== null) {
        $register->select_customer((string) $setup['customers'][$customer]['id']);
        $buyer = $setup['customers'][$customer]['buyer'];
        if ($buyer !== [] && isset($buyer['id_number'])) {
            $register->set_buyer($buyer);
        }
    }
    if ($receipt !== null) {
        $register->add($receipt);
    }
    foreach ($basket as $line) {
        [$key, $quantity] = $line;
        $register->add((string) $setup['items'][$key]);
        if ($quantity !== 1 || isset($line[2])) {
            $page = $register->index();
            $row = end($page['lines']);
            $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => (string) $quantity, 'discount' => isset($line[2]) ? (string) $line[2] : $row['discount']->text(),
                'description' => '', 'serialnumber' => ''] + (isset($line[2]) ? ['discount_type' => '0'] : []));
        }
    }
    $page = $register->index();
    $total = $page['total'];
    if ($withholding) {
        // a company buyer withholds 1% of the amount net of VAT (WC158) and gives the shop its 2307
        $register->add_payment(Payment::WITHHOLDING, $total->div(112)->round(2)->text(2));
        // what is left to pay (the page's amount_due is OSPOS's change, 0 until overpaid)
        $paid = $register->index();
        $total = $paid['total']->sub($paid['payments_total']);
    }
    if ($payment === 'Cash' && $total->sign() > 0) {
        // the customer hands over the next round amount (whole centavos: no float)
        $due = $total->round(2)->to_scaled(2);
        $step = $due > 50000 ? 10000 : 2000;
        $register->add_payment(Payment::CASH, Num::scaled(intdiv($due + $step - 1, $step) * $step, 2)->text(2));
    } else {
        $register->add_payment($payment, $total->text(2));
    }
    // the register offers Complete only once the payments cover the sale (Sales::complete): never an underpaid SAMPLE
    if (empty($register->index()['payments_cover_total'])) {
        throw new RuntimeException('the SAMPLE sale at ' . $time . ' is not paid in full');
    }
    $page = $store->transaction(fn () => $register->complete());
    if ($page === null || !isset($page['sale_id_num']) || (int) $page['sale_id_num'] <= 0 || ($page['view'] ?? '') === 'sales/register') {
        throw new RuntimeException('the SAMPLE sale at ' . $time . ' was not saved: ' . json_encode($page['error'] ?? null));
    }

    return (int) $page['sale_id_num'];
}

/**
 * The stock received through the receivings engine, one receiving per supplier, with its notices (as Receivings saves
 * it): $round 0 the first day's, 1 the second week's
 * @return int how many receivings
 */
function rpos_seed_receive(object $db, SqliteStore $store, array $setup, string $time, int $round): int
{
    $done = 0;
    foreach (['vat' => false, 'non_vat' => true] as $supplier => $exempt_items) {
        $receiving = new Receiving($store, $setup['owner'], new DateTimeImmutable($time));
        $receiving->location = $setup['location'];
        $receiving->index();
        $receiving->select_supplier((string) $setup['suppliers'][$supplier]);
        $receiving->reference = 'SAMPLE-DR-' . substr($time, 0, 10) . '-' . ($supplier === 'vat' ? 'A' : 'B');
        foreach (RPOS_SEED_ITEMS as $key => [$name, $category, $price, $cost, $exempt, $units]) {
            if ($exempt === $exempt_items) {
                $receiving->add_item_id($setup['items'][$key], Num::int($units[$round]), Num::int(1), Num::of($cost));
            }
        }
        $page = $receiving->complete('Cash', null);
        $id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
        if ($id <= 0) {
            throw new RuntimeException('the SAMPLE receiving at ' . $time . ' was not saved');
        }
        $data = new Receivings_store($db);
        $notices = Receivings_rules::notices($receiving->saved, $id, (defined('BASE_URL') ? BASE_URL : '') . 'receivings/receipt/' . $id,
            static fn (Num $n): string => '₱' . Bir_format::amount($n->round(2)->to_scaled(2)), $data->location_names());
        $data->after_save($id, $receiving->saved, $notices, $time);
        $done++;
    }

    return $done;
}

/** A completed sale voided as Daily Sales voids it (#97: Sales_edit::void, with its reason); a refusal stops the seed */
function rpos_seed_void(object $db, SqliteStore $store, int $sale_id, int $by, string $time, string $code, string $text): void
{
    $result = (new Sales_edit($db, $store, new Shop($store->config())))->void($sale_id, $by, $time, $code, $text);
    if ($result['errors'] !== []) {
        throw new RuntimeException('void of POS ' . $sale_id . ' refused: ' . implode(', ', array_map(static fn (array $e): string => (string) $e[0], $result['errors'])));
    }
}

/**
 * A shift's closing cash verified as the Cash count page does it (#110, Cashup_store::close_shift): what the drawer
 * should hold worked out (closing()), the drawer counted by denomination ($variance off it: short or over, said in
 * the remark the page asks for then)
 */
function rpos_seed_close_count(object $db, Cashup_store $counts, int $cashup_id, string $time, int $cashier, int $variance, string $label): void
{
    $row = $counts->cashup($cashup_id);
    $date_and_time = \Radiance\AppConfig::enabled('date_or_time_format');
    $figures = $counts->closing($row, $time, $date_and_time);
    $counted = max(0, $figures['closed_amount_cash'] + $variance);
    $pieces = [];
    $left = $counted;
    foreach (Cashup_rules::DENOMINATIONS as $value) {
        if ($left >= $value) {
            $pieces[$value] = intdiv($left, $value);
            $left %= $value;
        }
    }
    if ($left !== 0) {
        $pieces = []; // centavos no coin makes up: counted as one amount
    }
    $remark = $variance === 0 ? '' : 'SAMPLE ' . $label . ': ' . ($variance < 0 ? 'short' : 'over') . ' ' . Bir_format::amount(abs($variance)) . ', counted again with the supervisor';
    $result = $counts->close_shift($cashup_id, $cashier, $counted, $pieces, $remark, $time, $date_and_time);
    if (!$result['ok']) {
        throw new RuntimeException('closing of cash count ' . $cashup_id . ' refused: ' . $result['error']);
    }
}

/** --name value / --flag */
function rpos_seed_options(array $argv): array
{
    $o = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = (string) $argv[$i];
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $name = substr($arg, 2);
        if (in_array($name, ['yes', 'again'], true)) {
            $o[$name] = true;
        } elseif (isset($argv[$i + 1])) {
            $o[$name] = (string) $argv[++$i];
        }
    }

    return $o;
}

function rpos_seed_main(array $argv): int
{
    $repo = dirname(__DIR__);
    $o = rpos_seed_options($argv);
    try {
        $target = rpos_seed_target($o, (string) (getenv('RPOS_HOME') ?: (getenv('HOME') . '/radiance-pos')), $repo);
        $db = Db::connect('seed_bir', ['driver' => 'sqlite', 'path' => $target['file']]);
        rpos_seed_ready($db, isset($o['again']));
        $env = dirname($target['file']) . '/.env';
        if (!defined('BASE_URL') && is_file($env)) {
            $base = (string) (\Radiance\Env::load($env)['BASE_URL'] ?? '');
            if ($base !== '') {
                define('BASE_URL', rtrim($base, '/') . '/');
            }
        }
        $made = rpos_seed_bir($db, array_filter(['days' => isset($o['days']) ? (int) $o['days'] : null, 'end' => $o['end'] ?? null], static fn ($v): bool => $v !== null));
    } catch (Rpos_seed_refusal $e) {
        fwrite(STDERR, 'seed-bir-demo: refused: ' . $e->getMessage() . "\n");

        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, 'seed-bir-demo: ' . $e->getMessage() . "\n");

        return 1;
    }
    $config = rpos_seed_config($db);
    $badge = \RposConfig\Checks::bir_badge($config, \RposConfig\Store::vat_facts($db, $config), \RposConfig\Store::machines($db), date('Y-m-d'));
    printf("seeded %s: %d days (%s to %s) on machine %d \"SAMPLE Counter 1\": %d sales, %d returns, %d voids, %d receivings, %d cash counts, %d Z-Readings\n",
        $target['slug'], $made['days'], $made['first'], $made['end'], $made['machine'], $made['sales'], $made['returns'], $made['voids'], $made['receivings'], $made['cash_counts'], $made['z_readings']);
    echo 'BIR setup checks: ' . ($badge['ok'] ? 'all pass' : $badge['count'] . ' to look at: ' . implode(' | ', array_map(static fn (array $p): string => $p['id'], $badge['problems']))) . "\n";
    $q = Bir_period::quarter_key_of($made['end'], (int) ($config['financial_year'] ?? '1') ?: 1);
    echo "see: reports/bir/sales_summary?machine={$made['machine']}&from={$made['first']}&to={$made['end']}, reports/bir/z_reading?machine={$made['machine']}, "
        . "reports/bir/x_reading?machine={$made['machine']}&day={$made['end']}, reports/bir/sales_book?book=sc&from={$made['first']}&to={$made['end']}, "
        . "reports/bir/vat_return?quarter=$q, reports/bir/certificates?quarter=$q, reports/bir/inventory_list?as_of={$made['end']}, sales/manage (any receipt)\n";

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_seed_main($_SERVER['argv']));
}

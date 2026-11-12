#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/seed-demo.php (#164; owner, 2026-10-29: "seeded like as if it is been working for atleast 2 months. and has a
 * real complete data. do not allow empty records on a database. to validate all things", "probe all insertable
 * records"). The demo shop as a pharmacy with two branches (tools/seed-demo-data.php) that has run POS v3 since
 * August 1: every day of both branches lived through the app's own code (the register, the receivings engine, the
 * cash counts, the Z-Readings, supplier orders and papers, expenses, gift cards, rewards, notices, chat, the
 * certification), until now; then kept alive by the hourly cron (--catch-up), which lives the hours since.
 *
 *   php tools/seed-demo.php --build <dir> --yes            a NEW shop file <dir>/pos.sqlite (refused if it is there),
 *                                                          its papers and chat files in <dir>; dir inside this repo's
 *                                                          dev/tenants, or /srv/build (ribs02, the build server)
 *   php tools/seed-demo.php --catch-up --shop demo --yes   the demo shop on the host, the hours since it was last lived
 *   php tools/seed-demo.php --catch-up --file <dev copy> --yes
 *   php tools/seed-demo.php --install <dir> --shop demo --yes   on the host: the built file becomes demo's. The current
 *                                                          file is kept beside it (pos.sqlite.before-seed-<time>, never
 *                                                          deleted); the mail settings are carried over from it, the
 *                                                          shown sign-ins get DEMO_PASSWORD (#169); then --catch-up
 *   php tools/seed-demo.php --reset --shop demo --yes      the hourly cron (#169): the demo back to its seeded shop, lived on
 *                                                          to now. The seeded copy (tenants/demo/pristine.sqlite, never
 *                                                          served) lives the hours since; a fresh copy of it, the shown
 *                                                          sign-ins on DEMO_PASSWORD, replaces the visitors' file (the
 *                                                          owner's dialog: "the visitor's copy is not kept"); the shop
 *                                                          answers 503 for that moment (core/Demo::RESETTING)
 *   php tools/seed-demo.php --check --file <pos.sqlite>    every table has rows (EMPTY_BY_DESIGN apart); exit 3 if not
 * The demo's time clock is on (#210; the owner's dialog: every shop starts off, the demo on): turned on by the owner in
 * the first morning's setup; a demo file from before the switch (the seeded copy a --reset lives on, a --catch-up's
 * file) is turned on before it lives on (rpos_demo_clock_on), so its punches keep coming.
 * Its expenses have branches (#211): each branch's own, the fiber internet the whole shop's; a demo file from before
 * (the same two) has them given once before it lives on (rpos_demo_expense_branches).
 * Its GCash is tracked (#212; the owner's dialog: every shop starts off, the demo on): the owner turns e-wallets on in
 * the first morning's setup with the Lacson GCash wallet (RPOS_DEMO_WALLET); every day at Lacson a few cash-ins and
 * cash-outs (their fees invoiced), now and then one voided, each shift's opening and closing with the wallet's balance,
 * the fiber internet paid from the wallet, a weekly transfer out to the bank. A demo file from before (the seeded copy
 * a --reset lives on, a --catch-up's file) is turned on, with the wallet, before it lives on (rpos_demo_ewallets_on).
 *   options: --start Y-m-d (the first day, --build only; default 2026-08-01), --until 'Y-m-d H:i:s' (default now)
 * Exit 0 done, 1 an error (the event being written is undone; those before it stay), 2 refused, 3 a table is empty.
 *
 * Rules it keeps:
 * - Only the demo shop or a copy is ever written (the other shops' files are refused by path, the demo by its marker).
 * - People, items, customers and suppliers look real; every BIR number says SAMPLE; e-mails are @example.com.
 * - Every row is written by the app's own stores and engines, as the screens write them; the time the app takes from
 *   the clock (the activity log, the stock moves, the notices) is set to the moment being lived (Rpos_demo_clock).
 * - The same day comes out the same on every run (dice from the day, the branch, the event).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/seed-bir-demo.php';
require_once __DIR__ . '/seed-demo-data.php';
require_once __DIR__ . '/new-shop.php';
foreach ([
    'modules/orders/lib/Order_rules.php', 'modules/orders/lib/Order_store.php', 'modules/supplier_papers/lib/Paper_store.php',
    'modules/chat/lib/Chat_files.php', 'modules/chat/lib/Chat_store.php', 'modules/chat/lib/Chat_mentions.php', 'modules/chat/lib/Chat_presence.php', 'modules/notices/lib/Notice_store.php',
    'modules/giftcards/lib/Giftcard_rules.php', 'modules/giftcards/lib/Giftcard_store.php', 'modules/expenses/lib/Expense_rules.php',
    'modules/expenses/lib/Expense_store.php', 'modules/expenses_categories/lib/Expense_category_store.php', 'modules/item_kits/Item_kit_rules.php',
    'modules/item_kits/Item_kit_store.php', 'modules/items/Item_coverage.php', 'modules/items/Vat_exempt.php', 'modules/items/Vat_exempt_store.php',
    'modules/home/lib/Home_checklist.php', 'modules/expenses/lib/Expense_schedules.php',
    'modules/cashups/lib/Wallet_store.php', 'modules/sales/Sales_edit.php',
] as $rpos_file) {
    require_once dirname(__DIR__) . '/' . $rpos_file;
}

use Radiance\Pos\Num;
use Radiance\Pos\Payment;
use Radiance\Pos\Receiving;
use Radiance\Pos\Register;
use Radiance\Pos\SqliteStore;

/** The first day the shop lived on POS v3 */
const RPOS_DEMO_START = '2026-08-01';
/** app_config: the moment lived up to (Y-m-d H:i:s), and when the shop was built */
const RPOS_DEMO_SEEDED_TO = 'rpos_demo_seeded_to';
const RPOS_DEMO_MARKER = 'rpos_demo_seed';
/** The demo's GCash (#212): Lacson's own number, the balance its app showed the first morning */
const RPOS_DEMO_WALLET = ['name' => 'Lacson GCash', 'branch' => 1, 'last4' => '4821', 'start' => 1500000];

/** app_config: when the demo's expenses were given their branches (#211, rpos_demo_expense_branches) */
const RPOS_DEMO_EXPENSE_BRANCHES = 'rpos_demo_expense_branches';
/**
 * Tables a shop running for months still has empty, and why (--check): never written by radiance-pos, a
 * queue that empties itself, or a setting the demo does not use
 */
const RPOS_DEMO_EMPTY_BY_DESIGN = [
    'customers_points' => 'an unused table of the schema: no screen of radiance-pos ever writes it (reward points are in sales_reward_points and customers.points)',
    'items_taxes' => 'per-item taxes are for shops without destination-based tax; the demo uses destination-based VAT (tax categories)',
    'rollup_dirty' => 'a queue: the days to roll up again; emptied by bin/rpos-report rollup',
    'rpos_bir_dirty' => "a queue: the BIR days to count again; emptied when a BIR page is read (today's marks stay until tomorrow)",
    'sessions' => 'an unused table of the schema: radiance-pos keeps sign-ins in files',
    'radiance_nonces' => 'Radiance Store bridge (radiance_sync) one-time numbers: written only when Radiance Store pulls the shop',
    'rpos_phone_sigs' => "a queue: a linked phone's signatures from the last 5 minutes, so none is accepted twice (#172)",
    'rpos_push_queue' => 'a queue: the phone alerts of this moment, written out to run/push/out/ after the request and gone from here (#175)',
];
/** Tables whose time the app takes from the clock: the rows an event writes get the moment being lived */
const RPOS_DEMO_CLOCKED = ['rpos_events', 'inventory', 'notices', 'notice_persons', 'rpos_notice_seen', 'rpos_vat_exempt_items',
    'rpos_item_coverage', 'rpos_category_coverage', 'giftcards', 'items'];
/** Holidays: day => [open, close] (both branches), or null when closed */
const RPOS_DEMO_HOLIDAYS = ['2026-08-21' => ['09:00', '18:00'], '2026-08-25' => ['09:00', '18:00'], '2026-11-01' => ['08:00', '17:00'],
    '2026-11-02' => ['08:00', '18:00'], '2026-11-30' => ['09:00', '18:00'], '2026-12-08' => ['09:00', '18:00'], '2026-12-25' => null,
    '2026-12-30' => ['09:00', '18:00'], '2027-01-01' => null];
/** How many sales an hour brings, relative (Lacson's hours 07 to 21) */
const RPOS_DEMO_HOURS = [7 => 0.5, 8 => 0.8, 9 => 1.1, 10 => 1.3, 11 => 1.2, 12 => 1.0, 13 => 0.9, 14 => 0.9, 15 => 1.0, 16 => 1.1, 17 => 1.3,
    18 => 1.3, 19 => 1.0, 20 => 0.7, 21 => 0.4];
/** Lacson's sales on an ordinary weekday */
const RPOS_DEMO_SALES_A_DAY = 52;

final class Rpos_demo_refusal extends RuntimeException
{
}

/**
 * The time the app takes from the clock, set to the moment being lived: the activity log is told the moment
 * (Activity::$at: it is never changed once written, #97); the other rows an event writes whose time columns hold the
 * real time (date() inside the app) are given the event's time
 */
final class Rpos_demo_clock
{
    /** @var array<string, list<string>> table => its time columns */
    private array $columns = [];

    public function __construct(private object $db)
    {
        foreach (RPOS_DEMO_CLOCKED as $table) {
            foreach ($db->select('PRAGMA table_info("' . $table . '")') as $col) {
                $name = (string) $col['name'];
                if (preg_match('/(^|_)(at|time|date)$|_time$|_date$|^date|time$/', $name) === 1) {
                    $this->columns[$table][] = $name;
                }
            }
        }
    }

    /** $work at the moment $at: what it writes with the real time gets $at */
    public function at(string $at, callable $work): mixed
    {
        $real = date('Y-m-d H:i:s');
        \Radiance\Activity::$at = $at < $real ? $at : null;
        try {
            $result = $work();
        } finally {
            \Radiance\Activity::$at = null;
        }
        if ($at >= $real) {
            return $result;
        }
        foreach ($this->columns as $table => $cols) {
            foreach ($cols as $col) {
                $this->db->exec('UPDATE "' . $table . '" SET "' . $col . '" = :at WHERE "' . $col . '" >= :real', ['at' => $at, 'real' => $real]);
            }
        }

        return $result;
    }
}

/** A dice from a text (the day, the branch, the event): the same text, the same rolls */
function rpos_demo_dice(string $key): Rpos_seed_dice
{
    return new Rpos_seed_dice(crc32($key) & 0x7fffffff);
}

/** A whole number from $lo to $hi */
function rpos_demo_between(Rpos_seed_dice $dice, int $lo, int $hi): int
{
    return $lo + $dice->roll(max(1, $hi - $lo + 1));
}

/** True $percent of the time (0.1 steps) */
function rpos_demo_chance(Rpos_seed_dice $dice, float $percent): bool
{
    return $dice->roll(1000) < (int) round($percent * 10);
}

/** A roll of 0 .. $sides - 1 for any size (one roll of the dice reaches only 32767) */
function rpos_demo_roll(Rpos_seed_dice $dice, int $sides): int
{
    return $sides <= 32768 ? $dice->roll(max(1, $sides)) : ($dice->roll(32768) * 32768 + $dice->roll(32768)) % $sides;
}

/** A key of $weights (key => weight) */
function rpos_demo_pick(Rpos_seed_dice $dice, array $weights): string|int
{
    $total = (int) array_sum($weights);
    $roll = rpos_demo_roll($dice, max(1, $total));
    foreach ($weights as $key => $weight) {
        $roll -= (int) $weight;
        if ($roll < 0) {
            return $key;
        }
    }

    return array_key_first($weights);
}

function rpos_demo_day_index(string $day): int
{
    return (int) (new DateTimeImmutable(RPOS_DEMO_START))->diff(new DateTimeImmutable($day))->format('%r%a');
}

function rpos_demo_minutes(string $hhmm): int
{
    return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
}

function rpos_demo_time(string $day, int $minutes, int $seconds = 0): string
{
    return sprintf('%s %02d:%02d:%02d', $day, intdiv($minutes, 60), $minutes % 60, $seconds);
}

/** --name value / --flag */
function rpos_demo_options(array $argv): array
{
    $flags = ['yes', 'catch-up', 'check', 'reset'];
    $o = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = (string) $argv[$i];
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $name = substr($arg, 2);
        if (in_array($name, $flags, true)) {
            $o[$name] = true;
        } elseif (isset($argv[$i + 1])) {
            $o[$name] = (string) $argv[++$i];
        }
    }

    return $o;
}

/**
 * A folder a new demo may be built in: inside $repo/dev/tenants or /srv/build, not there yet or empty, never a
 * shop's own folder under a radiance-pos tenants directory
 */
function rpos_demo_build_dir(string $dir, string $repo, array $roots = ['/srv/build']): string
{
    $parent = realpath(dirname($dir));
    $dev = realpath(rtrim($repo, '/') . '/dev/tenants');
    $inside = false;
    foreach (array_merge($dev !== false ? [$dev] : [], array_filter(array_map('realpath', $roots))) as $root) {
        if ($parent !== false && ($parent === $root || str_starts_with($parent . '/', $root . '/'))) {
            $inside = true;
        }
    }
    if (!$inside) {
        throw new Rpos_demo_refusal('--build: the folder must be inside ' . ($dev ?: $repo . '/dev/tenants') . ' or ' . implode(', ', $roots));
    }
    $path = $parent . '/' . basename($dir);
    if (is_file($path . '/pos.sqlite')) {
        throw new Rpos_demo_refusal("--build: $path/pos.sqlite is there already; a demo is built only into a new folder");
    }

    return $path;
}

/** The shop file a catch-up may write: the demo shop on the host, or a copy inside dev/tenants, seeded by this tool */
function rpos_demo_target(array $o, string $home, string $repo): array
{
    $shop = $o['shop'] ?? null;
    $file = $o['file'] ?? null;
    if (($shop === null) === ($file === null)) {
        throw new Rpos_demo_refusal('give --shop demo, or --file with a copy in dev/tenants (one of them)');
    }
    if ($shop !== null) {
        if ($shop !== 'demo') {
            throw new Rpos_demo_refusal("only the demo shop is seeded (owner, 2026-10-25), not '" . (is_string($shop) ? $shop : '') . "'");
        }
        $path = rtrim($home, '/') . '/tenants/demo/pos.sqlite';
        if (!is_file($path)) {
            throw new Rpos_demo_refusal("no demo shop at $path");
        }

        return ['file' => $path, 'dir' => dirname($path), 'slug' => 'demo'];
    }
    $real = is_string($file) ? realpath($file) : false;
    $roots = array_filter([realpath(rtrim($repo, '/') . '/dev/tenants'), realpath('/srv/build')]);
    foreach ($roots as $root) {
        if ($real !== false && str_starts_with($real, $root . '/') && basename($real) === 'pos.sqlite' && dirname($real) !== $root) {
            return ['file' => $real, 'dir' => dirname($real), 'slug' => basename(dirname($real))];
        }
    }
    throw new Rpos_demo_refusal('--file must be a pos.sqlite in a folder inside dev/tenants or /srv/build (a copy, never a live shop)');
}

/** The shop file is a demo this tool made (its marker), never a client shop */
function rpos_demo_is_seeded(object $db): bool
{
    return $db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_DEMO_MARKER]) !== null;
}

function rpos_demo_connect(string $file, bool $fast): object
{
    $db = Db::connect('seed_demo_' . md5($file), ['driver' => 'sqlite', 'path' => $file]);
    if ($fast) {
        // a new file being built: nobody else has it open; it is checked whole at the end
        $db->pdo()->exec('PRAGMA synchronous = OFF');
    }

    return $db;
}

/** The app's session and language, as a request has them */
function rpos_demo_boot(object $db): void
{
    $_SESSION ??= [];
    \Radiance\AppConfig::load($db);
    $config = rpos_seed_config($db);
    date_default_timezone_set('Asia/Manila');
    \Radiance\Lang::use((string) ($config['language_code'] ?? 'en-US') ?: 'en-US');
    foreach (['common', 'sales', 'rpos_sales', 'items', 'receivings', 'customers', 'suppliers', 'employees', 'cashups', 'reports', 'rpos_bir', 'giftcards', 'expenses',
        'item_kits', 'rpos_notices', 'rpos_chat', 'rpos_orders', 'rpos_papers'] as $file) {
        try {
            \Radiance\Lang::load($file);
        } catch (Throwable $e) {
            // a language file this version does not have
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------------
// The shop as it was set up on its first morning
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A new shop file in $dir (tools/new-shop.php's own steps), then the demo's setup: settings, the second branch, the
 * BIR machines, the people and their permissions, suppliers, items, kits, customers, rewards, expense categories, gift
 * cards' numbering, the special discounts' coverage
 */
function rpos_demo_build(string $dir, string $repo, string $start): array
{
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("cannot make $dir");
    }
    $partial = $dir . '/pos.sqlite.partial';
    if (is_file($partial)) {
        throw new Rpos_demo_refusal("$partial is there: a build stopped halfway; move it aside first");
    }
    rpos_new_shop_build($partial, [
        'company' => 'Radiance Demo Pharmacy', 'address' => "2 Lacson St., Bacolod City\nNegros Occidental 6100", 'phone' => '(034) 700 1234',
        'email' => 'demo@example.com', 'location' => RPOS_DEMO_BRANCHES[1]['name'], 'admin_username' => 'admin',
        // nobody knows it: --install puts the demo's own sign-in in its place
        'admin_password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    ], $repo);
    rename($partial, $dir . '/pos.sqlite');
    $db = rpos_demo_connect($dir . '/pos.sqlite', true);
    // the demo in English (owner, 2026-10-31, #186: "pls yung demo default mo sa english"); a visitor can still switch
    // to Taglish in their profile; the shops themselves start in Taglish (new-shop.php, C-099)
    \RposConfig\Store::save_config($db, [RPOS_DEMO_MARKER => 'building ' . date('Y-m-d H:i:s'), RPOS_DEMO_SEEDED_TO => $start . ' 00:00:00',
        'language_code' => 'en-US', 'language' => 'english']);
    rpos_demo_boot($db);
    $at = $start . ' 06:00:00';
    $clock = new Rpos_demo_clock($db);
    $clock->at($at, fn () => $db->transaction(fn () => rpos_demo_setup($db, $at)));
    \Radiance\AppConfig::load($db);

    return ['db' => $db, 'file' => $dir . '/pos.sqlite'];
}

/** The setup, the morning of the first day ($at), as the owner would have done it in Settings and the lists */
function rpos_demo_setup(object $db, string $at): void
{
    $owner = 2;
    $_SESSION['rpos_person_id'] = $owner;
    // the owner: the shop's admin (person 2), the signatory of its BIR papers
    $db->update('people', ['first_name' => 'Juana', 'last_name' => 'Dela Cruz', 'email' => 'owner@example.com', 'gender' => 0], 'person_id = :id', ['id' => $owner]);

    // the BIR registration, every number SAMPLE (tools/seed-bir-demo.php), the second branch, the shop's settings
    $taxes = rpos_seed_taxes($db);
    $exempt = (new Vat_exempt_store($db, rpos_seed_config($db), $owner))->category();
    rpos_seed_settings($db, substr($at, 0, 10), $taxes);
    \RposConfig\Store::save_locations($db, [['id' => 1, 'name' => RPOS_DEMO_BRANCHES[1]['name']], ['id' => null, 'name' => RPOS_DEMO_BRANCHES[2]['name']]]);
    \RposConfig\Store::save_config($db, [
        'company' => 'Radiance Demo Pharmacy', 'address' => "2 Lacson St., Bacolod City\nNegros Occidental 6100", 'phone' => '(034) 700 1234',
        'website' => '', 'email' => 'demo@example.com', 'timezone' => 'Asia/Manila', 'payment_options_order' => 'cashgcash', 'giftcard_number' => 'series',
        'work_order_enable' => '1', 'invoice_enable' => '1', 'receiving_calculate_average_price' => '0', 'lines_per_page' => '10',
        'rpos_cash_open_default' => '200000', Vat_exempt_store::SWITCH => '1', 'return_policy' => 'Items may be returned within 7 days with this receipt. Medicines cannot be returned once sold.',
        'quote_default_comments' => 'This quote is good for 15 days.', 'invoice_default_comments' => 'Thank you for your business!',
        'default_tax_category' => (string) $taxes['vat'],
    ]);
    \Radiance\AppConfig::load($db);
    $locations = rpos_demo_locations($db);
    $machines = new Bir_machines($db);
    foreach (RPOS_DEMO_BRANCHES as $n => $branch) {
        $machines->save(null, ['name' => $branch['machine'], 'location_id' => $locations[$n], 'min' => $branch['min'], 'serial_no' => $branch['serial'],
            'ptu_no' => sprintf('SAMPLE-PTU-FP0726%02d-074-0000%03d-00000', $n, $n), 'ptu_date' => '2026-07-20'], $at);
    }

    // the rewards (Settings > Rewards) and the people
    \RposConfig\Store::save_rewards($db, true, array_map(static fn (string $name, int $points): array => ['id' => null, 'name' => $name, 'points' => $points],
        array_keys(RPOS_DEMO_PACKAGES), array_values(RPOS_DEMO_PACKAGES)));
    foreach (RPOS_DEMO_PEOPLE as $key => $person) {
        rpos_demo_employee($db, $key, $person, $locations);
    }

    // suppliers, items (and the VAT-exempt category the owner's later review uses), kits, customers, expense categories
    foreach (RPOS_DEMO_SUPPLIERS as $key => $supplier) {
        rpos_demo_supplier($db, $key, $supplier);
    }
    $store = new Item_store($db, rpos_demo_person($db, 'mark'));
    foreach (RPOS_DEMO_ITEMS as $key => $item) {
        rpos_demo_item($db, $store, $key, $item, $taxes['vat'], $exempt, $locations);
    }
    foreach (RPOS_DEMO_KITS as $key => $kit) {
        rpos_demo_kit($db, $key, $kit);
    }
    foreach (RPOS_DEMO_CUSTOMERS as $n => $customer) {
        rpos_demo_customer($db, $n, $customer, $owner, $at);
    }
    $categories = new Expense_category_store($db);
    foreach (RPOS_DEMO_EXPENSE_CATEGORIES as [$name, $description]) {
        $parsed = Expense_category_store::parse(['category_name' => $name, 'category_description' => $description], static fn (): bool => false);
        if (($parsed['errors'] ?? []) !== []) {
            throw new RuntimeException("expense category $name refused: " . json_encode($parsed['errors']));
        }
        $categories->save(null, $parsed['category'] ?? $parsed);
    }
    // rent, bills and salaries set up once as recurring expenses (#167): each reminds on its days, for its branch or
    // the whole shop (#211)
    $schedules = new Expense_schedules($db);
    $locations = rpos_demo_locations($db);
    foreach (RPOS_DEMO_RECURRING as $key => [$category, $what, $amount, $payment, $days, $branch]) {
        $schedules->save(null, ['expense_category_id' => rpos_demo_expense_category($db, $category), 'description' => $what, 'amount' => $amount * 100, 'payment_type' => $payment,
            'days' => $days, 'starts' => substr($at, 0, 10), 'location_id' => in_array($key, RPOS_DEMO_SHOP_WIDE, true) ? null : $locations[$branch]], $owner, $at);
    }

    // which special discounts each category's items get (Items > Special discounts, #99), then "These are right" (#158)
    $coverage = new Item_coverage($db, $owner);
    $all = ['SC' => true, 'PWD' => true, 'NAAC' => true, 'SP' => true];
    $none = ['SC' => false, 'PWD' => false, 'NAAC' => false, 'SP' => false];
    foreach (['MEDICINE' => $all, 'MAINTENANCE' => $all, 'VITAMINS' => ['SP' => false] + $all, 'MEDICAL SUPPLIES' => ['SP' => false] + $all,
        'BABY CARE' => ['SP' => true] + $none, 'PERSONAL CARE' => $none, 'BEVERAGES' => $none, 'SNACKS' => $none, 'HOUSEHOLD' => $none] as $category => $marks) {
        $coverage->save_category($category, $marks, $at);
    }
    // adult diapers are an essential medical supply for seniors and PWDs (RA 9994, RA 10754)
    $coverage->save_items([rpos_demo_item_id($db, 'adultdiap')], ['SC' => true, 'PWD' => true, 'NAAC' => false, 'SP' => false], $at);
    \RposConfig\Store::save_config($db, [Home_checklist::COVER_REVIEWED => '1']);
    // the time clock on (#210, Settings > Time clock): the demo shows it; every other shop starts with it off
    \Radiance\TimeClock::turn($db, true, $owner);
    // GCash tracked (#212, Settings > E-wallets): on, with the Lacson GCash wallet; every other shop starts off
    rpos_demo_wallet_setup($db, $owner, $at);
}

/**
 * The demo's e-wallets on (#212): the switch turned on by the owner and the Lacson GCash wallet set up as Settings >
 * E-wallets does it (GCash's suggested fees, the branch's GCash sales, the balance its app shows); once
 */
function rpos_demo_wallet_setup(object $db, int $owner, string $at): void
{
    \Radiance\Wallets::turn($db, true, $owner);
    $store = new Wallet_store($db);
    if ($store->wallets() !== []) {
        return;
    }
    $store->save_wallet(null, ['name' => RPOS_DEMO_WALLET['name'], 'provider' => 'gcash', 'payment_type' => 'GCash', 'takes_sales' => 1,
        'location_id' => rpos_demo_locations($db)[RPOS_DEMO_WALLET['branch']], 'number_last4' => RPOS_DEMO_WALLET['last4'], 'partner_outlet' => 0,
        'services' => Wallet_store::default_services(), 'fee_editable' => 1, 'service_slip' => 1], RPOS_DEMO_WALLET['start'], $owner, $at);
}

/**
 * The demo's e-wallets on (#212): a demo file from before (no value: off, as every shop starts) is turned on, with its
 * wallet, by the owner at the moment it was lived to, before it lives on; once (true: turned on)
 */
function rpos_demo_ewallets_on(object $db): bool
{
    if (\Radiance\Wallets::on($db)) {
        return false;
    }
    $at = (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_DEMO_SEEDED_TO]) ?? date('Y-m-d H:i:s'));
    (new Rpos_demo_clock($db))->at($at, static fn () => $db->transaction(static fn () => rpos_demo_wallet_setup($db, rpos_demo_person($db, 'owner'), $at)));

    return true;
}

/** The demo's wallet at a branch while e-wallets are on (#212), or null */
function rpos_demo_wallet(object $db, int $location): ?array
{
    if (!\Radiance\Wallets::on($db)) {
        return null;
    }

    return (new Wallet_store($db))->wallets($location)[0] ?? null;
}

/**
 * The demo's time clock on (#210): a demo file from before the switch (no value: off, as every shop starts) is turned
 * on by the owner at the moment it was lived to, before it lives on, so its punches keep coming; once (true: turned on)
 */
function rpos_demo_clock_on(object $db): bool
{
    if (\Radiance\TimeClock::on($db)) {
        return false;
    }
    $at = (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_DEMO_SEEDED_TO]) ?? date('Y-m-d H:i:s'));

    return (bool) (new Rpos_demo_clock($db))->at($at, static fn (): bool => \Radiance\TimeClock::turn($db, true, rpos_demo_person($db, 'owner')));
}

/**
 * The demo's expenses with their branches (#211): a demo file lived before expenses had one (the seeded copy a --reset
 * lives on, a --catch-up's file) is given, once, the branch this tool records them with now, before it lives on: a
 * recurring expense its RPOS_DEMO_RECURRING branch (RPOS_DEMO_SHOP_WIDE stay the whole shop's), an expense recorded from
 * one its schedule's, any other the branch its description names ("(Lacson)"). Only the demo's own rows this tool
 * wrote, only where the branch is still empty; what it cannot tell stays shop-wide. Returns how many were given one.
 */
function rpos_demo_expense_branches(object $db): int
{
    if ((string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_DEMO_EXPENSE_BRANCHES]) ?? '') !== ''
        || !in_array('location_id', array_column($db->select('PRAGMA table_info(' . Db::table('expenses') . ')'), 'name'), true)) {
        return 0;
    }
    $locations = rpos_demo_locations($db);
    $done = 0;
    $db->transaction(function (object $db) use ($locations, &$done): void {
        $by_schedule = [];
        foreach (RPOS_DEMO_RECURRING as $key => [, $what, , , , $branch]) {
            $location = in_array($key, RPOS_DEMO_SHOP_WIDE, true) ? null : $locations[$branch];
            $by_schedule[$what] = $location;
            if ($location !== null) {
                $done += $db->exec('UPDATE {rpos_expense_schedules} SET location_id = :l WHERE description = :d AND location_id IS NULL', ['l' => $location, 'd' => $what]);
            }
        }
        foreach ($db->select('SELECT expense_id, description FROM {expenses} WHERE location_id IS NULL') as $row) {
            $text = (string) $row['description'];
            $location = null;
            foreach (RPOS_DEMO_BRANCHES as $n => $branch) {
                if (str_ends_with($text, ' (' . $branch['name'] . ')')) {
                    $location = $locations[$n];
                }
            }
            foreach ($by_schedule as $what => $at) {
                if (str_starts_with($text, $what . ' · ')) {
                    $location = $at;
                }
            }
            if ($location !== null) {
                $done += $db->exec('UPDATE {expenses} SET location_id = :l WHERE expense_id = :id', ['l' => $location, 'id' => (int) $row['expense_id']]);
            }
        }
        // the tool's own mark, as RPOS_DEMO_SEEDED_TO (not a setting: nothing in the activity log)
        $db->exec('INSERT INTO {app_config} (`key`, `value`) VALUES (:k, :v) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`', ['k' => RPOS_DEMO_EXPENSE_BRANCHES, 'v' => date('Y-m-d H:i:s')]);
    });

    return $done;
}

/** location number (1, 2) => location_id */
function rpos_demo_locations(object $db): array
{
    $out = [];
    foreach (RPOS_DEMO_BRANCHES as $n => $branch) {
        $out[$n] = (int) $db->value('SELECT location_id FROM {stock_locations} WHERE location_name = :n AND deleted = 0', ['n' => $branch['name']]);
    }

    return $out;
}

/** A person of RPOS_DEMO_PEOPLE ('owner' = person 2) */
function rpos_demo_person(object $db, string $key): int
{
    static $cache = [];
    if ($key === 'owner') {
        return 2;
    }

    return $cache[spl_object_id($db) . $key] ??= (int) $db->value('SELECT person_id FROM {employees} WHERE username = :u', ['u' => $key]);
}

/**
 * An employee as Employees saves one, a password nobody knows, the grants of their role at their branches: a cashier
 * sells, takes customers, counts the drawer; inventory receives, orders, keeps items and suppliers; a manager holds
 * everything the owner does except the people
 */
function rpos_demo_employee(object $db, string $key, array $person, array $locations): int
{
    [$first, $last, $role, $branches, $gender, $mail] = $person;
    $permissions = $db->select('SELECT permission_id, module_id, location_id FROM {permissions}');
    $menu = [];
    foreach ($db->select('SELECT permission_id, menu_group FROM {grants} WHERE person_id = 2') as $row) {
        $menu[(string) $row['permission_id']] = (string) $row['menu_group'];
    }
    $modules = match ($role) {
        'cashier' => ['home', 'sales', 'customers', 'cashups', 'giftcards', \Radiance\Wallets::PERMISSION],
        'inventory' => ['home', 'items', 'item_kits', 'receivings', 'suppliers', 'reports', 'reports_inventory', 'reports_receivings', 'reports_items', 'reports_suppliers', 'receivings_change_price', 'office', 'notices'],
        default => null,
    };
    $mine = array_map(static fn (int $n): int => $locations[$n], $branches);
    $grants = [];
    foreach ($permissions as $p) {
        $id = (string) $p['permission_id'];
        if (!isset($menu[$id])) {
            continue; // the owner does not hold it either
        }
        $at_location = $p['location_id'] !== null;
        if ($at_location && !in_array((int) $p['location_id'], $mine, true)) {
            continue;
        }
        $ok = $modules === null
            ? !in_array((string) $p['module_id'], ['employees'], true)
            : ($at_location ? in_array((string) $p['module_id'], $modules, true) : in_array($id, $modules, true));
        if ($ok) {
            $grants[$id] = $menu[$id];
        }
    }
    $found = $db->value('SELECT person_id FROM {employees} WHERE username = :u', ['u' => $key]);
    if ($found !== null) {
        return (int) $found;
    }
    $parsed = People_rules::parse(['first_name' => $first, 'last_name' => $last, 'gender' => $gender === 'M' ? '1' : '0', 'email' => $mail . '@example.com',
        'phone_number' => '0917 555 ' . sprintf('%04d', crc32($key) % 10000), 'city' => 'Bacolod City', 'comments' => ''], true);

    return (new Employee_store($db))->save(null, $parsed['person'], ['username' => $key, 'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
        'hash_version' => 2, 'language_code' => '', 'language' => ''], $grants);
}

function rpos_demo_supplier(object $db, string $key, array $s): int
{
    [$company, $first, $last, $vat, $payee, $atc, , $address] = $s;
    $account = 'SUP-' . strtoupper($key);
    $found = $db->value('SELECT person_id FROM {suppliers} WHERE account_number = :a', ['a' => $account]);
    if ($found !== null) {
        return (int) $found;
    }
    $tin = sprintf('000-000-%03d-00000', 100 + array_search($key, array_keys(RPOS_DEMO_SUPPLIERS), true));
    [$street, $city] = array_map('trim', explode(',', $address, 2)) + [1 => 'Bacolod City'];
    $parsed = Supplier_rules::parse([
        'company_name' => $company, 'agency_name' => '', 'category' => '0', 'first_name' => $first, 'last_name' => $last, 'account_number' => $account, 'tax_id' => $tin,
        'email' => 'orders.' . $key . '@example.com', 'phone_number' => '(034) 433 ' . sprintf('%04d', crc32($company) % 10000),
        'address_1' => $street, 'city' => $city, 'zip' => str_contains($city, 'Iloilo') ? '5000' : '6100', 'comments' => 'Delivers every ' . ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$s[6]],
        'bir_payee_type' => $payee, 'bir_vat_status' => $vat, 'bir_atc' => $atc, 'bir_registered_name' => $payee === 'C' ? $company : '',
        'bir_registered_address' => $address, 'bir_zip' => str_contains($city, 'Iloilo') ? '5000' : '6100',
    ], static fn (): bool => false);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException("supplier $key refused: " . json_encode($parsed['errors']));
    }

    return (new Supplier_store($db))->save(null, $parsed['person'], $parsed['supplier'], $parsed['bir']);
}

function rpos_demo_supplier_id(object $db, string $key): int
{
    static $cache = [];

    return $cache[spl_object_id($db) . $key] ??= (int) $db->value('SELECT person_id FROM {suppliers} WHERE account_number = :a', ['a' => 'SUP-' . strtoupper($key)]);
}

/** EAN-13 with the Philippines' 480 prefix and its check digit, from the item's place in the catalogue */
function rpos_demo_barcode(int $n): string
{
    $code = '48000' . sprintf('%07d', 4210000 + $n * 37);
    $sum = 0;
    foreach (str_split($code) as $i => $digit) {
        $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
    }

    return $code . (string) ((10 - $sum % 10) % 10);
}

function rpos_demo_item_id(object $db, string $key): int
{
    static $cache = [];
    $n = array_search($key, array_keys(RPOS_DEMO_ITEMS), true);

    return $cache[spl_object_id($db) . $key] ??= (int) $db->value('SELECT item_id FROM {items} WHERE item_number = :n', ['n' => rpos_demo_barcode((int) $n + 1)]);
}

/** The item form's post for a catalogue item ($price/$cost override: a later price) */
function rpos_demo_item_post(string $key, array $item, int $tax_category, ?string $price = null, ?string $cost = null): array
{
    [$name, $category, $unit_price, $cost_price, $supplier] = $item;
    $n = array_search($key, array_keys(RPOS_DEMO_ITEMS), true) + 1;

    return [
        'name' => $name, 'category' => $category, 'item_number' => rpos_demo_barcode($n), 'cost_price' => $cost ?? $cost_price, 'unit_price' => $price ?? $unit_price,
        'receiving_quantity' => '1', 'reorder_level' => (string) rpos_demo_reorder_level($key), 'supplier_id' => '', 'tax_category_id' => (string) $tax_category,
        // allow_alt_description and is_serialized are checkboxes: left out = unticked (the form takes any value sent,
        // "0" too, as ticked: every item came out serialized, no +/- at the register, #176)
        'description' => '',
    ];
}

/**
 * The reorder level (Items > Reorder level, one for both branches): about four days of what the smaller branch sells,
 * at least 2, so Low stock lists what really runs low between two deliveries
 */
function rpos_demo_reorder_level(string $key): int
{
    $item = RPOS_DEMO_ITEMS[$key];
    $share = $item[5] / array_sum(array_map(static fn (array $i): int => $i[5], RPOS_DEMO_ITEMS));
    $daily = RPOS_DEMO_SALES_A_DAY * RPOS_DEMO_BRANCHES[2]['busy'] * 1.6 * $share * ($item[6][0] + $item[6][1]) / 2;

    return max(2, rpos_demo_round_up(4 * $daily, $key));
}

/** The parse context of the item form */
function rpos_demo_item_ctx(object $db, Item_store $store, ?array $existing, array $locations): array
{
    $names = [];
    foreach ($db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0') as $row) {
        $names[(int) $row['location_id']] = (string) $row['location_name'];
    }

    return ['existing' => $existing, 'locations' => $names, 'current_quantities' => [], 'destination_tax' => true,
        'tax_category_ids' => array_map('intval', array_column($db->select('SELECT tax_category_id FROM {tax_categories} WHERE deleted = 0'), 'tax_category_id')),
        'supplier_ids' => array_map('intval', array_column($db->select('SELECT person_id FROM {suppliers}'), 'person_id')),
        'item_types' => [Item_rules::ITEM, Item_rules::ITEM_TEMP], 'default_pack_name' => 'Each', 'multi_pack' => false, 'include_hsn' => false,
        'barcode_taken' => static fn (string $number): bool => $store->barcode_taken($number, $existing !== null ? (int) $existing['item_id'] : null)];
}

function rpos_demo_item(object $db, Item_store $store, string $key, array $item, int $vat, int $exempt, array $locations): int
{
    $post = rpos_demo_item_post($key, $item, $item[7] === 'exempt' ? $exempt : $vat);
    $post['supplier_id'] = (string) rpos_demo_supplier_id($db, $item[4]);
    $found = $db->value('SELECT item_id FROM {items} WHERE item_number = :n', ['n' => $post['item_number']]);
    if ($found !== null) {
        return (int) $found;
    }
    $ctx = rpos_demo_item_ctx($db, $store, null, $locations);
    $parsed = Item_rules::parse_item($post, $ctx);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException("item $key refused: " . json_encode($parsed['errors']));
    }

    return $store->save(null, $parsed, $ctx['locations'], null, ['destination_tax' => true, 'comment' => 'New item', 'picture' => null, 'remove_picture' => false]);
}

function rpos_demo_kit(object $db, string $key, array $kit): int
{
    [$name, $discount, $parts] = $kit;
    $found = $db->value('SELECT item_kit_id FROM {item_kits} WHERE name = :n', ['n' => $name]);
    if ($found !== null) {
        return (int) $found;
    }
    $post = ['name' => $name, 'item_kit_number' => 'KIT-' . strtoupper($key), 'kit_item_id' => '', 'kit_discount_type' => '0', 'kit_discount' => (string) $discount,
        'price_option' => '0', 'print_option' => '0', 'description' => '', 'item_kit_qty' => [], 'item_kit_seq' => []];
    $seq = 0;
    foreach ($parts as $item => $quantity) {
        $id = rpos_demo_item_id($db, $item);
        $post['item_kit_qty'][$id] = (string) $quantity;
        $post['item_kit_seq'][$id] = (string) $seq++;
    }
    $parsed = Item_kit_rules::parse($post, ['existing' => null, 'existing_items' => [], 'item' => static fn (int $id): ?array => $db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id]),
        'number_taken' => static fn (): bool => false, 'allow_duplicates' => false]);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException("kit $key refused: " . json_encode($parsed['errors']));
    }

    return (new Item_kit_store($db))->save(null, $parsed['kit'], $parsed['items']);
}

/** The customer's account number: their place in RPOS_DEMO_CUSTOMERS */
function rpos_demo_account(int $n): string
{
    return sprintf('C-%04d', 1001 + $n);
}

/** The special buyer's ID as the cashier types it (SC: the OSCA ID; PWD: the PWD ID; ...) */
function rpos_demo_buyer(int $n, array $customer): array
{
    $prefix = ['SC' => 'OSCA-BCD-', 'PWD' => 'PWD-0645-', 'NAAC' => 'PSC-NAAC-', 'SP' => 'SPIC-BCD-'][$customer[2]] ?? '';
    $buyer = ['id_number' => $prefix . sprintf('%05d', 20311 + $n * 173), 'tin' => '', 'name' => $customer[0] . ' ' . $customer[1]];
    if ($customer[2] === 'SP') {
        $buyer += ['child_name' => ['Mika', 'Andrei', 'Sofia'][$n % 3] . ' ' . $customer[1], 'child_birth_date' => sprintf('2024-%02d-%02d', 1 + $n % 12, 3 + $n % 25)];
    }

    return $buyer;
}

function rpos_demo_customer(object $db, int $n, array $c, int $owner, string $at): int
{
    $account = rpos_demo_account($n);
    $found = $db->value('SELECT person_id FROM {customers} WHERE account_number = :a', ['a' => $account]);
    if ($found !== null) {
        return (int) $found;
    }
    [$first, $last, $kind, $city] = $c;
    $company = $c[4] ?? '';
    $code = in_array($kind, ['SC', 'PWD', 'NAAC', 'SP'], true) ? $kind : '';
    $packages = [];
    foreach ($db->select('SELECT package_id, package_name FROM {customers_packages} WHERE deleted = 0') as $row) {
        $packages[(string) $row['package_name']] = (int) $row['package_id'];
    }
    $mail = $n % 5 === 4 || $company !== '' ? '' : strtolower(preg_replace('/[^a-z]+/i', '', $first) . '.' . preg_replace('/[^a-z]+/i', '', $last)) . '@example.com';
    if ($company !== '') {
        $mail = 'accounts.' . strtolower(substr(preg_replace('/[^a-z]+/i', '', $company), 0, 12)) . '@example.com';
    }
    $parsed = Customer_rules::parse([
        'first_name' => $first, 'last_name' => $last, 'consent' => '1', 'gender' => '', 'email' => $mail, 'phone_number' => '0917 ' . sprintf('%03d %04d', 200 + $n, (crc32($last) % 9000) + 1000),
        'discount_code' => $code, 'discount' => isset(\Radiance\Pos\DiscountBuyer::PERCENT[$code]) ? (string) (\Radiance\Pos\DiscountBuyer::PERCENT[$code] / 100) : '0',
        'discount_type' => '0', 'tax_id' => $company !== '' ? sprintf('000-000-%03d-00000', 200 + $n) : '', 'company_name' => $company, 'account_number' => $account,
        'taxable' => '1', 'address_1' => $company !== '' ? sprintf('%d Lacson St.', 10 + $n) : '', 'city' => $city, 'comments' => '',
        'package_id' => isset(RPOS_DEMO_SUKI[$n]) ? (string) ($packages[RPOS_DEMO_SUKI[$n]] ?? '') : '',
    ], ['existing' => null, 'person_id' => $owner, 'now' => $at, 'rewards' => true, 'package_ids' => array_values($packages), 'destination_tax' => true, 'tax_codes' => [],
        'email_taken' => static fn (): bool => false, 'account_taken' => static fn (): bool => false]);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException("customer $account refused: " . json_encode($parsed['errors']));
    }

    return (new Customer_store($db))->save(null, $parsed['person'], $parsed['customer']);
}

function rpos_demo_customer_id(object $db, int $n): int
{
    static $cache = [];

    return $cache[spl_object_id($db) . $n] ??= (int) $db->value('SELECT person_id FROM {customers} WHERE account_number = :a', ['a' => rpos_demo_account($n)]);
}

// ---------------------------------------------------------------------------------------------------------------------
// Living the days
// ---------------------------------------------------------------------------------------------------------------------

/** A branch's hours on $day: [open, close] as HH:MM, or null when closed */
function rpos_demo_hours(string $day, int $branch): ?array
{
    if (array_key_exists($day, RPOS_DEMO_HOLIDAYS)) {
        return RPOS_DEMO_HOLIDAYS[$day];
    }
    $b = RPOS_DEMO_BRANCHES[$branch];
    if ((int) date('N', strtotime($day)) === 7) {
        // Sundays: an hour later, two hours earlier
        return [sprintf('%02d:00', (int) substr($b['open'], 0, 2) + 1), sprintf('%02d:00', (int) substr($b['close'], 0, 2) - 2)];
    }

    return [$b['open'], $b['close']];
}

/** Who opens Shift 1 and Shift 2 at $branch on $day: Joy relieves the regular on their day off, Rose relieves Joy */
function rpos_demo_cashiers(string $day, int $branch): array
{
    $weekday = (int) date('N', strtotime($day));
    $out = [];
    foreach (RPOS_DEMO_SHIFTS[$branch] as $key) {
        $out[] = RPOS_DEMO_DAY_OFF[$key] === $weekday ? 'joy' : $key;
    }
    // Joy cannot be at both branches: Lacson keeps her, Mandalagan gets Rose
    if ($branch === 2 && in_array('joy', $out, true)) {
        foreach (RPOS_DEMO_SHIFTS[1] as $key) {
            if (RPOS_DEMO_DAY_OFF[$key] === $weekday) {
                $out = array_map(static fn (string $k): string => $k === 'joy' ? 'rose' : $k, $out);
            }
        }
    }

    return $out;
}

/**
 * The events of a day, in time order: [time, kind, branch, details]. Only times and kinds are decided here (from the
 * day's dice); what each one writes is decided when it is lived, from the shop as it is then
 */
function rpos_demo_plan(string $day): array
{
    $events = [];
    $d = rpos_demo_day_index($day);
    $weekday = (int) date('N', strtotime($day));
    $dom = (int) date('j', strtotime($day));
    $last_dom = (int) date('t', strtotime($day));
    foreach (RPOS_DEMO_BRANCHES as $b => $branch) {
        $hours = rpos_demo_hours($day, $b);
        if ($hours === null) {
            continue;
        }
        $dice = rpos_demo_dice("plan|$day|$b");
        [$c1, $c2] = rpos_demo_cashiers($day, $b);
        $open = rpos_demo_minutes($hours[0]);
        $close = rpos_demo_minutes($hours[1]);
        $mid = intdiv($open + $close, 2) - (intdiv($open + $close, 2) % 30);
        $events[] = [rpos_demo_time($day, $open - 10, 5), 'open_shift', $b, ['cashier' => $c1, 'shift' => 1]];
        $events[] = [rpos_demo_time($day, $mid, 0), 'close_shift', $b, ['cashier' => $c1, 'shift' => 1]];
        $events[] = [rpos_demo_time($day, $mid + 5, 0), 'open_shift', $b, ['cashier' => $c2, 'shift' => 2]];
        $events[] = [rpos_demo_time($day, $close + 5, 0), 'close_shift', $b, ['cashier' => $c2, 'shift' => 2]];
        $events[] = [rpos_demo_time($day, $close + 15, 0), 'z', $b, ['cashier' => $c2]];
        // the time clock (#173): the shift's two time in and out (only who has a linked phone does: rpos_demo_punch)
        $events[] = [rpos_demo_time($day, $open - 18 + $dice->roll(9), 10), 'punch', $b, ['who' => $c1, 'kind' => 'in']];
        $events[] = [rpos_demo_time($day, $mid + 2 + $dice->roll(6), 20), 'punch', $b, ['who' => $c1, 'kind' => 'out']];
        $events[] = [rpos_demo_time($day, $mid - 6 + $dice->roll(4), 30), 'punch', $b, ['who' => $c2, 'kind' => 'in']];
        $events[] = [rpos_demo_time($day, $close + 18 + $dice->roll(8), 40), 'punch', $b, ['who' => $c2, 'kind' => 'out']];
        if ($b === 1 && $weekday !== 7) {
            // the manager and the inventory man, office hours at Lacson
            foreach (['rose' => [470, 1030], 'mark' => [475, 1025]] as $who => [$in, $out]) {
                if ($who === 'rose' && in_array('rose', array_merge(rpos_demo_cashiers($day, 1), rpos_demo_cashiers($day, 2)), true)) {
                    continue; // relieving a cashier that day: her shift's punches
                }
                $events[] = [rpos_demo_time($day, $in + $dice->roll(14), 50), 'punch', 1, ['who' => $who, 'kind' => 'in']];
                $events[] = [rpos_demo_time($day, $out + $dice->roll(20), 50), 'punch', 1, ['who' => $who, 'kind' => 'out']];
            }
        }

        // the sales: how many, spread over the hours as the shop's own day goes
        $factor = $branch['busy'] * ($weekday === 6 ? 1.25 : ($weekday === 7 ? 0.75 : 1.0)) * (in_array($dom, [15, 16, $last_dom, 1], true) ? 1.25 : 1.0)
            * (array_key_exists($day, RPOS_DEMO_HOLIDAYS) ? 0.6 : 1.0) * (0.85 + $dice->roll(31) / 100);
        $count = (int) round(RPOS_DEMO_SALES_A_DAY * $factor);
        $weights = [];
        for ($m = $open + 5; $m < $close - 3; $m++) {
            if ($m >= $mid - 3 && $m <= $mid + 8) {
                continue; // the drawer is being counted
            }
            $weights[$m] = (int) round(100 * (RPOS_DEMO_HOURS[intdiv($m, 60)] ?? 0.4));
        }
        $minutes = [];
        for ($i = 0; $i < $count; $i++) {
            $minutes[] = (int) rpos_demo_pick($dice, $weights);
        }
        sort($minutes);
        foreach ($minutes as $i => $m) {
            $cashier = $m < $mid ? $c1 : $c2;
            $at = rpos_demo_time($day, $m, $dice->roll(60));
            $events[] = [$at, 'sale', $b, ['cashier' => $cashier, 'n' => $i]];
            $roll = $dice->roll(1000);
            $voids = $cashier === 'dennis' ? 18 : 5;
            if ($roll < $voids && $m + 25 < $close) {
                $void = $m + 6 + $dice->roll(15);
                $events[] = [rpos_demo_time($day, $void, $dice->roll(60)), 'void', $b, ['cashier' => $cashier, 'sale_at' => $at]];
                if ($cashier === 'dennis' && $dice->roll(3) === 0) {
                    // rung again a few minutes later, cheaper (Investigation: voids rung again)
                    $events[] = [rpos_demo_time($day, $void + 3, $dice->roll(60)), 'rering', $b, ['cashier' => $cashier, 'sale_at' => $at]];
                }
            } elseif ($roll >= 990 && $m + 45 < $close) {
                $held = rpos_demo_time($day, $m, $dice->roll(60));
                $events[] = [$held, 'suspend', $b, ['cashier' => $cashier]];
                if ($roll < 998) {
                    $events[] = [rpos_demo_time($day, $m + 10 + $dice->roll(30), 30), 'resume', $b, ['cashier' => $cashier, 'suspended_at' => $held]];
                }
            }
        }
        // a return now and then: a sale of the days before, brought back
        if ($dice->roll(4) === 0 && $d > 3) {
            $events[] = [rpos_demo_time($day, $open + 60 + $dice->roll(max(1, $close - $open - 120)), 7), 'return', $b, ['cashier' => $dice->roll(2) === 0 ? $c1 : $c2, 'back' => 1 + $dice->roll(3)]];
        }

        // deliveries: each supplier on its weekday, half an hour after opening; their papers within the hour
        foreach (RPOS_DEMO_SUPPLIERS as $key => $s) {
            if ($s[6] === $weekday) {
                $t = $open + 30 + 10 * array_search($key, array_keys(RPOS_DEMO_SUPPLIERS), true);
                $events[] = [rpos_demo_time($day, $t, 0), 'receive', $b, ['supplier' => $key]];
            }
            // the order two days before the delivery; one that would fall on a Sunday is made on the Saturday before
            foreach ([2, 3] as $ahead) {
                $order_day = (new DateTimeImmutable($day))->modify('+' . $ahead . ' days');
                $on = (int) (new DateTimeImmutable($day))->modify('+' . ($ahead - 2) . ' days')->format('N');
                if ($weekday !== 7 && ($ahead === 2 || ($weekday === 6 && $on === 7)) && $s[6] === (int) $order_day->format('N')) {
                    $events[] = [rpos_demo_time($day, 15 * 60 + 10 * array_search($key, array_keys(RPOS_DEMO_SUPPLIERS), true), 0), 'order', $b, ['supplier' => $key, 'for' => $order_day->format('Y-m-d')]];
                }
            }
        }
        // cash-ins and cash-outs at the branch's GCash (#212; lived only while the demo's e-wallets are on)
        if ($b === RPOS_DEMO_WALLET['branch']) {
            $wallet_dice = rpos_demo_dice("ewallet|$day|$b");
            $services = 3 + $wallet_dice->roll(4);
            for ($i = 0; $i < $services; $i++) {
                $m = $open + 40 + $wallet_dice->roll(max(1, $close - $open - 80));
                if ($m >= $mid - 5 && $m <= $mid + 10) {
                    $m += 20; // the drawer is being counted
                }
                $cashier = $m < $mid ? $c1 : $c2;
                $kind = $wallet_dice->roll(10) < 7 ? 'cash_in' : 'cash_out';
                $amount = [300, 500, 500, 1000, 1000, 1000, 1500, 2000, 3000, 5000][$wallet_dice->roll(10)];
                $events[] = [rpos_demo_time($day, $m, 15 + $i), 'ewallet', $b, ['cashier' => $cashier, 'kind' => $kind, 'amount' => $amount,
                    'paid' => $kind === 'cash_out' && $wallet_dice->roll(5) === 0 ? 'cash' : 'wallet', 'n' => $i]];
                // now and then a wrong number, voided at once (with its fee's invoice)
                if ($i === 1 && $wallet_dice->roll(8) === 0 && $m + 15 < ($m < $mid ? $mid : $close)) {
                    $events[] = [rpos_demo_time($day, $m + 6, 40), 'ewallet_void', $b, ['cashier' => $cashier, 'n' => $i]];
                }
            }
            // the owner sends what is over ₱15,000 to the bank every Monday afternoon
            if ($weekday === 1) {
                $events[] = [rpos_demo_time($day, 16 * 60 + 30, 0), 'ewallet_move', $b, []];
            }
        }
        // the branch's expenses
        foreach (rpos_demo_expenses_of($day, $b) as $i => $expense) {
            $events[] = [rpos_demo_time($day, 10 * 60 + 5 * $i, 0), 'expense', $b, $expense];
        }
        // the month's count after closing, on its last day
        if ($dom === $last_dom) {
            $events[] = [rpos_demo_time($day, $close + 30, 0), 'count', $b, []];
        }
        // near-expiry stock back to the supplier, on the 27th
        if ($dom === 27) {
            $events[] = [rpos_demo_time($day, $open + 120, 0), 'return_supplier', $b, ['supplier' => $b === 1 ? 'vmd' : 'ngt']];
        }
    }
    // the recurring expenses recorded from their reminders, a few days after they were due (#167)
    $n = 0;
    foreach (RPOS_DEMO_RECURRING as $key => [, , , , $days, $branch, $lag]) {
        $due = (new DateTimeImmutable($day))->modify('-' . $lag . ' days')->format('Y-m-d');
        if ($due >= RPOS_DEMO_START && Expense_schedules::due_days($days, $due, $due) !== []) {
            $events[] = [rpos_demo_time($day, ($lag === 0 ? 17 * 60 : 10 * 60 + 20) + 2 * $n++, 0), 'due_record', $branch, ['key' => $key, 'due' => $due]];
        }
    }
    // stock moved from Lacson to Mandalagan every Thursday
    if ($weekday === 4 && rpos_demo_hours($day, 1) !== null) {
        $events[] = [rpos_demo_time($day, 11 * 60, 0), 'transfer', 1, []];
    }
    // the suppliers' statements of the month before, on the 2nd
    if ($dom === 2 && $d > 0) {
        $events[] = [rpos_demo_time($day, 10 * 60 + 30, 0), 'statements', 1, []];
    }
    // company buyers: an invoice on Wednesdays, a quote every other Tuesday, a withholding buyer on the 20th, a work order on the 8th
    if ($weekday === 3) {
        $events[] = [rpos_demo_time($day, 10 * 60 + 40, 0), 'invoice', 1, ['customer' => 59]];
    }
    if ($weekday === 2 && intdiv($d, 7) % 2 === 0) {
        $events[] = [rpos_demo_time($day, 14 * 60 + 50, 0), 'quote', 2, ['customer' => 58]];
    }
    if ($dom === 20) {
        $events[] = [rpos_demo_time($day, 11 * 60 + 20, 0), 'withholding', 1, ['customer' => 58]];
        $events[] = [rpos_demo_time($day, 15 * 60 + 20, 0), 'withholding', 1, ['customer' => 60]];
    }
    if ($dom === 8) {
        $events[] = [rpos_demo_time($day, 13 * 60 + 15, 0), 'work_order', 1, ['customer' => 60]];
    }
    // the story's days: announcements, chat, gift cards, price changes, the VAT-exempt review, the certification
    foreach (RPOS_DEMO_NOTICES as $i => $notice) {
        if ($notice[0] === $d) {
            $events[] = [rpos_demo_time($day, 7 * 60 + 30 + $i, 0), 'notice', 1, ['i' => $i]];
        }
    }
    foreach (RPOS_DEMO_CHAT as $i => $line) {
        if ($line[0] === $d) {
            $events[] = [$day . ' ' . $line[1] . ':' . sprintf('%02d', 10 + $i % 40), 'chat', 1, ['i' => $i]];
        }
    }
    foreach (rpos_demo_story() as [$day_n, $time, $kind, $details]) {
        if ($day_n === $d) {
            $events[] = [$day . ' ' . $time, $kind, $details['branch'] ?? 1, $details];
        }
    }
    usort($events, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    return $events;
}

/** The one-off days of the shop's story: [day after the start, time, kind, details] */
function rpos_demo_story(): array
{
    $story = [
        [0, '06:30:00', 'opening_stock', ['branch' => 1]],
        [0, '06:40:00', 'opening_stock', ['branch' => 2]],
        [9, '14:00:00', 'giftcards', ['cards' => [[25, 50000], [27, 100000], [31, 50000]]]],
        [31, '09:00:00', 'vat_exempt', []],
        [39, '10:00:00', 'split_receiving', ['supplier' => 'ins', 'branch' => 1]],
        [40, '14:00:00', 'giftcards', ['cards' => [[35, 100000], [41, 50000], [47, 100000], [null, 50000]]]],
        [52, '08:00:00', 'cost_mistake', ['item' => 'vitc', 'cost' => '450.00']],
        [55, '08:10:00', 'cost_fixed', ['item' => 'vitc', 'cost' => '4.50']],
        [63, '09:30:00', 'price_change', ['items' => ['vitc' => '9.00', 'vitczn' => '11.00', 'multi' => '10.00', 'kidvit' => '175.00']]],
        // Ascorbic Acid + Zinc lowered for the afternoon and put back that evening (Investigation: a price lowered and
        // raised again within a day, the lines sold at the low price)
        [80, '13:05:00', 'price_change', ['items' => ['vitczn' => '9.50']]],
        [80, '18:10:00', 'price_change', ['items' => ['vitczn' => '11.00']]],
        // a sale before the shop opens (Investigation: off-hours sales)
        [21, '06:55:00', 'early_sale', ['branch' => 1]],
        [46, '06:54:00', 'early_sale', ['branch' => 1]],
        [66, '06:56:00', 'early_sale', ['branch' => 1]],
        [20, '16:20:00', 'temporary_item', ['branch' => 1, 'cashier' => 'benjie', 'name' => 'Ice Bag (no barcode yet)', 'price' => '95.00']],
        [57, '19:40:00', 'temporary_item', ['branch' => 2, 'cashier' => 'dennis', 'name' => 'Assorted Reading Glasses', 'price' => '150.00']],
        [70, '14:00:00', 'giftcards', ['cards' => [[26, 50000], [28, 50000], [33, 100000], [null, 100000]]]],
        // phones linked by the owner (#172, modules/phones): the manager's, the inventory man's, a cashier's
        [64, '09:00:00', 'phone', ['who' => 'rose', 'model' => 'Samsung Galaxy A35', 'android' => '15']],
        [64, '09:10:00', 'phone', ['who' => 'mark', 'model' => 'Xiaomi Redmi Note 13', 'android' => '14']],
        [66, '08:20:00', 'phone', ['who' => 'ana', 'model' => 'realme C67', 'android' => '14']],
        // the time clock (#173): a PC at each branch's counter, each branch's spot set from the manager's phone there
        [64, '09:30:00', 'clock_setup', ['branch' => 1, 'pc' => 'Lacson Counter 1']],
        [64, '11:30:00', 'clock_setup', ['branch' => 2, 'pc' => 'Mandalagan Counter 1']],
        // tried from home (1.2 km off), and a photo of the QR from the day before: both refused, both on the timesheet
        [70, '06:40:00', 'clock_cheat', ['who' => 'mark', 'branch' => 1, 'how' => 'far']],
        [75, '06:45:00', 'clock_cheat', ['who' => 'ana', 'branch' => 1, 'how' => 'old_qr']],
        // Mark timed in twice, Ana forgot to time out: the owner's fixes the next morning
        [78, '09:00:00', 'clock_fix', ['who' => 'mark', 'void' => 'second_in', 'reason' => 'Timed in twice; the second one was a mistake']],
        [73, '08:30:00', 'clock_fix', ['who' => 'ana', 'add' => 'out', 'day' => 72, 'time' => '14:35', 'reason' => 'Forgot to time out (the phone was charging)']],
    ];
    // the certification: who watched what when, who took the exam (score) when
    foreach ([
        ['ana', 'cashier', 56, 68, [[69, '14:00:00', 10]]],
        ['carla', 'cashier', 58, 65, [[66, '15:30:00', 9]]],
        ['benjie', 'cashier', 60, 72, [[73, '15:00:00', 6], [74, '16:30:00', 8]]],
        ['joy', 'cashier', 66, 80, []],
        ['dennis', 'cashier', 70, 0, []],
        ['mark', 'inventory', 62, 75, [[76, '16:00:00', 9]]],
        ['rose', 'cashier', 60, 70, [[71, '11:00:00', 10]]],
        ['rose', 'manager', 72, 0, []],
    ] as [$who, $role, $from, $to, $exams]) {
        // one tutorial at a time, over the days from $from to $to (to 0: half of them so far, about one a day)
        $n = count(\Radiance\Certification::ROLES[$role]);
        $count = $to > 0 ? $n : intdiv($n, 2);
        $span = $to > 0 ? max(1, $to - $from) : $count;
        for ($i = 0; $i < $count; $i++) {
            $story[] = [$from + intdiv($i * $span, $count), sprintf('%02d:%02d:00', 12 + intdiv(17 * $i % 300, 60), 17 * $i % 60), 'watch', ['who' => $who, 'role' => $role, 'i' => $i]];
        }
        // still learning: the next one stopped partway, so the Tutorials page shows where to pick up (#224)
        if ($count < $n) {
            $story[] = [$from + $span, '13:20:00', 'watch_part', ['who' => $who, 'role' => $role, 'i' => $count, 'seconds' => 41.5]];
        }
        foreach ($exams as [$day_n, $time, $score]) {
            $story[] = [$day_n, $time, 'exam', ['who' => $who, 'role' => $role, 'score' => $score]];
        }
    }

    return $story;
}

/** The expenses a branch pays on $day: [category key, amount in pesos, tax included, payment, description, supplier key|null] */
function rpos_demo_expenses_of(string $day, int $b): array
{
    $dom = (int) date('j', strtotime($day));
    $last = (int) date('t', strtotime($day));
    $weekday = (int) date('N', strtotime($day));
    $dice = rpos_demo_dice("expense|$day|$b");
    // rent, bills and salaries are recurring expenses (RPOS_DEMO_RECURRING, recorded from their reminders); these are
    // the ones paid now and then: from the drawer by the cashier on shift ('cashier'), or by the manager
    $out = [];
    if ($weekday === 1) {
        $out[] = ['supplies', 450 + $dice->roll(900), true, 'Cash', ['Paper bags and receipt rolls', 'Cleaning supplies', 'Receipt rolls, tape, markers'][$dice->roll(3)], 'cashier'];
    }
    if ($weekday === 2 || $weekday === 5) {
        $out[] = ['transpo', 120 + $dice->roll(260), false, 'Cash', ['Tricycle to the supplier', 'Delivery to a customer', 'Errand to the bank'][$dice->roll(3)], 'cashier'];
    }
    if (in_array(rpos_demo_day_index($day), [18, 47, 74], true) && $b === (rpos_demo_day_index($day) % 2) + 1) {
        $out[] = ['repairs', 1500 + $dice->roll(2500), false, 'Cash', ['Aircon cleaning', 'Lights replaced', 'Door closer repaired'][$dice->roll(3)], 'rose'];
    }
    if (rpos_demo_day_index($day) === 3 && $b === 1) {
        $out[] = ['permits', 3500, false, 'Cash', 'FDA License to Operate, renewal fee', 'rose'];
    }

    return $out;
}

/**
 * Live the shop from the moment it was lived up to until $until: each event in its own transaction, the moment it
 * was lived written with it (a stop halfway loses nothing and does nothing twice)
 * @return array<string, int>
 */
function rpos_demo_live(object $db, string $until, ?callable $progress = null): array
{
    $from = (string) ($db->value('SELECT `value` FROM {app_config} WHERE `key` = :k', ['k' => RPOS_DEMO_SEEDED_TO]) ?? RPOS_DEMO_START . ' 00:00:00');
    $clock = new Rpos_demo_clock($db);
    $made = [];
    $day = substr($from, 0, 10);
    while ($day <= substr($until, 0, 10)) {
        foreach (rpos_demo_plan($day) as [$at, $kind, $branch, $details]) {
            if ($at <= $from) {
                continue;
            }
            if ($at > $until) {
                break 2;
            }
            $db->transaction(function (object $db) use ($clock, $at, $kind, $branch, $details, &$made): void {
                $clock->at($at, function () use ($db, $at, $kind, $branch, $details, &$made): void {
                    $done = rpos_demo_event($db, $at, $kind, $branch, $details);
                    $made[$kind] = ($made[$kind] ?? 0) + $done;
                });
                $db->exec('INSERT INTO {app_config} (`key`, `value`) VALUES (:k, :v) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`', ['k' => RPOS_DEMO_SEEDED_TO, 'v' => $at]);
            });
        }
        if ($progress !== null) {
            $progress($day, $made);
        }
        $day = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    }
    $db->exec('INSERT INTO {app_config} (`key`, `value`) VALUES (:k, :v) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`', ['k' => RPOS_DEMO_SEEDED_TO, 'v' => $until]);

    return $made;
}

/** One event lived (rpos_demo_plan); returns how many records it made (0: nothing to do) */
function rpos_demo_event(object $db, string $at, string $kind, int $branch, array $d): int
{
    $locations = rpos_demo_locations($db);
    $location = $locations[$branch];
    $person = static fn (string $key): int => rpos_demo_person($db, $key);
    $_SESSION['rpos_person_id'] = isset($d['cashier']) ? $person($d['cashier']) : $person('owner');
    $dice = rpos_demo_dice("event|$at|$kind|$branch");

    switch ($kind) {
        case 'open_shift':
            $id = $person($d['cashier']);
            $_SESSION['rpos_person_id'] = $id;
            if ((new Cashup_store($db))->open_count($id) !== null) {
                return 0;
            }
            // the branch's own drawer (#165)
            $opened = (new Cashup_store($db))->open_for($id, 200000, $at, $location);
            // the wallet's balance read from its app at the opening (#212), as it should be
            if (($wallet = rpos_demo_wallet($db, $location)) !== null) {
                $store = new Wallet_store($db);
                $expected = $store->expected($wallet, $at);
                $store->add_count($wallet, $opened, Wallet_store::OPENING, $expected, $expected, $id, $at);
            }
            \Radiance\Badges::seen_notices($db, $id);

            return 1;
        case 'close_shift':
            $id = $person($d['cashier']);
            $counts = new Cashup_store($db);
            $open = $counts->open_count($id);
            if ($open === null) {
                return 0;
            }
            rpos_demo_close_count($db, $counts, (int) $open['cashup_id'], $at, $id, rpos_demo_variance($at, $d['cashier'], $dice), rpos_demo_gcash_variance($at, $d['cashier']), 'Shift ' . $d['shift'], rpos_demo_wallet($db, $location));
            (new Chat_presence($db))->touch($id, $at);

            return 1;
        case 'z':
            $machine = rpos_demo_machine($db, $location);
            $machines = new Bir_machines($db);
            $row = $machines->get($machine);
            $page = new Bir_page('z_reading', $db, rpos_seed_config($db), ['now' => $at, 'machines' => $machines->all(true), 'device' => $machine, 'can_close' => true]);
            $page->close_z($machine, $row['z_count'] + 1, $person($d['cashier']));
            (new Chat_presence($db))->touch($person('rose'), $at);
            if ($branch === 1) {
                // the owner looks at the day's notices at night (their Notice badge starts again from the next one)
                \Radiance\Badges::seen_notices($db, $person('owner'));
                \Radiance\Badges::seen_notices($db, $person('rose'));
            }

            return 1;
        case 'sale':
            return rpos_demo_sale($db, $at, $branch, $location, $d['cashier'], $dice) !== null ? 1 : 0;
        case 'suspend':
            return rpos_demo_suspend($db, $at, $branch, $location, $d, $dice);
        case 'resume':
            return rpos_demo_resume($db, $at, $location, $d);
        case 'void':
            return rpos_demo_void($db, $at, $branch, $location, $d, $dice);
        case 'rering':
            return rpos_demo_rering($db, $at, $branch, $location, $d, $dice);
        case 'return':
            return rpos_demo_return($db, $at, $location, $d, $dice);
        case 'receive':
            return rpos_demo_receive($db, $at, $branch, $location, $d['supplier'], $dice);
        case 'order':
            return rpos_demo_order($db, $at, $branch, $location, $d['supplier'], $d['for']);
        case 'expense':
            rpos_demo_expense($db, $at, $branch, $d);

            return 1;
        case 'due_record':
            return rpos_demo_due_record($db, $at, $branch, $d['key'], $d['due']);
        case 'count':
            return rpos_demo_count($db, $at, $branch, $location, $dice);
        case 'return_supplier':
            return rpos_demo_return_supplier($db, $at, $location, $d['supplier'], $dice);
        case 'transfer':
            return rpos_demo_transfer($db, $at, $locations, $dice);
        case 'statements':
            return rpos_demo_statements($db, $at);
        case 'invoice':
        case 'quote':
        case 'withholding':
        case 'work_order':
            return rpos_demo_company_sale($db, $at, $branch, $location, $kind, (int) $d['customer'], $dice);
        case 'notice':
            return rpos_demo_notice($db, $at, (int) $d['i']);
        case 'chat':
            return rpos_demo_chat($db, $at, (int) $d['i'], $locations);
        case 'opening_stock':
            return rpos_demo_opening_stock($db, $at, $branch, $location);
        case 'giftcards':
            return rpos_demo_giftcards($db, $at, $d['cards']);
        case 'vat_exempt':
            return rpos_demo_vat_exempt($db, $at);
        case 'split_receiving':
            return rpos_demo_split_receiving($db, $at, $location, $d['supplier']);
        case 'cost_mistake':
        case 'cost_fixed':
            return rpos_demo_receive_one($db, $at, $locations[1], $d['item'], $d['cost'], $kind === 'cost_mistake' ? 2 : 5);
        case 'price_change':
            return rpos_demo_price_change($db, $at, $d['items']);
        case 'early_sale':
            return rpos_demo_sale($db, $at, $branch, $location, rpos_demo_cashiers(substr($at, 0, 10), $branch)[0], $dice) !== null ? 1 : 0;
        case 'temporary_item':
            return rpos_demo_temporary_item($db, $at, $location, $d, $dice);
        case 'watch':
            return rpos_demo_watch($db, $at, $d);
        case 'watch_part':
            return rpos_demo_watch_part($db, $at, $d);
        case 'exam':
            return rpos_demo_exam($db, $at, $d);
        case 'phone':
            return rpos_demo_phone($db, $at, $d);
        case 'clock_setup':
            return rpos_demo_clock_setup($db, $at, $d);
        case 'punch':
            return rpos_demo_punch($db, $at, $branch, $d);
        case 'clock_cheat':
            return rpos_demo_clock_cheat($db, $at, $d);
        case 'clock_fix':
            return rpos_demo_clock_fix($db, $at, $d);
        case 'ewallet':
            return rpos_demo_ewallet($db, $at, $location, $d);
        case 'ewallet_void':
            return rpos_demo_ewallet_void($db, $at, $location, $d);
        case 'ewallet_move':
            return rpos_demo_ewallet_move($db, $at, $location);
    }
    throw new RuntimeException("unknown event $kind");
}

/**
 * A person's phone linked (#172), the way the owner and the app link one (modules/phones, modules/api): the owner's
 * one-time code, then the phone's own key with it (made here; nothing on the demo is ever signed with it). Not proven
 * (no attestation), as a phone without the app's release key would be.
 */
function rpos_demo_phone(object $db, string $at, array $d): int
{
    $who = rpos_demo_person($db, $d['who']);
    if (\Radiance\Phones::of($db, $who) !== null) {
        return 0;
    }
    $owner = rpos_demo_person($db, 'owner');
    $now = new DateTimeImmutable($at);
    $code = \Radiance\Phones::make_link($db, $who, $owner, $now);
    \Radiance\Activity::log($db, 'phone.link_shown', 'employees', (string) $who, $d['who'], null, null, $owner);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $public = (string) preg_replace('/-----[^-]+-----|\s/', '', (string) openssl_pkey_get_details($key)['key']);
    $r = \Radiance\Phones::link($db, ['code' => $code, 'public_key' => $public, 'model' => $d['model'], 'android' => $d['android'], 'app_version' => '0.1.0'], [], $now->modify('+1 minute'));
    if (!$r['ok']) {
        throw new RuntimeException('demo phone not linked: ' . ($r['error'] ?? ''));
    }
    \Radiance\Activity::log($db, 'phone.linked', 'rpos_phones', (string) $r['phone_id'], $d['who'] . ' · ' . $d['model'] . ' · tee', null, null, $who);
    // the demo has no real phone to prove itself with Google's attestation: its phones are shown as proven, so the time
    // clock has something to show (a real shop's phone proves it when it links: core/KeyAttestation)
    $db->exec("UPDATE {rpos_phones} SET attested = 'tee' WHERE phone_id = :id", ['id' => (int) $r['phone_id']]);

    return 1;
}

/** A branch's time clock (#173): its counter PC set (modules/clock), its spot set from the manager's phone there */
function rpos_demo_clock_setup(object $db, string $at, array $d): int
{
    $owner = rpos_demo_person($db, 'owner');
    $location = rpos_demo_locations($db)[$d['branch']];
    \Radiance\TimeClock::set_device($db, $location, $d['pc'], $owner, $at);
    \Radiance\Activity::log($db, 'clock.device_set', 'stock_locations', (string) $location, RPOS_DEMO_BRANCHES[$d['branch']]['name'] . ' · ' . $d['pc'], null, null, $owner);
    [$lat, $lng] = RPOS_DEMO_SPOTS[$d['branch']];
    \Radiance\TimeClock::set_spot($db, $location, $lat, $lng, \Radiance\TimeClock::RADIUS, rpos_demo_person($db, 'rose'), $at);
    \Radiance\Activity::log($db, 'clock.spot_set', 'stock_locations', (string) $location, $lat . ', ' . $lng . ' · ' . \Radiance\TimeClock::RADIUS . ' m', null, null, rpos_demo_person($db, 'rose'));

    return 1;
}

/** The phone a person has linked (with what TimeClock::punch reads), or null */
function rpos_demo_phone_of(object $db, string $who): ?array
{
    $id = rpos_demo_person($db, $who);
    $phone = \Radiance\Phones::of($db, $id);

    return $phone === null ? null : ['phone_id' => (int) $phone['phone_id'], 'person_id' => $id, 'attested' => (string) $phone['attested']];
}

/**
 * A time in or out on the branch's time clock (#173), as the phone makes it: the QR on the counter PC now, the phone a
 * few metres from the spot with a fair fix. Nothing before the person has a phone, or before the branch has a clock.
 */
function rpos_demo_punch(object $db, string $at, int $branch, array $d, array $over = []): int
{
    $phone = rpos_demo_phone_of($db, $d['who']);
    $location = rpos_demo_locations($db)[$branch];
    if ($phone === null || \Radiance\TimeClock::spot($db, $location) === null) {
        return 0;
    }
    // Ana forgot to time out on day 72 (the owner adds it the next morning: rpos_demo_clock_fix)
    if ($d['who'] === 'ana' && $d['kind'] === 'out' && rpos_demo_day_index(substr($at, 0, 10)) === 72 && $over === []) {
        return 0;
    }
    $now = strtotime($at);
    $dice = rpos_demo_dice("punch|$at|{$d['who']}");
    [$lat, $lng] = RPOS_DEMO_SPOTS[$branch];
    $body = $over + [
        'qr' => \Radiance\TimeClock::qr('demo', $location, \Radiance\TimeClock::window($now), RPOS_DEMO_CLOCK_KEY),
        'kind' => $d['kind'],
        'lat' => $lat + ($dice->roll(41) - 21) / 200000, 'lng' => $lng + ($dice->roll(41) - 21) / 200000,
        'accuracy' => 6 + $dice->roll(18), 'age' => 1 + $dice->roll(4), 'mock' => false,
    ];
    $r = \Radiance\TimeClock::punch($db, 'demo', $phone, $body, $now, RPOS_DEMO_CLOCK_KEY);
    if ($r['ok']) {
        \Radiance\Activity::log($db, $r['kind'] === 'in' ? 'clock.punch_in' : 'clock.punch_out', 'rpos_punches', (string) $r['punch_id'], $d['who'] . ' · ' . $r['at'], null, null, $phone['person_id']);
    }

    return $r['ok'] ? 1 : 0;
}

/** A punch tried the wrong way (#173): from home, or with an old QR; refused, and kept for the owner to see */
function rpos_demo_clock_cheat(object $db, string $at, array $d): int
{
    $now = strtotime($at);
    $location = rpos_demo_locations($db)[$d['branch']];
    $over = $d['how'] === 'far'
        ? ['lat' => RPOS_DEMO_SPOTS[$d['branch']][0] + 0.011, 'lng' => RPOS_DEMO_SPOTS[$d['branch']][1]]
        : ['qr' => \Radiance\TimeClock::qr('demo', $location, \Radiance\TimeClock::window($now - 86400), RPOS_DEMO_CLOCK_KEY)];
    rpos_demo_punch($db, $at, $d['branch'], ['who' => $d['who'], 'kind' => 'in'], $over);

    return 1;
}

/** The owner's fix the next morning (#173, modules/timesheet): a second in that doesn't count, or a missed out added */
function rpos_demo_clock_fix(object $db, string $at, array $d): int
{
    $who = rpos_demo_person($db, $d['who']);
    $owner = rpos_demo_person($db, 'owner');
    if (isset($d['void'])) {
        // the day before: a second "in" right after the first
        $day = date('Y-m-d', strtotime($at . ' -1 day'));
        $first = $db->row("SELECT punch_id, location_id, at FROM {rpos_punches} WHERE person_id = :p AND kind = 'in' AND at >= :day AND at < :next ORDER BY punch_id LIMIT 1", ['p' => $who, 'day' => $day . ' 00:00:00', 'next' => $day . ' 23:59:59']);
        if ($first === null) {
            return 0;
        }
        $phone = rpos_demo_phone_of($db, $d['who']);
        $second = strtotime((string) $first['at']) + 40;
        $r = rpos_demo_punch($db, date('Y-m-d H:i:s', $second), $first['location_id'] === rpos_demo_locations($db)[2] ? 2 : 1, ['who' => $d['who'], 'kind' => 'in']);
        $id = $r === 1 ? (int) $db->value('SELECT MAX(punch_id) FROM {rpos_punches} WHERE person_id = :p', ['p' => $who]) : 0;
        if ($id === 0 || $phone === null) {
            return 0;
        }
        \Radiance\TimeClock::fix($db, $id, $who, (int) $first['location_id'], 'void', date('Y-m-d H:i:s', $second), $d['reason'], $owner, $at);
    } else {
        $day = (new DateTimeImmutable(RPOS_DEMO_START))->modify('+' . (int) $d['day'] . ' days')->format('Y-m-d');
        $location = rpos_demo_locations($db)[1];
        \Radiance\TimeClock::fix($db, null, $who, $location, $d['add'], $day . ' ' . $d['time'] . ':00', $d['reason'], $owner, $at);
    }
    \Radiance\Activity::log($db, 'clock.fix', 'employees', (string) $who, $d['who'] . ' · ' . $d['reason'], null, null, $owner);

    return 1;
}

/** How far a shift's drawer is off when counted: mostly right, a few pesos now and then, Dennis's two short days */
function rpos_demo_variance(string $at, string $cashier, Rpos_seed_dice $dice): int
{
    $d = rpos_demo_day_index(substr($at, 0, 10));
    if ($cashier === 'dennis' && $d === 27) {
        return -32000;
    }
    if ($cashier === 'dennis' && $d === 44) {
        return -15000;
    }
    if ($cashier === 'carla' && $d === 50) {
        return 10000;
    }
    $roll = $dice->roll(100);

    return $roll < 4 ? -100 * (5 + $dice->roll(45)) : ($roll < 6 ? 100 * (5 + $dice->roll(30)) : 0);
}

/** How far GCash is off when the cashier reads the GCash app (#166): Dennis's fake reference, Carla's double entry */
function rpos_demo_gcash_variance(string $at, string $cashier): int
{
    $d = rpos_demo_day_index(substr($at, 0, 10));

    return match (true) {
        $cashier === 'dennis' && $d === 33 => -15000,
        $cashier === 'carla' && $d === 61 => 5000,
        default => 0,
    };
}

/**
 * A shift's closing verified as the Cash count page does it (#110, Cashup_store::close_shift): what the drawer should
 * hold worked out (reconcile(): the branch's own sales, #165), the drawer counted by denomination ($variance off it),
 * GCash read from the app ($gcash_variance off what came in, #166), the remark the page asks for when either is off
 */
function rpos_demo_close_count(object $db, Cashup_store $counts, int $cashup_id, string $time, int $cashier, int $variance, int $gcash_variance, string $label, ?array $wallet = null): void
{
    $row = $counts->cashup($cashup_id);
    $date_and_time = \Radiance\AppConfig::enabled('date_or_time_format');
    $figures = $counts->reconcile($row, $time, $date_and_time, null);
    $counted = max(0, $figures['expected'] + $variance);
    $gcash = max(0, $figures['gcash_expected'] + $gcash_variance);
    // a branch with its GCash tracked (#212): the wallet's balance in the place of "GCash received" (#166)
    $wallet_expected = $wallet !== null ? $counts->wallets()->expected($wallet, $time) : null;
    $wallet_counted = $wallet_expected !== null ? max(0, $wallet_expected + $gcash_variance) : null;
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
    $why = [];
    if ($counted !== $figures['expected']) {
        $why[] = ($counted < $figures['expected'] ? 'Short ' : 'Over ') . Bir_format::amount(abs($counted - $figures['expected'])) . ', counted again with the supervisor';
    }
    if ($gcash_variance !== 0) {
        $why[] = $gcash_variance < 0 ? 'GCash short ' . Bir_format::amount(-$gcash_variance) . ': a reference the app does not show' : 'GCash over ' . Bir_format::amount($gcash_variance) . ': a customer sent twice, to refund';
    }
    $result = $counts->close_shift($cashup_id, $cashier, $counted, $pieces, implode('; ', $why), $time, $date_and_time, $wallet !== null ? null : $gcash);
    if (!$result['ok']) {
        throw new RuntimeException("closing of cash count $cashup_id ($label) refused: " . $result['error']);
    }
    if ($wallet !== null) {
        $counts->wallets()->add_count($wallet, $cashup_id, Wallet_store::CLOSING, (int) $wallet_counted, (int) $wallet_expected, $cashier, $time, $gcash_variance !== 0 ? implode('; ', $why) : '');
    }
}

/** A cash-in or cash-out at the branch's GCash (#212), recorded as Cash count's dialog does it, its fee invoiced on the branch's machine */
function rpos_demo_ewallet(object $db, string $at, int $location, array $d): int
{
    $wallet = rpos_demo_wallet($db, $location);
    $open = (new Cashup_store($db))->open_count(null, $location);
    if ($wallet === null || $open === null) {
        return 0;
    }
    $store = new Wallet_store($db);
    $amount = (int) $d['amount'] * 100;
    if ($d['kind'] === 'cash_in' && $store->expected($wallet, $at) < $amount) {
        return 0; // not enough in the wallet: the shop says no
    }
    $dice = rpos_demo_dice("ewallet-ref|$at");
    $table = Wallet_store::fee($wallet['services'][$d['kind']], $amount);
    $store->record($wallet, ['kind' => $d['kind'], 'amount' => $amount, 'fee' => $table, 'fee_paid' => $d['paid'], 'reference' => rpos_demo_reference($at),
        'customer_last4' => sprintf('%04d', $dice->roll(10000)), 'table_fee' => $table], [
        'store' => new SqliteStore($db), 'machine' => new Bir_counter($db, rpos_demo_machine($db, $location)), 'location' => $location,
        'person' => rpos_demo_person($db, $d['cashier']), 'now' => $at, 'cashup_id' => (int) $open['cashup_id'],
    ]);

    return 1;
}

/** A GCash reference no. as the app gives one: 13 digits, the same for the same moment */
function rpos_demo_reference(string $at): string
{
    return sprintf('%04d%09d', 1000 + abs(crc32('ref|' . $at)) % 9000, abs(crc32('no|' . $at)) % 1000000000);
}

/** A cash-in typed to the wrong number, voided by the manager with its fee's invoice (#212) */
function rpos_demo_ewallet_void(object $db, string $at, int $location, array $d): int
{
    $entry = $db->row("SELECT entry_id FROM {rpos_wallet_entries} WHERE voided_at IS NULL AND kind IN ('cash_in', 'cash_out') AND created_at < :at AND created_at >= :day ORDER BY entry_id DESC LIMIT 1",
        ['at' => $at, 'day' => substr($at, 0, 10) . ' 00:00:00']);
    if ($entry === null || rpos_demo_wallet($db, $location) === null) {
        return 0;
    }
    $rose = rpos_demo_person($db, 'rose');
    $store = new SqliteStore($db);
    $editor = new Sales_edit($db, $store, new \Radiance\Pos\Shop($store->config()));
    (new Wallet_store($db))->void((int) $entry['entry_id'], 'Wrong number: the customer gave another', $rose, $at, static function (int $sale_id, string $why) use ($editor, $rose, $at): void {
        $result = $editor->void($sale_id, $rose, $at, \Radiance\Pos\Voids::OTHER, 'E-wallet cash-in voided: ' . $why);
        if ($result['errors'] !== []) {
            throw new RuntimeException('demo e-wallet void refused: ' . json_encode($result['errors']));
        }
    });

    return 1;
}

/** The owner's Monday transfer to the bank (#212, Move money): what the wallet holds over ₱15,000, in thousands */
function rpos_demo_ewallet_move(object $db, string $at, int $location): int
{
    $wallet = rpos_demo_wallet($db, $location);
    if ($wallet === null) {
        return 0;
    }
    $store = new Wallet_store($db);
    $over = intdiv(max(0, $store->expected($wallet, $at) - 1500000), 100000) * 100000;
    if ($over < 500000) {
        return 0;
    }
    $store->move($wallet, ['kind' => 'transfer_out', 'amount' => $over, 'cash' => 0, 'reference' => rpos_demo_reference($at), 'reason' => 'To the shop\'s BDO account'], null, rpos_demo_person($db, 'owner'), $at);

    return 1;
}

function rpos_demo_machine(object $db, int $location): int
{
    return (int) $db->value('SELECT machine_id FROM {rpos_machines} WHERE location_id = :l AND deleted = 0 ORDER BY machine_id LIMIT 1', ['l' => $location]);
}

/** Stock of every item at a location: item_id => units (quantities in thousandths in the file) */
function rpos_demo_stock(object $db, int $location): array
{
    $out = [];
    foreach ($db->select('SELECT item_id, quantity FROM {item_quantities} WHERE location_id = :l', ['l' => $location]) as $row) {
        $out[(int) $row['item_id']] = intdiv((int) $row['quantity'], 1000);
    }

    return $out;
}

/**
 * Who buys: [customer index or null, kind]. Most people walk in; seniors are a pharmacy's biggest regulars
 */
function rpos_demo_buyer_pick(Rpos_seed_dice $dice, string $at, string $cashier): array
{
    $roll = $dice->roll(1000);
    $d = rpos_demo_day_index(substr($at, 0, 10));
    // Dennis, the week of day 40: one senior's ID on sale after sale (Investigation: SC/PWD IDs)
    if ($cashier === 'dennis' && $d >= 40 && $d <= 46 && $roll < 160) {
        return [8, 'SC'];
    }
    if ($roll < 95) {
        return [$dice->roll(15), 'SC'];
    }
    if ($roll < 115) {
        return [15 + $dice->roll(5), 'PWD'];
    }
    if ($roll < 118) {
        return [20 + $dice->roll(2), 'NAAC'];
    }
    if ($roll < 126) {
        return [22 + $dice->roll(3), 'SP'];
    }
    if ($roll < 230) {
        return [25 + $dice->roll(33), ''];
    }

    return [null, ''];
}

/**
 * A basket: item key => quantity, from what is on the shelf ($stock), what kind of buyer this is (seniors buy their
 * maintenance, solo parents their babies' things)
 */
function rpos_demo_basket(object $db, Rpos_seed_dice $dice, string $kind, array $stock, bool $allow_out = false): array
{
    static $weights = null;
    $weights ??= array_map(static fn (array $i): int => $i[5], RPOS_DEMO_ITEMS);
    $roll = $dice->roll(100);
    $lines = $roll < 45 ? 1 : ($roll < 75 ? 2 : ($roll < 90 ? 3 : 4 + $dice->roll(2)));
    $basket = [];
    for ($i = 0; $i < $lines * 3 && count($basket) < $lines; $i++) {
        $w = $weights;
        if ($kind === 'SC' || $kind === 'PWD') {
            foreach (RPOS_DEMO_ITEMS as $k => $item) {
                if ($item[1] === 'MAINTENANCE') {
                    $w[$k] *= 6;
                }
            }
        } elseif ($kind === 'SP') {
            foreach (RPOS_DEMO_ITEMS as $k => $item) {
                if ($item[1] === 'BABY CARE') {
                    $w[$k] *= 12;
                }
            }
        }
        $key = (string) rpos_demo_pick($dice, $w);
        if (isset($basket[$key])) {
            continue;
        }
        [$lo, $hi] = RPOS_DEMO_ITEMS[$key][6];
        $quantity = $lo === $hi ? $lo : rpos_demo_between($dice, $lo, $hi);
        if ($lo >= 10 && $quantity > 10) {
            $quantity = (int) (round($quantity / 5) * 5);
        }
        $have = $stock[rpos_demo_item_id($db, $key)] ?? 0;
        if ($have < $quantity && !$allow_out) {
            if ($have <= 0) {
                continue; // not on the shelf: the customer goes without
            }
            $quantity = $have;
        }
        $basket[$key] = $quantity;
    }

    return $basket;
}

/**
 * A sale at the register, as the cashier rings it: the customer (and a special buyer's ID), the lines, now and then a
 * line discount, the payment (cash with change, GCash, a gift card, reward points), then Complete
 * @return int|null the sale id; null when the shelf had nothing the customer wanted
 */
function rpos_demo_sale(object $db, string $at, int $branch, int $location, string $cashier, Rpos_seed_dice $dice, ?array $basket = null, ?int $customer = null, string $kind = '', string $mode = 'sale', bool $complete = true): ?int
{
    $stock = rpos_demo_stock($db, $location);
    if ($basket === null) {
        [$customer, $kind] = rpos_demo_buyer_pick($dice, $at, $cashier);
        $d = rpos_demo_day_index(substr($at, 0, 10));
        // Mandalagan, days 44-46: bottled water sold on although the shelf count is 0 (Investigation: late stock-in)
        $basket = rpos_demo_basket($db, $dice, $kind, $stock);
        if ($branch === 2 && $d >= 44 && $d <= 46 && $dice->roll(3) === 0) {
            $basket['water500'] = 2;
        }
        // a senior with a snack: the snack is not covered by the 20% (#99, rpos_sale_coverage)
        if ($kind === 'SC' && $dice->roll(8) === 0) {
            $basket['biscuit'] = 1;
        }
    }
    if ($basket === []) {
        return null;
    }
    $store = new SqliteStore($db);
    $register = new Register($store, rpos_demo_person($db, $cashier), new DateTimeImmutable($at));
    $register->location = $location;
    $register->machine = new Bir_counter($db, rpos_demo_machine($db, $location));
    if ($mode !== 'sale') {
        $register->change_mode($mode);
    }
    $customer_id = $customer !== null ? rpos_demo_customer_id($db, $customer) : null;
    if ($customer_id !== null) {
        $register->select_customer((string) $customer_id);
        if ($kind !== '') {
            $register->set_buyer(rpos_demo_buyer($customer, RPOS_DEMO_CUSTOMERS[$customer]));
        }
    }
    foreach ($basket as $key => $quantity) {
        if (str_starts_with((string) $key, 'kit:')) {
            $register->add('KIT ' . substr((string) $key, 4));
            continue;
        }
        $register->add((string) (is_int($key) ? $key : rpos_demo_item_id($db, $key)));
        $page = $register->index();
        $row = end($page['lines']);
        // a 5% line discount now and then (the manager's OK), on a senior's snack too (rpos_machine_discounts)
        $discount = ($key === 'biscuit' && $kind === 'SC' && $dice->roll(2) === 0) || $dice->roll(80) === 0 ? '5' : null;
        if ($quantity !== 1 || $discount !== null) {
            $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => (string) $quantity, 'discount' => $discount ?? $row['discount']->text(),
                'description' => '', 'serialnumber' => ''] + ($discount !== null ? ['discount_type' => '0'] : []));
        }
    }
    if (!$complete) {
        return -1;
    }
    $page = $register->index();
    $total = $page['total'];
    if ($mode === 'sale_quote' || $mode === 'sale_work_order') {
        $register->set_price_work_orders('1');
    } elseif ($total->sign() > 0) {
        rpos_demo_pay($db, $register, $total, $customer_id, $kind, $dice, $mode);
    }
    if ($mode !== 'sale_quote' && $mode !== 'sale_work_order' && empty($register->index()['payments_cover_total'])) {
        throw new RuntimeException("the sale at $at is not paid in full");
    }
    $done = $store->transaction(fn () => $register->complete());
    if ($done === null || !isset($done['sale_id_num']) || (int) $done['sale_id_num'] <= 0 || ($done['view'] ?? '') === 'sales/register') {
        throw new RuntimeException("the sale at $at was not saved: " . json_encode($done['error'] ?? null));
    }

    return (int) $done['sale_id_num'];
}

/** The payments of a sale (rpos_demo_sale): gift card or points first when the customer has them, the rest in cash or GCash */
function rpos_demo_pay(object $db, Register $register, Num $total, ?int $customer_id, string $kind, Rpos_seed_dice $dice, string $mode): void
{
    if ($customer_id !== null && $mode === 'sale') {
        $card = $db->value('SELECT giftcard_number FROM {giftcards} WHERE person_id = :p AND deleted = 0 AND value > 0 ORDER BY giftcard_id LIMIT 1', ['p' => $customer_id]);
        $points = (int) ($db->value('SELECT points FROM {customers} WHERE person_id = :p AND package_id IS NOT NULL', ['p' => $customer_id]) ?? 0);
        if ($card !== null && $dice->roll(2) === 0) {
            $register->add_payment(Payment::GIFT_CARD, (string) $card);
        } elseif ($points >= 50 && $dice->roll(4) === 0) {
            $register->add_payment(Payment::REWARDS, '0');
        }
    }
    $page = $register->index();
    $due = $page['total']->sub($page['payments_total']);
    if ($due->sign() <= 0) {
        return;
    }
    if ($dice->roll(100) < 22) {
        $register->add_payment('GCash', $due->text(2));

        return;
    }
    // the customer hands over a round amount (whole centavos)
    $cents = $due->round(2)->to_scaled(2);
    $step = $cents > 50000 ? 10000 : ($cents > 10000 ? 5000 : 2000);
    $register->add_payment(Payment::CASH, Num::scaled(intdiv($cents + $step - 1, $step) * $step, 2)->text(2));
}

/** A sale put on hold (Suspend), and taken up again and completed later, or left waiting */
function rpos_demo_suspend(object $db, string $at, int $branch, int $location, array $d, Rpos_seed_dice $dice): int
{
    $stock = rpos_demo_stock($db, $location);
    $basket = rpos_demo_basket($db, $dice, '', $stock);
    if ($basket === []) {
        return 0;
    }
    $store = new SqliteStore($db);
    $register = new Register($store, rpos_demo_person($db, $d['cashier']), new DateTimeImmutable($at));
    $register->location = $location;
    $register->machine = new Bir_counter($db, rpos_demo_machine($db, $location));
    foreach ($basket as $key => $quantity) {
        $register->add((string) rpos_demo_item_id($db, (string) $key));
        $row = end($register->index()['lines']);
        if ($quantity !== 1) {
            $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => (string) $quantity, 'discount' => $row['discount']->text(), 'description' => '', 'serialnumber' => '']);
        }
    }
    $register->set_comment('Customer went to get money');
    $register->suspend();

    return 1;
}

/** The suspended sale of $d['suspended_at'] taken up (Unsuspend) and completed, paid in cash */
function rpos_demo_resume(object $db, string $at, int $location, array $d): int
{
    $sale = $db->value('SELECT sale_id FROM {sales} WHERE sale_time = :t AND sale_status = 1 ORDER BY sale_id DESC LIMIT 1', ['t' => $d['suspended_at']]);
    if ($sale === null) {
        return 0;
    }
    $store = new SqliteStore($db);
    $register = new Register($store, rpos_demo_person($db, $d['cashier']), new DateTimeImmutable($at));
    $register->location = $location;
    $register->machine = new Bir_counter($db, rpos_demo_machine($db, $location));
    $register->unsuspend((int) $sale);
    $page = $register->index();
    $cents = $page['total']->round(2)->to_scaled(2);
    $register->add_payment(Payment::CASH, Num::scaled(intdiv($cents + 9999, 10000) * 10000, 2)->text(2));
    $done = $store->transaction(fn () => $register->complete());
    if (($done['sale_id_num'] ?? 0) <= 0) {
        throw new RuntimeException("the suspended sale $sale was not completed at $at");
    }

    return 1;
}

/** A sale of a few minutes ago voided (Daily Sales > Void, with its reason); Dennis then rings it again, cheaper */
function rpos_demo_void(object $db, string $at, int $branch, int $location, array $d, Rpos_seed_dice $dice): int
{
    $row = $db->row('SELECT sale_id, customer_id FROM {sales} WHERE sale_time = :t AND sale_status = 0 AND employee_id = :e ORDER BY sale_id DESC LIMIT 1',
        ['t' => $d['sale_at'], 'e' => rpos_demo_person($db, $d['cashier'])]);
    if ($row === null || $db->value('SELECT 1 FROM {rpos_voids} WHERE sale_id = :s', ['s' => (int) $row['sale_id']]) !== null) {
        return 0;
    }
    $reasons = ['wrong_item' => 'Rang the wrong item', 'wrong_price' => 'The price was wrong', 'customer_cancelled' => 'The customer changed their mind', 'duplicate' => 'Rang twice'];
    $code = (string) array_keys($reasons)[$dice->roll(count($reasons))];
    rpos_seed_void($db, new SqliteStore($db), (int) $row['sale_id'], rpos_demo_person($db, $d['cashier']), $at, $code, $reasons[$code]);

    return 1;
}

/** The voided sale rung again a few minutes later, its dearest line left out (Investigation: voided and rung again cheaper) */
function rpos_demo_rering(object $db, string $at, int $branch, int $location, array $d, Rpos_seed_dice $dice): int
{
    $sale = $db->value('SELECT s.sale_id FROM {sales} s JOIN {rpos_voids} v ON v.sale_id = s.sale_id WHERE s.sale_time = :t AND s.employee_id = :e ORDER BY s.sale_id DESC LIMIT 1',
        ['t' => $d['sale_at'], 'e' => rpos_demo_person($db, $d['cashier'])]);
    if ($sale === null) {
        return 0;
    }
    $lines = $db->select('SELECT item_id, quantity_purchased, item_unit_price FROM {sales_items} WHERE sale_id = :s ORDER BY item_unit_price * quantity_purchased DESC', ['s' => (int) $sale]);
    if (count($lines) > 1) {
        array_shift($lines);
    } elseif ($lines !== [] && intdiv((int) $lines[0]['quantity_purchased'], 1000) > 1) {
        $lines[0]['quantity_purchased'] = (int) $lines[0]['quantity_purchased'] - 1000;
    } else {
        return 0;
    }
    $basket = [];
    foreach ($lines as $line) {
        $basket[(int) $line['item_id']] = max(1, intdiv((int) $line['quantity_purchased'], 1000));
    }

    return rpos_demo_sale($db, $at, $branch, $location, $d['cashier'], $dice, $basket) !== null ? 1 : 0;
}

/** A sale of a few days ago brought back with its receipt (Return mode, "POS n") */
function rpos_demo_return(object $db, string $at, int $location, array $d, Rpos_seed_dice $dice): int
{
    $day = (new DateTimeImmutable(substr($at, 0, 10)))->modify('-' . (int) $d['back'] . ' days')->format('Y-m-d');
    $sales = $db->select("SELECT s.sale_id FROM {sales} s WHERE s.sale_time >= :a AND s.sale_time < :b AND s.sale_status = 0 AND s.sale_type IN (0, 1)"
        . ' AND EXISTS (SELECT 1 FROM {sales_items} si WHERE si.sale_id = s.sale_id AND si.item_location = :l AND si.quantity_purchased > 0)'
        . ' AND NOT EXISTS (SELECT 1 FROM {rpos_voids} v WHERE v.sale_id = s.sale_id) ORDER BY s.sale_id LIMIT 200',
        ['a' => $day . ' 00:00:00', 'b' => $day . ' 23:59:59', 'l' => $location]);
    if ($sales === []) {
        return 0;
    }
    $sale = (int) $sales[$dice->roll(count($sales))]['sale_id'];
    $store = new SqliteStore($db);
    $register = new Register($store, rpos_demo_person($db, $d['cashier']), new DateTimeImmutable($at));
    $register->location = $location;
    $register->machine = new Bir_counter($db, rpos_demo_machine($db, $location));
    $register->change_mode('return');
    $register->add('POS ' . $sale);
    $page = $register->index();
    if ($page['lines'] === []) {
        return 0;
    }
    $register->add_payment(Payment::CASH, $page['total']->text(2));
    $done = $store->transaction(fn () => $register->complete());

    return ($done['sale_id_num'] ?? 0) > 0 ? 1 : 0;
}

/** A company's sale: an invoice paid by GCash, a quote, a work order, or a sale with 1% withheld (its 2307) */
function rpos_demo_company_sale(object $db, string $at, int $branch, int $location, string $kind, int $customer, Rpos_seed_dice $dice): int
{
    $baskets = [
        ['gauze' => 10, 'tape' => 6, 'iso500' => 12, 'povid' => 6, 'gloves' => 20, 'mask50' => 4],
        ['para500' => 200, 'mefen' => 100, 'cold' => 100, 'ors' => 30, 'water500' => 24],
        ['vitc' => 300, 'multi' => 200, 'iso500' => 6, 'sanit' => 12],
    ];
    $basket = $baskets[$dice->roll(count($baskets))];
    if ($kind === 'work_order') {
        $basket = ['kit:' . (int) $db->value("SELECT item_kit_id FROM {item_kits} WHERE name = 'First Aid Kit'") => 1, 'bandage' => 2];
    }
    $stock = rpos_demo_stock($db, $location);
    foreach ($basket as $key => $quantity) {
        if (!str_starts_with((string) $key, 'kit:') && ($stock[rpos_demo_item_id($db, (string) $key)] ?? 0) < $quantity && in_array($kind, ['invoice', 'withholding'], true)) {
            unset($basket[$key]);
        }
    }
    if ($basket === []) {
        return 0;
    }
    $cashier = 'rose';
    if ($kind === 'withholding') {
        $store = new SqliteStore($db);
        $register = new Register($store, rpos_demo_person($db, $cashier), new DateTimeImmutable($at));
        $register->location = $location;
        $register->machine = new Bir_counter($db, rpos_demo_machine($db, $location));
        $register->select_customer((string) rpos_demo_customer_id($db, $customer));
        foreach ($basket as $key => $quantity) {
            $register->add((string) rpos_demo_item_id($db, (string) $key));
            $row = end($register->index()['lines']);
            $register->edit_item((int) $row['line'], ['price' => $row['price']->text(), 'quantity' => (string) $quantity, 'discount' => $row['discount']->text(), 'description' => '', 'serialnumber' => '']);
        }
        $total = $register->index()['total'];
        $register->add_payment(Payment::WITHHOLDING, $total->div(112)->round(2)->text(2));
        $page = $register->index();
        $register->add_payment('GCash', $page['total']->sub($page['payments_total'])->text(2));
        $done = $store->transaction(fn () => $register->complete());

        return ($done['sale_id_num'] ?? 0) > 0 ? 1 : 0;
    }
    $mode = ['invoice' => 'sale_invoice', 'quote' => 'sale_quote', 'work_order' => 'sale_work_order'][$kind];

    return rpos_demo_sale($db, $at, $branch, $location, $cashier, $dice, $basket, $customer, '', $mode) !== null ? 1 : 0;
}

/** A shift's temporary item: a thing with no barcode yet, made at the register and sold */
function rpos_demo_temporary_item(object $db, string $at, int $location, array $d, Rpos_seed_dice $dice): int
{
    $store = new Item_store($db, rpos_demo_person($db, $d['cashier']));
    $ctx = rpos_demo_item_ctx($db, $store, null, []);
    $parsed = Item_rules::parse_item(['name' => $d['name'], 'category' => 'OTHERS', 'item_number' => '', 'cost_price' => '0', 'unit_price' => $d['price'], 'receiving_quantity' => '0',
        'reorder_level' => '0', 'supplier_id' => '', 'tax_category_id' => (string) \Radiance\AppConfig::get('default_tax_category'), 'description' => '', 'item_type' => (string) Item_rules::ITEM_TEMP,
        'stock_type' => (string) Item_rules::HAS_NO_STOCK], $ctx);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException('temporary item refused: ' . json_encode($parsed['errors']));
    }
    $id = $store->save(null, $parsed, $ctx['locations'], null, ['destination_tax' => true, 'comment' => '', 'picture' => null, 'remove_picture' => false]);

    return rpos_demo_sale($db, $at, (int) array_search($location, rpos_demo_locations($db), true), $location, $d['cashier'], $dice, [$id => 1]) !== null ? 1 : 0;
}

// ---- stock: deliveries, orders, papers, transfers, counts, returns to suppliers

/** How many of an item a branch sold a day, over the last 14 days (or the catalogue's guess on the first days) */
function rpos_demo_daily(object $db, int $item_id, int $location, string $at, string $key): float
{
    $from = (new DateTimeImmutable(substr($at, 0, 10)))->modify('-14 days')->format('Y-m-d');
    $sold = $from < RPOS_DEMO_START ? null : $db->value('SELECT SUM(si.quantity_purchased) FROM {sales_items} si JOIN {sales} s ON s.sale_id = si.sale_id'
        . ' WHERE si.item_id = :i AND si.item_location = :l AND s.sale_time >= :f AND s.sale_time < :t AND s.sale_status = 0', ['i' => $item_id, 'l' => $location, 'f' => $from, 't' => substr($at, 0, 10)]);
    $item = RPOS_DEMO_ITEMS[$key];
    $weight_share = $item[5] / array_sum(array_map(static fn (array $i): int => $i[5], RPOS_DEMO_ITEMS));
    $branch = (int) array_search($location, rpos_demo_locations($db), true);
    $guess = RPOS_DEMO_SALES_A_DAY * RPOS_DEMO_BRANCHES[$branch]['busy'] * 2.0 * $weight_share * ($item[6][0] + $item[6][1]) / 2;
    // what sold, but never under most of what the shelf usually sells: an item out of stock sold nothing, and an
    // order from its sales alone would be too small to fill the shelf again
    return $sold !== null ? max(0.2, (int) $sold / 1000 / 14, 0.6 * $guess) : max(0.2, $guess);
}

/** Round a quantity to how it comes: pieces in tens, boxes and bottles in ones */
function rpos_demo_round_up(float $units, string $key): int
{
    $step = RPOS_DEMO_ITEMS[$key][6][1] >= 10 ? 10 : 1;

    return (int) (ceil($units / $step) * $step);
}

/** The opening stock of the first morning: three weeks of each item, received from each supplier */
function rpos_demo_opening_stock(object $db, string $at, int $branch, int $location): int
{
    $made = 0;
    foreach (array_keys(RPOS_DEMO_SUPPLIERS) as $supplier) {
        $lines = [];
        foreach (RPOS_DEMO_ITEMS as $key => $item) {
            if ($item[4] === $supplier) {
                $lines[$key] = [rpos_demo_round_up(21 * rpos_demo_daily($db, rpos_demo_item_id($db, $key), $location, $at, $key), $key), $item[3]];
            }
        }
        $made += rpos_demo_receiving($db, $at, $location, $supplier, $lines, 'DR-' . strtoupper($supplier) . '-' . sprintf('%05d', 1000 + $branch), 'Opening stock') !== null ? 1 : 0;
    }

    return $made;
}

/**
 * A receiving through the receivings engine (as Receivings saves it: the cost and SRP overwrite, the notices to the
 * branch's people, the live event); $lines item key => [units, cost]. Returns the receiving id.
 */
function rpos_demo_receiving(object $db, string $at, int $location, ?string $supplier, array $lines, string $reference, string $comment = '', ?string $mode = null): ?int
{
    $store = new SqliteStore($db);
    $mark = rpos_demo_person($db, 'mark');
    $receiving = new Receiving($store, $mark, new DateTimeImmutable($at));
    $receiving->location = $location;
    $receiving->index();
    if ($mode !== null) {
        $receiving->change_mode($mode);
    }
    if ($supplier !== null) {
        $receiving->select_supplier((string) rpos_demo_supplier_id($db, $supplier));
    }
    $receiving->reference = $reference !== '' ? $reference : null;
    $receiving->comment = $comment;
    $added = 0;
    foreach ($lines as $key => [$units, $cost]) {
        if ($units === 0) {
            continue;
        }
        $added += $receiving->add_item_id(rpos_demo_item_id($db, (string) $key), Num::int($units), Num::int(1), Num::of((string) $cost)) ? 1 : 0;
    }
    if ($added === 0) {
        return null;
    }
    // the expiry date on the box (Receivings' Expiry column, the shop's date format): medicines, vitamins, baby goods,
    // drinks and snacks; a few of the first morning's boxes expire soon (Home: what expires in the next 60 days), one
    // has expired on the shelf
    $keys = [];
    foreach (array_keys(RPOS_DEMO_ITEMS) as $k) {
        $keys[rpos_demo_item_id($db, $k)] = $k;
    }
    $format = \Radiance\AppConfig::get('dateformat', 'm/d/Y');
    foreach ($receiving->cart as $n => $line) {
        $key = $keys[(int) $line['item_id']] ?? null;
        if ($key === null || !in_array(RPOS_DEMO_ITEMS[$key][1], ['MEDICINE', 'MAINTENANCE', 'VITAMINS', 'BABY CARE', 'BEVERAGES', 'SNACKS'], true) || $line['quantity']->sign() < 0) {
            continue;
        }
        $soon = ['kidvit' => '2026-11-20', 'ors' => '2026-12-10', 'hydroc' => '2026-11-05', 'eyedrop' => '2026-10-15'];
        $expires = $comment === 'Opening stock' && isset($soon[$key]) ? $soon[$key]
            : (new DateTimeImmutable(substr($at, 0, 10)))->modify('+' . (12 + crc32($key . $at) % 19) . ' months')->format('Y-m-28');
        $receiving->cart[$n]['expiration'] = date($format, strtotime($expires) ?: 0);
    }
    $page = $receiving->complete('Cash', null);
    $id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
    if ($id <= 0) {
        throw new RuntimeException("the receiving at $at was not saved");
    }
    $data = new Receivings_store($db);
    $notices = Receivings_rules::notices($receiving->saved, $id, (defined('BASE_URL') ? BASE_URL : '') . 'receivings/receipt/' . $id,
        static fn (Num $n): string => '₱' . Bir_format::amount($n->round(2)->to_scaled(2)), $data->location_names());
    $data->after_save($id, $receiving->saved, $notices, $at);
    rpos_demo_last_receiving($receiving->saved);

    return $id;
}

/** What the last receiving saved (the engine's lines: Order_store::record_receipt wants them) */
function rpos_demo_last_receiving(?array $saved = null): array
{
    static $last = [];
    if ($saved !== null) {
        $last = $saved;
    }

    return $last;
}

/**
 * The supplier order two days before a delivery: what the branch will need until the next one (two weeks' worth,
 * less what is on the shelf); Mark makes it (modules/orders)
 */
function rpos_demo_order(object $db, string $at, int $branch, int $location, string $supplier, string $for): int
{
    $stock = rpos_demo_stock($db, $location);
    $d = rpos_demo_day_index(substr($at, 0, 10));
    $lines = [];
    foreach (RPOS_DEMO_ITEMS as $key => $item) {
        if ($item[4] !== $supplier) {
            continue;
        }
        // Mandalagan's Losartan forgotten from day 30 to 58 (Investigation: selling gaps)
        if ($key === 'losar' && $branch === 2 && $d >= 30 && $d <= 58) {
            continue;
        }
        // Mandalagan's bottled water ordered late in week 6 (Investigation: late stock-in)
        if ($key === 'water500' && $branch === 2 && $d >= 40 && $d <= 45) {
            continue;
        }
        $id = rpos_demo_item_id($db, $key);
        $daily = rpos_demo_daily($db, $id, $location, $at, $key);
        $need = rpos_demo_round_up(16 * $daily - max(0, $stock[$id] ?? 0), $key);
        if (($stock[$id] ?? 0) < 9 * $daily && $need > 0) {
            $lines[] = ['item_id' => $id, 'quantity' => $need * 1000, 'receiving_quantity' => 1000, 'cost_price' => rpos_demo_cost_cents($db, $id)];
        }
    }
    if ($lines === []) {
        return 0;
    }
    (new Order_store($db))->create(['supplier_id' => rpos_demo_supplier_id($db, $supplier), 'location_id' => $location, 'employee_id' => rpos_demo_person($db, 'mark'),
        'comment' => 'For the delivery on ' . date('M j', strtotime($for))], $lines, $at);

    return 1;
}

/** An item's cost in centavos, as the order tables keep it */
function rpos_demo_cost_cents(object $db, int $item_id): int
{
    $cost = (string) $db->value('SELECT cost_price FROM {items} WHERE item_id = :i', ['i' => $item_id]);

    return \Radiance\Pos\Schema::num('items', 'cost_price', $cost)->round(2)->to_scaled(2);
}

/**
 * A delivery: the open order of that supplier for the branch received (the whole order, now and then a line short),
 * the DR number on it, its photo filed within the hour; or, with no order, what the branch needs
 */
function rpos_demo_receive(object $db, string $at, int $branch, int $location, string $supplier, Rpos_seed_dice $dice): int
{
    $order = $db->row("SELECT * FROM {rpos_orders} WHERE supplier_id = :s AND location_id = :l AND status IN ('open', 'sent', 'partial') ORDER BY order_id DESC LIMIT 1",
        ['s' => rpos_demo_supplier_id($db, $supplier), 'l' => $location]);
    $lines = [];
    if ($order !== null) {
        $keys = [];
        foreach (array_keys(RPOS_DEMO_ITEMS) as $k) {
            $keys[rpos_demo_item_id($db, $k)] = $k;
        }
        foreach ((new Order_store($db))->lines((int) $order['order_id']) as $line) {
            $units = intdiv(max(0, (int) $line['ordered'] - (int) $line['received']), 1000);
            if (!isset($keys[(int) $line['item_id']]) || $units <= 0) {
                continue;
            }
            if ($dice->roll(25) === 0) {
                $units = (int) floor($units * 0.6); // the supplier ran short
            }
            $lines[$keys[(int) $line['item_id']]] = [$units, number_format((int) $line['cost_price'] / 100, 2, '.', '')];
        }
    }
    if ($lines === []) {
        return 0;
    }
    $d = rpos_demo_day_index(substr($at, 0, 10));
    // now and then the DR number is not typed in (Investigation: receivings with no DR)
    $reference = $dice->roll(25) === 0 ? '' : 'DR-' . strtoupper($supplier) . '-' . sprintf('%05d', 2000 + $d * 3 + $branch);
    $id = rpos_demo_receiving($db, $at, $location, $supplier, $lines, $reference);
    if ($id === null) {
        return 0;
    }
    if ($order !== null) {
        (new Order_store($db))->record_receipt((int) $order['order_id'], $id, rpos_demo_last_receiving(), $at);
    }
    // the cashier on shift acknowledges the delivery's notice
    rpos_demo_acknowledge($db, $at, $id, $location);
    // the DR's photo, filed by Mark (three in four)
    if ($reference !== '' && $dice->roll(4) !== 0) {
        $total = (int) round((float) $db->value('SELECT SUM(quantity_purchased * item_cost_price / 1000.0) FROM {receivings_items} WHERE receiving_id = :r', ['r' => $id]));
        // filed within the hour, never later than the present (a build or a catch-up stops at now)
        $filed = min((new DateTimeImmutable($at))->modify('+' . (20 + $dice->roll(40)) . ' minutes')->format('Y-m-d H:i:s'), max($at, date('Y-m-d H:i:s')));
        rpos_demo_paper($db, $filed, 'dr', $supplier, $reference, substr($at, 0, 10), '', $total, [], $id);
    }

    return 1;
}

/** The delivery's notices acknowledged by someone of the branch who got them (Notice Board > Acknowledge) */
function rpos_demo_acknowledge(object $db, string $at, int $receiving_id, int $location): void
{
    $notices = new Notice_store($db);
    $when = (new DateTimeImmutable($at))->modify('+' . (15 + $receiving_id % 90) . ' minutes')->format('Y-m-d H:i:s');
    foreach ($db->select('SELECT n.notice_id FROM {notices} n WHERE n.title LIKE :m', ['m' => '%data-receiving-id="' . $receiving_id . '"%']) as $n) {
        foreach ($db->select('SELECT person_id FROM {notice_persons} WHERE notice_id = :n ORDER BY person_id DESC', ['n' => (int) $n['notice_id']]) as $p) {
            if ($notices->acknowledge((int) $n['notice_id'], (int) $p['person_id'], $when) === 'ok') {
                break;
            }
        }
    }
}

/**
 * A supplier paper filed (Supplier papers > Add): a DR photo or a month's statement, the file as an upload is kept
 * (Chat_files), its lines for a statement
 */
function rpos_demo_paper(object $db, string $at, string $kind, string $supplier, string $reference, string $date, string $period_to, int $total, array $lines, ?int $receiving = null): int
{
    if (!function_exists('imagecreatetruecolor')) {
        return 0; // a PHP without GD draws no photo: the paper is left for another day
    }
    $tmp = tempnam(sys_get_temp_dir(), 'rpos-paper');
    $name = ($kind === 'dr' ? $reference : 'Statement ' . $reference) . '.jpg';
    rpos_demo_paper_image($tmp, $kind, RPOS_DEMO_SUPPLIERS[$supplier][0], $reference, $date, $total, $lines, $receiving !== null ? $db->select('SELECT i.name, ri.quantity_purchased, ri.item_cost_price FROM {receivings_items} ri JOIN {items} i ON i.item_id = ri.item_id WHERE ri.receiving_id = :r', ['r' => $receiving]) : []);
    $files = new Chat_files(rpos_demo_tenant_dir() . '/supplier_papers');
    $kept = $files->keep($tmp, $name, (int) filesize($tmp), UPLOAD_ERR_OK, $at);
    @unlink($tmp);
    if (is_string($kept)) {
        throw new RuntimeException("paper $reference not kept: $kept");
    }
    $id = (new Paper_store($db))->add(['kind' => $kind, 'supplier_id' => rpos_demo_supplier_id($db, $supplier), 'reference' => $reference, 'paper_date' => $date, 'period_to' => $period_to,
        'total' => $total, 'note' => '', 'file' => ['path' => $kept['path'], 'name' => $kept['name'], 'mime' => $kept['mime'], 'size' => (int) $kept['size']],
        'added_by' => rpos_demo_person($db, 'mark'), 'added_at' => $at], $lines);
    \Radiance\Activity::log($db, 'papers.added', 'rpos_supplier_papers', (string) $id, ($kind === 'dr' ? 'DR' : 'Statement') . ' ' . $reference . ' · ' . $date, null, null, rpos_demo_person($db, 'mark'));

    return $id;
}

/** The shop's own folder (papers, chat files): RPOS_TENANT_DIR, set by main for the file being written */
function rpos_demo_tenant_dir(): string
{
    return defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir() . '/rpos-demo';
}

/** A photo of the paper: a white page with the supplier's heading and its lines, a little tilted like a phone's picture */
function rpos_demo_paper_image(string $file, string $kind, string $supplier, string $reference, string $date, int $total, array $statement, array $items): void
{
    $w = 900;
    $rows = $kind === 'dr' ? max(1, count($items)) : max(1, count($statement));
    $h = 420 + 34 * $rows;
    $page = imagecreatetruecolor($w, $h);
    imagefill($page, 0, 0, imagecolorallocate($page, 252, 251, 247));
    $ink = imagecolorallocate($page, 30, 41, 59);
    $soft = imagecolorallocate($page, 100, 116, 139);
    $line = imagecolorallocate($page, 203, 213, 225);
    $y = 40;
    imagestring($page, 5, 40, $y, strtoupper($supplier), $ink);
    imagestring($page, 3, 40, $y += 24, 'TIN 000-000-SAMPLE  ·  ' . ($kind === 'dr' ? 'DELIVERY RECEIPT' : 'STATEMENT OF ACCOUNT'), $soft);
    imagestring($page, 4, 40, $y += 40, ($kind === 'dr' ? 'DR No. ' : 'SOA No. ') . $reference, $ink);
    imagestring($page, 4, 560, $y, 'Date: ' . date('m/d/Y', strtotime($date)), $ink);
    imagestring($page, 4, 40, $y += 28, 'Deliver to: Radiance Demo Pharmacy', $ink);
    imageline($page, 40, $y += 34, $w - 40, $y, $line);
    if ($kind === 'dr') {
        foreach ($items as $item) {
            imagestring($page, 4, 40, $y += 34, mb_strimwidth((string) $item['name'], 0, 52, '…'), $ink);
            imagestring($page, 4, 560, $y, number_format((int) $item['quantity_purchased'] / 1000) . ' x ' . number_format((float) $item['item_cost_price'] / 100, 2), $ink);
        }
    } else {
        foreach ($statement as $l) {
            imagestring($page, 4, 40, $y += 34, $l['reference'] . '   ' . date('m/d/Y', strtotime($l['date'])), $ink);
            imagestring($page, 4, 640, $y, number_format($l['amount'] / 100, 2), $ink);
        }
    }
    imageline($page, 40, $y += 40, $w - 40, $y, $line);
    imagestring($page, 5, 520, $y += 18, 'TOTAL  PHP ' . number_format($total / 100, 2), $ink);
    imagestring($page, 3, 40, $y += 60, 'Received by: ____________________   (SAMPLE document)', $soft);
    $tilted = imagerotate($page, ($total % 5) - 2, imagecolorallocate($page, 120, 113, 108));
    imagejpeg($tilted ?: $page, $file, 82);
}

/** The month's statements from the suppliers (filed on the 2nd): one line per DR; one supplier bills a DR the shop never received */
function rpos_demo_statements(object $db, string $at): int
{
    $to = (new DateTimeImmutable(substr($at, 0, 8) . '01'))->modify('-1 day');
    $from = $to->format('Y-m-01');
    $made = 0;
    foreach (array_keys(RPOS_DEMO_SUPPLIERS) as $supplier) {
        $lines = [];
        foreach ($db->select("SELECT r.reference, substr(r.receiving_time, 1, 10) AS day, (SELECT SUM(quantity_purchased * item_cost_price / 1000.0) FROM {receivings_items} ri WHERE ri.receiving_id = r.receiving_id) AS amount"
            . " FROM {receivings} r WHERE r.supplier_id = :s AND r.receiving_time >= :f AND r.receiving_time < :t AND COALESCE(r.reference, '') <> '' ORDER BY r.receiving_time",
            ['s' => rpos_demo_supplier_id($db, $supplier), 'f' => $from, 't' => $to->modify('+1 day')->format('Y-m-d')]) as $row) {
            if ((float) $row['amount'] > 0) {
                $lines[] = ['reference' => (string) $row['reference'], 'date' => (string) $row['day'], 'amount' => (int) round((float) $row['amount'])];
            }
        }
        if ($lines === []) {
            continue;
        }
        if ($supplier === 'gfg' && $to->format('m') === '09') {
            $lines[] = ['reference' => 'DR-GFG-09999', 'date' => $to->format('Y-m-d'), 'amount' => 184500];
        }
        $total = array_sum(array_column($lines, 'amount'));
        rpos_demo_paper($db, $at, 'statement', $supplier, 'SOA-' . strtoupper($supplier) . '-' . $to->format('Ym'), $to->format('Y-m-d'), $to->format('Y-m-d'), $total, $lines);
        $made++;
    }

    return $made;
}

/** Thursday: what Mandalagan is short of, moved from Lacson (Receivings > Requisition) */
function rpos_demo_transfer(object $db, string $at, array $locations, Rpos_seed_dice $dice): int
{
    $from = rpos_demo_stock($db, $locations[1]);
    $to = rpos_demo_stock($db, $locations[2]);
    $store = new SqliteStore($db);
    $receiving = new Receiving($store, rpos_demo_person($db, 'mark'), new DateTimeImmutable($at));
    $receiving->location = $locations[1];
    $receiving->index();
    $receiving->change_mode('requisition');
    $receiving->destination = $locations[2];
    $moved = 0;
    $d = rpos_demo_day_index(substr($at, 0, 10));
    foreach (RPOS_DEMO_ITEMS as $key => $item) {
        $id = rpos_demo_item_id($db, $key);
        $daily = rpos_demo_daily($db, $id, $locations[2], $at, $key);
        if ($key === 'losar' && $d >= 30 && $d <= 58) {
            continue; // nobody noticed Mandalagan had none (the selling gap above)
        }
        if (($to[$id] ?? 0) < 4 * $daily && ($from[$id] ?? 0) > 25 * $daily && $moved < 6) {
            $receiving->add_item_id($id, Num::int(rpos_demo_round_up(7 * $daily, $key)), Num::int(1));
            $moved++;
        }
    }
    if ($moved === 0) {
        return 0;
    }
    $page = $receiving->requisition_complete();
    $id = (int) substr((string) ($page['receiving_id'] ?? 'RECV -1'), 5);
    if ($id > 0) {
        $data = new Receivings_store($db);
        $notices = Receivings_rules::notices($receiving->saved, $id, (defined('BASE_URL') ? BASE_URL : '') . 'receivings/receipt/' . $id,
            static fn (Num $n): string => '₱' . Bir_format::amount($n->round(2)->to_scaled(2)), $data->location_names());
        $data->after_save($id, $receiving->saved, $notices, $at);
        rpos_demo_acknowledge($db, $at, $id, $locations[2]);
    }

    return $id > 0 ? 1 : 0;
}

/** Near-expiry stock sent back to its supplier (Receivings > Return) */
function rpos_demo_return_supplier(object $db, string $at, int $location, string $supplier, Rpos_seed_dice $dice): int
{
    $stock = rpos_demo_stock($db, $location);
    $lines = [];
    foreach (RPOS_DEMO_ITEMS as $key => $item) {
        $id = rpos_demo_item_id($db, $key);
        if ($item[4] === $supplier && ($stock[$id] ?? 0) > 40 && count($lines) < 2 && $dice->roll(3) === 0) {
            $lines[$key] = [-rpos_demo_round_up(($stock[$id] ?? 0) * 0.1, $key), number_format(rpos_demo_cost_cents($db, $id) / 100, 2, '.', '')];
        }
    }
    if ($lines === []) {
        return 0;
    }

    return rpos_demo_receiving($db, $at, $location, $supplier, $lines, 'RTS-' . strtoupper($supplier) . '-' . substr(str_replace('-', '', $at), 0, 6), 'Near expiry, returned for credit', 'return') !== null ? 1 : 0;
}

/** The month's count after closing: a few differences found and corrected (Items > Update stock), with what was found */
function rpos_demo_count(object $db, string $at, int $branch, int $location, Rpos_seed_dice $dice): int
{
    $store = new Item_store($db, rpos_demo_person($db, 'mark'));
    $_SESSION['rpos_person_id'] = rpos_demo_person($db, 'mark');
    $keys = array_keys(RPOS_DEMO_ITEMS);
    $made = 0;
    $found = ['2 damaged boxes', 'expired, pulled from the shelf', 'count was higher than the system', 'broken bottle', 'found in the stockroom'];
    // each one's reason (#199, Stock_reasons): what was found over is Over, the rest Expired / damaged
    $reasons = ['2 damaged boxes' => 'expired', 'expired, pulled from the shelf' => 'expired', 'count was higher than the system' => 'over', 'broken bottle' => 'expired', 'found in the stockroom' => 'over'];
    for ($i = 0, $n = 3 + $dice->roll(4); $i < $n; $i++) {
        $key = $keys[$dice->roll(count($keys))];
        $what = $found[$dice->roll(count($found))];
        $change = str_contains($what, 'higher') || str_contains($what, 'found') ? '+' . (1 + $dice->roll(4)) : '-' . (1 + $dice->roll(3));
        if ($store->adjust(rpos_demo_item_id($db, $key), $location, $change, $reasons[$what], 'Physical count ' . date('M j', strtotime($at)) . ': ' . $what) !== null) {
            $made++;
        }
    }

    return $made;
}

/** Day 39: one delivery typed in as three one-line receivings (Investigation: split receivings) */
function rpos_demo_split_receiving(object $db, string $at, int $location, string $supplier): int
{
    $made = 0;
    foreach (['vitc' => 100, 'multi' => 60, 'vitb' => 60] as $key => $units) {
        $time = (new DateTimeImmutable($at))->modify('+' . (4 * $made) . ' minutes')->format('Y-m-d H:i:s');
        $made += rpos_demo_receiving($db, $time, $location, $supplier, [$key => [$units, RPOS_DEMO_ITEMS[$key][3]]], 'DR-INS-' . sprintf('%05d', 7100 + $made)) !== null ? 1 : 0;
    }

    return $made;
}

/** One item received at a cost (day 52: a box's cost typed as one piece's; day 55: corrected) */
function rpos_demo_receive_one(object $db, string $at, int $location, string $key, string $cost, int $units): int
{
    return rpos_demo_receiving($db, $at, $location, RPOS_DEMO_ITEMS[$key][4], [$key => [$units * 10, $cost]], 'DR-INS-' . sprintf('%05d', 7200 + $units)) !== null ? 1 : 0;
}

/** New shelf prices, saved through the item form (the price change goes to the activity log and a notice) */
function rpos_demo_price_change(object $db, string $at, array $prices): int
{
    $rose = rpos_demo_person($db, 'rose');
    $_SESSION['rpos_person_id'] = $rose;
    $store = new Item_store($db, $rose);
    $made = 0;
    foreach ($prices as $key => $price) {
        $id = rpos_demo_item_id($db, $key);
        $row = $store->item($id);
        $post = rpos_demo_item_post($key, RPOS_DEMO_ITEMS[$key], (int) $row['tax_category_id'], $price, number_format(rpos_demo_cost_cents($db, $id) / 100, 2, '.', ''));
        $post['supplier_id'] = (string) $row['supplier_id'];
        $ctx = rpos_demo_item_ctx($db, $store, $row, []);
        $parsed = Item_rules::parse_item($post, $ctx);
        if ($parsed['errors'] !== []) {
            throw new RuntimeException("price of $key refused: " . json_encode($parsed['errors']));
        }
        $old = \Radiance\Pos\Schema::num('items', 'unit_price', (string) $row['unit_price'])->round(2)->to_scaled(2);
        $store->save($id, $parsed, $ctx['locations'], null, ['destination_tax' => true, 'comment' => '', 'picture' => null, 'remove_picture' => false]);
        $store->announce_price($id, (string) $row['name'], $old, (int) round((float) $price * 100), $at);
        $made++;
    }

    return $made;
}

// ---- money and people: expenses, gift cards, the VAT-exempt review, notices, chat, the certification

/** An expense category of RPOS_DEMO_EXPENSE_CATEGORIES: its id */
function rpos_demo_expense_category(object $db, string $key): int
{
    return (int) $db->value('SELECT expense_category_id FROM {expense_categories} WHERE category_name = :n', ['n' => RPOS_DEMO_EXPENSE_CATEGORIES[$key][0]]);
}

/**
 * An expense as the expense form saves it; paid from the drawer by the cashier on shift ($e[5] 'cashier': it leaves that
 * branch's drawer, #165) or by the manager (no drawer); for the branch it was paid at (#211), or $location_id: a
 * recurring expense's own (null: the whole shop's)
 * @param int|null|false $location_id false: the branch's own location
 * @return int the expense id
 */
function rpos_demo_expense(object $db, string $at, int $branch, array $e, ?string $description_full = null, int|null|false $location_id = false, ?int $wallet_id = null): int
{
    [$category, $amount, $taxed, $payment, $description] = $e;
    $by = ($e[5] ?? 'rose') === 'cashier' ? rpos_demo_cashiers(substr($at, 0, 10), $branch)[0] : (string) ($e[5] ?? 'rose');
    $store = new Expense_store($db);
    $category_id = rpos_demo_expense_category($db, $category);
    $format = \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A');
    $parsed = Expense_rules::parse([
        'date' => date($format, strtotime($at)), 'amount' => number_format($amount, 2, '.', ''), 'tax_amount' => $taxed ? number_format($amount * 12 / 112, 2, '.', '') : '0.00',
        'payment_type' => $payment, 'expense_category_id' => (string) $category_id, 'supplier_id' => '', 'supplier_tax_code' => '',
        'description' => $description_full ?? $description . ' (' . RPOS_DEMO_BRANCHES[$branch]['name'] . ')', 'employee_id' => (string) rpos_demo_person($db, $by),
        'location_id' => $location_id === false ? (string) rpos_demo_locations($db)[$branch] : ($location_id === null ? '' : (string) $location_id),
    ], ['existing' => null, 'date_format' => $format, 'payment_options' => ['Cash' => 'Cash', 'GCash' => 'GCash'], 'category' => fn (int $id): ?array => $store->category($id),
        'supplier' => fn (int $id): ?array => $store->supplier($id), 'employee' => fn (int $id): ?array => $store->employee($id), 'location' => fn (int $id): bool => $store->branch($id)]);
    if ($parsed['errors'] !== []) {
        throw new RuntimeException("expense at $at refused: " . json_encode($parsed['errors']));
    }
    if ($wallet_id !== null) {
        $parsed['expense']['wallet_id'] = $wallet_id;
    }
    return $store->save(null, $parsed['expense']);
}

/**
 * A recurring expense's due day dealt with from its reminder (Expenses > Expenses due, #167): recorded with the real
 * amount (a bill's own; the suggested one otherwise), or skipped (Mandalagan's water in September: the landlord paid it)
 */
function rpos_demo_due_record(object $db, string $at, int $branch, string $key, string $due): int
{
    [$category, $what, $amount, $payment] = RPOS_DEMO_RECURRING[$key];
    $schedules = new Expense_schedules($db);
    $schedule_id = (int) $db->value('SELECT schedule_id FROM {rpos_expense_schedules} WHERE description = :d', ['d' => $what]);
    $rose = rpos_demo_person($db, 'rose');
    if ($schedule_id === 0 || !$schedules->is_due($schedule_id, $due, substr($at, 0, 10))) {
        return 0;
    }
    if ($key === 'water2' && substr($due, 0, 7) === '2026-09') {
        $schedules->mark($schedule_id, $due, null, $rose, $at);

        return 1;
    }
    $dice = rpos_demo_dice("bill|$key|$due");
    $big = $branch === 1 ? 1.0 : 0.62;
    $pesos = match ($category) {
        'power' => (int) round((14000 + $dice->roll(4000)) * $big),
        'water' => (int) round((1100 + $dice->roll(300)) * $big),
        default => $amount,
    };
    // the recurring expense's branch passed on (#211; the whole shop's for a shop-wide one)
    $schedule = (array) $schedules->get($schedule_id);
    // the fiber internet is paid from the Lacson GCash while e-wallets are on (#212: "Paid from wallet")
    $wallet = $key === 'net' ? rpos_demo_wallet($db, rpos_demo_locations($db)[RPOS_DEMO_WALLET['branch']]) : null;
    $id = rpos_demo_expense($db, $at, $branch, [$category, $pesos, in_array($category, ['power', 'net'], true), $payment, $what, 'rose'],
        Expense_schedules::expense_description($schedule, $due), isset($schedule['location_id']) ? (int) $schedule['location_id'] : null, $wallet !== null ? (int) $wallet['wallet_id'] : null);
    $schedules->mark($schedule_id, $due, $id, $rose, $at);

    return 1;
}

/** Gift cards made in Gift Cards (the series' next number), for a suki or over the counter (no customer) */
function rpos_demo_giftcards(object $db, string $at, array $cards): int
{
    $store = new Giftcard_store($db);
    $made = 0;
    foreach ($cards as [$customer, $centavos]) {
        $number = $store->next_number();
        $parsed = Giftcard_rules::parse(['giftcard_number' => $number, 'giftcard_amount' => number_format($centavos / 100, 2, '.', ''), 'person_id' => $customer === null ? '' : (string) rpos_demo_customer_id($db, $customer),
            'person_name' => ''], ['existing' => null, 'numbering' => 'series', 'customer' => static fn (int $id): ?array => $db->row('SELECT * FROM {customers} WHERE person_id = :p', ['p' => $id]),
            'number_taken' => static fn (string $n): bool => $db->value('SELECT 1 FROM {giftcards} WHERE giftcard_number = :n', ['n' => $n]) !== null]);
        if ($parsed['errors'] !== []) {
            throw new RuntimeException('gift card refused: ' . json_encode($parsed['errors']));
        }
        $store->save(null, $parsed['card'], $at, static fn (): string => $number);
        $made++;
    }

    return $made;
}

/** Day 31: the owner takes the VAT-exempt suggestion (#101) for four maintenance medicines; Rosuvastatin left for later */
function rpos_demo_vat_exempt(object $db, string $at): int
{
    $store = new Vat_exempt_store($db, rpos_seed_config($db), 2);
    $store->apply([rpos_demo_item_id($db, 'metop'), rpos_demo_item_id($db, 'simva')], Vat_exempt_store::KEEP);
    $store->apply([rpos_demo_item_id($db, 'glicl'), rpos_demo_item_id($db, 'telmi')], Vat_exempt_store::LOWER);

    return 4;
}

/** An announcement on the Notice Board to everyone, read by those on shift (seen), then acknowledged by some */
function rpos_demo_notice(object $db, string $at, int $i): int
{
    [, $title, $message, $from] = RPOS_DEMO_NOTICES[$i];
    $everyone = array_map('intval', array_column($db->select('SELECT person_id FROM {employees} WHERE deleted = 0 AND person_id > 1'), 'person_id'));
    $author = rpos_demo_person($db, $from);
    $_SESSION['rpos_person_id'] = $author;
    (new Notice_store($db))->save(null, ['category' => 'MEMO', 'title' => $title, 'message' => $message, 'stock_location' => Notice_store::ALL], $everyone, $author, $at);

    return 1;
}

/**
 * A chat line: to a branch's channel or one person; "@Name" tells that person (#69); the others read it within the hour
 */
function rpos_demo_chat(object $db, string $at, int $i, array $locations): int
{
    [, , $from, $to, $text] = RPOS_DEMO_CHAT[$i];
    $chat = new Chat_store($db);
    $me = rpos_demo_person($db, $from);
    $thread = str_starts_with($to, 'branch:') ? $chat->branch($me, $locations[(int) substr($to, 7)], $at) : $chat->direct($me, rpos_demo_person($db, $to), $at);
    if ($thread === null) {
        throw new RuntimeException("chat line $i: no conversation for $from to $to");
    }
    $people = [];
    foreach (RPOS_DEMO_PEOPLE as $key => $p) {
        if (str_contains($text, '@' . $p[0] . ' ' . $p[1])) {
            $people[] = rpos_demo_person($db, $key);
        }
    }
    $files = [];
    // Mark's order list and the September count sheet go as files (rpos_chat_files)
    if (str_contains($text, 'supplier order for Visayas') || str_contains($text, 'count sheets')) {
        $tmp = tempnam(sys_get_temp_dir(), 'rpos-chat');
        file_put_contents($tmp, "Item,Lacson,Mandalagan\n" . implode("\n", array_map(static fn (array $item): string => '"' . $item[0] . '",' . (10 + crc32($item[0]) % 40) . ',' . (5 + crc32($item[1] . $item[0]) % 25), array_slice(RPOS_DEMO_ITEMS, 0, 25))) . "\n");
        $kept = (new Chat_files(rpos_demo_tenant_dir() . '/chat_files'))->keep($tmp, str_contains($text, 'count') ? 'Count sheet Lacson.csv' : 'VMD order.csv', (int) filesize($tmp), UPLOAD_ERR_OK, $at);
        @unlink($tmp);
        if (is_array($kept)) {
            $files[] = $kept;
        }
    }
    // a record shared in the line (#62: the item asked about, the delivery that came in)
    $mentions = [];
    $share = match (true) {
        str_contains($text, 'Losartan stock') => 'item:' . rpos_demo_item_id($db, 'losar'),
        str_contains($text, 'out of Bottled Water') => 'item:' . rpos_demo_item_id($db, 'water500'),
        str_contains($text, 'BP monitor') => 'item:' . rpos_demo_item_id($db, 'bpmon'),
        str_contains($text, 'Golden Fields delivery') => 'receiving:' . (int) $db->value('SELECT MAX(receiving_id) FROM {receivings} WHERE supplier_id = :s', ['s' => rpos_demo_supplier_id($db, 'gfg')]),
        default => null,
    };
    if ($share !== null && !str_ends_with($share, ':0')) {
        $cards = (new Chat_mentions($db))->resolve([$share], (new Chat_mentions($db))->can($me));
        $mentions = is_array($cards) ? $cards : [];
    }
    $sent = $chat->send($thread, $me, $text, $at, $files, $mentions, $people);
    if (!is_array($sent)) {
        throw new RuntimeException("chat line $i refused: $sent");
    }
    foreach ($chat->members($thread) as $member) {
        $id = (int) (is_array($member) ? ($member['person_id'] ?? 0) : $member);
        if ($id !== $me && $id > 1) {
            $chat->read_up_to((int) $thread['thread_id'], $id, (int) $sent['message_id']);
        }
    }
    (new Chat_presence($db))->touch($me, $at);

    return 1;
}

/** A tutorial of the person's role watched to the end (the player tells certification/watched): the $d['i']th of them */
function rpos_demo_watch(object $db, string $at, array $d): int
{
    $person = rpos_demo_person($db, $d['who']);
    $required = \Radiance\Certification::roles($db, $person)[$d['role']] ?? [];
    if (!isset($required[$d['i']])) {
        return 0;
    }
    \Radiance\Certification::mark_watched($db, $person, $required[$d['i']], $at);

    return 1;
}

/** A tutorial of the person's role stopped partway (the player saves the place, #224): the $d['i']th, at $d['seconds'] */
function rpos_demo_watch_part(object $db, string $at, array $d): int
{
    $person = rpos_demo_person($db, $d['who']);
    $required = \Radiance\Certification::roles($db, $person)[$d['role']] ?? [];
    if (!isset($required[$d['i']])) {
        return 0;
    }
    \Radiance\Tutorials::save_progress($db, $person, $required[$d['i']], (float) $d['seconds'], $at);

    return 1;
}

/** The exam taken: $d['score'] of 10 right (8 to pass) */
function rpos_demo_exam(object $db, string $at, array $d): int
{
    $person = rpos_demo_person($db, $d['who']);
    $dice = rpos_demo_dice("exam|$at|{$d['who']}");
    $shuffle = static function (array $list) use ($dice): array {
        for ($i = count($list) - 1; $i > 0; $i--) {
            $j = $dice->roll($i + 1);
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        }

        return $list;
    };
    $status = \Radiance\Certification::status($db, $person, $d['role'], $at);
    if (!$status['can_take'] && $status['open_attempt'] === null) {
        return 0;
    }
    $attempt = $status['open_attempt'] ?? \Radiance\Certification::start($db, $person, $d['role'], $at, $shuffle);
    [, $paper] = \Radiance\Certification::attempt($db, $attempt);
    $answers = [];
    foreach ($paper as $n => [$q, $order]) {
        $right = (int) array_search((int) $q['answer'], $order, true);
        $answers[(string) $q['id']] = (string) ($n < $d['score'] ? $right : ($right + 1) % 4);
    }
    $done = (new DateTimeImmutable($at))->modify('+' . (9 + $dice->roll(8)) . ' minutes')->format('Y-m-d H:i:s');
    \Radiance\Certification::finish($db, $person, $attempt, $answers, $done);

    return 1;
}

// ---------------------------------------------------------------------------------------------------------------------
// After the days: the reports' tables, the check, the install on the host
// ---------------------------------------------------------------------------------------------------------------------

/** The BIR days counted (Bir_days, as a BIR page does on reading) and the roll-ups (bin/rpos-report, as the nightly cron) */
function rpos_demo_after(object $db, string $file, string $repo): array
{
    $out = [];
    $config = rpos_seed_config($db);
    $sales = new Bir_sales($db, $config);
    $sales->today = date('Y-m-d');
    foreach (array_keys(rpos_demo_locations($db)) as $n) {
        $sales->accumulated(date('Y-m-d'), rpos_demo_locations($db)[$n]);
    }
    $sales->accumulated(date('Y-m-d'));
    $bin = $repo . '/bin/rpos-report';
    if (is_file($bin) && is_executable($bin)) {
        exec(escapeshellarg($bin) . ' rollup --db ' . escapeshellarg($file) . ' 2>&1', $lines, $code);
        $out['rollup'] = $code === 0 ? 'done' : 'failed: ' . implode(' ', array_slice($lines, -3));
    } else {
        $out['rollup'] = 'skipped (no bin/rpos-report here; the nightly cron rolls it up)';
    }

    return $out;
}

/**
 * Every table and its rows: [table => count]; the empty ones not EMPTY_BY_DESIGN are the problems; and the times
 * written after $now (a moment not lived yet: the clock was not set, Rpos_demo_clock), table.column => how many
 * @return array{counts: array<string, int>, empty: list<string>, future: array<string, int>}
 */
function rpos_demo_check(object $db, ?string $now = null): array
{
    $now ??= date('Y-m-d H:i:s');
    $counts = [];
    $empty = [];
    $future = [];
    foreach ($db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
        $table = (string) $row['name'];
        $quoted = '"' . str_replace('"', '""', $table) . '"';
        $counts[$table] = (int) $db->value('SELECT COUNT(*) FROM ' . $quoted);
        if ($counts[$table] === 0 && !isset(RPOS_DEMO_EMPTY_BY_DESIGN[$table])) {
            $empty[] = $table;
        }
        foreach ($db->select('PRAGMA table_info(' . $quoted . ')') as $col) {
            $name = (string) $col['name'];
            if ($counts[$table] > 0 && preg_match('/(^|_)(at|time|date)$|_time$|_date$|^date|time$|_at$/', $name) === 1) {
                $n = (int) $db->value('SELECT COUNT(*) FROM ' . $quoted . ' WHERE "' . $name . '" > :now AND "' . $name . "\" GLOB '[12][0-9][0-9][0-9]-[01][0-9]-[0-3][0-9]*'", ['now' => $now]);
                if ($n > 0) {
                    $future[$table . '.' . $name] = $n;
                }
            }
        }
    }

    return ['counts' => $counts, 'empty' => $empty, 'future' => $future];
}

/**
 * On the host: the built file becomes the demo's. The demo's current file is checkpointed and kept beside it
 * (pos.sqlite.before-seed-<time>); the mail settings come from it (the shown sign-ins get DEMO_PASSWORD, #169); the built papers and chat
 * files are moved into the shop's folder
 */
function rpos_demo_install(string $built_dir, string $shop_dir): array
{
    $built = $built_dir . '/pos.sqlite';
    $live = $shop_dir . '/pos.sqlite';
    if (!is_file($built) || !is_file($live)) {
        throw new Rpos_demo_refusal("--install needs $built and $live");
    }
    $new = rpos_demo_connect($built, false);
    if (!rpos_demo_is_seeded($new)) {
        throw new Rpos_demo_refusal("$built is not a demo made by this tool");
    }
    $old = new PDO('sqlite:' . $live, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $old->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $mail = [];
    foreach ($old->query("SELECT key, value FROM app_config WHERE key IN ('protocol', 'mailpath', 'smtp_host', 'smtp_user', 'smtp_pass', 'smtp_port', 'smtp_timeout', 'smtp_crypto', 'email')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mail[(string) $row['key']] = (string) $row['value'];
    }
    $old = null;
    // the shown sign-ins get the demo's one public password (#169: the owner's own admin is the public Owner, the demo
    // keeps no private password); the mail settings stay (no mail leaves the demo anyway, core/Demo)
    $env = \Radiance\Env::load($shop_dir . '/.env');
    if (\Radiance\Demo::password($env) !== '') {
        rpos_demo_public_signins($new, $env);
    }
    $new->transaction(static function (object $db) use ($mail): void {
        foreach ($mail as $key => $value) {
            $db->exec('INSERT INTO {app_config} (`key`, `value`) VALUES (:k, :v) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`', ['k' => $key, 'v' => $value]);
        }
    });
    $new->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $new = null;
    $kept = $live . '.before-seed-' . date('Ymd-His');
    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file($live . $suffix)) {
            rename($live . $suffix, $kept . $suffix);
        }
    }
    rename($built, $live);
    // the seeded copy the hourly reset starts from (#169), made before any visitor sees the shop
    if (!is_file($shop_dir . '/pristine.sqlite')) {
        $copy = rpos_demo_connect($live, false);
        $copy->exec('VACUUM INTO ' . $copy->pdo()->quote($shop_dir . '/pristine.sqlite'));
        $copy = null;
    }
    foreach (['supplier_papers', 'chat_files'] as $folder) {
        if (is_dir($built_dir . '/' . $folder)) {
            if (is_dir($shop_dir . '/' . $folder)) {
                rename($shop_dir . '/' . $folder, $kept . '-' . $folder);
            }
            rename($built_dir . '/' . $folder, $shop_dir . '/' . $folder);
        }
    }

    return ['kept' => $kept, 'file' => $live];
}

/** The demo's shown sign-ins (core/Demo: DEMO_SIGNIN) set to their one public password (DEMO_PASSWORD) */
function rpos_demo_public_signins(object $db, array $env): int
{
    $password = \Radiance\Demo::password($env);
    if ($password === '') {
        throw new Rpos_demo_refusal('the demo .env has no DEMO_PASSWORD: the shown sign-ins would have none');
    }
    $done = 0;
    foreach (\Radiance\Demo::signins($env) as $signin) {
        $row = $db->row('SELECT person_id, password FROM {employees} WHERE username = :u AND deleted = 0', ['u' => $signin['username']]);
        if ($row !== null && !password_verify($password, (string) $row['password'])) {
            $db->update('employees', ['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2], 'person_id = :id', ['id' => (int) $row['person_id']]);
            $done++;
        }
    }

    return $done;
}

/**
 * The hourly reset (#169): the seeded copy lived on to $until, then a fresh copy of it in place of the visitors' file.
 * The papers' and chat's files stay where they are (the demo takes no upload and removes none, core/Demo).
 */
function rpos_demo_reset(string $shop_dir, string $until): array
{
    $live = $shop_dir . '/pos.sqlite';
    $pristine = $shop_dir . '/pristine.sqlite';
    $env = \Radiance\Env::load($shop_dir . '/.env');
    if (strtolower((string) ($env['ENV'] ?? '')) !== 'demo') {
        throw new Rpos_demo_refusal("$shop_dir/.env is not ENV=demo: only the demo shop is reset");
    }
    if (!is_file($pristine)) {
        // the first reset: the shop as it was just installed is the seeded copy
        $db = rpos_demo_connect($live, false);
        if (!rpos_demo_is_seeded($db)) {
            throw new Rpos_demo_refusal("$live was not made by tools/seed-demo.php: never reset");
        }
        $db->exec('VACUUM INTO ' . $db->pdo()->quote($pristine));
        $db = null;
    }
    $db = rpos_demo_connect($pristine, false);
    if (!rpos_demo_is_seeded($db)) {
        throw new Rpos_demo_refusal("$pristine was not made by tools/seed-demo.php");
    }
    // the seeded copy up to this release's migrations first (a release migrates the visitors' file, not this one):
    // else the reset would put back a file without the newer tables, and the newer events could not be lived
    rpos_migrate($db->pdo(), dirname(__DIR__) . '/migrations');
    rpos_demo_boot($db);
    rpos_demo_clock_on($db);
    rpos_demo_expense_branches($db);
    rpos_demo_ewallets_on($db);
    $made = rpos_demo_live($db, $until);
    $signins = rpos_demo_public_signins($db, $env);
    $next = $live . '.next-' . getmypid();
    $db->exec('VACUUM INTO ' . $db->pdo()->quote($next));
    $db = null;
    // a moment with the shop closed (503), so nothing writes the visitors' file while it goes
    $marker = $shop_dir . '/' . \Radiance\Demo::RESETTING;
    touch($marker);
    try {
        usleep(1500000);
        // the visitors' copy is not kept (the owner's dialog): its WAL first, so no other file ever shares it
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($live . $suffix)) {
                unlink($live . $suffix);
            }
        }
        if (!rename($next, $live)) {
            throw new RuntimeException("could not put $next in place");
        }
    } finally {
        @unlink($marker);
    }
    // the visitors' devices went with their file: the admin's status file says what the new one has (#343)
    try {
        $count = new PDO('sqlite:' . $live, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        \Radiance\ShopStatus::write(\Radiance\ShopMode::home($shop_dir), basename($shop_dir), \Radiance\Sync\Devices::paired($count, ''), time());
        $count = null;
    } catch (Throwable $e) {
        fwrite(STDERR, 'run/status not written after the reset: ' . $e->getMessage() . "\n");
    }

    return ['made' => $made, 'signins_set' => $signins];
}

function rpos_demo_main(array $argv): int
{
    $repo = dirname(__DIR__);
    $o = rpos_demo_options($argv);
    date_default_timezone_set('Asia/Manila'); // the shop's time, before "now" is read
    $home = (string) (getenv('RPOS_HOME') ?: (getenv('HOME') . '/radiance-pos'));
    try {
        if (isset($o['check'])) {
            $target = rpos_demo_target($o + ['yes' => true], $home, $repo);
            $result = rpos_demo_check(rpos_demo_connect($target['file'], false));
            foreach ($result['counts'] as $table => $n) {
                printf("%-34s %8d%s\n", $table, $n, $n === 0 ? (isset(RPOS_DEMO_EMPTY_BY_DESIGN[$table]) ? '   empty by design: ' . RPOS_DEMO_EMPTY_BY_DESIGN[$table] : '   EMPTY') : '');
            }
            echo $result['empty'] === [] ? "every table has rows\n" : 'EMPTY: ' . implode(', ', $result['empty']) . "\n";
            echo $result['future'] === [] ? "no time after now\n" : 'AFTER NOW: ' . json_encode($result['future']) . "\n";

            return $result['empty'] === [] && $result['future'] === [] ? 0 : 3;
        }
        if (!isset($o['yes'])) {
            throw new Rpos_demo_refusal('add --yes: this writes a demo shop');
        }
        $until = (string) ($o['until'] ?? date('Y-m-d H:i:s'));
        $started = microtime(true);
        $progress = static function (string $day, array $made) use ($started): void {
            if (substr($day, 8, 2) === '01' || substr($day, 8, 2) === '15') {
                fprintf(STDERR, "%s  %ds  %d sales\n", $day, (int) (microtime(true) - $started), $made['sale'] ?? 0);
            }
        };
        if (isset($o['build'])) {
            $dir = rpos_demo_build_dir((string) $o['build'], $repo);
            define('RPOS_TENANT_DIR', $dir);
            $built = rpos_demo_build($dir, $repo, (string) ($o['start'] ?? RPOS_DEMO_START));
            $made = rpos_demo_live($built['db'], $until, $progress);
            \RposConfig\Store::save_config($built['db'], [RPOS_DEMO_MARKER => 'built ' . date('Y-m-d H:i:s') . ' from ' . RPOS_DEMO_START]);
            $after = rpos_demo_after($built['db'], $built['file'], $repo);
            $built['db']->pdo()->exec('PRAGMA synchronous = FULL');
            $built['db']->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $integrity = $built['db']->value('PRAGMA integrity_check');
            echo json_encode(['built' => $built['file'], 'until' => $until, 'made' => $made, 'after' => $after, 'integrity' => $integrity, 'seconds' => (int) (microtime(true) - $started)], JSON_PRETTY_PRINT) . "\n";

            return $integrity === 'ok' ? 0 : 1;
        }
        if (isset($o['install'])) {
            if (($o['shop'] ?? null) !== 'demo') {
                throw new Rpos_demo_refusal('--install is for --shop demo only');
            }
            $installed = rpos_demo_install(rtrim((string) $o['install'], '/'), rtrim($home, '/') . '/tenants/demo');
            echo 'installed; the old file kept as ' . $installed['kept'] . "\n";
            $o['catch-up'] = true;
        }
        if (isset($o['reset'])) {
            if (($o['shop'] ?? null) !== 'demo') {
                throw new Rpos_demo_refusal('--reset is for --shop demo only');
            }
            $dir = rtrim($home, '/') . '/tenants/demo';
            define('RPOS_TENANT_DIR', $dir);
            $result = rpos_demo_reset($dir, $until);
            echo json_encode(['reset' => 'demo', 'until' => $until] + $result + ['seconds' => (int) (microtime(true) - $started)]) . "\n";

            return 0;
        }
        if (isset($o['catch-up'])) {
            $target = rpos_demo_target($o, $home, $repo);
            define('RPOS_TENANT_DIR', $target['dir']);
            $db = rpos_demo_connect($target['file'], false);
            if (!rpos_demo_is_seeded($db)) {
                throw new Rpos_demo_refusal($target['file'] . ' was not made by tools/seed-demo.php (no ' . RPOS_DEMO_MARKER . '): never lived on');
            }
            rpos_demo_boot($db);
            rpos_demo_clock_on($db);
            rpos_demo_expense_branches($db);
            rpos_demo_ewallets_on($db);
            $made = rpos_demo_live($db, $until, $progress);
            echo json_encode(['caught_up' => $target['slug'], 'until' => $until, 'made' => $made, 'seconds' => (int) (microtime(true) - $started)]) . "\n";

            return 0;
        }
        throw new Rpos_demo_refusal('give --build <dir>, --catch-up, --install <dir> or --check');
    } catch (Rpos_demo_refusal | Rpos_seed_refusal $e) {
        fwrite(STDERR, 'seed-demo: refused: ' . $e->getMessage() . "\n");

        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, 'seed-demo: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");

        return 1;
    }
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_demo_main($_SERVER['argv']));
}

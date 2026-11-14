#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * dev/sync-e2e.php: the local POS v3 side of the sync's end-to-end tests (radiance-pos-apps#6, P2.4; the apps' Rust and
 * C# tests run `php -S 127.0.0.1:<port> dev/router.php` and call this for what a person does in the browser). Local
 * only: it works on dev/tenants/<slug> alone, refuses a shop whose .env is not ENV=local, and never touches a real shop.
 *
 *   php dev/sync-e2e.php make-shop <slug> [port]      a new shop (VAT 12% by jurisdiction, three items with stock at the
 *                                                     branch, the owner manager / manager-password, the cashier carla /
 *                                                     cashier-password who sells and opens Items); prints it as JSON
 *   php dev/sync-e2e.php pair-code <slug>             a pairing code, made as Office > Devices makes it: {"code": "..."}
 *   php dev/sync-e2e.php admin-due <slug>             the owner must set a new password at the next sign-in, as a new
 *                                                     shop's admin must (core/NewPassword): {"person_id": 2, "due": true}
 *   php dev/sync-e2e.php web-price <slug> <item> <p>  the item's selling price changed as the browser's item form saves it
 *                                                     (the items module's own store): {"item_id", "unit_price"}
 *   php dev/sync-e2e.php sale <slug> <sale_id>        the sale's rows and its check by the server's engine, as JSON
 *   php dev/sync-e2e.php device <slug> <device_id>    the device's row (without its unlock key), as JSON
 *   php dev/sync-e2e.php log <slug> [after]           the shop's sync log after a seq, as JSON
 *   php dev/sync-e2e.php device-sell <copy> <items> <cash> [person] [time]
 *                                                     the PHP tests' stand-in for a device: a sale rung by the server's
 *                                                     own engine on a device's copy (rpos_sync_self.node set; items as
 *                                                     "1:2,3", a minus quantity "2:-1" rings a Return; cash "due"
 *                                                     tenders what the register offers), and the copy's new log entries:
 *                                                     {"sale_id", "ops"}
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$repo = dirname(__DIR__);
require $repo . '/core/autoload.php';
require $repo . '/modules/db/Db.php';

function e2e_out(mixed $data): never
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

function e2e_fail(string $why): never
{
    fwrite(STDERR, "sync-e2e: $why\n");
    exit(1);
}

/** The local shop's folder, checked: dev/tenants/<slug>, ENV=local */
function e2e_dir(string $repo, string $slug, bool $new = false): string
{
    if (preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/D', $slug) !== 1) {
        e2e_fail('a shop is named a-z, 0-9, - and _');
    }
    $dir = $repo . '/dev/tenants/' . $slug;
    if ($new) {
        if (file_exists($dir)) {
            e2e_fail("$dir is there already: pick a new name");
        }

        return $dir;
    }
    $env = @file_get_contents($dir . '/.env');
    if ($env === false || preg_match('/^ENV=local$/m', $env) !== 1) {
        e2e_fail("$slug is not a local test shop (dev/tenants/$slug/.env must say ENV=local)");
    }

    return $dir;
}

function e2e_db(string $dir): Db
{
    $db = Db::connect('default', ['driver' => 'sqlite', 'path' => $dir . '/pos.sqlite']);
    \Radiance\AppConfig::load($db);
    date_default_timezone_set(\Radiance\AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');

    return $db;
}

[$self, $what, $slug] = $argv + [null, '', ''];
switch ($what) {
    case 'make-shop':
        require $repo . '/tools/new-shop.php';
        $dir = e2e_dir($repo, (string) $slug, true);
        $port = (int) ($argv[3] ?? 8096);
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/.env', 'BASE_URL=http://127.0.0.1:' . $port . '/' . $slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        // the owner's password is the test's own: nothing asked of them at sign-in (core/NewPassword; admin-due asks it, as
        // of a shop made from a request)
        rpos_new_shop_build($dir . '/pos.sqlite', ['company' => 'Sync Test Pharmacy', 'address' => 'Lipa City', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], $repo);
        $pdo = new PDO('sqlite:' . $dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $pdo->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('timezone', 'Asia/Manila') ON CONFLICT (key) DO UPDATE SET value = excluded.value");
        // the cashier: sells at the branch and opens Items
        $pdo->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (3, 'Carla', 'Cruz', '', '', '', '', '', '', '', '', '')");
        $pdo->prepare("INSERT INTO employees (username, password, person_id, deleted, hash_version, language, language_code) VALUES ('carla', ?, 3, 0, 2, '', '')")
            ->execute([password_hash('cashier-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        foreach (['home', 'sales', 'sales_stock', 'items', 'items_stock'] as $permission) {
            $pdo->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT permission_id, 3, 'home' FROM permissions WHERE permission_id = ?")->execute([$permission]);
        }
        $items = [
            [1, 'Biogesic 500mg', 'Medicine', 400, 650, '4800016644115', 100000],
            [2, 'Neozep Forte', 'Medicine', 500, 750, '4800016644122', 50000],
            [3, 'Bottled water 500ml', 'Drinks', 1200, 2000, '4800016644139', 24000],
        ];
        $insert = $pdo->prepare('INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, stock_type, item_type, deleted, item_number, tax_category_id, low_sell_item_id)'
            . " VALUES (?, ?, ?, '', ?, ?, 0, 0, 0, 0, 0, ?, 1, ?)");
        $stock = $pdo->prepare('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (?, 1, ?)');
        foreach ($items as [$id, $name, $category, $cost, $price, $number, $quantity]) {
            $insert->execute([$id, $name, $category, $cost, $price, $number, $id]);
            $stock->execute([$id, $quantity]);
        }
        $pdo->exec('COMMIT');
        $pdo = null;
        e2e_out([
            'slug' => $slug, 'dir' => $dir, 'file' => $dir . '/pos.sqlite', 'base' => 'http://127.0.0.1:' . $port . '/' . $slug . '/',
            'owner' => ['person_id' => 2, 'username' => 'manager', 'password' => 'manager-password'],
            'cashier' => ['person_id' => 3, 'username' => 'carla', 'password' => 'cashier-password'],
            'items' => array_map(static fn (array $i): array => ['item_id' => $i[0], 'name' => $i[1], 'unit_price' => number_format($i[4] / 100, 2, '.', ''), 'item_number' => $i[5], 'quantity' => $i[6] / 1000], $items),
        ]);

    case 'pair-code':
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        $code = \Radiance\Sync\Devices::make_code($db, 2, new DateTimeImmutable('now'));
        e2e_out(['code' => \Radiance\Sync\Devices::grouped($code)]);

    case 'admin-due':
        // the owner asked for a new password at the next sign-in, as a new shop's admin is (core/NewPassword)
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        \Radiance\NewPassword::set($db, 2, time());
        e2e_out(['person_id' => 2, 'due' => \Radiance\NewPassword::due($db, 2)]);

    case 'web-price':
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        require_once $repo . '/modules/items/Item_store.php';
        require_once $repo . '/modules/items/Item_rules.php';
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('items');
        $item_id = (int) ($argv[3] ?? 0);
        $price = \Radiance\Pos\Schema::store('items', 'unit_price', (string) ($argv[4] ?? ''));
        $store = new Item_store($db, 2);
        $row = $store->item($item_id);
        if ($row === null || !is_int($price) || $price < 0) {
            e2e_fail('no such item, or not a price');
        }
        $item = $row;
        unset($item['item_id']);
        $item['unit_price'] = $price;
        $quantities = [];
        foreach ($store->quantities($item_id) as $location => $quantity) {
            $quantities[(int) $location] = (int) $quantity;
        }
        $store->save($item_id, ['item' => $item, 'quantities' => $quantities, 'taxes' => []], [1 => 'stock'], null,
            ['destination_tax' => true, 'comment' => '', 'picture' => null, 'remove_picture' => false]);
        e2e_out(['item_id' => $item_id, 'unit_price' => (int) $db->value('SELECT unit_price FROM {items} WHERE item_id = :id', ['id' => $item_id])]);

    case 'sale':
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        $id = (int) ($argv[3] ?? 0);
        $rows = [];
        foreach (['sales', 'sales_items', 'sales_items_taxes', 'sales_payments', 'sales_taxes', 'inventory'] as $table) {
            $rows[$table] = $table === 'inventory'
                ? $db->select('SELECT * FROM {inventory} WHERE trans_comment = :c', ['c' => 'POS ' . $id])
                : $db->select('SELECT * FROM {' . $table . '} WHERE sale_id = :id', ['id' => $id]);
        }
        $rows['check'] = $db->row('SELECT * FROM {rpos_sync_sale_checks} WHERE sale_id = :id', ['id' => $id]);
        e2e_out($rows);

    case 'device':
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        $row = $db->row('SELECT * FROM {rpos_devices} WHERE device_id = :id', ['id' => (int) ($argv[3] ?? 0)]);
        if ($row !== null) {
            unset($row['unlock_key'], $row['public_key']);
        }
        e2e_out($row);

    case 'log':
        $db = e2e_db(e2e_dir($repo, (string) $slug));
        e2e_out($db->select('SELECT * FROM {rpos_sync_log} WHERE seq > :after ORDER BY seq', ['after' => (int) ($argv[3] ?? 0)]));

    case 'device-sell':
        // the PHP tests' stand-in for a device (tests/SyncHttpTest): a sale rung by the server's own engine on a device's
        // copy (its node set: new ids in its block), and the copy's log entries it made, as a device pushes them
        $file = (string) realpath((string) $slug);
        $tmp = (string) realpath(sys_get_temp_dir());
        if ($file === '' || (!str_starts_with($file, $tmp . '/') && !str_starts_with($file, $repo . '/dev/'))) {
            e2e_fail('a device copy lives in the temp folder or dev/');
        }
        $db = Db::connect('default', ['driver' => 'sqlite', 'path' => $file]);
        \Radiance\AppConfig::load($db);
        date_default_timezone_set(\Radiance\AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        $node = \Radiance\Sync\Ids::node($db);
        if ($node <= 0) {
            e2e_fail('the copy has no node (rpos_sync_self.node)');
        }
        $before = (int) $db->value('SELECT coalesce(max(seq), 0) FROM {rpos_sync_log}');
        $store = new \Radiance\Pos\SqliteStore($db);
        $register = new \Radiance\Pos\Register($store, (int) ($argv[5] ?? 3), new DateTimeImmutable((string) ($argv[6] ?? 'now')));
        $wanted = explode(',', (string) ($argv[3] ?? ''));
        // a minus quantity ("2:-1") rings a Return, as a device's Return mode does (#350: the apps send no receipt or
        // reason yet)
        foreach ($wanted as $one) {
            if ((int) (explode(':', $one . ':1')[1]) < 0) {
                $register->change_mode('return');
                break;
            }
        }
        foreach ($wanted as $one) {
            [$item, $quantity] = explode(':', $one . ':1');
            for ($i = 0; $i < max(1, abs((int) $quantity)); $i++) {
                $register->add($item);
            }
        }
        // "due": what the register offers to tender (a return: exactly what goes back)
        $cash = (string) ($argv[4] ?? '0');
        $register->add_payment('Cash', $cash === 'due' ? (string) $register->index()['ui']['amount_tendered'] : $cash);
        $store->transaction(static fn () => $register->complete());
        [$first, $last] = \Radiance\Sync\Tables::block($node);
        $seller = (int) ($argv[5] ?? 3);
        e2e_out([
            'sale_id' => (int) $db->value('SELECT max(sale_id) FROM {sales} WHERE sale_id BETWEEN :a AND :b', ['a' => $first, 'b' => $last]),
            // each entry with the person who made it, as the core sends it (the body's "people" gives their token)
            'ops' => array_map(static fn (array $r): array => [
                'seq' => (int) $r['seq'], 'hlc' => (int) $r['hlc'], 'tbl' => (string) $r['tbl'], 'op' => (string) $r['op'], 'pk' => (string) $r['pk'],
                'data' => (string) ($r['data'] ?? ''), 'cols' => (string) ($r['cols'] ?? ''), 'delta' => (string) ($r['delta'] ?? ''), 'person' => $seller,
            ], $db->select('SELECT * FROM {rpos_sync_log} WHERE seq > :s AND origin = :n ORDER BY seq', ['s' => $before, 'n' => $node])),
        ]);

    default:
        fwrite(STDERR, "usage: php dev/sync-e2e.php make-shop|pair-code|admin-due|web-price|sale|device|log|device-sell <slug> ...\n");
        exit(2);
}

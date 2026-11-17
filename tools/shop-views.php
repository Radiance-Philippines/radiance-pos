#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shop-views.php: what each shop's people and customers see, for admin.radianceph.com (POS v3 > Shop views),
 * written into run/shop-views/ on this host; the admin only reads those files (it never opens a shop's file).
 * Owner, 2026-10-25: "pa preview ng mga invoice / receipts per client", "pa preview naman ako ng home view ng mga
 * cashier??? or check mo yung permission ng depende sa mga user ng client ko".
 *
 * For every shop (tenants/<slug>/pos.sqlite, opened read-only):
 * - receipt.html, invoice.html: its customer email (Sales_receipt::email, the Send button's own) for its latest
 *   completed sale (not a return), a made-up customer in place of the sale's own (the shop's logo, colour, words, items and prices);
 *   quote.html, work_order.html (#76): the same for its latest quote / work order, or, the shop having made none yet,
 *   that latest sale shown as one, without its payments (listed in the index's email_samples);
 * - access.json: every employee (not deleted): their menus (Grants::menu_with_home without the retired and linked-mode
 *   modules, as the top bar shows them), their Home panels and its bento on a laptop and a phone
 *   (Home_dashboard::panels / bento: the shop's sales only for who may see them, #96), whether they see the whole
 *   shop's sales (shop_sales), and their permissions by module (location ones with the location's name).
 *   Usernames and names only: no password, no email, no money of a person.
 * - index.json (all shops): each shop's name, brand colour, logo or not, the sale used, its emails (kind => subject)
 *   and which of them are samples, its people count, its "BIR
 *   Compliant" badge ("bir": ok, problems, ptu, checked_at; #100), when.
 *
 *   php tools/shop-views.php --all [--stale <seconds>]   every shop (one PHP process each), skipping one done within
 *                                                     <seconds> unless run/shop-views/refresh is there (the admin's
 *                                                     Refresh button), which this then removes
 *   php tools/shop-views.php --shop <slug> [--index]   one shop; prints its index line (JSON); --index also merges
 *                                                     that line into index.json
 * RPOS_HOME (default ~/radiance-pos): where tenants/ and run/ are. Exit 0 done, 1 an error.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** KEY=value lines of a shop's .env (no quotes kept, comments skipped) */
function rpos_views_env(string $file): array
{
    $out = [];
    foreach (preg_split('/\R/', (string) @file_get_contents($file)) ?: [] as $line) {
        if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $m) === 1) {
            $out[$m[1]] = trim($m[2], "\"'");
        }
    }

    return $out;
}

/** Write a file whole (a reader never sees half of it), for this account only */
function rpos_views_put(string $file, string $body): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('could not write ' . basename($file));
    }
}

/**
 * --shop <slug> --index: the shop's line goes into index.json (the list the admin reads) as well, under a lock of its own,
 * so Flow can refresh one shop when its people change (POS tells Flow) without walking every shop
 * @param array<string, mixed> $line
 */
function rpos_views_merge(string $out, string $slug, array $line): void
{
    $lock = fopen($out . '/.index.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('could not lock the index');
    }
    $old = json_decode((string) @file_get_contents($out . '/index.json'), true);
    $index = [];
    foreach (is_array($old['shops'] ?? null) ? $old['shops'] : [] as $one) {
        if (is_array($one) && isset($one['slug'])) {
            $index[(string) $one['slug']] = $one;
        }
    }
    $index[$slug] = $line;
    ksort($index);
    rpos_views_put($out . '/index.json', (string) json_encode(['at' => gmdate('c'), 'shops' => array_values($index)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * One shop's views into $out/<slug>/; returns its index line
 * @return array<string, mixed>
 */
function rpos_views_shop(string $root, string $home, string $slug, string $out): array
{
    $dir = $home . '/tenants/' . $slug;
    $env = rpos_views_env($dir . '/.env');
    define('RPOS_TENANT', $slug);
    define('RPOS_TENANT_DIR', $dir);
    define('BASE_URL', rtrim((string) ($env['BASE_URL'] ?? 'https://posv3.radianceph.com/' . $slug), '/') . '/');
    define('DB_PREFIX', '');
    require_once $root . '/core/autoload.php';
    // the shop's logo is in its web folder's uploads, not the tenant's (Radiance\Uploads)
    $uploads = Radiance\Uploads::find(getenv('HOME') ?: dirname($home), $slug);
    if ($uploads !== null && !defined('RPOS_UPLOADS_DIR')) {
        define('RPOS_UPLOADS_DIR', $uploads);
    }
    require_once $root . '/modules/db/Db.php';
    if (!class_exists('Trongate')) {
        require_once $root . '/engine/Trongate.php';
    }
    require_once $root . '/modules/guard/Guard.php';
    require_once $root . '/modules/sales/Sales_receipt.php';
    require_once $root . '/modules/home/lib/Home_dashboard.php';
    require_once $root . '/modules/config/lib/Store.php';

    $db = Db::connect('views', ['driver' => 'sqlite', 'path' => $dir . '/pos.sqlite', 'readonly' => true]);
    Radiance\AppConfig::load($db);
    $zone = Radiance\AppConfig::get('timezone', 'Asia/Manila');
    date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
    Radiance\Lang::use(Radiance\AppConfig::get('language_code', 'en-US') ?: 'en-US');
    foreach (['common', 'sales', 'rpos_sales', 'giftcards', 'customers', 'employees'] as $file) {
        Radiance\Lang::load($file);
    }
    @mkdir($out . '/' . $slug, 0700, true);

    // the customer emails, for the latest completed sale (not a return: more bought than given back); the quote and the
    // work order (#76: "hwo does it look like???") for the shop's latest one, or, none made yet, that sale shown as one
    $sale_id = (int) ($db->value('SELECT s.sale_id FROM {sales} s WHERE s.sale_status = :done AND (SELECT SUM(i.quantity_purchased) FROM {sales_items} i WHERE i.sale_id = s.sale_id) > 0 ORDER BY s.sale_id DESC LIMIT 1',
        ['done' => Radiance\Pos\SaveRows::COMPLETED]) ?? 0);
    $documents = [];
    foreach (['quote' => Radiance\Pos\SaveRows::SALE_TYPE_QUOTE, 'work_order' => Radiance\Pos\SaveRows::SALE_TYPE_WORK_ORDER] as $kind => $type) {
        $documents[$kind] = (int) ($db->value('SELECT sale_id FROM {sales} WHERE sale_type = :type AND sale_status <> :canceled ORDER BY sale_id DESC LIMIT 1',
            ['type' => $type, 'canceled' => Radiance\Pos\SaveRows::CANCELED]) ?? 0);
    }
    $kinds = [];
    $samples = [];
    $store = new Radiance\Pos\SqliteStore($db);
    foreach (['receipt' => $sale_id, 'invoice' => $sale_id] + $documents as $kind => $id) {
        $as_document = $id === 0 && isset($documents[$kind]);
        $id = $as_document ? $sale_id : $id;
        if ($id === 0) {
            continue;
        }
        $employee = (int) ($db->value('SELECT employee_id FROM {sales} WHERE sale_id = :id', ['id' => $id]) ?? 0);
        $receipts = new Sales_receipt($db, $store, new Radiance\Pos\Register($store, $employee, new DateTimeImmutable('now')), $employee);
        $mail = $receipts->email($id, $kind, null, ['name' => 'Juan Dela Cruz', 'first' => 'Juan', 'email' => 'juan.delacruz@example.com', 'as_document' => $as_document]);
        if ($mail !== null) {
            rpos_views_put($out . '/' . $slug . '/' . $kind . '.html', $mail[2]);
            $kinds[$kind] = $mail[1];
            if ($as_document) {
                $samples[] = $kind;
            }
        }
    }

    // every employee's menus, Home and permissions
    $locations = [];
    foreach ($db->select('SELECT location_id, location_name FROM {stock_locations}') as $row) {
        $locations[(int) $row['location_id']] = (string) $row['location_name'];
    }
    $people = [];
    foreach ($db->select('SELECT e.person_id, e.username, e.language_code, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id'
        . ' WHERE e.deleted = 0 ORDER BY p.first_name, p.last_name, e.person_id') as $row) {
        $id = (int) $row['person_id'];
        $menu = static fn (string $group): array => array_values(array_map(static fn (array $m): string => (string) $m['module_id'],
            Guard::menu_without_locked(Radiance\Grants::menu_with_home($db, $id, $group), $env)));
        $panels = Home_dashboard::panels($db, $id);
        $grants = [];
        foreach ($db->select('SELECT g.permission_id, p.module_id, p.location_id FROM {grants} g JOIN {permissions} p ON p.permission_id = g.permission_id WHERE g.person_id = :id ORDER BY p.module_id, g.permission_id', ['id' => $id]) as $g) {
            $grants[(string) $g['module_id']][] = $g['location_id'] !== null
                ? (string) $g['permission_id'] . ' @ ' . ($locations[(int) $g['location_id']] ?? '#' . $g['location_id'])
                : (string) $g['permission_id'];
        }
        $people[] = [
            'id' => $id,
            'username' => (string) $row['username'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'language' => trim((string) $row['language_code']) ?: null,
            'menu' => $menu('home'),
            'office' => $menu('office'),
            'panels' => $panels,
            // the whole shop's sales, or only their own (#96, Grants::shop_sales): the panels above already follow it
            'shop_sales' => Radiance\Grants::shop_sales($db, $id),
            'laptop' => Home_dashboard::bento($panels, 4, Home_dashboard::SHAPES, Home_dashboard::WIDE_ORDER),
            'phone' => Home_dashboard::bento($panels, 2, Home_dashboard::PHONE_SHAPES),
            'grants' => $grants,
            // the same permissions, the same screens: the admin groups people by it
            'profile' => substr(md5(json_encode($grants)), 0, 10),
        ];
    }
    $at = gmdate('c');
    rpos_views_put($out . '/' . $slug . '/access.json', (string) json_encode(['slug' => $slug, 'at' => $at, 'linked' => Guard::linked($env), 'people' => $people], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $logo = Radiance\AppConfig::get('company_logo');
    $has_logo = $logo !== '' && is_file(Radiance\Uploads::dir() . '/' . $logo);

    return [
        'slug' => $slug,
        'company' => Radiance\AppConfig::get('company'),
        'language' => Radiance\Lang::code(),
        'brand' => $has_logo ? Radiance\Brand::color(Radiance\Uploads::dir() . '/' . $logo, $dir . '/cache') : Radiance\Brand::DEFAULT,
        'logo' => $has_logo,
        'sale_id' => $sale_id > 0 ? $sale_id : null,
        'emails' => $kinds,
        // the kinds shown with the latest sale, the shop having made none of its own yet (the admin says so)
        'email_samples' => $samples,
        'people' => count($people),
        // the "BIR Compliant" badge (#100), for the admin's POS v3 list: earned or how many to fix, the PTU, when
        'bir' => rpos_views_bir($db),
        'at' => $at,
        'error' => null,
    ];
}

/**
 * The shop's "BIR Compliant" badge as the admin shows it (#100; the file contract): ok (every BIR setup check passes,
 * RposConfig\Checks::bir_badge), problems (how many to fix), ptu (the PTU number(s), null when none), checked_at (when
 * this was worked out, the shop's own time, Y-m-d H:i:s)
 * @return array{ok: bool, problems: int, ptu: string|null, checked_at: string}
 */
function rpos_views_bir(object $db): array
{
    $badge = RposConfig\Store::bir_badge($db);

    return ['ok' => $badge['ok'], 'problems' => $badge['count'], 'ptu' => $badge['ptu'], 'checked_at' => date('Y-m-d H:i:s')];
}

function rpos_views_main(array $argv): int
{
    $root = dirname(__DIR__);
    $home = getenv('RPOS_HOME') ?: (getenv('HOME') ?: '') . '/radiance-pos';
    $out = $home . '/run/shop-views';
    @mkdir($out, 0700, true);
    $arg = static function (string $name) use ($argv): ?string {
        $i = array_search($name, $argv, true);

        return $i !== false && isset($argv[$i + 1]) ? (string) $argv[$i + 1] : null;
    };
    $slug = $arg('--shop');
    if ($slug !== null) {
        if (preg_match('/^[a-z0-9_-]+$/', $slug) !== 1 || !is_file($home . '/tenants/' . $slug . '/pos.sqlite')) {
            fwrite(STDERR, "shop-views: no shop $slug\n");

            return 1;
        }
        $line = rpos_views_shop($root, $home, $slug, $out);
        if (in_array('--index', $argv, true)) {
            rpos_views_merge($out, $slug, $line);
        }
        echo json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

        return 0;
    }
    if (!in_array('--all', $argv, true)) {
        fwrite(STDERR, "usage: php tools/shop-views.php --all [--stale <seconds>] | --shop <slug>\n");

        return 1;
    }
    $stale = (int) ($arg('--stale') ?? 0);
    $refresh = is_file($out . '/refresh');
    $index = [];
    $old = json_decode((string) @file_get_contents($out . '/index.json'), true);
    foreach (is_array($old['shops'] ?? null) ? $old['shops'] : [] as $line) {
        if (is_array($line) && isset($line['slug'])) {
            $index[(string) $line['slug']] = $line;
        }
    }
    $slugs = array_map(static fn (string $f): string => basename(dirname($f)), glob($home . '/tenants/*/pos.sqlite') ?: []);
    $changed = false;
    foreach ($slugs as $one) {
        $done = isset($index[$one]['at']) ? (int) strtotime((string) $index[$one]['at']) : 0;
        if (!$refresh && $stale > 0 && $done > time() - $stale && empty($index[$one]['error'])) {
            continue;
        }
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --shop ' . escapeshellarg($one) . ' 2>&1', $output, $code);
        $line = $code === 0 ? json_decode((string) end($output), true) : null;
        $index[$one] = is_array($line) ? $line : ['slug' => $one, 'company' => $index[$one]['company'] ?? null, 'at' => gmdate('c'), 'error' => 'could not read the shop: ' . mb_substr(implode(' ', $output), 0, 200)];
        $changed = true;
    }
    // a shop gone from tenants/ leaves the list
    foreach (array_diff(array_keys($index), $slugs) as $gone) {
        unset($index[$gone]);
        $changed = true;
    }
    if ($changed || !is_file($out . '/index.json')) {
        ksort($index);
        rpos_views_put($out . '/index.json', (string) json_encode(['at' => gmdate('c'), 'shops' => array_values($index)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    if ($refresh) {
        @unlink($out . '/refresh');
    }

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    try {
        exit(rpos_views_main($_SERVER['argv']));
    } catch (Throwable $e) {
        fwrite(STDERR, 'shop-views: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

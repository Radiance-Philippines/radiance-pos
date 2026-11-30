#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/new-shop.php: a new shop on radiance-pos (owner, 2026-10-24: "i should be able to setup a new pos v3 instance
 * easily via the admin/radianceph.com"): the install SQL (master.sql, 3.4.3.sql, 3.5.1.sql), a .env with a new
 * ENCRYPTION_KEY and deploy/tenant.sh new, for a SQLite shop:
 *
 * 1. The shop file:
 *    - migrations/0001 (the schema);
 *    - deploy/new-shop-seed.sql (the rows of the starting install; tools/new-shop-seed.php);
 *    - every later migration (tools/migrate.php).
 * 2. The request's details: company name, address, phone, e-mail, the first location's name, and the admin's
 *    (person 2) sign-in name and password. The password arrives as a bcrypt hash; the plain password never reaches this
 *    tool or a file. Radiance chose it, so the admin sets their own at the first sign-in (core/NewPassword).
 *    The owner's rulings for every shop apply too: Tagalog (C-099) and 10 rows a page.
 *    super (person 1, Radiance support) has no password (#124, core/Support::NO_PASSWORD, in the seed and migrations/
 *    0021): it signs in from admin.radianceph.com with a pass (modules/sso), never on the sign-in page.
 * 3. tenants/<slug>/.env (0600): BASE_URL, ENV=live, DB_DRIVER=sqlite, a new ENCRYPTION_KEY, LIVE_HUB=on.
 * 4. The shop's folder on the website: deploy/tenant.sh new <site>/<slug>.
 * The file is built as pos.sqlite.partial and renamed only when the integrity and key checks pass. After a failure the
 * half-made settings folder is moved aside to run/provision/failed/ (nothing is deleted), so the same address can be
 * asked for again; a shop that already exists, in either place, is refused and left alone.
 *
 * The admin (admin.radianceph.com, same host account) asks through a queue: it writes
 * run/provision/requests/<slug>.json, and the cron runs this tool with --queue every minute. The tool takes each
 * request, makes the shop, writes run/provision/status/<slug>.json (building, then done or failed, with the steps),
 * and deletes the request (it held the password hash).
 *
 *   php tools/new-shop.php --spec <request.json>     one shop
 *   php tools/new-shop.php --queue                   every waiting request (the cron)
 *   options: --site <public_html> (posv3's), --base <https://posv3.radianceph.com>
 * Exit 0 made (or nothing waiting), 1 failed, 2 refused.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/migrate.php';
require_once dirname(__DIR__) . '/core/Support.php';

const RPOS_NEW_SHOP_RESERVED = ['css', 'js', 'images', 'fonts', 'uploads', 'admin', 'api', 'hub', 'live', 'www', 'jvm', 'default', 'index', 'cgi-bin', 'well-known', 'super', 'downloads', 'oauth', 'google-oauth', '_flow'];

/**
 * The request, checked and cleaned: [spec, errors]. An error is a field => plain words for the admin.
 * @return array{0: array<string, string>, 1: array<string, string>}
 */
function rpos_new_shop_check(array $in, string $root, string $site): array
{
    $text = static fn (string $k): string => is_string($in[$k] ?? null) ? trim(preg_replace('/\s+/u', ' ', $in[$k]) ?? '') : '';
    $spec = [
        'slug' => strtolower($text('slug')),
        'company' => $text('company'),
        'address' => $text('address'),
        'phone' => $text('phone'),
        'email' => $text('email'),
        'location' => $text('location'),
        'admin_username' => $text('admin_username') ?: 'admin',
        'admin_password_hash' => is_string($in['admin_password_hash'] ?? null) ? $in['admin_password_hash'] : '',
    ];
    $errors = [];
    if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $spec['slug']) !== 1 || strlen($spec['slug']) < 2) {
        $errors['slug'] = 'The shop address is 2 to 40 small letters, numbers or dashes (not at either end).';
    } elseif (in_array($spec['slug'], RPOS_NEW_SHOP_RESERVED, true)) {
        $errors['slug'] = 'That address is kept for the site itself. Choose another.';
    } elseif (file_exists($root . '/tenants/' . $spec['slug']) || file_exists($site . '/' . $spec['slug'])) {
        $errors['slug'] = 'A shop with that address already exists.';
    }
    foreach (['company' => 100, 'address' => 255, 'phone' => 40, 'email' => 100, 'location' => 100] as $k => $max) {
        if (mb_strlen($spec[$k]) > $max) {
            $errors[$k] = "At most $max characters.";
        }
    }
    if ($spec['company'] === '') {
        $errors['company'] = 'The shop\'s name is needed.';
    }
    if ($spec['email'] !== '' && filter_var($spec['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'That is not an e-mail address.';
    }
    // as the employee form (Employee_rules): at least 5 characters; never super's
    if (preg_match('/^[A-Za-z0-9._@-]{5,32}$/', $spec['admin_username']) !== 1 || \Radiance\Support::is_name($spec['admin_username'])) {
        $errors['admin_username'] = 'The sign-in name is 5 to 32 letters, numbers or . _ @ -, and not "super".';
    }
    if (preg_match('#^\$2y\$(?:1[0-4])\$[./A-Za-z0-9]{53}$#', $spec['admin_password_hash']) !== 1) {
        $errors['admin_password'] = 'The password did not arrive as a bcrypt hash.';
    }

    return [$spec, $errors];
}

/**
 * The shop's SQLite file at $file, from the schema, the install's rows, every migration and the request. $new_password:
 * the admin sets their own password at the first sign-in (core/NewPassword), as for a shop made from a request
 * (rpos_new_shop); a file built for a test or the demo has a password its builder chose, so nothing is asked
 */
function rpos_new_shop_build(string $file, array $spec, string $repo, bool $new_password = false): void
{
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // the owner's settings on every connection (DECISIONS.md: SQLite); keys are checked once the rows are in
    foreach (['journal_mode = WAL', 'synchronous = FULL', 'busy_timeout = 5000', 'foreign_keys = OFF', 'wal_autocheckpoint = 1000'] as $pragma) {
        $db->exec("PRAGMA $pragma");
    }
    $db->exec((string) file_get_contents($repo . '/migrations/0001_schema.sql'));
    $db->exec('BEGIN IMMEDIATE');
    $db->exec((string) file_get_contents($repo . '/deploy/new-shop-seed.sql'));
    $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
    $db->exec('COMMIT');
    $db->exec('PRAGMA foreign_keys = ON');
    if ($db->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
        throw new RuntimeException('the install rows break a key');
    }
    rpos_migrate($db, $repo . '/migrations');

    $db->exec('BEGIN IMMEDIATE');
    $config = $db->prepare('INSERT INTO app_config (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value');
    foreach ([
        'company' => $spec['company'],
        'address' => $spec['address'],
        'phone' => $spec['phone'],
        'email' => $spec['email'],
        // the owner's rulings for every shop: Tagalog (C-099, employees follow the shop), 10 rows a page
        'language_code' => 'tl-PH',
        'language' => 'talong',
        'lines_per_page' => '10',
    ] as $key => $value) {
        $config->execute([$key, $value]);
    }
    if ($spec['location'] !== '') {
        $db->prepare('UPDATE stock_locations SET location_name = ? WHERE location_id = 1')->execute([$spec['location']]);
    }
    $db->prepare('UPDATE employees SET username = ?, password = ?, hash_version = 2 WHERE person_id = 2')->execute([$spec['admin_username'], $spec['admin_password_hash']]);
    // a request's password is one Radiance chose in the admin: its admin sets their own at the first sign-in (core/
    // NewPassword; owner, 2026-11-10). Migration 0049 asked it of the seed's admin, whose password this one replaced:
    // asked again now, or dropped for a file whose builder chose the password
    if ($new_password) {
        $db->prepare('INSERT INTO rpos_person_auth (person_id, new_password_due) VALUES (2, ?) ON CONFLICT (person_id) DO UPDATE SET new_password_due = excluded.new_password_due')
            ->execute([gmdate('Y-m-d H:i:s')]);
    } else {
        $db->exec('UPDATE rpos_person_auth SET new_password_due = NULL WHERE person_id = 2');
    }
    $db->exec('COMMIT');

    $integrity = $db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    if ($integrity !== ['ok'] || $db->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
        throw new RuntimeException('the new file did not pass its checks');
    }
    $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    $db = null;
}

/** tenants/<slug>/.env for a new shop */
function rpos_new_shop_env(array $spec, string $base, string $now): string
{
    return "# {$spec['slug']} on radiance-pos, a new shop made by tools/new-shop.php on $now\n"
        . 'BASE_URL=' . rtrim($base, '/') . '/' . $spec['slug'] . "/\n"
        . "ENV=live\n"
        . "DB_DRIVER=sqlite\n\n"
        . "# the shop's own key for the secrets it saves (SMTP, SMS)\n"
        . 'ENCRYPTION_KEY=' . bin2hex(random_bytes(32)) . "\n\n"
        . "# the screens' live lines on the VPS hub (live-hub)\n"
        . "LIVE_HUB=on\n\n"
        . "# Radiance ID: a new shop starts retired (owner, 2026-12-01). The file is retired by the Flow job posv3.iam.retire\n"
        . "# (tools/iam-retire.php) once Radiance ID has the shop's first people; until then it decides as at Decide.\n"
        . "RADIANCE_ID=retired\n";
}

/**
 * Make the shop: [ok, steps]. $folder makes the website folder (deploy/tenant.sh new; the tests pass their own).
 * @param callable(string $slug): void $folder
 * @return array{0: bool, 1: list<string>}
 */
function rpos_new_shop(array $spec, string $root, string $repo, string $base, callable $folder, ?callable $step = null): array
{
    $steps = [];
    $say = static function (string $line) use (&$steps, $step): void {
        $steps[] = $line;
        if ($step !== null) {
            $step($line, $steps);
        }
    };
    $tenant = $root . '/tenants/' . $spec['slug'];
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i');
    $made = false;
    try {
        if (!mkdir($tenant, 0700, true)) {
            throw new RuntimeException('could not make ' . $tenant);
        }
        $made = true;
        $partial = $tenant . '/pos.sqlite.partial';
        rpos_new_shop_build($partial, $spec, $repo, true);
        rename($partial, $tenant . '/pos.sqlite');
        chmod($tenant . '/pos.sqlite', 0600);
        $say('Shop file made: the base install, every migration, the shop\'s details.');
        $env = $tenant . '/.env';
        file_put_contents($env, rpos_new_shop_env($spec, $base, $now));
        chmod($env, 0600);
        $say('Settings written (its own encryption key, live updates on).');
        $folder($spec['slug']);
        $say('Website folder made: ' . rtrim($base, '/') . '/' . $spec['slug'] . '/');

        return [true, $steps];
    } catch (Throwable $e) {
        $say('Failed: ' . $e->getMessage());
        if ($made && is_dir($tenant)) {
            // moved aside, never deleted: the address is free to ask for again
            $aside = $root . '/run/provision/failed/' . $spec['slug'] . '-' . gmdate('YmdHis');
            @mkdir(dirname($aside), 0700, true);
            $say(@rename($tenant, $aside) ? 'The half-made settings folder was moved to ' . $aside . '.' : 'The half-made settings folder is still at ' . $tenant . '.');
        }

        return [false, $steps];
    }
}

/** The status the admin shows (run/provision/status/<slug>.json) */
function rpos_new_shop_status(string $dir, string $slug, string $state, array $steps, array $extra = []): void
{
    @mkdir($dir, 0700, true);
    $file = $dir . '/' . $slug . '.json';
    file_put_contents($file . '.tmp', json_encode(['slug' => $slug, 'state' => $state, 'at' => gmdate('c'), 'steps' => $steps] + $extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($file . '.tmp', $file);
}

/** One request: refused (with the fields), or made / failed; the request file is always gone after */
function rpos_new_shop_request(string $file, string $root, string $repo, string $site, string $base, callable $folder): int
{
    $status = $root . '/run/provision/status';
    $in = json_decode((string) @file_get_contents($file), true);
    @unlink($file);
    $slug = is_array($in) && is_string($in['slug'] ?? null) ? strtolower(trim($in['slug'])) : basename($file, '.json');
    $slug = preg_match('/^[a-z0-9-]{1,40}$/', $slug) === 1 ? $slug : 'bad-request';
    [$spec, $errors] = rpos_new_shop_check(is_array($in) ? $in : [], $root, $site);
    if ($errors !== []) {
        rpos_new_shop_status($status, $slug, 'refused', ['Refused: ' . implode(' ', $errors)], ['errors' => $errors]);

        return 2;
    }
    $extra = ['company' => $spec['company'], 'url' => rtrim($base, '/') . '/' . $spec['slug'] . '/', 'requested_at' => $in['requested_at'] ?? null];
    rpos_new_shop_status($status, $spec['slug'], 'building', ['Building the shop.'], $extra);
    [$ok, $steps] = rpos_new_shop($spec, $root, $repo, $base, $folder, static function (string $line, array $steps) use ($status, $spec, $extra): void {
        rpos_new_shop_status($status, $spec['slug'], 'building', $steps, $extra);
    });
    rpos_new_shop_status($status, $spec['slug'], $ok ? 'done' : 'failed', $steps, $extra);

    return $ok ? 0 : 1;
}

function rpos_new_shop_main(array $argv): int
{
    $home = getenv('HOME') ?: '';
    $root = getenv('RPOS_HOME') ?: $home . '/radiance-pos';
    $repo = dirname(__DIR__);
    $opt = static function (string $name, string $default) use ($argv): string {
        $i = array_search($name, $argv, true);

        return $i !== false && isset($argv[$i + 1]) ? (string) $argv[$i + 1] : $default;
    };
    $site = rtrim($opt('--site', $home . '/domains/posv3.radianceph.com/public_html'), '/');
    $base = rtrim($opt('--base', 'https://posv3.radianceph.com'), '/');
    $folder = static function (string $slug) use ($repo, $root, $site): void {
        $cmd = 'RPOS_HOME=' . escapeshellarg($root) . ' bash ' . escapeshellarg($repo . '/deploy/tenant.sh') . ' new ' . escapeshellarg($site . '/' . $slug) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('tenant.sh: ' . implode(' ', $out));
        }
    };
    if (in_array('--queue', $argv, true)) {
        $requests = glob($root . '/run/provision/requests/*.json') ?: [];
        if ($requests === []) {
            return 0;
        }
        $lock = fopen($root . '/run/provision/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return 0;
        }
        $worst = 0;
        foreach ($requests as $file) {
            $worst = max($worst, rpos_new_shop_request($file, $root, $repo, $site, $base, $folder));
        }
        flock($lock, LOCK_UN);

        return $worst;
    }
    $spec = $opt('--spec', '');
    if ($spec === '' || !is_file($spec)) {
        fwrite(STDERR, "usage: php tools/new-shop.php --spec <request.json> | --queue [--site <public_html>] [--base <url>]\n");

        return 2;
    }
    $in = json_decode((string) file_get_contents($spec), true);
    [$checked, $errors] = rpos_new_shop_check(is_array($in) ? $in : [], $root, $site);
    if ($errors !== []) {
        fwrite(STDERR, 'new-shop: refused: ' . implode(' ', $errors) . "\n");

        return 2;
    }
    [$ok, $steps] = rpos_new_shop($checked, $root, $repo, $base, $folder);
    echo implode("\n", $steps), "\n";

    return $ok ? 0 : 1;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_new_shop_main($_SERVER['argv']));
}

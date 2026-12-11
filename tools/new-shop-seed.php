#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/new-shop-seed.php: writes deploy/new-shop-seed.sql, the rows a new shop starts with (tools/new-shop.php), from
 * a shop file made of the starting install. Nothing in it is typed by hand. To make it again:
 *
 *   1. a new MySQL database with the install SQL in its order (from the reference checkout): database/master.sql,
 *      database/3.4.3.sql, database/3.5.1.sql;
 *   2. php tools/import-mysql.php --socket <sock> --user root --db <that database> --to <seed.sqlite>
 *   3. php tools/new-shop-seed.php <seed.sqlite> > deploy/new-shop-seed.sql
 *
 * Every table's rows in rowid order, then the AUTOINCREMENT counters. Left out:
 * - sessions (the install carries old sign-in sessions; radiance-pos keeps its sessions in files);
 * - rpos_migrations (tools/new-shop.php records them);
 * - notices and notice_persons: the install's 2024 "Radiance POS: Update Version 3.4.3" notice (owner, 2026-10-25:
 *   "leave it out on new shops.", #63), and their counters, so a new shop's first notice is number 1.
 * - app_config keys nothing reads any more (RPOS_SEED_DROP_CONFIG, #393; migration 0077 removes them from running shops).
 * Changed: super's password is core/Support::UNUSABLE_HASH, not the install's hash (#124: Radiance support signs in from
 * admin.radianceph.com, never with a password; owner, 2026-10-26: "super seperate account from their db").
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/core/Support.php';

/** the seed admin row's stored value: not a hash, so nothing signs in as them until tools/new-shop.php sets the one given */
const RPOS_SEED_ADMIN_LOCKED = '!set-at-creation';
const RPOS_SEED_SKIP = ['sessions', 'rpos_migrations', 'sqlite_sequence', 'notices', 'notice_persons'];

/** app_config keys left out of the seed: the Configuration screens and the code no longer have them (migration 0077) */
const RPOS_SEED_DROP_CONFIG = ['login_form', 'fax', 'currency_code', 'recv_invoice_format', 'bir_ptu_date',
    'print_silently', 'print_header', 'print_footer', 'print_top_margin', 'print_left_margin', 'print_bottom_margin', 'print_right_margin'];

/**
 * app_config keys a new shop starts empty: the install's own credentials (its reCAPTCHA pair among them) are the
 * install's, never every new shop's. The secret ones are core/Sync/Tables::SECRET_CONFIG_KEYS.
 */
const RPOS_SEED_BLANK_CONFIG = ['smtp_pass', 'smtp_user', 'mailchimp_api_key', 'mailchimp_list_id', 'msg_pwd', 'msg_uid',
    'turnstile_secret_key', 'turnstile_site_key', 'order_client_api_key', 'order_server_api_key', 'encryption_key'];

function rpos_seed_value(mixed $v): string
{
    if ($v === null) {
        return 'NULL';
    }
    if (is_int($v)) {
        return (string) $v;
    }

    return "'" . str_replace("'", "''", (string) $v) . "'";
}

/** @return string the seed SQL for the shop file's rows */
function rpos_seed_sql(PDO $db, string $source): string
{
    $out = ["-- deploy/new-shop-seed.sql: the rows a new shop starts with (tools/new-shop.php), the starting install",
        "-- (database/master.sql + 3.4.3.sql + 3.5.1.sql through tools/import-mysql.php). Made by",
        "-- tools/new-shop-seed.php from $source; do not edit by hand, make it again (see that tool).", ''];
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if (in_array($table, RPOS_SEED_SKIP, true)) {
            continue;
        }
        $st = $db->query('SELECT * FROM "' . $table . '" ORDER BY rowid');
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($table === 'app_config') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => !in_array($row['key'], RPOS_SEED_DROP_CONFIG, true)));
        }
        if ($rows === []) {
            continue;
        }
        $cols = '"' . implode('", "', array_keys($rows[0])) . '"';
        $out[] = "-- $table: " . count($rows) . ' row(s)';
        foreach ($rows as $row) {
            if ($table === 'app_config' && in_array($row['key'], RPOS_SEED_BLANK_CONFIG, true)) {
                $row['value'] = '';
            }
            if ($table === 'employees' && \Radiance\Support::is_name((string) $row['username'])) {
                $row['password'] = \Radiance\Support::UNUSABLE_HASH;
            } elseif ($table === 'employees' && (int) $row['person_id'] === 2) {
                // the admin's password is always the one tools/new-shop.php is given: the seed carries no hash anyone could know
                $row['password'] = RPOS_SEED_ADMIN_LOCKED;
            }
            $out[] = 'INSERT INTO "' . $table . '" (' . $cols . ') VALUES (' . implode(', ', array_map('rpos_seed_value', array_values($row))) . ');';
        }
        $out[] = '';
    }
    $out[] = '-- the AUTOINCREMENT counters, as the install\'s AUTO_INCREMENT left them';
    $out[] = 'DELETE FROM sqlite_sequence;';
    foreach ($db->query('SELECT name, seq FROM sqlite_sequence ORDER BY name')->fetchAll(PDO::FETCH_NUM) as [$name, $seq]) {
        if (!in_array($name, RPOS_SEED_SKIP, true)) {
            $out[] = 'INSERT INTO sqlite_sequence (name, seq) VALUES (' . rpos_seed_value((string) $name) . ', ' . (int) $seq . ');';
        }
    }

    return implode("\n", $out) . "\n";
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $file = (string) ($_SERVER['argv'][1] ?? '');
    if (!is_file($file)) {
        fwrite(STDERR, "usage: php tools/new-shop-seed.php <seed.sqlite> > deploy/new-shop-seed.sql\n");
        exit(2);
    }
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    echo rpos_seed_sql($db, basename($file));
}

#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/staging-sanitize.php: make a fresh copy of a shop's file safe to keep as a staging shop (radiance-flow#16;
 * owner's dialogs 2026-11-17). Run as the staging user against the copy, never against a live shop: it refuses a
 * tenant folder whose .env does not say RPOS_STAGING=1. No network.
 *
 *   RPOS_STAGING_PASSWORD_HASH='<bcrypt>' php tools/staging-sanitize.php <tenant dir> [<db file>]
 *
 * The db file is <tenant dir>/pos.sqlite unless given (the ribs02 refresh, ribs02-base staging/posv3/staging-refresh.sh, passes pos.sqlite.new).
 * - employees: EVERY password, `super` included, becomes the bcrypt hash in RPOS_STAGING_PASSWORD_HASH (hash_version 2;
 *   the plain password is never seen here): one staging password for all (owner, 2026-11-17)
 * - Radiance ID cache: not retired, the back-step marker cleared, and its tables emptied (cache, outbox, compare, decide,
 *   epoch, banned, tries, undo, mismatch)
 * - app_config: every key of Sync\Tables::SECRET_CONFIG_KEYS blank, gcaptcha_enable 0, `company` starts "STAGING · " (once)
 * - people: email p<id>@staging.invalid, phone 0900 + the id on 7 digits, address_1, address_2, city, state, zip, country,
 *   comments blank; names and sales stay
 * - contacts ("Itago ang contacts"): customers and suppliers tax_id (a TIN-shaped 000-000-<id>, so the BIR reports still
 *   read a TIN) and account_number (STG-<id>, unique); SC/PWD/SP buyers' id_number (STG-<sale>), tin, child_name and
 *   child_birth_date (the year kept, 1 January); the BIR supplier's registered address and zip; the free-text notes
 *   (sales, receivings, inventory, supplier orders, supplier papers, cash moves, wallet counts) blank, an order's sent_to an
 *   order-<id>@staging.invalid; the activity log's
 *   ip and before/after JSON (but item.price rows, the investigation reads them); sessions and Wi-Fi sightings deleted;
 *   events deleted; the sync log's data, cols and delta and the sync conflicts' lost_value emptied
 * - devices and push: no real paired device or pass may work here: phones (and their links, signatures, push queue),
 *   devices (and their people tokens, links, signatures, copies), clock devices, web passes, the passkeys (their RP id is
 *   the host's), Google links are deleted; the BIR machine's device_token and the person_auth user_handle cleared
 * - a few tables lock their rows against any change (a completed sale, its buyer, the activity log: Annex B 10(c)); the
 *   sanitizer drops each such trigger inside its transaction, changes the rows, and creates it again from its own SQL
 * Every step is skipped when its table or column is not in the file (the copy may be older than this release).
 * Safe to run twice. Exit 0 and one summary line; 1 a step failed (nothing of the run is kept); 2 bad use.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

const RPOS_STAGING_PREFIX = 'STAGING · ';

function rpos_sanitize_has_table(PDO $db, string $table): bool
{
    $st = $db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    $st->execute([$table]);

    return (int) $st->fetchColumn() === 1;
}

function rpos_sanitize_has_columns(PDO $db, string $table, string ...$columns): bool
{
    if (!rpos_sanitize_has_table($db, $table)) {
        return false;
    }
    $have = array_column($db->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');

    return array_diff($columns, $have) === [];
}

/**
 * $prefix: the tests' shop_ table prefix (a shop file has none); the SQL below names a table as {table}
 * @return array<string, int> what each step changed (rows)
 */
function rpos_staging_sanitize(PDO $db, string $password_hash, string $prefix = ''): array
{
    if (preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/D', $password_hash) !== 1) {
        throw new InvalidArgumentException('RPOS_STAGING_PASSWORD_HASH is not a bcrypt hash');
    }
    $sql = static fn (string $q): string => (string) preg_replace('/\{(\w+)\}/', '"' . $prefix . '$1"', $q);
    $has = static fn (string $table, string ...$columns): bool => rpos_sanitize_has_columns($db, $prefix . $table, ...$columns);
    $done = ['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'contacts' => 0, 'devices' => 0];
    // a step that changes rows of one table: SET and WHERE as SQL with {table} names; the columns it needs are checked first
    $change = static function (string $key, string $table, array $columns, string $set, string $where) use (&$done, $db, $sql, $has): void {
        if ($has($table, ...$columns)) {
            $done[$key] += $db->exec($sql('UPDATE {' . $table . '} SET ' . $set . ' WHERE ' . $where));
        }
    };
    // the same for DELETE
    $remove = static function (string $key, string $table) use (&$done, $db, $sql, $has): void {
        if ($has($table)) {
            $done[$key] += $db->exec($sql('DELETE FROM {' . $table . '}'));
        }
    };
    // triggers that lock rows (see the header): dropped inside the transaction, created again from their own SQL before the commit
    $locks = [];
    foreach (['rpos_sales__locked_update', 'rpos_discount_buyers__locked_update', 'rpos_activity__no_update'] as $name) {
        $st = $db->prepare("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = ?");
        $st->execute([$name]);
        $trigger = $st->fetchColumn();
        if (is_string($trigger) && $trigger !== '') {
            $locks[$name] = $trigger;
        }
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        // every password, super's too (one staging password for all); this also replaces a Radiance ID marker (a retired shop's)
        if ($has('employees', 'password', 'hash_version')) {
            $st = $db->prepare($sql('UPDATE {employees} SET password = ?, hash_version = 2'));
            $st->execute([$password_hash]);
            $done['employees'] = $st->rowCount();
        }
        // everything a shop sealed with its ENCRYPTION_KEY lives in app_config (modules/config/lib/Rules::secret: smtp_pass,
        // mailchimp_api_key, mailchimp_list_id), all in SECRET_CONFIG_KEYS
        if ($has('app_config', 'key', 'value')) {
            require_once dirname(__DIR__) . '/core/Sync/Tables.php';
            $blank = $db->prepare($sql("UPDATE {app_config} SET value = '' WHERE key = ? AND value <> ''"));
            foreach (\Radiance\Sync\Tables::SECRET_CONFIG_KEYS as $key) {
                $blank->execute([$key]);
                $done['config'] += $blank->rowCount();
            }
            $done['config'] += $db->exec($sql("UPDATE {app_config} SET value = '0' WHERE key = 'gcaptcha_enable' AND value <> '0'"));
            $name = $db->prepare($sql("UPDATE {app_config} SET value = ? || value WHERE key = 'company' AND substr(value, 1, ?) <> ?"));
            $name->execute([RPOS_STAGING_PREFIX, mb_strlen(RPOS_STAGING_PREFIX), RPOS_STAGING_PREFIX]);
            $done['config'] += $name->rowCount();
        }
        if ($has('people', 'person_id', 'email', 'phone_number', 'address_1', 'address_2', 'zip', 'comments')) {
            $done['people'] = $db->exec($sql("UPDATE {people} SET email = 'p' || person_id || '@staging.invalid',
                phone_number = '0900' || printf('%07d', person_id), address_1 = '', address_2 = '', zip = '', comments = ''
                WHERE email <> 'p' || person_id || '@staging.invalid' OR phone_number <> '0900' || printf('%07d', person_id)
                OR address_1 <> '' OR address_2 <> '' OR zip <> '' OR comments <> ''"));
        }
        $change('people', 'people', ['city', 'state', 'country'], "city = '', state = '', country = ''", "city <> '' OR state <> '' OR country <> ''");

        // ---- contacts: a TIN stays TIN-shaped (Bir_shop::tin_parts wants 9 digits), an ID number and an account number stay non-empty
        $tin = "'000-000-' || printf('%%03d', %s %% 1000)"; // sprintf() below puts the id column in
        foreach (['customers', 'suppliers'] as $table) {
            $placeholder = sprintf($tin, 'person_id');
            $change('contacts', $table, ['person_id', 'tax_id'], "tax_id = $placeholder", "tax_id <> '' AND tax_id <> $placeholder");
            // account_number is UNIQUE: STG-<id>; a NULL or empty one stays as it is
            $change('contacts', $table, ['person_id', 'account_number'], "account_number = 'STG-' || person_id",
                "account_number IS NOT NULL AND account_number <> '' AND account_number <> 'STG-' || person_id");
        }
        $placeholder = sprintf($tin, 'sale_id');
        $date = "CASE WHEN length(child_birth_date) = 10 THEN substr(child_birth_date, 1, 4) || '-01-01' ELSE '' END";
        $buyer_set = "id_number = 'STG-' || sale_id, tin = CASE WHEN tin <> '' THEN $placeholder ELSE '' END,
            child_name = CASE WHEN child_name <> '' THEN 'Child STG-' || sale_id ELSE '' END, child_birth_date = $date";
        $buyer_where = "id_number <> 'STG-' || sale_id OR (tin <> '' AND tin <> $placeholder)
            OR (child_name <> '' AND child_name <> 'Child STG-' || sale_id) OR (child_birth_date <> '' AND child_birth_date <> ($date))";
        $change('contacts', 'rpos_discount_buyer_ids', ['person_id', 'id_number'], "id_number = 'STG-' || person_id", "id_number <> 'STG-' || person_id");
        $change('contacts', 'rpos_bir_suppliers', ['registered_address', 'zip'], "registered_address = '', zip = ''", "registered_address <> '' OR zip <> ''");
        // the free-text notes (a phone number is often typed in one); NULL stays NULL
        $change('contacts', 'rpos_orders', ['comment'], "comment = ''", "comment <> ''");
        // where an order was sent (the supplier's e-mail or number)
        $change('contacts', 'rpos_orders', ['order_id', 'sent_to'], "sent_to = 'order-' || order_id || '@staging.invalid'",
            "sent_to IS NOT NULL AND sent_to <> '' AND sent_to <> 'order-' || order_id || '@staging.invalid'");
        $change('contacts', 'receivings', ['comment'], "comment = ''", "comment IS NOT NULL AND comment <> ''");
        $change('contacts', 'inventory', ['trans_comment'], "trans_comment = ''", "trans_comment <> ''");
        $change('contacts', 'rpos_cash_moves', ['note'], "note = ''", "note <> ''");
        $change('contacts', 'rpos_supplier_papers', ['note'], "note = ''", "note <> ''");
        $change('contacts', 'rpos_wallet_counts', ['remark'], "remark = ''", "remark <> ''");
        foreach (['sessions', 'rpos_clock_seen', 'rpos_events'] as $table) {
            $remove('contacts', $table);
        }
        // rows a trigger locks (a completed sale and its buyer, the activity log): the lock off, the change, the lock on
        foreach (array_keys($locks) as $name) {
            $db->exec('DROP TRIGGER "' . $name . '"');
        }
        $change('contacts', 'sales', ['comment'], "comment = ''", "comment IS NOT NULL AND comment <> ''");
        $change('contacts', 'rpos_discount_buyers', ['sale_id', 'id_number', 'tin', 'child_name', 'child_birth_date'], $buyer_set, $buyer_where);
        $change('contacts', 'rpos_activity', ['ip'], "ip = ''", "ip <> ''");
        // before/after hold the old and new values of an edited row (a person's phone number); the investigation reads
        // only the item.price rows, which hold prices: those stay
        $change('contacts', 'rpos_activity', ['before_json', 'after_json', 'action'], 'before_json = NULL, after_json = NULL',
            "(before_json IS NOT NULL OR after_json IS NOT NULL) AND action NOT LIKE 'item.price%'");
        foreach ($locks as $trigger) {
            $db->exec($trigger);
        }

        // ---- devices: nothing paired with the real shop may work against staging (a phone's or a device's public key and
        // token hash would still check out), so every pairing is deleted
        $change('devices', 'rpos_machines', ['device_token'], 'device_token = NULL', 'device_token IS NOT NULL');
        $change('devices', 'rpos_person_auth', ['user_handle'], 'user_handle = NULL', 'user_handle IS NOT NULL');
        foreach (['rpos_phones', 'rpos_phone_links', 'rpos_phone_sigs', 'rpos_push_queue', 'rpos_devices', 'rpos_device_people', 'rpos_device_links',
            'rpos_device_sigs', 'rpos_device_copies', 'rpos_device_copy_makes', 'rpos_clock_devices', 'rpos_web_passes',
            'rpos_passkeys', 'rpos_passkey_challenges', 'rpos_person_google', 'rpos_google_challenges'] as $table) {
            $remove('devices', $table);
        }
        // the Radiance ID cache last: the steps above may have fired the triggers that queue a message to it
        if ($has('rpos_iam_cache_state', 'retired_at', 'back_at', 'back_pending', 'signed_step', 'signed_step_at')) {
            $done['iam'] += $db->exec($sql('UPDATE {rpos_iam_cache_state} SET retired_at = NULL, back_at = NULL, back_pending = 0, signed_step = NULL, signed_step_at = 0
                WHERE retired_at IS NOT NULL OR back_at IS NOT NULL OR back_pending <> 0 OR signed_step IS NOT NULL OR signed_step_at <> 0'));
        }
        foreach (['rpos_iam_cache', 'rpos_iam_outbox', 'rpos_iam_compare', 'rpos_iam_decide', 'rpos_iam_epoch', 'rpos_iam_banned',
            'rpos_iam_cache_tries', 'rpos_iam_cache_undo', 'rpos_iam_mismatch'] as $table) {
            if ($has($table)) {
                $done['iam'] += $db->exec($sql('DELETE FROM {' . $table . '}'));
            }
        }
        // the sync log last: the changes above (the triggers of a shop with device sync on) wrote their new rows into it
        $change('contacts', 'rpos_sync_log', ['data', 'cols', 'delta'], 'data = NULL, cols = NULL, delta = NULL', 'data IS NOT NULL OR cols IS NOT NULL OR delta IS NOT NULL');
        $change('contacts', 'rpos_sync_conflicts', ['lost_value'], 'lost_value = NULL', 'lost_value IS NOT NULL');
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->exec('ROLLBACK');
        }
        throw $e;
    }

    return $done;
}

function rpos_staging_sanitize_main(array $argv): int
{
    $dir = rtrim($argv[1] ?? '', '/');
    $hash = (string) getenv('RPOS_STAGING_PASSWORD_HASH');
    $file = ($argv[2] ?? '') !== '' ? $argv[2] : $dir . '/pos.sqlite';
    if ($dir === '' || !is_file($file) || $hash === '') {
        fwrite(STDERR, "usage: RPOS_STAGING_PASSWORD_HASH='<bcrypt>' php tools/staging-sanitize.php <tenant dir> [<db file>]\n");

        return 2;
    }
    require_once dirname(__DIR__) . '/core/Env.php';
    $env = is_file($dir . '/.env') ? \Radiance\Env::parse((string) file_get_contents($dir . '/.env')) : [];
    if (($env['RPOS_STAGING'] ?? '') !== '1') {
        fwrite(STDERR, "staging-sanitize: $dir/.env does not say RPOS_STAGING=1: not touching it\n");

        return 2;
    }
    try {
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = 5000');
        $done = rpos_staging_sanitize($db, $hash);
        echo 'staging-sanitize ' . basename($dir) . ': ' . implode(' ', array_map(static fn (string $k, int $v): string => "$k=$v", array_keys($done), $done)) . "\n";

        return 0;
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, 'staging-sanitize: ' . $e->getMessage() . "\n");

        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, 'staging-sanitize: failed, nothing kept: ' . $e->getMessage() . "\n");

        return 1;
    }
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_staging_sanitize_main($_SERVER['argv']));
}

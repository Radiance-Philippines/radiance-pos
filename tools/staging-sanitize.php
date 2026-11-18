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
 *   comments blank; sales stay
 * - names, chat, notices and GPS (owner, 2026-11-17, Data Privacy Act: "Hide names too"): staging shows no real person.
 *   people.first_name / last_name become "Staff <id>" (an employee), "Supplier <id>" (a supplier's contact) or "Customer <id>"
 *   (everyone else); SC/PWD/SP buyers' name "Buyer <sale>"; the names printed in a Z/X reading's stored lines become the same
 *   placeholders; chat message bodies "(hidden on staging)", chat file names "file-<id>", mention cards and @names hidden,
 *   notice titles "Notice <id>" and messages "(hidden on staging)"; the activity log's summary line blank (item.price rows
 *   keep theirs), void / return / cash-move / e-wallet / draft reasons and the cash counts' notes blank; punches and
 *   refused punches lose latitude, longitude, accuracy and distance (0, NULL for a refusal; a Wi-Fi punch's -1 stays), a punch
 *   fix's reason is hidden, and both hash chains are worked out again so the timesheet still reads whole.
 *   STAY: usernames (so people can sign in), and business names (company, agency, registered name, the shop's own
 *   name and address, branches, items, categories, suppliers' company names)
 * - contacts ("Itago ang contacts"): customers and suppliers tax_id (a TIN-shaped 000-000-<id>, so the BIR reports still
 *   read a TIN) and account_number (STG-<id>, unique); SC/PWD/SP buyers' id_number (STG-<sale>), tin, child_name and
 *   child_birth_date (the year kept, 1 January); the BIR supplier's registered address and zip; the free-text notes
 *   (sales, receivings, inventory, supplier orders, supplier papers, cash moves, wallet counts) blank, an order's sent_to an
 *   order-<id>@staging.invalid; the activity log's
 *   ip and before/after JSON (but item.price rows, the investigation reads them); sessions and Wi-Fi sightings deleted;
 *   events deleted; the sync log's data, cols and delta and the sync conflicts' lost_value emptied
 * - incoming webhooks (#382): every delivery's body, headers, address, result and action reference blanked, every hook's secret
 *   deleted, its mapping emptied and the hook switched off; the replay nonces and the rate counts deleted
 * - devices and push: no real paired device or pass may work here: phones (and their links, signatures, push queue),
 *   devices (and their people tokens, links, signatures, copies), clock devices, web passes, the passkeys (their RP id is
 *   the host's), Google links are deleted; the BIR machine's device_token and the person_auth user_handle cleared
 * - a few tables lock their rows against any change (a completed sale, its buyer, the activity log, voids, returns, e-wallet
 *   entries, punches and punch fixes: Annex B 10(c)); the sanitizer drops each such trigger inside its transaction, changes the
 *   rows, and creates it again from its own SQL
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
 * Replaces every string that is exactly a real person's full name (a Z or X reading's stored lines), anywhere in decoded JSON
 * @param array<mixed> $json
 * @param array<string, string> $names full name => placeholder
 * @return array<mixed>
 */
function rpos_sanitize_names(array $json, array $names, bool &$changed): array
{
    foreach ($json as $k => $v) {
        if (is_array($v)) {
            $json[$k] = rpos_sanitize_names($v, $names, $changed);
        } elseif (is_string($v) && isset($names[trim($v)]) && $names[trim($v)] !== $v) {
            $json[$k] = $names[trim($v)];
            $changed = true;
        }
    }

    return $json;
}

/**
 * The punch and punch-fix hash chains worked out again after their fields were masked (core/TimeClock::hash, punch_fields and
 * broken(): the same fields, so the timesheet still finds both chains whole)
 * @return int rows whose hash changed
 */
function rpos_sanitize_rehash(PDO $db, string $prefix): int
{
    $n = 0;
    $prev = str_repeat('0', 64);
    $hash = static fn (string $prev, array $fields): string => hash('sha256', $prev . '|' . implode('|', array_map('strval', $fields)));
    if (rpos_sanitize_has_columns($db, $prefix . 'rpos_punches', 'punch_id', 'person_id', 'location_id', 'kind', 'at', 'phone_id', 'lat', 'lng', 'accuracy', 'distance', 'window', 'prev_hash', 'hash')) {
        $put = $db->prepare('UPDATE "' . $prefix . 'rpos_punches" SET prev_hash = ?, hash = ? WHERE punch_id = ?');
        foreach ($db->query('SELECT * FROM "' . $prefix . 'rpos_punches" ORDER BY punch_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fields = [(int) $r['person_id'], (int) $r['location_id'], (string) $r['kind'], (string) $r['at'], (int) $r['phone_id'],
                number_format((float) $r['lat'], 6, '.', ''), number_format((float) $r['lng'], 6, '.', ''), (string) round((float) $r['accuracy'], 1), (int) $r['distance'], (int) $r['window']];
            if (($r['proof'] ?? 'location') !== 'location') {
                $fields[] = (string) $r['proof'];
            }
            $now = $hash($prev, $fields);
            if ($r['prev_hash'] !== $prev || $r['hash'] !== $now) {
                $put->execute([$prev, $now, $r['punch_id']]);
                $n++;
            }
            $prev = $now;
        }
    }
    if (rpos_sanitize_has_columns($db, $prefix . 'rpos_punch_fixes', 'fix_id', 'punch_id', 'person_id', 'location_id', 'kind', 'at', 'reason', 'made_by', 'made_at', 'prev_hash', 'hash')) {
        $put = $db->prepare('UPDATE "' . $prefix . 'rpos_punch_fixes" SET prev_hash = ?, hash = ? WHERE fix_id = ?');
        $prev = str_repeat('0', 64);
        foreach ($db->query('SELECT * FROM "' . $prefix . 'rpos_punch_fixes" ORDER BY fix_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $now = $hash($prev, [$r['punch_id'] === null ? '' : (int) $r['punch_id'], (int) $r['person_id'], (int) $r['location_id'], (string) $r['kind'], (string) $r['at'], (string) $r['reason'], (int) $r['made_by'], (string) $r['made_at']]);
            if ($r['prev_hash'] !== $prev || $r['hash'] !== $now) {
                $put->execute([$prev, $now, $r['fix_id']]);
                $n++;
            }
            $prev = $now;
        }
    }

    return $n;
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
    $done = ['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'contacts' => 0, 'devices' => 0, 'names' => 0, 'gps' => 0];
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
    foreach (['rpos_sales__locked_update', 'rpos_discount_buyers__locked_update', 'rpos_activity__no_update',
        'rpos_voids__no_update', 'rpos_sale_returns__no_update', 'rpos_wallet_entries__locked_update',
        'rpos_punches__no_update', 'rpos_punch_fixes__no_update'] as $name) {
        $st = $db->prepare("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = ?");
        $st->execute([$prefix . $name]);
        $trigger = $st->fetchColumn();
        if (is_string($trigger) && $trigger !== '') {
            $locks[$prefix . $name] = $trigger;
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

        // ---- names (owner, 2026-11-17): a person is "<role> <person_id>"; usernames and business names stay
        $roles = [];
        if ($has('employees', 'person_id')) {
            $roles[] = "WHEN EXISTS (SELECT 1 FROM {employees} e WHERE e.person_id = {people}.person_id) THEN 'Staff'";
        }
        if ($has('suppliers', 'person_id')) {
            $roles[] = "WHEN EXISTS (SELECT 1 FROM {suppliers} s WHERE s.person_id = {people}.person_id) THEN 'Supplier'";
        }
        $role = 'CASE ' . implode(' ', $roles) . " ELSE 'Customer' END";
        if ($has('people', 'person_id', 'first_name', 'last_name')) {
            // a Z or X reading keeps the cashier's name in its stored lines: the real names first, while they can still be found
            $found = [];
            foreach ($db->query($sql("SELECT person_id, first_name, last_name, $role AS role FROM {people}"))->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $full = trim($p['first_name'] . ' ' . $p['last_name']);
                if ($full !== '' && !isset($found[$full])) {
                    $found[$full] = $p['role'] . ' ' . $p['person_id'];
                }
            }
            if ($has('rpos_z_readings', 'z_id', 'figures')) {
                $put = $db->prepare($sql('UPDATE {rpos_z_readings} SET figures = ? WHERE z_id = ?'));
                foreach ($db->query($sql('SELECT z_id, figures FROM {rpos_z_readings}'))->fetchAll(PDO::FETCH_ASSOC) as $z) {
                    $json = json_decode((string) $z['figures'], true);
                    if (!is_array($json)) {
                        continue;
                    }
                    $changed = false;
                    $json = rpos_sanitize_names($json, $found, $changed);
                    if ($changed) {
                        $put->execute([json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $z['z_id']]);
                        $done['names']++;
                    }
                }
            }
            $done['names'] += $db->exec($sql("UPDATE {people} SET first_name = $role, last_name = CAST(person_id AS TEXT)
                WHERE first_name <> $role OR last_name <> CAST(person_id AS TEXT)"));
        }
        // staff chat: what was said, the files' names, the cards of what was mentioned, the @names
        $change('names', 'rpos_chat_messages', ['body'], "body = '(hidden on staging)'", "body <> '(hidden on staging)'");
        $change('names', 'rpos_chat_files', ['file_id', 'name'], "name = 'file-' || file_id", "name <> 'file-' || file_id");
        $change('names', 'rpos_chat_mentions', ['label', 'sub'], "label = '(hidden on staging)', sub = ''", "label <> '(hidden on staging)' OR sub <> ''");
        $change('names', 'rpos_chat_people', ['person_id', 'label'], "label = 'Person ' || person_id", "label <> 'Person ' || person_id");
        // notices (titles and messages are typed by people)
        $change('names', 'notices', ['notice_id', 'title', 'message'], "title = 'Notice ' || notice_id, message = '(hidden on staging)'",
            "title <> 'Notice ' || notice_id OR message <> '(hidden on staging)'");
        // free text of a cashier or a manager (a reason, a count's note): the same as the notes above
        $change('names', 'cash_up', ['description'], "description = ''", "description <> ''");
        $change('names', 'rpos_cash_moves', ['void_reason'], "void_reason = ''", "void_reason <> ''");
        $change('names', 'rpos_receiving_drafts', ['reason'], "reason = ''", "reason <> ''");
        // a refused punch's place (nothing locks this table)
        $change('gps', 'rpos_punch_refusals', ['distance', 'accuracy'], 'distance = NULL, accuracy = NULL', 'distance IS NOT NULL OR accuracy IS NOT NULL');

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
        $buyer_set = "name = 'Buyer ' || sale_id, id_number = 'STG-' || sale_id, tin = CASE WHEN tin <> '' THEN $placeholder ELSE '' END,
            child_name = CASE WHEN child_name <> '' THEN 'Child STG-' || sale_id ELSE '' END, child_birth_date = $date";
        $buyer_where = "name <> 'Buyer ' || sale_id OR id_number <> 'STG-' || sale_id OR (tin <> '' AND tin <> $placeholder)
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
        $change('contacts', 'rpos_discount_buyers', ['sale_id', 'name', 'id_number', 'tin', 'child_name', 'child_birth_date'], $buyer_set, $buyer_where);
        $change('contacts', 'rpos_activity', ['ip'], "ip = ''", "ip <> ''");
        // before/after hold the old and new values of an edited row (a person's phone number); the investigation reads
        // only the item.price rows, which hold prices: those stay
        $change('contacts', 'rpos_activity', ['before_json', 'after_json', 'action'], 'before_json = NULL, after_json = NULL',
            "(before_json IS NOT NULL OR after_json IS NOT NULL) AND action NOT LIKE 'item.price%'");
        // the activity log's summary line names people ("Ana Santos · Pixel 7", a void's reason): blank, but an item.price row's stays
        $change('names', 'rpos_activity', ['summary', 'action'], "summary = ''", "summary <> '' AND action NOT LIKE 'item.price%'");
        // reasons typed with a void, a return, an e-wallet entry
        $change('names', 'rpos_voids', ['reason_text'], "reason_text = ''", "reason_text <> ''");
        $change('names', 'rpos_sale_returns', ['reason_text'], "reason_text = ''", "reason_text <> ''");
        $change('names', 'rpos_wallet_entries', ['reason', 'void_reason', 'customer_last4'], "reason = '', void_reason = '', customer_last4 = ''",
            "reason <> '' OR void_reason <> '' OR customer_last4 <> ''");
        // staff location: a punch's place and distance (a Wi-Fi punch keeps its -1: no location was used); then the chains again
        $change('gps', 'rpos_punches', ['lat', 'lng', 'accuracy', 'distance'], 'lat = 0, lng = 0, accuracy = 0, distance = CASE WHEN distance < 0 THEN distance ELSE 0 END',
            'lat <> 0 OR lng <> 0 OR accuracy <> 0 OR distance > 0');
        $change('names', 'rpos_punch_fixes', ['reason'], "reason = '(hidden on staging)'", "reason <> '(hidden on staging)'");
        $done['gps'] += rpos_sanitize_rehash($db, $prefix);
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
        // ---- incoming webhooks (#382): what a provider posted to the real shop (orders, payments, names, phone numbers) never
        // reaches staging: every delivery's body, headers, address and result are blanked (the rows stay, so the list reads
        // as a list), the secrets are deleted and every hook is switched off (a hook without a secret answers nothing anyway)
        $change('devices', 'rpos_hook_deliveries', ['body', 'headers', 'ip', 'result', 'action_ref', 'reference'], "body = '', headers = '{}', ip = '', result = '', action_ref = '', reference = ''",
            "body <> '' OR headers <> '{}' OR ip <> '' OR result <> '' OR action_ref <> '' OR reference <> ''");
        $change('devices', 'rpos_hooks', ['secret', 'enabled', 'mapping'], "secret = '', enabled = 0, mapping = '{}'", "secret <> '' OR enabled <> 0 OR mapping <> '{}'");
        foreach (['rpos_hook_nonces', 'rpos_hook_rate'] as $table) {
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

/**
 * The CLI rewrites a file only when it is a staging copy on ribs02 (PM review): this tool ships in every release, also to
 * Hostinger, and a wrong <db file> would rewrite a paying shop's names, passwords and time clock. null = allowed, else why
 * not. All must hold: the file inside the tenant dir; the tenant dir under /srv/data/staging/; the STAGING marker in the
 * radiance-pos home that holds that dir (<home>/tenants/<slug>, so the marker belongs to this very tree, not to an env);
 * the host is ribs02. Tests only: RPOS_STAGING_SANITIZE_TEST_ROOT stands in for /srv/data/staging and skips the host;
 * the marker is always required.
 */
function rpos_staging_sanitize_refusal(string $dir, string $file): ?string
{
    require_once dirname(__DIR__) . '/core/Staging.php';
    $test_root = (string) getenv('RPOS_STAGING_SANITIZE_TEST_ROOT');
    $root = $test_root !== '' ? realpath($test_root) : '/srv/data/staging';
    if ($root === false) {
        return "the test root $test_root does not exist";
    }
    $host = php_uname('n');
    if ($test_root === '' && $host !== 'ribs02') {
        return "this host is $host, not ribs02";
    }
    $real_dir = realpath($dir);
    if ($real_dir === false || !str_starts_with($real_dir . '/', rtrim($root, '/') . '/')) {
        return "$dir is not under $root/";
    }
    $real_file = realpath($file);
    if ($real_file === false || !str_starts_with($real_file, $real_dir . '/')) {
        return "$file is not inside $dir";
    }
    if (!\Radiance\Staging::marked(dirname($real_dir, 2))) {
        return 'no STAGING marker in ' . dirname($real_dir, 2) . ' (deploy/staging-deploy.sh makes it, only on ribs02)';
    }

    return null;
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
    $why = rpos_staging_sanitize_refusal($dir, $file);
    if ($why !== null) {
        fwrite(STDERR, "staging-sanitize: REFUSED: $why\n");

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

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
 * - employees: every password except `super` becomes the bcrypt hash in RPOS_STAGING_PASSWORD_HASH (hash_version 2;
 *   the plain password is never seen here); `super` keeps its own
 * - Radiance ID cache: not retired, the back-step marker cleared, and its tables emptied (cache, outbox, compare, decide,
 *   epoch, banned, tries, undo, mismatch)
 * - app_config: every key of Sync\Tables::SECRET_CONFIG_KEYS blank, gcaptcha_enable 0, `company` starts "STAGING · " (once)
 * - people: email p<id>@staging.invalid, phone 0900 + the id on 7 digits, address_1, address_2, zip, comments blank;
 *   names and sales stay
 * - devices and push: phones' push_token, the push queue, the passkeys (their RP id is the host's), Google links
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
    $done = ['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'devices' => 0];
    $db->exec('BEGIN IMMEDIATE');
    try {
        // every password but super's; a Radiance ID marker (a retired shop's) is never a password, super's included
        if ($has('employees', 'username', 'password', 'hash_version')) {
            $st = $db->prepare($sql("UPDATE {employees} SET password = ?, hash_version = 2 WHERE lower(username) <> 'super' OR password = '!radiance-id'"));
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
        if ($has('rpos_phones', 'push_token')) {
            $done['devices'] += $db->exec($sql("UPDATE {rpos_phones} SET push_token = '' WHERE push_token <> ''"));
        }
        if ($has('rpos_person_auth', 'user_handle')) {
            $done['devices'] += $db->exec($sql('UPDATE {rpos_person_auth} SET user_handle = NULL WHERE user_handle IS NOT NULL'));
        }
        foreach (['rpos_push_queue', 'rpos_passkeys', 'rpos_passkey_challenges', 'rpos_person_google', 'rpos_google_challenges'] as $table) {
            if ($has($table)) {
                $done['devices'] += $db->exec($sql('DELETE FROM {' . $table . '}'));
            }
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

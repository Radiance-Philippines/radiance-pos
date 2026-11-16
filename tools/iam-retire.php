<?php
/**
 * Retiring one shop's accounts to Radiance ID, and the step back, IAM P3a (radiance-pos #366; radianceph docs/IAM.md §API (P3)
 * 8; PR #138). On the POS host, after the owner's dialog for that shop (never the demo):
 *   php tools/iam-retire.php <slug>                the shop becomes Retired (idempotent: each step only when not done yet)
 *   php tools/iam-retire.php <slug> --back         the step back: the hashes put back from the cache, the shop decides at Decides again
 *   php tools/iam-retire.php <slug> --new-key      a new cache key (a lost one, or the yearly rotation) and a pull from cursor 0
 * (RPOS_HOME: another radiance-pos home.) Prints counts only: never a row, a hash, a key or a sealed value. Exit 0 once retired.
 *
 * Retiring, in order (§API (P3) 8), each step safe to run again:
 *   0. refuses the demo; a shop file without an epoch or without migration 0070; a .env not saying RADIANCE_ID=retired; Radiance
 *      ID's signed step not retired; a PHP without PASSWORD_ARGON2ID; no seal key file (tools/iam-keys.php --seal);
 *   1. drains the outbox (tools/iam-send.php's sender) so Radiance ID has every change the shop wrote;
 *   2. a re-copy "for": "retire" (tools/iam-export.php) so Radiance ID keeps EXACTLY the shop's hashes; its counts must match;
 *   3. the cache key, made when missing (run/keys/iam-cache/<slug>.key);
 *   4. a full pull (cursor 0, shop_step retiring) into rpos_iam_cache;
 *   5. every entry checked: each person the outbox mirrors has exactly one row with the same person, username (any case) and
 *      deleted flag; every box opens; every kind can be checked on this host; the row's hash IS the shop's (hash_version 2 and 3:
 *      the same string; 1: password_verify of the stored md5 against the row's md5_wrapped); no live row for a person the shop
 *      doesn't mirror. Any failure: nothing is replaced, the person ids and what differs are named;
 *   6. the markers, in ONE transaction (BEGIN IMMEDIATE, no network inside): the outbox still empty and every hash still the one
 *      checked (else "a change came in; run again"); each mirrored employee's password = "!radiance-id" and hash_version = 0;
 *      retired_at; the activity line iam.retired. From the next request the shop is Retired;
 *   7. a pull with shop_step retired: Radiance ID marks it retired in effect (if it can't be sent, the cron's next pull says it).
 * The step back (--back, and the cron within a minute whenever the file is retired and either switch is below retired): a pull when
 * Radiance ID answers (cursor 0), then ONE transaction putting each live employee's hash back from the cache (hash_version 2 for
 * bcrypt and argon2id, 3 for md5_wrapped), retired_at cleared, back_at, the cache rows emptied (the key stays), iam.unretired;
 * then a pull with shop_step back, sent until acknowledged. If Radiance ID can't be reached AND a cache row is damaged, it stops
 * and the shop stays Retired.
 * Tests: tests/RadianceIdRetireTest.php.
 */
if (PHP_SAPI !== 'cli' && !defined('RPOS_IAM_SEND_FROM_APP')) {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';
require_once dirname(__DIR__) . '/modules/db/Db.php';
require_once __DIR__ . '/iam-send.php';

/** The shop file as a Db (the tools' connection), or null when it isn't there */
function rpos_iam_retire_db(string $root, string $slug): ?Db
{
    $file = rtrim($root, '/') . '/tenants/' . $slug . '/pos.sqlite';

    return is_file($file) ? Db::connect('iam_retire_' . $slug . '_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file]) : null;
}

/**
 * The employees the outbox mirrors, as retirement checks them: person => the plain person (hash held in memory only)
 * @return array<int, array<string, mixed>>
 */
function rpos_iam_retire_mirrored(Db $db): array
{
    $zone = trim((string) ($db->value("SELECT value FROM {app_config} WHERE key = 'timezone'") ?? ''));
    $zone = $zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila';
    $out = [];
    foreach ($db->select('SELECT person_id FROM {employees} ORDER BY person_id') as $row) {
        $raw = \Radiance\RadianceIdOutbox::raw($db, (int) $row['person_id']);
        $person = $raw === null ? null : \Radiance\RadianceIdOutbox::person($raw, $zone);
        $raw = null;
        if ($person !== null) {
            $out[$person['person']] = $person;
        }
    }

    return $out;
}

/**
 * Step 5: every mirrored person against the cache. Returns what differs as `what => person ids` (empty: all good), and a
 * fingerprint of each hash checked (so step 6 can tell nothing changed), never a hash
 * @param array<int, array<string, mixed>> $mirrored
 * @return array{problems: array<string, list<int>>, seen: array<int, string>}
 */
function rpos_iam_retire_verify(Db $db, string $slug, string $key, array $mirrored, bool $restored = false): array
{
    $problems = [];
    $seen = [];
    $rows = [];
    foreach ($db->select('SELECT * FROM {' . \Radiance\RadianceIdCache::TABLE . '}') as $row) {
        $rows[(int) $row['person_id']] = $row;
    }
    foreach ($mirrored as $id => $person) {
        $seen[$id] = hash('sha256', (string) $person['hash'] . '|' . (string) $person['hash_version']);
        $row = $rows[$id] ?? null;
        if ($row === null) {
            $problems['missing'][] = $id;
            continue;
        }
        if (!$restored && mb_strtolower((string) $row['username']) !== mb_strtolower((string) $person['username'])) {
            $problems['username'][] = $id;
        }
        if (!$restored && (int) $row['deleted'] !== ($person['deleted'] ? 1 : 0)) {
            $problems['deleted'][] = $id;
        }
        $secrets = \Radiance\RadianceIdCache::open_box($key, $slug, $row, (string) $row['box']);
        if ($secrets === null) {
            $problems['box'][] = $id;
            continue;
        }
        $kind = $row['kind'] === null ? null : (string) $row['kind'];
        if ($kind === null || !\Radiance\RadianceIdCache::can_check($kind)) {
            $problems['kind'][] = $id;
            continue;
        }
        $hash = (string) $secrets['hash'];
        if ($restored) {
            // Radiance ID is the master: the restored file's old hash is not compared, the file follows it (the markers replace it)
            $secrets = ['hash' => null, 'totp' => null];
            $hash = '';
            continue;
        }
        $same = match ((int) $person['hash_version']) {
            1 => $kind === 'md5_wrapped' && password_verify(strtolower((string) $person['hash']), $hash),
            3 => $kind === 'md5_wrapped' && hash_equals((string) $person['hash'], $hash),
            default => $kind !== 'md5_wrapped' && hash_equals((string) $person['hash'], $hash),
        };
        if (!$same) {
            $problems['hash'][] = $id;
        }
        $secrets = ['hash' => null, 'totp' => null];
        $hash = '';
    }
    foreach ($rows as $id => $row) {
        if ((int) $row['deleted'] === 0 && !isset($mirrored[$id])) {
            $problems['extra'][] = $id;
        }
    }

    return ['problems' => $problems, 'seen' => $seen];
}

function rpos_iam_retire_say($out, string $text): void
{
    fwrite($out, 'iam-retire: ' . $text . "\n");
}

/**
 * Retire one shop (steps 0 to 7). $now: for the tests
 * @param resource $out
 * @param resource $err
 */
function rpos_iam_retire(string $root, string $slug, bool $new_key, $out, $err, ?int $now = null): int
{
    // a new key takes the sender's lock, as the step back does: no cron pull seals rows with the old key during the switch
    if ($new_key) {
        $lock = rpos_iam_retire_lock(rtrim($root, '/'));
        if ($lock === null) {
            fwrite($err, "iam-retire: another run is sending; this one leaves it to that: try again in a minute; nothing changed\n");

            return 1;
        }
        try {
            return rpos_iam_retire_run($root, $slug, true, $out, $err, $now);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    return rpos_iam_retire_run($root, $slug, false, $out, $err, $now);
}

/**
 * @param resource $out
 * @param resource $err
 */
function rpos_iam_retire_run(string $root, string $slug, bool $new_key, $out, $err, ?int $now = null): int
{
    $now ??= time();
    $root = rtrim($root, '/');
    $refuse = static function (string $why) use ($err, $slug): int {
        fwrite($err, 'iam-retire: ' . $slug . ': ' . $why . "; nothing changed\n");

        return 1;
    };
    // ---- step 0: the refusals
    if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1 || $slug === 'demo') {
        return $refuse('never the demo shop (or not a shop slug)');
    }
    $env = @file_get_contents($root . '/tenants/' . $slug . '/.env');
    if (!is_string($env) || \Radiance\RadianceIdDecide::mode(\Radiance\Env::parse($env)) !== \Radiance\RadianceIdDecide::RETIRED) {
        return $refuse('its .env does not say RADIANCE_ID=retired');
    }
    if (!defined('PASSWORD_ARGON2ID') || !\Radiance\RadianceIdCache::can_check('argon2id')) {
        return $refuse('this PHP has no PASSWORD_ARGON2ID, which the cache may need');
    }
    if (\Radiance\RadianceIdCache::seal_pair($root) === null) {
        return $refuse('no seal key file (php tools/iam-keys.php --seal) or it is readable by others');
    }
    if (!\Radiance\RadianceId::ready()) {
        return $refuse('Radiance ID is not set up here (its keys, or run/keys/iam-host)');
    }
    $db = rpos_iam_retire_db($root, $slug);
    if ($db === null) {
        return $refuse('no shop file');
    }
    \Radiance\RadianceIdCompare::use_shop($slug);
    $state = \Radiance\RadianceIdCache::state($db);
    if ($state === null) {
        return $refuse('the shop file has no migration 0070 yet: php tools/migrate.php');
    }
    if (\Radiance\RadianceIdEpoch::read($db->pdo(), \Radiance\RadianceIdDecide::prefix()) === null) {
        return $refuse('the shop file has no Radiance ID epoch (php tools/iam-epoch.php ' . $slug . ')');
    }
    $retired = $state['retired_at'] !== null;
    $file = $root . '/tenants/' . $slug . '/pos.sqlite';

    // a shop file restored from a backup at a shop Radiance ID already has retired in effect (docs/RADIANCE-ID.md): Radiance ID is the
    // master. Nothing of the restored file's accounts is sent (no drain, no re-copy: an import is refused `retired`); the tool pulls
    // everything into it and puts the markers back
    $restored = false;
    if (!$retired) {
        $probe = \Radiance\RadianceIdPull::run($db, $slug, $root, 'retiring', $now, ['limit' => 1, 'apply' => false, 'cursor' => 0, 'fallbacks' => false]);
        if ($probe['stopped'] !== null || $probe['step'] !== 'retired') {
            return $refuse("Radiance ID's signed step for this shop is not retired" . ($probe['stopped'] !== null ? ' (' . $probe['stopped'] . ')' : ''));
        }
        $restored = $probe['retired'] === true;
        if ($restored) {
            rpos_iam_retire_say($out, 'Radiance ID has this shop retired in effect already (a restored file): nothing of this file\'s accounts is sent; everything is pulled into it');
        }
    }
    if (!$retired && !$restored) {
        // ---- step 1: the outbox drained
        for ($i = 0; $i < 5; $i++) {
            $r = rpos_iam_send_shop($slug, $file, $root);
            if ($r['stopped'] !== null) {
                return $refuse('the outbox could not be drained (stopped: ' . $r['stopped'] . ')');
            }
            if ($r['left'] === 0) {
                break;
            }
        }
        if ($r['left'] !== 0) {
            return $refuse('the outbox still has ' . $r['left'] . ' change(s) waiting');
        }
        rpos_iam_retire_say($out, 'the outbox is empty and acknowledged');
        // ---- step 2: the re-copy for retirement
        try {
            [$export, $counts] = rpos_iam_export($root, $slug, $now, 'retire');
            $json = json_encode($export + ['knows' => \Radiance\RadianceId::KNOWS], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $export = null;
        } catch (Throwable $e) {
            return $refuse('the re-copy could not be made: ' . ($e instanceof RuntimeException ? $e->getMessage() : 'the shop file could not be read'));
        }
        $copy = \Radiance\RadianceId::post('import', $json);
        $json = '';
        $c = $copy['answer']['counts'] ?? [];
        if (!$copy['ok'] || ($c['people'] ?? null) !== $counts['people'] || ($c['hashes'] ?? null) !== $counts['hashes']) {
            return $refuse('the re-copy for retirement was not taken as sent (' . ($copy['error'] ?? 'counts differ') . ')');
        }
        rpos_iam_retire_say($out, sprintf('re-copied for retirement: %d people, %d hashes', $counts['people'], $counts['hashes']));
    }
    // ---- step 3: the cache key
    $key = \Radiance\RadianceIdCache::read_key($root, $slug);
    $rotated = false;
    if ($new_key && $key !== null && \Radiance\RadianceIdCache::rows_count($db) > 0) {
        // a new key for rows that exist: every row opened with the old key and sealed again with the new one in ONE transaction, the old
        // key file kept until that has succeeded. No Radiance ID needed
        $done = \Radiance\RadianceIdCache::rotate_key($db, $root, $slug);
        if (is_string($done)) {
            return $refuse($done);
        }
        $key = \Radiance\RadianceIdCache::read_key($root, $slug);
        $rotated = true;
        rpos_iam_retire_say($out, sprintf('the cache key rotated: %d rows sealed again%s (id %s); the old key is kept aside', $done[0], $done[1] > 0 ? ', ' . $done[1] . ' damaged (the next pull repairs them)' : '', \Radiance\RadianceIdCache::key_id((string) $key)));
    } elseif ($key === null || $new_key) {
        $key = \Radiance\RadianceIdCache::make_key($root, $slug, $key !== null);
        if ($key === null) {
            return $refuse('the cache key could not be made');
        }
        rpos_iam_retire_say($out, 'a cache key made (id ' . \Radiance\RadianceIdCache::key_id($key) . ')');
    }
    \Radiance\RadianceIdCache::put($db, ['key_id' => \Radiance\RadianceIdCache::key_id($key)] + (($new_key && !$rotated) || !$retired ? ['cursor' => 0] : []));
    // ---- step 4: the pull (a full one when retiring or with a new key)
    $pull = \Radiance\RadianceIdPull::run($db, $slug, $root, $retired ? 'retired' : 'retiring', $now, ['cursor' => ($new_key && !$rotated) || !$retired ? 0 : null]);
    if ($pull['stopped'] !== null && $rotated) {
        // the rotation is done locally: a pull that can't go now is only the next run's
        rpos_iam_retire_say($out, 'the pull could not go now (' . $pull['stopped'] . '): the cron\'s next pull brings what is new');

        return 0;
    }
    if ($pull['stopped'] !== null) {
        return $refuse('the pull stopped (' . $pull['stopped'] . ')');
    }
    rpos_iam_retire_say($out, sprintf('pulled %d entries in %d page(s)', $pull['applied'], $pull['pages']));
    $mirrored = rpos_iam_retire_mirrored($db);
    if ($retired) {
        rpos_iam_retire_say($out, 'already retired: pulled and checked only (' . \Radiance\RadianceIdCache::rows_count($db) . ' rows)');

        return 0;
    }
    // ---- step 5: every entry checked
    $check = rpos_iam_retire_verify($db, $slug, $key, $mirrored, $restored);
    if ($restored && isset($check['problems']['extra'])) {
        rpos_iam_retire_say($out, 'in Radiance ID but not in this file (added after the backup): person ids ' . implode(', ', array_slice($check['problems']['extra'], 0, 50)));
        unset($check['problems']['extra']);
    }
    if ($check['problems'] !== []) {
        foreach ($check['problems'] as $what => $ids) {
            fwrite($err, 'iam-retire: ' . $slug . ': ' . $what . ' differs for person ids ' . implode(', ', array_slice($ids, 0, 50)) . (count($ids) > 50 ? ' (and ' . (count($ids) - 50) . ' more)' : '') . "\n");
        }
        fwrite($err, "iam-retire: nothing is replaced; no marker was written\n");
        $mirrored = [];

        return 1;
    }
    rpos_iam_retire_say($out, sprintf('every entry checked: %d people, each one row with the shop\'s own hash', count($mirrored)));
    // ---- step 6: the markers, in one transaction (no network inside)
    $seen = $check['seen'];
    $db->pdo()->exec('PRAGMA secure_delete = ON'); // the old hashes' bytes are zeroed as they are replaced, not left in a free page
    $ok = $db->transaction(static function (Db $db) use ($seen, $slug, $now, $key, $restored): bool {
        if ($restored) {
            $db->exec('DELETE FROM {rpos_iam_outbox}'); // a restored file's old changes are never sent: Radiance ID is the master
        } elseif ((int) $db->value('SELECT COUNT(*) FROM {rpos_iam_outbox}') !== 0) {
            return false;
        }
        $now_mirrored = rpos_iam_retire_mirrored($db);
        if (array_keys($now_mirrored) !== array_keys($seen)) {
            return false;
        }
        foreach ($now_mirrored as $id => $person) {
            if (!hash_equals($seen[$id], hash('sha256', (string) $person['hash'] . '|' . (string) $person['hash_version']))) {
                return false;
            }
        }
        $now_mirrored = [];
        foreach (array_keys($seen) as $id) {
            $db->exec('UPDATE {employees} SET password = :m, hash_version = 0 WHERE person_id = :p', ['m' => \Radiance\RadianceIdCache::MARKER, 'p' => $id]);
        }
        \Radiance\RadianceIdCache::put($db, ['retired_at' => $now, 'back_pending' => 0]);
        \Radiance\Activity::log($db, 'iam.retired', 'employees', '', 'Radiance ID: this shop is retired to it: ' . count($seen) . ' people, cache key ' . \Radiance\RadianceIdCache::key_id($key), null, null, 0);

        return true;
    });
    $mirrored = [];
    if (!$ok) {
        return $refuse('a change came in; run again');
    }
    $db->pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)'); // and none left in the journal either
    rpos_iam_retire_say($out, sprintf('the markers are in for %d people: the shop is Retired from the next request', count($seen)));
    // ---- step 7: Radiance ID told
    $told = \Radiance\RadianceIdPull::run($db, $slug, $root, 'retired', $now);
    rpos_iam_retire_say($out, $told['stopped'] === null ? 'Radiance ID has marked the shop retired in effect' : 'Radiance ID could not be told now (' . $told['stopped'] . '): the cron\'s next pull says it');

    return 0;
}

/**
 * The sender's lock (run/iam-send.lock of the radiance-pos home): the step back by hand takes it, so it never runs beside a pull or a
 * send; the cron's own run already holds it and says so ($locked)
 * @return resource|null the lock to release, or null when another run holds it
 */
function rpos_iam_retire_lock(string $root)
{
    @mkdir($root . '/run', 0700, true);
    $lock = @fopen($root . '/run/iam-send.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return null;
    }

    return $lock;
}

/**
 * The step back (§API (P3) 8): by hand it takes the sender's lock first and leaves (1) when another run holds it; the cron passes
 * $locked because its run already holds it
 * @param resource $out
 * @param resource $err
 */
function rpos_iam_retire_back(string $root, string $slug, $out, $err, ?int $now = null, bool $locked = false): int
{
    $root = rtrim($root, '/');
    $lock = null;
    if (!$locked) {
        $lock = rpos_iam_retire_lock($root);
        if ($lock === null) {
            fwrite($err, "iam-retire: another run is sending; this one leaves it to that: try again in a minute\n");

            return 1;
        }
    }
    try {
        return rpos_iam_retire_back_locked($root, $slug, $out, $err, $now ?? time());
    } finally {
        if ($lock !== null) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/**
 * @param resource $out
 * @param resource $err
 */
function rpos_iam_retire_back_locked(string $root, string $slug, $out, $err, int $now): int
{
    if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1 || $slug === 'demo') {
        fwrite($err, "iam-retire: never the demo shop (or not a shop slug)\n");

        return 1;
    }
    $db = rpos_iam_retire_db($root, $slug);
    if ($db === null) {
        fwrite($err, "iam-retire: no shop file\n");

        return 1;
    }
    \Radiance\RadianceIdCompare::use_shop($slug);
    $state = \Radiance\RadianceIdCache::state($db);
    if ($state === null) {
        fwrite($err, "iam-retire: the shop file has no migration 0070\n");

        return 1;
    }
    if ($state['retired_at'] === null) {
        if ((int) $state['back_pending'] === 1) {
            $told = \Radiance\RadianceIdPull::run($db, $slug, $root, 'back', $now);
            rpos_iam_retire_say($out, $told['stopped'] === null ? 'Radiance ID has the step back' : 'the step back is still waiting to be told (' . $told['stopped'] . ')');

            return 0;
        }
        rpos_iam_retire_say($out, 'the shop is not retired: nothing to step back');

        return 0;
    }
    $key = \Radiance\RadianceIdCache::read_key($root, $slug);
    // 1: a pull when Radiance ID answers, so the hashes are its latest (from cursor 0: a damaged row is repaired too)
    $reached = false;
    if ($key !== null && \Radiance\RadianceId::ready()) {
        $pull = \Radiance\RadianceIdPull::run($db, $slug, $root, 'retired', $now, ['cursor' => 0, 'fallbacks' => false]);
        $reached = $pull['stopped'] === null;
    }
    // 2: the plan is READ and WRITTEN in one BEGIN IMMEDIATE transaction (a pull or a change can't land between): each live employee's
    // hash back from the cache; a person whose cache row says paused gets NO hash (their marker stays: the owner lifts the pause, then
    // the shop admin sets them a new password); nothing is written when Radiance ID can't be reached and a row is damaged
    $db->pdo()->exec('PRAGMA secure_delete = ON');
    $result = $db->transaction(static function (Db $db) use ($key, $slug, $reached, $now): array {
        $plan = [];
        $paused = [];
        $banned = [];
        $damaged = 0;
        foreach ($db->select('SELECT person_id FROM {employees} WHERE deleted = 0 AND password = :m', ['m' => \Radiance\RadianceIdCache::MARKER]) as $employee) {
            $row = \Radiance\RadianceIdCache::row($db, (int) $employee['person_id']);
            if ($row === null || $row['kind'] === null) {
                continue; // no password of their own
            }
            $secrets = $key !== null ? \Radiance\RadianceIdCache::open_box($key, $slug, $row, (string) $row['box']) : null;
            if ($secrets === null || $secrets['hash'] === null || $secrets['hash'] === '') {
                $damaged++;
                continue;
            }
            if ((int) ($row['banned'] ?? 0) === 1) {
                // IAM Ban: a banned person gets no hash back either (the marker stays; after the owner lifts the ban, the shop admin sets a new password)
                $banned[] = (int) $employee['person_id'];
                $secrets = ['hash' => null, 'totp' => null];
                continue;
            }
            if ((int) $row['paused'] === 1) {
                $paused[] = (int) $employee['person_id'];
                $secrets = ['hash' => null, 'totp' => null];
                continue;
            }
            $plan[(int) $employee['person_id']] = [$secrets['hash'], $row['kind'] === 'md5_wrapped' ? 3 : 2];
            $secrets = ['hash' => null, 'totp' => null];
        }
        if ($damaged > 0 && !$reached) {
            return ['stopped' => $damaged, 'given' => 0, 'paused' => [], 'banned' => []]; // nothing written
        }
        $given = 0;
        foreach ($plan as $id => [$hash, $version]) {
            $given += $db->exec('UPDATE {employees} SET password = :h, hash_version = :v WHERE person_id = :p AND password = :m', ['h' => $hash, 'v' => $version, 'p' => $id, 'm' => \Radiance\RadianceIdCache::MARKER]);
        }
        \Radiance\RadianceIdCache::put($db, ['retired_at' => null, 'back_at' => $now, 'back_pending' => 1]);
        $db->exec('DELETE FROM {' . \Radiance\RadianceIdCache::TABLE . '}'); // emptied; the key stays for a later retirement
        \Radiance\Activity::log($db, 'iam.unretired', 'employees', '', 'Radiance ID: the step back: ' . $given . ' people have their hash again, ' . count($paused) . ' paused (no hash back)' . ($banned !== [] ? ', ' . count($banned) . ' banned (no hash back)' : ''), null, null, 0);
        $plan = [];

        return ['stopped' => 0, 'given' => $given, 'paused' => $paused, 'banned' => $banned];
    });
    if ($result['stopped'] > 0) {
        fwrite($err, 'iam-retire: Radiance ID could not be reached and ' . $result['stopped'] . " cache row(s) are damaged or the key is missing: the shop stays Retired (Radiance ID decides again as soon as it answers)\n");

        return 1;
    }
    rpos_iam_retire_say($out, sprintf('stepped back: %d people have their own hash again; the shop decides at Decides from the next request', $result['given']));
    if ($result['paused'] !== []) {
        rpos_iam_retire_say($out, sprintf('paused in Radiance ID: %d person(s) get no hash back (person ids %s): after the owner lifts the pause, the shop admin sets them a new password', count($result['paused']), implode(', ', array_slice($result['paused'], 0, 50))));
    }
    if ($result['banned'] !== []) {
        rpos_iam_retire_say($out, sprintf('banned in Radiance ID: %d person(s) get no hash back (person ids %s): after the owner lifts the ban, the shop admin sets them a new password', count($result['banned']), implode(', ', array_slice($result['banned'], 0, 50))));
    }
    // 3: Radiance ID told, until acknowledged
    $told = \Radiance\RadianceIdPull::run($db, $slug, $root, 'back', $now);
    rpos_iam_retire_say($out, $told['stopped'] === null ? 'Radiance ID has the step back' : 'Radiance ID could not be told now (' . $told['stopped'] . '): the cron sends it until acknowledged');

    return 0;
}

/** The tool */
function rpos_iam_retire_main(array $argv, $out, $err): int
{
    $args = array_slice($argv, 1);
    $slug = '';
    $back = false;
    $new_key = false;
    foreach ($args as $arg) {
        if ($arg === '--back') {
            $back = true;
        } elseif ($arg === '--new-key') {
            $new_key = true;
        } elseif ($slug === '' && !str_starts_with((string) $arg, '--')) {
            $slug = (string) $arg;
        } else {
            $slug = '';
            break;
        }
    }
    if ($slug === '' || ($back && $new_key)) {
        fwrite($err, "usage: php tools/iam-retire.php <slug> [--back | --new-key]\n");

        return 2;
    }
    $root = rtrim((string) (getenv('RPOS_HOME') ?: (getenv('HOME') ?: '') . '/radiance-pos'), '/');

    return $back ? rpos_iam_retire_back($root, $slug, $out, $err) : rpos_iam_retire($root, $slug, $new_key, $out, $err);
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_iam_retire_main($_SERVER['argv'], STDOUT, STDERR));
}

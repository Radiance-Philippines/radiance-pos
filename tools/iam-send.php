<?php
/**
 * Radiance ID's sender (radiance-pos #321; radianceph docs/IAM.md §4.5 and §API 5): every shop's outbox of account
 * changes (migrations/0050, core/RadianceIdOutbox) sent to Radiance ID in order. Run by a cron on the POS v3 host once
 * the owner's dialog says so (not before):
 *   php tools/iam-send.php [<slug>]                   (RPOS_HOME: another radiance-pos home)
 *
 * - Every shop whose .env has RADIANCE_ID=shadow or decide (decide does all shadow does, #360; never the demo shop), or just <slug>: its outbox oldest first, at most
 *   500 changes a call (fewer when they would pass Radiance ID's 1 MB), signed (core/RadianceId), until it is empty.
 * - Acknowledged: everything up to acked_through is deleted from the outbox (Radiance ID has it).
 * - 409 gap: sent again from `expected`, once a batch. When the outbox no longer has `expected` (Radiance ID lost what
 *   it had acked: a restore), nothing can fill it here: that shop stops and needs a re-copy (tools/iam-export.php).
 * - The shop file's epoch (core/RadianceIdEpoch, migrations/0056; #354) goes with every batch. Before sending, the file
 *   is checked against what this host saw of it last (run/iam/<slug>.json): a file whose outbox numbers went back, or
 *   with another epoch, is a restored one and gets a new epoch (in its activity log). Radiance ID acknowledging numbers
 *   the file never gave (acked_through above its counter) means the same: a new epoch too. Until Radiance ID has taken
 *   the file's epoch (an answer with it, or a re-copy), it is asked at once (an empty batch when nothing waits), so after
 *   a new epoch the re-copy below comes now.
 * - 409 epoch_changed (§API 5 and 7: changes from another epoch than the shop's last copy): a full re-copy with the new
 *   epoch, the read-only export (tools/iam-export.php) sent to iam/shadow/import, once a run; then the changes go on (the
 *   ones up to the copy's outbox_seq are acknowledged as done). Radiance ID only says epoch_changed to a shop it has
 *   copied before, so this is never a first copy (that one stays the owner's dialog). A re-copy refused stops the shop.
 * - not_imported, not_set_up, rate_limited, unreachable, an answer whose signature doesn't check (untrusted): that shop
 *   stops, nothing is deleted, and the next run tries again. A request Radiance ID calls wrong (fix) stops it too, and so
 *   does a shop file without migration 0056 (no_epoch: tools/migrate.php).
 * - Safe to run twice: Radiance ID applies a number once and acknowledges it again, and a second run at the same time
 *   waits for nothing (run/iam-send.lock: it says so and leaves).
 * - The compares (#321 step 6, migrations/0057, core/RadianceIdCompare): after a shop's changes, when they all went (nothing
 *   left and nothing stopped, so Radiance ID's copy is current), the password sign-ins the shop queued and the sign-in's
 *   own request could not send (a host without litespeed_finish_request or fastcgi_finish_request, or Radiance ID slow
 *   or down) are sent, oldest first, at most 200 a run. A compare older than an hour or tried 3 times is dropped (counted
 *   in the error log), one Radiance ID acknowledged is deleted. Counts only: how many sent, waiting, dropped.
 * - P3a (#366, radianceph docs/IAM.md §API (P3) 4, 8): a shop whose FILE is retired (rpos_iam_cache_state.retired_at, whatever its
 *   .env says now) sends no outbox, no changes batch, no heartbeat and no compare. Instead it PULLS (core/RadianceIdPull: the
 *   entries that changed, the fallback counts, the nightly check) every run; when either switch is below `retired` (its .env, or a
 *   SIGNED answer's step) the step back runs (tools/iam-retire.php --back); a shop that has stepped back and not yet told Radiance
 *   ID sends its `back` pull until acknowledged. `.env` RADIANCE_ID=retired does everything decide does until the retirement tool ran.
 * Prints counts only, never a change, a hash, a password or a sealed value. Exit 0, or 1 when a shop needs a person to look (fix,
 * export_again, a gap the outbox can't fill). Tests: tests/RadianceIdSendTest.php (a stand-in Radiance ID on php -S).
 */
// the shop's own request may load the sender after its answer (core/RadianceIdOutbox::send_soon, #360), never a URL
if (PHP_SAPI !== 'cli' && !defined('RPOS_IAM_SEND_FROM_APP')) {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';
require_once dirname(__DIR__) . '/modules/db/Db.php';
require_once __DIR__ . '/iam-export.php';
require_once __DIR__ . '/iam-retire.php';

/** Changes a call at most (§API 5), the body's limit (§API 8) and the calls a shop gets in one run */
const RPOS_IAM_SEND_BATCH = 500;
const RPOS_IAM_SEND_MAX_BYTES = 1000000;
const RPOS_IAM_SEND_CALLS = 40;

/**
 * The shops to send: slug => shop file, each with RADIANCE_ID=shadow or decide in its .env; never the demo shop
 * @return array<string, string>
 */
function rpos_iam_send_shops(string $root, ?string $only = null): array
{
    $out = [];
    foreach (glob(rtrim($root, '/') . '/tenants/*/pos.sqlite') ?: [] as $file) {
        $dir = dirname($file);
        $slug = basename($dir);
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1 || $slug === 'demo' || ($only !== null && $slug !== $only)) {
            continue;
        }
        $text = @file_get_contents($dir . '/.env');
        if (!is_string($text)) {
            continue;
        }
        $env = \Radiance\Env::parse($text);
        if (strtolower(trim((string) ($env['ENV'] ?? ''))) === 'demo') {
            continue;
        }
        $flags = rpos_iam_cache_flags($file);
        if (!\Radiance\RadianceIdOutbox::switched_on($env) && !$flags['retired'] && !$flags['back_pending']) {
            continue;
        }
        $out[$slug] = $file;
    }
    ksort($out);

    return $out;
}

/**
 * Whether a shop file is retired, or owes Radiance ID its step back (migration 0070's state), read without writing
 * @return array{retired: bool, back_pending: bool}
 */
function rpos_iam_cache_flags(string $file): array
{
    $none = ['retired' => false, 'back_pending' => false];
    try {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        if ((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_iam_cache_state'")->fetchColumn() !== 1) {
            return $none;
        }
        $row = $pdo->query('SELECT retired_at, back_pending FROM rpos_iam_cache_state WHERE id = 1')->fetch();
        $pdo = null;

        return is_array($row) ? ['retired' => $row['retired_at'] !== null, 'back_pending' => (int) $row['back_pending'] === 1 && $row['retired_at'] === null] : $none;
    } catch (Throwable) {
        return $none;
    }
}

/**
 * One retired shop's turn (P3a): the step back when either switch says less than retired, else a pull (entries, the counts, the
 * nightly check when due); or, for a shop that has stepped back, its `back` pull until acknowledged. Counts only
 * @return array{line: string, look: bool, retired: bool}
 */
function rpos_iam_pull_shop(string $slug, string $file, string $root, ?int $now = null): array
{
    $now ??= time();
    $flags = rpos_iam_cache_flags($file);
    if (!$flags['retired'] && !$flags['back_pending']) {
        return ['line' => '', 'look' => false, 'retired' => false];
    }
    $db = Db::connect('iam_pull_' . $slug . '_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file]);
    \Radiance\RadianceIdCompare::use_shop($slug);
    $state = \Radiance\RadianceIdCache::state($db);
    if ($state === null) {
        return ['line' => '', 'look' => false, 'retired' => false];
    }
    $text = is_file(dirname($file) . '/.env') ? @file_get_contents(dirname($file) . '/.env') : false;
    $read = is_string($text) && trim($text) !== ''; // a failed read says nothing: it never triggers a step back (only a good read below retired, or a signed step)
    $mode = \Radiance\RadianceIdDecide::mode($read ? \Radiance\Env::parse($text) : []);
    if ($state['retired_at'] === null) {
        if ((int) $state['back_pending'] !== 1) {
            return ['line' => '', 'look' => false, 'retired' => false];
        }
        $r = \Radiance\RadianceIdPull::run($db, $slug, $root, 'back', $now, ['fallbacks' => false]);

        return ['line' => 'iam-send: ' . $slug . ': the step back ' . ($r['stopped'] === null ? 'is acknowledged by Radiance ID' : 'is not told yet (' . $r['stopped'] . '); the next run tries again'), 'look' => false, 'retired' => false];
    }
    // amendment H1: accounts made in Radiance ID whose answer was lost are closed again, until acknowledged
    $undo = \Radiance\RadianceIdAccount::send_undos($db, $now);
    $below = static fn (array $s): bool => ($read && $mode !== \Radiance\RadianceIdDecide::RETIRED) || in_array((string) $s['signed_step'], ['local', 'shadow', 'decide'], true);
    $pulled = null;
    if (!$below($state)) {
        // a pull; its signed answer may itself say the owner's step went back, and then the step back runs in this same run
        $pulled = \Radiance\RadianceIdPull::run($db, $slug, $root, 'retired', $now, ['check' => \Radiance\RadianceIdCache::check_due($db, $now)]);
        $state = \Radiance\RadianceIdCache::state($db) ?? $state;
    }
    if ($below($state)) {
        $sink = fopen('php://memory', 'w+');
        $code = rpos_iam_retire_back($root, $slug, $sink, $sink, $now, true); // the cron's main already holds the sender's lock
        fclose($sink);

        return ['line' => 'iam-send: ' . $slug . ': a switch is below retired: the step back ' . ($code === 0 ? 'ran' : 'could not run (the shop stays Retired)'), 'look' => $code !== 0, 'retired' => true];
    }
    $r = $pulled;
    $line = sprintf('iam-send: %s: retired; pulled %d entries in %d page(s)', $slug, $r['applied'], $r['pages']);
    if ($undo['sent'] > 0 || $undo['left'] > 0) {
        $line .= sprintf('; undo: %d sent, %d waiting', $undo['sent'], $undo['left']);
    }
    if ($r['passed'] !== null) {
        $line .= '; nightly check ' . ($r['passed'] ? 'passed' : 'did not pass (repaired by this pull)');
    }
    if ($r['restored'] > 0) {
        $line .= '; ' . $r['restored'] . ' row(s) sent back (Radiance ID went back)';
    }
    $stopped = $r['stopped'] !== null;
    if ($stopped) {
        $line .= '; stopped: ' . $r['stopped'] . (in_array($r['stopped'], ['unreachable', 'untrusted', 'rate_limited', 'not_set_up', 'replayed', 'expired'], true) ? ' (the next run tries again)' : ' (a person has to look)');
    }

    return ['line' => $line, 'look' => $stopped && !in_array($r['stopped'], ['unreachable', 'untrusted', 'rate_limited', 'not_set_up', 'replayed', 'expired', 'not_retired'], true), 'retired' => true];
}

/**
 * One shop's outbox sent, as far as it goes this run. $root: the radiance-pos home (its run/iam keeps what this host saw
 * of the shop file); null: the one the file is in (<home>/tenants/<slug>/pos.sqlite)
 * @return array{waiting: int, sent: int, calls: int, acked_through: int, deleted: int, left: int, stopped: ?string, next: ?string, renewed: ?string, recopied: ?int, why: ?string}
 */
function rpos_iam_send_shop(string $slug, string $file, ?string $root = null): array
{
    $result = ['waiting' => 0, 'sent' => 0, 'calls' => 0, 'acked_through' => 0, 'deleted' => 0, 'left' => 0, 'stopped' => null, 'next' => null, 'renewed' => null, 'recopied' => null, 'why' => null];
    $root ??= dirname($file, 3);
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if ((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_iam_outbox'")->fetchColumn() !== 1) {
        return ['stopped' => 'no_outbox'] + $result;
    }
    $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM rpos_iam_outbox')->fetchColumn();
    $result['waiting'] = $count();
    if (!\Radiance\RadianceIdEpoch::has_table($pdo)) {
        return ['stopped' => 'no_epoch', 'next' => \Radiance\RadianceId::FIX, 'why' => 'the shop file has no migration 0056 yet: tools/migrate.php', 'left' => $result['waiting']] + $result;
    }
    // the file's epoch, a new one when it is not the file this host saw last (a restored file)
    $check = \Radiance\RadianceIdEpoch::check($pdo, $root, $slug, time());
    $epoch = $check['epoch'];
    $result['renewed'] = $check['renewed'];
    $read = $pdo->prepare('SELECT seq, at, type, person_id, change_json FROM rpos_iam_outbox WHERE seq >= :from ORDER BY seq LIMIT :n');
    $from = 0;
    $gap_tried = false;
    // an epoch Radiance ID hasn't taken yet (a new one, or this host's first run): asked now even with nothing waiting,
    // so its epoch_changed (and the re-copy) comes now
    $told = $check['told'];
    // the heartbeat (§API (P2) 2): an empty batch when nothing reached Radiance ID in 5 minutes, so it knows the shop's counter
    $probe = !$told || \Radiance\RadianceIdDecide::heartbeat_due($pdo, '', time());
    $recopied = false;
    $taken = static function () use ($pdo, $root, $slug, &$epoch, &$told): void {
        if (!$told) {
            $told = \Radiance\RadianceIdEpoch::remember($root, $slug, $epoch, \Radiance\RadianceIdOutbox::last_seq($pdo), true);
        }
    };
    while ($result['calls'] < RPOS_IAM_SEND_CALLS) {
        $extra = rpos_iam_send_extra($pdo);
        [$body, $sent, $last] = rpos_iam_send_batch($read, $slug, $epoch, $from, $extra);
        if ($sent === 0) {
            if (!$probe) {
                break;
            }
            $body = rpos_iam_send_body($slug, $epoch, [], $extra);
        }
        $probe = false;
        $sent_at = time(); // IAM Ban: a ban heard by a check from now on is newer than this batch's list
        $answer = \Radiance\RadianceId::post('changes', $body);
        $body = '';
        $result['calls']++;
        if ($answer['ok']) {
            $through = $answer['answer']['acked_through'] ?? null;
            if (!is_int($through) || $through < 0) {
                $result['stopped'] = 'bad_answer';
                $result['next'] = \Radiance\RadianceId::FIX;
                break;
            }
            if ($through > \Radiance\RadianceIdOutbox::last_seq($pdo)) {
                // Radiance ID has numbers this file never gave: the file went back (restored, and this host's memory
                // with it). Nothing is deleted on that answer: a new epoch, and the re-copy carries the file as it is
                if ($result['renewed'] === 'answer') {
                    $result['stopped'] = 'ahead';
                    $result['next'] = \Radiance\RadianceId::FIX;
                    break;
                }
                $epoch = rpos_iam_send_renew($pdo, $root, $slug, $epoch);
                $result['renewed'] = 'answer';
                $told = false;
                $probe = true;
                $from = 0;
                $gap_tried = false;
                continue;
            }
            $taken();
            // IAM Ban (#368, §API (Ban) 5): an accepted batch's `banned` list, a heartbeat's too: present, the shop's list becomes exactly it;
            // absent (a Radiance ID before the Ban) or malformed, the list is left as it is
            rpos_iam_send_bans($file, \Radiance\RadianceIdBans::list_of($answer['answer']['banned'] ?? null), $sent_at);
            if (isset($extra['fallbacks'])) {
                \Radiance\RadianceIdDecide::reported($pdo, '', $extra['fallbacks']); // Radiance ID has these counts now
            }
            \Radiance\RadianceIdDecide::heartbeat_done($pdo, '', time());
            if (is_string($answer['answer']['step'] ?? null)) {
                \Radiance\RadianceIdDecide::learn($pdo, '', $answer['answer']['step'], time());
            }
            $delete = $pdo->prepare('DELETE FROM rpos_iam_outbox WHERE seq <= :through');
            $delete->execute(['through' => $through]);
            $result['deleted'] += $delete->rowCount();
            $result['sent'] += $sent;
            $result['acked_through'] = max($result['acked_through'], $through);
            if ($sent === 0) {
                break;
            }
            if ($through < $last) {
                // Radiance ID applies a batch whole or not at all: less acknowledged than sent is not its answer
                $result['stopped'] = 'not_all_acked';
                $result['next'] = \Radiance\RadianceId::FIX;
                break;
            }
            $from = 0;
            $gap_tried = false;
            continue;
        }
        if ($answer['next'] === \Radiance\RadianceId::GAP && !$gap_tried) {
            $expected = $answer['answer']['expected'] ?? null;
            $oldest = (int) $pdo->query('SELECT MIN(seq) FROM rpos_iam_outbox')->fetchColumn();
            $newest = (int) $pdo->query('SELECT MAX(seq) FROM rpos_iam_outbox')->fetchColumn();
            if (is_int($expected) && $expected >= $oldest && $expected <= $newest) {
                // send again from there (the ones before it Radiance ID has)
                $from = $expected;
                $gap_tried = true;
                continue;
            }
            $result['stopped'] = 'gap';
            $result['next'] = \Radiance\RadianceId::RECOPY;
            break;
        }
        if (($answer['error'] ?? null) === 'epoch_changed' && !$recopied && $result['calls'] < RPOS_IAM_SEND_CALLS) {
            // §API 5: a full re-copy with this file's epoch, then the changes again
            $recopied = true;
            $copy = rpos_iam_send_recopy($root, $slug);
            $result['calls'] += $copy['called'] ? 1 : 0;
            if ($copy['ok']) {
                $taken();
                $result['recopied'] = $copy['people'];
                $from = 0;
                $gap_tried = false;
                continue;
            }
            $result['stopped'] = 'epoch_changed';
            $result['next'] = $copy['next'];
            $result['why'] = 'its re-copy: ' . $copy['why'];
            break;
        }
        $result['stopped'] = (string) ($answer['error'] ?? 'unknown');
        $result['next'] = $answer['next'];
        break;
    }
    $result['left'] = $count();
    if ($result['stopped'] === null && $result['left'] === 0) {
        \Radiance\RadianceIdDecide::in_step($pdo, ''); // the hash sent again after a mismatch has gone: in step again
    }
    $pdo = null;

    return $result;
}

/**
 * The shop's list of banned people made exactly $ids (core/RadianceIdBans::replace): null leaves it as it is. A failure here never stops
 * the batch (the next accepted batch brings the list again)
 * @param list<int>|null $ids
 * @param int|null $sent_at when the batch was sent: a `check` ban newer than it stays
 */
function rpos_iam_send_bans(string $file, ?array $ids, ?int $sent_at = null): void
{
    if ($ids === null) {
        return;
    }
    try {
        $db = Db::connect('iam_bans_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file]);
        \Radiance\RadianceIdBans::replace($db, $ids, null, $sent_at);
    } catch (Throwable $e) {
        error_log('radiance-pos: the list of banned people could not be written (' . get_class($e) . ')');
    }
}

/** A new epoch for a file Radiance ID says went back (acked_through above its counter): `answer`, in its activity log */
function rpos_iam_send_renew(PDO $pdo, string $root, string $slug, string $before): string
{
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $epoch = \Radiance\RadianceIdEpoch::write($pdo, 'answer', $before, time());
        $seq = \Radiance\RadianceIdOutbox::last_seq($pdo);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (\PDOException) {
            // no transaction left to roll back
        }
        throw $e;
    }
    \Radiance\RadianceIdEpoch::remember($root, $slug, $epoch, $seq);

    return $epoch;
}

/**
 * The shop's full re-copy (§API 4) for Radiance ID's 409 epoch_changed: the read-only export (tools/iam-export.php,
 * the file opened mode=ro, every hash sealed as it is read) sent to iam/shadow/import. Never a body or a row in what it
 * returns: counts and Radiance ID's error code, or the export's own words (safe to print)
 * @return array{ok: bool, called: bool, people: int, next: string, why: string}
 */
function rpos_iam_send_recopy(string $root, string $slug): array
{
    try {
        [$export, $counts] = rpos_iam_export($root, $slug, time());
        $json = json_encode($export + ['knows' => \Radiance\RadianceId::KNOWS], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $export = null;
    } catch (Throwable $e) {
        return ['ok' => false, 'called' => false, 'people' => 0, 'next' => \Radiance\RadianceId::FIX, 'why' => $e instanceof RuntimeException ? $e->getMessage() : 'the shop file could not be read'];
    }
    if (strlen($json) > RPOS_IAM_EXPORT_MAX_BYTES) {
        return ['ok' => false, 'called' => false, 'people' => 0, 'next' => \Radiance\RadianceId::FIX, 'why' => 'over 2 MB, more than Radiance ID takes at once'];
    }
    $answer = \Radiance\RadianceId::post('import', $json);
    $json = '';

    return ['ok' => $answer['ok'], 'called' => true, 'people' => $counts['people'], 'next' => $answer['next'], 'why' => (string) ($answer['error'] ?? 'taken')];
}

/**
 * What every changes batch carries besides the changes (§API (P2) 2, #360): the outbox's counter now (`outbox_seq`, the
 * AUTOINCREMENT's, never MAX) and the fallbacks of each kind since the last acknowledged batch (counts only, with local_no:
 * Radiance ID yes, the shop no). Nothing when the shop file has no migration 0060 (an older file: the batch as before)
 * @return array{outbox_seq?: int, fallbacks?: array<string, int>}
 */
function rpos_iam_send_extra(PDO $pdo): array
{
    if (!\Radiance\RadianceIdDecide::table($pdo)) {
        return [];
    }

    return ['outbox_seq' => \Radiance\RadianceIdOutbox::last_seq($pdo), 'fallbacks' => \Radiance\RadianceIdDecide::counts($pdo)];
}

/** A changes batch's body (§API 5): the shop, its file's epoch, the changes */
function rpos_iam_send_body(string $slug, string $epoch, array $changes, array $extra = []): string
{
    return json_encode(['v' => 1, 'shop' => $slug, 'epoch' => $epoch] + $extra + ['changes' => $changes, 'knows' => \Radiance\RadianceId::KNOWS], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/**
 * The next batch's body from $from (0: the oldest): [body, changes in it, its last seq]; at most RPOS_IAM_SEND_BATCH
 * changes, fewer when the body would pass Radiance ID's limit
 * @return array{0: string, 1: int, 2: int}
 */
function rpos_iam_send_batch(PDOStatement $read, string $slug, string $epoch, int $from, array $extra = []): array
{
    for ($limit = RPOS_IAM_SEND_BATCH; $limit >= 1; $limit = intdiv($limit, 2)) {
        $read->bindValue('from', $from, PDO::PARAM_INT);
        $read->bindValue('n', $limit, PDO::PARAM_INT);
        $read->execute();
        $changes = [];
        foreach ($read->fetchAll() as $row) {
            $fields = json_decode((string) $row['change_json'], true);
            $changes[] = ['seq' => (int) $row['seq'], 'at' => (int) $row['at'], 'type' => (string) $row['type'], 'person' => (int) $row['person_id']] + (is_array($fields) ? $fields : []);
        }
        if ($changes === []) {
            return ['', 0, 0];
        }
        $body = rpos_iam_send_body($slug, $epoch, $changes, $extra);
        if (strlen($body) <= RPOS_IAM_SEND_MAX_BYTES || $limit === 1) {
            return [$body, count($changes), $changes[array_key_last($changes)]['seq']];
        }
    }

    return ['', 0, 0];
}

/**
 * One shop's compares sent (core/RadianceIdCompare): what to add to its line, counts only ($send false: only how many wait)
 */
function rpos_iam_send_compares(string $slug, string $file, string $root, bool $send = true): string
{
    try {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        if (!\Radiance\RadianceIdCompare::table($pdo)) {
            return '';
        }
        if (!$send) {
            // the changes didn't all go: Radiance ID's copy may be behind, so the compares wait (counted)
            $waiting = \Radiance\RadianceIdCompare::waiting($pdo, '');

            return $waiting > 0 ? sprintf('; %d compare(s) wait for the changes to go first', $waiting) : '';
        }
        $c = \Radiance\RadianceIdCompare::send($pdo, '', $slug, time(), \Radiance\RadianceIdCompare::SENDER_ROWS);
        $pdo = null;
    } catch (Throwable) {
        return '; compares: the shop file could not be read or written';
    }
    if ($c['sent'] === 0 && $c['left'] === 0 && $c['dropped'] === 0) {
        return '';
    }

    return sprintf('; compares: %d sent, %d waiting, %d dropped%s', $c['sent'], $c['left'], $c['dropped'], $c['stopped'] !== null ? ' (stopped: ' . $c['stopped'] . ')' : '');
}

/**
 * One shop's outbox sent now, from the shop's own request after its answer (core/RadianceIdOutbox::send_soon, #360): the
 * same sender as the cron, behind the same lock (a run already sending is left to finish). Counts are never printed. Never
 * the demo shop
 */
function rpos_iam_send_now(string $slug, string $file, string $root): void
{
    if ($slug === 'demo' || !is_file($file) || !\Radiance\RadianceId::ready()) {
        return;
    }
    $flags = rpos_iam_cache_flags($file);
    if (!\Radiance\RadianceIdOutbox::switched_on() && !$flags['retired'] && !$flags['back_pending']) {
        return;
    }
    @mkdir($root . '/run', 0700, true);
    $lock = @fopen($root . '/run/iam-send.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return; // the cron's run is sending; it takes this change too
    }
    try {
        // P3a: after an answer that showed the shop behind, a retired file pulls (no outbox, no compare)
        $pull = $flags['retired'] || $flags['back_pending'] ? rpos_iam_pull_shop($slug, $file, $root) : ['retired' => false];
        if (!$pull['retired']) {
            $r = rpos_iam_send_shop($slug, $file, $root);
            if ($r['stopped'] === null && $r['left'] === 0) {
                rpos_iam_send_compares($slug, $file, $root);
            }
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** The tool: every switched-on shop (or one), counts on $out; problems on $err */
function rpos_iam_send_main(array $argv, $out, $err): int
{
    $only = $argv[1] ?? null;
    if (count($argv) > 2 || ($only !== null && preg_match('/^[a-z0-9_-]{1,64}$/D', (string) $only) !== 1)) {
        fwrite($err, "usage: php tools/iam-send.php [<slug>]\n");

        return 2;
    }
    $home = getenv('HOME') ?: '';
    $root = rtrim((string) (getenv('RPOS_HOME') ?: $home . '/radiance-pos'), '/');
    $shops = rpos_iam_send_shops($root, $only);
    if ($shops === []) {
        fwrite($out, "iam-send: no shop has RADIANCE_ID=shadow, decide or retired (or a retired file); nothing to send\n");

        return 0;
    }
    if (!\Radiance\RadianceId::ready()) {
        fwrite($out, 'iam-send: Radiance ID is not set up here (its keys in core/RadianceId, or run/keys/iam-host): nothing sent for ' . count($shops) . " shop(s); the next run tries again\n");

        return 0;
    }
    @mkdir($root . '/run', 0700, true);
    $lock = @fopen($root . '/run/iam-send.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite($out, "iam-send: another run is sending; this one leaves it to that\n");

        return 0;
    }
    $look = false;
    $totals = ['sent' => 0, 'deleted' => 0, 'left' => 0];
    try {
        foreach ($shops as $slug => $file) {
            try {
                // P3a: a retired file pulls (no outbox, no heartbeat, no compare); a shop owing its step back says it first
                $pull = rpos_iam_pull_shop($slug, $file, $root);
                if ($pull['line'] !== '') {
                    fwrite($out, $pull['line'] . "\n");
                    $look = $look || $pull['look'];
                }
                if ($pull['retired']) {
                    continue;
                }
            } catch (Throwable) {
                fwrite($err, "iam-send: $slug: its shop file could not be read or written\n");
                $look = true;
                continue;
            }
            try {
                $r = rpos_iam_send_shop($slug, $file, $root);
            } catch (Throwable) {
                // SQLite's own words could name a path, never a row; still, only that it failed
                fwrite($err, "iam-send: $slug: its shop file could not be read or written\n");
                $look = true;
                continue;
            }
            foreach ($totals as $k => $v) {
                $totals[$k] = $v + $r[$k];
            }
            $line = sprintf('iam-send: %s: %d waiting, %d sent in %d call(s), acked through %d, %d deleted, %d left', $slug, $r['waiting'], $r['sent'], $r['calls'], $r['acked_through'], $r['deleted'], $r['left']);
            $line .= match ($r['renewed']) {
                null => '',
                'first' => '; its epoch made (the shop file had none)',
                'answer' => '; a new epoch (the shop file was restored: Radiance ID has changes it never numbered)',
                default => '; a new epoch (the shop file was restored: its numbers went back, or it is not the file this host saw last)',
            };
            if ($r['recopied'] !== null) {
                $line .= '; re-copied with its epoch (' . $r['recopied'] . ($r['recopied'] === 1 ? ' person)' : ' people)');
            }
            if ($r['stopped'] !== null) {
                $person = in_array($r['next'], [\Radiance\RadianceId::RECOPY, \Radiance\RadianceId::FIX, \Radiance\RadianceId::EXPORT_AGAIN], true);
                $why = $r['stopped'] === 'gap' ? 'a gap the outbox can\'t fill: export the shop again (tools/iam-export.php)'
                    : ($r['why'] !== null ? $r['why'] . '; ' : '') . ($person ? 'a person has to look' : 'the next run tries again');
                $line .= '; stopped: ' . $r['stopped'] . ' (' . $why . ')';
                $look = $look || $person;
            }
            if ($r['stopped'] === null && $r['left'] === 0) {
                $line .= rpos_iam_send_compares($slug, $file, $root);
            } elseif ($r['stopped'] !== 'no_outbox') {
                $line .= rpos_iam_send_compares($slug, $file, $root, false);
            }
            fwrite($out, $line . "\n");
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    fwrite($out, sprintf("iam-send: %d shop(s): %d sent, %d deleted, %d left\n", count($shops), $totals['sent'], $totals['deleted'], $totals['left']));

    return $look ? 1 : 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_iam_send_main($_SERVER['argv'], STDOUT, STDERR));
}

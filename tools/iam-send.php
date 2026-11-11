<?php
/**
 * Radiance ID's sender (radiance-pos #321; radianceph docs/IAM.md §4.5 and §API 5): every shop's outbox of account
 * changes (migrations/0050, core/RadianceIdOutbox) sent to Radiance ID in order. Run by a cron on the POS v3 host once
 * the owner's dialog says so (not before):
 *   php tools/iam-send.php [<slug>]                   (RPOS_HOME: another radiance-pos home)
 *
 * - Every shop whose .env has RADIANCE_ID=shadow (never the demo shop), or just <slug>: its outbox oldest first, at most
 *   500 changes a call (fewer when they would pass Radiance ID's 1 MB), signed (core/RadianceId), until it is empty.
 * - Acknowledged: everything up to acked_through is deleted from the outbox (Radiance ID has it).
 * - 409 gap: sent again from `expected`, once a batch. When the outbox no longer has `expected` (Radiance ID lost what
 *   it had acked: a restore), nothing can fill it here: that shop stops and needs a re-copy (tools/iam-export.php).
 * - not_imported, not_set_up, rate_limited, unreachable, an answer whose signature doesn't check (untrusted): that shop
 *   stops, nothing is deleted, and the next run tries again. A request Radiance ID calls wrong (fix) stops it too.
 * - Safe to run twice: Radiance ID applies a number once and acknowledges it again, and a second run at the same time
 *   waits for nothing (run/iam-send.lock: it says so and leaves).
 * Prints counts only, never a change, a hash or a sealed value. Exit 0, or 1 when a shop needs a person to look (fix,
 * export_again, a gap the outbox can't fill). Tests: tests/RadianceIdSendTest.php (a stand-in Radiance ID on php -S).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';

/** Changes a call at most (§API 5), the body's limit (§API 8) and the calls a shop gets in one run */
const RPOS_IAM_SEND_BATCH = 500;
const RPOS_IAM_SEND_MAX_BYTES = 1000000;
const RPOS_IAM_SEND_CALLS = 40;

/**
 * The shops to send: slug => shop file, each with RADIANCE_ID=shadow in its .env; never the demo shop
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
        if (strtolower(trim((string) ($env['ENV'] ?? ''))) === 'demo' || !\Radiance\RadianceIdOutbox::switched_on($env)) {
            continue;
        }
        $out[$slug] = $file;
    }
    ksort($out);

    return $out;
}

/**
 * One shop's outbox sent, as far as it goes this run
 * @return array{waiting: int, sent: int, calls: int, acked_through: int, deleted: int, left: int, stopped: ?string, next: ?string}
 */
function rpos_iam_send_shop(string $slug, string $file): array
{
    $result = ['waiting' => 0, 'sent' => 0, 'calls' => 0, 'acked_through' => 0, 'deleted' => 0, 'left' => 0, 'stopped' => null, 'next' => null];
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if ((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_iam_outbox'")->fetchColumn() !== 1) {
        return ['stopped' => 'no_outbox'] + $result;
    }
    $count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM rpos_iam_outbox')->fetchColumn();
    $result['waiting'] = $count();
    $read = $pdo->prepare('SELECT seq, at, type, person_id, change_json FROM rpos_iam_outbox WHERE seq >= :from ORDER BY seq LIMIT :n');
    $from = 0;
    $gap_tried = false;
    while ($result['calls'] < RPOS_IAM_SEND_CALLS) {
        [$body, $sent, $last] = rpos_iam_send_batch($read, $slug, $from);
        if ($sent === 0) {
            break;
        }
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
            $delete = $pdo->prepare('DELETE FROM rpos_iam_outbox WHERE seq <= :through');
            $delete->execute(['through' => $through]);
            $result['deleted'] += $delete->rowCount();
            $result['sent'] += $sent;
            $result['acked_through'] = max($result['acked_through'], $through);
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
            $result['next'] = 'recopy';
            break;
        }
        $result['stopped'] = (string) ($answer['error'] ?? 'unknown');
        $result['next'] = $answer['next'];
        break;
    }
    $result['left'] = $count();
    $pdo = null;

    return $result;
}

/**
 * The next batch's body from $from (0: the oldest): [body, changes in it, its last seq]; at most RPOS_IAM_SEND_BATCH
 * changes, fewer when the body would pass Radiance ID's limit
 * @return array{0: string, 1: int, 2: int}
 */
function rpos_iam_send_batch(PDOStatement $read, string $slug, int $from): array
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
        $body = json_encode(['v' => 1, 'shop' => $slug, 'changes' => $changes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (strlen($body) <= RPOS_IAM_SEND_MAX_BYTES || $limit === 1) {
            return [$body, count($changes), $changes[array_key_last($changes)]['seq']];
        }
    }

    return ['', 0, 0];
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
        fwrite($out, "iam-send: no shop has RADIANCE_ID=shadow; nothing to send\n");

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
                $r = rpos_iam_send_shop($slug, $file);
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
            if ($r['stopped'] !== null) {
                $why = match ($r['next']) {
                    'recopy' => 'a gap the outbox can\'t fill: export the shop again (tools/iam-export.php)',
                    \Radiance\RadianceId::FIX, \Radiance\RadianceId::EXPORT_AGAIN => 'a person has to look',
                    default => 'the next run tries again',
                };
                $line .= '; stopped: ' . $r['stopped'] . ' (' . $why . ')';
                $look = $look || in_array($r['next'], ['recopy', \Radiance\RadianceId::FIX, \Radiance\RadianceId::EXPORT_AGAIN], true);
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

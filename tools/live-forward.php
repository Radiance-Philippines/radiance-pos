#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/live-forward.php: the live hub's feed (owner, 2026-10-24: "a dedicated cron that switches each shop to process",
 * then "Move the hub to our VPS"). One process, started by the host's cron every minute, runs for --seconds (55), and
 * once a second goes shop by shop: each shop with LIVE_HUB=on in its .env is read (its pos.sqlite, read-only, WAL:
 * never in a cashier's way) for the rpos_events rows after the last one forwarded, and every new row of every shop
 * goes to the hub in one signed POST (live-hub/server.mjs /push: X-Live-Time + X-Live-Signature, HMAC-SHA256 of
 * "<time>.<body>" with the account's hub secret). The hub, not this host, holds the screens' lines.
 *
 * - Where it stopped is kept per shop (run/live-forward.json); a shop seen the first time starts at its newest event
 *   (no backlog). A push that fails is sent again the next second, so nothing is skipped.
 * - One at a time: a run that finds the lock held leaves (the previous minute's run is still going).
 * - The hub (url, secret) is the account's hub file (run/live-hub.json, "push" for the push address).
 *   php tools/live-forward.php [--seconds 55] [--once]
 * Exit 0 done, 1 an error (no hub file), 2 another run holds the lock.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/**
 * One round: every shop's rows after its cursor, the batch for the hub, and the cursors it moves to
 * @param array<string, string> $shops slug => pos.sqlite
 * @param array<string, int> $cursors slug => last event id forwarded
 * @param array<string, PDO> $handles open read-only connections, kept between rounds
 * @return array{0: array<string, list<array{id: int, person: int, type: string, payload: mixed}>>, 1: array<string, int>}
 */
function rpos_forward_round(array $shops, array $cursors, array &$handles, int $limit = 500): array
{
    $batch = [];
    $moved = $cursors;
    foreach ($shops as $slug => $file) {
        try {
            $db = $handles[$slug] ??= new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            if (!array_key_exists($slug, $moved)) {
                // the first time: from now on
                $moved[$slug] = (int) $db->query('SELECT COALESCE(MAX(event_id), 0) FROM rpos_events')->fetchColumn();
                continue;
            }
            $st = $db->prepare('SELECT event_id, person_id, type, payload FROM rpos_events WHERE event_id > ? ORDER BY event_id LIMIT ' . $limit);
            $st->execute([$moved[$slug]]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                // decoded as objects, so {} stays {} on the way (an empty array would become [])
                $payload = json_decode((string) $r['payload']);
                $batch[$slug][] = ['id' => (int) $r['event_id'], 'person' => (int) $r['person_id'], 'type' => (string) $r['type'], 'payload' => is_object($payload) ? $payload : new stdClass()];
                $moved[$slug] = (int) $r['event_id'];
            }
        } catch (Throwable $e) {
            // a shop without the table yet, or busy: the next round tries again
            unset($handles[$slug]);
        }
    }

    return [$batch, $moved];
}

/** The push's headers: X-Live-Time and the HMAC-SHA256 of "<time>.<body>" (live-hub/server.mjs verifyPush) */
function rpos_forward_sign(string $body, string $secret, ?int $now = null): array
{
    $time = (string) ($now ?? time());

    return ['X-Live-Time' => $time, 'X-Live-Signature' => hash_hmac('sha256', $time . '.' . $body, $secret)];
}

/** @return array<string, string> slug => pos.sqlite of every shop with LIVE_HUB=on */
function rpos_forward_shops(string $tenants): array
{
    $out = [];
    foreach (glob($tenants . '/*/.env') ?: [] as $env) {
        $dir = dirname($env);
        if (preg_match('/^LIVE_HUB\s*=\s*on\s*$/mi', (string) @file_get_contents($env)) === 1 && is_file($dir . '/pos.sqlite')) {
            $out[basename($dir)] = $dir . '/pos.sqlite';
        }
    }
    ksort($out);

    return $out;
}

function rpos_forward_post(string $url, string $body, array $headers): bool
{
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body, 'timeout' => 5, 'ignore_errors' => true]]);
    $answer = @file_get_contents($url, false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int) $m[1] : 0;

    return $answer !== false && $status === 200;
}

function rpos_forward_main(array $argv): int
{
    $home = getenv('HOME') ?: dirname(__DIR__, 3);
    $root = getenv('RPOS_HOME') ?: $home . '/radiance-pos';
    $config = json_decode((string) @file_get_contents($root . '/run/live-hub.json'), true);
    $push = is_array($config) ? (string) ($config['push'] ?? (rtrim((string) ($config['url'] ?? ''), '/') . '/push')) : '';
    $secret = is_array($config) ? (string) ($config['secret'] ?? '') : '';
    if ($push === '/push' || strlen($secret) < 32) {
        fwrite(STDERR, "live-forward: no hub (run/live-hub.json)\n");

        return 1;
    }
    $lock = fopen($root . '/run/live-forward.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 2;
    }
    $seconds = 55;
    foreach ($argv as $i => $a) {
        if ($a === '--seconds' && isset($argv[$i + 1])) {
            $seconds = max(1, min(58, (int) $argv[$i + 1]));
        }
    }
    $once = in_array('--once', $argv, true);
    $cursorFile = $root . '/run/live-forward.json';
    $cursors = json_decode((string) @file_get_contents($cursorFile), true);
    $cursors = is_array($cursors) ? array_map('intval', $cursors) : [];
    $handles = [];
    $shops = rpos_forward_shops($root . '/tenants');
    $end = microtime(true) + $seconds;
    $sent = 0;
    do {
        $tick = microtime(true);
        [$batch, $moved] = rpos_forward_round($shops, $cursors, $handles);
        $ok = true;
        if ($batch !== []) {
            $body = (string) json_encode(['shops' => $batch], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $ok = rpos_forward_post($push, $body, rpos_forward_sign($body, $secret));
            $sent += $ok ? array_sum(array_map('count', $batch)) : 0;
        }
        if ($ok && $moved !== $cursors) {
            $cursors = $moved;
            @file_put_contents($cursorFile . '.tmp', json_encode($cursors));
            @rename($cursorFile . '.tmp', $cursorFile);
        }
        if ($once) {
            break;
        }
        $rest = 1.0 - (microtime(true) - $tick);
        if ($rest > 0) {
            usleep((int) ($rest * 1e6));
        }
    } while (microtime(true) < $end);
    flock($lock, LOCK_UN);
    echo "forwarded $sent\n";

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_forward_main($_SERVER['argv']));
}

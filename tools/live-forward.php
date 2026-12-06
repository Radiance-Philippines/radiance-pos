#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/live-forward.php: the live hub's feed (owner, 2026-10-24: "a dedicated cron that switches each shop to process",
 * then "Move the hub to our VPS"). One process, started by the host's cron every minute, runs for --seconds (55), and
 * once a second goes shop by shop: each shop with LIVE_HUB=on in its .env is read (its pos.sqlite, read-only, WAL:
 * never in a cashier's way) for the rpos_events rows after the last one forwarded, and every new row of every shop
 * goes to the hub in one signed POST (radiance-hub, https://hub.radianceph.com, app "pos": POST /pos/push with X-Live-Time +
 * X-Live-Signature, HMAC-SHA256 of "<time>.<body>" with the account's hub secret; core/LiveHubPush). The hub, not this
 * host, holds the screens' lines.
 *
 * - Where it stopped is kept per shop (run/live-forward.json); a shop seen the first time starts at its newest event
 *   (no backlog). A push that fails is sent again the next second, so nothing is skipped.
 * - One at a time: a run that finds the lock held leaves (the previous minute's run is still going).
 * - The hub (url, secret) is the account's hub file (run/live-hub.json, "push" for the push address; else <url>/pos/push).
 * - Radiance Flow is not a live path any more (owner, 2026-12-07: "ikonekta sa hub ang mga apps naten na dating gumagamit ng
 *   flow"; store-vps is gone): a "via": "flow" left in run/live-hub.json is ignored, every round goes to the hub.
 * - What it is doing goes to run/live-status.json (owner, 2026-10-24: "i should be able to see the status of the event
 *   loop worker on the admin.radianceph.com"): this run, today's totals, each shop's cursor and the time of its last
 *   forwarded event, the last error, and every 15 seconds the hub's own signed /status (lines per shop, memory, CPU,
 *   the event loop's delay). The admin reads that file on this host; it never needs the hub's secret.
 *   php tools/live-forward.php [--seconds 55] [--once]
 * - --once (radiance-flow#15): the sweep. One pass over every shop, round after round without waiting until nothing is left
 *   after the cursors (at most --seconds), then exit; a cron runs it every few minutes as the safety net of publish on write
 *   (core/LivePublish), which already sent most rows. The cursor and the hub's newest id per shop are the same event ids,
 *   and the hub drops an id at or below its newest, so nothing doubles.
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
 * @return array{0: array<string, list<array{id: int, person: int, type: string, payload: mixed}>>, 1: array<string, int>, 2: array<string, string>}
 *     the batch, the cursors, and each shop's newest forwarded event's time (the shop's own Y-m-d H:i:s)
 */
function rpos_forward_round(array $shops, array $cursors, array &$handles, int $limit = 500): array
{
    $batch = [];
    $moved = $cursors;
    $at = [];
    foreach ($shops as $slug => $file) {
        try {
            $db = $handles[$slug] ??= new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            if (!array_key_exists($slug, $moved)) {
                // the first time: from now on
                $moved[$slug] = (int) $db->query('SELECT COALESCE(MAX(event_id), 0) FROM rpos_events')->fetchColumn();
                continue;
            }
            $st = $db->prepare('SELECT event_id, person_id, type, payload, created_at FROM rpos_events WHERE event_id > ? ORDER BY event_id LIMIT ' . $limit);
            $st->execute([$moved[$slug]]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                // decoded as objects, so {} stays {} on the way (an empty array would become [])
                $payload = json_decode((string) $r['payload']);
                $batch[$slug][] = ['id' => (int) $r['event_id'], 'person' => (int) $r['person_id'], 'type' => (string) $r['type'], 'payload' => is_object($payload) ? $payload : new stdClass()];
                $moved[$slug] = (int) $r['event_id'];
                $at[$slug] = (string) $r['created_at'];
            }
        } catch (Throwable $e) {
            // a shop without the table yet, or busy: the next round tries again
            unset($handles[$slug]);
        }
    }

    return [$batch, $moved, $at];
}

/** The push's headers: X-Live-Time and the HMAC-SHA256 of "<time>.<body>" (radiance-hub verifyPush) */
function rpos_forward_sign(string $body, string $secret, ?int $now = null): array
{
    require_once dirname(__DIR__) . '/core/autoload.php';

    return Radiance\LiveHubPush::sign($body, $secret, $now);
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

/** @return array{0: int, 1: string|false} the HTTP status (0: no answer) and the body */
function rpos_forward_http(string $method, string $url, string $body, array $headers, int $timeout): array
{
    require_once dirname(__DIR__) . '/core/Staging.php';
    if (\Radiance\Staging::refuse('live-forward ' . $url)) { // fail closed: the STAGING marker file counts, no env needed
        return [0, false];
    }
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true]]);
    $answer = @file_get_contents($url, false, $ctx);
    $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int) $m[1] : 0;

    return [$answer === false ? 0 : $status, $answer];
}

/**
 * This run's line in run/live-status.json, started from the previous run's file: today's totals carry over while the
 * date (Manila) is the same; the shops, the last error and the hub's last /status stay until they are seen again
 */
function rpos_forward_status_start(array $prev, string $today, int $now): array
{
    $same = is_array($prev['today'] ?? null) && ($prev['today']['date'] ?? '') === $today;
    // sent: events forwarded; failed: pushes the hub did not take (sent again the next second)
    $day = $same ? $prev['today'] : ['date' => $today, 'rounds' => 0, 'sent' => 0, 'failed' => 0];
    $shops = [];
    foreach (is_array($prev['shops'] ?? null) ? $prev['shops'] : [] as $slug => $shop) {
        $shops[$slug] = ['sent_today' => $same ? (int) ($shop['sent_today'] ?? 0) : 0] + (is_array($shop) ? $shop : []);
    }

    return [
        'version' => 1,
        'at' => gmdate('c', $now),
        'run' => ['started' => gmdate('c', $now), 'ended' => null, 'pid' => getmypid(), 'rounds' => 0, 'sent' => 0, 'failed' => 0, 'round_ms' => 0, 'max_round_ms' => 0],
        'today' => $day,
        'last_ok' => $prev['last_ok'] ?? null,
        'last_error' => $prev['last_error'] ?? null,
        'shops' => $shops,
        'hub' => $prev['hub'] ?? null,
        'hub_at' => $prev['hub_at'] ?? null,
        'hub_error' => $prev['hub_error'] ?? null,
    ];
}

/**
 * One round into the status: counts, the push's result, each shop's cursor and newest forwarded event's time
 * @param array<string, string> $shops the shops forwarded (slug => file)
 */
function rpos_forward_status_round(array $status, array $shops, array $batch, array $cursors, array $at, bool $ok, ?string $error, float $ms, int $now): array
{
    $n = array_sum(array_map('count', $batch));
    $status['at'] = gmdate('c', $now);
    $status['run']['rounds']++;
    $status['today']['rounds']++;
    $status['run']['round_ms'] = (int) round($ms);
    $status['run']['max_round_ms'] = max($status['run']['max_round_ms'], (int) round($ms));
    if ($batch !== []) {
        $key = $ok ? 'sent' : 'failed';
        $status['run'][$key] += $ok ? $n : 1;
        $status['today'][$key] += $ok ? $n : 1;
        if ($ok) {
            $status['last_ok'] = gmdate('c', $now);
        } else {
            $status['last_error'] = ['at' => gmdate('c', $now), 'message' => (string) $error];
        }
    }
    $kept = [];
    foreach (array_keys($shops) as $slug) {
        $shop = $status['shops'][$slug] ?? ['sent_today' => 0, 'last_event_at' => null];
        $shop['cursor'] = $cursors[$slug] ?? null;
        if ($ok && isset($batch[$slug])) {
            $shop['sent_today'] = (int) ($shop['sent_today'] ?? 0) + count($batch[$slug]);
            $shop['last_event_at'] = $at[$slug] ?? ($shop['last_event_at'] ?? null);
        }
        $kept[$slug] = $shop;
    }
    $status['shops'] = $kept;

    return $status;
}

function rpos_forward_status_write(string $file, array $status): void
{
    if (@file_put_contents($file . '.tmp', json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        @rename($file . '.tmp', $file);
    }
}

/**
 * @param callable|null $transport a stand-in for the push's HTTP call (the tests): Radiance\LiveHubPush::post's
 * @param callable|null $statusFetch a stand-in for the hub's /status call (the tests): (url, headers) => [status, answer]; without
 *     one and with a $transport the status is not asked at all
 */
function rpos_forward_main(array $argv, ?callable $transport = null, ?callable $statusFetch = null): int
{
    require_once dirname(__DIR__) . '/core/autoload.php';
    $home = getenv('HOME') ?: dirname(__DIR__, 3);
    $root = getenv('RPOS_HOME') ?: $home . '/radiance-pos';
    $config = json_decode((string) @file_get_contents($root . '/run/live-hub.json'), true);
    // the push's address and secret: set once here, never reassigned (the hub's /status answer goes to $hubState)
    $hubConfig = Radiance\LiveHubPush::config($root);
    if ($hubConfig === null) {
        fwrite(STDERR, "live-forward: no hub (run/live-hub.json)\n");

        return 1;
    }
    $push = $hubConfig['push'];
    $secret = $hubConfig['secret'];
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
    $statusUrl = (string) ($config['status'] ?? preg_replace('#/push$#', '/status', $push));
    $statusFile = $root . '/run/live-status.json';
    $prev = json_decode((string) @file_get_contents($statusFile), true);
    $status = rpos_forward_status_start(is_array($prev) ? $prev : [], (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'), time());
    $wrote = 0.0;
    $asked = 0.0;
    do {
        $tick = microtime(true);
        [$batch, $moved, $at] = rpos_forward_round($shops, $cursors, $handles);
        $ok = true;
        $error = null;
        if ($batch !== []) {
            $code = Radiance\LiveHubPush::post($hubConfig, Radiance\LiveHubPush::body($batch), 5, $transport);
            $ok = $code === 200;
            $error = $ok ? null : ($code === 0 ? 'the hub did not answer' : 'the hub answered ' . $code);
            $sent += $ok ? array_sum(array_map('count', $batch)) : 0;
        }
        if ($ok && $moved !== $cursors) {
            $cursors = $moved;
            @file_put_contents($cursorFile . '.tmp', json_encode($cursors));
            @rename($cursorFile . '.tmp', $cursorFile);
        }
        $status = rpos_forward_status_round($status, $shops, $batch, $cursors, $at, $ok, $error, (microtime(true) - $tick) * 1000, time());
        // the hub's own state every 15 seconds (2 s at most: a round must not wait long for it)
        if (($transport === null || $statusFetch !== null) && microtime(true) - $asked >= 15) {
            $asked = microtime(true);
            [$code, $answer] = $statusFetch !== null
                ? $statusFetch($statusUrl, rpos_forward_sign('status', $secret))
                : rpos_forward_http('GET', $statusUrl, '', rpos_forward_sign('status', $secret), 2);
            $hubState = $code === 200 ? json_decode((string) $answer, true) : null;
            if (is_array($hubState)) {
                $status['hub'] = $hubState;
                $status['hub_at'] = gmdate('c');
                $status['hub_error'] = null;
            } else {
                $status['hub_error'] = ['at' => gmdate('c'), 'message' => $code === 0 ? 'the hub did not answer' : 'the hub answered ' . $code];
            }
        }
        if ($batch !== [] || microtime(true) - $wrote >= 5) {
            $wrote = microtime(true);
            rpos_forward_status_write($statusFile, $status);
        }
        // --once: rounds without a pause until every shop is caught up (or a push failed, or the time is up), then out
        if ($once) {
            if ($batch === [] || !$ok) {
                break;
            }
            continue;
        }
        $rest = 1.0 - (microtime(true) - $tick);
        if ($rest > 0) {
            usleep((int) ($rest * 1e6));
        }
    } while (microtime(true) < $end);
    $status['run']['ended'] = gmdate('c');
    rpos_forward_status_write($statusFile, $status);
    flock($lock, LOCK_UN);
    echo "forwarded $sent\n";

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_forward_main($_SERVER['argv']));
}

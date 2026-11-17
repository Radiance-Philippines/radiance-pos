<?php
require_once __DIR__ . '/lib/Live_stream.php';
require_once __DIR__ . '/lib/Live_slots.php';
require_once __DIR__ . '/lib/Live_hub.php';
require_once __DIR__ . '/lib/Live_poll.php';

/**
 * The live stream (owner, 2026-10-23: "plan SSE for internal messaging", scope "Notice Board live + staff chat";
 * #27, #29): GET live, server-sent events of the signed-in person's own updates (core/Events: a notice for them, an
 * acknowledgement, a chat message), read by ts/rpos-live.ts. The guard has already required the sign-in.
 *
 * - The session is closed for writing first, so the stream never blocks the person's other requests.
 * - It starts after the browser's Last-Event-ID (a reconnect) or ?after= (the page's own newest event), so nothing
 *   is lost between the page, a stream and the next one.
 * - It lives Live_stream::SECONDS, then the browser reconnects (retry 3 s); a heartbeat keeps the line open; the shop
 *   file is read read-only about once a second (WAL: never in a cashier's way).
 * - At most Live_slots streams are open for the whole account (LIVE_STREAMS in a shop's .env, else 12); without a
 *   free slot the browser polls every 15 s instead. A shop with live updates off (Settings: rpos_live = 0) answers
 *   204, which tells the browser to stop.
 * - With the live hub on for the shop (Live_hub, live-hub/server.mjs), the screens hold their line on the hub instead
 *   (no PHP worker at all) and come here only for a new ticket (live/ticket) or when the hub cannot be reached.
 */
class Live extends Trongate
{
    public function index(): void
    {
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $after = max((int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? 0), (int) ($_GET['after'] ?? 0));
        session_write_close();
        if ($person_id <= 0 || !self::enabled()) {
            http_response_code(204);
            exit;
        }
        $path = (string) ($GLOBALS['databases']['default']['path'] ?? '');
        if (($GLOBALS['databases']['default']['driver'] ?? 'sqlite') !== 'sqlite' || $path === '' || !is_file($path)) {
            http_response_code(204);
            exit;
        }

        $slots = max(1, (int) ($GLOBALS['rpos_env']['LIVE_STREAMS'] ?? Live_slots::DEFAULT));
        $slot = defined('RPOS_TENANT_DIR') ? Live_slots::take(Live_slots::dir(RPOS_TENANT_DIR), $slots) : null;
        $db = Db::connect('live', ['driver' => 'sqlite', 'path' => $path, 'readonly' => true]);

        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-store, no-transform');
        header('X-Accel-Buffering: no');
        set_time_limit(Live_stream::SECONDS + 20);
        ignore_user_abort(false);

        Live_stream::run(
            $after,
            $slot === null,
            static fn (int $from): array => Radiance\Events::after($db, $person_id, $from),
            static function (string $text): bool {
                echo $text;
                flush();

                return connection_status() === CONNECTION_NORMAL;
            },
            static fn (): float => microtime(true),
            static function (int $us): void {
                usleep($us);
            }
        );
        if ($slot !== null) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
        exit;
    }

    /**
     * GET live/ticket: a new ticket for the live hub (Live_hub), when the old one ran out: {"hub": <the line's address>},
     * or 204 when the shop does not use the hub (the screen then uses GET live). With LIVE_TRANSPORT=ws also {"t": <the
     * ticket itself>, "ws": <Flow's /ws address>} for the screen's WebSocket line (radiance-flow#8)
     */
    public function ticket(): void
    {
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        session_write_close();
        $config = Live_hub::config();
        $ws = Live_hub::transport() === 'ws';
        if ($person_id <= 0 || !self::enabled() || (!$ws && !Live_hub::enabled()) || $config === null || !defined('RPOS_TENANT')) {
            http_response_code(204);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $answer = Live_hub::enabled() ? ['hub' => Live_hub::stream_url($config, RPOS_TENANT, $person_id)] : [];
        if ($ws) {
            // the WebSocket line (LIVE_TRANSPORT=ws): the raw ticket for Flow's /ws subscribe, and where it is
            $answer += ['t' => Live_hub::ticket(RPOS_TENANT, $person_id, $config['secret']), 'ws' => Live_hub::ws_url()];
        }
        echo json_encode($answer, JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * GET live/poll?after=<last event id>[&t=<ticket>]: the JSON fallback of the screens' WebSocket (#362; the plan is
     * WebSocket first, this every 15 s as the fallback, the SSE stream above retired later). The person is the one signed
     * in, or the one a Live_hub ticket of this shop names; the answer is that person's events of this shop after
     * `after`, at most Live_poll::LIMIT: {"events": [{"id", "type", "data"}], "last": <the newest id, or after>}.
     */
    public function poll(): void
    {
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $after = max(0, (int) ($_GET['after'] ?? 0));
        $ticket = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
        session_write_close();
        $config = Live_hub::config();
        if ($ticket !== '') {
            $t = $config === null ? null : Live_hub::verify($ticket, $config['secret']);
            $person_id = $t !== null && defined('RPOS_TENANT') && $t['s'] === RPOS_TENANT ? $t['p'] : 0;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $path = (string) ($GLOBALS['databases']['default']['path'] ?? '');
        if ($person_id <= 0 || !self::enabled()) {
            http_response_code($ticket !== '' ? 401 : 204);
            exit;
        }
        if (($GLOBALS['databases']['default']['driver'] ?? 'sqlite') !== 'sqlite' || $path === '' || !is_file($path)) {
            http_response_code(204);
            exit;
        }
        $db = Db::connect('live', ['driver' => 'sqlite', 'path' => $path, 'readonly' => true]);
        echo json_encode(Live_poll::answer(static fn (int $from): array => Radiance\Events::after($db, $person_id, $from), $after), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** The shop's live updates are on (Settings, app_config rpos_live; on unless set to 0) */
    public static function enabled(): bool
    {
        return \Radiance\AppConfig::get('rpos_live', '1') !== '0';
    }
}

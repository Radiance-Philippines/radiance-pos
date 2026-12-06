<?php
namespace Radiance;

/**
 * The live updates (owner, 2026-10-23: "plan SSE for internal messaging", scope "Notice Board live + staff chat";
 * #27, #28): what happened, written as one row per person it is for (rpos_events, migration 0003), read by the
 * stream (modules/events) and sent to that person's browser at once.
 *
 * - emit() runs inside the caller's own transaction (the notice saved, the receiving completed, the message sent), so
 *   an event exists exactly when its change does. It never throws: a live update must never stop a sale, a
 *   receiving or a notice (a shop file without the table, during a release, only logs it).
 * - after() is all the stream reads: the person's own rows after the last one their browser has, oldest first.
 * - With publish_on_write on (run/live-hub.json) each row is also sent to the live hub (radiance-hub) right after the
 *   response (core/LivePublish); tools/live-forward.php stays the slower safety net.
 * - prune() runs nightly (deploy/snapshot-all.sh): rows older than KEEP_DAYS go; event ids are never reused.
 * Payloads carry ids and short plain text only; the browser puts text in with textContent, never as HTML.
 * Unit-tested: tests/EventsTest.php.
 */
final class Events
{
    public const KEEP_DAYS = 7;
    /** at most this many rows per read; the rest come on the next one */
    public const BATCH = 100;

    /**
     * One event of $type for every person in $person_ids (each once, ids above 0)
     * @param object $db modules/db Db
     * @param iterable<int|string> $person_ids
     * @param array<string, mixed> $payload
     * @return int the rows written
     */
    public static function emit(object $db, iterable $person_ids, string $type, array $payload, string $now): int
    {
        $ids = [];
        foreach ($person_ids as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids === [] || !preg_match('/^[a-z_]{1,32}$/', $type)) {
            return 0;
        }
        // a chat message or a notice while the admin has that feature off for the shop (#326, core/Features::EVENTS):
        // nobody's screen shows it, so nothing is sent (the notice itself is kept, and on its board when it's on again)
        if (!Features::event_on($type)) {
            return 0;
        }
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        try {
            foreach (array_keys($ids) as $id) {
                $db->exec('INSERT INTO {rpos_events} (person_id, type, payload, created_at) VALUES (:person, :type, :payload, :at)',
                    ['person' => $id, 'type' => $type, 'payload' => $json, 'at' => $now]);
                // sent to the live hub when the request ends, if the caller's transaction kept the row (core/LivePublish)
                LivePublish::wrote($db);
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos events: ' . $type . ' not written: ' . $e->getMessage());

            return 0;
        }

        return count($ids);
    }

    /**
     * emit() with each person's own badge numbers in the payload ("badge": the top bar's Notice and Chat counts after
     * this change, core/Badges), so every tab and device of theirs shows the same numbers without asking again
     * @param iterable<int|string> $person_ids
     * @param array<string, mixed> $payload
     */
    public static function emit_with_badges(object $db, iterable $person_ids, string $type, array $payload, string $now): int
    {
        $done = 0;
        $seen = [];
        foreach ($person_ids as $id) {
            $id = (int) $id;
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $done += self::emit($db, [$id], $type, $payload + ['badge' => Badges::counts($db, $id)], $now);
        }

        return $done;
    }

    /**
     * The person's events after $after, oldest first, at most BATCH
     * @param object $db modules/db Db
     * @return list<array{id: int, type: string, data: array<string, mixed>}>
     */
    public static function after(object $db, int $person_id, int $after): array
    {
        $out = [];
        foreach ($db->select('SELECT event_id, type, payload FROM {rpos_events} WHERE person_id = :person AND event_id > :after ORDER BY event_id LIMIT ' . self::BATCH,
            ['person' => $person_id, 'after' => max(0, $after)]) as $row) {
            $data = json_decode((string) $row['payload'], true);
            $out[] = ['id' => (int) $row['event_id'], 'type' => (string) $row['type'], 'data' => is_array($data) ? $data : []];
        }

        return $out;
    }

    /** The newest event id of the person (0: none), where a browser opening the page starts from */
    public static function latest(object $db, int $person_id): int
    {
        try {
            return (int) $db->value('SELECT MAX(event_id) FROM {rpos_events} WHERE person_id = :person', ['person' => $person_id]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Deletes the events written before $before (Y-m-d H:i:s); returns how many */
    public static function prune(object $db, string $before): int
    {
        return $db->exec('DELETE FROM {rpos_events} WHERE created_at < :before', ['before' => $before]);
    }

    /** The text of a notice title as plain words (titles may hold the board's HTML), for a toast */
    public static function plain(string $html, int $max = 120): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }
}

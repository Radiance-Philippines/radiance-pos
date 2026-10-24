<?php
/**
 * One live stream's life (modules/live, #29), apart from PHP's output and clock so it can be tested: a retry line,
 * then every new event of the person as it is written, a heartbeat comment when nothing was sent for HEARTBEAT
 * seconds (a proxy or the CDN never sees an idle line), until SECONDS have passed or the browser has gone. The
 * browser's EventSource then reconnects by itself, sending the last id it got (Last-Event-ID), so no event is lost
 * between two streams and no PHP worker is held for long.
 *
 * Busy (every stream slot of the account in use, Live_slots): what is waiting is sent at once and the browser is told
 * to come back in BUSY_RETRY_MS, so it polls instead of holding a worker.
 * Unit-tested: tests/LiveTest.php.
 */
final class Live_stream
{
    public const SECONDS = 25;
    public const HEARTBEAT = 10;
    public const RETRY_MS = 3000;
    public const BUSY_RETRY_MS = 15000;
    public const POLL_US = 1000000;

    /**
     * @param callable(int): list<array{id: int, type: string, data: array<string, mixed>}> $read the person's events after an id
     * @param callable(string): bool $write sends text; false when the browser has gone
     * @param callable(): float $clock seconds
     * @param callable(int): void $sleep microseconds
     * @return int the last event id sent (or $after)
     */
    public static function run(int $after, bool $busy, callable $read, callable $write, callable $clock, callable $sleep, int $seconds = self::SECONDS): int
    {
        if (!$write('retry: ' . ($busy ? self::BUSY_RETRY_MS : self::RETRY_MS) . "\n\n")) {
            return $after;
        }
        $start = $clock();
        $quiet_since = $start;
        do {
            $events = $read($after);
            foreach ($events as $event) {
                if (!$write(self::frame($event))) {
                    return $after;
                }
                $after = $event['id'];
                $quiet_since = $clock();
            }
            if ($busy) {
                // what is waiting now; the rest on the next visit
                if (count($events) === Radiance\Events::BATCH) {
                    continue;
                }
                break;
            }
            if ($clock() - $quiet_since >= self::HEARTBEAT) {
                if (!$write(": hb\n\n")) {
                    return $after;
                }
                $quiet_since = $clock();
            }
            if ($clock() - $start >= $seconds) {
                break;
            }
            if (count($events) < Radiance\Events::BATCH) {
                $sleep(self::POLL_US);
            }
        } while (true);

        return $after;
    }

    /** One event as the wire format: id, event (its type), data (JSON on one line) */
    public static function frame(array $event): string
    {
        $json = json_encode($event['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return 'id: ' . (int) $event['id'] . "\nevent: " . preg_replace('/[^a-z_]/', '', (string) $event['type']) . "\ndata: " . $json . "\n\n";
    }
}

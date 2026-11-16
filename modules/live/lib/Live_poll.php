<?php
/**
 * The JSON poll (modules/live Live::poll, #362): a person's events after an id, at most LIMIT, read through the same
 * Radiance\Events::after the SSE stream uses (it gives BATCH rows a read, so a few reads fill a poll).
 * Unit-tested: tests/FlowPollTest.php.
 */
final class Live_poll
{
    public const LIMIT = 200;

    /**
     * @param callable(int): list<array{id: int, type: string, data: array<string, mixed>}> $read the person's events after an id, oldest first
     * @return array{events: list<array{id: int, type: string, data: array<string, mixed>}>, last: int}
     */
    public static function answer(callable $read, int $after, int $limit = self::LIMIT): array
    {
        $events = [];
        $last = $after;
        while (count($events) < $limit) {
            $rows = $read($last);
            $from = $last;
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if ($row['id'] <= $last) {
                    continue;
                }
                $events[] = $row;
                $last = $row['id'];
                if (count($events) >= $limit) {
                    break 2;
                }
            }
            if ($last === $from || count($rows) < Radiance\Events::BATCH) {
                break;
            }
        }

        return ['events' => $events, 'last' => $last];
    }
}

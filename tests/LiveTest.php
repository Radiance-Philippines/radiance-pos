<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/live: one stream's life (Live_stream, on a fake clock: the retry line, the events as they come, the heartbeat,
 * the 25 s end, busy = once then poll, the browser gone) and the account's stream slots (Live_slots).
 */
require_once __DIR__ . '/../modules/live/lib/Live_stream.php';
require_once __DIR__ . '/../modules/live/lib/Live_slots.php';

final class LiveTest extends TestCase
{
    /** @return array{0: callable, 1: callable, 2: callable, 3: callable, 4: array} read, write, clock, sleep, and what was written */
    private function fakes(array $script, int $fail_after = PHP_INT_MAX): array
    {
        $state = (object) ['t' => 0.0, 'out' => [], 'reads' => 0];
        $read = static function (int $after) use ($script, $state): array {
            $state->reads++;
            $at = (int) floor($state->t);
            return array_values(array_filter($script[$at] ?? [], static fn (array $e): bool => $e['id'] > $after));
        };
        $write = static function (string $text) use ($state, $fail_after): bool {
            $state->out[] = $text;

            return count($state->out) <= $fail_after;
        };
        $clock = static fn (): float => $state->t;
        $sleep = static function (int $us) use ($state): void {
            $state->t += $us / 1e6;
        };

        return [$read, $write, $clock, $sleep, $state];
    }

    public function testAStreamSendsWhatComesKeepsTheLineAliveAndEnds(): void
    {
        $script = [2 => [['id' => 7, 'type' => 'notice', 'data' => ['notice_id' => 3, 'title' => 'Bago "ito"']]], 3 => [['id' => 8, 'type' => 'chat', 'data' => ['thread_id' => 1]]]];
        [$read, $write, $clock, $sleep, $state] = $this->fakes($script);
        $last = Live_stream::run(5, false, $read, $write, $clock, $sleep);
        $this->assertSame(8, $last);
        $this->assertSame("retry: 3000\n\n", $state->out[0]);
        $this->assertSame("id: 7\nevent: notice\ndata: {\"notice_id\":3,\"title\":\"Bago \\\"ito\\\"\"}\n\n", $state->out[1]);
        $this->assertSame("id: 8\nevent: chat\ndata: {\"thread_id\":1}\n\n", $state->out[2]);
        // quiet from 3 s: heartbeats at 13 and 23 s; the stream ends at 25 s
        $this->assertSame([": hb\n\n", ": hb\n\n"], array_slice($state->out, 3));
        $this->assertEqualsWithDelta(Live_stream::SECONDS, $state->t, 1.0);
    }

    public function testBusyMeansWhatIsWaitingThenComeBackLater(): void
    {
        [$read, $write, $clock, $sleep, $state] = $this->fakes([0 => [['id' => 2, 'type' => 'badge', 'data' => []]]]);
        $this->assertSame(2, Live_stream::run(0, true, $read, $write, $clock, $sleep));
        $this->assertSame("retry: 15000\n\n", $state->out[0]);
        $this->assertCount(2, $state->out);
        $this->assertSame(0.0, $state->t, 'no worker is held');
    }

    public function testAGoneBrowserEndsTheStream(): void
    {
        [$read, $write, $clock, $sleep, $state] = $this->fakes([1 => [['id' => 4, 'type' => 'chat', 'data' => []], ['id' => 5, 'type' => 'chat', 'data' => []]]], 2);
        // the second event's write fails: the stream stops there, and the browser's Last-Event-ID stays at 4
        $this->assertSame(4, Live_stream::run(0, false, $read, $write, $clock, $sleep));
        $this->assertLessThan(2.0, $state->t);
    }

    public function testTheAccountHasAFixedNumberOfStreamSlots(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-live-' . bin2hex(random_bytes(4));
        $held = [];
        for ($i = 0; $i < 3; $i++) {
            $held[] = Live_slots::take($dir, 3);
        }
        $this->assertNotContains(null, $held);
        $this->assertNull(Live_slots::take($dir, 3), 'every slot in use');
        fclose(array_pop($held));
        $this->assertNotNull($again = Live_slots::take($dir, 3), 'a closed stream frees its slot');
        foreach ([...$held, $again] as $h) {
            fclose($h);
        }
        array_map('unlink', glob($dir . '/slot-*'));
        rmdir($dir);
        $this->assertSame('/home/u/radiance-pos/run/live', Live_slots::dir('/home/u/radiance-pos/tenants/pgt'));
    }
}

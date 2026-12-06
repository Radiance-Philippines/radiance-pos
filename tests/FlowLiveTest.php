<?php
use PHPUnit\Framework\TestCase;

/*
 * The JSON poll (modules/live Live_poll, and Live_hub::verify for its ticket). The feed through Radiance Flow (#362) is gone:
 * the live feed goes to radiance-hub (tests/LiveForwardTest.php, tests/LivePublishTest.php, tests/LiveHubPushTest.php).
 */
require_once __DIR__ . '/../tools/live-forward.php';
require_once __DIR__ . '/../modules/live/lib/Live_hub.php';
require_once __DIR__ . '/../modules/live/lib/Live_poll.php';

final class FlowLiveTest extends TestCase
{
    public function testThePollGivesAtMostTwoHundredEventsAfterAnId(): void
    {
        $all = [];
        for ($i = 1; $i <= 450; $i++) {
            $all[] = ['id' => $i * 2, 'type' => 'notice', 'data' => ['n' => $i]];
        }
        $reads = 0;
        $read = static function (int $after) use ($all, &$reads): array {
            $reads++;

            return array_slice(array_values(array_filter($all, static fn (array $e): bool => $e['id'] > $after)), 0, Radiance\Events::BATCH);
        };
        $a = Live_poll::answer($read, 100);
        $this->assertCount(200, $a['events']);
        $this->assertSame(102, $a['events'][0]['id']);
        $this->assertSame(500, $a['last']);
        $this->assertSame(500, $a['events'][199]['id']);
        $this->assertSame(2, $reads, '100 rows a read, two reads');
        $next = Live_poll::answer($read, $a['last']);
        $this->assertCount(200, $next['events']);
        $this->assertSame(502, $next['events'][0]['id']);
        $tail = Live_poll::answer($read, 880);
        $this->assertCount(10, $tail['events']);
        $this->assertSame(900, $tail['last']);
        $none = Live_poll::answer($read, 900);
        $this->assertSame(['events' => [], 'last' => 900], $none);
        // a reader that keeps giving old rows does not loop for ever
        $stuck = Live_poll::answer(static fn (int $after): array => array_fill(0, Radiance\Events::BATCH, ['id' => 1, 'type' => 'x', 'data' => []]), 5);
        $this->assertSame(['events' => [], 'last' => 5], $stuck);
    }

    public function testThePollTicketIsTheLiveHubTicket(): void
    {
        $secret = str_repeat('k', 40);
        $t = Live_hub::ticket('demo', 7, $secret, 1700000000);
        $this->assertSame(['s' => 'demo', 'p' => 7, 'e' => 1700000000 + Live_hub::TTL], Live_hub::verify($t, $secret, 1700000001));
        $this->assertNull(Live_hub::verify($t, $secret, 1700000000 + Live_hub::TTL + 1), 'run out');
        $this->assertNull(Live_hub::verify($t, str_repeat('x', 40), 1700000001), 'another secret');
        [$body, $sig] = explode('.', $t);
        $this->assertNull(Live_hub::verify($body . 'x.' . $sig, $secret, 1700000001), 'changed body');
        $this->assertNull(Live_hub::verify($body, $secret), 'no signature');
        $this->assertNull(Live_hub::verify('', $secret));
        $this->assertNull(Live_hub::verify(Live_hub::ticket('demo', 0, $secret, 1700000000), $secret, 1700000001), 'no person');
    }
}

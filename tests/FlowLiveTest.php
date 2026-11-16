<?php
use PHPUnit\Framework\TestCase;

/*
 * #362: the live feed through Radiance Flow (tools/live-forward.php with "via": "flow") and the JSON poll
 * (modules/live Live_poll, and Live_hub::verify for its ticket).
 */
require_once __DIR__ . '/../tools/live-forward.php';
require_once __DIR__ . '/../modules/live/lib/Live_hub.php';
require_once __DIR__ . '/../modules/live/lib/Live_poll.php';

final class FlowLiveTest extends TestCase
{
    public function testARoundBecomesFlowEvents(): void
    {
        $batch = ['demo' => [
            ['id' => 7, 'person' => 17, 'type' => 'notice', 'payload' => json_decode('{"notice_id":3,"title":"Bago \"ito\" é"}')],
            ['id' => 8, 'person' => 2, 'type' => 'chat', 'payload' => new stdClass()],
        ], 'lr' => [['id' => 1, 'person' => 5, 'type' => 'notice', 'payload' => json_decode('{"a":[]}')]]];
        $events = rpos_forward_flow_events($batch);
        $this->assertSame([
            ['topic' => 'pos.live', 'key' => 'demo', 'offset' => 7, 'type' => 'notice', 'audience' => '17', 'payload' => '{"notice_id":3,"title":"Bago \"ito\" é"}'],
            ['topic' => 'pos.live', 'key' => 'demo', 'offset' => 8, 'type' => 'chat', 'audience' => '2', 'payload' => '{}'],
            ['topic' => 'pos.live', 'key' => 'lr', 'offset' => 1, 'type' => 'notice', 'audience' => '5', 'payload' => '{"a":[]}'],
        ], $events);
        // and the wire form: offset a string, payload base64 of that very text
        $seen = null;
        (new Radiance\Flow\Client('https://f.test', 't', static function (string $url, string $body) use (&$seen): array {
            $seen = json_decode($body, true);

            return [200, '{"taken":3}'];
        }))->publishBatch($events);
        $this->assertSame('7', $seen['events'][0]['offset']);
        $this->assertSame($events[0]['payload'], base64_decode($seen['events'][0]['payload']));
        $this->assertSame('{}', base64_decode($seen['events'][1]['payload']));
    }

    public function testViaFlowWithoutAFlowFileStopsAndPushIsTheDefault(): void
    {
        $home = sys_get_temp_dir() . '/rpos-fwd-flow-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        putenv('RPOS_HOME=' . $home);
        try {
            file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => str_repeat('s', 40), 'via' => 'flow']));
            $this->assertSame(1, rpos_forward_main(['live-forward.php', '--once']), 'via flow needs run/flow.json');
            $this->assertFileDoesNotExist($home . '/run/live-forward.lock');
            file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => 'short']));
            $this->assertSame(1, rpos_forward_main(['live-forward.php', '--once']), 'no via: today\'s check of the hub secret');
            file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => 'short', 'via' => 'push']));
            $this->assertSame(1, rpos_forward_main(['live-forward.php', '--once']), '"push" is the same as none');
        } finally {
            putenv('RPOS_HOME');
            foreach (glob($home . '/run/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($home . '/run');
            rmdir($home);
        }
    }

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

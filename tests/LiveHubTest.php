<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/live/lib/Live_hub: the live hub's tickets (the same bytes radiance-hub checks for app pos; live-hub/test.mjs
 * holds this very vector), the account's hub file, and the per-shop switch (LIVE_HUB=on in the shop's .env).
 */
require_once __DIR__ . '/../modules/live/lib/Live_hub.php';

final class LiveHubTest extends TestCase
{
    public function testATicketIsTheShopThePersonAndAnExpirySigned(): void
    {
        $t = Live_hub::ticket('demo', 7, str_repeat('k', 40), 1700000000);
        $this->assertSame('eyJzIjoiZGVtbyIsInAiOjcsImUiOjE3MDAwNDMyMDB9.o-OIYeomw59jP3S4rm88lcCify7-bW7xg0k4h14SC_o', $t);
        [$body] = explode('.', $t);
        $this->assertSame(['s' => 'demo', 'p' => 7, 'e' => 1700000000 + Live_hub::TTL], json_decode(base64_decode(strtr($body, '-_', '+/')), true));
        $this->assertNotSame($t, Live_hub::ticket('demo', 7, str_repeat('x', 40), 1700000000), 'another secret, another signature');
    }

    public function testTheHubFileAndTheShopSwitch(): void
    {
        $file = sys_get_temp_dir() . '/rpos-hub-' . bin2hex(random_bytes(4)) . '.json';
        $this->assertNull(Live_hub::config($file), 'no file: no hub');
        file_put_contents($file, json_encode(['url' => 'https://live.radianceph.com/', 'secret' => 'short']));
        $this->assertNull(Live_hub::config($file), 'a short secret is refused');
        file_put_contents($file, json_encode(['url' => 'javascript:alert(1)', 'secret' => str_repeat('s', 40)]));
        $this->assertNull(Live_hub::config($file), 'not a web address');
        file_put_contents($file, json_encode(['url' => 'https://live.radianceph.com/', 'secret' => str_repeat('s', 40)]));
        $config = Live_hub::config($file);
        $this->assertSame('https://live.radianceph.com', $config['url']);
        $this->assertStringStartsWith('https://live.radianceph.com/stream?t=', Live_hub::stream_url($config, 'demo', 7));
        unlink($file);
        // the switch: LIVE_HUB=on, and only with a hub file (none in the tests: RPOS_TENANT_DIR is not set)
        $this->assertFalse(Live_hub::enabled(['LIVE_HUB' => 'on']));
        $this->assertFalse(Live_hub::enabled([]));
    }

    /** @param array<string, mixed> $hub run/live-hub.json; $flow run/flow.json (null: none) */
    private function home(array $hub, ?array $flow = null): string
    {
        $home = sys_get_temp_dir() . '/rpos-ws-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        file_put_contents($home . '/run/live-hub.json', json_encode($hub));
        if ($flow !== null) {
            file_put_contents($home . '/run/flow.json', json_encode($flow));
        }

        return $home . '/run/live-hub.json';
    }

    private function drop(string $file): void
    {
        foreach (glob(dirname($file) . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir(dirname($file));
        rmdir(dirname($file, 2));
    }

    public function testThePagesLiveConfigIsTheHubLineAndItsTicketOnly(): void
    {
        $hub = ['url' => 'https://hub.radianceph.com', 'secret' => str_repeat('s', 40)];
        // a leftover run/flow.json and LIVE_TRANSPORT=ws change nothing: Radiance Flow is not a live path any more
        $file = $this->home($hub, ['url' => 'https://live.radianceph.com:8443']);
        $url = static fn (string $p): string => '/demo/' . $p;
        $asset = static fn (string $p): string => '/a/' . $p;
        try {
            $this->assertSame([], Live_hub::page('demo', 7, $url, $asset, [], $file), 'no LIVE_HUB: the shop\'s own line');
            $this->assertSame([], Live_hub::page('demo', 7, $url, $asset, ['LIVE_TRANSPORT' => 'ws'], $file), 'ws alone is nothing now');
            $on = Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on'], $file);
            $this->assertSame(['hub', 'ticket'], array_keys($on));
            $this->assertStringStartsWith('https://hub.radianceph.com/stream?t=', $on['hub']);
            $this->assertSame('/demo/live/ticket', $on['ticket']);
            $this->assertSame($on, Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on', 'LIVE_TRANSPORT' => 'ws'], $file));
            // the ticket in that address is the hub's: the shop, the person, an expiry, signed with the hub file's secret
            parse_str((string) parse_url($on['hub'], PHP_URL_QUERY), $q);
            $this->assertSame(['s' => 'demo', 'p' => 7], array_intersect_key((array) Live_hub::verify($q['t'], $hub['secret']), ['s' => 1, 'p' => 1]));
            $this->assertNull(Live_hub::verify($q['t'], str_repeat('x', 40)), 'another secret: refused');
            $this->assertSame([], Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on'], '/nonexistent/live-hub.json'), 'no hub file: nothing');
        } finally {
            $this->drop($file);
        }
    }
}

<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/live/lib/Live_hub: the live hub's tickets (the same bytes live-hub/server.mjs checks: live-hub/test.mjs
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

    public function testTheTransportSwitchIsSseUnlessTheShopSaysWsAndFlowHasAnAddress(): void
    {
        $hub = ['url' => 'https://live.radianceph.com', 'secret' => str_repeat('s', 40)];
        $file = $this->home($hub, ['url' => 'https://live.radianceph.com:8443/']);
        try {
            $this->assertSame('sse', Live_hub::transport([], $file), 'default');
            $this->assertSame('sse', Live_hub::transport(['LIVE_TRANSPORT' => 'sse'], $file));
            $this->assertSame('sse', Live_hub::transport(['LIVE_TRANSPORT' => 'carrier-pigeon'], $file));
            $this->assertSame('ws', Live_hub::transport(['LIVE_TRANSPORT' => 'ws'], $file));
            $this->assertSame('ws', Live_hub::transport(['LIVE_TRANSPORT' => ' WS '], $file), 'any case');
            $this->assertSame('wss://live.radianceph.com:8443/ws', Live_hub::ws_url($file), 'from run/flow.json: https becomes wss');
        } finally {
            $this->drop($file);
        }
        // no address for /ws, or no hub file (the ticket's secret): back to SSE whatever the .env says
        $file = $this->home($hub);
        try {
            $this->assertNull(Live_hub::ws_url($file));
            $this->assertSame('sse', Live_hub::transport(['LIVE_TRANSPORT' => 'ws'], $file));
        } finally {
            $this->drop($file);
        }
        $file = $this->home(['url' => 'https://live.radianceph.com', 'secret' => 'short'], ['url' => 'https://live.radianceph.com:8443']);
        try {
            $this->assertSame('sse', Live_hub::transport(['LIVE_TRANSPORT' => 'ws'], $file));
        } finally {
            $this->drop($file);
        }
    }

    public function testTheWsAddressIsTheHubFilesOwnOrFlowsAndNothingElse(): void
    {
        $hub = ['url' => 'https://live.radianceph.com', 'secret' => str_repeat('s', 40)];
        foreach ([
            [$hub + ['ws' => 'wss://flow.example.com:8443/ws'], ['url' => 'https://other.example.com'], 'wss://flow.example.com:8443/ws'],
            [$hub + ['ws' => 'javascript:alert(1)'], ['url' => 'https://other.example.com'], null],
            [$hub + ['ws' => 'wss://flow.example.com/not-ws'], null, null],
            [$hub, ['url' => 'http://127.0.0.1:3912'], 'ws://127.0.0.1:3912/ws'],
            [$hub, ['url' => 'ftp://x'], null],
        ] as [$h, $flow, $want]) {
            $file = $this->home($h, $flow);
            try {
                $this->assertSame($want, Live_hub::ws_url($file), json_encode([$h['ws'] ?? null, $flow]));
            } finally {
                $this->drop($file);
            }
        }
    }

    public function testThePagesLiveConfigDiffersOnlyWithWs(): void
    {
        $hub = ['url' => 'https://live.radianceph.com', 'secret' => str_repeat('s', 40)];
        $file = $this->home($hub, ['url' => 'https://live.radianceph.com:8443']);
        $url = static fn (string $p): string => '/demo/' . $p;
        $asset = static fn (string $p): string => '/a/' . $p;
        try {
            $this->assertSame([], Live_hub::page('demo', 7, $url, $asset, [], $file), 'neither: as before, the shop\'s own line');
            $hubOnly = Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on'], $file);
            $this->assertSame(['hub', 'ticket'], array_keys($hubOnly), 'LIVE_HUB=on alone: exactly what it was');
            $this->assertSame('/demo/live/ticket', $hubOnly['ticket']);
            $this->assertSame($hubOnly, Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on', 'LIVE_TRANSPORT' => 'sse'], $file));
            $ws = Live_hub::page('demo', 7, $url, $asset, ['LIVE_TRANSPORT' => 'ws'], $file);
            $this->assertSame(['transport' => 'ws', 'ws' => 'wss://live.radianceph.com:8443/ws', 'ticket' => '/demo/live/ticket', 'lib' => '/a/js/lib/flow-live.js'], $ws);
            $both = Live_hub::page('demo', 7, $url, $asset, ['LIVE_HUB' => 'on', 'LIVE_TRANSPORT' => 'ws'], $file);
            $this->assertSame(['hub', 'ticket', 'transport', 'ws', 'lib'], array_keys($both), 'the SSE hub line stays as the fall-back');
            $this->assertSame([], Live_hub::page('demo', 7, $url, $asset, ['LIVE_TRANSPORT' => 'ws'], '/nonexistent/live-hub.json'), 'no hub file: nothing');
        } finally {
            $this->drop($file);
        }
    }
}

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
}

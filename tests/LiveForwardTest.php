<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/live-forward.php, the cron loop that feeds the VPS hub (owner, 2026-10-24: "a dedicated cron that switches each
 * shop to process"): only shops with LIVE_HUB=on; a shop seen the first time starts at its newest event (no backlog);
 * each round takes every shop's rows after its cursor; the push is signed as live-hub/server.mjs checks it
 * (live-hub/test-push.mjs holds the same vector).
 */
require_once __DIR__ . '/../tools/live-forward.php';

final class LiveForwardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-forward-' . bin2hex(random_bytes(4));
        foreach (['demo' => 'LIVE_HUB=on', 'pgt' => 'LIVE_HUB=off', 'lr' => "BASE_URL=x\nlive_hub = ON\n"] as $slug => $env) {
            mkdir($this->dir . '/' . $slug, 0700, true);
            file_put_contents($this->dir . '/' . $slug . '/.env', $env);
            $db = new PDO('sqlite:' . $this->dir . '/' . $slug . '/pos.sqlite');
            $db->exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
            $db->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (1, 'notice', '{\"notice_id\":1}', '2026-10-24 09:00:00')");
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir . '/*/.env') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->dir . '/*') ?: [] as $d) {
            rmdir($d);
        }
        rmdir($this->dir);
    }

    public function testOnlyTheShopsTurnedOnFromTheirNewestEvent(): void
    {
        $shops = rpos_forward_shops($this->dir);
        $this->assertSame(['demo', 'lr'], array_keys($shops), 'LIVE_HUB=on only (any case)');
        $handles = [];
        [$batch, $cursors] = rpos_forward_round($shops, [], $handles);
        $this->assertSame([], $batch, 'the first time: no backlog');
        $this->assertSame(['demo' => 1, 'lr' => 1], $cursors);
        $db = new PDO('sqlite:' . $shops['demo']);
        $db->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (7, 'chat', '{\"thread_id\":3}', '2026-10-24 09:01:00'), (8, 'badge', 'not json', '2026-10-24 09:01:00')");
        [$batch, $cursors] = rpos_forward_round($shops, $cursors, $handles);
        $this->assertSame(['demo'], array_keys($batch));
        $this->assertSame('{"id":2,"person":7,"type":"chat","payload":{"thread_id":3}}', json_encode($batch['demo'][0]));
        $this->assertSame('{}', json_encode((object) json_decode('{}')), '{} stays {}');
        $this->assertEquals(new stdClass(), $batch['demo'][1]['payload'], 'a broken payload goes as {}');
        $this->assertSame(['demo' => 3, 'lr' => 1], $cursors);
        [$batch] = rpos_forward_round($shops, $cursors, $handles);
        $this->assertSame([], $batch, 'nothing twice');
    }

    public function testThePushIsSignedAsTheHubChecksIt(): void
    {
        $this->assertSame(['X-Live-Time' => '1700000000', 'X-Live-Signature' => '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483'],
            rpos_forward_sign('{"shops":{}}', str_repeat('k', 40), 1700000000));
    }
}

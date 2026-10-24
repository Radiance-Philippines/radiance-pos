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

    public function testTheStatusFileForTheAdmin(): void
    {
        // the previous run's file: yesterday's totals start again, the shops and the hub's last answer stay
        $prev = ['today' => ['date' => '2026-10-23', 'rounds' => 90, 'sent' => 12, 'failed' => 1], 'shops' => ['demo' => ['sent_today' => 12, 'cursor' => 1, 'last_event_at' => '2026-10-23 18:00:00']], 'hub' => ['ok' => true], 'last_ok' => '2026-10-23T10:00:00+00:00'];
        $status = rpos_forward_status_start($prev, '2026-10-24', 1761300000);
        $this->assertSame(['date' => '2026-10-24', 'rounds' => 0, 'sent' => 0, 'failed' => 0], $status['today']);
        $this->assertSame(0, $status['shops']['demo']['sent_today']);
        $this->assertSame(['ok' => true], $status['hub']);
        $this->assertNull($status['run']['ended']);
        $again = rpos_forward_status_start(['today' => ['date' => '2026-10-24', 'rounds' => 5, 'sent' => 3, 'failed' => 0], 'shops' => ['demo' => ['sent_today' => 3]]], '2026-10-24', 1761300000);
        $this->assertSame(3, $again['today']['sent'], 'the same day carries on');
        $this->assertSame(3, $again['shops']['demo']['sent_today']);

        $shops = rpos_forward_shops($this->dir);
        $handles = [];
        [, $cursors] = rpos_forward_round($shops, [], $handles);
        (new PDO('sqlite:' . $shops['lr']))->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (7, 'chat', '{}', '2026-10-24 09:05:00'), (7, 'badge', '{}', '2026-10-24 09:05:01')");
        [$batch, $moved, $at] = rpos_forward_round($shops, $cursors, $handles);
        $this->assertSame(['lr' => '2026-10-24 09:05:01'], $at, 'the newest forwarded event\'s time');
        // a failed push: counted, the error kept, the shop not moved on
        $failed = rpos_forward_status_round($status, $shops, $batch, $cursors, $at, false, 'the hub did not answer', 12.4, 1761300001);
        $this->assertSame([1, 0], [$failed['run']['failed'], $failed['run']['sent']]);
        $this->assertSame('the hub did not answer', $failed['last_error']['message']);
        $this->assertSame(0, $failed['shops']['lr']['sent_today']);
        $this->assertSame(['demo', 'lr'], array_keys($failed['shops']), 'every forwarded shop, and only those');
        // the next second it goes through
        $done = rpos_forward_status_round($failed, $shops, $batch, $moved, $at, true, null, 8.0, 1761300002);
        $this->assertSame([2, 1, 2], [$done['run']['sent'], $done['run']['failed'], $done['today']['sent']]);
        $this->assertSame(['sent_today' => 2, 'last_event_at' => '2026-10-24 09:05:01', 'cursor' => 3], $done['shops']['lr']);
        $this->assertSame([8, 12], [$done['run']['round_ms'], $done['run']['max_round_ms']]);
        $this->assertSame(gmdate('c', 1761300002), $done['last_ok']);

        $file = $this->dir . '/live-status.json';
        rpos_forward_status_write($file, $done);
        $this->assertSame($done['shops'], json_decode((string) file_get_contents($file), true)['shops']);
        unlink($file);
    }

    public function testThePushIsSignedAsTheHubChecksIt(): void
    {
        $this->assertSame(['X-Live-Time' => '1700000000', 'X-Live-Signature' => '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483'],
            rpos_forward_sign('{"shops":{}}', str_repeat('k', 40), 1700000000));
    }
}

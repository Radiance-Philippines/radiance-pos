<?php
use PHPUnit\Framework\TestCase;

/*
 * Publish on write (core/LivePublish): the rows a request wrote go to the live hub (radiance-hub, POST <hub>/pos/push, signed)
 * after the response, only the committed ones, in live-forward's mapping, at most 500 to a call, never throwing into the
 * request and never retrying a hub that is down; the switch is run/live-hub.json's "publish_on_write"; and
 * tools/live-forward.php --once is the sweep that catches up what was missed.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../tools/live-forward.php';

final class LivePublishTest extends TestCase
{
    private Db $db;
    private string $file;
    /** @var list<array<string, mixed>> the push bodies the hub was sent */
    private array $calls = [];
    /** @var list<array{url: string, headers: list<string>, raw: string}> */
    private array $wire = [];
    private int $status = 200;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('live_publish');
        $this->calls = [];
        $this->status = 200;
        $this->wire = [];
        Radiance\LivePublish::use_for_tests('demo', $this->hub(), $this->transport());
    }

    protected function tearDown(): void
    {
        Radiance\LivePublish::use_for_tests(null);
        Db::disconnect('live_publish');
        rpos_people_test_drop($this->file);
    }

    /** @return array{push: string, secret: string} */
    private function hub(): array
    {
        return ['push' => 'https://hub.test/pos/push', 'secret' => str_repeat('s', 40)];
    }

    private function transport(): callable
    {
        return function (string $url, string $body, array $headers): array {
            $this->calls[] = json_decode($body, true);
            $this->wire[] = ['url' => $url, 'headers' => $headers, 'raw' => $body];

            return [$this->status, $this->status === 200 ? '{"ok":true,"taken":1}' : ''];
        };
    }

    /** @return list<int> the offsets sent, call after call */
    private function offsets(): array
    {
        $out = [];
        foreach ($this->calls as $call) {
            foreach ($call['shops'] as $rows) {
                foreach ($rows as $e) {
                    $out[] = $e['id'];
                }
            }
        }

        return $out;
    }

    public function testCommittedRowsArePublishedInOrderInLiveForwardsMapping(): void
    {
        $this->db->transaction(function (object $db): void {
            Radiance\Events::emit($db, [4, 3], 'notice', ['notice_id' => 5, 'title' => 'Bago "ito" é'], '2026-11-17 08:00:00');
            Radiance\Events::emit($db, [4], 'badge', [], '2026-11-17 08:00:01');
        });
        $this->assertSame(0, count($this->calls), 'nothing goes while the request runs');
        $this->assertSame(3, Radiance\LivePublish::flush());
        $this->assertCount(1, $this->calls);
        $this->assertSame([1, 2, 3], $this->offsets());

        // the mapping is the one live-forward sends (both use LiveHubPush::rows)
        $sent = $this->calls[0]['shops']['demo'];
        $this->assertSame(['demo'], array_keys($this->calls[0]['shops']));
        $this->assertSame(4, $sent[0]['person']);
        $this->assertSame('notice', $sent[0]['type']);
        $this->assertSame(['notice_id' => 5, 'title' => 'Bago "ito" é'], $sent[0]['payload']);
        $this->assertStringContainsString('"payload":{}', $this->wire[0]['raw'], '{} stays {}');
        // signed as the hub checks it, to the hub's per-app push address
        $this->assertSame('https://hub.test/pos/push', $this->wire[0]['url']);
        $time = substr($this->wire[0]['headers'][1], strlen('X-Live-Time: '));
        $this->assertSame('X-Live-Signature: ' . hash_hmac('sha256', $time . '.' . $this->wire[0]['raw'], str_repeat('s', 40)), $this->wire[0]['headers'][2]);
        $this->assertSame(0, Radiance\LivePublish::flush(), 'once: a second flush has nothing left');
    }

    public function testARolledBackTransactionPublishesNothing(): void
    {
        try {
            $this->db->transaction(function (object $db): void {
                Radiance\Events::emit($db, [3], 'notice', ['notice_id' => 1], '2026-11-17 08:00:00');
                throw new RuntimeException('the change failed');
            });
            $this->fail('the transaction should have thrown');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, Radiance\LivePublish::flush(), 'the row is not in the file: nothing is sent');
        $this->assertSame([], $this->calls);
        // a later committed one is published as what it is (SQLite rolls the sequence back too, so it takes id 1 again,
        // and the rolled-back notice, never in the file, is not sent under it)
        $this->db->transaction(static fn (object $db) => Radiance\Events::emit($db, [3], 'chat', ['thread_id' => 2], '2026-11-17 08:01:00'));
        $this->assertSame(1, Radiance\LivePublish::flush());
        $this->assertCount(1, $this->calls);
        $this->assertSame(['chat'], array_column($this->calls[0]['shops']['demo'], 'type'));
    }

    public function testBatchesOfAtMost500(): void
    {
        $this->db->transaction(function (object $db): void {
            for ($i = 0; $i < 1203; $i++) {
                Radiance\Events::emit($db, [3], 'badge', ['n' => $i], '2026-11-17 08:00:00');
            }
        });
        $this->assertSame(1203, Radiance\LivePublish::flush());
        $this->assertSame([500, 500, 203], array_map(static fn (array $c): int => count($c['shops']['demo']), $this->calls));
        $this->assertSame(range(1, 1203), $this->offsets(), 'event_id order across the calls');
    }

    public function testAFailedPublishNeverThrowsAndLeavesTheRowsToLiveForward(): void
    {
        $this->status = 503;
        $this->db->transaction(static fn (object $db) => Radiance\Events::emit($db, [3], 'notice', [], '2026-11-17 08:00:00'));
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertSame(0, Radiance\LivePublish::flush());
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertCount(1, $this->calls, 'tried once; the rest is live-forward\'s');
        // the row is still in the shop's file for live-forward's read after its cursor
        $this->assertSame([1], array_column(Radiance\Events::after($this->db, 3, 0), 'id'));
    }

    public function testNothingIsSentWhenItIsSwitchedOff(): void
    {
        Radiance\LivePublish::use_for_tests('demo', null);
        $this->db->transaction(static fn (object $db) => Radiance\Events::emit($db, [3], 'notice', [], '2026-11-17 08:00:00'));
        $this->assertSame(0, Radiance\LivePublish::flush());
        $this->assertSame([], $this->calls);
        // the switch itself: run/live-hub.json, "publish_on_write": true and nothing else
        $home = sys_get_temp_dir() . '/rpos-pow-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        try {
            $this->assertFalse(Radiance\LivePublish::switched_on($home), 'no file');
            foreach ([[[], false], [['publish_on_write' => false], false], [['publish_on_write' => 'true'], false], [['publish_on_write' => true], true]] as [$data, $on]) {
                file_put_contents($home . '/run/live-hub.json', json_encode($data + ['url' => 'https://hub.example.com', 'secret' => str_repeat('s', 40)]));
                $this->assertSame($on, Radiance\LivePublish::switched_on($home), json_encode($data));
            }
        } finally {
            @unlink($home . '/run/live-hub.json');
            rmdir($home . '/run');
            rmdir($home);
        }
    }

    public function testOnceSweepsEveryShopUntilCaughtUpThenExits(): void
    {
        $home = sys_get_temp_dir() . '/rpos-once-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        foreach (['demo', 'lr'] as $slug) {
            mkdir($home . '/tenants/' . $slug, 0700, true);
            file_put_contents($home . '/tenants/' . $slug . '/.env', "LIVE_HUB=on\n");
            $db = new PDO('sqlite:' . $home . '/tenants/' . $slug . '/pos.sqlite');
            $db->exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
        }
        file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => str_repeat('s', 40), 'via' => 'flow']));  // a leftover "via": it is ignored
        file_put_contents($home . '/run/live-forward.json', json_encode(['demo' => 0, 'lr' => 0]));
        $insert = static function (string $home, string $slug, int $n): void {
            $pdo = new PDO('sqlite:' . $home . '/tenants/' . $slug . '/pos.sqlite');
            $pdo->beginTransaction();
            for ($i = 0; $i < $n; $i++) {
                $pdo->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (7, 'badge', '{}', '2026-11-17 09:00:00')");
            }
            $pdo->commit();
        };
        $insert($home, 'demo', 1100);
        $insert($home, 'lr', 3);
        putenv('RPOS_HOME=' . $home);
        $keys = [];
        $transport = function (string $url, string $body) use (&$keys): array {
            foreach (json_decode($body, true)['shops'] as $slug => $rows) {
                foreach ($rows as $e) {
                    $keys[$slug][] = $e['id'];
                }
            }

            return [200, '{"ok":true}'];
        };
        try {
            ob_start();
            $code = rpos_forward_main(['live-forward.php', '--once', '--seconds', '20'], $transport);
            $out = ob_get_clean();
            $this->assertSame(0, $code);
            $this->assertSame("forwarded 1103\n", $out);
            $this->assertSame(range(1, 1100), $keys['demo'], 'every row of a shop with a backlog, in order');
            $this->assertSame([1, 2, 3], $keys['lr']);
            $this->assertSame(['demo' => 1100, 'lr' => 3], json_decode((string) file_get_contents($home . '/run/live-forward.json'), true));
            $this->assertFileExists($home . '/run/live-status.json');
            // a second sweep with nothing new sends nothing and exits at once
            $keys = [];
            ob_start();
            rpos_forward_main(['live-forward.php', '--once'], $transport);
            $this->assertSame("forwarded 0\n", ob_get_clean());
            $this->assertSame([], $keys);
        } finally {
            putenv('RPOS_HOME');
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($home);
        }
    }
}

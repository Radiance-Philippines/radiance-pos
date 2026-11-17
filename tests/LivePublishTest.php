<?php
use PHPUnit\Framework\TestCase;

/*
 * Publish on write (radiance-flow#15, core/LivePublish): the rows a request wrote go to Flow after the response, only
 * the committed ones, in live-forward's mapping, at most 500 to a call, never throwing into the request; the switch is
 * run/live-hub.json's "publish_on_write"; and tools/live-forward.php --once is the sweep that catches up what was missed.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../tools/live-forward.php';

final class LivePublishTest extends TestCase
{
    private Db $db;
    private string $file;
    /** @var list<array<string, mixed>> the PublishBatch bodies Flow was sent */
    private array $calls = [];
    private int $status = 200;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('live_publish');
        $this->calls = [];
        $this->status = 200;
        Radiance\LivePublish::use_for_tests('demo', $this->client());
    }

    protected function tearDown(): void
    {
        Radiance\LivePublish::use_for_tests(null);
        Db::disconnect('live_publish');
        rpos_people_test_drop($this->file);
    }

    private function client(): Radiance\Flow\Client
    {
        return new Radiance\Flow\Client('https://flow.test', 'tok', function (string $url, string $body): array {
            $this->calls[] = json_decode($body, true);

            return [$this->status, $this->status === 200 ? '{"taken":1}' : '{"code":"unavailable","message":"down"}'];
        });
    }

    /** @return list<int> the offsets sent, call after call */
    private function offsets(): array
    {
        $out = [];
        foreach ($this->calls as $call) {
            foreach ($call['events'] as $e) {
                $out[] = (int) $e['offset'];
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

        // the mapping is exactly the one live-forward sends for the same rows
        $rows = $this->db->select('SELECT event_id, person_id, type, payload, created_at FROM {rpos_events} ORDER BY event_id');
        $theirs = rpos_forward_flow_events(['demo' => array_map(static function (array $r): array {
            $payload = json_decode((string) $r['payload']);

            return ['id' => (int) $r['event_id'], 'person' => (int) $r['person_id'], 'type' => (string) $r['type'], 'payload' => is_object($payload) ? $payload : new stdClass()];
        }, $rows)]);
        $this->assertSame($theirs, Radiance\LivePublish::events('demo', $rows));
        $sent = $this->calls[0]['events'];
        $this->assertSame('pos.live', $sent[0]['topic']);
        $this->assertSame('demo', $sent[0]['key']);
        $this->assertSame('4', $sent[0]['audience']);
        $this->assertSame($theirs[0]['payload'], base64_decode($sent[0]['payload']));
        $this->assertSame('{}', base64_decode($sent[2]['payload']), '{} stays {}');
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
        $this->assertSame(['chat'], array_column($this->calls[0]['events'], 'type'));
    }

    public function testBatchesOfAtMost500(): void
    {
        $this->db->transaction(function (object $db): void {
            for ($i = 0; $i < 1203; $i++) {
                Radiance\Events::emit($db, [3], 'badge', ['n' => $i], '2026-11-17 08:00:00');
            }
        });
        $this->assertSame(1203, Radiance\LivePublish::flush());
        $this->assertSame([500, 500, 203], array_map(static fn (array $c): int => count($c['events']), $this->calls));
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
        file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => str_repeat('s', 40), 'via' => 'flow']));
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
        $client = new Radiance\Flow\Client('https://flow.test', 'tok', function (string $url, string $body) use (&$keys): array {
            foreach (json_decode($body, true)['events'] as $e) {
                $keys[$e['key']][] = (int) $e['offset'];
            }

            return [200, '{"taken":1}'];
        });
        try {
            ob_start();
            $code = rpos_forward_main(['live-forward.php', '--once', '--seconds', '20'], $client);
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
            rpos_forward_main(['live-forward.php', '--once'], $client);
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

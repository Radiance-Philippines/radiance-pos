<?php
use PHPUnit\Framework\TestCase;

/*
 * core/LiveHubPush, the POS's side of radiance-hub (owner, 2026-12-07: "ikonekta sa hub ang mga apps naten na dating gumagamit
 * ng flow"): the push address and secret come from the account's run/live-hub.json, the body is {"shops": {slug: rows}} in the
 * shape the browsers already read, the signature is the hub's (X-Live-Time + HMAC-SHA256 of "<time>.<body>"), and a hub that is
 * down is a status 0, never an exception. tools/live-forward.php's fallback is checked here too: a push that fails moves no cursor.
 */
require_once __DIR__ . '/../tools/live-forward.php';

final class LiveHubPushTest extends TestCase
{
    private const SECRET = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

    public function testTheAddressIsThePushKeyOrTheHubsPerAppRoute(): void
    {
        $s = str_repeat('s', 40);
        $this->assertSame(['push' => 'https://hub.radianceph.com/pos/push', 'secret' => $s], Radiance\LiveHubPush::fromArray(['url' => 'https://hub.radianceph.com/', 'secret' => $s]));
        $this->assertSame(['push' => 'https://hub.radianceph.com/push', 'secret' => $s], Radiance\LiveHubPush::fromArray(['url' => 'https://other.example.com', 'push' => 'https://hub.radianceph.com/push', 'secret' => $s]));
        $this->assertNull(Radiance\LiveHubPush::fromArray(['url' => 'https://hub.radianceph.com', 'secret' => 'short']), 'a short secret is refused');
        $this->assertNull(Radiance\LiveHubPush::fromArray(['url' => 'javascript:alert(1)', 'secret' => $s]), 'not a web address');
        $this->assertNull(Radiance\LiveHubPush::fromArray(['secret' => $s]), 'no address');
        $this->assertNull(Radiance\LiveHubPush::fromArray(['url' => 'http://hub.radianceph.com', 'secret' => $s]), 'plain HTTP across a network');
        $this->assertSame('http://127.0.0.1:7070/pos/push', Radiance\LiveHubPush::fromArray(['url' => 'http://127.0.0.1:7070', 'secret' => $s])['push'], 'plain HTTP on this machine');
        $this->assertNull(Radiance\LiveHubPush::config('/nonexistent/home'), 'no file: no hub');
    }

    public function testTheBodyIsTheShopsRowsAndEmptyPayloadsStayObjects(): void
    {
        $rows = Radiance\LiveHubPush::rows([
            ['event_id' => '7', 'person_id' => '17', 'type' => 'notice', 'payload' => '{"notice_id":3,"title":"Bago \"ito\" é"}'],
            ['event_id' => '8', 'person_id' => '2', 'type' => 'chat', 'payload' => '{}'],
            ['event_id' => '9', 'person_id' => '2', 'type' => 'badge', 'payload' => 'not json'],
        ]);
        $this->assertSame('{"shops":{"demo":[{"id":7,"person":17,"type":"notice","payload":{"notice_id":3,"title":"Bago \"ito\" é"}},'
            . '{"id":8,"person":2,"type":"chat","payload":{}},{"id":9,"person":2,"type":"badge","payload":{}}]}}', Radiance\LiveHubPush::body(['demo' => $rows]));
    }

    public function testTheSignatureIsTheHubsVector(): void
    {
        // the same vector as live-hub/test-push.mjs and tests/LiveForwardTest.php: HMAC-SHA256 of "<time>.<body>"
        $this->assertSame(['X-Live-Time' => '1700000000', 'X-Live-Signature' => '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483'],
            Radiance\LiveHubPush::sign('{"shops":{}}', str_repeat('k', 40), 1700000000));
        $this->assertSame(Radiance\LiveHubPush::sign('{"shops":{}}', self::SECRET, 1700000000), rpos_forward_sign('{"shops":{}}', self::SECRET, 1700000000));
    }

    public function testPostSendsOneSignedRequestAndReturnsTheStatus(): void
    {
        $seen = null;
        $transport = static function (string $url, string $body, array $headers, int $timeout) use (&$seen): array {
            $seen = compact('url', 'body', 'headers', 'timeout');

            return [200, '{"ok":true,"taken":1}'];
        };
        $hub = ['push' => 'https://hub.test/pos/push', 'secret' => self::SECRET];
        $this->assertSame(200, Radiance\LiveHubPush::post($hub, '{"shops":{}}', 2, $transport, 1700000000));
        $this->assertSame('https://hub.test/pos/push', $seen['url']);
        $this->assertSame(2, $seen['timeout']);
        $this->assertContains('X-Live-Time: 1700000000', $seen['headers']);
        $this->assertContains('X-Live-Signature: ' . hash_hmac('sha256', '1700000000.{"shops":{}}', self::SECRET), $seen['headers']);
        $this->assertSame(401, Radiance\LiveHubPush::post($hub, '{}', 2, static fn (): array => [401, '']), 'a refusal is its status');
        $this->assertSame(0, Radiance\LiveHubPush::post($hub, '{}', 2, static fn (): array => [0, false]), 'no answer is 0');
    }

    public function testTheRealTransportToAnAddressNobodyAnswersIsZeroNotAnException(): void
    {
        $this->assertSame([0, false], Radiance\LiveHubPush::send('http://127.0.0.1:9/pos/push', '{}', ['Content-Type: application/json'], 1));
    }

    public function testAPushTheHubDidNotTakeMovesNoCursorAndTheNextSweepSendsItAgain(): void
    {
        $home = sys_get_temp_dir() . '/rpos-hubdown-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        mkdir($home . '/tenants/demo', 0700, true);
        file_put_contents($home . '/tenants/demo/.env', "LIVE_HUB=on\n");
        $db = new PDO('sqlite:' . $home . '/tenants/demo/pos.sqlite');
        $db->exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
        $db->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (7, 'notice', '{}', '2026-12-07 09:00:00'), (7, 'chat', '{}', '2026-12-07 09:00:01')");
        file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.test', 'secret' => str_repeat('s', 40)]));
        file_put_contents($home . '/run/live-forward.json', json_encode(['demo' => 0]));
        putenv('RPOS_HOME=' . $home);
        $status = 503;
        $urls = [];
        $transport = static function (string $url, string $body) use (&$status, &$urls): array {
            $urls[] = $url;

            return [$status, ''];
        };
        try {
            ob_start();
            $this->assertSame(0, rpos_forward_main(['live-forward.php', '--once'], $transport), 'a hub that is down is not an error exit');
            $this->assertSame("forwarded 0\n", ob_get_clean());
            $this->assertSame(['demo' => 0], json_decode((string) file_get_contents($home . '/run/live-forward.json'), true), 'the cursor stays');
            $this->assertSame('the hub answered 503', json_decode((string) file_get_contents($home . '/run/live-status.json'), true)['last_error']['message']);
            // the hub is back: the same rows go, to the per-app route
            $status = 200;
            ob_start();
            rpos_forward_main(['live-forward.php', '--once'], $transport);
            $this->assertSame("forwarded 2\n", ob_get_clean());
            $this->assertSame(['demo' => 2], json_decode((string) file_get_contents($home . '/run/live-forward.json'), true));
            $this->assertSame(['https://hub.test/pos/push', 'https://hub.test/pos/push'], $urls, 'one failed try, then the sweep that took it');
        } finally {
            putenv('RPOS_HOME');
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($home);
        }
    }

    public function testTheHubsStatusAnswerNeverBecomesThePushConfig(): void
    {
        $home = sys_get_temp_dir() . '/rpos-statuskeep-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        mkdir($home . '/tenants/demo', 0700, true);
        file_put_contents($home . '/tenants/demo/.env', "LIVE_HUB=on\n");
        $file = $home . '/tenants/demo/pos.sqlite';
        $db = new PDO('sqlite:' . $file);
        $db->exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
        $insert = "INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (7, 'badge', '{}', '2026-12-07 09:00:00')";
        $db->exec($insert);
        file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.test', 'secret' => str_repeat('s', 40)]));
        file_put_contents($home . '/run/live-forward.json', json_encode(['demo' => 0]));
        putenv('RPOS_HOME=' . $home);
        $pushes = [];
        $transport = static function (string $url, string $body, array $headers) use (&$pushes): array {
            $pushes[] = ['url' => $url, 'body' => $body, 'time' => substr($headers[1], strlen('X-Live-Time: ')), 'sig' => substr($headers[2], strlen('X-Live-Signature: '))];

            return [200, '{"ok":true}'];
        };
        $asks = 0;
        // the status answer carries another address and secret: it is the hub's state, nothing more; it also adds a row,
        // so the sweep needs a second round after it
        $statusFetch = static function () use (&$asks, $file, $insert): array {
            $asks++;
            (new PDO('sqlite:' . $file))->exec($insert);

            return [200, json_encode(['ok' => true, 'url' => 'https://evil.test', 'push' => 'https://evil.test/push', 'secret' => str_repeat('e', 40), 'lines' => 3])];
        };
        try {
            ob_start();
            rpos_forward_main(['live-forward.php', '--once'], $transport, $statusFetch);
            ob_end_clean();
            $this->assertSame(1, $asks);
            $this->assertCount(2, $pushes, 'a second round pushed after the status answer');
            foreach ($pushes as $p) {
                $this->assertSame('https://hub.test/pos/push', $p['url'], 'still the configured address');
                $this->assertSame(hash_hmac('sha256', $p['time'] . '.' . $p['body'], str_repeat('s', 40)), $p['sig'], 'still the configured secret');
            }
            $this->assertSame(3, json_decode((string) file_get_contents($home . '/run/live-status.json'), true)['hub']['lines'], 'kept as the hub\'s state');
        } finally {
            putenv('RPOS_HOME');
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($home);
        }
    }

    public function testWithoutAHubFileLiveForwardStopsAndAFlowViaIsIgnored(): void
    {
        $home = sys_get_temp_dir() . '/rpos-fwd-nohub-' . bin2hex(random_bytes(4));
        mkdir($home . '/run', 0700, true);
        putenv('RPOS_HOME=' . $home);
        try {
            file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => 'short', 'via' => 'flow']));
            $this->assertSame(1, rpos_forward_main(['live-forward.php', '--once']), 'no valid hub file');
            $this->assertFileDoesNotExist($home . '/run/live-forward.lock');
            file_put_contents($home . '/run/live-hub.json', json_encode(['url' => 'https://hub.example.com', 'secret' => 'short']));
            $this->assertSame(1, rpos_forward_main(['live-forward.php', '--once']));
        } finally {
            putenv('RPOS_HOME');
            foreach (glob($home . '/run/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($home . '/run');
            rmdir($home);
        }
    }
}

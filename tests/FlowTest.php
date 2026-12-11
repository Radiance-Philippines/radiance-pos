<?php
use PHPUnit\Framework\TestCase;
use Radiance\Flow\Client;
use Radiance\Flow\Config;
use Radiance\Flow\Context;
use Radiance\Flow\FlowException;
use Radiance\Flow\Handlers;
use Radiance\Flow\Leases;
use Radiance\Flow\Run;

/*
 * core/Flow (#362): the Connect JSON client (a fake transport), the account's flow.json, the lease list, the allow-list
 * and the signed /_flow/run handler in radiance-flow docs/PROTOCOL.md §2 order: method, address, time, signature,
 * lease once, decode, 404 / 422 / 409, then the NDJSON lines and the late answer.
 */
final class FlowTest extends TestCase
{
    private const SECRET = 'runner-secret-0123456789abcdef';
    private const NOW = 1763240400;

    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-flow-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->home . '/run/locks/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->home . '/run/*') ?: [] as $f) {
            is_dir($f) ? rmdir($f) : unlink($f);
        }
        rmdir($this->home . '/run');
        rmdir($this->home);
    }

    private function config(array $extra = []): Config
    {
        return Config::fromArray($extra + ['url' => 'https://live.example.com:8443/', 'token' => 'tok', 'runner_secret' => self::SECRET, 'allow_ips' => ['203.0.113.7', '2001:db8::/32', '10.1.0.0/16']], $this->home);
    }

    /** @return array<string, array<string, mixed>> */
    private function handlers(?callable $run = null): array
    {
        return [
            'test.echo' => ['params' => ['msg' => ['pattern' => '^[a-z ]{0,20}$', 'required' => false]], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => $run ?? static function (Context $c): array {
                    $c->log('hello');
                    $c->checkpoint("cp\x00");
                    $c->output('echo', $c->params()['msg'] ?? '');
                    $c->output('n', 3);

                    return ['ok' => true];
                }],
            'test.shop' => ['params' => ['shop' => ['pattern' => Handlers::SHOP, 'required' => true]], 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => ['ok' => false, 'error' => 'bad ' . $c->shop(), 'no_retry' => true]],
        ];
    }

    private function runner(?Client $client = null, ?array $handlers = null, ?array &$logged = null): Run
    {
        $log = static function (string $what, string $detail) use (&$logged): void {
            $logged[] = $what . ' ' . $detail;
        };

        return new Run($this->config(), $this->home, $handlers ?? $this->handlers(), static fn (): int => self::NOW, $client, $log);
    }

    /** @return array{0: string, 1: array<string, string>} a signed call: body, headers */
    private function call(string $name, array $params = [], string $lease = 'lease1', array $over = []): array
    {
        $body = json_encode(['job' => ['id' => 'J1', 'spec' => ['name' => $name, 'payload' => base64_encode('{"a":1}'), 'params' => (object) $params], 'checkpoint' => base64_encode('old')], 'fence' => '42', 'lease' => $lease, 'attempt' => 1, 'deadline' => (string) ((self::NOW + 60) * 1000)]);
        $time = (string) ($over['time'] ?? self::NOW);

        return [$body, ['x-flow-time' => $time, 'x-flow-signature' => $over['sig'] ?? Run::sign(self::SECRET, $time, $body)]];
    }

    public function testTheSignatureIsTheDocumentedHmac(): void
    {
        $body = '{"x":1}';
        $expect = 'sha256=' . hash_hmac('sha256', "POST\n/_flow/run\n1763240400\n" . hash('sha256', $body), 'k');
        $this->assertSame($expect, Run::sign('k', '1763240400', $body));
    }

    public function testAGoodCallIsPreparedWithItsContext(): void
    {
        [$body, $h] = $this->call('test.echo', ['msg' => 'hi']);
        $p = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $p['status']);
        $this->assertSame(['msg' => 'hi'], $p['params']);
        $this->assertSame('{"a":1}', $p['payload']);
        $this->assertSame('old', $p['checkpoint']);
        $this->assertSame(self::NOW + 60, $p['deadline']);
        $this->assertFileExists($this->home . '/run/locks/flow-test.echo.lock');
        foreach ($p['locks'] as $l) {
            flock($l, LOCK_UN);
        }
    }

    public function testOnlyPostFromAStoreAddress(): void
    {
        [$body, $h] = $this->call('test.echo');
        $this->assertSame(405, $this->runner()->prepare('GET', '203.0.113.7', $h, $body)['status']);
        $this->assertSame(403, $this->runner()->prepare('POST', '198.51.100.9', $h, $body)['status']);
        $this->assertSame(403, $this->runner()->prepare('POST', '', $h, $body)['status']);
        // ranges, v4 and v6
        foreach (['10.1.200.3', '2001:db8:1::5'] as $ip) {
            $this->assertTrue($this->config()->allows($ip), $ip);
        }
        foreach (['10.2.0.1', '2001:db9::1', 'not an ip'] as $ip) {
            $this->assertFalse($this->config()->allows($ip), $ip);
        }
        // an empty list allows nobody
        $this->assertFalse(Config::fromArray(['url' => 'https://x.example', 'token' => 't', 'runner_secret' => self::SECRET], '')->allows('203.0.113.7'));
        // Aikido: a malformed range turns Flow off, never into everyone (it was read as /0)
        foreach (['10.0.0.0/', '10.0.0.0/x', '10.0.0.0/-1', '10.0.0.0/33', '2001:db8::/129', '10.0.0.0/ 8', 'not-an-ip', '10.0.0.0/8/8'] as $bad) {
            $this->assertNull(Config::fromArray(['url' => 'https://x.example', 'token' => 't', 'runner_secret' => self::SECRET, 'allow_ips' => [$bad]], ''), $bad);
        }
        $this->assertTrue(Config::fromArray(['url' => 'https://x.example', 'token' => 't', 'runner_secret' => self::SECRET, 'allow_ips' => ['0.0.0.0/0']], '')->allows('198.51.100.9'), 'an open range written on purpose stays one');
    }

    public function testASkewOver120SecondsOrATamperedCallIsRefused(): void
    {
        [$body, $h] = $this->call('test.echo', [], 'a', ['time' => self::NOW - 121]);
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'too old');
        [$body, $h] = $this->call('test.echo', [], 'b', ['time' => self::NOW + 121]);
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'too new');
        [$body, $h] = $this->call('test.echo', [], 'c', ['time' => self::NOW - 120]);
        $this->assertSame(200, ($p = $this->runner()->prepare('POST', '203.0.113.7', $h, $body))['status'], '120 s is still fine');
        flock($p['locks'][0], LOCK_UN);
        // the body changed after signing
        [$body, $h] = $this->call('test.echo', ['msg' => 'a'], 'd');
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', $h, str_replace('"a"', '"b"', $body))['status'], 'tampered body');
        // the time changed after signing, a wrong secret, no signature
        [$body, $h] = $this->call('test.echo', [], 'e');
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', ['x-flow-time' => (string) (self::NOW + 1)] + $h, $body)['status'], 'tampered time');
        [$body, $h] = $this->call('test.echo', [], 'f', ['sig' => Run::sign('other-secret-0123456789', (string) self::NOW, '')]);
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status']);
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', ['x-flow-time' => (string) self::NOW], $body)['status']);
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', [], $body)['status'], 'no time');
    }

    public function testALeaseIsUsedOnce(): void
    {
        [$body, $h] = $this->call('test.echo', [], 'same');
        $p = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $p['status']);
        flock($p['locks'][0], LOCK_UN);
        $again = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(403, $again['status']);
        $this->assertSame('lease used before', $again['error']);
    }

    public function testALeaseIsKeptUntilItsRequestCanNoLongerBeSent(): void
    {
        $file = $this->home . '/run/flow-leases.json';
        $now = 1_800_000_000;
        $this->assertTrue(Leases::use($file, 'l0', $now, 300));
        // a flood of new leases never pushes an old one out while its request is still good
        for ($i = 1; $i <= 600; $i++) {
            $this->assertTrue(Leases::use($file, 'l' . $i, $now + 1, 300));
        }
        $this->assertFalse(Leases::use($file, 'l0', $now + 2, 300), 'still remembered after 600 more');
        $this->assertFalse(Leases::use($file, 'l600', $now + 299, 300));
        // past the window it is forgotten, and the file holds only what is still good
        $this->assertTrue(Leases::use($file, 'l0', $now + 301, 300), 'its request has long expired');
        $this->assertCount(1, json_decode((string) file_get_contents($file), true));
    }

    public function testANumericLeaseIsRememberedToo(): void
    {
        // PHP turns a numeric lease into an int key; the book must not read it as the old list and forget it
        $file = $this->home . '/run/flow-leases.json';
        $now = 1_800_000_000;
        $this->assertTrue(Leases::use($file, '12345', $now, 300));
        $this->assertTrue(Leases::use($file, '0', $now, 300));
        $this->assertFalse(Leases::use($file, '12345', $now + 1, 300));
        $this->assertFalse(Leases::use($file, '0', $now + 1, 300));
    }

    public function testAnUnknownNameIs404AndABadParameter422(): void
    {
        [$body, $h] = $this->call('rm.everything', [], 'u1');
        $this->assertSame(404, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status']);
        [$body, $h] = $this->call('test.shop', ['shop' => '../etc'], 'u2');
        $this->assertSame(422, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'a path is not a shop');
        [$body, $h] = $this->call('test.shop', ['shop' => "demo\n"], 'u3');
        $this->assertSame(422, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'a trailing newline');
        [$body, $h] = $this->call('test.shop', [], 'u4');
        $this->assertSame(422, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'missing');
        [$body, $h] = $this->call('test.echo', ['other' => 'x'], 'u5');
        $this->assertSame(422, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'undeclared');
        [$body, $h] = $this->call('test.echo', ['msg' => 'UPPER'], 'u6');
        $this->assertSame(422, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'fails its pattern');
        [$body, $h] = $this->call('test.shop', ['shop' => 'demo'], 'u7');
        $p = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $p['status']);
        $this->assertFileExists($this->home . '/run/locks/flow-test.shop-demo.lock', 'a shop job has a lock per shop');
        flock($p['locks'][0], LOCK_UN);
    }

    public function testAHeldLockIs409AndAnotherShopIsFree(): void
    {
        [$body, $h] = $this->call('test.shop', ['shop' => 'demo'], 'k1');
        $first = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $first['status']);
        [$body, $h] = $this->call('test.shop', ['shop' => 'demo'], 'k2');
        $this->assertSame(409, $this->runner()->prepare('POST', '203.0.113.7', $h, $body)['status'], 'the same shop is busy');
        [$body, $h] = $this->call('test.shop', ['shop' => 'other'], 'k3');
        $other = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $other['status'], 'another shop is not');
        flock($other['locks'][0], LOCK_UN);
        // the run finishing frees it
        $this->runner()->execute($first, static function (string $l): void {
        }, static fn (): bool => false);
        [$body, $h] = $this->call('test.shop', ['shop' => 'demo'], 'k4');
        $again = $this->runner()->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $again['status']);
        flock($again['locks'][0], LOCK_UN);
    }

    public function testAnotherLocksFileHoldsTheJobToo(): void
    {
        $h = $this->handlers();
        $h['test.echo']['locks'] = ['cron.lock'];
        $fh = fopen($this->home . '/run/cron.lock', 'c');
        flock($fh, LOCK_EX | LOCK_NB);
        [$body, $hd] = $this->call('test.echo', [], 'x1');
        $this->assertSame(409, $this->runner(null, $h)->prepare('POST', '203.0.113.7', $hd, $body)['status']);
        flock($fh, LOCK_UN);
        [$body, $hd] = $this->call('test.echo', [], 'x2');
        $p = $this->runner(null, $h)->prepare('POST', '203.0.113.7', $hd, $body);
        $this->assertSame(200, $p['status']);
        foreach ($p['locks'] as $l) {
            flock($l, LOCK_UN);
        }
    }

    public function testNotAnAssignmentIs400(): void
    {
        $body = '{"nothing":true}';
        $time = (string) self::NOW;
        $this->assertSame(400, $this->runner()->prepare('POST', '203.0.113.7', ['x-flow-time' => $time, 'x-flow-signature' => Run::sign(self::SECRET, $time, $body)], $body)['status']);
    }

    public function testTheLinesAreNdjsonAndTheLastIsTheResult(): void
    {
        [$body, $h] = $this->call('test.echo', ['msg' => 'hi there'], 'n1');
        $run = $this->runner();
        $p = $run->prepare('POST', '203.0.113.7', $h, $body);
        $lines = [];
        $result = $run->execute($p, static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }, static fn (): bool => false);
        foreach ($lines as $l) {
            $this->assertStringEndsWith("\n", $l);
            $this->assertSame(1, substr_count($l, "\n"));
        }
        $decoded = array_map(static fn (string $l): array => json_decode($l, true), $lines);
        $this->assertSame(['type' => 'log', 'data' => 'hello'], $decoded[0]);
        $this->assertSame('checkpoint', $decoded[1]['type']);
        $this->assertSame("cp\x00", base64_decode($decoded[1]['data']));
        $this->assertSame(['type' => 'output', 'outputs' => ['echo' => 'hi there']], $decoded[2]);
        $this->assertSame(['type' => 'output', 'outputs' => ['n' => '3']], $decoded[3]);
        $last = end($decoded);
        $this->assertSame(['type' => 'result', 'ok' => true, 'outputs' => ['echo' => 'hi there', 'n' => '3'], 'error' => null], $last);
        $this->assertSame($last['ok'], $result['ok']);
    }

    public function testAFailingOrThrowingHandlerIsAFailedResult(): void
    {
        [$body, $h] = $this->call('test.shop', ['shop' => 'demo'], 'f1');
        $run = $this->runner();
        $lines = [];
        $run->execute($run->prepare('POST', '203.0.113.7', $h, $body), static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }, static fn (): bool => false);
        $this->assertSame(['type' => 'result', 'ok' => false, 'outputs' => [], 'error' => 'bad demo', 'no_retry' => true], json_decode(end($lines), true));

        [$body, $h] = $this->call('test.echo', [], 'f2');
        $run = $this->runner(null, $this->handlers(static function (Context $c): array {
            throw new RuntimeException('boom');
        }));
        $lines = [];
        $run->execute($run->prepare('POST', '203.0.113.7', $h, $body), static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }, static fn (): bool => false);
        $r = json_decode(end($lines), true);
        $this->assertFalse($r['ok']);
        $this->assertSame('handler failed: boom', $r['error']);
    }

    public function testADroppedLineSendsTheLateAnswerAndAFencedOneIsDropped(): void
    {
        $sent = [];
        $client = new Client('https://flow.test', 'tok', static function (string $url, string $body, array $headers) use (&$sent): array {
            $sent[] = [$url, json_decode($body, true)];

            return [200, '{"jobId":"J1","accepted":false,"reason":"fenced"}'];
        });
        $logged = [];
        [$body, $h] = $this->call('test.echo', ['msg' => 'late'], 'late1');
        $run = $this->runner($client, null, $logged);
        $run->execute($run->prepare('POST', '203.0.113.7', $h, $body), static function (string $l): void {
        }, static fn (): bool => true);
        $this->assertCount(1, $sent);
        $this->assertSame('https://flow.test/radiance.flow.v1.Work/Complete', $sent[0][0]);
        $this->assertSame(['jobId' => 'J1', 'lease' => 'late1', 'ok' => true, 'outputs' => ['echo' => 'late', 'n' => '3']], $sent[0][1]);
        $this->assertStringContainsString('dropped (fenced)', $logged[0]);

        // the line stayed: nothing is sent
        $sent = [];
        [$body, $h] = $this->call('test.echo', [], 'late2');
        $run->execute($run->prepare('POST', '203.0.113.7', $h, $body), static function (string $l): void {
        }, static fn (): bool => false);
        $this->assertSame([], $sent);
    }

    public function testTheClientEncodesConnectJson(): void
    {
        $seen = [];
        $client = new Client('https://live.example.com:8443', 'secret-token', static function (string $url, string $body, array $headers, int $timeout) use (&$seen): array {
            $seen = [$url, json_decode($body, true), $headers, $timeout, $body];

            return [200, '{"taken": 1, "offsets": ["1234"]}'];
        });
        $r = $client->publishBatch([['topic' => 'pos.live', 'key' => 'demo', 'offset' => 1234, 'type' => 'notice', 'audience' => '17', 'payload' => '{"notice_id":1}']]);
        $this->assertSame(['taken' => 1, 'offsets' => ['1234']], $r);
        $this->assertSame('https://live.example.com:8443/radiance.flow.v1.Events/PublishBatch', $seen[0]);
        $this->assertSame(['events' => [['topic' => 'pos.live', 'key' => 'demo', 'offset' => '1234', 'type' => 'notice', 'audience' => '17', 'payload' => base64_encode('{"notice_id":1}')]]], $seen[1]);
        $this->assertContains('Authorization: Bearer secret-token', $seen[2]);
        $this->assertContains('Content-Type: application/json', $seen[2]);
        $this->assertSame(5, $seen[3]);

        $client->dispatch(['name' => 'posv3.shops', 'queue' => 'posv3', 'payload' => '{"x":1}', 'tags' => ['shop:demo'], 'params' => ['shop' => 'demo']], 'shops-1');
        $this->assertSame('https://live.example.com:8443/radiance.flow.v1.Jobs/Dispatch', $seen[0]);
        $this->assertSame(['spec' => ['name' => 'posv3.shops', 'queue' => 'posv3', 'payload' => base64_encode('{"x":1}'), 'tags' => ['shop:demo'], 'params' => ['shop' => 'demo']], 'requestId' => 'shops-1'], $seen[1]);
        $client->dispatch(['name' => 'a', 'queue' => 'b']);
        $this->assertArrayNotHasKey('requestId', $seen[1]);

        $client->complete('J1', 'L', false, [], 'nope', true);
        $this->assertSame('https://live.example.com:8443/radiance.flow.v1.Work/Complete', $seen[0]);
        $this->assertSame(['jobId' => 'J1', 'lease' => 'L', 'ok' => false, 'outputs' => [], 'error' => 'nope', 'noRetry' => true], $seen[1]);
        $this->assertStringContainsString('"outputs":{}', $seen[4], 'an empty map is {} not []');
    }

    public function testConnectErrorsCarryTheirCode(): void
    {
        $client = new Client('https://x.example', 't', static fn (): array => [401, '{"code":"unauthenticated","message":"bad token"}']);
        try {
            $client->complete('J', 'L', true);
            $this->fail('expected an exception');
        } catch (FlowException $e) {
            $this->assertSame('unauthenticated', $e->connectCode);
            $this->assertSame(401, $e->httpStatus);
            $this->assertStringContainsString('bad token', $e->getMessage());
        }
        $client = new Client('https://x.example', 't', static fn (): array => [0, false]);
        try {
            $client->complete('J', 'L', true);
            $this->fail('expected an exception');
        } catch (FlowException $e) {
            $this->assertSame('transport', $e->connectCode);
        }
        $client = new Client('https://x.example', 't', static fn (): array => [503, 'gateway']);
        try {
            $client->complete('J', 'L', true);
            $this->fail('expected an exception');
        } catch (FlowException $e) {
            $this->assertSame('http_503', $e->connectCode);
        }
    }

    public function testNoFlowFileMeansFlowIsOff(): void
    {
        $this->assertNull(Config::load($this->home));
        file_put_contents($this->home . '/run/flow.json', json_encode(['url' => 'https://live.example.com:8443', 'token' => 't', 'runner_secret' => 'short']));
        $this->assertNull(Config::load($this->home), 'a short secret');
        file_put_contents($this->home . '/run/flow.json', json_encode(['url' => 'javascript:x', 'token' => 't', 'runner_secret' => self::SECRET]));
        $this->assertNull(Config::load($this->home), 'not a web address');
        file_put_contents($this->home . '/run/flow.json', json_encode(['url' => 'http://live.example.com:8443', 'token' => 't', 'runner_secret' => self::SECRET]));
        $this->assertNull(Config::load($this->home), 'the token over plain HTTP across a network');
        file_put_contents($this->home . '/run/flow.json', json_encode(['url' => 'https://live.example.com:8443/', 'token' => 't', 'runner_secret' => self::SECRET, 'allow_ips' => ['1.2.3.4'], 'handlers' => ['posv3.shops' => ['enabled' => false]]]));
        $c = Config::load($this->home);
        $this->assertSame('https://live.example.com:8443', $c->url);
        $this->assertTrue($c->allows('1.2.3.4'));
        $this->assertArrayNotHasKey('posv3.shops', Handlers::all($this->home, $c), 'an override can take a handler out');
        $this->assertArrayHasKey('posv3.snapshot', Handlers::all($this->home, $c));
    }

    public function testTheAllowListHasTheDocumentedNamesAndTypedParams(): void
    {
        $all = Handlers::all('/home/x/radiance-pos');
        $names = ['posv3.live.forward', 'posv3.live.sweep', 'posv3.shop.create', 'posv3.admin.shop-list', 'posv3.admin.shop-access-emails', 'posv3.shop.apply-settings', 'posv3.admin.backup-list', 'posv3.backup.snapshot', 'posv3.cleanup.live-history', 'posv3.reports.rollup', 'posv3.demo.reset', 'posv3.shop.list', 'posv3.iam-send', 'posv3.config.apply', 'posv3.iam.retire', 'flow.selftest', 'flow.probe', 'flow.probe-report'];
        $old = ['posv3.live-forward', 'posv3.live-sweep', 'posv3.new-shop', 'posv3.shops', 'posv3.shop-views', 'posv3.admin-tools', 'posv3.snapshot', 'posv3.live-prune', 'posv3.rollup', 'posv3.demo-seed', 'posv3.shop-list', 'posv3.compare'];
        $this->assertEqualsCanonicalizing(array_merge($names, $old), array_keys($all));
        foreach ($names as $name) {
            $this->assertNotSame('', trim((string) ($all[$name]['role'] ?? '')), $name . ' says what it does');
            $this->assertArrayNotHasKey('deprecated', $all[$name], $name);
        }
        foreach ($old as $name) {
            $this->assertArrayHasKey('deprecated', $all[$name], $name);
            $this->assertNotSame('', $all[$name]['role'], $name);
        }
        foreach (['posv3.backup.snapshot', 'posv3.cleanup.live-history', 'posv3.reports.rollup'] as $name) {
            $this->assertTrue($all[$name]['per_shop'], $name);
            $this->assertTrue($all[$name]['heavy'], $name);
            $this->assertSame(Handlers::SHOP, $all[$name]['params']['shop']['pattern']);
        }
        $this->assertFalse($all['posv3.live.forward']['per_shop']);
        $this->assertSame(['admin-tools.lock'], $all['posv3.admin-tools']['locks']);
        $this->assertSame(['admin-tools.lock'], $all['posv3.shop.apply-settings']['locks']);
        $this->assertSame(['admin-tools.lock'], $all['posv3.admin.backup-list']['locks']);
        foreach (['posv3.shop.apply-settings', 'posv3.admin.shop-access-emails'] as $name) {
            $this->assertFalse($all[$name]['params']['shop']['required'], $name);
            $this->assertSame(Handlers::SHOP, $all[$name]['params']['shop']['pattern'], $name);
        }
        foreach (['demo', 'a_b-9'] as $ok) {
            $this->assertSame(1, preg_match('/' . Handlers::SHOP . '/D', $ok));
        }
        foreach (['', 'Demo', 'a b', '../x', str_repeat('a', 65)] as $bad) {
            $this->assertSame(0, preg_match('/' . Handlers::SHOP . '/D', $bad), $bad);
        }
    }

    public function testShopListOutputsEveryTenantWithADatabaseSorted(): void
    {
        foreach (['zeta', 'alpha', 'no-db', 'Bad Name'] as $slug) {
            @mkdir($this->home . '/tenants/' . $slug, 0777, true);
        }
        touch($this->home . '/tenants/zeta/pos.sqlite');
        touch($this->home . '/tenants/alpha/pos.sqlite');
        touch($this->home . '/tenants/Bad Name/pos.sqlite');
        $ctx = new Context([], '', '', self::NOW + 60, static function (array $l): void {
        });
        $all = Handlers::all($this->home);
        $this->assertFalse($all['posv3.shop.list']['per_shop']);
        $r = $all['posv3.shop.list']['run']($ctx);
        $this->assertTrue($r['ok']);
        $this->assertSame(['shops' => '["alpha","zeta"]', 'count' => '2'], $ctx->outputs());
        foreach (['zeta', 'alpha', 'Bad Name'] as $slug) {
            unlink($this->home . '/tenants/' . $slug . '/pos.sqlite');
        }
        foreach (['zeta', 'alpha', 'no-db', 'Bad Name'] as $slug) {
            rmdir($this->home . '/tenants/' . $slug);
        }
        rmdir($this->home . '/tenants');
    }

    public function testSelftestLogsCheckpointsAndEchoes(): void
    {
        $lines = [];
        $ctx = new Context(['msg' => 'ping'], '', 'before', self::NOW + 60, static function (array $l) use (&$lines): void {
            $lines[] = $l;
        });
        $r = Handlers::all($this->home)['flow.selftest']['run']($ctx);
        $this->assertTrue($r['ok']);
        $this->assertSame(['echo' => 'ping'], $ctx->outputs());
        $this->assertSame(['log', 'checkpoint', 'log', 'output', 'log'], array_column($lines, 'type'));
    }

    public function testTheTrailingSlashPathIsSignedForAndNoOtherPath(): void
    {
        $body = json_encode(['job' => ['id' => 'J1', 'spec' => ['name' => 'test.echo', 'params' => (object) []]], 'lease' => 'slash-lease', 'deadline' => (self::NOW + 60) * 1000]);
        $time = (string) self::NOW;
        $slash = ['x-flow-time' => $time, 'x-flow-signature' => Run::sign($this->config()->runner_secret, $time, $body, '/_flow/run/')];
        $this->assertSame(200, $this->runner()->prepare('POST', '203.0.113.7', $slash, $body, '/_flow/run/')['status']);
        // a signature for one path never passes on the other
        $this->assertSame(401, $this->runner()->prepare('POST', '203.0.113.7', $slash, $body, '/_flow/run')['status']);
        $this->assertSame(404, $this->runner()->prepare('POST', '203.0.113.7', $slash, $body, '/elsewhere')['status']);
    }

    public function testTheProbeTicksRecordsAndReports(): void
    {
        $lines = [];
        $ctx = new Context(['tag' => 'p1', 'seconds' => '3', 'every' => '1'], '', '', time() + 60, static function (array $l) use (&$lines): void {
            $lines[] = $l;
        });
        $slept = [];
        $r = Handlers::probe($ctx, $this->home, static function (int $s) use (&$slept): void {
            $slept[] = $s;
        });
        $this->assertTrue($r['ok']);
        $this->assertSame([1, 1, 1], array_slice($slept, 0, 3));
        $this->assertContains('heartbeat', array_column($lines, 'type'));
        $rec = json_decode((string) file_get_contents($this->home . '/run/flow-probe/p1.json'), true);
        $this->assertTrue($rec['done']);
        $this->assertGreaterThanOrEqual(3, $rec['ticks']);
        $report = new Context(['tag' => 'p1'], '', '', time() + 60, static function (array $l): void {
        });
        $this->assertTrue(Handlers::probeReport($report, $this->home, null)['ok']);
        $out = $report->outputs();
        $this->assertSame('1', $out['probe_done']);
        $this->assertSame(PHP_VERSION, $out['php_version']);
        $this->assertArrayHasKey('proc_open', $out);
        $this->assertSame('1', $out['cli_php_runs']);
        unlink($this->home . '/run/flow-probe/p1.json');
        rmdir($this->home . '/run/flow-probe');
    }

    public function testAScriptHandlerRunsItsArgvAndPassesTheExitCodeThrough(): void
    {
        $ctxLines = [];
        $ctx = new Context([], '', '', time() + 60, static function (array $l) use (&$ctxLines): void {
            $ctxLines[] = $l;
        });
        $script = $this->home . '/s.php';
        file_put_contents($script, '<?php echo "out line\n"; fwrite(STDERR, "err line\n"); echo getenv("RPOS_HOME"), "\n"; exit(3);');
        $r = Handlers::commands($ctx, [['argv' => [PHP_BINARY, $script, "a b; rm -rf /"], 'env' => ['RPOS_HOME' => '/h']]]);
        unlink($script);
        $this->assertSame(['ok' => false, 'error' => 'exit code 3'], $r);
        $text = array_column($ctxLines, 'data');
        $this->assertContains('out line', $text);
        $this->assertContains('stderr: err line', $text);
        $this->assertContains('/h', $text);
        $this->assertSame('3', $ctx->outputs()['exit']);
        // a missing script never starts
        $r = Handlers::commands($ctx, [['argv' => [PHP_BINARY, $this->home . '/nope.php']]]);
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['no_retry']);
    }

    public function testASnapshotOfAShopThatIsNotThereFailsForGood(): void
    {
        $ctx = new Context(['shop' => 'ghost'], '', '', time() + 60, static function (array $l): void {
        }, 'ghost');
        $r = Handlers::all($this->home)['posv3.backup.snapshot']['run']($ctx);
        $this->assertSame(['ok' => false, 'error' => 'no such shop: ghost', 'no_retry' => true], $r);
        $r = Handlers::all($this->home)['posv3.snapshot']['run']($ctx);
        $this->assertSame(['ok' => false, 'error' => 'no such shop: ghost', 'no_retry' => true], $r, 'the old name runs the same');
        foreach (['posv3.shop.apply-settings', 'posv3.admin.shop-access-emails'] as $name) {
            $this->assertSame(['ok' => false, 'error' => 'no such shop: ghost', 'no_retry' => true], Handlers::all($this->home)[$name]['run']($ctx), $name);
        }
    }

    public function testTheOldNamesAreAliasesOfTheNewEntries(): void
    {
        $all = Handlers::all($this->home);
        foreach (Handlers::ALIASES as $old => $new) {
            $this->assertSame($all[$new]['params'], $all[$old]['params'], $old);
            $this->assertSame($new, $all[$old]['canonical'], $old);
            $this->assertStringContainsString($new, $all[$old]['deprecated'], $old);
            $this->assertSame($all[$new]['role'], $all[$old]['role'], $old);
        }
        $this->assertSame('posv3.iam-send', Handlers::ALIASES['posv3.compare'], 'the IAM sender is renamed in #405; the old name stays');
        // flow.json switches a job off by either name; the new one takes its old name with it
        $c = $this->config(['handlers' => ['posv3.reports.rollup' => ['enabled' => false], 'posv3.shop-list' => ['enabled' => false]]]);
        $some = Handlers::all($this->home, $c);
        $this->assertArrayNotHasKey('posv3.reports.rollup', $some);
        $this->assertArrayNotHasKey('posv3.rollup', $some);
        $this->assertArrayNotHasKey('posv3.shop-list', $some);
        $this->assertArrayHasKey('posv3.shop.list', $some);
    }

    /** @return array<string, mixed> prepare()'s answer for a signed call of $name */
    private function prepared(Run $run, string $name, array $params = []): array
    {
        $raw = json_encode(['lease' => 'L' . bin2hex(random_bytes(4)), 'deadline' => (self::NOW + 60) * 1000, 'job' => ['id' => 'j', 'spec' => ['name' => $name, 'params' => (object) $params]]]);
        $time = (string) self::NOW;

        return $run->prepare('POST', '203.0.113.7', ['x-flow-time' => $time, 'x-flow-signature' => Run::sign(self::SECRET, $time, $raw)], (string) $raw);
    }

    public function testAnOldAndANewNameShareOneLock(): void
    {
        $run = new Run($this->config(), $this->home, Handlers::all($this->home), static fn (): int => self::NOW);
        $first = $this->prepared($run, 'posv3.backup.snapshot', ['shop' => 'demo']);
        $this->assertSame(200, $first['status']);
        $this->assertSame(409, $this->prepared($run, 'posv3.snapshot', ['shop' => 'demo'])['status'], 'the old name is busy while the new one runs');
        $this->assertSame(200, $this->prepared($run, 'posv3.snapshot', ['shop' => 'other'])['status'], 'another shop is free');
        foreach ($first['locks'] as $h) {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    public function testTheSplitHandlersRunTheirOwnScriptUnderTheCronsLock(): void
    {
        $home = $this->home;
        @mkdir($home . '/core/canary/tools', 0777, true);
        foreach (['shop-config', 'backups'] as $tool) {
            file_put_contents($home . '/core/canary/tools/' . $tool . '.php', '<?php file_put_contents(' . var_export($home . '/ran-' . $tool, true) . ', implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND);');
        }
        $config = $this->config(['php' => PHP_BINARY]);
        $all = Handlers::all($home, $config);
        $ctx = static fn (array $params = [], string $shop = ''): Context => new Context($params, '', '', time() + 60, static function (array $l): void {
        }, $shop);
        $this->assertTrue($all['posv3.shop.apply-settings']['run']($ctx())['ok']);
        $this->assertSame("--all --stale 3600\n", file_get_contents($home . '/ran-shop-config'));
        $this->assertFileDoesNotExist($home . '/ran-backups', 'apply-settings runs only the settings script');
        $this->assertTrue($all['posv3.admin.backup-list']['run']($ctx())['ok']);
        $this->assertSame("--all --stale 3600\n", file_get_contents($home . '/ran-backups'));
        $this->assertSame("--all --stale 3600\n", file_get_contents($home . '/ran-shop-config'), 'and backup-list does not run it again');
        // the old name runs both, as today
        $this->assertTrue($all['posv3.admin-tools']['run']($ctx())['ok']);
        $this->assertSame("--all --stale 3600\n--all --stale 3600\n", file_get_contents($home . '/ran-shop-config'));
        $this->assertSame("--all --stale 3600\n--all --stale 3600\n", file_get_contents($home . '/ran-backups'));
        // one shop: its own argv
        @mkdir($home . '/tenants/demo', 0777, true);
        touch($home . '/tenants/demo/pos.sqlite');
        $this->assertTrue($all['posv3.shop.apply-settings']['run']($ctx(['shop' => 'demo'], 'demo'))['ok']);
        $this->assertStringEndsWith("--shop demo --index\n", (string) file_get_contents($home . '/ran-shop-config'));
        // all three take admin-tools.lock: while the cron's lock is held a call is busy
        $run = new Run($config, $home, $all, static fn (): int => self::NOW);
        $lock = fopen($home . '/run/admin-tools.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        foreach (['posv3.shop.apply-settings', 'posv3.admin.backup-list', 'posv3.admin-tools'] as $name) {
            $this->assertSame(409, $this->prepared($run, $name)['status'], $name);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        foreach (glob($home . '/ran-*') ?: [] as $f) {
            unlink($f);
        }
        foreach (['/core/canary/tools/shop-config.php', '/core/canary/tools/backups.php', '/tenants/demo/pos.sqlite'] as $f) {
            unlink($home . $f);
        }
        foreach (['/core/canary/tools', '/core/canary', '/core', '/tenants/demo', '/tenants'] as $d) {
            rmdir($home . $d);
        }
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Flow\Client;
use Radiance\Flow\Config;
use Radiance\Flow\Context;
use Radiance\Flow\Detached;
use Radiance\Flow\Handlers;
use Radiance\Flow\Run;

/*
 * Detached Flow jobs (#405): the tool is started in its own session and never stopped at the deadline; exactly one side
 * (the request or the wrapper) reports it, decided by the <job>.reported claim; the late Work/Complete carries the lease and
 * the app token; a fenced answer is dropped; no real app token refuses the job at its start.
 */
final class FlowDetachedTest extends TestCase
{
    private const TOKEN = 'app-token-0123456789abcdef';
    private const SECRET = 'runner-secret-0123456789abcdef';

    private string $home;
    /** @var resource|null */
    private $stub = null;
    private int $port = 0;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-flowd-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run', 0700, true);
        mkdir($this->home . '/tools', 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->stub !== null) {
            proc_terminate($this->stub);
            proc_close($this->stub);
        }
        $this->rm($this->home);
    }

    private function rm(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->rm($path . '/' . $f);
                }
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    private function config(string $token = self::TOKEN, string $url = 'https://live.example.com:8443'): Config
    {
        return Config::fromArray(['url' => $url, 'token' => $token, 'runner_secret' => self::SECRET, 'allow_ips' => ['203.0.113.7'], 'php' => PHP_BINARY], $this->home);
    }

    /** run/flow.json for the stub: where the wrapper reads the url and the app token when it reports */
    private function flowJson(string $token = self::TOKEN): void
    {
        file_put_contents($this->home . '/run/flow.json', json_encode(['url' => 'http://127.0.0.1:' . $this->port, 'token' => $token, 'runner_secret' => self::SECRET, 'allow_ips' => ['203.0.113.7']]));
    }

    /** @param list<array<string, mixed>> $lines */
    private function ctx(array &$lines, int $deadline, string $job = 'J1', string $lease = 'L1'): Context
    {
        return new Context([], '', '', $deadline, static function (array $l) use (&$lines): void {
            $lines[] = $l;
        }, '', $job, $lease);
    }

    /** @return array{argv: list<string>, cwd: string, env: array<string, string>} */
    private function tool(string $body): array
    {
        $file = $this->home . '/tool.php';
        file_put_contents($file, "<?php\n" . $body);

        return ['argv' => [PHP_BINARY, $file], 'cwd' => $this->home, 'env' => []];
    }

    private function wrapper(): string
    {
        return dirname(__DIR__) . '/tools/flow-detached.php';
    }

    private function waitFor(callable $cond, float $seconds = 20.0): bool
    {
        $end = microtime(true) + $seconds;
        while (microtime(true) < $end) {
            if ($cond()) {
                return true;
            }
            usleep(100000);
        }

        return false;
    }

    /** A local stand-in for Radiance Flow: it records each call's path, headers and body in a file and answers as asked */
    private function startStub(string $answer): void
    {
        $router = $this->home . '/stub.php';
        $rec = $this->home . '/stub.log';
        file_put_contents($router, '<?php
$h = [];
foreach ($_SERVER as $k => $v) { if (str_starts_with($k, "HTTP_") || $k === "CONTENT_TYPE") { $h[$k] = $v; } }
file_put_contents(' . var_export($rec, true) . ', json_encode(["path" => $_SERVER["REQUEST_URI"], "method" => $_SERVER["REQUEST_METHOD"], "headers" => $h, "body" => file_get_contents("php://input")]) . "\n", FILE_APPEND);
header("Content-Type: application/json");
echo ' . var_export($answer, true) . ';');
        for ($try = 0; $try < 20; $try++) {
            $this->port = random_int(20000, 60000);
            $this->stub = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $ok = $this->waitFor(function (): bool {
                $s = @fsockopen('127.0.0.1', $this->port, $e, $m, 0.2);
                if ($s) {
                    fclose($s);

                    return true;
                }

                return false;
            }, 3.0);
            if ($ok && proc_get_status($this->stub)['running']) {
                return;
            }
        }
        $this->fail('no stub server');
    }

    /** @return list<array<string, mixed>> */
    private function stubCalls(): array
    {
        $f = $this->home . '/stub.log';

        return is_file($f) ? array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($f))))) : [];
    }

    private function sessionOf(int $pid): int
    {
        $stat = (string) @file_get_contents('/proc/' . $pid . '/stat');
        $after = substr($stat, (int) strrpos($stat, ')') + 2);

        return (int) explode(' ', $after)[3];
    }

    public function testADetachedJobEndsTheStreamWithoutAResultAndTheToolKeepsRunning(): void
    {
        $this->startStub('{"accepted":true}');
        $this->flowJson();
        $dir = $this->home . '/run/flow-detached';
        $tool = $this->tool('file_put_contents(' . var_export($this->home . '/tool.pid', true) . ', getmypid());
echo "first line\n"; fwrite(STDERR, "err line\n"); sleep(6); echo "second line\n"; exit(0);');
        $lines = [];
        $config = $this->config(self::TOKEN, 'http://127.0.0.1:' . $this->port);
        $r = Detached::run($this->ctx($lines, time() + Detached::MARGIN + 2), $this->home, $config, $tool, PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => true, 'detached' => true], $r);
        $text = array_column($lines, 'data');
        $this->assertContains('first line', $text);
        $this->assertContains('err line', $text);
        $this->assertContains('continuing detached, will report when done', $text);
        $this->assertNotContains('second line', $text);
        $this->assertFileDoesNotExist($dir . '/J1.exit', 'the tool is still running');
        $this->assertFileDoesNotExist($dir . '/J1.reported', 'the request did not claim');
        $this->assertFileDoesNotExist($dir . '/J1.spec', 'the wrapper took its orders file away');
        $pid = (int) file_get_contents($this->home . '/tool.pid');
        $this->assertGreaterThan(0, $pid);
        $this->assertTrue(file_exists('/proc/' . $pid), 'the tool was not killed');
        if (is_dir('/proc/self')) {
            $this->assertNotSame($this->sessionOf(getmypid()), $this->sessionOf($pid), 'the tool is in its own session');
        }
        // the wrapper reports when the tool is done
        $this->assertTrue($this->waitFor(fn (): bool => count($this->stubCalls()) > 0), 'the late Work/Complete arrived');
        $calls = $this->stubCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('/radiance.flow.v1.Work/Complete', $calls[0]['path']);
        $this->assertSame('POST', $calls[0]['method']);
        $this->assertSame('{"jobId":"J1","lease":"L1","ok":true,"outputs":{"exit":"0","summary":"second line"}}', $calls[0]['body']);
        $this->assertSame('Bearer ' . self::TOKEN, $calls[0]['headers']['HTTP_AUTHORIZATION']);
        $this->assertSame('application/json', $calls[0]['headers']['CONTENT_TYPE'] ?? $calls[0]['headers']['HTTP_CONTENT_TYPE'] ?? '');
        $this->assertTrue($this->waitFor(fn (): bool => str_contains((string) @file_get_contents($dir . '/J1.log'), 'late complete accepted')));
        $this->assertStringContainsString('second line', (string) file_get_contents($dir . '/J1.log'));
        $this->assertSame('0', trim((string) file_get_contents($dir . '/J1.exit')));
    }

    public function testAToolThatEndsDuringTheRequestIsReportedByTheRequestAlone(): void
    {
        $this->startStub('{"accepted":true}');
        $this->flowJson();
        $dir = $this->home . '/run/flow-detached';
        $lines = [];
        $config = $this->config(self::TOKEN, 'http://127.0.0.1:' . $this->port);
        $r = Detached::run($this->ctx($lines, time() + 60), $this->home, $config, $this->tool('echo "quick\n"; exit(3);'), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => false, 'error' => 'exit code 3'], $r);
        $this->assertContains('quick', array_column($lines, 'data'));
        $outputs = array_values(array_filter($lines, static fn (array $l): bool => $l['type'] === 'output'));
        $this->assertSame(['exit' => '3'], $outputs[0]['outputs']);
        $this->assertFileExists($dir . '/J1.reported');
        // the wrapper lost the claim: nothing is sent late
        sleep(2);
        $this->assertSame([], $this->stubCalls());
        $this->assertStringNotContainsString('late complete', (string) file_get_contents($dir . '/J1.log'));
    }

    public function testTheSpecFileNeverHoldsTheAppToken(): void
    {
        $this->startStub('{"accepted":true}');
        $this->flowJson();
        $dir = $this->home . '/run/flow-detached';
        $tool = $this->tool('exit(0);');
        $lines = [];
        // a wrapper that only copies the orders file stands in for the real one (the real one deletes it as it starts)
        $spy = $this->home . '/spy.php';
        file_put_contents($spy, '<?php copy($argv[1], ' . var_export($this->home . '/spec.copy', true) . ');');
        Detached::run($this->ctx($lines, time() + Detached::MARGIN + 2), $this->home, $this->config(self::TOKEN, 'http://127.0.0.1:' . $this->port), $tool, PHP_BINARY, $spy);
        $this->assertTrue($this->waitFor(fn (): bool => is_file($this->home . '/spec.copy'), 5.0), 'the orders file was handed over');
        $spec = (string) file_get_contents($this->home . '/spec.copy');
        $this->assertStringNotContainsString(self::TOKEN, $spec);
        $this->assertArrayNotHasKey('token', json_decode($spec, true));
        $this->assertSame(['job_id' => 'J1', 'lease' => 'L1'], array_intersect_key(json_decode($spec, true), ['job_id' => 1, 'lease' => 1]));
    }

    public function testTheClaimFileLetsExactlyOneReporterWin(): void
    {
        $dir = $this->home . '/run';
        $this->assertTrue(Detached::claim($dir, 'a'));
        $this->assertFalse(Detached::claim($dir, 'a'));
        $this->assertTrue(Detached::claim($dir, 'b'));
    }

    /**
     * Runs the wrapper in-process for a tool, with a fake Flow
     * @param list<array{0: int, 1: string|false}> $answers
     * @param list<float>|null $sleeps
     * @return array{0: string, 1: list<array{string, string, list<string>}>} the folder, the calls the fake Flow got
     */
    private function wrapperWith(string $toolBody, array $answers, ?array &$sleeps = null): array
    {
        $dir = $this->home . '/run/flow-detached';
        @mkdir($dir, 0700, true);
        $tool = $this->tool($toolBody);
        $specFile = $dir . '/J9.spec';
        file_put_contents($specFile, json_encode(['job_id' => 'J9', 'lease' => 'L9', 'url' => 'https://x.example', 'home' => $this->home, 'dir' => $dir,
            'argv' => $tool['argv'], 'cwd' => $tool['cwd'], 'env' => [], 'backoff' => [2, 5, 10], 'grace' => 0]));
        $seen = [];
        $client = new Client('https://flow.example:8443', self::TOKEN, static function (string $url, string $body, array $headers) use (&$seen, &$answers): array {
            $seen[] = [$url, $body, $headers];

            return array_shift($answers) ?? [0, false];
        });
        $sleeps = [];
        $code = Detached::wrap($specFile, $client, static function (float $s) use (&$sleeps): void {
            if ($s >= 1) {
                $sleeps[] = $s;
            }
        });
        $this->assertContains($code, [0, 1]);

        return [$dir, $seen];
    }

    public function testTheLateCompleteBodyAndAuthHeader(): void
    {
        [$dir, $seen] = $this->wrapperWith('echo "done\n";', [[200, '{"accepted":true}']]);
        $this->assertCount(1, $seen);
        $this->assertSame('https://flow.example:8443/radiance.flow.v1.Work/Complete', $seen[0][0]);
        $this->assertSame('{"jobId":"J9","lease":"L9","ok":true,"outputs":{"exit":"0","summary":"done"}}', $seen[0][1]);
        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $seen[0][2]);
        $this->assertSame('0', file_get_contents($dir . '/J9.exit'));
        $this->assertFileExists($dir . '/J9.reported');
        $this->assertFileDoesNotExist($dir . '/J9.spec');
        $this->assertFileDoesNotExist($dir . '/J9.exit.tmp');
    }

    public function testAFailingToolCompletesNotOkWithItsCode(): void
    {
        [, $seen] = $this->wrapperWith('exit(1);', [[200, '{"accepted":true}']]);
        $this->assertSame('{"jobId":"J9","lease":"L9","ok":false,"outputs":{"exit":"1"},"error":"a shop needs a person to look (exit 1)","noRetry":true}', $seen[0][1]);
    }

    public function testAFencedReplyIsLoggedAndDropped(): void
    {
        [$dir, $seen] = $this->wrapperWith('echo "x\n";', [[200, '{"accepted":false,"reason":"fenced"}'], [200, '{"accepted":true}']]);
        $this->assertCount(1, $seen, 'not sent again');
        $this->assertStringContainsString('late complete dropped (fenced)', (string) file_get_contents($dir . '/J9.log'));
    }

    public function testANetworkFailureIsRetriedAFewTimesThenGivenUp(): void
    {
        [$dir, $seen] = $this->wrapperWith('echo "x\n";', [], $sleeps);
        $this->assertCount(4, $seen);
        $this->assertSame([2.0, 5.0, 10.0], $sleeps);
        $this->assertStringContainsString('late complete given up', (string) file_get_contents($dir . '/J9.log'));
        // a refusal that will not change is not retried
        $this->rm($this->home . '/run/flow-detached');
        [, $seen] = $this->wrapperWith('echo "x\n";', [[401, '{"code":"unauthenticated","message":"bad token"}']]);
        $this->assertCount(1, $seen);
    }

    public function testAClaimTakenWhileTheToolRunsMeansTheWrapperSendsNothing(): void
    {
        $dir = $this->home . '/run/flow-detached';
        [, $seen] = $this->wrapperWith('touch(' . var_export($dir . '/J9.reported', true) . '); echo "x\n";', [[200, '{"accepted":true}']]);
        $this->assertSame([], $seen);
        $this->assertSame('0', file_get_contents($dir . '/J9.exit'), 'the exit code is still written');
    }

    public function testARequestThatGaveUpBeforeTheWrapperStartedLeavesTheToolUnstarted(): void
    {
        $dir = $this->home . '/run/flow-detached';
        @mkdir($dir, 0700, true);
        touch($dir . '/J9.reported');
        $mark = $this->home . '/ran';
        $tool = $this->tool('touch(' . var_export($mark, true) . ');');
        $specFile = $dir . '/J9.spec';
        file_put_contents($specFile, json_encode(['job_id' => 'J9', 'lease' => 'L', 'url' => 'https://x.example', 'home' => $this->home, 'dir' => $dir, 'argv' => $tool['argv']]));
        $this->assertSame(3, Detached::wrap($specFile));
        $this->assertFileDoesNotExist($mark);
    }

    /** a started job's files, as the first request and the wrapper leave them */
    private function jobFiles(string $id, array $files): string
    {
        $dir = $this->home . '/run/flow-detached';
        @mkdir($dir, 0700, true);
        foreach ($files as $ext => $body) {
            file_put_contents($dir . '/' . $id . '.' . $ext, $body);
        }

        return $dir;
    }

    /** @param list<array<string, mixed>> $lines @return array<string, string> */
    private function outputsOf(array $lines): array
    {
        $outputs = [];
        foreach ($lines as $l) {
            if ($l['type'] === 'output') {
                $outputs += $l['outputs'];
            }
        }

        return $outputs;
    }

    public function testAReDeliveredJobThatEndedIsAdoptedWithItsExitAndOutputs(): void
    {
        $dir = $this->jobFiles('J1', ['log' => "step\niam-send: 2 shop(s): 5 sent, 1 deleted, 0 left\n", 'exit' => '0']);
        $lines = [];
        $r = Detached::run($this->ctx($lines, time() + 60, 'J1', 'NEW'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => true], $r);
        $this->assertFileExists($dir . '/J1.reported', 'the claim is ours, the wrapper sends nothing');
        $this->assertSame(['exit' => '0', 'summary' => 'iam-send: 2 shop(s): 5 sent, 1 deleted, 0 left'], $this->outputsOf($lines));
    }

    public function testAReDeliveredJobWhoseWrapperAlreadyReportedStillAnswersTheNewAttempt(): void
    {
        $this->jobFiles('J1', ['log' => "x\n", 'exit' => '1', 'reported' => '']);
        $lines = [];
        $r = Detached::run($this->ctx($lines, time() + 60, 'J1', 'NEW'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => false, 'error' => 'a shop needs a person to look (exit 1)', 'no_retry' => true], $r);
    }

    public function testReportedWithNoExitIsStillRefused(): void
    {
        $this->jobFiles('J1', ['reported' => '']);
        $lines = [];
        $r = Detached::run($this->ctx($lines, time() + 60, 'J1', 'NEW'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => false, 'error' => 'this job was started before', 'no_retry' => true], $r);
    }

    public function testAReDeliveredJobStillRunningIsFollowedAndItsLateCompleteUsesTheNewLease(): void
    {
        $dir = $this->jobFiles('J1', ['log' => "working\n", 'closed' => '']);
        $lines = [];
        $clock = time();
        $r = Detached::run($this->ctx($lines, $clock + 7, 'J1', 'NEW'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper(),
            static function () use (&$clock): int {
                return $clock;
            }, static function (float $s) use (&$clock): void {
                $clock += 1;
            });
        $this->assertSame(['ok' => true, 'detached' => true], $r);
        $this->assertSame('NEW', file_get_contents($dir . '/J1.lease'));
        $this->assertSame(0600, fileperms($dir . '/J1.lease') & 0777);
        $this->assertFileDoesNotExist($dir . '/J1.lease.tmp');
        $this->assertContains('working', array_column($lines, 'data'), 'it streamed the log from its start');
        $this->assertFileExists($dir . '/J1.closed', 'closed again: the wrapper may claim at once');
        // the wrapper (its spec carries the first lease) ends the tool and reports with the newest one
        $tool = $this->tool('echo "iam-send: 1 shop(s): 2 sent, 0 deleted, 0 left\n";');
        $spec = $dir . '/J1.spec';
        file_put_contents($spec, json_encode(['job_id' => 'J1', 'lease' => 'OLD', 'url' => 'https://x.example', 'home' => $this->home, 'dir' => $dir,
            'argv' => $tool['argv'], 'cwd' => $tool['cwd'], 'env' => [], 'backoff' => [], 'grace' => 0]));
        $seen = [];
        $client = new Client('https://flow.example:8443', self::TOKEN, static function (string $url, string $body) use (&$seen): array {
            $seen[] = $body;

            return [200, '{"accepted":true}'];
        });
        $this->assertSame(0, Detached::wrap($spec, $client, static function (float $s): void {
        }));
        $this->assertSame(['{"jobId":"J1","lease":"NEW","ok":true,"outputs":{"exit":"0","summary":"iam-send: 1 shop(s): 2 sent, 0 deleted, 0 left"}}'], $seen);
    }

    public function testASummaryIsTheLastNonEmptyToolLineCappedAt200AndTheWrapperNotesAreSkipped(): void
    {
        $long = str_repeat('é', 300);
        $dir = $this->jobFiles('S1', ['log' => "first\n" . $long . "\n\n  \nflow-detached: late complete accepted\n"]);
        $out = Detached::logOutputs($dir . '/S1.log');
        $this->assertSame(mb_substr($long, 0, 200), $out['summary']);
        $this->assertArrayNotHasKey('skipped', $out);
        $this->assertSame([], Detached::logOutputs($dir . '/none.log'));
    }

    public function testSkippedLockIsReportedOnBothPaths(): void
    {
        $line = "iam-send: another run is sending; this one leaves it to that\n";
        [, $seen] = $this->wrapperWith('echo ' . var_export($line, true) . ';', [[200, '{"accepted":true}']]);
        $this->assertSame('{"jobId":"J9","lease":"L9","ok":true,"outputs":{"exit":"0","summary":"iam-send: another run is sending; this one leaves it to that","skipped":"lock"}}', $seen[0][1]);
        $this->jobFiles('K1', ['log' => $line, 'exit' => '0']);
        $lines = [];
        $r = Detached::run($this->ctx($lines, time() + 60, 'K1', 'L'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => true], $r);
        $this->assertSame('lock', $this->outputsOf($lines)['skipped']);
    }

    public function testExitOneIsNoRetryOnTheNormalPath(): void
    {
        $this->startStub('{"accepted":true}');
        $this->flowJson();
        $lines = [];
        $r = Detached::run($this->ctx($lines, time() + 60), $this->home, $this->config(self::TOKEN, 'http://127.0.0.1:' . $this->port), $this->tool('exit(1);'), PHP_BINARY, $this->wrapper());
        $this->assertSame(['ok' => false, 'error' => 'a shop needs a person to look (exit 1)', 'no_retry' => true], $r);
    }

    public function testTheRequestsClaimAtFifteenSecondsLeavesALogLine(): void
    {
        $dir = $this->jobFiles('W1', ['spec' => '{}']);
        $clock = time();
        $lines = [];
        $r = Detached::run($this->ctx($lines, $clock + 600, 'W1', 'L'), $this->home, $this->config(), $this->tool(''), PHP_BINARY, $this->wrapper(),
            static function () use (&$clock): int {
                return $clock;
            }, static function (float $s) use (&$clock): void {
                $clock += 5;
            });
        $this->assertSame(['ok' => false, 'error' => 'the detached wrapper did not start'], $r);
        $this->assertFileExists($dir . '/W1.reported');
        $this->assertStringContainsString('claimed the job at 15 s', (string) file_get_contents($dir . '/W1.log'));
    }

    public function testNoRealAppTokenRefusesTheJobAtItsStart(): void
    {
        $tool = $this->tool('touch(' . var_export($this->home . '/ran', true) . ');');
        foreach ([$this->config('tok'), $this->config('REPLACE-ME-with-the-token'), $this->config('<app token placeholder>'), null] as $config) {
            $lines = [];
            $r = Detached::run($this->ctx($lines, time() + 60), $this->home, $config, $tool, PHP_BINARY, $this->wrapper());
            $this->assertSame(['ok' => false, 'error' => 'detached jobs need the posv3 app token in run/flow.json', 'no_retry' => true], $r);
        }
        $this->assertDirectoryDoesNotExist($this->home . '/run/flow-detached', 'nothing was started');
        $this->assertFalse(Detached::realToken(''));
        $this->assertTrue(Detached::realToken(self::TOKEN));
    }

    public function testTheIamSendHandlerAndItsOldNameAreDetached(): void
    {
        $all = Handlers::all($this->home, $this->config());
        $this->assertSame('posv3.iam-send', Handlers::ALIASES['posv3.compare']);
        $this->assertTrue($all['posv3.iam-send']['detached']);
        $this->assertTrue($all['posv3.compare']['detached']);
        $this->assertSame('posv3.iam-send', $all['posv3.compare']['canonical']);
        $this->assertSame($all['posv3.iam-send']['role'], $all['posv3.compare']['role']);
        $this->assertSame([], $all['posv3.iam-send']['params']);
        foreach ($all as $name => $entry) {
            if ($name !== 'posv3.iam-send' && $name !== 'posv3.compare') {
                $this->assertArrayNotHasKey('detached', $entry, $name);
            }
        }
        // with no real token the handler refuses
        $lines = [];
        $r = Handlers::all($this->home, $this->config('tok'))['posv3.compare']['run']($this->ctx($lines, time() + 60));
        $this->assertSame('detached jobs need the posv3 app token in run/flow.json', $r['error']);
        $this->assertTrue($r['no_retry']);
    }

    public function testTheHandlerStartsTheCanaryIamSenderAndItsLockIsTheCronsOwn(): void
    {
        $home = $this->home;
        mkdir($home . '/core/canary/tools', 0777, true);
        copy($this->wrapper(), $home . '/core/canary/tools/flow-detached.php');
        mkdir($home . '/core/canary/core', 0777);
        file_put_contents($home . '/core/canary/core/autoload.php', '<?php require_once ' . var_export(dirname(__DIR__) . '/core/autoload.php', true) . ';');
        // the stand-in sender takes run/iam-send.lock like the real one: a second run while it holds it leaves at once (exit 0)
        file_put_contents($home . '/core/canary/tools/iam-send.php', '<?php
$fh = fopen(' . var_export($home . '/run/iam-send.lock', true) . ', "c");
if (!flock($fh, LOCK_EX | LOCK_NB)) { echo "another run holds the lock\n"; exit(0); }
echo "sending\n";');
        $this->startStub('{"accepted":true}');
        $this->flowJson();
        $config = Config::fromArray(['url' => 'http://127.0.0.1:' . $this->port, 'token' => self::TOKEN, 'runner_secret' => self::SECRET, 'php' => PHP_BINARY, 'allow_ips' => ['127.0.0.1']], $home);
        $run = new Run($config, $home, Handlers::all($home, $config), static fn (): int => 1763240400);
        $raw = (string) json_encode(['lease' => 'LZ', 'deadline' => (1763240400 + 120) * 1000, 'job' => ['id' => 'JZ', 'spec' => ['name' => 'posv3.compare', 'params' => (object) []]]]);
        $headers = ['x-flow-time' => '1763240400', 'x-flow-signature' => Run::sign(self::SECRET, '1763240400', $raw)];
        $p = $run->prepare('POST', '127.0.0.1', $headers, $raw);
        $this->assertSame(200, $p['status']);
        $this->assertCount(1, $p['locks'], 'the job takes only its own Flow lock; iam-send.php takes run/iam-send.lock itself');
        $this->assertFileExists($home . '/run/locks/flow-posv3.iam-send.lock');
        $this->assertFileDoesNotExist($home . '/run/iam-send.lock');
        // the alias and the new name share the lock
        $raw2 = str_replace('"LZ"', '"LY"', str_replace('posv3.compare', 'posv3.iam-send', $raw));
        $h2 = ['x-flow-time' => '1763240400', 'x-flow-signature' => Run::sign(self::SECRET, '1763240400', $raw2)];
        $this->assertSame(409, $run->prepare('POST', '127.0.0.1', $h2, $raw2)['status']);
        // the whole request: the sender's own lock is held by another run, as against the cron: it leaves, exit 0
        $held = fopen($home . '/run/iam-send.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $written = [];
        $p['deadline'] = time() + 60;
        $r = $run->execute($p, static function (string $l) use (&$written): void {
            $written[] = json_decode($l, true);
        }, static fn (): bool => false);
        $this->assertSame('result', $r['type']);
        $this->assertTrue($r['ok'], 'the same exit 0 the cron sees');
        $this->assertContains('another run holds the lock', array_column($written, 'data'));
        $this->assertSame('result', end($written)['type']);
        flock($held, LOCK_UN);
        fclose($held);
        sleep(2);
        $this->assertSame([], $this->stubCalls(), 'the request reported it: no late Complete');
    }

    public function testADetachedRunEndsTheStreamWithNoResultLine(): void
    {
        $h = ['test.detached' => ['params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [], 'detached' => true,
            'run' => static function (Context $c): array {
                $c->log('going on');

                return ['ok' => true, 'detached' => true];
            }]];
        $run = new Run($this->config(), $this->home, $h, static fn (): int => 1763240400);
        $raw = (string) json_encode(['lease' => 'LD', 'deadline' => (1763240400 + 60) * 1000, 'job' => ['id' => 'JD', 'spec' => ['name' => 'test.detached', 'params' => (object) []]]]);
        $p = $run->prepare('POST', '203.0.113.7', ['x-flow-time' => '1763240400', 'x-flow-signature' => Run::sign(self::SECRET, '1763240400', $raw)], $raw);
        $this->assertSame(200, $p['status']);
        $written = [];
        $run->execute($p, static function (string $l) use (&$written): void {
            $written[] = json_decode($l, true);
        }, static fn (): bool => true);
        $this->assertSame(['log'], array_column($written, 'type'), 'no result, and no late answer from the request even though the line dropped');
        $this->assertSame(['JD', 'LD'], [$p['job_id'], $p['lease']]);
    }

    public function testOldFilesAreCleanedOpportunistically(): void
    {
        $dir = $this->home . '/run/flow-detached';
        mkdir($dir, 0700, true);
        touch($dir . '/old.log', time() - 8 * 86400);
        touch($dir . '/new.log', time() - 6 * 86400);
        $lines = [];
        Detached::run($this->ctx($lines, time() + 60), $this->home, $this->config('tok'), $this->tool(''), PHP_BINARY, $this->wrapper());
        $this->assertFileExists($dir . '/old.log', 'a refused job cleans nothing');
        $this->startStub('{"accepted":true}');
        Detached::run($this->ctx($lines, time() + 60), $this->home, $this->config(self::TOKEN, 'http://127.0.0.1:' . $this->port), $this->tool('exit(0);'), PHP_BINARY, $this->wrapper());
        $this->assertFileDoesNotExist($dir . '/old.log');
        $this->assertFileExists($dir . '/new.log');
    }

    public function testTheProbeReportSaysWhetherSetsidIsThere(): void
    {
        $out = [];
        $c = new Context(['tag' => 'nothing'], '', '', time() + 60, static function (array $l) use (&$out): void {
            if ($l['type'] === 'output') {
                $out += $l['outputs'];
            }
        });
        Handlers::probeReport($c, $this->home, $this->config());
        $this->assertArrayHasKey('setsid', $out);
        $this->assertSame(Detached::setsid() ?? '', $out['setsid']);
        $this->assertContains($out['posix_setsid'], ['0', '1']);
    }

    /** skipped=lock reads iam-send's own line: a rewording there must fail here, not drop the output silently (PM, #417) */
    public function testIamSendStillPrintsTheLockMarker(): void
    {
        $tool = (string) file_get_contents(dirname(__DIR__) . '/tools/iam-send.php');
        $this->assertStringContainsString(Detached::LOCK_MARKER, $tool);
    }

    public function testASafeJobIdOnly(): void
    {
        $this->assertSame('01HZX-ab_c.1', Detached::safeId('01HZX-ab_c.1'));
        foreach (['', '../x', 'a/b', '.hidden', 'a b', str_repeat('a', 129)] as $bad) {
            $this->assertNull(Detached::safeId($bad), $bad);
        }
    }
}

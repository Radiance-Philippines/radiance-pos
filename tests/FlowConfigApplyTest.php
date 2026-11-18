<?php
use PHPUnit\Framework\TestCase;
use Radiance\DeployedConfig;
use Radiance\Flow\Config;
use Radiance\Flow\Context;
use Radiance\Flow\Handlers;
use Radiance\Flow\Run;

/*
 * posv3.config.apply (#411): Flow writes the settings it keeps (the email/SMTP account) into the files core/DeployedConfig
 * reads, run/config/posv3.json and run/config/shops/<slug>.json.
 * - modes 0600 / 0700; DeployedConfig reads back exactly what was given (smtp_port an int);
 * - the file is replaced, never merged; an empty parameter leaves its key out; no key at all is refused;
 * - a bad slug, port, crypto, sender or an unknown parameter is refused and nothing is written;
 * - the secret is in no output, log line, error or error_log line;
 * - a temp file left behind never becomes the config; forget removes the layer's file.
 */
final class FlowConfigApplyTest extends TestCase
{
    private const PASS = 'FAKE-s3cret-pass-do-not-print';
    private const SECRET = 'runner-secret-0123456789abcdef';
    private const NOW = 1763240400;

    private string $home;
    private int $leases = 0;
    /** @var list<string> */
    private array $errorLog = [];
    private string|false $oldErrorLog = '';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-cfgapply-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run', 0700, true);
        DeployedConfig::use($this->home, 'demo', static function (string $line): void {
        });
        $this->oldErrorLog = ini_set('error_log', $this->home . '/php-errors.log');
    }

    protected function tearDown(): void
    {
        if ($this->oldErrorLog !== false) {
            ini_set('error_log', $this->oldErrorLog);
        }
        DeployedConfig::reset();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->home);
    }

    /** @return array<string, string> */
    private function smtp(array $over = []): array
    {
        return $over + [
            'smtp_host' => 'smtp.example.com', 'smtp_port' => '587', 'smtp_crypto' => 'tls', 'smtp_user' => 'mailer@example.com',
            'smtp_pass' => self::PASS, 'smtp_from' => 'shop@example.com', 'smtp_from_name' => 'Demo Shop',
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<string, string>} the result, the lines, the outputs */
    private function apply(array $params): array
    {
        $lines = [];
        $ctx = new Context($params, '', '', time() + 60, static function (array $l) use (&$lines): void {
            $lines[] = $l;
        }, $params['shop'] ?? '');
        $result = Handlers::all($this->home)['posv3.config.apply']['run']($ctx);

        return [$result, $lines, $ctx->outputs()];
    }

    private function read(string $relative): array
    {
        return json_decode((string) file_get_contents($this->home . '/' . $relative), true);
    }

    /** @return list<string> every file below run/config, relative to run/config */
    private function files(): array
    {
        $out = [];
        if (is_dir($this->home . '/run/config')) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home . '/run/config', FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $out[] = substr($f->getPathname(), strlen($this->home . '/run/config/'));
            }
        }
        sort($out);

        return $out;
    }

    public function testItWritesTheEveryShopFileAt0600InA0700Folder(): void
    {
        [$r, , $out] = $this->apply($this->smtp());
        $this->assertSame(['ok' => true], $r);
        $this->assertSame('run/config/posv3.json', $out['written']);
        $this->assertSame('smtp_host,smtp_port,smtp_crypto,smtp_user,smtp_pass,smtp_from,smtp_from_name', $out['keys']);
        $this->assertSame('1', $out['version']);
        $this->assertSame(0600, fileperms($this->home . '/' . $out['written']) & 0777);
        $this->assertSame(0700, fileperms($this->home . '/run/config') & 0777);
        $this->assertSame(['posv3.json'], $this->files(), 'no temp file is left');
    }

    public function testItWritesOneShopsFileAndTheShopsFolderAt0700(): void
    {
        [$r, , $out] = $this->apply(['shop' => 'demo'] + $this->smtp());
        $this->assertTrue($r['ok']);
        $this->assertSame('run/config/shops/demo.json', $out['written']);
        $this->assertSame(0600, fileperms($this->home . '/run/config/shops/demo.json') & 0777);
        $this->assertSame(0700, fileperms($this->home . '/run/config/shops') & 0777);
        $this->assertSame(0700, fileperms($this->home . '/run/config') & 0777);
        $this->assertSame(['shops/demo.json'], $this->files());
    }

    public function testTheReaderReadsBackExactlyWhatWasGiven(): void
    {
        $this->apply($this->smtp());
        $this->apply(['shop' => 'demo'] + ['smtp_host' => 'shop.example.com', 'smtp_port' => '465', 'smtp_crypto' => 'ssl']);
        $this->assertSame(['version' => 1, 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_crypto' => 'tls', 'smtp_user' => 'mailer@example.com', 'smtp_pass' => self::PASS, 'smtp_from' => 'shop@example.com', 'smtp_from_name' => 'Demo Shop'], $this->read('run/config/posv3.json'));
        $this->assertSame(587, $this->read('run/config/posv3.json')['smtp_port'], 'an int, as the reader requires');
        DeployedConfig::forget(true);
        // the demo shop's own file wins key by key over the every-shop file
        $this->assertSame('shop.example.com', DeployedConfig::get('smtp_host'));
        $this->assertSame(465, DeployedConfig::get('smtp_port'));
        $this->assertSame('ssl', DeployedConfig::get('smtp_crypto'));
        $this->assertSame('mailer@example.com', DeployedConfig::get('smtp_user'));
        $this->assertSame('shop@example.com', DeployedConfig::get('smtp_from'));
        $this->assertSame('Demo Shop', DeployedConfig::get('smtp_from_name'));
        $this->assertSame(self::PASS, DeployedConfig::secret('smtp_pass'));
        $this->assertSame(['smtp_host' => 'shop.example.com', 'smtp_port' => '465', 'smtp_crypto' => 'ssl', 'smtp_user' => 'mailer@example.com', 'protocol' => 'smtp'], DeployedConfig::app_config());
    }

    public function testApplyingAgainReplacesTheFileAndDropsAKeyNotGivenThisTime(): void
    {
        $this->apply($this->smtp());
        [$r, , $out] = $this->apply(['smtp_host' => 'other.example.com', 'smtp_port' => '25', 'smtp_from' => '', 'smtp_pass' => '', 'smtp_user' => '', 'smtp_crypto' => '']);
        $this->assertTrue($r['ok']);
        $this->assertSame('smtp_host,smtp_port', $out['keys']);
        $this->assertSame(['version' => 1, 'smtp_host' => 'other.example.com', 'smtp_port' => 25], $this->read('run/config/posv3.json'));
        DeployedConfig::forget(true);
        $this->assertNull(DeployedConfig::secret('smtp_pass'));
        $this->assertNull(DeployedConfig::get('smtp_from'));
    }

    public function testTheReadersOwnRulesRefuseWhatItWouldIgnoreAndNothingIsWritten(): void
    {
        $bad = [
            ['smtp_port' => '0'], ['smtp_port' => '65536'], ['smtp_port' => 'abc'], ['smtp_port' => '-1'], ['smtp_port' => '58 7'],
            ['smtp_crypto' => 'starttls'], ['smtp_crypto' => 'SSL'],
            ['smtp_from' => 'not an email'], ['smtp_from' => 'a@b'],
            ['smtp_host' => ' '], ['smtp_host' => str_repeat('h', 501)], ['smtp_pass' => ' '], ['smtp_pass' => str_repeat('p', 501)],
            ['shop' => 'Demo'], ['shop' => '../etc'], ['shop' => str_repeat('a', 65)], ['shop' => 'a/b'],
            ['smtp_host' => "x\ny"], ['smtp_pass' => "bad\0pass"],
        ];
        foreach ($bad as $over) {
            [$r] = $this->apply($over + $this->smtp());
            $this->assertFalse($r['ok'], json_encode($over));
            $this->assertTrue($r['no_retry'], json_encode($over));
            $this->assertSame([], $this->files(), json_encode($over));
        }
        [$r] = $this->apply(['smtp_pass' => ' ', 'smtp_host' => 'h.example.com']);
        $this->assertSame('smtp_pass is not valid', $r['error']);
        [$r] = $this->apply(['unknown_key' => 'x'] + $this->smtp());
        $this->assertFalse($r['ok']);
        $this->assertSame([], $this->files());
        [$r] = $this->apply(['forget' => '2'] + $this->smtp());
        $this->assertFalse($r['ok'], 'the handler refuses what its pattern would');
    }

    public function testTheReaderAcceptsExactlyWhatTheWriterDoes(): void
    {
        foreach ([['smtp_port', '1', 1], ['smtp_port', '65535', 65535], ['smtp_crypto', 'none', 'none'], ['smtp_from', ' a@b.com ', 'a@b.com'], ['smtp_host', 'h', 'h'], ['nope', 'x', null], ['smtp_port', '0', null], ['smtp_port', '01', 1]] as [$key, $raw, $want]) {
            $this->assertSame($want, DeployedConfig::accept($key, $raw), $key . '=' . $raw);
        }
        $this->assertSame(['smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_from_name'], DeployedConfig::key_names());
    }

    public function testNoKeyAtAllIsRefusedAndNoEmptyFileIsWritten(): void
    {
        foreach ([[], ['shop' => 'demo'], ['smtp_host' => '', 'smtp_pass' => '']] as $params) {
            [$r] = $this->apply($params);
            $this->assertSame(['ok' => false, 'error' => 'no setting given', 'no_retry' => true], $r);
        }
        $this->assertSame([], $this->files());
        $this->assertDirectoryDoesNotExist($this->home . '/run/config');
    }

    public function testTheSecretIsInNoOutputLogErrorOrExceptionOrErrorLog(): void
    {
        $seen = [];
        [$r, $lines, $out] = $this->apply($this->smtp());
        $seen[] = json_encode([$r, $lines, $out]);
        foreach ([['smtp_pass' => self::PASS . "\n"], ['smtp_port' => 'x'], ['smtp_from' => self::PASS], ['smtp_crypto' => self::PASS], ['shop' => self::PASS]] as $over) {
            [$r, $lines, $out] = $this->apply($over + $this->smtp());
            $this->assertFalse($r['ok']);
            $seen[] = json_encode([$r, $lines, $out]);
        }
        // the dir cannot be made: the error names the file, not a value
        foreach ($this->files() as $f) {
            unlink($this->home . '/run/config/' . $f);
        }
        rmdir($this->home . '/run/config');
        file_put_contents($this->home . '/run/config', 'a file in the way');
        [$r, $lines, $out] = $this->apply($this->smtp());
        $this->assertFalse($r['ok']);
        $seen[] = json_encode([$r, $lines, $out]);
        unlink($this->home . '/run/config');
        // through the signed runner: the NDJSON stream, the runner's own log, and a thrown exception
        $runLog = [];
        $stream = [];
        $run = new Run($this->config(), $this->home, Handlers::all($this->home), static fn (): int => self::NOW, null, static function (string $w, string $d) use (&$runLog): void {
            $runLog[] = $w . ' ' . $d;
        });
        foreach ([$this->smtp(), $this->smtp(['smtp_port' => '99999'])] as $params) {
            [$body, $h] = $this->signed('posv3.config.apply', $params);
            $p = $run->prepare('POST', '203.0.113.7', $h, $body);
            $this->assertSame(200, $p['status']);
            $run->execute($p, static function (string $line) use (&$stream): void {
                $stream[] = $line;
            }, static fn (): bool => false);
        }
        [$body, $h] = $this->signed('posv3.config.apply', $this->smtp(['smtp_host' => "a\nb"]));
        $seen[] = json_encode($run->prepare('POST', '203.0.113.7', $h, $body));
        $this->assertNotEmpty($stream);
        $seen[] = implode('', $stream) . implode("\n", $runLog) . (string) @file_get_contents($this->home . '/php-errors.log');
        foreach ($seen as $text) {
            $this->assertStringNotContainsString(self::PASS, $text);
            $this->assertStringNotContainsString(substr(self::PASS, 5, 10), $text);
        }
        $this->assertStringContainsString('smtp_pass', implode('', $stream), 'the key NAME is told');
    }

    public function testALeftoverTempFileNeverBecomesTheConfig(): void
    {
        mkdir($this->home . '/run/config', 0700, true);
        file_put_contents($this->home . '/run/config/.posv3.json.tmp-deadbeef', json_encode(['version' => 1, 'smtp_host' => 'half.example.com']));
        file_put_contents($this->home . '/run/config/posv3.json.tmp', json_encode(['version' => 1, 'smtp_host' => 'half.example.com']));
        DeployedConfig::forget(true);
        $this->assertNull(DeployedConfig::get('smtp_host'), 'only the exact file name is read');
        $this->apply($this->smtp(['smtp_host' => 'real.example.com']));
        DeployedConfig::forget(true);
        $this->assertSame('real.example.com', DeployedConfig::get('smtp_host'));
        $this->assertSame(['.posv3.json.tmp-deadbeef', 'posv3.json', 'posv3.json.tmp'], $this->files(), 'the stale files are left alone, the real one beside them');
        // a failed write leaves the old config in place and no temp file of its own
        $before = (string) file_get_contents($this->home . '/run/config/posv3.json');
        chmod($this->home . '/run/config', 0500);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            [$r] = $this->apply($this->smtp(['smtp_host' => 'new.example.com']));
            $this->assertFalse($r['ok']);
            $this->assertSame('could not write run/config/posv3.json', $r['error']);
            $this->assertSame($before, file_get_contents($this->home . '/run/config/posv3.json'));
        }
        chmod($this->home . '/run/config', 0700);
        $this->assertSame(['.posv3.json.tmp-deadbeef', 'posv3.json', 'posv3.json.tmp'], $this->files());
    }

    public function testItWritesOnlyBelowRunConfig(): void
    {
        $this->apply($this->smtp());
        $this->apply(['shop' => 'demo'] + $this->smtp());
        $all = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $all[] = substr($f->getPathname(), strlen($this->home) + 1);
        }
        sort($all);
        $this->assertSame(['run/config/posv3.json', 'run/config/shops/demo.json'], array_values(array_diff($all, ['php-errors.log'])));
        $this->assertDirectoryDoesNotExist($this->home . '/public');
    }

    public function testForgetRemovesTheLayersFileOnly(): void
    {
        $this->apply($this->smtp());
        $this->apply(['shop' => 'demo'] + $this->smtp());
        [$r, , $out] = $this->apply(['shop' => 'demo', 'forget' => '1']);
        $this->assertTrue($r['ok']);
        $this->assertSame('run/config/shops/demo.json', $out['removed']);
        $this->assertSame(['posv3.json'], $this->files());
        [$r, , $out] = $this->apply(['shop' => 'demo', 'forget' => '1']);
        $this->assertTrue($r['ok'], 'nothing to remove is fine');
        $this->assertSame('', $out['removed']);
        [$r] = $this->apply(['forget' => '1', 'smtp_host' => 'x.example.com']);
        $this->assertSame(['ok' => false, 'error' => 'forget takes no settings', 'no_retry' => true], $r);
        $this->assertSame(['posv3.json'], $this->files());
        [$r, , $out] = $this->apply(['forget' => '1']);
        $this->assertTrue($r['ok']);
        $this->assertSame('run/config/posv3.json', $out['removed']);
        $this->assertSame([], $this->files());
    }

    public function testTheRunnerAllowListDeclaresAndRefusesParams(): void
    {
        $all = Handlers::all($this->home);
        $e = $all['posv3.config.apply'];
        $this->assertSame(['shop', 'forget', 'smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_from_name'], array_keys($e['params']));
        $this->assertTrue($e['per_shop']);
        $this->assertFalse($e['params']['shop']['required']);
        $this->assertSame(Handlers::SHOP, $e['params']['shop']['pattern']);
        $this->assertNotSame('', trim($e['role']));
        $this->assertArrayNotHasKey('deprecated', $e);
        $run = new Run($this->config(), $this->home, $all, static fn (): int => self::NOW);
        foreach ([['nope' => 'x'], ['smtp_port' => "5\n7"], ['shop' => 'Bad Shop'], ['forget' => 'yes']] as $params) {
            [$body, $h] = $this->signed('posv3.config.apply', $params);
            $p = $run->prepare('POST', '203.0.113.7', $h, $body);
            $this->assertSame(422, $p['status'], json_encode($params));
            $this->assertStringNotContainsString("5\n7", $p['error']);
        }
        [$body, $h] = $this->signed('posv3.config.apply', ['shop' => 'demo', 'smtp_port' => '587']);
        $p = $run->prepare('POST', '203.0.113.7', $h, $body);
        $this->assertSame(200, $p['status']);
        $this->assertSame('demo', $p['shop']);
        $this->assertFileExists($this->home . '/run/locks/flow-posv3.config.apply-demo.lock');
        foreach ($p['locks'] as $l) {
            flock($l, LOCK_UN);
        }
    }

    private function config(): Config
    {
        return Config::fromArray(['url' => 'https://live.example.com:8443/', 'token' => 'tok', 'runner_secret' => self::SECRET, 'allow_ips' => ['203.0.113.7']], $this->home);
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function signed(string $name, array $params): array
    {
        $body = json_encode(['job' => ['id' => 'J1', 'spec' => ['name' => $name, 'payload' => '', 'params' => (object) $params], 'checkpoint' => ''], 'fence' => '42', 'lease' => 'lease' . ++$this->leases, 'attempt' => 1, 'deadline' => (string) ((self::NOW + 60) * 1000)]);

        return [$body, ['x-flow-time' => (string) self::NOW, 'x-flow-signature' => Run::sign(self::SECRET, (string) self::NOW, $body)]];
    }
}

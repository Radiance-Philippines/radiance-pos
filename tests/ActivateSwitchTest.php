<?php
use PHPUnit\Framework\TestCase;

/*
 * deploy/activate.sh after the switch (#330): every shop of the line is asked until it answers from the new release
 * (X-Rpos-Release, 3 times in a row) for up to RPOS_SWITCH_WAIT seconds; one still answering from another release is
 * reported, and so are the shops whose index.php is the one before #330; a shop with the wrong status still sends
 * the line back at once. Run on a copy shaped like the host: two releases, the shops' folders, a web server.
 */
require_once __DIR__ . '/../tools/shop-index.php';

final class ActivateSwitchTest extends TestCase
{
    private string $root;
    private string $home;
    private string $site;
    /** @var resource|null */
    private $server = null;
    private int $port = 0;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || trim((string) shell_exec('command -v curl')) === '') {
            $this->markTestSkipped('needs proc_open and curl');
        }
        $this->root = sys_get_temp_dir() . '/rpos-activate-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/radiance-pos';
        $this->site = $this->root . '/domains/posv3.example/public_html';
        mkdir($this->site, 0755, true);
        foreach (['20261112-r1', '20261112-r2'] as $release) {
            $dir = $this->home . '/core/releases/' . $release;
            foreach (['public', 'tools', 'core', 'deploy'] as $sub) {
                mkdir($dir . '/' . $sub, 0755, true);
            }
            // a release's boot.php: it answers from its own folder, unless the shop's claim file says otherwise (a
            // release name: a worker that kept the old one; "500": a shop that does not answer)
            file_put_contents($dir . '/public/boot.php', "<?php\n\$claim = trim((string) @file_get_contents(RPOS_TENANT_DIR . '/claim'));\n"
                . "if (\$claim === '500') { http_response_code(500); exit; }\nheader('X-Rpos-Release: ' . (\$claim !== '' ? \$claim : basename(dirname(__DIR__))));\necho 'ok';\n");
            foreach (['tools/update-notice.php', 'tools/shop-index.php', 'core/ShopMode.php', 'deploy/activate.sh'] as $file) {
                copy(dirname(__DIR__) . '/' . $file, $dir . '/' . $file);
            }
        }
        symlink('releases/20261112-r1', $this->home . '/core/canary');
        file_put_contents($this->root . '/router.php', '<?php $p = explode("/", trim((string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"));'
            . ' $f = ' . var_export($this->site, true) . ' . "/" . preg_replace("/[^a-z0-9_-]/", "", $p[0] ?? "") . "/index.php"; if (!is_file($f)) { http_response_code(404); return true; } require $f; return true;');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $this->root . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1); $i++) {
            usleep(50000);
        }
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    /** A shop on canary: the new index.php, or the one before #330; $claim as its boot.php reads it */
    private function shop(string $slug, bool $new, string $claim = ''): void
    {
        mkdir($this->home . '/tenants/' . $slug, 0700, true);
        file_put_contents($this->home . '/tenants/' . $slug . '/.env', "BASE_URL=https://posv3.example/$slug/\n");
        if ($claim !== '') {
            file_put_contents($this->home . '/tenants/' . $slug . '/claim', $claim);
        }
        mkdir($this->site . '/' . $slug, 0755, true);
        file_put_contents($this->site . '/' . $slug . '/index.php', $new ? rpos_shop_index($slug, $this->home . '/tenants/' . $slug, $this->home . '/core', 'canary')
            : "<?php\ndefine('RPOS_TENANT', '$slug');\ndefine('RPOS_TENANT_DIR', '{$this->home}/tenants/$slug');\nrequire '{$this->home}/core/canary/public/boot.php';\n");
    }

    /** @return array{0: int, 1: string, 2: float} activate.sh's exit code, what it said, how long it took */
    private function activate(string $release, int $wait): array
    {
        $env = ['HOME' => $this->root, 'PHP' => PHP_BINARY, 'RPOS_UPDATE_GRACE' => '0', 'RPOS_CHECK_URL' => 'http://127.0.0.1:' . $this->port, 'RPOS_SWITCH_WAIT' => (string) $wait];
        $cmd = implode(' ', array_map(static fn (string $k, string $v): string => $k . '=' . escapeshellarg($v), array_keys($env), $env))
            . ' bash ' . escapeshellarg($this->home . '/core/releases/' . $release . '/deploy/activate.sh') . ' ' . escapeshellarg($release) . ' canary 2>&1';
        $start = microtime(true);
        exec($cmd, $out, $code);

        return [$code, implode("\n", $out), microtime(true) - $start];
    }

    public function test_it_waits_for_each_shop_to_answer_from_the_new_release_and_reports_the_ones_that_dont(): void
    {
        $this->shop('fresh', true);
        $this->shop('stale', false, '20261112-r1');
        [$code, $said, $took] = $this->activate('20261112-r2', 4);
        $this->assertSame(0, $code, $said);
        $this->assertSame('releases/20261112-r2', readlink($this->home . '/core/canary'), 'the line stays on the new release');
        $this->assertStringContainsString('200 http://127.0.0.1:' . $this->port . '/fresh/login from 20261112-r2', $said);
        $this->assertStringContainsString('200 http://127.0.0.1:' . $this->port . '/stale/login from 20261112-r1', $said);
        $this->assertStringContainsString('not switched after 4 s: 1 of 2 shops still answer from another release: stale (20261112-r1)', $said);
        $this->assertStringContainsString('1 shops still have the index.php before #330', $said);
        $this->assertStringContainsString('tools/shop-index.php --check ' . $this->site . '/stale', $said);
        $this->assertGreaterThanOrEqual(3.0, $took, 'it waited for the stale shop (its deadline counts whole seconds)');
        $this->assertStringContainsString('deployed 20261112-r2 to canary (2 shops)', $said);
    }

    public function test_every_shop_on_the_new_release_ends_the_wait_at_once(): void
    {
        $this->shop('one', true);
        $this->shop('two', true);
        [$code, $said, $took] = $this->activate('20261112-r2', 30);
        $this->assertSame(0, $code, $said);
        $this->assertStringNotContainsString('not switched', $said);
        $this->assertStringNotContainsString('before #330', $said);
        $this->assertLessThan(15.0, $took, 'no waiting');
    }

    public function test_a_shop_that_does_not_answer_still_sends_the_line_back(): void
    {
        $this->shop('fine', true);
        $this->shop('down', true, '500');
        [$code, $said, $took] = $this->activate('20261112-r2', 30);
        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('500 http://127.0.0.1:' . $this->port . '/down/login from -', $said);
        $this->assertStringContainsString('a shop did not answer: core/canary is back on releases/20261112-r1', $said);
        $this->assertSame('releases/20261112-r1', readlink($this->home . '/core/canary'));
        $this->assertLessThan(15.0, $took, 'at once, not after the wait');
    }
}

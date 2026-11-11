<?php
use PHPUnit\Framework\TestCase;

/*
 * A shop's index.php that reads its line's release on every request (#330; owner, 2026-11-12: "Oo, canary muna"):
 * deploy/tenant.sh writes it for a new shop and tools/shop-index.php rewrites an older one. It requires the release the
 * line's link points at, so a switch answers at once (the one before it kept a PHP worker on the old release for up to
 * ~2 minutes), and the line's own path where readlink() is not allowed. The tool says what it would do with --dry-run,
 * keeps a copy, writes the file whole, leaves a file that is not the template alone, does nothing the second time,
 * puts the copy back with --restore, and with --check puts it back at once when the shop does not answer from the
 * line's release. deploy/tenant.sh channel and list read both.
 */
require_once __DIR__ . '/../tools/shop-index.php';

final class ShopIndexTest extends TestCase
{
    private string $root;
    private string $home;
    private string $site;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rpos-shop-index-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/radiance-pos';
        $this->site = $this->root . '/domains/posv3.example/public_html';
        foreach (['20261112-aaaaaaa', '20261112-bbbbbbb'] as $release) {
            $this->release($release, "header('X-Rpos-Release: ' . basename(dirname(__DIR__))); echo RPOS_TENANT, ' ', basename(dirname(__DIR__));");
        }
        symlink('releases/20261112-aaaaaaa', $this->home . '/core/current');
        symlink('releases/20261112-bbbbbbb', $this->home . '/core/canary');
        mkdir($this->site, 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** A release whose public/boot.php runs $php (and the deploy files tenant.sh copies) */
    private function release(string $name, string $php): void
    {
        $dir = $this->home . '/core/releases/' . $name;
        @mkdir($dir . '/public', 0755, true);
        @mkdir($dir . '/deploy', 0755, true);
        file_put_contents($dir . '/public/boot.php', "<?php\n" . $php . "\n");
        copy(dirname(__DIR__) . '/deploy/tenant.htaccess', $dir . '/deploy/tenant.htaccess');
    }

    /** A shop folder with the index.php before #330 on $line */
    private function old_shop(string $slug, string $line): string
    {
        mkdir($this->site . '/' . $slug, 0755, true);
        file_put_contents($this->site . '/' . $slug . '/index.php', "<?php\n// $slug, one shop on radiance-pos (deploy/tenant.sh). Its .env, sessions and logs: RPOS_TENANT_DIR.\n"
            . "define('RPOS_TENANT', '$slug');\ndefine('RPOS_TENANT_DIR', '{$this->home}/tenants/$slug');\nrequire '{$this->home}/core/$line/public/boot.php';\n");
        chmod($this->site . '/' . $slug . '/index.php', 0640);

        return $this->site . '/' . $slug;
    }

    /** @return array{0: int, 1: string} the tool's exit code and what it said */
    private function tool(string ...$args): array
    {
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/tools/shop-index.php', ...$args])) . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** The shop's index.php run as a request would: what its boot.php said */
    private function run_index(string $folder, string $ini = ''): string
    {
        exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -d ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg($folder . '/index.php') . ' 2>&1', $out);

        return implode("\n", $out);
    }

    private function switch_line(string $line, string $release): void
    {
        symlink('releases/' . $release, $this->home . '/core/' . $line . '.next');
        rename($this->home . '/core/' . $line . '.next', $this->home . '/core/' . $line);
    }

    public function test_tenant_sh_writes_the_template_and_it_follows_the_link(): void
    {
        mkdir($this->home . '/tenants/lmt', 0700, true);
        file_put_contents($this->home . '/tenants/lmt/.env', "BASE_URL=https://posv3.example/lmt/\n");
        exec('RPOS_HOME=' . escapeshellarg($this->home) . ' bash ' . escapeshellarg(dirname(__DIR__) . '/deploy/tenant.sh') . ' new ' . escapeshellarg($this->site . '/lmt') . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $php = (string) file_get_contents($this->site . '/lmt/index.php');
        $this->assertSame(rpos_shop_index('lmt', $this->home . '/tenants/lmt', $this->home . '/core', 'current'), $php, 'tenant.sh and the tool write the same text');
        $this->assertSame(['template' => 'new', 'slug' => 'lmt', 'tenant_dir' => $this->home . '/tenants/lmt', 'core' => $this->home . '/core', 'line' => 'current'], rpos_shop_index_read($php));
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->site . '/lmt/index.php'), $lint, $code);
        $this->assertSame(0, $code, implode("\n", $lint));

        // the release the line's link points at, read again on every request; where readlink() is not allowed, the
        // line's own path (as before)
        $this->assertSame('lmt 20261112-aaaaaaa', $this->run_index($this->site . '/lmt'));
        $this->switch_line('current', '20261112-bbbbbbb');
        $this->assertSame('lmt 20261112-bbbbbbb', $this->run_index($this->site . '/lmt'));
        $this->assertSame('lmt 20261112-bbbbbbb', $this->run_index($this->site . '/lmt', 'disable_functions=readlink'));

        // tenant.sh channel moves it to the other line and keeps it the template; list reads it
        exec('RPOS_HOME=' . escapeshellarg($this->home) . ' bash ' . escapeshellarg(dirname(__DIR__) . '/deploy/tenant.sh') . ' channel ' . escapeshellarg($this->site . '/lmt') . ' canary 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame(rpos_shop_index('lmt', $this->home . '/tenants/lmt', $this->home . '/core', 'canary'), file_get_contents($this->site . '/lmt/index.php'));
        $this->old_shop('old', 'current');
        exec('HOME=' . escapeshellarg($this->root) . ' RPOS_HOME=' . escapeshellarg($this->home) . ' bash ' . escapeshellarg(dirname(__DIR__) . '/deploy/tenant.sh') . ' list 2>&1', $listed);
        $this->assertSame([$this->site . '/lmt canary', $this->site . '/old current'], $listed);
    }

    public function test_the_tool_rewrites_with_a_copy_and_a_dry_run_writes_nothing(): void
    {
        $folder = $this->old_shop('demo', 'canary');
        $old = (string) file_get_contents($folder . '/index.php');
        $this->assertSame('demo 20261112-bbbbbbb', $this->run_index($folder));

        [$code, $said] = $this->tool('--dry-run', $folder);
        $this->assertSame(0, $code, $said);
        $this->assertStringContainsString('would rewrite index.php (old template, core/canary -> 20261112-bbbbbbb)', $said);
        $this->assertSame($old, file_get_contents($folder . '/index.php'), 'a dry run writes nothing');
        $this->assertSame([], glob($folder . '/index.php.*'));

        [$code, $said] = $this->tool($folder);
        $this->assertSame(0, $code, $said);
        $copies = glob($folder . '/index.php.*.bak');
        $this->assertCount(1, $copies);
        $this->assertMatchesRegularExpression('/^index\.php\.\d{8}-\d{6}\.bak$/', basename($copies[0]));
        $this->assertSame($old, file_get_contents($copies[0]), 'the copy is the old file');
        $this->assertSame(rpos_shop_index('demo', $this->home . '/tenants/demo', $this->home . '/core', 'canary'), file_get_contents($folder . '/index.php'));
        clearstatcache();
        $this->assertSame(0640, fileperms($folder . '/index.php') & 0777, 'its mode kept');
        $this->assertSame([], glob($folder . '/.*.tmp'), 'written whole');
        $this->assertSame('demo 20261112-bbbbbbb', $this->run_index($folder));
        $this->switch_line('canary', '20261112-aaaaaaa');
        $this->assertSame('demo 20261112-aaaaaaa', $this->run_index($folder), 'now it follows the link itself');

        // the second time: nothing to do, nothing written, no second copy
        [$code, $said] = $this->tool($folder);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('already the new index.php', $said);
        $this->assertCount(1, glob($folder . '/index.php.*.bak'));

        // put back
        [$code, $said] = $this->tool('--restore', $folder);
        $this->assertSame(0, $code, $said);
        $this->assertSame($old, file_get_contents($folder . '/index.php'));
        $this->assertCount(1, glob($folder . '/index.php.*.bak'), 'the copy stays');
    }

    public function test_a_list_of_folders_and_anything_not_the_template_is_left_alone(): void
    {
        $a = $this->old_shop('alpha', 'current');
        $b = $this->old_shop('beta', 'canary');
        $odd = $this->old_shop('odd', 'current');
        file_put_contents($odd . '/index.php', (string) file_get_contents($odd . '/index.php') . "ini_set('memory_limit', '512M');\n");
        $other = $this->old_shop('other', 'current');
        file_put_contents($other . '/index.php', str_replace("'other'", "'alpha'", (string) file_get_contents($other . '/index.php')));
        $nolink = $this->old_shop('nolink', 'current');
        file_put_contents($nolink . '/index.php', str_replace('/core/current/', '/core/../current/', (string) file_get_contents($nolink . '/index.php')));
        $before = array_map(static fn (string $f): string => (string) file_get_contents($f . '/index.php'), [$odd, $other, $nolink]);

        [$code, $said] = $this->tool($a, $b, $odd, $other, $nolink, $this->site . '/none');
        $this->assertSame(1, $code, $said);
        $this->assertSame(rpos_shop_index('alpha', $this->home . '/tenants/alpha', $this->home . '/core', 'current'), file_get_contents($a . '/index.php'));
        $this->assertSame(rpos_shop_index('beta', $this->home . '/tenants/beta', $this->home . '/core', 'canary'), file_get_contents($b . '/index.php'));
        $this->assertStringContainsString("NOT DONE: $odd: its index.php is not the shop template; left alone", $said);
        $this->assertStringContainsString("NOT DONE: $other: its index.php names the shop alpha; left alone", $said);
        $this->assertStringContainsString("NOT DONE: $nolink: its index.php is not the shop template; left alone", $said);
        $this->assertStringContainsString('NOT DONE: ' . $this->site . '/none: no index.php', $said);
        $this->assertSame($before, array_map(static fn (string $f): string => (string) file_get_contents($f . '/index.php'), [$odd, $other, $nolink]));
        foreach ([$odd, $other, $nolink] as $f) {
            $this->assertSame([], glob($f . '/index.php.*'), 'no copy where nothing changed');
        }

        // a line whose link is gone: left alone
        unlink($this->home . '/core/current');
        $c = $this->old_shop('gamma', 'current');
        [$code, $said] = $this->tool($c);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is no link to a release; left alone', $said);
        $this->assertSame(2, $this->tool()[0], 'no folder: the usage');
    }

    public function test_check_puts_the_old_file_back_when_the_shop_does_not_answer_from_the_line(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        // the website as the host serves it: /<folder>/... runs <folder>/index.php
        file_put_contents($this->root . '/router.php', '<?php $p = explode("/", trim((string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"));'
            . ' $f = ' . var_export($this->site, true) . ' . "/" . preg_replace("/[^a-z0-9_-]/", "", $p[0] ?? "") . "/index.php"; if (!is_file($f)) { http_response_code(404); return true; } require $f; return true;');
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->root . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && !($probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)); $i++) {
                usleep(50000);
            }
            $good = $this->old_shop('good', 'canary');
            [$code, $said] = $this->tool('--check=http://127.0.0.1:' . $port, $good);
            $this->assertSame(0, $code, $said);
            $this->assertStringContainsString('/good/login answers 200 from 20261112-bbbbbbb', $said);
            $this->assertSame(rpos_shop_index('good', $this->home . '/tenants/good', $this->home . '/core', 'canary'), file_get_contents($good . '/index.php'));

            // a release that does not answer: the old index.php is back at once
            $this->release('20261112-ccccccc', "http_response_code(500);");
            $this->switch_line('current', '20261112-ccccccc');
            $bad = $this->old_shop('bad', 'current');
            $old = (string) file_get_contents($bad . '/index.php');
            [$code, $said] = $this->tool('--check=http://127.0.0.1:' . $port, $bad);
            $this->assertSame(1, $code, $said);
            $this->assertStringContainsString('/bad/login answered 500 from no release; index.php put back as it was', $said);
            $this->assertSame($old, file_get_contents($bad . '/index.php'));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}

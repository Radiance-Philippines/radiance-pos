<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../tools/shop-index.php';

/*
 * deploy/activate.sh for staging (radiance-flow#16): RPOS_STAGING_DEPLOY=1 skips the "every shop is closed" guard only where
 * <radiance-pos home>/STAGING exists; a production call (no such file, whatever the variable says) still meets the guard.
 * And core/<line>.previous names the release the line was switched away from (for a Rollback job).
 * A copy shaped like the host: two releases, one shop (whose shop-open.php always says "open"), a web server.
 */
final class StagingActivateTest extends TestCase
{
    private string $root;
    private string $home;
    /** @var resource|null */
    private $server = null;
    private int $port = 0;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || trim((string) shell_exec('command -v curl')) === '') {
            $this->markTestSkipped('needs proc_open and curl');
        }
        $this->root = sys_get_temp_dir() . '/rpos-stg-activate-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/radiance-pos';
        $site = $this->root . '/domains/posv3.example/public_html';
        mkdir($site, 0755, true);
        foreach (['r1', 'r2'] as $release) {
            $dir = $this->home . '/core/releases/' . $release;
            foreach (['public', 'tools', 'core', 'deploy'] as $sub) {
                mkdir($dir . '/' . $sub, 0755, true);
            }
            file_put_contents($dir . '/public/boot.php', "<?php\nheader('X-Rpos-Release: ' . basename(dirname(__DIR__)));\necho 'ok';\n");
            file_put_contents($dir . '/tools/shop-open.php', "<?php\necho \"a sale 2 minutes ago\\n\";\nexit(1);\n");
            file_put_contents($dir . '/tools/migrate.php', "<?php\necho \"up to date\\n\";\n");
            foreach (['tools/update-notice.php', 'tools/shop-index.php', 'core/ShopMode.php', 'deploy/activate.sh'] as $file) {
                copy(dirname(__DIR__) . '/' . $file, $dir . '/' . $file);
            }
        }
        symlink('releases/r1', $this->home . '/core/current');
        mkdir($this->home . '/tenants/shop', 0700, true);
        file_put_contents($this->home . '/tenants/shop/.env', "BASE_URL=https://posv3.example/shop/\n");
        file_put_contents($this->home . '/tenants/shop/pos.sqlite', '');
        mkdir($site . '/shop', 0755, true);
        file_put_contents($site . '/shop/index.php', rpos_shop_index('shop', $this->home . '/tenants/shop', $this->home . '/core', 'current'));
        file_put_contents($this->root . '/router.php', '<?php require ' . var_export($site . '/shop/index.php', true) . '; return true;');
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

    /** @return array{0: int, 1: string} */
    private function activate(string $release, array $more_env = [], string $line = 'current'): array
    {
        $env = $more_env + ['HOME' => $this->root, 'RPOS_HOME' => $this->home, 'PHP' => PHP_BINARY, 'RPOS_UPDATE_GRACE' => '0', 'RPOS_CHECK_URL' => 'http://127.0.0.1:' . $this->port, 'RPOS_SWITCH_WAIT' => '10'];
        $cmd = implode(' ', array_map(static fn (string $k, string $v): string => $k . '=' . escapeshellarg($v), array_keys($env), $env))
            . ' bash ' . escapeshellarg($this->home . '/core/releases/' . $release . '/deploy/activate.sh') . ' ' . escapeshellarg($release) . ' ' . escapeshellarg($line) . ' 2>&1';
        exec($cmd, $out, $code);

        return [$code, implode("\n", $out)];
    }

    public function test_production_still_meets_the_guard_whatever_the_variable_says(): void
    {
        [$code, $said] = $this->activate('r2');
        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('not now: 1 of 1 shops are open', $said);
        [$code, $said] = $this->activate('r2', ['RPOS_STAGING_DEPLOY' => '1']);
        $this->assertSame(1, $code, 'no STAGING file in the home: the variable does nothing');
        $this->assertStringContainsString('not now', $said);
        $this->assertSame('releases/r1', readlink($this->home . '/core/current'));
        $this->assertFileDoesNotExist($this->home . '/core/current.previous');
        // the marker alone, without the variable, is not enough either
        file_put_contents($this->home . '/STAGING', '');
        [$code, $said] = $this->activate('r2');
        $this->assertSame(1, $code, $said);
        $this->assertSame('releases/r1', readlink($this->home . '/core/current'));
    }

    /** A stray STAGING file on a real host (a copied tree, a misdirected staging deploy) stops every deploy, on both lines */
    public function test_a_stray_staging_marker_stops_every_deploy_before_anything_changes(): void
    {
        file_put_contents($this->home . '/STAGING', '');
        foreach (['current', 'canary'] as $line) {
            $before = @readlink($this->home . '/core/' . $line);
            [$code, $said] = $this->activate('r2', [], $line);
            $this->assertSame(1, $code, $said);
            $this->assertStringContainsString('REFUSED: ' . $this->home . '/STAGING exists but this is not a staging deploy', $said);
            $this->assertStringNotContainsString('not now', $said, 'refused before the open-shop guard, so canary is covered too');
            $this->assertSame($before, @readlink($this->home . '/core/' . $line), "$line not moved");
        }
        $this->assertFileDoesNotExist($this->home . '/core/current.previous');
        $this->assertFileDoesNotExist($this->home . '/core/canary.previous');
        // the variable from anywhere but staging-deploy.sh is the only way past it, and only with the file (as before)
        [$code, $said] = $this->activate('r2', ['RPOS_STAGING_DEPLOY' => '0']);
        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('REFUSED', $said);
    }

    public function test_staging_skips_the_guard_and_keeps_the_previous_release(): void
    {
        file_put_contents($this->home . '/STAGING', '');
        [$code, $said] = $this->activate('r2', ['RPOS_STAGING_DEPLOY' => '1']);
        $this->assertSame(0, $code, $said);
        $this->assertStringNotContainsString('not now', $said);
        $this->assertSame('releases/r2', readlink($this->home . '/core/current'));
        $this->assertSame("r1\n", file_get_contents($this->home . '/core/current.previous'));
        $this->assertStringContainsString('deployed r2 to current (1 shops)', $said);
        // activating the same release again keeps the bookkeeping as it was
        [$code, $said] = $this->activate('r2', ['RPOS_STAGING_DEPLOY' => '1']);
        $this->assertSame(0, $code, $said);
        $this->assertSame("r1\n", file_get_contents($this->home . '/core/current.previous'));
        // and back
        [$code, $said] = $this->activate('r1', ['RPOS_STAGING_DEPLOY' => '1']);
        $this->assertSame(0, $code, $said);
        $this->assertSame("r2\n", file_get_contents($this->home . '/core/current.previous'));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Hooks\IpLimit;

/*
 * The cheap limit in front of a webhook address (#382, core/Hooks/IpLimit): 120 calls a minute per address per shop, counted before any
 * database work, with APCu where the host has it and a counter file under the shop's folder where it has not. Both ways are tested
 * (the APCu one only where APCu runs).
 */
final class HooksIpLimitTest extends TestCase
{
    private string $dir = '';
    private array $env = [];

    protected function setUp(): void
    {
        $this->env = $GLOBALS['rpos_env'] ?? [];
        $this->dir = sys_get_temp_dir() . '/rpos-ip-limit-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $GLOBALS['rpos_env'] = $this->env;
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @param string $backend 'file' or 'apcu' */
    private function exercise(string $backend): void
    {
        $now = 1790000040;
        for ($i = 1; $i <= IpLimit::LIMIT_PER_MINUTE; $i++) {
            $this->assertFalse(IpLimit::over('shop-a', '203.0.113.7', $now, $this->dir, $backend), 'call ' . $i);
        }
        $this->assertTrue(IpLimit::over('shop-a', '203.0.113.7', $now + 5, $this->dir, $backend), 'the 121st in the minute');
        $this->assertTrue(IpLimit::over('shop-a', '203.0.113.7', $now + 5, $this->dir, $backend), 'and the ones after it');
        $this->assertFalse(IpLimit::over('shop-a', '203.0.113.8', $now, $this->dir, $backend), 'another address has its own');
        $this->assertFalse(IpLimit::over('shop-b', '203.0.113.7', $now, $this->dir, $backend), 'another shop has its own');
        $this->assertFalse(IpLimit::over('shop-a', '203.0.113.7', $now + 60, $this->dir, $backend), 'the next minute starts again');
    }

    public function test_the_counter_file_limits_one_address_a_minute(): void
    {
        $this->exercise('file');
        $this->assertDirectoryExists($this->dir);
        $this->assertNotEmpty(glob($this->dir . '/*'));
        $this->assertSame(0700, fileperms($this->dir) & 0777, 'the folder is the shop\'s own');
        // no folder to write in (and none to make): the call is let through to the checks that follow, never an error
        $this->assertFalse(IpLimit::over('shop-a', '203.0.113.7', 1790000040, '/proc/never/here', 'file'));
    }

    public function test_apcu_limits_one_address_a_minute_where_it_runs(): void
    {
        if (!IpLimit::apcu_ready()) {
            $this->markTestSkipped('APCu is not on in this CLI (apc.enable_cli): the file counter is the path here');
        }
        $this->exercise('apcu');
    }

    public function test_the_shops_env_can_raise_the_limit_for_a_busy_gateway(): void
    {
        $GLOBALS['rpos_env']['HOOKS_IP_LIMIT'] = '3';
        $now = 1790000100;
        $this->assertSame([false, false, false, true], array_map(fn (): bool => IpLimit::over('s', '1.2.3.4', $now, $this->dir, 'file'), [1, 2, 3, 4]));
        $GLOBALS['rpos_env']['HOOKS_IP_LIMIT'] = 'lots';
        $this->assertSame(IpLimit::LIMIT_PER_MINUTE, IpLimit::limit());
        unset($GLOBALS['rpos_env']['HOOKS_IP_LIMIT']);
        $this->assertSame(IpLimit::LIMIT_PER_MINUTE, IpLimit::limit());
    }

    public function test_old_minutes_files_are_cleared(): void
    {
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/aaaa-' . (intdiv(1790000040, 60) - 10), '5');
        for ($i = 0; $i < 400; $i++) {
            IpLimit::over('s', '9.9.9.' . ($i % 5), 1790000040, $this->dir, 'file');
        }
        $this->assertFileDoesNotExist($this->dir . '/aaaa-' . (intdiv(1790000040, 60) - 10), 'cleared by a later call');
    }
}

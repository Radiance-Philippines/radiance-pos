<?php
use PHPUnit\Framework\TestCase;
use RposConfig\Licenses;
use RposConfig\SystemInfo;

/*
 * Settings > System Info and License (modules/config/lib/SystemInfo.php, Licenses.php): RadOSPOS's browser names, the
 * C-068 permission rules on real folders, the shop file's settings and quick check, the licence list.
 */
require_once __DIR__ . '/../modules/config/lib/SystemInfo.php';
require_once __DIR__ . '/../modules/config/lib/Licenses.php';

final class SystemInfoTest extends TestCase
{
    private string $dir;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_extra');
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-sysinfo-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path) && !is_link($path)) {
                chmod($path, 0700);
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }
                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        };
        $remove($this->dir);
    }

    public function testBrowserNamesAsRadosposView(): void
    {
        $this->assertSame('Chrome', SystemInfo::browser('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/109.0.0.0 Safari/537.36'));
        $this->assertSame('Safari', SystemInfo::browser('Mozilla/5.0 (iPad; CPU OS 15_8 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/15.6 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Opera', SystemInfo::browser('Mozilla/5.0 AppleWebKit/537.36 Chrome/120 Safari/537.36 OPR/106.0'));
        $this->assertSame('Edge', SystemInfo::browser('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/70 Safari/537.36 Edge/18.19041'));
        $this->assertSame('Chrome', SystemInfo::browser('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120 Safari/537.36 Edg/120.0'), 'new Edge says Edg/: Chrome, as RadOSPOS');
        $this->assertSame('Firefox', SystemInfo::browser('Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0'));
        $this->assertSame('Internet Explorer', SystemInfo::browser('Mozilla/5.0 (Windows NT 6.1; Trident/7.0; rv:11.0) like Gecko'));
        $this->assertSame('Other', SystemInfo::browser(''));
    }

    public function testPermissionRules(): void
    {
        // uploads: the web server reads it, nobody else writes (RadOSPOS d909607)
        $this->assertTrue(SystemInfo::safe('web', 0755));
        $this->assertFalse(SystemInfo::safe('web', 0775));
        $this->assertFalse(SystemInfo::safe('web', 0750));
        // item pictures (radiance-pos sends them itself): nobody else writes; 750 and 755 pass
        $this->assertTrue(SystemInfo::safe('no_write', 0750));
        $this->assertTrue(SystemInfo::safe('no_write', 0755));
        $this->assertFalse(SystemInfo::safe('no_write', 0770));
        // logs: no group write, no access for others
        $this->assertTrue(SystemInfo::safe('logs', 0750));
        $this->assertTrue(SystemInfo::safe('logs', 0700));
        $this->assertFalse(SystemInfo::safe('logs', 0755));
        $this->assertFalse(SystemInfo::safe('logs', 0770));
        // sessions, cache, backups: the shop only
        $this->assertTrue(SystemInfo::safe('private', 0700));
        $this->assertFalse(SystemInfo::safe('private', 0750));
        // pos.sqlite, .env: no access for others
        $this->assertTrue(SystemInfo::safe('file', 0600));
        $this->assertTrue(SystemInfo::safe('file', 0640));
        $this->assertFalse(SystemInfo::safe('file', 0644));
    }

    public function testChecksOnTheShopsFolders(): void
    {
        $tenant = $this->dir;
        foreach (['logs' => 0750, 'sessions' => 0700, 'cache' => 0755, 'uploads' => 0755] as $name => $mode) {
            mkdir($tenant . '/' . $name);
            chmod($tenant . '/' . $name, $mode);
        }
        mkdir($tenant . '/uploads/item_pics');
        chmod($tenant . '/uploads/item_pics', 0750);
        file_put_contents($tenant . '/.env', 'BASE_URL=x');
        chmod($tenant . '/.env', 0600);
        file_put_contents($tenant . '/pos.sqlite', '');
        chmod($tenant . '/pos.sqlite', 0644);
        $checks = SystemInfo::checks(SystemInfo::places($tenant, $tenant . '/uploads', $tenant . '/uploads/item_pics', $tenant . '/pos.sqlite'));
        $by_label = array_column($checks, null, 'label');
        $this->assertSame(['uploads', 'uploads/item_pics', 'logs', 'backups', 'sessions', 'cache', 'pos.sqlite', '.env'], array_column($checks, 'label'));
        $this->assertSame([0755, true, true, null], [$by_label['uploads']['mode'], $by_label['uploads']['ok'], $by_label['uploads']['secure'], $by_label['uploads']['problem']]);
        $this->assertNull($by_label['uploads/item_pics']['problem']);
        $this->assertNull($by_label['logs']['problem']);
        $this->assertSame([null, false, 'rpos_sysinfo_is_missing'], [$by_label['backups']['mode'], $by_label['backups']['ok'], $by_label['backups']['problem']]);
        $this->assertNull($by_label['sessions']['problem']);
        $this->assertSame('rpos_sysinfo_advice_private', $by_label['cache']['problem']);
        $this->assertSame('rpos_sysinfo_advice_file', $by_label['pos.sqlite']['problem']);
        $this->assertSame(['readable', true, null], [$by_label['.env']['need'], $by_label['.env']['ok'], $by_label['.env']['problem']]);
        foreach ($checks as $check) {
            $this->assertStringNotContainsString('/', str_replace('uploads/item_pics', '', $check['label']), 'a label, never a path');
        }
    }

    public function testTheShopFileAgainstDecisions(): void
    {
        $file = $this->dir . '/pos.sqlite';
        $db = Db::connect('sysinfo' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $db->pdo()->exec('CREATE TABLE t (a INTEGER)');
        $db->pdo()->exec('INSERT INTO t VALUES (1)');
        $info = SystemInfo::database($db);
        $this->assertSame((string) $db->pdo()->query('SELECT sqlite_version()')->fetchColumn(), $info['version']);
        $this->assertSame('pos.sqlite', basename((string) $info['file']));
        $this->assertGreaterThan(0, $info['size']);
        $this->assertSame(['journal_mode' => 'WAL', 'synchronous' => 'FULL', 'foreign_keys' => 'ON', 'busy_timeout' => '5000'], $info['settings']);
        $this->assertTrue($info['settings_ok']);
        $this->assertSame('ok', SystemInfo::quick_check($db)['result']);
    }

    public function testSizesAndBuild(): void
    {
        $this->assertSame('0 B', SystemInfo::size(0));
        $this->assertSame('1.5 KB', SystemInfo::size(1536));
        $this->assertSame('45.2 MB', SystemInfo::size(47_400_000));
        $this->assertNull(SystemInfo::build($this->dir));
        file_put_contents($this->dir . '/build.txt', "b82a941 2026-10-22T09:00:00Z\n");
        $this->assertSame('b82a941 2026-10-22T09:00:00Z', SystemInfo::build($this->dir));
    }

    public function testLicensesAsRadosposPlusVendor(): void
    {
        $licenses = Licenses::all(dirname(__DIR__) . '/public/license', 'Radiance POS 3.5.1', dirname(__DIR__) . '/VENDOR.md');
        $this->assertSame('Radiance POS 3.5.1', $licenses[0]['title']);
        $this->assertSame((string) file_get_contents(dirname(__DIR__) . '/public/license/LICENSE'), $licenses[0]['text'], 'whole');
        // #184: Radiance POS V3's own notice; OSPOS's licence is kept for the record outside public/ (nothing of OSPOS ships)
        $this->assertStringContainsString('Radiance POS V3', $licenses[0]['text']);
        $this->assertStringContainsString('Radiance Innovation Centers in the Philippines', $licenses[0]['text']);
        $this->assertDoesNotMatchRegularExpression('/OSPOS|Open Source Point of Sale/i', $licenses[0]['text']);
        $this->assertStringContainsString('MUST BE RETAINED', (string) file_get_contents(dirname(__DIR__) . '/docs/credits/ospos-LICENSE.txt'));
        $titles = array_column($licenses, 'title');
        $this->assertNotContains('Beautiful Flat Icons', $titles, 'removed with the old module icons (owner, 2026-10-26)');
        $this->assertContains('Lucide 1.59.0 (the module icons and the glyphicons)', $titles);
        $this->assertContains('Trongate v2 2.2026.1019', $titles);
        $this->assertContains('htmx 2.0.4', $titles);
        $this->assertSame('Third-party code in radiance-pos (VENDOR.md)', end($titles));
        $this->assertSame((string) file_get_contents(dirname(__DIR__) . '/VENDOR.md'), end($licenses)['text']);
        foreach (array_slice($licenses, 1, -1) as $license) {
            $this->assertStringNotContainsString('file is missing', $license['text'], $license['title']);
        }

        // a pair without its text, and no LICENSE: RadOSPOS's two messages
        file_put_contents($this->dir . '/zz.version', 'Something 1.0');
        $licenses = Licenses::all($this->dir, 'Radiance POS 3.5.1', null);
        $this->assertSame(['Radiance POS 3.5.1', 'Something 1.0'], array_column($licenses, 'title'));
        $this->assertStringStartsWith('The LICENSE file must be in the license folder.', $licenses[0]['text']);
        $this->assertSame('license/zz.license file is missing', $licenses[1]['text']);
    }
}

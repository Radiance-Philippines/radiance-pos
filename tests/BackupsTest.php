<?php
use PHPUnit\Framework\TestCase;
use Radiance\Backups;

/*
 * A shop's nightly backups for admin.radianceph.com (owner, 2026-10-25: Backup = "Daily automatic + list", #98):
 * tools/snapshot.php keeps its rolling window as it always has, never drops a backup the admin keeps, and writes the
 * list the admin shows (run/backups/<slug>.json, index.json) with each backup's time, size and check, a failed night
 * too; tools/backups.php lists between the nights and never makes or removes a file. Run on a made-up shop file.
 */
final class BackupsTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-backups-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/tenants/lr/backups', 0700, true);
        $db = new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite');
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE sales (sale_id INTEGER PRIMARY KEY, total INTEGER)');
        $db->exec('INSERT INTO sales (total) VALUES (100), (250)');
        $db = null;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    /** An old backup made by hand: a real copy of the shop, or a file that is not one */
    private function old(string $name, bool $good = true): void
    {
        $path = $this->home . '/tenants/lr/backups/' . $name;
        if ($good) {
            (new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite'))->exec("VACUUM INTO '" . $path . "'");
        } else {
            file_put_contents($path, str_repeat('not a database ', 100));
        }
        touch($path, strtotime(substr($name, 4, 8) . 'T' . substr($name, 13, 6) . 'Z'));
    }

    private function keep(array $files): void
    {
        @mkdir($this->home . '/run/backups/keep', 0700, true);
        file_put_contents($this->home . '/run/backups/keep/lr.json', json_encode(['slug' => 'lr', 'keep' => array_fill_keys($files, ['by' => 'owner@radianceph.com', 'at' => '2026-10-25T10:00:00+08:00']) + ['../pos.sqlite' => ['by' => 'x']]]));
    }

    private function snapshot(int $keep): array
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/snapshot.php') . ' ' . escapeshellarg($this->home . '/tenants/lr/') . ' --keep ' . $keep . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function files(): array
    {
        return Backups::files($this->home . '/tenants/lr');
    }

    public function test_the_window_drops_the_oldest_rolling_copies_never_a_kept_one(): void
    {
        $files = ['pos-20261025-180000.sqlite', 'pos-20261024-180000.sqlite', 'pos-20261023-180000.sqlite', 'pos-20261022-180000.sqlite'];
        $this->assertSame(['pos-20261023-180000.sqlite', 'pos-20261022-180000.sqlite'], Backups::rolled_off($files, [], 2));
        // the window is still the newest 2 of the others; a kept one is never dropped, wherever it is
        $this->assertSame(['pos-20261022-180000.sqlite'], Backups::rolled_off($files, ['pos-20261023-180000.sqlite' => true], 2));
        $this->assertSame(['pos-20261022-180000.sqlite'], Backups::rolled_off($files, ['pos-20261025-180000.sqlite' => true], 2));
        $this->assertSame([], Backups::rolled_off($files, array_fill_keys($files, true), 1));
        $this->assertSame(14, Backups::KEEP);
    }

    /** Aikido: a backup kept after the window was worked out is not removed: the keep list is read again, under its lock */
    public function test_the_window_reads_the_keep_list_again_before_it_removes(): void
    {
        $this->old('pos-20261020-180000.sqlite');
        $this->old('pos-20261021-180000.sqlite');
        $this->old('pos-20261022-180000.sqlite');
        $dropped = Backups::rolled_off($this->files(), [], 1);
        $this->assertSame(['pos-20261021-180000.sqlite', 'pos-20261020-180000.sqlite'], $dropped);
        $this->keep(['pos-20261020-180000.sqlite']);
        $this->assertSame(['pos-20261021-180000.sqlite'], Backups::roll_off($this->home, 'lr', $dropped));
        $this->assertSame(['pos-20261022-180000.sqlite', 'pos-20261020-180000.sqlite'], $this->files());
        $this->assertSame([], Backups::roll_off($this->home, '../lr', ['pos-20261020-180000.sqlite']));
        $this->assertSame([], Backups::roll_off($this->home, 'lr', ['../pos.sqlite']));
        $this->assertFileExists($this->home . '/tenants/lr/pos.sqlite');
    }

    public function test_the_admin_keep_list_takes_backups_only(): void
    {
        $this->assertSame([], Backups::kept($this->home, 'lr'));
        $this->keep(['pos-20261020-180000.sqlite']);
        $this->assertSame(['pos-20261020-180000.sqlite' => ['by' => 'owner@radianceph.com', 'at' => '2026-10-25T10:00:00+08:00']], Backups::kept($this->home, 'lr'));
        $this->assertSame([], Backups::kept($this->home, '../lr'));
        file_put_contents($this->home . '/run/backups/keep/lr.json', '{broken');
        $this->assertSame([], Backups::kept($this->home, 'lr'));
    }

    public function test_a_night_keeps_its_window_and_the_kept_backups_and_lists_them(): void
    {
        foreach (['pos-20261020-180000.sqlite', 'pos-20261021-180000.sqlite', 'pos-20261022-180000.sqlite', 'pos-20261023-180000.sqlite'] as $name) {
            $this->old($name);
        }
        $this->old('pos-20261019-180000.sqlite', false);
        $this->keep(['pos-20261019-180000.sqlite', 'pos-20261021-180000.sqlite']);
        [$code, $out] = $this->snapshot(2);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2 kept + 2 kept by the admin', $out);
        $files = $this->files();
        $this->assertCount(4, $files, implode(', ', $files));
        // the new one and the newest old one roll on; the two kept stay; the two others left the window
        $this->assertSame(['pos-20261023-180000.sqlite', 'pos-20261021-180000.sqlite', 'pos-20261019-180000.sqlite'], array_slice($files, 1));
        $list = Backups::read($this->home, 'lr');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->home . '/run/backups/lr.json')), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->home . '/run/backups')), -4));
        $this->assertSame(['keep' => 2, 'schedule' => '18:00 UTC'], $list['retention']);
        $this->assertTrue($list['last_run']['ok']);
        $this->assertSame($files[0], $list['last_run']['file']);
        $by = array_column($list['backups'], null, 'file');
        $this->assertSame($files, array_column($list['backups'], 'file'), 'newest first');
        // the new one was checked whole as it was made; the others are checked as they are found
        $this->assertSame(['ok', 'integrity_check'], [$by[$files[0]]['check']['result'], $by[$files[0]]['check']['kind']]);
        $this->assertSame(['ok', 'quick_check'], [$by['pos-20261023-180000.sqlite']['check']['result'], $by['pos-20261023-180000.sqlite']['check']['kind']]);
        $this->assertNotSame('ok', $by['pos-20261019-180000.sqlite']['check']['result'], 'a copy that is not a database says so');
        $this->assertSame([true, 'owner@radianceph.com', false], [$by['pos-20261021-180000.sqlite']['kept'], $by['pos-20261021-180000.sqlite']['kept_by'], $by['pos-20261021-180000.sqlite']['rolling']]);
        $this->assertSame([false, true, true], [$by['pos-20261023-180000.sqlite']['kept'], $by['pos-20261023-180000.sqlite']['rolling'], $by['pos-20261023-180000.sqlite']['next_to_go']]);
        $this->assertSame(filesize($this->home . '/tenants/lr/backups/' . $files[0]), $by[$files[0]]['bytes']);
        $index = json_decode((string) file_get_contents($this->home . '/run/backups/index.json'), true);
        $this->assertSame([['lr', 4, 2, 1, true]], array_map(static fn (array $l): array => [$l['slug'], $l['count'], $l['kept'], $l['bad'], $l['last_run_ok']], $index['shops']));
    }

    public function test_a_failed_night_is_listed_and_removes_nothing(): void
    {
        $this->old('pos-20261020-180000.sqlite');
        $this->old('pos-20261021-180000.sqlite');
        file_put_contents($this->home . '/tenants/lr/pos.sqlite', str_repeat('broken ', 2000));
        @unlink($this->home . '/tenants/lr/pos.sqlite-wal');
        @unlink($this->home . '/tenants/lr/pos.sqlite-shm');
        [$code] = $this->snapshot(1);
        $this->assertSame(1, $code);
        $this->assertSame(['pos-20261021-180000.sqlite', 'pos-20261020-180000.sqlite'], $this->files(), 'nothing removed after a failed night');
        $list = Backups::read($this->home, 'lr');
        $this->assertFalse($list['last_run']['ok']);
        $this->assertNotSame('', $list['last_run']['message']);
        $this->assertCount(2, $list['backups']);
    }

    public function test_the_list_between_nights_never_touches_a_backup_and_reuses_its_checks(): void
    {
        $tool = dirname(__DIR__) . '/tools/backups.php';
        $this->assertStringNotContainsString('unlink', (string) file_get_contents($tool), 'the list never removes a file');
        $this->old('pos-20261020-180000.sqlite');
        $this->old('pos-20261021-180000.sqlite');
        $sizes = array_map(fn (string $f): int => filesize($this->home . '/tenants/lr/backups/' . $f), $this->files());
        $run = function (string $args) use ($tool): array {
            putenv('RPOS_HOME=' . $this->home);
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' ' . $args . ' 2>&1', $out, $code);
            putenv('RPOS_HOME');

            return [$code, implode("\n", $out)];
        };
        $this->assertSame(1, $run('--shop ../etc')[0]);
        [$code, $out] = $run('--all --stale 3600');
        $this->assertSame(0, $code, $out);
        $first = Backups::read($this->home, 'lr');
        $this->assertNull($first['last_run'], 'no night has run yet');
        $this->assertSame(Backups::KEEP, $first['retention']['keep']);
        $this->assertSame(['quick_check', 'quick_check'], array_column(array_column($first['backups'], 'check'), 'kind'));
        // fresh: left alone; asked again: the same checks, not made again
        $mtime = filemtime($this->home . '/run/backups/lr.json');
        $run('--all --stale 3600');
        clearstatcache();
        $this->assertSame($mtime, filemtime($this->home . '/run/backups/lr.json'));
        $run('--all --stale 0');
        $again = Backups::read($this->home, 'lr');
        $this->assertSame(array_column($first['backups'], 'check'), array_column($again['backups'], 'check'));
        // a backup the admin keeps shows at once
        $this->keep(['pos-20261020-180000.sqlite']);
        $run('--all --stale 0');
        $this->assertSame([false, true], array_column(Backups::read($this->home, 'lr')['backups'], 'kept'));
        $this->assertSame($sizes, array_map(fn (string $f): int => filesize($this->home . '/tenants/lr/backups/' . $f), $this->files()), 'every backup as it was');
    }

    public function test_a_kept_backup_outlives_a_night_that_does_not_read_the_keep_list(): void
    {
        // the paying shops' line runs an older snapshot.php (owner, 2026-10-25: the admin's tools run from the demo
        // line, "b"): it keeps the newest 14 and removes the rest, keep list or not; the kept one's second name stays
        $dir = $this->home . '/tenants/lr/backups';
        $this->old('pos-20261001-180000.sqlite');
        $this->old('pos-20261024-180000.sqlite');
        $this->keep(['pos-20261001-180000.sqlite']);
        $this->assertSame(['held' => ['pos-20261001-180000.sqlite'], 'released' => []], Backups::hold($this->home, 'lr'));
        $this->assertSame(fileinode($dir . '/pos-20261001-180000.sqlite'), fileinode($dir . '/kept/pos-20261001-180000.sqlite'), 'a second name, not a second copy');
        $this->assertSame(['held' => [], 'released' => []], Backups::hold($this->home, 'lr'), 'once');
        unlink($dir . '/pos-20261001-180000.sqlite'); // the older window drops it
        $list = Backups::listing($this->home, 'lr', 14);
        $this->assertSame(['pos-20261024-180000.sqlite', 'pos-20261001-180000.sqlite'], array_column($list['backups'], 'file'));
        $this->assertSame([true, true, false, 'ok'], [$list['backups'][1]['kept'], $list['backups'][1]['held'], $list['backups'][1]['rolling'], $list['backups'][1]['check']['result']]);
        $this->assertSame([false, true], [$list['backups'][0]['held'], $list['backups'][0]['rolling']]);

        // stopped keeping it: it leaves only after a nightly backup made since ("Leaves tonight")
        $this->keep([]);
        touch($this->home . '/run/backups/keep/lr.json', strtotime('2026-10-25T03:00:00Z'));
        $this->assertSame([], Backups::hold($this->home, 'lr')['released'], 'no night since');
        $this->assertFileExists($dir . '/kept/pos-20261001-180000.sqlite');
        $this->old('pos-20261025-180000.sqlite');
        $this->assertSame(['pos-20261001-180000.sqlite'], Backups::hold($this->home, 'lr')['released']);
        $this->assertFileDoesNotExist($dir . '/kept/pos-20261001-180000.sqlite');

        // stopped keeping one still in backups/: its second name goes at once, the backup itself stays
        $this->keep(['pos-20261024-180000.sqlite']);
        Backups::hold($this->home, 'lr');
        $this->keep([]);
        $this->assertSame(['pos-20261024-180000.sqlite'], Backups::hold($this->home, 'lr')['released']);
        $this->assertFileExists($dir . '/pos-20261024-180000.sqlite');
    }
}

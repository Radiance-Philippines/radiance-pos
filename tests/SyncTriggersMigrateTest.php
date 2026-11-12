<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Triggers;

require_once dirname(__DIR__) . '/tools/migrate.php';

/*
 * Migration 0052 through tools/migrate.php, as a release meets a shop (#330, batch 2; the PM's rules): a shop without a
 * paired device drops every rpos_sync__* trigger (its schema a fraction of what it was), the log and its sequence as
 * they were, the epoch moved on; a shop with one keeps every trigger and its copies their first epoch; a shop on the
 * current line, without 0041 yet, gets 0041's triggers then 0052, and ends without them; a later migration's own
 * CREATE TRIGGER is taken out again on a shop without a device and kept on one with a device.
 */
final class SyncTriggersMigrateTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../migrations';

    /** @var array<int, string> through => a shop file with the migrations up to it applied, made once */
    private static array $built = [];
    /** @var list<string> */
    private array $files = [];
    /** @var list<string> */
    private array $dirs = [];

    public static function tearDownAfterClass(): void
    {
        foreach (self::$built as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
        self::$built = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
        foreach ($this->dirs as $dir) {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    private static function open(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    /** A folder of the migrations up to $through, and $extra (name => SQL) */
    private function folder(int $through, array $extra = []): string
    {
        $dir = sys_get_temp_dir() . '/rpos-0052-migrations-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->dirs[] = $dir;
        foreach (rpos_migration_files(self::MIGRATIONS) as $version => $path) {
            if ($version <= $through) {
                copy($path, $dir . '/' . basename($path));
            }
        }
        foreach ($extra as $name => $sql) {
            file_put_contents($dir . '/' . $name, $sql);
        }

        return $dir;
    }

    /** A copy of a shop file migrated up to $through, as tools/migrate.php leaves one */
    private function shop(int $through): PDO
    {
        if (!isset(self::$built[$through])) {
            $file = sys_get_temp_dir() . '/rpos-0052-built-' . $through . '-' . bin2hex(random_bytes(4)) . '.sqlite';
            $pdo = self::open($file);
            $pdo->exec((string) file_get_contents(self::MIGRATIONS . '/0001_schema.sql'));
            $pdo->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
            rpos_migrate($pdo, $this->folder($through));
            $pdo = null;
            self::$built[$through] = $file;
        }
        $copy = sys_get_temp_dir() . '/rpos-0052-shop-' . bin2hex(random_bytes(4)) . '.sqlite';
        copy(self::$built[$through], $copy);
        $this->files[] = $copy;

        return self::open($copy);
    }

    /** @return array<string, string> every trigger, name => SQL */
    private static function triggers(PDO $pdo, bool $sync): array
    {
        $all = array_column($pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' ORDER BY name")->fetchAll(), 'sql', 'name');

        return array_filter($all, static fn (string $name): bool => str_starts_with($name, Triggers::NAME) === $sync, ARRAY_FILTER_USE_KEY);
    }

    /** @return array{0: int, 1: int, 2: int} the log's entries, its last seq, its sqlite_sequence */
    private static function log_marks(PDO $pdo): array
    {
        return [
            (int) $pdo->query('SELECT COUNT(*) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query('SELECT coalesce(max(seq), 0) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query("SELECT coalesce(max(seq), 0) FROM sqlite_sequence WHERE name = 'rpos_sync_log'")->fetchColumn(),
        ];
    }

    private static function schema_bytes(PDO $pdo): int
    {
        return (int) $pdo->query('SELECT sum(length(sql)) FROM sqlite_master')->fetchColumn();
    }

    /** A shop that had a device (unpaired since) and logged changes then */
    private static function logged(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at, revoked_at) VALUES (1, 'k', 'u', '2026-11-10 09:00:00', '2026-11-11 09:00:00')");
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('rpos_0052_test', 'a')");
        $pdo->exec("UPDATE app_config SET value = 'b' WHERE key = 'rpos_0052_test'");
        $pdo->exec("DELETE FROM app_config WHERE key = 'rpos_0052_test'");
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 0');
    }

    public function test_a_shop_without_a_paired_device_drops_every_sync_trigger(): void
    {
        $pdo = $this->shop(51);
        self::logged($pdo);
        $sync = self::triggers($pdo, true);
        $others = self::triggers($pdo, false);
        $this->assertGreaterThan(200, count($sync), 'before 0052 every shop has 0041\'s triggers');
        $marks = self::log_marks($pdo);
        $this->assertSame([3, 3, 3], $marks);
        $bytes = self::schema_bytes($pdo);

        $lines = rpos_migrate($pdo, self::MIGRATIONS);
        $this->assertCount(1, $lines);
        $this->assertMatchesRegularExpression('/^applied 0052_sync_triggers \(\d+ ms; sync triggers dropped: no paired device\)$/', $lines[0]);
        $this->assertSame([], self::triggers($pdo, true));
        $this->assertSame($others, self::triggers($pdo, false), 'the sale locks, the BIR and roll-up triggers stay');
        $this->assertSame($marks, self::log_marks($pdo), 'the log and its sequence untouched');
        $this->assertSame(['epoch' => 2, 'present' => false], array_intersect_key(Triggers::state($pdo), ['epoch' => 1, 'present' => 1]));
        $this->assertLessThan(intdiv($bytes, 2), self::schema_bytes($pdo), 'the schema parsed on every request: ' . $bytes . ' bytes before, ' . self::schema_bytes($pdo) . ' after');
        $this->assertSame(0, (int) $pdo->query('SELECT enabled FROM rpos_sync_self')->fetchColumn());
        $this->assertSame([], rpos_migrate($pdo, self::MIGRATIONS), 'once');
        $this->assertSame(['ok'], $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_shop_with_a_paired_device_keeps_them_and_its_copies(): void
    {
        $pdo = $this->shop(51);
        self::logged($pdo);
        $pdo->exec("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at) VALUES (2, 'k', 'u', '2026-11-11 10:00:00')");
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO rpos_device_copies (copy_id, device_id, made_at, file, bytes, sha256, cursor, schema) VALUES ('c2', 2, '2026-11-11 10:01:00', 'c2.sqlite.gz', 1, 'h', 3, 50)");
        $before = self::triggers($pdo, true);
        $marks = self::log_marks($pdo);

        $lines = rpos_migrate($pdo, self::MIGRATIONS);
        $this->assertMatchesRegularExpression('/^applied 0052_sync_triggers \(\d+ ms\)$/', $lines[0], 'nothing to change');
        $this->assertSame($before, self::triggers($pdo, true), 'every trigger kept, as it was');
        $this->assertSame($marks, self::log_marks($pdo));
        $this->assertSame(['epoch' => 1, 'present' => true], array_intersect_key(Triggers::state($pdo), ['epoch' => 1, 'present' => 1]));
        $this->assertSame(1, (int) $pdo->query("SELECT epoch FROM rpos_device_copies WHERE copy_id = 'c2'")->fetchColumn(), 'a copy made before 0052 had every trigger: the first epoch');
        $this->assertSame(1, (int) $pdo->query('SELECT enabled FROM rpos_sync_self')->fetchColumn());
    }

    /** The current line's shops don't have 0041 yet: in order, 0041 makes the triggers and 0052 decides */
    public function test_a_shop_without_0041_yet_gets_it_then_0052(): void
    {
        $pdo = $this->shop(40);
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'rpos_sync_log'")->fetchColumn());
        $lines = rpos_migrate($pdo, self::MIGRATIONS);
        $this->assertStringStartsWith('applied 0041_device_sync', $lines[0]);
        $this->assertStringEndsWith('; sync triggers dropped: no paired device)', (string) end($lines));
        $this->assertSame(1, count(preg_grep('/sync triggers/', $lines)), 'settled once, by 0052');
        $this->assertSame([], self::triggers($pdo, true));
        $this->assertSame([0, 0, 0], self::log_marks($pdo));
        $this->assertSame(2, Triggers::epoch($pdo));
    }

    /**
     * A later migration that writes a table's triggers again (tools/sync-triggers.php --tables=items): on a shop without
     * a device they are taken out again in its own transaction, on a shop with one every trigger is there after it
     */
    public function test_a_later_migrations_own_triggers_follow_the_paired_devices(): void
    {
        $later = $this->folder(PHP_INT_MAX, ['9990_items_again.sql' => Triggers::replace(Triggers::schema_all(self::MIGRATIONS), ['items'])]);

        $none = $this->shop(51);
        rpos_migrate($none, self::MIGRATIONS);
        $this->assertSame(2, Triggers::epoch($none));
        $lines = rpos_migrate($none, $later);
        $this->assertSame(1, count($lines));
        $this->assertStringEndsWith('; sync triggers dropped: no paired device)', $lines[0]);
        $this->assertSame([], self::triggers($none, true));
        $this->assertSame(3, Triggers::epoch($none));

        $paired = $this->shop(51);
        $paired->exec("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at) VALUES (1, 'k', 'u', '2026-11-11 10:00:00')");
        rpos_migrate($paired, self::MIGRATIONS);
        $before = self::triggers($paired, true);
        $lines = rpos_migrate($paired, $later);
        $this->assertMatchesRegularExpression('/^applied 9990_items_again \(\d+ ms\)$/', $lines[0]);
        $this->assertSame($before, self::triggers($paired, true));
        $this->assertSame(1, Triggers::epoch($paired));
    }
}

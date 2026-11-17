<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tools/migrate.php';

/*
 * Migration 0061 (incoming webhooks, #382) was numbered before 0070 and 0071 and is applied after them: a shop file already at 0071
 * has no 0061 in rpos_migrations, and tools/migrate.php applies any file whose number is missing (not "newer than the latest"),
 * in its own transaction. The migration is additive only: four new tables and their indexes, nothing existing is touched, and
 * it can be applied twice.
 */
final class HooksMigrationTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-hooks-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        // every migration but 0061: what a shop at 0071 has had
        foreach (rpos_migration_files(dirname(__DIR__) . '/migrations') as $version => $file) {
            if ($version !== 61) {
                copy($file, $this->dir . '/' . basename($file));
            }
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function tables(PDO $db): array
    {
        return $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_a_shop_already_at_0071_gets_0061(): void
    {
        $file = $this->dir . '/pos.sqlite';
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        rpos_migrate($db, $this->dir);
        $versions = array_map('intval', $db->query('SELECT version FROM rpos_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertContains(71, $versions, 'this file is at 0071');
        $this->assertNotContains(61, $versions);
        $this->assertSame([], array_values(array_intersect(self::tables($db), ['rpos_hooks', 'rpos_hook_deliveries', 'rpos_hook_nonces', 'rpos_hook_rate'])));
        // a sale and a hook-less shop's other tables, to see nothing of them is touched
        $db->exec("INSERT INTO app_config (key, value) VALUES ('company', 'Juan Store')");
        $before = array_diff(self::tables($db), ['rpos_migrations']);
        $counts = [];
        foreach ($before as $table) {
            $counts[$table] = (int) $db->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
        }

        $real = dirname(__DIR__) . '/migrations';
        $this->assertSame(['would apply 0061_shop_webhooks'], rpos_migrate($db, $real, true), 'only the missing number, though 0070 and 0071 are in');
        $lines = rpos_migrate($db, $real);
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('applied 0061_shop_webhooks (', $lines[0]);
        $this->assertSame(['rpos_hook_deliveries', 'rpos_hook_nonces', 'rpos_hook_rate', 'rpos_hooks'], array_values(array_diff(self::tables($db), $before, ['rpos_migrations', 'sqlite_sequence'])));
        foreach ($counts as $table => $n) {
            $this->assertSame($n, (int) $db->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn(), $table . ' is as it was');
        }
        $this->assertSame([], rpos_migrate($db, $real), 'a second run applies nothing');
        // the new tables work: a hook, a delivery that goes with it, and the checks
        $db->exec("INSERT INTO rpos_hooks (hook_id, name, created_at, secret_at) VALUES ('aaaaaaaaaaaaaaaaaaaaaaaa', 'Hook', '2026-11-18 10:00:00', '2026-11-18 10:00:00')");
        $db->exec("INSERT INTO rpos_hook_deliveries (hook_id, received_at) VALUES ('aaaaaaaaaaaaaaaaaaaaaaaa', '2026-11-18 10:00:01')");
        $this->assertSame('hmac', $db->query('SELECT auth_mode FROM rpos_hooks')->fetchColumn());
        $this->assertSame('stored', $db->query('SELECT status FROM rpos_hook_deliveries')->fetchColumn());
        $this->expectException(PDOException::class);
        $db->exec("INSERT INTO rpos_hooks (hook_id, name, auth_mode, created_at, secret_at) VALUES ('b', 'Bad', 'basic', '2026-11-18', '2026-11-18')");
    }

    public function test_the_migration_alone_can_be_applied_twice(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0061_shop_webhooks.sql');
        $db->exec($sql);
        $db->exec($sql);
        $this->assertCount(4, array_intersect(self::tables($db), ['rpos_hooks', 'rpos_hook_deliveries', 'rpos_hook_nonces', 'rpos_hook_rate']));
    }

    public function test_deleting_a_hook_takes_its_deliveries_when_foreign_keys_are_on(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0061_shop_webhooks.sql'));
        $db->exec("INSERT INTO rpos_hooks (hook_id, name, created_at, secret_at) VALUES ('a', 'Hook', '2026-11-18', '2026-11-18')");
        $db->exec("INSERT INTO rpos_hook_deliveries (hook_id, received_at) VALUES ('a', '2026-11-18')");
        $db->exec("DELETE FROM rpos_hooks WHERE hook_id = 'a'");
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_hook_deliveries')->fetchColumn());
    }
}

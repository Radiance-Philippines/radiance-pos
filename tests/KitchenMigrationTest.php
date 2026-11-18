<?php
use PHPUnit\Framework\TestCase;
use Radiance\Features;
use Radiance\Sync\Tables;

require_once dirname(__DIR__) . '/tools/migrate.php';

/*
 * Migration 0076 (#392, tables and kitchen T9; docs/KITCHEN.md section 6 "M3"): the kitchen's stations, category routes and
 * ticket tables, on an old shop file (every migration before it applied, as the HooksMigrationTest pattern does):
 * - the six tables are there, a second run applies nothing, and nothing else in the file moves;
 * - the file refuses what the design refuses (copies outside 1 to 5, a second route for a category written in another case,
 *   a second send id, a ticket kind that is not one of the four);
 * - the sync carries the settings tables (stations, routes) and not the live ones (sends, tickets, lines, voids);
 * - the two a device pushes are the `kitchen` feature's, so a push to one while it is off answers 403 feature_off.
 */
final class KitchenMigrationTest extends TestCase
{
    private const TABLES = ['rpos_kitchen_stations', 'rpos_kitchen_routes', 'rpos_kitchen_sends', 'rpos_kitchen_tickets', 'rpos_kitchen_lines', 'rpos_kitchen_voids'];

    private string $file;
    private string $dir;

    protected function setUp(): void
    {
        $tag = bin2hex(random_bytes(4));
        $this->file = sys_get_temp_dir() . '/rpos-kitchen-mig-' . $tag . '.sqlite';
        $this->dir = sys_get_temp_dir() . '/rpos-kitchen-migs-' . $tag;
        mkdir($this->dir);
        foreach (rpos_migration_files(dirname(__DIR__) . '/migrations') as $version => $path) {
            if ($version < 76) {
                copy($path, $this->dir . '/' . basename($path));
            }
        }
        $db = $this->db();
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        rpos_migrate($db, $this->dir);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            unlink($path);
        }
        @rmdir($this->dir);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA foreign_keys = ON');

        return $db;
    }

    private function migrate(): array
    {
        return rpos_migrate($this->db(), dirname(__DIR__) . '/migrations');
    }

    private function exists(PDO $db, string $table): bool
    {
        return (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '$table'")->fetchColumn() === 1;
    }

    public function test_the_six_tables_are_made_once_and_nothing_else_moves(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO dinner_tables (name, status, deleted) VALUES ('T1', 0, 0)");
        $before = [$db->query('SELECT * FROM dinner_tables')->fetchAll(), $db->query('SELECT * FROM rpos_table_areas')->fetchAll(), $db->query('SELECT COUNT(*) FROM modules')->fetchColumn()];
        foreach (self::TABLES as $table) {
            $this->assertFalse($this->exists($db, $table), $table . ' not there before');
        }
        $lines = $this->migrate();
        $this->assertNotEmpty(array_filter($lines, static fn (string $l): bool => str_contains($l, '0076_kitchen')), 'applied');
        $db = $this->db();
        foreach (self::TABLES as $table) {
            $this->assertTrue($this->exists($db, $table), $table);
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table . ' starts empty: a shop that does not use the kitchen sees no change');
        }
        $this->assertSame($before, [$db->query('SELECT * FROM dinner_tables')->fetchAll(), $db->query('SELECT * FROM rpos_table_areas')->fetchAll(), $db->query('SELECT COUNT(*) FROM modules')->fetchColumn()]);
        $this->assertSame([], $this->migrate(), 'a second run applies nothing');
        // the file's own SQL is safe to run again (every CREATE is IF NOT EXISTS)
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0076_kitchen.sql'));
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_kitchen_stations')->fetchColumn());
    }

    public function test_the_file_refuses_what_the_design_refuses(): void
    {
        $this->migrate();
        $db = $this->db();
        $db->exec("INSERT INTO rpos_kitchen_stations (name, sort) VALUES ('Kitchen', 0)");
        $this->assertSame(1, (int) $db->query('SELECT copies FROM rpos_kitchen_stations')->fetchColumn(), 'one copy by default');
        $refuse = function (string $sql, string $needle) use ($db): void {
            try {
                $db->exec($sql);
                $this->fail('refused: ' . $sql);
            } catch (PDOException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), $sql);
            }
        };
        $refuse("INSERT INTO rpos_kitchen_stations (name, copies) VALUES ('Bar', 0)", 'CHECK constraint failed');
        $refuse("INSERT INTO rpos_kitchen_stations (name, copies) VALUES ('Bar', 6)", 'CHECK constraint failed');
        $refuse("INSERT INTO rpos_kitchen_stations (name) VALUES ('kitchen')", 'UNIQUE');
        // an archived station frees its name
        $db->exec("UPDATE rpos_kitchen_stations SET deleted = 1 WHERE name = 'Kitchen'");
        $db->exec("INSERT INTO rpos_kitchen_stations (name) VALUES ('kitchen')");
        // one route a category, however it is written
        $db->exec("INSERT INTO rpos_kitchen_routes (category, station_id) VALUES ('Drinks', 2)");
        $refuse("INSERT INTO rpos_kitchen_routes (category, station_id) VALUES ('DRINKS', 2)", 'UNIQUE');
        $db->exec("INSERT INTO rpos_kitchen_sends (send_id, sale_id, sent_at) VALUES ('s-1', 5, '2026-11-18 10:00:00')");
        $refuse("INSERT INTO rpos_kitchen_sends (send_id, sale_id, sent_at) VALUES ('s-1', 5, '2026-11-18 10:00:01')", 'UNIQUE');
        $refuse("INSERT INTO rpos_kitchen_tickets (send_id, station_id, kind) VALUES ('s-1', 2, 'party')", 'CHECK constraint failed');
        foreach (['new', 'void', 'change', 'moved'] as $kind) {
            $db->exec("INSERT INTO rpos_kitchen_tickets (send_id, station_id, kind) VALUES ('s-1', 2, '$kind')");
        }
        $this->assertSame(4, (int) $db->query('SELECT COUNT(*) FROM rpos_kitchen_tickets')->fetchColumn());
    }

    public function test_the_sync_carries_stations_and_routes_and_not_the_live_tables(): void
    {
        $this->db()->exec('UPDATE rpos_sync_self SET enabled = 1 WHERE id = 1');
        $this->migrate();
        $db = $this->db();
        $triggers = $db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos_sync__rpos_kitchen_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['rpos_sync__rpos_kitchen_routes__d', 'rpos_sync__rpos_kitchen_routes__i', 'rpos_sync__rpos_kitchen_routes__u',
            'rpos_sync__rpos_kitchen_stations__d', 'rpos_sync__rpos_kitchen_stations__i', 'rpos_sync__rpos_kitchen_stations__u'], $triggers, 'three each, for the two settings tables only');
        $db->exec("INSERT INTO rpos_kitchen_stations (name, sort, copies) VALUES ('Grill', 1, 2)");
        $db->exec("INSERT INTO rpos_kitchen_routes (category, station_id) VALUES ('Steaks', 1)");
        $db->exec("UPDATE rpos_kitchen_routes SET station_id = 2 WHERE category = 'Steaks'");
        $db->exec("INSERT INTO rpos_kitchen_sends (send_id, sale_id, sent_at) VALUES ('s-9', 1, '2026-11-18 10:00:00')");
        $log = $db->query("SELECT tbl, op, data FROM rpos_sync_log WHERE tbl LIKE 'rpos_kitchen_%' ORDER BY seq")->fetchAll();
        $this->assertSame([['rpos_kitchen_stations', 'I'], ['rpos_kitchen_routes', 'I'], ['rpos_kitchen_routes', 'U']], array_map(static fn (array $r): array => [$r['tbl'], $r['op']], $log), 'no live row is logged');
        $this->assertSame(['station_id' => 1, 'name' => 'Grill', 'sort' => 1, 'copies' => 2, 'deleted' => 0], json_decode($log[0]['data'], true));
        $this->assertSame(['route_id' => 1, 'category' => 'Steaks', 'station_id' => 2], json_decode($log[2]['data'], true));

        foreach (['rpos_kitchen_stations', 'rpos_kitchen_routes'] as $table) {
            $this->assertTrue(Tables::synced($table), $table);
            $this->assertSame(76, Tables::SHAPE_SINCE[$table], $table);
            $this->assertSame(['config'], Tables::WRITE_MODULES[$table], $table);
        }
        foreach (['rpos_kitchen_sends', 'rpos_kitchen_tickets', 'rpos_kitchen_lines', 'rpos_kitchen_voids'] as $table) {
            $this->assertFalse(Tables::synced($table), $table);
            $this->assertArrayHasKey($table, Tables::SKIP, $table);
            $this->assertContains($table, Tables::COPY_EMPTY, $table . ' is empty in a device\'s copy');
        }
    }

    public function test_the_pushed_kitchen_tables_are_the_kitchen_features(): void
    {
        foreach (['rpos_kitchen_stations', 'rpos_kitchen_routes'] as $table) {
            $this->assertSame('kitchen', Features::TABLES[$table], $table);
        }
        foreach (['rpos_kitchen_sends', 'rpos_kitchen_tickets', 'rpos_kitchen_lines', 'rpos_kitchen_voids'] as $table) {
            $this->assertArrayNotHasKey($table, Features::TABLES, $table . ' is never pushed by a device');
        }
    }
}

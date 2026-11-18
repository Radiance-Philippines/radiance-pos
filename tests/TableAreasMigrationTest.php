<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tools/migrate.php';
require_once dirname(__DIR__) . '/modules/radiance_sync/Sync_export.php';

/*
 * Migration 0074 (#392, tables and kitchen T1 and T4; docs/KITCHEN.md section 6 "M1"): areas and the new table fields, on an
 * old shop file (every migration before it applied, tables already there, as the HooksMigrationTest pattern does):
 * - the old tables are kept as they were and every one lands in the one default area, in the order it was made in;
 * - a second run applies nothing (the ledger), and what the migration writes by itself is written once;
 * - the sync export carries the new fields: dinner_tables' triggers name the four columns, the new areas table has its own,
 *   and a shop with a paired device logs the old tables' new fields (the default area's id, the sort) for its devices;
 * - the Radiance Store export keeps dinner_tables in the shape the importer knows;
 * - the Kitchen module and the three grants exist as rows, given to nobody.
 */
final class TableAreasMigrationTest extends TestCase
{
    private string $file;
    private string $dir;

    protected function setUp(): void
    {
        $tag = bin2hex(random_bytes(4));
        $this->file = sys_get_temp_dir() . '/rpos-table-areas-' . $tag . '.sqlite';
        // the migrations before 0074 only: the shop as it was
        $this->dir = sys_get_temp_dir() . '/rpos-table-areas-mig-' . $tag;
        mkdir($this->dir);
        foreach (rpos_migration_files(dirname(__DIR__) . '/migrations') as $version => $path) {
            if ($version < 74) {
                copy($path, $this->dir . '/' . basename($path));
            }
        }
        $db = $this->db();
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        rpos_migrate($db, $this->dir);
        // an old shop: three tables (one archived), a sale on one of them, and the modules it had
        $db->exec("INSERT INTO dinner_tables (dinner_table_id, name, status, deleted) VALUES (1, 'T1', 0, 0), (2, 'T2', 1, 0), (5, 'Terrace 5', 0, 1)");
        $db->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_sales', 'module_sales_desc', 70, 'sales')");
        $db->exec("INSERT INTO permissions (permission_id, module_id, location_id) VALUES ('sales', 'sales', NULL)");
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

    /** The full migrations (0074 too) on the old file */
    private function migrate(): array
    {
        $dir = dirname(__DIR__) . '/migrations';

        return rpos_migrate($this->db(), $dir);
    }

    public function test_an_old_file_keeps_its_tables_and_gets_the_default_area(): void
    {
        $before = $this->db()->query('SELECT dinner_table_id, name, status, deleted FROM dinner_tables ORDER BY dinner_table_id')->fetchAll();
        $lines = $this->migrate();
        $this->assertNotEmpty(array_filter($lines, static fn (string $l): bool => str_contains($l, '0074_table_areas')), 'applied');

        $db = $this->db();
        $this->assertSame($before, $db->query('SELECT dinner_table_id, name, status, deleted FROM dinner_tables ORDER BY dinner_table_id')->fetchAll(), 'the tables as they were');
        $areas = $db->query('SELECT area_id, name, sort, deleted FROM rpos_table_areas')->fetchAll();
        $this->assertCount(1, $areas, 'one default area');
        $this->assertSame('Main hall', $areas[0]['name']);
        $this->assertSame(0, (int) $areas[0]['deleted']);
        foreach ($db->query('SELECT dinner_table_id, area_id, seats, shape, sort FROM dinner_tables ORDER BY dinner_table_id')->fetchAll() as $row) {
            $this->assertSame((int) $areas[0]['area_id'], (int) $row['area_id'], 'table ' . $row['dinner_table_id'] . ' is in the default area');
            $this->assertSame(0, (int) $row['seats'], 'no seats invented');
            $this->assertSame('square', $row['shape']);
            $this->assertSame((int) $row['dinner_table_id'], (int) $row['sort'], 'the order it was made in');
        }
    }

    public function test_a_file_with_no_tables_still_gets_the_default_area_and_a_second_run_changes_nothing(): void
    {
        $this->db()->exec('DELETE FROM dinner_tables');
        $this->migrate();
        $db = $this->db();
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_table_areas')->fetchColumn());
        $snapshot = [
            $db->query('SELECT * FROM rpos_table_areas')->fetchAll(),
            $db->query('SELECT * FROM dinner_tables')->fetchAll(),
            $db->query('SELECT COUNT(*) FROM modules')->fetchColumn(),
            $db->query('SELECT COUNT(*) FROM permissions')->fetchColumn(),
        ];
        $this->assertSame([], $this->migrate(), 'a second run applies nothing');
        $this->assertSame([], rpos_migrate($this->db(), dirname(__DIR__) . '/migrations'), 'and again');
        $db = $this->db();
        $this->assertSame($snapshot, [
            $db->query('SELECT * FROM rpos_table_areas')->fetchAll(),
            $db->query('SELECT * FROM dinner_tables')->fetchAll(),
            $db->query('SELECT COUNT(*) FROM modules')->fetchColumn(),
            $db->query('SELECT COUNT(*) FROM permissions')->fetchColumn(),
        ]);
        // the parts a re-run of the file's own SQL could repeat are guarded: no second default area, no second row of a grant
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0074_table_areas.sql');
        $guarded = substr($sql, (int) strpos($sql, 'INSERT INTO "rpos_table_areas"'));
        $db->exec($guarded);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_table_areas')->fetchColumn(), 'the default area is made once');
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM modules WHERE module_id = 'kitchen'")->fetchColumn());
        $this->assertSame(3, (int) $db->query("SELECT COUNT(*) FROM permissions WHERE permission_id IN ('kitchen', 'tables_serve', 'tables_void')")->fetchColumn());
    }

    public function test_a_new_shop_started_after_the_migration_has_the_same(): void
    {
        $this->migrate();
        $db = $this->db();
        $db->exec("INSERT INTO rpos_table_areas (name, sort) VALUES ('Terrace', 1)");
        $db->exec("INSERT INTO dinner_tables (name, area_id, seats, shape, sort) VALUES ('Terrace 1', 2, 4, 'round', 1)");
        $this->assertSame('round', $db->query("SELECT shape FROM dinner_tables WHERE name = 'Terrace 1'")->fetchColumn());
        // a shape and a number of seats outside the design's are refused by the file itself
        foreach (["INSERT INTO dinner_tables (name, shape) VALUES ('x', 'hexagon')", "INSERT INTO dinner_tables (name, seats) VALUES ('y', -1)"] as $bad) {
            try {
                $db->exec($bad);
                $this->fail('refused: ' . $bad);
            } catch (PDOException $e) {
                $this->assertStringContainsString('CHECK constraint failed', $e->getMessage());
            }
        }
        // an area's name is unique among the ones in use; an archived one frees it
        try {
            $db->exec("INSERT INTO rpos_table_areas (name) VALUES ('terrace')");
            $this->fail('a duplicate area name');
        } catch (PDOException $e) {
            $this->assertStringContainsString('UNIQUE', $e->getMessage());
        }
        $db->exec("UPDATE rpos_table_areas SET deleted = 1 WHERE name = 'Terrace'");
        $db->exec("INSERT INTO rpos_table_areas (name) VALUES ('terrace')");
        $this->assertSame(3, (int) $db->query('SELECT COUNT(*) FROM rpos_table_areas')->fetchColumn());
    }

    public function test_the_sync_carries_the_new_fields(): void
    {
        // a shop with a paired device: the log is on before 0074, so the backfill of the old tables is logged for it
        $this->db()->exec('UPDATE rpos_sync_self SET enabled = 1 WHERE id = 1');
        $this->migrate();
        $db = $this->db();
        $log = $db->query("SELECT tbl, op, data FROM rpos_sync_log WHERE tbl IN ('dinner_tables', 'rpos_table_areas') ORDER BY seq")->fetchAll();
        $this->assertNotEmpty($log);
        $area = array_values(array_filter($log, static fn (array $r): bool => $r['tbl'] === 'rpos_table_areas'));
        $this->assertCount(1, $area, 'the default area is logged');
        $this->assertSame('I', $area[0]['op']);
        $this->assertSame(['area_id' => 1, 'name' => 'Main hall', 'sort' => 0, 'deleted' => 0], json_decode($area[0]['data'], true));
        $tables = array_values(array_filter($log, static fn (array $r): bool => $r['tbl'] === 'dinner_tables'));
        $this->assertCount(3, $tables, 'each old table is logged once, with its new fields');
        foreach ($tables as $entry) {
            $this->assertSame('U', $entry['op']);
            $data = json_decode($entry['data'], true);
            $this->assertSame(['dinner_table_id', 'name', 'status', 'deleted', 'area_id', 'seats', 'shape', 'sort'], array_keys($data));
            $this->assertSame(1, $data['area_id']);
            $this->assertSame('square', $data['shape']);
        }
        // a table made afterwards carries them too, and a change of one of the new fields alone is logged
        $db->exec("INSERT INTO dinner_tables (name, area_id, seats, shape, sort) VALUES ('Bar 1', 1, 2, 'long', 9)");
        $db->exec("UPDATE dinner_tables SET seats = 6 WHERE name = 'Bar 1'");
        $last = $db->query("SELECT op, data, cols FROM rpos_sync_log WHERE tbl = 'dinner_tables' ORDER BY seq DESC LIMIT 2")->fetchAll();
        $this->assertSame('U', $last[0]['op']);
        $this->assertSame('seats', $last[0]['cols']);
        $this->assertSame(6, json_decode($last[0]['data'], true)['seats']);
        $this->assertSame('I', $last[1]['op']);
        $this->assertSame('long', json_decode($last[1]['data'], true)['shape']);

        // each side's list names them: a device's entries are of the shape of 0074 (410 too_old for a file before it)
        $this->assertSame(74, Radiance\Sync\Tables::SHAPE_SINCE['dinner_tables']);
        $this->assertSame(74, Radiance\Sync\Tables::SHAPE_SINCE['rpos_table_areas']);
        $this->assertTrue(Radiance\Sync\Tables::synced('rpos_table_areas'));
        $this->assertSame(['config'], Radiance\Sync\Tables::WRITE_MODULES['rpos_table_areas']);
    }

    public function test_the_store_export_keeps_dinner_tables_in_the_importers_shape(): void
    {
        // Radiance Store's importer knows the four columns of MySQL: the floor's own columns stay out of that export
        $this->assertSame(['area_id', 'seats', 'shape', 'sort'], Sync_export::REDACTED_COLUMNS['dinner_tables']);
        $this->assertSame(['dinner_table_id', 'name', 'status', 'deleted'], array_keys((require dirname(__DIR__) . '/core/schema_map.php')['dinner_tables']['columns']), 'core/schema_map.php stays the MySQL shape');
        $this->assertArrayNotHasKey('rpos_table_areas', Sync_export::TABLES);
    }

    public function test_the_kitchen_module_and_the_three_grants_are_rows_given_to_nobody(): void
    {
        $this->db()->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'A', 'B', '', '', '', '', '', '', '', '', '')");
        $this->db()->exec("INSERT INTO employees (person_id, username, password, deleted) VALUES (1, 'owner1', 'x', 0)");
        $this->db()->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('sales', 1, 'home')");
        $this->migrate();
        $db = $this->db();
        $this->assertSame(['name_lang_key' => 'module_kitchen', 'desc_lang_key' => 'module_kitchen_desc', 'sort' => 75, 'module_id' => 'kitchen'],
            $db->query("SELECT name_lang_key, desc_lang_key, sort, module_id FROM modules WHERE module_id = 'kitchen'")->fetch());
        $this->assertSame(['kitchen' => 'kitchen', 'tables_serve' => 'sales', 'tables_void' => 'sales'],
            $db->query("SELECT permission_id, module_id FROM permissions WHERE permission_id IN ('kitchen', 'tables_serve', 'tables_void') ORDER BY permission_id")->fetchAll(PDO::FETCH_KEY_PAIR));
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM grants')->fetchColumn(), 'nobody was given anything');
    }
}

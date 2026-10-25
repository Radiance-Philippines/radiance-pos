<?php
use PHPUnit\Framework\TestCase;

/* modules/db on a real SQLite file: the owner's settings, transactions, batches, column checks, foreign keys. */
final class DbSqliteTest extends TestCase
{
    private string $file;
    private Db $db;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-dbtest-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('test', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE ospos_people (person_id INTEGER PRIMARY KEY, first_name TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE ospos_grants (permission_id TEXT NOT NULL, person_id INTEGER NOT NULL REFERENCES ospos_people (person_id), menu_group TEXT, PRIMARY KEY (permission_id, person_id))');
        $pdo->exec('CREATE TABLE ospos_items (item_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, unit_price INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE ospos_permissions (permission_id TEXT PRIMARY KEY, module_id TEXT NOT NULL, location_id INTEGER)');
        $pdo->exec('CREATE TABLE ospos_stock_locations (location_id INTEGER PRIMARY KEY, location_name TEXT, deleted INTEGER NOT NULL DEFAULT 0)');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    public function test_every_connection_has_the_owners_settings(): void
    {
        $pdo = $this->db->pdo();
        $this->assertSame('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(2, (int) $pdo->query('PRAGMA synchronous')->fetchColumn(), 'synchronous = FULL');
        $this->assertSame(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(1000, (int) $pdo->query('PRAGMA wal_autocheckpoint')->fetchColumn());
    }

    public function test_the_shops_mmap_setting_is_read_when_its_connection_opens_and_ignored_when_not_sensible(): void
    {
        foreach ([[null, 0], ['', 0], ['0', 0], ['-5', 0], ['1.5', 0], ['64MB', 0], ['abc', 0], ['2048', 0], ['99999', 0], [true, 0], [1.0, 0],
            ['1', 1048576], ['64', 67108864], [' 256 ', 268435456], [256, 268435456], ['2047', 2047 * 1048576]] as [$value, $bytes]) {
            $this->assertSame($bytes, Db::mmap_bytes($value), var_export($value, true));
        }
        $this->assertSame(0, (int) $this->db->pdo()->query('PRAGMA mmap_size')->fetchColumn(), 'off unless the shop sets it');
        $options = $this->db->pdo()->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('MAX_MMAP_SIZE=0', $options, true)) {
            $this->markTestSkipped('this SQLite was built without memory-mapped I/O');
        }
        foreach (['64' => 67108864, '-5' => 0, 'x' => 0] as $setting => $expected) {
            $db = Db::connect('mmap' . $expected, ['driver' => 'sqlite', 'path' => $this->file, 'mmap_mb' => (string) $setting]);
            $this->assertSame($expected, (int) $db->pdo()->query('PRAGMA mmap_size')->fetchColumn(), "SQLITE_MMAP_MB=$setting");
            $this->assertSame(2, (int) $db->pdo()->query('PRAGMA synchronous')->fetchColumn(), 'the owner\'s settings stay as they are');
        }
        // the live stream's reader never maps (it stays open for a long time)
        $live = Db::connect('mmap_live', ['driver' => 'sqlite', 'path' => $this->file, 'readonly' => true, 'mmap_mb' => '64']);
        $this->assertSame(0, (int) $live->pdo()->query('PRAGMA mmap_size')->fetchColumn());
        // config/database.php hands the .env value over as it is
        $saved = $GLOBALS['rpos_env'] ?? null;
        try {
            $databases = (static function (): array {
                $GLOBALS['rpos_env'] = ['SQLITE_MMAP_MB' => '128'];
                require dirname(__DIR__) . '/config/database.php';

                return $databases;
            })();
        } finally {
            $GLOBALS['rpos_env'] = $saved;
        }
        $this->assertSame('128', $databases['default']['mmap_mb']);
    }

    public function test_a_missing_shop_file_is_an_error_not_a_new_empty_database(): void
    {
        $this->expectException(RuntimeException::class);
        Db::connect('missing', ['driver' => 'sqlite', 'path' => $this->file . '.nope'])->pdo();
    }

    public function test_a_transaction_is_all_or_nothing(): void
    {
        $this->db->transaction(function (Db $db): void {
            $db->insert('items', ['name' => 'Biogesic', 'unit_price' => 650]);
        });
        try {
            $this->db->transaction(function (Db $db): void {
                $db->insert('items', ['name' => 'Neozep', 'unit_price' => 700]);
                throw new RuntimeException('cashier cancelled');
            });
        } catch (RuntimeException $e) {
        }
        $this->assertSame([['name' => 'Biogesic', 'unit_price' => 650]], $this->db->select('SELECT name, unit_price FROM {items}'));
    }

    public function test_money_is_stored_as_whole_centavos(): void
    {
        $id = $this->db->insert('items', ['name' => 'Ascorbic acid', 'unit_price' => 300]);
        $this->assertSame(300, $this->db->value('SELECT unit_price FROM {items} WHERE item_id = :id', ['id' => $id]));
        $this->assertSame(900, $this->db->value('SELECT SUM(unit_price) * 3 FROM {items}'));
    }

    public function test_a_column_that_does_not_exist_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->db->insert('items', ['name' => 'x', 'unit_price' => 1, 'is_admin' => 1]);
    }

    public function test_foreign_keys_are_enforced(): void
    {
        $this->expectException(PDOException::class);
        $this->db->insert('grants', ['permission_id' => 'sales', 'person_id' => 99]);
    }

    public function test_bulk_writes_commit_in_batches_and_a_failure_keeps_the_finished_batches(): void
    {
        $rows = (function () {
            for ($i = 1; $i <= 450; $i++) {
                yield ['name' => 'item ' . $i, 'unit_price' => $i === 450 ? null : $i];
            }
        })();
        try {
            $this->db->in_batches($rows, function (Db $db, array $row): void {
                $db->insert('items', $row);
            }, 200, 0);
            $this->fail('the NULL price should have stopped the batch');
        } catch (PDOException $e) {
        }
        // batches 1-200 and 201-400 are committed; 401-449 were rolled back with the failing row
        $this->assertSame(400, (int) $this->db->value('SELECT COUNT(*) FROM {items}'));
    }

    public function test_bulk_writes_are_not_allowed_inside_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        $this->db->transaction(function (Db $db): void {
            $db->in_batches([['name' => 'x', 'unit_price' => 1]], function (Db $d, array $row): void {
                $d->insert('items', $row);
            });
        });
    }

    public function test_module_grants_match_the_module_and_its_own_permissions_only(): void
    {
        $this->db->insert('people', ['person_id' => 1, 'first_name' => 'Ana']);
        foreach (['reports_sales' => 'reports', 'itemsx' => 'itemsx', 'expenses_categories' => 'expenses_categories'] as $permission => $module) {
            $this->db->insert('permissions', ['permission_id' => $permission, 'module_id' => $module]);
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 1]);
        }
        $this->db->insert('grants', ['permission_id' => 'items_gone', 'person_id' => 1]); // a permission that no longer exists
        $this->assertTrue(\Radiance\Grants::has_module($this->db, 1, 'reports'));
        $this->assertFalse(\Radiance\Grants::has_module($this->db, 1, 'items'), '"itemsx" and a vanished "items_gone" are not permissions of "items"');
        $this->assertFalse(\Radiance\Grants::has_module($this->db, 1, 'expenses'), 'the categories grant is not an Expenses grant (prefix "expenses_")');
        $this->assertTrue(\Radiance\Grants::has_module($this->db, 1, 'expenses_categories'));
        $this->assertFalse(\Radiance\Grants::has_module($this->db, 1, 'customers'));
        // an archived stock location's permission (#123: its grants are kept, for its reports) opens nothing
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'Old', 'deleted' => 1]);
        $this->db->insert('permissions', ['permission_id' => 'sales_Old', 'module_id' => 'sales', 'location_id' => 2]);
        $this->db->insert('grants', ['permission_id' => 'sales_Old', 'person_id' => 1]);
        $this->assertFalse(\Radiance\Grants::has_module($this->db, 1, 'sales'));
        $this->db->update('stock_locations', ['deleted' => 0], 'location_id = 2');
        $this->assertTrue(\Radiance\Grants::has_module($this->db, 1, 'sales'));
    }
}

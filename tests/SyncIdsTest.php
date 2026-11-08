<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Ids;

/*
 * The server's own ids while the sync is on (radiance-pos-apps#6, P2.4; docs/SYNC.md section 7; core/Sync/Ids,
 * Db::insert): once a device's rows are in a table, SQLite alone would give the browser's next sale an id inside that
 * device's block. With the sync on, a synced AUTOINCREMENT table's new row gets one more than the highest id below the
 * first block (and never an id used before); a table keyed by another row's id is left alone; with the sync off the
 * INSERT is SQLite's own. On a device's copy (node d) new ids go in d's block. Prefixed as the tests' shop is.
 */
final class SyncIdsTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-sync-ids-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('syncids', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE shop_sales (sale_id INTEGER PRIMARY KEY AUTOINCREMENT, sale_time TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE shop_customers (person_id INTEGER PRIMARY KEY, account_number TEXT)');
        $pdo->exec('CREATE TABLE shop_rpos_sync_self (id INTEGER PRIMARY KEY CHECK (id = 1), node INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec('INSERT INTO shop_rpos_sync_self (id, node, enabled) VALUES (1, 0, 0)');
        $pdo->exec('CREATE TABLE shop_rpos_sync_ids (tbl TEXT PRIMARY KEY, last INTEGER NOT NULL)');
        Ids::forget();
    }

    protected function tearDown(): void
    {
        $this->db = null;
        Ids::forget();
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    private function sale(): int
    {
        return $this->db->insert('sales', ['sale_time' => '2026-11-08 10:00:00']);
    }

    public function test_sync_off_the_insert_is_sqlites_own(): void
    {
        $this->assertSame(1, $this->sale());
        $this->db->pdo()->exec("INSERT INTO shop_sales (sale_id, sale_time) VALUES (10000000005, 'x')");
        $this->assertSame(10000000006, $this->sale(), 'without the sync, SQLite follows the highest id (why the sync must not leave it to SQLite)');
    }

    public function test_sync_on_new_ids_stay_below_the_devices_blocks(): void
    {
        $this->db->pdo()->exec('UPDATE shop_rpos_sync_self SET enabled = 1');
        Ids::forget();
        $this->assertSame(1, $this->sale());
        $this->assertSame(2, $this->sale());
        // device 1's and device 3's sales arrive
        $this->db->pdo()->exec("INSERT INTO shop_sales (sale_id, sale_time) VALUES (10000000001, 'x'), (30000000007, 'y')");
        $this->assertSame(3, $this->sale(), 'the browser\'s next sale is the shop\'s next, not inside a device\'s block');
        $this->assertSame(4, $this->sale());
        // an id used and gone is never given again (AUTOINCREMENT's promise)
        $this->db->pdo()->exec('DELETE FROM shop_sales WHERE sale_id = 4');
        $this->assertSame(5, $this->sale());
        // a row given its id keeps it; a table keyed by another row's id is left alone
        $this->assertSame(40, $this->db->insert('sales', ['sale_id' => 40, 'sale_time' => 'z']));
        $this->assertSame(41, $this->sale());
        $this->assertSame(10000000002, $this->db->insert('customers', ['person_id' => 10000000002, 'account_number' => 'A']));
        $this->assertSame([1, 2, 3, 5, 40, 41, 10000000001, 30000000007], array_map('intval', array_column($this->db->select('SELECT sale_id FROM {sales} ORDER BY sale_id'), 'sale_id')));
    }

    public function test_on_a_devices_copy_new_ids_go_in_its_block(): void
    {
        $this->db->pdo()->exec('UPDATE shop_rpos_sync_self SET enabled = 1, node = 2');
        Ids::forget();
        $this->db->pdo()->exec("INSERT INTO shop_sales (sale_id, sale_time) VALUES (17, 'server'), (30000000009, 'device 3')");
        $this->assertSame(20000000001, $this->sale());
        $this->assertSame(20000000002, $this->sale());
    }
}

<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tools/migrate.php';

final class MigrateTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-migrate-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = new PDO('sqlite:' . $this->file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_ospos_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_ospos_schema', gmdate('Y-m-d H:i:s')]);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function db(): PDO
    {
        return new PDO('sqlite:' . $this->file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function test_applies_every_later_migration_once_in_order(): void
    {
        $dir = dirname(__DIR__) . '/migrations';
        $later = array_slice(array_keys(rpos_migration_files($dir)), 1);
        $this->assertNotEmpty($later, 'there is at least 0002');
        $this->assertSame(['would apply ' . basename(rpos_migration_files($dir)[$later[0]], '.sql')], array_slice(rpos_migrate($this->db(), $dir, true), 0, 1));

        $lines = rpos_migrate($this->db(), $dir);
        $this->assertCount(count($later), $lines);
        $versions = array_map('intval', $this->db()->query('SELECT version FROM rpos_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(array_merge([1], $later), $versions);
        $this->assertSame(1, (int) $this->db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'rollup_dirty'")->fetchColumn());

        $this->assertSame([], rpos_migrate($this->db(), $dir), 'a second run applies nothing');
    }

    public function test_sc_pwd_vat_exemption_is_on_unless_the_shop_saved_it(): void
    {
        $dir = dirname(__DIR__) . '/migrations';
        rpos_migrate($this->db(), $dir);
        $this->assertSame(['1'], $this->db()->query("SELECT value FROM app_config WHERE key = 'sc_pwd_vat_exempt'")->fetchAll(PDO::FETCH_COLUMN));

        $saved = sys_get_temp_dir() . '/rpos-migrate-saved-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = new PDO('sqlite:' . $saved, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            $db->exec((string) file_get_contents($dir . '/0001_ospos_schema.sql'));
            $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_ospos_schema', gmdate('Y-m-d H:i:s')]);
            $db->exec("INSERT INTO app_config (key, value) VALUES ('sc_pwd_vat_exempt', '0')");
            rpos_migrate($db, $dir);
            $this->assertSame(['0'], $db->query("SELECT value FROM app_config WHERE key = 'sc_pwd_vat_exempt'")->fetchAll(PDO::FETCH_COLUMN), 'a shop that turned it off keeps it off');
        } finally {
            $db = null;
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($saved . $suffix);
            }
        }
    }

    public function test_0011_only_adds_indexes(): void
    {
        $dir = dirname(__DIR__) . '/migrations';
        $sql = (string) file_get_contents($dir . '/0011_indexes.sql');
        $statements = array_values(array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $sql)))));
        $this->assertCount(5, $statements);
        foreach ($statements as $statement) {
            $this->assertMatchesRegularExpression('/^CREATE INDEX IF NOT EXISTS "[a-z_]+" ON "[a-z_]+" \(/', $statement, 'additive: new indexes only');
        }
        rpos_migrate($this->db(), $dir);
        $indexes = $this->db()->query("SELECT name, tbl_name FROM sqlite_master WHERE type = 'index' AND name IN ('inventory__trans_items_trans_date', 'sales__employee_id_sale_time', 'notice_persons__person_id_notice_id', 'receivings_items__expiration', 'sales__suspended') ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['inventory__trans_items_trans_date' => 'inventory', 'notice_persons__person_id_notice_id' => 'notice_persons', 'receivings_items__expiration' => 'receivings_items',
            'sales__employee_id_sale_time' => 'sales', 'sales__suspended' => 'sales'], $indexes);
        // an index already there (built by hand ahead of a release) is left as it is
        $this->db()->exec($sql);
        $this->assertSame([], rpos_migrate($this->db(), $dir));
    }

    public function test_refuses_a_file_that_is_not_a_shop(): void
    {
        $other = sys_get_temp_dir() . '/rpos-migrate-other-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = new PDO('sqlite:' . $other, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE x (a INTEGER)');
        try {
            $this->expectException(DomainException::class);
            rpos_migrate($db, dirname(__DIR__) . '/migrations');
        } finally {
            @unlink($other);
        }
    }
}

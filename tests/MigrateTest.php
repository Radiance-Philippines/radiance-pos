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
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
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
            $db->exec((string) file_get_contents($dir . '/0001_schema.sql'));
            $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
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

    /** 0044 must not fail on grants whose employee or permission is gone (a closed account's file had two, 2026-11-18) */
    public function test_0044_drops_orphan_grants_before_it_places_the_menu(): void
    {
        $db = $this->db(); // foreign keys are off on a plain connection, as when the orphans were made
        $db->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_items', 'module_items_desc', 1, 'items'), ('module_config', 'module_config_desc', 2, 'config')");
        $db->exec("INSERT INTO permissions (permission_id, module_id) VALUES ('items', 'items'), ('config', 'config')");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'A', 'B', '', '', '', '', '', '', '', '', '')");
        $db->exec("INSERT INTO employees (username, password, person_id) VALUES ('a', 'x', 1)");
        $db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('items', 1, 'office'), ('config', 1, 'home'), ('items', 77, 'office'), ('gone', 1, 'home')");
        $db = null;
        $lines = rpos_migrate($this->db(), dirname(__DIR__) . '/migrations');
        $this->assertNotEmpty(preg_grep('/^applied 0044_menu_groups/', $lines), implode("\n", $lines));
        $rows = $this->db()->query('SELECT permission_id, person_id, menu_group FROM grants ORDER BY permission_id')->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([['config', 1, 'office'], ['items', 1, 'home']], array_map(static fn (array $r): array => [$r[0], (int) $r[1], $r[2]], $rows), 'orphans gone, the real grants placed');
    }

    /** 0073 (#390) puts only the Reports module's own grant on 'both'; its parts, other modules and a second run are left */
    public function test_0073_puts_the_reports_grant_on_both_and_nothing_else(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES ('module_items', 'module_items_desc', 1, 'items'), ('module_reports', 'module_reports_desc', 2, 'reports')");
        $db->exec("INSERT INTO permissions (permission_id, module_id) VALUES ('items', 'items'), ('reports', 'reports'), ('reports_sales', 'reports')");
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'A', 'B', '', '', '', '', '', '', '', '', '')");
        $db->exec("INSERT INTO employees (username, password, person_id) VALUES ('a', 'x', 1)");
        $db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('items', 1, 'home'), ('reports', 1, 'home'), ('reports_sales', 1, '--')");
        $db = null;
        $lines = rpos_migrate($this->db(), dirname(__DIR__) . '/migrations');
        $this->assertNotEmpty(preg_grep('/^applied 0073_reports_both/', $lines), implode("\n", $lines));
        $groups = static fn (PDO $db): array => $db->query('SELECT permission_id, menu_group FROM grants ORDER BY permission_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['items' => 'home', 'reports' => 'both', 'reports_sales' => '--'], $groups($this->db()));
        // a second run changes nothing, and a Reports grant set back is written again
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0073_reports_both.sql');
        $db = $this->db();
        $db->exec($sql);
        $this->assertSame(['items' => 'home', 'reports' => 'both', 'reports_sales' => '--'], $groups($db));
        $db->exec("UPDATE grants SET menu_group = 'office' WHERE permission_id = 'reports'");
        $db->exec($sql);
        $this->assertSame('both', $groups($db)['reports']);
    }

    public function test_0020_keeps_the_bir_days_and_marks_a_changed_day(): void
    {
        $dir = dirname(__DIR__) . '/migrations';
        $sql = (string) file_get_contents($dir . '/0020_bir_days.sql');
        $statements = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', (string) preg_replace('/^--.*$/m', '', $sql)))));
        foreach ($statements as $statement) {
            $this->assertMatchesRegularExpression('/^(CREATE TABLE IF NOT EXISTS "rpos_bir_[a-z]+"|CREATE TRIGGER IF NOT EXISTS "rpos_bir_dirty__[a-z_]+" AFTER |INSERT INTO "rpos_bir_dirty"|END)/', $statement, 'additive: new tables and triggers only');
        }
        $db = $this->db();
        rpos_migrate($db, $dir);
        $this->assertSame(['rpos_bir_days', 'rpos_bir_dirty', 'rpos_bir_meta'], $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'rpos\_bir\_d%' ESCAPE '\\' OR name = 'rpos_bir_meta' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
        // a shop's sale (here a suspended one, which the locks of 0014 leave editable) marks its day, and moving it marks both
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'A', 'B', '', '', '', '', '', '', '', '', '')");
        $db->exec("INSERT INTO employees (username, password, person_id) VALUES ('a', 'x', 1)");
        $db->exec("INSERT INTO sales (sale_time, employee_id, sale_id, sale_status) VALUES ('2026-07-01 10:00:00', 1, 5, 1)");
        $db->exec("UPDATE sales SET sale_time = '2026-07-03 10:00:00' WHERE sale_id = 5");
        $this->assertSame(['2026-07-01' => 2, '2026-07-03' => 1], array_map('intval', $db->query('SELECT day, n FROM rpos_bir_dirty ORDER BY day')->fetchAll(PDO::FETCH_KEY_PAIR)));
        $db->exec($sql);
        $this->assertSame([], rpos_migrate($db, $dir), 'once only');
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

    public function test_the_shops_sales_go_to_its_managers_only(): void
    {
        // #96 (migrations/0012): "See the whole shop's sales" to who holds Transactions (reports_sales) AND manages the
        // shop (a Settings or Employees permission); added, never anything taken away
        $db = $this->db();
        foreach (['home' => 1, 'reports' => 50, 'sales' => 70, 'employees' => 80, 'config' => 900] as $module => $sort) {
            $db->prepare('INSERT INTO modules (name_lang_key, desc_lang_key, sort, module_id) VALUES (?, ?, ?, ?)')->execute(['module_' . $module, 'module_' . $module . '_desc', $sort, $module]);
            $db->prepare('INSERT INTO permissions (permission_id, module_id) VALUES (?, ?)')->execute([$module, $module]);
        }
        foreach (['reports_sales', 'reports_items', 'sales_delete'] as $permission) {
            $db->prepare('INSERT INTO permissions (permission_id, module_id) VALUES (?, ?)')->execute([$permission, $permission === 'sales_delete' ? 'sales' : 'reports']);
        }
        $people = [
            1 => ['home', 'config', 'employees', 'reports', 'reports_sales', 'sales'],   // super
            2 => ['home', 'config', 'reports_sales'],                                    // Settings + Transactions
            3 => ['home', 'employees', 'reports', 'reports_sales', 'sales'],             // Employees + Transactions
            4 => ['home', 'reports', 'reports_sales', 'reports_items', 'sales', 'sales_delete'], // a cashier with the install's reports
            5 => ['home', 'config', 'employees', 'reports', 'reports_items'],            // manages, no Transactions
            6 => ['home', 'sales'],                                                      // a cashier
        ];
        foreach ($people as $id => $grants) {
            $db->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, 'X', '', '', '', '', '', '', '', '', '')")->execute([$id, 'P' . $id]);
            $db->prepare("INSERT INTO employees (username, password, person_id, hash_version, language, language_code) VALUES (?, 'x', ?, 2, '', '')")->execute(['user' . $id, $id]);
            foreach ($grants as $permission) {
                $db->prepare('INSERT INTO grants (permission_id, person_id, menu_group) VALUES (?, ?, ?)')->execute([$permission, $id, isset(array_flip(['home', 'config', 'employees', 'reports', 'sales'])[$permission]) ? 'home' : '--']);
            }
        }
        $before = $db->query('SELECT permission_id, person_id, menu_group FROM grants ORDER BY person_id, permission_id')->fetchAll(PDO::FETCH_ASSOC);

        rpos_migrate($db, dirname(__DIR__) . '/migrations');
        $holders = static fn (PDO $db): array => array_map('intval', $db->query("SELECT person_id FROM grants WHERE permission_id = 'reports_sales_all' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([1, 2, 3], $holders($db));
        $this->assertSame([['reports_sales_all', 'reports', null]], $db->query("SELECT permission_id, module_id, location_id FROM permissions WHERE permission_id = 'reports_sales_all'")->fetchAll(PDO::FETCH_NUM));
        $this->assertSame(['--'], array_values(array_unique($db->query("SELECT menu_group FROM grants WHERE permission_id = 'reports_sales_all'")->fetchAll(PDO::FETCH_COLUMN))));
        // #112 (migrations/0019): the Operations heatmap to who holds Transactions and the whole shop's sales (not the
        // cashier with the install's reports, person 4)
        $operations = static fn (PDO $db): array => array_map('intval', $db->query("SELECT person_id FROM grants WHERE permission_id = 'reports_operations' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([1, 2, 3], $operations($db));
        $this->assertSame([['reports_operations', 'reports', null]], $db->query("SELECT permission_id, module_id, location_id FROM permissions WHERE permission_id = 'reports_operations'")->fetchAll(PDO::FETCH_NUM));
        $this->assertSame(['--'], array_values(array_unique($db->query("SELECT menu_group FROM grants WHERE permission_id = 'reports_operations'")->fetchAll(PDO::FETCH_COLUMN))));
        // every grant there was is still there; a module's own grant on MENU_MAP's menu (migrations/0044, #177), the rest
        // unchanged
        $after = $db->query("SELECT permission_id, person_id, menu_group FROM grants WHERE permission_id NOT IN ('reports_sales_all', 'reports_operations', 'office') ORDER BY person_id, permission_id")->fetchAll(PDO::FETCH_ASSOC);
        $placed = array_map(static fn (array $g): array => ['menu_group' => Radiance\Grants::MENU_MAP[$g['permission_id']] ?? $g['menu_group']] + $g, $before);
        $this->assertSame(array_map(static fn (array $g): array => ['permission_id' => $g['permission_id'], 'person_id' => $g['person_id'], 'menu_group' => $g['menu_group']], $placed), $after);

        // once only: the files again add nothing (a person given it by hand, or a second run)
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0012_sales_all.sql'));
        $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0019_operations_report.sql'));
        $this->assertSame([1, 2, 3], $holders($db));
        $this->assertSame([1, 2, 3], $operations($db));
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM permissions WHERE permission_id = 'reports_sales_all'")->fetchColumn());
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM permissions WHERE permission_id = 'reports_operations'")->fetchColumn());
        $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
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

<?php
use PHPUnit\Framework\TestCase;
use RposConfig\Mesa;
use RposConfig\Saves;

/*
 * Settings > Table (Mesa)'s rules and writes (#392, T2; modules/config/lib/Mesa.php) on a real shop schema (migrations/0001
 * plus 0074's areas and table fields, a temporary SQLite file named shop_<table> as ConfigStoreTest does):
 * - a name is at most 30 characters (the column's varchar(30)), and not one an active table (area) has, case aside;
 *   seats a whole number 1 to 99; an area and a shape that exist;
 * - a table is archived, never deleted: with a sale on it (a RESTRICT foreign key) or without; its sale keeps pointing at it;
 *   a restore is refused while an active table has its name;
 * - an area with active tables, or the last area, is not archived; the order is moved one place at a time;
 * - the Table switch saved alone (Saves) leaves the tables as they are.
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/config/lib/Mesa.php';
require_once __DIR__ . '/../modules/config/lib/Saves.php';

final class MesaTest extends TestCase
{
    private string $file;
    private Db $db;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'config', 'rpos_config', 'rpos_mesa'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-mesatest-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('mesatest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        $pdo->exec(self::schema(DB_PREFIX));
        $pdo->exec("INSERT INTO shop_people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (1, 'Ana', '', '', '', '', '', '', '', '', '', '')");
        $pdo->exec("INSERT INTO shop_employees (username, password, person_id, deleted) VALUES ('ana', 'x', 1, 0)");
        $pdo->exec("INSERT INTO shop_rpos_table_areas (area_id, name, sort, deleted) VALUES (1, 'Main hall', 1, 0)");
        $pdo->exec("INSERT INTO shop_app_config (key, value) VALUES ('dinner_table_enable', '1')");
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    /** migrations/0001_schema.sql and the first part of 0074 (the areas table and the four columns; its sync triggers need the sync tables) with every table named <prefix><table> */
    private static function schema(string $prefix): string
    {
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql');
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $named = static fn (string $text): string => (string) preg_replace_callback('/"(' . implode('|', array_map('preg_quote', $tables)) . '|rpos_table_areas)"/', static fn (array $m): string => '"' . $prefix . $m[1] . '"', $text);
        $areas = (string) file_get_contents(__DIR__ . '/../migrations/0074_table_areas.sql');
        $areas = substr($areas, 0, (int) strpos($areas, 'DROP TRIGGER'));

        return $named($sql) . "\n" . $named($areas);
    }

    private function table(string $name, int $area = 1, int $seats = 4, string $shape = 'square'): int
    {
        return Mesa::save_table($this->db, null, ['name' => $name, 'area_id' => $area, 'seats' => $seats, 'shape' => $shape]);
    }

    private function active(): array
    {
        return array_column($this->db->select('SELECT dinner_table_id, name FROM {dinner_tables} WHERE deleted = 0 ORDER BY dinner_table_id'), 'name', 'dinner_table_id');
    }

    private function parse(array $post, ?int $except = null): array
    {
        return Mesa::parse_table($post, [1, 2], fn (string $name): bool => Mesa::table_name_taken($this->db, $name, $except));
    }

    public function test_a_table_name_is_required_30_characters_at_most_and_has_no_underscore(): void
    {
        $ok = ['name' => 'Mesa 1', 'area_id' => '1', 'seats' => '4', 'shape' => 'round'];
        $this->assertSame([], $this->parse($ok)['errors']);
        $this->assertSame([], $this->parse(['name' => str_repeat('a', 30)] + $ok)['errors'], '30 characters fit');
        $long = $this->parse(['name' => str_repeat('a', 31)] + $ok)['errors'];
        $this->assertSame('rpos_mesa_too_long', $long['name'][0]);
        $this->assertSame(['30'], $long['name'][1]);
        $this->assertSame('Use 30 characters or fewer.', \Radiance\Lang::line($long['name'][0], ...$long['name'][1]));
        $this->assertSame([], $this->parse(['name' => str_repeat('é', 30)] + $ok)['errors'], 'characters, not bytes');
        $this->assertSame('rpos_mesa_required', $this->parse(['name' => '   '] + $ok)['errors']['name'][0]);
        $this->assertSame('rpos_mesa_invalid_chars', $this->parse(['name' => 'Mesa_1'] + $ok)['errors']['name'][0]);
    }

    public function test_a_duplicate_name_is_refused_case_aside_but_a_table_may_keep_its_own(): void
    {
        $id = $this->table('Mesa 1');
        $this->table('Mesa 2');
        $post = ['name' => 'mesa 1', 'area_id' => '1', 'seats' => '4', 'shape' => 'square'];
        $errors = $this->parse($post)['errors'];
        $this->assertSame('rpos_mesa_duplicate', $errors['name'][0]);
        $this->assertSame('A Mesa named mesa 1 is there already.', \Radiance\Lang::line($errors['name'][0], ...$errors['name'][1]));
        $this->assertSame([], $this->parse(['name' => 'Mesa 1'] + $post, $id)['errors'], 'its own name');
        $this->assertSame('rpos_mesa_duplicate', $this->parse(['name' => 'Mesa 2'] + $post, $id)['errors']['name'][0], "another's name");
        // an archived table's name is free again
        Mesa::archive_tables($this->db, [$id]);
        $this->assertSame([], $this->parse(['name' => 'MESA 1'] + $post)['errors']);
    }

    public function test_seats_area_and_shape_must_be_real(): void
    {
        $base = ['name' => 'Mesa 1', 'area_id' => '1', 'seats' => '4', 'shape' => 'long'];
        foreach (['0', '100', '-1', '1.5', 'abc', '', '0004x'] as $seats) {
            $this->assertSame('rpos_mesa_seats_range', $this->parse(['seats' => $seats] + $base)['errors']['seats'][0], 'seats ' . $seats);
        }
        foreach (['1', '4', '99'] as $seats) {
            $this->assertArrayNotHasKey('seats', $this->parse(['seats' => $seats] + $base)['errors'], 'seats ' . $seats);
        }
        $this->assertSame('rpos_mesa_area_choose', $this->parse(['area_id' => '9'] + $base)['errors']['area_id'][0], 'an area that is not there');
        $this->assertSame('rpos_mesa_area_choose', $this->parse(['area_id' => ''] + $base)['errors']['area_id'][0]);
        $this->assertSame('rpos_mesa_shape_choose', $this->parse(['shape' => 'hexagon'] + $base)['errors']['shape'][0]);
        $this->assertSame([], $this->parse($base)['errors']);
    }

    public function test_an_area_name_has_the_same_rules(): void
    {
        $taken = fn (string $name): bool => Mesa::area_name_taken($this->db, $name);
        $this->assertSame('rpos_mesa_area_required', Mesa::parse_area(['name' => ' '], $taken)['errors']['name'][0]);
        $this->assertSame([], Mesa::parse_area(['name' => str_repeat('x', 30)], $taken)['errors']);
        $this->assertSame('rpos_mesa_too_long', Mesa::parse_area(['name' => str_repeat('x', 31)], $taken)['errors']['name'][0]);
        $this->assertSame('rpos_mesa_area_duplicate', Mesa::parse_area(['name' => 'MAIN HALL'], $taken)['errors']['name'][0]);
        $this->assertSame([], Mesa::parse_area(['name' => 'Main hall'], fn (string $n): bool => Mesa::area_name_taken($this->db, $n, 1))['errors'], 'its own name');
    }

    public function test_tables_go_last_in_their_area_and_a_changed_area_puts_one_last_in_the_new_one(): void
    {
        $terrace = Mesa::save_area($this->db, null, 'Terrace');
        $a = $this->table('A');
        $b = $this->table('B');
        $c = $this->table('C', $terrace);
        $this->assertSame([1, 2], [Mesa::table($this->db, $a)['sort'], Mesa::table($this->db, $b)['sort']]);
        $this->assertSame(1, Mesa::table($this->db, $c)['sort']);
        Mesa::save_table($this->db, $a, ['name' => 'A2', 'area_id' => $terrace, 'seats' => 6, 'shape' => 'round']);
        $moved = Mesa::table($this->db, $a);
        $this->assertSame(['A2', $terrace, 6, 'round', 2], [$moved['name'], $moved['area_id'], $moved['seats'], $moved['shape'], $moved['sort']]);
        Mesa::save_table($this->db, $b, ['name' => 'B', 'area_id' => 1, 'seats' => 2, 'shape' => 'long']);
        $this->assertSame(2, Mesa::table($this->db, $b)['sort'], 'same area: its place kept');
        $this->assertSame(1, Mesa::move_tables($this->db, [$b, $c, 999], 1), 'B is there already, C moves, 999 is not a table');
    }

    public function test_a_table_with_sales_is_archived_never_deleted_and_its_sale_keeps_it(): void
    {
        $with = $this->table('Mesa 1');
        $without = $this->table('Mesa 2');
        $this->db->pdo()->exec("INSERT INTO shop_sales (sale_id, employee_id, dinner_table_id, sale_status) VALUES (10, 1, $with, 0)");
        $this->assertSame(1, Mesa::sales($this->db, $with));
        $this->assertSame(0, Mesa::sales($this->db, $without));
        $this->assertSame(2, Mesa::archive_tables($this->db, [$with, $without, 12345]));
        foreach ([$with, $without] as $id) {
            $this->assertSame(1, Mesa::table($this->db, $id)['deleted'], 'archived, the row is still there');
        }
        $this->assertSame(0, Mesa::archive_tables($this->db, [$with]), 'archiving twice changes nothing');
        $this->assertSame($with, (int) $this->db->value('SELECT dinner_table_id FROM {sales} WHERE sale_id = 10'), 'the sale still names its table');
        $this->assertSame([], $this->active());
        // and the database itself refuses a delete while a sale names the table
        $this->db->pdo()->exec('PRAGMA foreign_keys = ON');
        $this->expectException(PDOException::class);
        $this->db->pdo()->exec("DELETE FROM shop_dinner_tables WHERE dinner_table_id = $with");
    }

    public function test_a_restore_is_refused_while_an_active_table_has_the_name_or_its_area_is_archived(): void
    {
        $terrace = Mesa::save_area($this->db, null, 'Terrace');
        $a = $this->table('Mesa 1');
        $b = $this->table('Mesa 3', $terrace);
        Mesa::archive_tables($this->db, [$a, $b]);
        $this->table('mesa 1');
        Mesa::archive_area($this->db, $terrace);
        $result = Mesa::restore_tables($this->db, [$a, $b]);
        $this->assertSame(['restored' => 0, 'refused' => ['Mesa 1', 'Mesa 3']], $result);
        Mesa::restore_area($this->db, $terrace);
        $this->assertSame(['restored' => 1, 'refused' => ['Mesa 1']], Mesa::restore_tables($this->db, [$a, $b]));
        $this->assertContains('Mesa 3', $this->active());
    }

    public function test_an_area_with_tables_or_the_last_area_is_not_archived(): void
    {
        $terrace = Mesa::save_area($this->db, null, 'Terrace');
        $table = $this->table('Mesa 1');
        try {
            Mesa::archive_area($this->db, 1);
            $this->fail('Main hall has a table');
        } catch (DomainException $e) {
            $this->assertSame('tables', $e->getMessage());
        }
        $this->assertSame('Terrace', Mesa::archive_area($this->db, $terrace), 'empty: archived');
        $this->assertSame(1, Mesa::area($this->db, $terrace)['deleted'], 'kept, never deleted');
        Mesa::archive_tables($this->db, [$table]);
        try {
            Mesa::archive_area($this->db, 1);
            $this->fail('the last area stays');
        } catch (DomainException $e) {
            $this->assertSame('last', $e->getMessage());
        }
        // a name taken meanwhile keeps an archived area from coming back
        Mesa::save_area($this->db, null, 'terrace');
        try {
            Mesa::restore_area($this->db, $terrace);
            $this->fail('the name is taken');
        } catch (DomainException $e) {
            $this->assertSame('taken', $e->getMessage());
        }
    }

    public function test_the_areas_order_moves_one_place_at_a_time_and_a_new_area_goes_last(): void
    {
        $b = Mesa::save_area($this->db, null, 'Terrace');
        $c = Mesa::save_area($this->db, null, 'Bar');
        $names = fn (): array => array_column(Mesa::areas($this->db), 'name');
        $this->assertSame(['Main hall', 'Terrace', 'Bar'], $names());
        $this->assertTrue(Mesa::move_area($this->db, $c, -1));
        $this->assertSame(['Main hall', 'Bar', 'Terrace'], $names());
        $this->assertFalse(Mesa::move_area($this->db, 1, -1), 'the first does not go earlier');
        $this->assertFalse(Mesa::move_area($this->db, $b, 1), 'the last does not go later');
        $this->assertTrue(Mesa::move_area($this->db, 1, 1));
        $this->assertSame(['Bar', 'Main hall', 'Terrace'], $names());
        $this->assertSame([1, 2, 3], array_column(Mesa::areas($this->db), 'sort'), 'written 1..n');
        $this->assertSame('Pub', Mesa::area($this->db, Mesa::save_area($this->db, $c, 'Pub'))['name'], 'renamed');
    }

    public function test_the_switch_saved_alone_leaves_the_tables_and_the_old_name_rows_still_work(): void
    {
        $a = $this->table('Mesa 1', 1, 4);
        $b = $this->table('Mesa 2', 1, 6, 'round');
        $off = Saves::save($this->db, 'table', [], 0);
        $this->assertFalse($off['enabled']);
        $this->assertSame('0', $this->db->value("SELECT value FROM {app_config} WHERE key = 'dinner_table_enable'"));
        $this->assertSame([$a => 'Mesa 1', $b => 'Mesa 2'], $this->active(), 'nothing archived');
        $on = Saves::save($this->db, 'table', ['dinner_table_enable' => '1'], 0);
        $this->assertTrue($on['enabled']);
        $this->assertSame([$a => 'Mesa 1', $b => 'Mesa 2'], $this->active());
        $this->assertSame([6, 'round'], [Mesa::table($this->db, $b)['seats'], Mesa::table($this->db, $b)['shape']], 'seats and shape untouched');
    }
}

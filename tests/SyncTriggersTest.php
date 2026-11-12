<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Devices;
use Radiance\Sync\Tables;
use Radiance\Sync\Triggers;

/*
 * The sync's log (radiance-pos-apps#6, P2.4; docs/SYNC.md section 6; migrations/0041, core/Sync/Triggers, Tables): the
 * migration's triggers are exactly what the generator writes from the schema (so a later migration that adds a column
 * or a table must write them again), every table is either synced or skipped for a reason, and on a shop file they log
 * as the design says: nothing until the sync is on; an insert, an update (only the columns that changed; an update that
 * changes nothing, nothing) and a delete; the balance's delta; never a password or a credential; who and when from
 * rpos_sync_ctx while a batch from elsewhere is applied; the hybrid clock never going back.
 */
final class SyncTriggersTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../migrations';

    private static function shop(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (glob(self::MIGRATIONS . '/[0-9][0-9][0-9][0-9]_*.sql') as $file) {
            $pdo->exec((string) file_get_contents($file));
        }

        return $pdo;
    }

    /** @return list<array<string, mixed>> */
    private static function log(PDO $pdo): array
    {
        return $pdo->query('SELECT * FROM rpos_sync_log ORDER BY seq')->fetchAll();
    }

    public function test_the_migration_holds_the_triggers_the_schema_gives(): void
    {
        $text = (string) file_get_contents(self::MIGRATIONS . '/0041_device_sync.sql');
        $this->assertStringContainsString(Triggers::MARK, $text);
        $this->assertSame(Triggers::migration($text, Triggers::schema(self::MIGRATIONS)), $text, 'run php tools/sync-triggers.php after a migration that changes a synced table');
    }

    public function test_every_table_is_synced_or_skipped_for_a_reason(): void
    {
        $pdo = self::shop();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $triggers = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos_sync__%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $has = in_array('rpos_sync__' . $table . '__i', $triggers, true) && in_array('rpos_sync__' . $table . '__u', $triggers, true) && in_array('rpos_sync__' . $table . '__d', $triggers, true);
            $this->assertSame(Tables::synced($table), $has, $table);
        }
        foreach (array_merge(array_keys(Tables::SKIP), array_keys(Tables::DELTA), Tables::ONLINE_ONLY, Tables::INSERT_ONLY, Tables::SALES_FAMILY, Tables::COPY_EMPTY, array_keys(Tables::WRITE_MODULES)) as $table) {
            // a table listed before the migration that makes it (Tables::LATER) is skipped until it lands
            if (isset(Tables::LATER[$table]) && !in_array($table, $tables, true)) {
                continue;
            }
            $this->assertContains($table, $tables, $table . ' is a table of the shop file');
        }
        foreach (Tables::DELTA as $table => $column) {
            $this->assertTrue(Tables::synced($table));
            $this->assertContains($column, array_column($pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(), 'name'));
        }
        require_once __DIR__ . '/../modules/radiance_sync/Sync_export.php';
        $this->assertSame(Sync_export::SECRET_CONFIG_KEYS, Tables::SECRET_CONFIG_KEYS, 'the same credentials as the Store bridge keeps back');
    }

    public function test_nothing_is_logged_until_the_sync_is_on(): void
    {
        $pdo = self::shop();
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('company', 'Lipa Pharmacy')");
        $this->assertSame([], self::log($pdo));
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("UPDATE app_config SET value = 'Lipa Drug' WHERE key = 'company'");
        $this->assertCount(1, self::log($pdo));
    }

    public function test_insert_update_delete_and_the_delta(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO items (item_id, name, category, cost_price, unit_price, allow_alt_description, is_serialized) VALUES (5, 'Biogesic', 'Medicine', 400, 650, 0, 0)");
        $pdo->exec('INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (2, \'Mandalagan\', 0)');
        $pdo->exec('INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (5, 2, 10000)');
        $pdo->exec('UPDATE items SET unit_price = 700 WHERE item_id = 5');
        $pdo->exec('UPDATE items SET unit_price = 700 WHERE item_id = 5');
        $pdo->exec('UPDATE item_quantities SET quantity = 8000 WHERE item_id = 5 AND location_id = 2');
        $pdo->exec('DELETE FROM item_quantities WHERE item_id = 5 AND location_id = 2');
        $log = self::log($pdo);
        $this->assertSame(['items I', 'stock_locations I', 'item_quantities I', 'items U', 'item_quantities U', 'item_quantities D'], array_map(static fn (array $e): string => $e['tbl'] . ' ' . $e['op'], $log), 'an update that changes nothing logs nothing');
        $this->assertSame('[5]', $log[0]['pk']);
        $item = json_decode($log[0]['data'], true);
        $this->assertSame(['Biogesic', 650, 5], [$item['name'], $item['unit_price'], $item['item_id']]);
        $this->assertNull($log[0]['cols']);
        $this->assertSame(['[5]', 'unit_price'], [$log[3]['pk'], $log[3]['cols']]);
        $this->assertSame(700, json_decode($log[3]['data'], true)['unit_price']);
        $this->assertSame('[5,2]', $log[2]['pk']);
        $this->assertSame(['quantity' => 10000], json_decode($log[2]['delta'], true));
        $this->assertSame(['quantity' => -2000], json_decode($log[4]['delta'], true), 'a balance goes as its change');
        $this->assertSame([null, null, null], [$log[5]['data'], $log[5]['cols'], $log[5]['delta']]);
        foreach ($log as $e) {
            $this->assertSame(0, (int) $e['origin'], 'the server\'s own changes are origin 0');
            $this->assertNull($e['origin_seq']);
        }
        $hlcs = array_map('intval', array_column($log, 'hlc'));
        $sorted = $hlcs;
        sort($sorted);
        $this->assertSame($sorted, $hlcs);
        $this->assertSame(count($hlcs), count(array_unique($hlcs)), 'the clock never repeats');
        $this->assertEqualsWithDelta(time() * 1000000, $hlcs[0], 120 * 1000000);
    }

    public function test_no_password_and_no_credential_is_ever_logged(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (7, 'Ana', 'Reyes', '', '', '', '', '', '', '', '', '')");
        $pdo->exec("INSERT INTO employees (username, password, person_id, deleted, hash_version) VALUES ('ana', 'secret-hash', 7, 0, 2)");
        $pdo->exec("UPDATE employees SET password = 'other-hash' WHERE person_id = 7");
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('smtp_pass', 'mail-secret')");
        $pdo->exec("UPDATE app_config SET value = 'mail-secret-2' WHERE key = 'smtp_pass'");
        $pdo->exec("DELETE FROM app_config WHERE key = 'smtp_pass'");
        $text = json_encode(self::log($pdo));
        foreach (['secret-hash', 'other-hash', 'mail-secret', 'smtp_pass', 'hash_version'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertSame(['people I', 'employees I'], array_map(static fn (array $e): string => $e['tbl'] . ' ' . $e['op'], self::log($pdo)), 'a password changed is no change to sync');
    }

    public function test_a_batch_from_elsewhere_is_logged_as_its_own(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec('INSERT INTO rpos_sync_ctx (id, origin, origin_seq, hlc) VALUES (1, 3, 812, 1762581600123000)');
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('company', 'Lipa Pharmacy')");
        $pdo->exec('DELETE FROM rpos_sync_ctx');
        $pdo->exec("UPDATE app_config SET value = 'Lipa Drug' WHERE key = 'company'");
        $log = self::log($pdo);
        $this->assertSame([3, 812, 1762581600123000], [(int) $log[0]['origin'], (int) $log[0]['origin_seq'], (int) $log[0]['hlc']]);
        $this->assertSame([0, null], [(int) $log[1]['origin'], $log[1]['origin_seq']]);
        $this->assertGreaterThan(1762581600123000, (int) $log[1]['hlc']);
        // a device's file: its own changes are its node's
        $pdo->exec('UPDATE rpos_sync_self SET node = 4');
        $pdo->exec("UPDATE app_config SET value = 'Lipa Drugstore' WHERE key = 'company'");
        $this->assertSame(4, (int) self::log($pdo)[2]['origin']);
    }

    public function test_the_clock_moves_past_a_later_entry_seen(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $ahead = (time() + 3600) * 1000000;
        $pdo->exec('INSERT INTO rpos_sync_ctx (id, origin, origin_seq, hlc) VALUES (1, 2, 1, ' . $ahead . ')');
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('a', '1')");
        $pdo->exec('DELETE FROM rpos_sync_ctx');
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('b', '1')");
        $this->assertSame($ahead + 1, (int) self::log($pdo)[1]['hlc'], 'a hybrid clock: never behind what it has seen');
    }

    /**
     * After every migration, each synced table's three triggers are exactly what the generator writes from the schema
     * the migrations leave (0041's for most tables; 0043's for rpos_cash_moves, which 0042 made, and rpos_cash_shifts,
     * which 0042 gave last_sale_id): a later migration that changes a synced table must write its triggers again
     */
    public function test_after_every_migration_each_tables_triggers_are_the_generators(): void
    {
        $migrated = self::shop();
        $fresh = self::shop();
        foreach ($fresh->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos\\_sync\\_\\_%' ESCAPE '\\'")->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $fresh->exec('DROP TRIGGER "' . $name . '"');
        }
        $fresh->exec(Triggers::sql($fresh));
        $sql = static fn (PDO $pdo): array => array_column($pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos\\_sync\\_\\_%' ESCAPE '\\' ORDER BY name")->fetchAll(), 'sql', 'name');
        $want = $sql($fresh);
        $have = $sql($migrated);
        $this->assertSame(array_keys($want), array_keys($have), 'the same triggers');
        foreach ($want as $name => $text) {
            $this->assertSame($text, $have[$name], $name . ': write the table\'s triggers again (php tools/sync-triggers.php --tables=...)');
        }
        // 0042's column travels with its shift's row (decided 2026-11-08: a shift is its device's, DESIGN section 8)
        $this->assertStringContainsString("'last_sale_id', NEW.\"last_sale_id\"", $have['rpos_sync__rpos_cash_shifts__u']);
        $this->assertArrayHasKey('rpos_sync__rpos_cash_moves__i', $have);
    }

    /** @return array<string, string> name => SQL of every trigger of the file, by name */
    private static function triggers(PDO $pdo): array
    {
        return array_column($pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' ORDER BY name")->fetchAll(), 'sql', 'name');
    }

    /** @return array{0: int, 1: int, 2: int} the log's entries, its last seq and its sqlite_sequence */
    private static function log_marks(PDO $pdo): array
    {
        return [
            (int) $pdo->query('SELECT COUNT(*) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query('SELECT coalesce(max(seq), 0) FROM rpos_sync_log')->fetchColumn(),
            (int) $pdo->query("SELECT coalesce(max(seq), 0) FROM sqlite_sequence WHERE name = 'rpos_sync_log'")->fetchColumn(),
        ];
    }

    /** @param callable(): mixed $work */
    private static function locked(PDO $pdo, callable $work): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        $out = $work();
        $pdo->exec('COMMIT');

        return $out;
    }

    /**
     * #330, batch 2: the triggers only while a device is paired. drop() takes out every rpos_sync__* trigger and nothing
     * else (the sale locks, the BIR and roll-up triggers stay), never touches the log or its sequence, and moves the
     * epoch on; create() makes them again from the file's schema: byte for byte what the migrations wrote (the one
     * place the trigger text comes from); each a second time changes nothing
     */
    public function test_drop_and_create_take_out_and_make_exactly_the_migrations_triggers(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO app_config (key, value) VALUES ('company', 'Lipa Pharmacy')");
        $pdo->exec("UPDATE app_config SET value = 'Lipa Drug' WHERE key = 'company'");
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 0');
        $migrated = self::triggers($pdo);
        $sync = array_filter($migrated, static fn (string $name): bool => str_starts_with($name, Triggers::NAME), ARRAY_FILTER_USE_KEY);
        $others = array_diff_key($migrated, $sync);
        $this->assertGreaterThan(200, count($sync));
        $this->assertNotEmpty($others, 'the shop has other triggers (the sale locks, the BIR days)');
        $this->assertSame(3 * count(Triggers::tables($pdo)), count($sync), 'three per synced table');
        $this->assertSame([], Triggers::missing($pdo));
        $marks = self::log_marks($pdo);
        $this->assertSame([2, 2, 2], $marks);
        $this->assertSame(['epoch' => 1, 'present' => true], array_intersect_key(Triggers::state($pdo), ['epoch' => 1, 'present' => 1]), '0052 starts at the first epoch, with the triggers');

        $this->assertTrue(self::locked($pdo, static fn (): bool => Triggers::drop($pdo, '', 1762900000)));
        $this->assertSame($others, self::triggers($pdo), 'only the sync\'s triggers are taken out');
        $this->assertSame([], Triggers::present($pdo));
        $this->assertSame($marks, self::log_marks($pdo), 'the log and its sequence are not touched');
        $this->assertSame(['epoch' => 2, 'present' => false, 'changed_at' => 1762900000], Triggers::state($pdo));
        $this->assertFalse(self::locked($pdo, static fn (): bool => Triggers::drop($pdo)), 'nothing more to take out');
        $this->assertSame(2, Triggers::epoch($pdo));

        $this->assertTrue(self::locked($pdo, static fn (): bool => Triggers::create($pdo, '', 1762900060)));
        $this->assertSame($migrated, self::triggers($pdo), 'made again: the migrations\' own text, every one');
        $this->assertSame(['epoch' => 3, 'present' => true, 'changed_at' => 1762900060], Triggers::state($pdo));
        $this->assertFalse(self::locked($pdo, static fn (): bool => Triggers::create($pdo)), 'nothing missing');
        $this->assertSame(3, Triggers::epoch($pdo));
        $this->assertSame($marks, self::log_marks($pdo));
        // the log goes on from its sequence: never a seq given twice
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("UPDATE app_config SET value = 'Lipa Drugstore' WHERE key = 'company'");
        $this->assertSame([3, 3, 3], self::log_marks($pdo));
    }

    /** One table's trigger missing (a later migration's DROP): create() makes that table's, the others stay as they are */
    public function test_create_makes_only_what_is_missing(): void
    {
        $pdo = self::shop();
        $before = self::triggers($pdo);
        $pdo->exec('DROP TRIGGER "rpos_sync__items__u"');
        $this->assertSame(['items'], Triggers::missing($pdo));
        $this->assertTrue(self::locked($pdo, static fn (): bool => Triggers::create($pdo)));
        $this->assertSame($before, self::triggers($pdo));
        $this->assertSame(2, Triggers::epoch($pdo), 'a change of the set: the epoch moves on');
    }

    /**
     * settle() follows the paired devices (Devices::paired: not revoked): none paired, every trigger out; one paired, every
     * one in; two paired and one unpaired, they stay
     */
    public function test_settle_follows_the_paired_devices(): void
    {
        $pdo = self::shop();
        $device = static fn (int $id, ?string $revoked) => $pdo->prepare("INSERT INTO rpos_devices (device_id, public_key, unlock_key, paired_at, revoked_at) VALUES (?, 'k', 'u', '2026-11-12 09:00:00', ?)")->execute([$id, $revoked]);
        $this->assertSame(0, Devices::paired($pdo));
        $this->assertSame('dropped', self::locked($pdo, static fn (): ?string => Triggers::settle($pdo)));
        $this->assertSame(null, self::locked($pdo, static fn (): ?string => Triggers::settle($pdo)), 'settled: nothing changes');
        $device(1, '2026-11-12 10:00:00');
        $this->assertSame(null, self::locked($pdo, static fn (): ?string => Triggers::settle($pdo)), 'an unpaired device is no device');
        $this->assertSame([], Triggers::present($pdo));
        $device(2, null);
        $device(3, null);
        $this->assertSame(2, Devices::paired($pdo));
        $this->assertSame('made', self::locked($pdo, static fn (): ?string => Triggers::settle($pdo)));
        $this->assertSame([], Triggers::missing($pdo));
        $pdo->exec("UPDATE rpos_devices SET revoked_at = '2026-11-12 11:00:00' WHERE device_id = 2");
        $this->assertSame(null, self::locked($pdo, static fn (): ?string => Triggers::settle($pdo)), 'one of two unpaired: they stay');
        $this->assertSame([], Triggers::missing($pdo));
        $this->assertSame(['epoch' => 3, 'present' => true], array_intersect_key(Triggers::state($pdo), ['epoch' => 1, 'present' => 1]));
    }

    /** A drawer move and a shift's last sale are logged once the sync is on (0042's table and column, 0043's triggers) */
    public function test_a_drawer_move_and_a_shifts_last_sale_are_logged(): void
    {
        $pdo = self::shop();
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1');
        $pdo->exec("INSERT INTO rpos_cash_moves (move_id, cashup_id, direction, amount, reason, note, person_id, created_at) VALUES (5, 3, 'in', 50000, 'fund', '', 2, '2026-11-08 08:00:00')");
        $pdo->exec("INSERT INTO rpos_cash_shifts (cashup_id, opened_at, location_id) VALUES (3, '2026-11-08 08:00:00', 1)");
        $pdo->exec('UPDATE rpos_cash_shifts SET last_sale_id = 77 WHERE cashup_id = 3');
        $log = self::log($pdo);
        $this->assertSame(['rpos_cash_moves I', 'rpos_cash_shifts I', 'rpos_cash_shifts U'], array_map(static fn (array $e): string => $e['tbl'] . ' ' . $e['op'], $log));
        $this->assertSame(['direction' => 'in', 'amount' => 50000], array_intersect_key(json_decode($log[0]['data'], true), ['amount' => 1, 'direction' => 1]));
        $this->assertSame(['last_sale_id', 77], [$log[2]['cols'], json_decode($log[2]['data'], true)['last_sale_id']]);
    }
}

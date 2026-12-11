<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Apply;
use Radiance\Sync\Copy;
use Radiance\Sync\Devices;
use Radiance\Sync\Ids;
use Radiance\Sync\Prune;
use Radiance\Sync\Pull;
use Radiance\Sync\Push;
use Radiance\Sync\Refused;
use Radiance\Sync\Tables;
use Radiance\Sync\Triggers;

/*
 * The sync's rules the POS v3 web session's review asked for before any PC pairs (radiance-pos-apps#6, P2.4 and P2.5;
 * the owner's "Ayusin muna, saka i-release", 2026-11-08), on a real shop file (migrations/0001 and the later ones, the
 * tests' shop_ prefix):
 * - a signature header is strict base64 (one spelling per signature);
 * - a person's token: minted at the online sign-in, good on its own device only, for its own person, while it lasts
 *   (an entry made while it was good is taken later), never for a deleted employee or an unpaired device; each entry's
 *   person holds a grant for the table it writes;
 * - history is never written over: a new row of an insert-only table only of the device's own, never merged into a row
 *   that is there; no change of a key's columns;
 * - the copies: answered again while recent, at most one per device in 10 minutes and ten per shop in an hour, none past
 *   the cap on the shop's disk (nothing deleted for it); a killed copy's leftovers cleaned, a whole gzip never;
 * - the log pruned of what every device has pulled and no copy needs (older than 30 days), at most once an hour; the
 *   shop's last device unpaired turns the sync off;
 * - a later migration's DROP and CREATE of a table's triggers (tools/sync-triggers.php --tables).
 */
final class SyncReviewTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;
    /** @var list<string> */
    private array $dirs = [];

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-sync-review-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('syncreview', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', Triggers::head((string) file_get_contents(__DIR__ . '/../migrations/0041_device_sync.sql'))));
        $person = static fn (string $first, string $last): array => ['first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([[1, 'Olivia', 'Owner'], [2, 'Rose', 'Manager'], [3, 'Carla', 'Cruz']] as [$id, $first, $last]) {
            $db->insert('people', ['person_id' => $id] + $person($first, $last));
            $db->insert('employees', ['person_id' => $id, 'username' => strtolower($first), 'password' => 'x', 'deleted' => 0]);
        }
        $db->insert('stock_locations', ['location_id' => 1, 'location_name' => 'stock', 'deleted' => 0]);
        foreach (['sales', 'taxes', 'employees', 'items'] as $module) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => 1, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
        }
        // Carla sells; Olivia, the owner, holds Employees too
        $db->insert('grants', ['permission_id' => 'sales', 'person_id' => 3, 'menu_group' => 'home']);
        foreach (['sales', 'employees'] as $permission) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => 1, 'menu_group' => 'home']);
        }
        foreach ([1, 2] as $device) {
            $db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at) VALUES (:d, 'k', 'u', '2026-11-08 10:00:00')", ['d' => $device]);
        }
        $db->exec('UPDATE {rpos_sync_self} SET enabled = 1 WHERE id = 1');
        Ids::forget();
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        $this->db = null;
        Ids::forget();
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
        foreach ($this->dirs as $dir) {
            if (is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                rmdir($dir);
            }
        }
    }

    private function op(array $fields): array
    {
        return $fields + ['seq' => 1, 'hlc' => time() * 1000000, 'cols' => '', 'delta' => '', 'data' => '', 'hash' => str_repeat('a', 64), 'person' => 3];
    }

    private function refused(callable $what): string
    {
        try {
            $what();
        } catch (Refused $r) {
            return $r->word;
        }

        return 'not refused';
    }

    public function test_a_signature_is_strict_base64(): void
    {
        $this->assertSame('AB', Devices::strict_base64('QUI='));
        $this->assertFalse(Devices::strict_base64('QUI'), 'padding left out');
        $this->assertFalse(Devices::strict_base64('QUI= '), 'a space');
        $this->assertFalse(Devices::strict_base64("QU\nI="), 'a line break');
        $this->assertFalse(Devices::strict_base64('QUJ='), 'stray bits: another spelling of the same bytes');
        $this->assertFalse(Devices::strict_base64('QU-_'), 'base64url is not the header\'s');
        $this->assertFalse(Devices::strict_base64('Q=UI'), 'padding inside');
        $this->assertFalse(Devices::strict_base64(''));
    }

    public function test_a_persons_token_and_their_grants(): void
    {
        $now = time();
        [$token, $expires] = Devices::mint_token($this->db, 1, 3, $now);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame($now + 30 * 86400, $expires);
        $this->assertSame(hash('sha256', $token), $this->db->value('SELECT token_hash FROM {rpos_device_people} WHERE device_id = 1 AND person_id = 3'), 'kept hashed only');
        $this->assertTrue(Devices::token_ok($this->db, 1, 3, $token, $now));
        $this->assertFalse(Devices::token_ok($this->db, 2, 3, $token, $now), 'another device');
        $this->assertFalse(Devices::token_ok($this->db, 1, 1, $token, $now), 'another person');
        $this->assertSame(3, Devices::person($this->db, 1, '3.' . $token, $now));
        $this->assertNull(Devices::person($this->db, 1, '3.' . strrev($token), $now));
        $this->assertNull(Devices::person($this->db, 1, $token, $now), 'the header names the person');

        // a write: the person's token in the body's people, their grant for the table
        $grants = [];
        $made = fn (array $op, array $people) => $this->refused(function () use ($op, $people, &$grants): void {
            Push::made_by($this->db, 1, $this->op($op), $people, $grants);
        });
        $this->assertSame('not refused', $made(['tbl' => 'sales'], [3 => $token]));
        $this->assertSame('not refused', $made(['tbl' => 'rpos_activity'], [3 => $token]), 'the activity log: any grant');
        $this->assertSame('grant', $made(['tbl' => 'tax_codes'], [3 => $token]), 'a cashier changes no tax');
        $this->assertSame('grant', $made(['tbl' => 'customers_packages'], [3 => $token]), 'a table not in the map: the employees grant only');
        $this->assertSame('person', $made(['tbl' => 'sales'], []), 'no token');
        $this->assertSame('person', $made(['tbl' => 'sales', 'person' => 0], [3 => $token]), 'no person');
        $this->assertSame('person', $made(['tbl' => 'sales'], [3 => strrev($token)]));
        // the owner (Employees) may write a table not in the map
        [$owner] = Devices::mint_token($this->db, 1, 1, $now);
        $this->assertSame('not refused', $made(['tbl' => 'customers_packages', 'person' => 1], [1 => $owner]));

        // the token must be good now, on the server's clock (the re-review of 2026-11-08), and when the entry was made:
        // an entry made while it was good is taken while it still is; once it ran out, the person signs in online again
        $this->db->exec('UPDATE {rpos_device_people} SET issued_at = :i, expires_at = :e WHERE person_id = 3', ['i' => $now - 86400, 'e' => $now + 3600]);
        // Aikido: never dated before the person signed in here (a token minted now cannot write last year's sales)
        $this->assertSame('person', $made(['tbl' => 'sales', 'hlc' => ($now - 2 * 86400) * 1000000], [3 => $token]), 'an entry dated before the sign-in');
        $this->assertSame('not refused', $made(['tbl' => 'sales', 'hlc' => ($now - 7200) * 1000000], [3 => $token]));
        $this->assertSame('person', $made(['tbl' => 'sales', 'hlc' => ($now + 7200) * 1000000], [3 => $token]), 'an entry dated after the token ran out');
        $this->db->exec('UPDATE {rpos_device_people} SET expires_at = :e WHERE person_id = 3', ['e' => $now - 3600]);
        $this->assertSame('person', $made(['tbl' => 'sales', 'hlc' => ($now - 7200) * 1000000], [3 => $token]), 'made while good, but the token ran out since');
        $this->assertSame('person', $made(['tbl' => 'sales', 'hlc' => $now * 1000000], [3 => $token]));
        $this->assertNull(Devices::person($this->db, 1, '3.' . $token, $now), 'a pull needs a token good now');
        // a new online sign-in replaces it
        [$again] = Devices::mint_token($this->db, 1, 3, $now);
        $this->assertNotSame($token, $again);
        $this->assertFalse(Devices::token_ok($this->db, 1, 3, $token, $now - 7200), 'the token before is gone');
        $this->assertTrue(Devices::token_ok($this->db, 1, 3, $again, $now));
        $this->assertTrue(Devices::token_ok($this->db, 1, 3, $again, $now - 7200), 'what the device made offline under the token before is still theirs');
        $this->db->exec('UPDATE {rpos_device_people} SET revoked_at = :r WHERE person_id = 3', ['r' => $now]);
        [$again] = Devices::mint_token($this->db, 1, 3, $now);
        $this->assertFalse(Devices::token_ok($this->db, 1, 3, $again, $now - 7200), 'after a revoked token, from the new sign-in only');
        // an employee deleted, a device unpaired: no more
        $this->db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 3');
        $this->assertFalse(Devices::token_ok($this->db, 1, 3, $again, $now));
        $this->db->exec('UPDATE {employees} SET deleted = 0 WHERE person_id = 3');
        Devices::revoke($this->db, 1, 1, new DateTimeImmutable('@' . $now));
        $this->assertFalse(Devices::token_ok($this->db, 1, 3, $again, $now), 'an unpaired device\'s tokens go with it');
    }

    /** Aikido: a device writes notices and the activity log only as a change writes them beside it */
    public function test_notices_and_the_activity_log_only_as_a_change_writes_them(): void
    {
        $now = time();
        [$carla] = Devices::mint_token($this->db, 1, 3, $now);
        [$olivia] = Devices::mint_token($this->db, 1, 1, $now);
        $grants = [];
        $made = fn (array $op, array $people = []) => $this->refused(function () use ($op, $people, $carla, &$grants): void {
            Push::made_by($this->db, 1, $this->op($op), $people + [3 => $carla], $grants);
        });
        $notice = fn (array $fields): string => json_encode($fields + ['notice_id' => 10000000001, 'title' => 'BIOGESIC', 'message' => 'Received', 'stock_location' => 1]);
        $this->assertSame('not refused', $made(['tbl' => 'notices', 'op' => 'I', 'data' => $notice(['category' => 'UPDATE'])]), 'a receiving\'s notice');
        $this->assertSame('not refused', $made(['tbl' => 'notices', 'op' => 'I', 'data' => $notice(['category' => 'UPDATE', 'author_id' => 3])]), 'an item\'s, by its person');
        $this->assertSame('not refused', $made(['tbl' => 'notice_persons', 'op' => 'I', 'data' => '{"notice_id":10000000001,"person_id":1}']));
        $this->assertSame('system_only', $made(['tbl' => 'notices', 'op' => 'I', 'data' => $notice(['category' => 'SYSTEM'])]));
        $this->assertSame('system_only', $made(['tbl' => 'notices', 'op' => 'I', 'data' => $notice(['category' => 'UPDATE', 'author_id' => 1])]), 'under another\'s name');
        $this->assertSame('system_only', $made(['tbl' => 'notices', 'op' => 'D', 'pk' => '[1]']));
        $this->assertSame('system_only', $made(['tbl' => 'notices', 'op' => 'U', 'pk' => '[1]', 'cols' => 'title', 'data' => '{"title":"x"}']));
        $this->assertSame('system_only', $made(['tbl' => 'notices', 'op' => 'U', 'pk' => '[1]', 'cols' => 'isAcknowledged,acknowledged_by', 'data' => '{"isAcknowledged":1,"acknowledged_by":3}']), 'no notices grant');
        $this->assertSame('system_only', $made(['tbl' => 'notice_persons', 'op' => 'D', 'pk' => '[1,1]']));
        // the activity log: nobody, the entry's person, or another who signed this push
        $this->assertSame('not refused', $made(['tbl' => 'rpos_activity', 'op' => 'I', 'data' => '{"person_id":3,"action":"sale.completed"}']));
        $this->assertSame('not refused', $made(['tbl' => 'rpos_activity', 'op' => 'I', 'data' => '{"person_id":0,"action":"x"}']));
        $this->assertSame('actor', $made(['tbl' => 'rpos_activity', 'op' => 'I', 'data' => '{"person_id":1,"action":"sale.voided"}']), 'the owner named, not signed');
        $this->assertSame('not refused', $made(['tbl' => 'rpos_activity', 'op' => 'I', 'data' => '{"person_id":1,"action":"sale.voided"}'], [1 => $olivia]), 'the owner signed the push');
        // a sale's employee: the entry's person, or another who signed this push (a return can't name someone else)
        $sale = fn (int $employee): array => ['tbl' => 'sales', 'op' => 'I', 'pk' => '[10000000001]', 'data' => json_encode(['sale_id' => 10000000001, 'employee_id' => $employee, 'sale_status' => 0])];
        $this->assertSame('not refused', $made($sale(3)), 'her own sale');
        $this->assertSame('actor', $made($sale(1)), 'the owner named, not signed');
        $this->assertSame('not refused', $made($sale(1), [1 => $olivia]), 'the owner signed the push');
        $this->assertSame('not refused', $made(['tbl' => 'sales', 'op' => 'U', 'pk' => '[10000000001]', 'cols' => 'comment', 'data' => '{"comment":"x"}']), 'a change that leaves the employee');
    }

    public function test_history_is_never_written_over_and_no_key_changes(): void
    {
        $this->db->pdo()->exec('UPDATE shop_rpos_sync_self SET enabled = 0');
        Ids::forget();
        $this->db->insert('items', ['item_id' => 1, 'name' => 'Biogesic', 'category' => 'Medicine', 'cost_price' => 400, 'unit_price' => 650, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $this->db->insert('sales', ['sale_id' => 5, 'sale_time' => '2026-11-08 09:00:00', 'employee_id' => 3, 'sale_status' => 0]);
        $this->db->insert('sales_items', ['sale_id' => 5, 'item_id' => 1, 'line' => 1, 'quantity_purchased' => 1000, 'item_cost_price' => 400, 'item_unit_price' => 650, 'item_location' => 1]);
        $line = '{"sale_id":5,"item_id":1,"line":1,"quantity_purchased":1000,"item_cost_price":0,"item_unit_price":1,"item_location":1}';
        $over = $this->op(['tbl' => 'sales_items', 'op' => 'I', 'pk' => '[5,1,1]', 'data' => $line]);
        // the push's check: a server sale's line is not the device's to add
        $this->assertSame('insert_only', $this->refused(fn () => Push::check($this->db, 1, $over)));
        foreach ([['receivings_items', '[5,1,1]'], ['rpos_sale_coverage', '[5,1]']] as [$table, $pk]) {
            $this->assertSame('insert_only', $this->refused(fn () => Push::check($this->db, 1, $this->op(['tbl' => $table, 'op' => 'I', 'pk' => $pk, 'data' => '{}']))), $table);
        }
        // the applier itself never merges an insert into a history row that is there
        $this->db->exec('INSERT OR REPLACE INTO {rpos_sync_ctx} (id, origin, origin_seq, hlc) VALUES (1, 1, 1, 1)');
        $this->assertSame('insert_only', $this->refused(fn () => Apply::entry($this->db, $over, 1)));
        $this->assertSame(650, (int) $this->db->value('SELECT item_unit_price FROM {sales_items} WHERE sale_id = 5'), 'the line as it was');
        // a device's own sale's line is its to add
        $this->assertSame('not refused', $this->refused(fn () => Push::check($this->db, 1, ['pk' => '[10000000001,1,1]'] + $over)));
        // Aikido: and a completed sale's rows, its own too, are never changed after (a suspended one's are)
        $this->db->insert('sales', ['sale_id' => 10000000001, 'sale_time' => '2026-11-08 09:00:00', 'employee_id' => 3, 'sale_status' => 0]);
        foreach ([['sales_items', '[10000000001,1,1]'], ['rpos_sale_kits', '[10000000001,1]'], ['rpos_sale_coverage', '[10000000001,1]']] as [$table, $pk]) {
            foreach (['U', 'D'] as $op) {
                $this->assertSame('insert_only', $this->refused(fn () => Push::check($this->db, 1, $this->op(['tbl' => $table, 'op' => $op, 'pk' => $pk, 'data' => '{}', 'cols' => 'x']))), "$table $op");
            }
        }
        rpos_test_unlocked($this->db, fn () => $this->db->exec('UPDATE {sales} SET sale_status = 1 WHERE sale_id = 10000000001'));
        $this->assertSame('not refused', $this->refused(fn () => Push::check($this->db, 1, $this->op(['tbl' => 'sales_items', 'op' => 'D', 'pk' => '[10000000001,1,1]', 'data' => '{}']))), 'a suspended sale\'s');
        // no change of a key's columns
        $move = $this->op(['tbl' => 'items', 'op' => 'U', 'pk' => '[1]', 'data' => '{"item_id":9}', 'cols' => 'item_id']);
        $this->assertSame('key', $this->refused(fn () => Push::check($this->db, 1, $move)));
        $this->assertSame('not refused', $this->refused(fn () => Push::check($this->db, 1, ['cols' => 'unit_price', 'data' => '{"item_id":1,"unit_price":700}'] + $move)));
        // at most 200 entries a batch
        $one = ['seq' => 1, 'hlc' => 5, 'tbl' => 'sales', 'op' => 'I', 'pk' => '[1]', 'data' => '{}', 'cols' => '', 'delta' => '', 'hash' => str_repeat('a', 64)];
        $this->assertSame(200, Push::MAX);
        $this->assertCount(200, Push::entries(['ops' => array_fill(0, 200, $one)]));
        $this->assertNull(Push::entries(['ops' => array_fill(0, 201, $one)]));
        $this->assertSame([3 => 'abc'], Push::people(['people' => ['3' => 'abc']]));
        $this->assertNull(Push::people(['people' => ['x' => 'abc']]));
    }

    private function tenant(): string
    {
        $dir = sys_get_temp_dir() . '/rpos-sync-review-tenant-' . bin2hex(random_bytes(4));
        mkdir($dir . '/sync-copies', 0700, true);
        $this->dirs[] = $dir;

        return $dir;
    }

    public function test_copies_are_answered_again_limited_and_capped(): void
    {
        $folder = $this->tenant() . '/sync-copies';
        $now = time();
        [$status, $first] = Copy::request($this->db, $folder, 1, $now);
        $this->assertSame(200, $status);
        [$status, $again] = Copy::request($this->db, $folder, 1, $now + 60);
        $this->assertSame([200, $first['copy_id']], [$status, $again['copy_id']], 'a recent copy is answered again, no new one made');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_device_copy_makes}'));
        // past 3 hours: a new one
        [$status, $later] = Copy::request($this->db, $folder, 1, $now + 4 * 3600);
        $this->assertSame(200, $status);
        $this->assertNotSame($first['copy_id'], $later['copy_id']);
        // the copy gone from the folder, asked again within 10 minutes: wait
        rename($folder . '/' . $later['copy_id'] . '.sqlite.gz', $folder . '/../moved-aside.gz');
        $this->assertSame([429, 'wait'], Copy::request($this->db, $folder, 1, $now + 4 * 3600 + 60));
        // ten copies in the hour for the shop: wait
        for ($i = 0; $i < 9; $i++) {
            $this->db->exec('INSERT INTO {rpos_device_copy_makes} (device_id, at) VALUES (:d, :at)', ['d' => 100 + $i, 'at' => $now + 4 * 3600]);
        }
        $this->assertSame([429, 'wait'], Copy::request($this->db, $folder, 2, $now + 4 * 3600 + 120));
        // past the cap on the shop's disk: refused, nothing deleted
        $kept = dirname($folder) . '/backups/' . Copy::BACKUPS;
        $this->assertDirectoryExists($kept, 'the copy before went to the backups');
        $big = $kept . '/device-9-' . str_repeat('ab', 12) . '.sqlite.gz';
        $f = fopen($big, 'wb');
        ftruncate($f, Copy::CAP_BYTES);
        fclose($f);
        $this->assertTrue(Copy::full($folder));
        $this->assertSame([507, 'copies_full'], Copy::request($this->db, $folder, 3, $now + 9 * 3600));
        $this->assertFileExists($big, 'nothing is deleted for the cap');
        $this->assertFileExists($kept . '/device-1-' . $first['copy_id'] . '.sqlite.gz', 'the copy before is kept in the backups');
    }

    /** Where each synced table's entries change shape after 0041: exactly the migrations that write its triggers again */
    public function test_each_tables_shape_since_is_the_migration_that_wrote_its_triggers(): void
    {
        $since = [];
        foreach (glob(__DIR__ . '/../migrations/*.sql') ?: [] as $file) {
            $version = (int) basename($file);
            if ($version <= Tables::TRIGGERS_MIGRATION) {
                continue;
            }
            preg_match_all('/CREATE TRIGGER (?:IF NOT EXISTS )?"rpos_sync__([a-z0-9_]+)__i"/', (string) file_get_contents($file), $m);
            foreach ($m[1] as $table) {
                if (in_array($version, Tables::SAME_SHAPE[$table] ?? [], true)) {
                    continue; // its entries keep their shape (checked below)
                }
                $since[$table] = max($since[$table] ?? 0, $version);
            }
        }
        ksort($since);
        $map = Tables::SHAPE_SINCE;
        ksort($map);
        $this->assertSame($since, $map, 'a migration that writes a synced table\'s triggers again goes in Tables::SHAPE_SINCE');
        // a rewrite kept out of it changes only which rows are logged: its triggers are 0041's but for the WHEN line
        $triggers = static function (string $file, string $table): array {
            preg_match_all('/CREATE TRIGGER (?:IF NOT EXISTS )?"rpos_sync__' . preg_quote($table, '/') . '__(i|u|d)".*?\nEND;/s', str_replace("\r\n", "\n", (string) file_get_contents($file)), $m);

            return array_map(static fn (string $t): string => (string) preg_replace('/^WHEN .*$/m', 'WHEN', (string) preg_replace('/ IF NOT EXISTS/', '', $t)), $m[0]);
        };
        foreach (Tables::SAME_SHAPE as $table => $versions) {
            foreach ($versions as $version) {
                $file = glob(__DIR__ . '/../migrations/' . sprintf('%04d', $version) . '_*.sql')[0] ?? '';
                $this->assertCount(3, $triggers($file, $table), $table . ' in ' . $version);
                $this->assertSame($triggers(__DIR__ . '/../migrations/0041_device_sync.sql', $table), $triggers($file, $table), $table . ' in ' . $version . ' keeps the shape');
            }
        }
    }

    /** A pull holding an entry of a table newer than the device's file (PM, 2026-11-10): nothing sent, 410 too_old schema */
    public function test_a_pull_of_a_table_newer_than_the_devices_file_is_held_back(): void
    {
        $log = function (int $origin, string $table, string $pk): void {
            $this->db->exec('INSERT INTO {rpos_sync_log} (origin, origin_seq, hlc, tbl, op, pk, data, cols, delta, at) VALUES (:o, NULL, 1, :t, :op, :pk, :data, NULL, NULL, :at)',
                ['o' => $origin, 't' => $table, 'op' => 'I', 'pk' => $pk, 'data' => '{}', 'at' => '2026-11-10 09:00:00']);
        };
        $log(0, 'items', '{"item_id":1}');
        $log(2, 'rpos_kits', '{"kit_id":1}');
        $log(0, 'items', '{"item_id":2}');
        $now = time();
        $this->db->exec('UPDATE {rpos_devices} SET schema = 44, cursor = 0 WHERE device_id = 1');
        $device = $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1');
        $this->assertSame(44, Pull::device_schema($this->db, $device));
        $page = Pull::page($this->db, 1, 0, 100, $now, 44);
        $this->assertSame(['gap' => ['table' => 'rpos_kits', 'needs' => 45, 'schema' => 44, 'seq' => 2]], $page);
        $this->assertSame(0, (int) $this->db->value('SELECT cursor FROM {rpos_devices} WHERE device_id = 1'), 'nothing sent: the cursor stays');
        $this->assertSame([1], array_column(Pull::page($this->db, 1, 0, 1, $now, 44)['ops'], 'seq'), 'a page that stops before it is sent');
        $this->assertCount(2, Pull::page($this->db, 2, 0, 100, $now, 44)['ops'], 'the device that wrote it has it: its own entries are not sent');
        $this->assertCount(3, Pull::page($this->db, 1, 0, 100, $now, 45)['ops'], 'a file at 45 has the table');
        // the file's schema: the app's, raised by a newer app, or its latest copy's, whichever is newer
        Pull::raise_schema($this->db, 1, 43);
        $this->assertSame(44, (int) $this->db->value('SELECT schema FROM {rpos_devices} WHERE device_id = 1'), 'never lowered');
        Pull::raise_schema($this->db, 1, 45);
        $this->assertSame(45, Pull::device_schema($this->db, $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1')));
        $this->db->exec('UPDATE {rpos_devices} SET schema = 44 WHERE device_id = 1');
        $this->db->exec("INSERT INTO {rpos_device_copies} (copy_id, device_id, made_at, file, bytes, sha256, cursor, schema) VALUES ('c1', 1, '2026-11-10 08:00:00', 'c1.sqlite.gz', 1, 'h', 0, 47)");
        $this->assertSame(47, Pull::device_schema($this->db, $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1')), 'a copy carries the server\'s whole schema');
        $sync = (string) file_get_contents(__DIR__ . '/../modules/sync/Sync.php');
        $this->assertStringContainsString("\$this->refuse(410, 'too_old', [], ['reason' => 'schema'] + \$gap, 'rpos_sync_error_too_old_schema');", $sync);
        $this->assertStringContainsString("\$this->refuse(410, 'too_old', [], ['reason' => 'pruned']);", $sync);
    }

    /** A recent copy is answered again only while it still serves (PM, 2026-11-10: after a 410 too_old) */
    public function test_a_recent_copy_is_made_again_after_a_migration_or_a_prune_past_it(): void
    {
        $folder = $this->tenant() . '/sync-copies';
        $now = time();
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT OR IGNORE INTO rpos_migrations (version, name, applied_at) VALUES (47, '0047_web_passes', '2026-11-09 00:00:00')");
        $this->assertSame(Copy::server_schema($this->db), 47);
        [, $first] = Copy::request($this->db, $folder, 1, $now);
        $this->assertSame(47, $first['schema']);
        $this->assertTrue(Copy::still_whole($this->db, $first));
        $this->assertSame([200, $first], Copy::request($this->db, $folder, 1, $now + 60), 'nothing changed: the same copy');
        // a migration since: a new one (once the device may make one again)
        $pdo->exec("INSERT INTO rpos_migrations (version, name, applied_at) VALUES (48, '0048_next', '2026-11-10 00:00:00')");
        $this->assertFalse(Copy::still_whole($this->db, $first));
        $this->assertSame([429, 'wait'], Copy::request($this->db, $folder, 1, $now + 120), 'within the device\'s 10 minutes');
        [$status, $second] = Copy::request($this->db, $folder, 1, $now + Copy::DEVICE_EVERY + 1);
        $this->assertSame([200, 48], [$status, $second['schema']]);
        $this->assertNotSame($first['copy_id'], $second['copy_id']);
        // the log pruned past its cursor: a new one
        $this->db->exec("INSERT INTO {rpos_sync_marks} (name, at) VALUES ('log_pruned_seq', :s) ON CONFLICT (name) DO UPDATE SET at = :s", ['s' => $second['cursor'] + 10]);
        $this->assertFalse(Copy::still_whole($this->db, $second));
        [$status, $third] = Copy::request($this->db, $folder, 1, $now + 2 * Copy::DEVICE_EVERY + 2);
        $this->assertSame(200, $status);
        $this->assertNotSame($second['copy_id'], $third['copy_id']);
    }

    /** Made after its answer (Prefer: respond-async; PM, 2026-11-10: the host's CDN cuts a request at about a minute) */
    public function test_a_copy_made_after_its_answer_building_ready_failed_or_killed(): void
    {
        $folder = $this->tenant() . '/sync-copies';
        $now = time();
        $r = Copy::request($this->db, $folder, 1, $now, true);
        $this->assertSame(202, $r[0]);
        [, $pending, $copy_id] = $r;
        $this->assertSame(['copy_id' => $copy_id, 'state' => 'building', 'since' => date('Y-m-d H:i:s', $now), 'retry_after' => Copy::RETRY_AFTER], $pending);
        $this->assertFileExists($folder . '/' . $copy_id . '.building');
        $this->assertSame([202, $pending], Copy::request($this->db, $folder, 1, $now + 5, true), 'asked again while it is made: the same, nothing new to make');
        $this->assertSame([429, 'wait'], Copy::request($this->db, $folder, 1, $now + 6), 'an app that does not wait for it is told to wait');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_device_copy_makes}'));
        $this->assertSame(202, Copy::request($this->db, $folder, 2, $now + 7, true)[0], 'another device has its own');
        $manifest = Copy::build($this->db, $folder, 1, $copy_id, $now + 8);
        $this->assertSame($copy_id, $manifest['copy_id']);
        $this->assertFileDoesNotExist($folder . '/' . $copy_id . '.building');
        $this->assertSame([200, $manifest], Copy::request($this->db, $folder, 1, $now + 9, true), 'ready: the manifest');
        $this->assertSame([200, $manifest], Copy::request($this->db, $folder, 1, $now + 10), 'and to an app without the header');

        // a copy that fails: said once (500 copy), its marker gone, then a new one when the device may again
        $later = $now + 4 * 3600;
        $r = Copy::request($this->db, $folder, 1, $later, true);
        mkdir($folder . '/' . $r[2] . '.sqlite');
        try {
            Copy::build($this->db, $folder, 1, $r[2], $later);
            $this->fail('VACUUM INTO a folder fails');
        } catch (\Throwable) {
        }
        rmdir($folder . '/' . $r[2] . '.sqlite');
        $this->assertFileDoesNotExist($folder . '/' . $r[2] . '.building');
        $this->assertFileExists($folder . '/' . $r[2] . '.failed');
        $this->assertSame([500, 'copy'], Copy::request($this->db, $folder, 1, $later + 5, true));
        $this->assertSame([429, 'wait'], Copy::request($this->db, $folder, 1, $later + 10, true), 'said once; then the 10 minutes as ever');
        $this->assertSame(202, Copy::request($this->db, $folder, 1, $later + Copy::DEVICE_EVERY + 1, true)[0]);

        // a build PHP killed (its marker older than 15 minutes): a failure, said once
        $killed = Copy::request($this->db, $folder, 3, $later, true)[2];
        $this->assertSame([500, 'copy'], Copy::request($this->db, $folder, 3, $later + Copy::STALE + 1, true));
        $this->assertFileDoesNotExist($folder . '/' . $killed . '.building');
        $this->assertSame([], glob($folder . '/*.tmp') ?: [], 'markers are written whole');
    }

    public function test_a_killed_copys_leftovers_are_cleaned_never_a_whole_gzip(): void
    {
        $folder = $this->tenant() . '/sync-copies';
        $now = time();
        $stale = [];
        foreach (['.sqlite', '.sqlite-journal', '.sqlite-wal', '.sqlite.gz.part'] as $suffix) {
            $file = $folder . '/' . bin2hex(random_bytes(12)) . $suffix;
            file_put_contents($file, 'left');
            touch($file, $now - 3600);
            $stale[] = $file;
        }
        $fresh = $folder . '/' . bin2hex(random_bytes(12)) . '.sqlite';
        file_put_contents($fresh, 'a copy being made right now');
        $whole = $folder . '/' . bin2hex(random_bytes(12)) . '.sqlite.gz';
        file_put_contents($whole, 'a whole gzip');
        touch($whole, $now - 86400);
        $other = $folder . '/notes.txt';
        file_put_contents($other, 'not a copy');
        touch($other, $now - 86400);
        $this->assertSame(4, Copy::clean_leftovers($folder, $now));
        foreach ($stale as $file) {
            $this->assertFileDoesNotExist($file);
        }
        $this->assertFileExists($fresh, 'a copy being made by another request stays');
        $this->assertFileExists($whole, 'a whole gzip is never touched');
        $this->assertFileExists($other);
        // make() cleans them first
        $file = $folder . '/' . bin2hex(random_bytes(12)) . '.sqlite';
        file_put_contents($file, 'left');
        touch($file, $now - 3600);
        Copy::make($this->db, $folder, 1, $now);
        $this->assertFileDoesNotExist($file);
    }

    public function test_the_log_is_pruned_and_the_last_device_unpaired_turns_the_sync_off(): void
    {
        $now = time();
        $old = '2026-01-01 00:00:00';
        $recent = gmdate('Y-m-d H:i:s', $now);
        for ($seq = 1; $seq <= 10; $seq++) {
            $this->db->exec("INSERT INTO {rpos_sync_log} (seq, origin, hlc, tbl, op, pk, at) VALUES (:s, 0, :s, 'items', 'U', '[1]', :at)", ['s' => $seq, 'at' => $seq <= 8 ? $old : $recent]);
        }
        $this->db->exec('UPDATE {rpos_devices} SET cursor = 5 WHERE device_id = 1');
        $this->db->exec('UPDATE {rpos_devices} SET cursor = 8 WHERE device_id = 2');
        $this->db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at, cursor, revoked_at) VALUES (3, 'k', 'u', '2026-11-08 10:00:00', 1, '2026-11-08 11:00:00')");
        $this->db->exec("INSERT INTO {rpos_device_copies} (copy_id, device_id, made_at, file, bytes, sha256, cursor, schema) VALUES ('c2', 2, '2026-11-08', 'f', 1, 'h', 6, 41), ('c3', 3, '2026-11-08', 'f', 1, 'h', 0, 41)");
        $seqs = fn (): array => array_map('intval', array_column($this->db->select('SELECT seq FROM {rpos_sync_log} ORDER BY seq'), 'seq'));
        $this->assertSame(5, Prune::floor($this->db), 'device 1 has pulled to 5; an unpaired device holds nothing back');
        $this->assertSame(5, Prune::maybe($this->db, $now));
        $this->assertSame([6, 7, 8, 9, 10], $seqs());
        $this->db->exec('UPDATE {rpos_devices} SET cursor = 10');
        $this->assertSame(0, Prune::maybe($this->db, $now + 60), 'once an hour');
        $this->assertSame([6, 7, 8, 9, 10], $seqs());
        $this->assertSame(1, Prune::maybe($this->db, $now + 3601), 'device 2\'s copy still needs what is after 6');
        $this->assertSame([7, 8, 9, 10], $seqs());

        // the last device unpaired: the sync off, the log older than 30 days pruned
        $this->assertTrue(Devices::revoke($this->db, 1, 1, new DateTimeImmutable('@' . $now)));
        $this->assertSame(1, (int) $this->db->value('SELECT enabled FROM {rpos_sync_self}'), 'device 2 is still paired');
        $this->assertTrue(Devices::revoke($this->db, 2, 1, new DateTimeImmutable('@' . $now)));
        $this->assertSame(0, (int) $this->db->value('SELECT enabled FROM {rpos_sync_self}'), 'no device left: nothing is logged');
        $this->assertNull(Prune::floor($this->db));
        $this->assertSame([9, 10], $seqs(), 'pruned at once with the unpairing; the recent entries stay');
        $this->assertSame(0, Prune::run($this->db, $now));
        $this->assertFileExists($this->file, 'only the log\'s rows: never a file');
    }

    public function test_a_later_migrations_drop_and_create_of_a_tables_triggers(): void
    {
        $sql = Triggers::replace(Triggers::schema_all(__DIR__ . '/../migrations'), ['items']);
        foreach (['i', 'u', 'd'] as $op) {
            $this->assertStringContainsString('DROP TRIGGER IF EXISTS "rpos_sync__items__' . $op . '";', $sql);
            $this->assertStringContainsString('CREATE TRIGGER IF NOT EXISTS "rpos_sync__items__' . $op . '"', $sql);
        }
        $this->assertLessThan(strpos($sql, 'CREATE TRIGGER'), strpos($sql, 'DROP TRIGGER'), 'dropped before they are made again');
        $this->expectException(InvalidArgumentException::class);
        Triggers::replace(Triggers::schema_all(__DIR__ . '/../migrations'), ['sessions']);
    }

    public function test_every_table_a_device_writes_is_mapped_to_a_grant(): void
    {
        foreach (array_keys(Tables::WRITE_MODULES) as $table) {
            $this->assertTrue(Tables::synced($table), $table . ' is synced');
            if (isset(Tables::LATER[$table])) {
                continue;
            }
            $this->assertNotNull($this->db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => 'shop_' . $table]), $table . ' is a table');
        }
    }

    /**
     * A table the sync's lists may name before the migration that makes it (Tables::LATER; rpos_cash_moves was the first:
     * listed before 0042 made it, its triggers came with 0043) is skipped cleanly until it lands: no trigger written for
     * it, a device's entry for it refused as a table this shop doesn't have, the tool refusing to write triggers for a
     * table that isn't there yet; once there, the migration that makes it carries its triggers (printed by the tool with
     * --create). Shown here with a table no migration makes.
     */
    public function test_a_table_listed_before_its_migration_is_skipped_cleanly(): void
    {
        $this->assertSame([], Tables::LATER, 'rpos_cash_moves has its migration (0042) and its triggers (0043) now');
        $this->assertContains('rpos_cash_moves', Tables::INSERT_ONLY);
        $this->assertSame(['cashups', 'sales'], Tables::WRITE_MODULES['rpos_cash_moves']);
        $future = 'rpos_future_moves';
        $this->assertTrue(Tables::synced($future), 'a table a later migration makes is synced by default');
        // the schema has no such table: nothing is written for it, nothing fails
        $schema = Triggers::schema_all(__DIR__ . '/../migrations');
        $this->assertStringNotContainsString($future, Triggers::sql($schema));
        $this->assertSame('table', $this->refused(fn () => Push::check($this->db, 1, $this->op(['tbl' => $future, 'op' => 'I', 'pk' => '[10000000001]', 'data' => '{"move_id":10000000001}']))));
        try {
            Triggers::replace($schema, [$future], false);
            $this->fail('no triggers for a table that is not there');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not a table of the schema yet', $e->getMessage());
        }
        // once a migration makes it, the tool prints its three triggers (only the CREATE with --create)
        $schema->exec('CREATE TABLE "' . $future . '" ("move_id" INTEGER PRIMARY KEY AUTOINCREMENT, "cashup_id" INTEGER NOT NULL, "amount" INTEGER NOT NULL)');
        $created = Triggers::replace($schema, [$future], false);
        $this->assertSame(3, substr_count($created, 'CREATE TRIGGER IF NOT EXISTS "rpos_sync__' . $future . '__'));
        $this->assertStringNotContainsString('DROP TRIGGER', $created);
        $schema->exec($created);
        $this->assertSame(3, (int) $schema->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'rpos_sync__" . $future . "__%'")->fetchColumn());
    }

    /**
     * A device that never syncs never holds the log back (the re-review): one whose last pull (else its pairing) is older
     * than 90 days is left out of the floor; pulling later from below what was pruned it is answered too_old (a new copy)
     */
    public function test_a_device_that_never_syncs_holds_nothing_back_and_comes_back_too_old(): void
    {
        $now = time();
        for ($seq = 1; $seq <= 6; $seq++) {
            $this->db->exec("INSERT INTO {rpos_sync_log} (seq, origin, hlc, tbl, op, pk, at) VALUES (:s, 0, :s, 'items', 'U', '[1]', '2026-01-01 00:00:00')", ['s' => $seq]);
        }
        $this->db->exec('UPDATE {rpos_devices} SET cursor = 2, last_pull_at = :at WHERE device_id = 1', ['at' => date('Y-m-d H:i:s', $now - 100 * 86400)]);
        $this->db->exec('UPDATE {rpos_devices} SET cursor = 5, last_pull_at = :at WHERE device_id = 2', ['at' => date('Y-m-d H:i:s', $now)]);
        $this->assertSame(5, Prune::floor($this->db, $now), 'device 1, idle for 100 days, holds nothing back');
        $this->assertSame(0, Prune::pruned_seq($this->db));
        $this->assertFalse(\Radiance\Sync\Pull::too_old($this->db, 2), 'nothing pruned yet');
        $this->assertSame(5, Prune::run($this->db, $now));
        $this->assertSame(5, Prune::pruned_seq($this->db));
        $this->assertTrue(\Radiance\Sync\Pull::too_old($this->db, 2), 'device 1 pulling from 2: entries it never had are gone');
        $this->assertFalse(\Radiance\Sync\Pull::too_old($this->db, 5));
        // a device paired 100 days ago that never pulled holds nothing back either
        $this->db->exec('UPDATE {rpos_devices} SET last_pull_at = NULL, paired_at = :at WHERE device_id = 2', ['at' => date('Y-m-d H:i:s', $now - 100 * 86400)]);
        $this->assertNull(Prune::floor($this->db, $now));
        $this->assertSame(1, Prune::run($this->db, $now));
        $this->assertSame(6, Prune::pruned_seq($this->db));
    }

    /**
     * The server's own ids stay below the devices' blocks once any device has paired, even after the last one is
     * unpaired (the re-review: a device's rows are still in the tables; SQLite's max(id) + 1 would land in its block)
     */
    public function test_ids_stay_below_the_blocks_after_the_last_device_is_unpaired(): void
    {
        $this->db->insert('expense_categories', ['expense_category_id' => 20000000003, 'category_name' => 'From device 2', 'category_description' => '']);
        foreach ([1, 2] as $device) {
            Devices::revoke($this->db, $device, 1, new DateTimeImmutable('now'));
        }
        $this->assertSame(0, (int) $this->db->value('SELECT enabled FROM {rpos_sync_self}'), 'the logging is off');
        Ids::forget();
        $id = $this->db->insert('expense_categories', ['category_name' => 'Utilities', 'category_description' => '']);
        $this->assertLessThan(Tables::BLOCK, $id, 'below the blocks still');
        $this->assertSame(1, $id);
    }

    /** A delta goes only with the table's balance column (Tables::DELTA); any other value goes as itself (the re-review) */
    /** Aikido: a column's latest change is found however many changes of the row's other columns came after it */
    public function test_a_columns_latest_change_is_found_past_any_history_of_the_others(): void
    {
        $log = function (int $hlc, string $op, string $cols): void {
            $this->db->exec('INSERT INTO {rpos_sync_log} (origin, origin_seq, hlc, tbl, op, pk, data, cols, delta, at) VALUES (2, NULL, :h, :t, :op, :pk, :data, :cols, NULL, :at)',
                ['h' => $hlc, 't' => 'items', 'op' => $op, 'pk' => '[7]', 'data' => '{}', 'cols' => $cols, 'at' => '2026-11-10 09:00:00']);
        };
        $log(10, 'I', '');
        $log(20, 'U', 'unit_price');
        for ($i = 0; $i < 600; $i++) {
            $log(30 + $i, 'U', 'name,category');
        }
        $log(700, 'U', 'unitXprice');
        $this->assertSame([20, 2], Apply::latest($this->db, 'items', '[7]', 'unit_price'), 'not unitXprice: _ is no wildcard');
        $this->assertSame([629, 2], Apply::latest($this->db, 'items', '[7]', 'category'));
        $this->assertSame([10, 2], Apply::latest($this->db, 'items', '[7]', 'cost_price'), 'the insert changed every column');
        $this->assertNull(Apply::latest($this->db, 'items', '[8]', 'unit_price'));
    }

    /** Aikido: an insert writes the row of the key that was checked, never another sale's row named only in its data */
    public function test_an_insert_writes_the_row_of_its_checked_key(): void
    {
        $this->db->pdo()->exec('UPDATE shop_rpos_sync_self SET enabled = 0');
        Ids::forget();
        $this->db->insert('items', ['item_id' => 1, 'name' => 'Biogesic', 'category' => 'Medicine', 'cost_price' => 400, 'unit_price' => 650, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $this->db->insert('sales', ['sale_id' => 5, 'sale_time' => '2026-11-08 09:00:00', 'employee_id' => 3, 'sale_status' => 1]);
        $this->db->insert('sales', ['sale_id' => 10000000001, 'sale_time' => '2026-11-08 09:00:00', 'employee_id' => 3, 'sale_status' => 1]);
        $this->db->exec('INSERT OR REPLACE INTO {rpos_sync_ctx} (id, origin, origin_seq, hlc) VALUES (1, 1, 1, 1)');
        $line = fn (int $sale): string => '{"sale_id":' . $sale . ',"item_id":1,"line":1,"quantity_purchased":1000,"item_cost_price":400,"item_unit_price":650,"item_location":1}';
        $other = $this->op(['tbl' => 'sales_items', 'op' => 'I', 'pk' => '[10000000001,1,1]', 'data' => $line(5)]);
        $this->assertSame('not refused', $this->refused(fn () => Push::check($this->db, 1, $other)), 'the key is the device\'s own sale');
        $this->assertSame('key', $this->refused(fn () => Apply::entry($this->db, $other, 1)), 'its data names the server\'s sale 5');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {sales_items}'));
        // the key's own row, its key in data as text or left out
        Apply::entry($this->db, ['data' => str_replace('10000000001', '"10000000001"', $line(10000000001))] + $other, 1);
        $this->assertSame([10000000001], array_map('intval', array_column($this->db->select('SELECT sale_id FROM {sales_items}'), 'sale_id')));
        Apply::entry($this->db, ['pk' => '[10000000001,1,2]', 'data' => '{"quantity_purchased":1000,"item_cost_price":400,"item_unit_price":650,"item_location":1}'] + $other, 1);
        $this->assertSame([1, 2], array_map('intval', array_column($this->db->select('SELECT line FROM {sales_items} WHERE sale_id = 10000000001 ORDER BY line'), 'line')), 'the key taken for the columns left out');
    }

    /** Aikido: a device's time is kept at most AHEAD past the server's */
    public function test_a_devices_far_future_time_is_kept_no_later_than_ahead_of_the_server(): void
    {
        $now = 1793836800;
        $this->assertSame($now * 1000000, Push::stamp($now * 1000000, $now));
        $this->assertSame($now * 1000000 + Push::AHEAD, Push::stamp(($now + 86400 * 365) * 1000000, $now));
    }

    public function test_a_delta_only_for_the_balance_column(): void
    {
        $this->db->insert('items', ['item_id' => 7, 'name' => 'Biogesic', 'category' => 'Medicine', 'cost_price' => 400, 'unit_price' => 650, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0]);
        $this->db->insert('item_quantities', ['item_id' => 7, 'location_id' => 1, 'quantity' => 10000]);
        $entry = fn (string $tbl, string $pk, string $data, string $cols, string $delta): array => ['seq' => 1, 'hlc' => time() * 1000000, 'tbl' => $tbl, 'op' => 'U', 'pk' => $pk, 'data' => $data, 'cols' => $cols, 'delta' => $delta];
        $this->assertSame('delta', $this->refused(fn () => Apply::entry($this->db, $entry('items', '[7]', '{"unit_price":1}', 'unit_price', '{"unit_price":100}'), 1)));
        $this->assertSame(650, (int) $this->db->value('SELECT unit_price FROM {items} WHERE item_id = 7'), 'nothing added to a price');
        Apply::entry($this->db, $entry('item_quantities', '[7,1]', '{"item_id":7,"location_id":1,"quantity":8000}', 'quantity', '{"quantity":-2000}'), 1);
        $this->assertSame(8000, (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = 7 AND location_id = 1'), 'the stock, a balance: its delta');
    }
}

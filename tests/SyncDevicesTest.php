<?php
use PHPUnit\Framework\TestCase;
use Radiance\Sync\Copy;
use Radiance\Sync\Devices;
use Radiance\Sync\Push;
use Radiance\Sync\Tables;

/*
 * The sync's small rules (radiance-pos-apps#6, P2.4 and P2.5; docs/SYNC.md; core/Sync): a pairing code is 12 characters
 * of Crockford's base32, kept hashed, read back in any case with or without its dashes (I and L as 1, O as 0); the
 * device blocks; the chain's hash over the entry's exact text; what a push body must be; the copy's Range header; the
 * 5-in-10-minutes limit of the online sign-in. Prefixed as the tests' shop is.
 */
final class SyncDevicesTest extends TestCase
{
    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-sync-devices-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('syncdevices', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $head = \Radiance\Sync\Triggers::head((string) file_get_contents(__DIR__ . '/../migrations/0041_device_sync.sql'));
        $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', $head));
    }

    protected function tearDown(): void
    {
        $this->db = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    public function test_a_web_pass_is_taken_only_while_its_device_is_paired(): void
    {
        // the pass table as migration 0047 makes it
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/0047_web_passes.sql');
        $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', $sql));
        $now = 1793836800;
        $this->db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at) VALUES (1, 'k', 'u', '2026-11-08 10:00:00')");
        Devices::mint_token($this->db, 1, 3, $now);
        $pass = \Radiance\WebPass::make($this->db, 3, 1, 'home', $now);
        $this->assertSame(['person_id' => 3, 'device_id' => 1, 'page' => 'home'], \Radiance\WebPass::take($this->db, $pass, $now + 5));
        $this->assertNull(\Radiance\WebPass::take($this->db, $pass, $now + 6), 'once');
        // unpaired before it is used: the pass is good for nothing (Aikido: Improper Authentication)
        $later = \Radiance\WebPass::make($this->db, 3, 1, 'home', $now + 10);
        Devices::revoke($this->db, 1, 1, new DateTimeImmutable('@' . ($now + 11)));
        $this->assertNull(\Radiance\WebPass::take($this->db, $later, $now + 12));
    }

    public function test_a_pairing_code_is_typed_easily_and_kept_hashed(): void
    {
        $code = Devices::make_code($this->db, 2, new DateTimeImmutable('2026-11-08 10:00:00'));
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{12}$/', $code);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_device_links} WHERE code_hash = :h', ['h' => hash('sha256', $code)]));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_device_links} WHERE code_hash = :c', ['c' => $code]), 'never kept as it is');
        $this->assertSame('2026-11-08 10:10:00', $this->db->value('SELECT expires_at FROM {rpos_device_links}'));
        $grouped = Devices::grouped($code);
        $this->assertSame(14, strlen($grouped));
        $this->assertSame($code, Devices::normal(strtolower($grouped)));
        $this->assertSame($code, Devices::normal(' ' . substr($grouped, 0, 5) . ' ' . substr($grouped, 5) . ' '));
        $this->assertSame('K7QM11RP90TD', Devices::normal('k7qm-ilrp-9otd'));
        $this->assertNull(Devices::normal('K7QM-2XRP-9WT'), 'too short');
        $this->assertNull(Devices::normal('K7QM-2XRP-9WTU'), 'U is not in the alphabet');
    }

    public function test_the_blocks(): void
    {
        $this->assertSame([10000000001, 19999999999], Tables::block(1));
        $this->assertSame([30000000001, 39999999999], Tables::block(3));
        $this->assertTrue(Tables::in_block(3, 30000000004));
        $this->assertFalse(Tables::in_block(3, 40000000001));
        $this->assertFalse(Tables::in_block(3, 30000000000));
        $this->assertFalse(Tables::in_block(3, '30000000004'), 'an id is an integer');
    }

    public function test_the_chain_hashes_the_entrys_exact_text(): void
    {
        $e = ['seq' => 812, 'hlc' => 1762581600123000, 'tbl' => 'sales', 'op' => 'I', 'pk' => '[30000000004]', 'data' => '{"sale_id":30000000004}', 'cols' => '', 'delta' => ''];
        $this->assertSame(hash('sha256', str_repeat('0', 64) . "\n812\n1762581600123000\nsales\nI\n[30000000004]\n{\"sale_id\":30000000004}\n\n"), Push::hash(Push::GENESIS, $e));
        $this->assertNotSame(Push::hash(Push::GENESIS, $e), Push::hash(Push::GENESIS, ['data' => '{"sale_id": 30000000004}'] + $e), 'a space is a change');
        $this->assertNotSame(Push::hash(Push::GENESIS, $e), Push::hash(Push::hash(Push::GENESIS, $e), $e), 'the previous hash is in it');
    }

    public function test_a_push_body_must_be_a_batch(): void
    {
        $op = ['seq' => 1, 'hlc' => 5, 'tbl' => 'sales', 'op' => 'I', 'pk' => '[1]', 'data' => '{}', 'cols' => '', 'delta' => '', 'hash' => str_repeat('a', 64)];
        $this->assertCount(1, Push::entries(['ops' => [$op]]));
        $this->assertSame([], Push::entries(['ops' => []]));
        $this->assertNull(Push::entries(['ops' => [['op' => 'X'] + $op]]));
        $this->assertNull(Push::entries(['ops' => [['seq' => '1'] + $op]]), 'numbers are numbers');
        $this->assertNull(Push::entries(['ops' => [['tbl' => 'sales; DROP'] + $op]]));
        $this->assertNull(Push::entries(['ops' => [['data' => null] + $op]]), 'a field is text');
        $this->assertNull(Push::entries(['ops' => array_fill(0, Push::MAX + 1, $op)]));
        $this->assertNull(Push::entries(['nothing' => 1]));
    }

    /** Aikido: the settings' backup download keeps the shop's data, never its password hashes, tokens nor sealed settings */
    public function test_the_backup_download_has_no_sign_in_secrets(): void
    {
        $this->assertSame([], array_values(array_diff(Copy::CREDENTIAL_TABLES, Tables::COPY_EMPTY)), 'a device copy empties them too');
        $file = sys_get_temp_dir() . '/rpos-backup-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE TABLE shop_employees (person_id INTEGER PRIMARY KEY, username TEXT, password TEXT, hash_version INTEGER)');
            $pdo->exec('CREATE TABLE shop_app_config ("key" TEXT PRIMARY KEY, value TEXT)');
            $pdo->exec('CREATE TABLE shop_sessions (id TEXT PRIMARY KEY)');
            $pdo->exec('CREATE TABLE shop_rpos_phones (phone_id INTEGER PRIMARY KEY, public_key TEXT)');
            $pdo->exec('CREATE TABLE shop_rpos_machines (machine_id INTEGER PRIMARY KEY, device_token TEXT)');
            $pdo->exec('CREATE TABLE shop_items (item_id INTEGER PRIMARY KEY, name TEXT)');
            $pdo->exec('CREATE TABLE shop_log (what TEXT)');
            $pdo->exec("CREATE TRIGGER shop_employees_logged AFTER UPDATE ON shop_employees BEGIN INSERT INTO shop_log VALUES ('changed'); END");
            $pdo->exec("INSERT INTO shop_employees VALUES (1, 'owner', '\$2y\$10\$hash', 2)");
            $pdo->exec("INSERT INTO shop_app_config VALUES ('company', 'Botika'), ('" . Tables::SECRET_CONFIG_KEYS[0] . "', 'sealed')");
            $pdo->exec("INSERT INTO shop_sessions VALUES ('abc')");
            $pdo->exec("INSERT INTO shop_rpos_phones VALUES (1, 'key')");
            $pdo->exec("INSERT INTO shop_rpos_machines VALUES (1, 'token')");
            $pdo->exec("INSERT INTO shop_items VALUES (1, 'BIOGESIC')");
            $pdo = null;
            Copy::backup_copy($file, 'shop_');
            $pdo = new PDO('sqlite:' . $file);
            $this->assertSame(['owner', '', 0], array_values($pdo->query('SELECT username, password, hash_version FROM shop_employees')->fetch(PDO::FETCH_NUM)));
            $this->assertSame(['company'], $pdo->query('SELECT "key" FROM shop_app_config')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_sessions')->fetchColumn());
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_rpos_phones')->fetchColumn());
            $this->assertNull($pdo->query('SELECT device_token FROM shop_rpos_machines')->fetchColumn());
            $this->assertSame('BIOGESIC', $pdo->query('SELECT name FROM shop_items')->fetchColumn(), 'the data stays');
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_log')->fetchColumn(), 'the triggers set aside meanwhile');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger'")->fetchColumn(), 'and put back');
            $pdo = null;
        } finally {
            @unlink($file);
        }
    }

    public function test_the_copys_range(): void
    {
        $this->assertSame([200, 0, 999], Copy::range(null, 1000));
        $this->assertSame([206, 100, 999], Copy::range('bytes=100-', 1000));
        $this->assertSame([206, 100, 199], Copy::range('bytes=100-199', 1000));
        $this->assertSame([416, 0, -1], Copy::range('bytes=1000-', 1000));
        $this->assertSame([200, 0, 999], Copy::range('bytes=-500', 1000), 'a suffix range is not asked by the apps: the whole file');
    }

    /** Aikido: a signed change is taken once, whatever Range header comes with it; a download's ranges each once */
    public function test_a_signed_post_is_taken_once_whatever_range_it_names(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at) VALUES (1, :k, 'u', '2026-11-08 10:00:00')", ['k' => openssl_pkey_get_details($key)['key']]);
        $now = 1793836800;
        $signed = static function (string $method, string $uri, string $body) use ($key, $now): array {
            openssl_sign(Devices::signed_text($method, $uri, $now, $body, ''), $sig, $key, OPENSSL_ALGO_SHA256);

            return ['device' => '1', 'time' => (string) $now, 'sig' => base64_encode($sig), 'person' => ''];
        };
        $post = $signed('POST', '/pgt/sync/office/punch', '{"a":1}');
        $this->assertTrue(Devices::verify($this->db, 'POST', '/pgt/sync/office/punch', '{"a":1}', $post, $now)['ok']);
        foreach (['', 'bytes=1-', 'bytes=2-'] as $range) {
            $this->assertSame('replay', Devices::verify($this->db, 'POST', '/pgt/sync/office/punch', '{"a":1}', $post + ['range' => $range], $now)['error'] ?? 'taken', $range);
        }
        $get = $signed('GET', '/pgt/sync/copy/1', '');
        $this->assertTrue(Devices::verify($this->db, 'GET', '/pgt/sync/copy/1', '', $get + ['range' => 'bytes=0-99'], $now)['ok']);
        $this->assertTrue(Devices::verify($this->db, 'GET', '/pgt/sync/copy/1', '', $get + ['range' => 'bytes=100-'], $now)['ok']);
        $this->assertSame('replay', Devices::verify($this->db, 'GET', '/pgt/sync/copy/1', '', $get + ['range' => 'bytes=100-'], $now)['error'] ?? 'taken');
    }

    public function test_five_wrong_passwords_in_ten_minutes(): void
    {
        $device = ['device_id' => 1, 'signin_fails' => 0, 'signin_fail_at' => 0];
        $this->db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at) VALUES (1, 'k', 'u', '2026-11-08 10:00:00')");
        $now = 1793836800;
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue(Devices::signin_allowed($device, $now + $i));
            Devices::signin_failed($this->db, $device, $now + $i);
            $device = $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1');
        }
        $this->assertFalse(Devices::signin_allowed($device, $now + 10));
        $this->assertTrue(Devices::signin_allowed($device, $now + 600), 'after 10 minutes');
        Devices::signin_passed($this->db, $device);
        $this->assertTrue(Devices::signin_allowed($this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1'), $now + 11));
    }

    public function test_wrong_passwords_at_once_all_count(): void
    {
        // two requests read the same row, then both fail: both count (Aikido: Missing Rate Limiting, lost increments)
        $this->db->exec("INSERT INTO {rpos_devices} (device_id, public_key, unlock_key, paired_at, signin_fails, signin_fail_at) VALUES (1, 'k', 'u', '2026-11-08 10:00:00', 3, 1793836800)");
        $read = $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1');
        Devices::signin_failed($this->db, $read, 1793836810);
        Devices::signin_failed($this->db, $read, 1793836811);
        $row = $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1');
        $this->assertSame([5, 1793836800], [(int) $row['signin_fails'], (int) $row['signin_fail_at']]);
        $this->assertFalse(Devices::signin_allowed($row, 1793836812));
        // after the window, the count starts again at one
        Devices::signin_failed($this->db, $row, 1793836800 + 600);
        $row = $this->db->row('SELECT * FROM {rpos_devices} WHERE device_id = 1');
        $this->assertSame([1, 1793837400], [(int) $row['signin_fails'], (int) $row['signin_fail_at']]);
    }

    /**
     * What the copy maker leaves (the owner's answers, 2026-11-08): the plain copy (the shop unencrypted) never stays;
     * each device's latest gzip stays for its download; the ones before are moved to the shop's backups/device-copies/,
     * the same bytes, never deleted; another device's copy is its own
     */
    public function test_older_copies_go_to_the_backups_and_the_plain_copy_never_stays(): void
    {
        $tenant = sys_get_temp_dir() . '/rpos-sync-copies-' . bin2hex(random_bytes(4));
        $folder = $tenant . '/sync-copies';
        $kept = $tenant . '/backups/' . Copy::BACKUPS;
        try {
            $first = Copy::make($this->db, $folder, 1, 1762560000);
            $other = Copy::make($this->db, $folder, 2, 1762560000);
            $bytes = (string) file_get_contents($folder . '/' . $first['copy_id'] . '.sqlite.gz');
            $this->assertSame($first['sha256'], hash('sha256', $bytes));
            $this->assertSame([], glob($folder . '/*.sqlite') ?: [], 'no plain copy left after the first');

            $second = Copy::make($this->db, $folder, 1, 1762563600);
            $third = Copy::make($this->db, $folder, 1, 1762567200);
            // the latest per device stays where its download is
            $this->assertFileExists($folder . '/' . $third['copy_id'] . '.sqlite.gz');
            $this->assertFileExists($folder . '/' . $other['copy_id'] . '.sqlite.gz', 'another device\'s copy is its own');
            $this->assertNotNull(Copy::file($this->db, $folder, 1, $third['copy_id']));
            $this->assertNull(Copy::file($this->db, $folder, 1, $first['copy_id']), 'only the latest is downloaded');
            // the ones before: moved to the shop's backups, the same bytes, never deleted
            $this->assertFileDoesNotExist($folder . '/' . $first['copy_id'] . '.sqlite.gz');
            $this->assertFileDoesNotExist($folder . '/' . $second['copy_id'] . '.sqlite.gz');
            $moved = $kept . '/device-1-' . $first['copy_id'] . '.sqlite.gz';
            $this->assertFileExists($moved);
            $this->assertSame($bytes, file_get_contents($moved));
            $this->assertFileExists($kept . '/device-1-' . $second['copy_id'] . '.sqlite.gz');
            $this->assertCount(2, glob($kept . '/*.sqlite.gz') ?: []);
            // never a plain copy, nor a half-written gzip, anywhere
            foreach ([$folder, $kept] as $dir) {
                $this->assertSame([], array_values(array_filter(glob($dir . '/*') ?: [], static fn (string $f): bool => !str_ends_with($f, '.sqlite.gz'))), $dir);
            }
            // a copy that cannot be moved stays where it is
            $this->assertNull(Copy::aside($folder, 2, $folder . '/' . str_repeat('cd', 12) . '.sqlite.gz'));
        } finally {
            foreach (array_merge(glob($folder . '/*') ?: [], glob($kept . '/*') ?: []) as $f) {
                unlink($f);
            }
            foreach ([$kept, $tenant . '/backups', $folder, $tenant] as $dir) {
                @rmdir($dir);
            }
        }
    }
}

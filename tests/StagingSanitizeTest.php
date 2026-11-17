<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tools/migrate.php';
require_once dirname(__DIR__) . '/tools/staging-sanitize.php';

/*
 * tools/staging-sanitize.php (radiance-flow#16): a fixture shop file built from the real migrations, sanitized; every rule,
 * the second run, `super`, a copy older than some tables, and the command line's own refusals.
 */
final class StagingSanitizeTest extends TestCase
{
    private string $dir;
    private PDO $db;
    private string $hash;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-sanitize-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\nRPOS_STAGING=1\n");
        $this->hash = password_hash('staging-pw', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db = $this->build();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function build(): PDO
    {
        $db = new PDO('sqlite:' . $this->dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $migrations = dirname(__DIR__) . '/migrations';
        $db->exec((string) file_get_contents($migrations . '/0001_schema.sql'));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        rpos_migrate($db, $migrations);
        $person = $db->prepare("INSERT INTO people (person_id, first_name, last_name, gender, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (?, ?, 'Santos', NULL, '0917 123 4567', ?, '12 Rizal St', 'Unit 4', 'Makati', '', '1200', 'PH', 'owes 500')");
        $employee = $db->prepare("INSERT INTO employees (person_id, username, password, hash_version, deleted, language, language_code) VALUES (?, ?, ?, ?, 0, '', '')");
        foreach ([[1, 'super', 'SUPER-OWN-HASH', 2], [2, 'olivia', password_hash('olivia-pw', PASSWORD_BCRYPT, ['cost' => 4]), 2], [3, 'oldtimer', md5('legacy'), 1], [12345678, 'marker', '!radiance-id', 0]] as [$id, $user, $pw, $version]) {
            $person->execute([$id, ucfirst($user), $user . '@shop.example']);
            $employee->execute([$id, $user, $pw, $version]);
        }
        $db->exec("INSERT OR REPLACE INTO app_config (key, value) VALUES ('company', 'Juan Store')");
        foreach (['smtp_pass' => 'sealed-smtp', 'mailchimp_api_key' => 'sealed-mc', 'mailchimp_list_id' => 'sealed-list', 'gcaptcha_secret_key' => 'g-secret', 'gcaptcha_enable' => '1', 'smtp_host' => 'smtp.shop.example'] as $key => $value) {
            $db->prepare('INSERT OR REPLACE INTO app_config (key, value) VALUES (?, ?)')->execute([$key, $value]);
        }
        $db->exec("INSERT INTO rpos_phones (person_id, public_key, linked_at, push_token) VALUES (2, 'pk', '2026-01-01 00:00:00', 'fcm-token-fcm-token-1234')");
        $db->exec("INSERT INTO rpos_push_queue (phone_id, person_id, kind, title, body, path, tag, created_at) VALUES (1, 2, 'test', 't', 'b', 'p', 'tag', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_passkeys (person_id, credential_id, public_key, alg, created_at) VALUES (2, 'cred', 'pk', -7, '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_iam_cache (person_id, username, box, refreshed_at) VALUES (2, 'olivia', 'c2.box', 1)");
        $db->exec('UPDATE rpos_iam_cache_state SET retired_at = 1790000000, back_at = 5, back_pending = 1, signed_step = \'retired\', signed_step_at = 9');
        $db->exec("INSERT INTO rpos_iam_banned (person_id, since, how) VALUES (2, 1, 'list')");
        // contacts the first pass missed (the PM's review of 56eff93)
        $db->exec("INSERT INTO customers (person_id, company_name, account_number, tax_id, employee_id) VALUES (2, 'Santos Trading', 'ACCT-0917', '201-277-095-00298', 1), (3, 'Cruz Co', NULL, '', 1)");
        $db->exec("INSERT INTO suppliers (person_id, company_name, agency_name, account_number, tax_id, category) VALUES (3, 'Dela Cruz Foods', 'Agency X', '1234-5678', '123456789', 0)");
        $db->exec("UPDATE people SET city = 'Makati', state = 'NCR', country = 'PH' WHERE person_id IN (2, 3)");
        $db->exec("INSERT INTO sales (sale_id, sale_status, comment, customer_id) VALUES (1, 0, 'call 0917 123 4567', 2), (2, 1, 'hold for 0918 000 1111', NULL)");
        $db->exec("INSERT INTO rpos_discount_buyers (sale_id, code, id_number, name, tin, child_name, child_birth_date, recorded_at) VALUES (1, 'SP', 'SPIC-9981', 'Maria Santos', '201-277-095-00298', 'Mika Santos', '2023-08-14', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_discount_buyer_ids (person_id, code, id_number, updated_at) VALUES (2, 'SC', 'OSCA-1234', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_bir_suppliers (person_id, registered_name, registered_address, zip) VALUES (3, 'Dela Cruz Foods Inc', '5 Mabini St, Pasig', '1600')");
        $db->exec("INSERT INTO receivings (receiving_id, supplier_id, comment) VALUES (1, 3, 'text 0919 555 0000')");
        $db->exec("INSERT INTO inventory (trans_items, trans_comment, trans_location) VALUES (1, 'sent by Ana 0920 111 2222', 1)");
        $db->exec("INSERT INTO rpos_orders (supplier_id, location_id, employee_id, comment, sent_to, created_at, updated_at) VALUES (3, 1, 1, 'ask Ben 0921 222 3333', 'ben@supplier.example', '2026-01-01', '2026-01-01')");
        $db->exec("INSERT INTO rpos_cash_moves (cashup_id, direction, amount, note, person_id, created_at) VALUES (1, 'out', 100, 'to Carlo 0922 333 4444', 2, '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO sessions (id, ip_address, timestamp, data) VALUES ('abc', '203.0.113.9', 1, X'706572736f6e5f69647c693a323b')");
        $db->exec("INSERT INTO rpos_activity (at, person_id, action, ip, before_json, after_json) VALUES ('2026-01-01 00:00:00', 2, 'people.update', '203.0.113.9', '{\"phone_number\":\"0917 123 4567\"}', '{\"phone_number\":\"0900\"}'), ('2026-01-01 00:00:01', 2, 'item.price', '203.0.113.9', '{\"price\":100}', '{\"price\":120}')");
        $db->exec("INSERT INTO rpos_sync_log (origin, hlc, tbl, op, pk, data, cols, delta, at) VALUES (0, 1, 'people', 'u', '2', '{\"phone_number\":\"0917 123 4567\",\"email\":\"olivia@shop.example\"}', 'phone_number,email', '{\"x\":1}', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_sync_conflicts (tbl, pk, col, kept_hlc, kept_origin, lost_hlc, lost_origin, lost_value, at) VALUES ('people', '2', 'phone_number', 2, 0, 1, 1, '0917 123 4567', '2026-01-01')");
        $db->exec("INSERT INTO rpos_clock_seen (location_id, address, seen_at) VALUES (1, '192.168.1.20', 1)");
        $db->exec("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (2, 'x', '{}', '2026-01-01 00:00:00')");
        // device secrets
        $db->exec("INSERT INTO rpos_machines (name, device_token, created_at, updated_at) VALUES ('Till 1', 'tok-0123456789abcdef0123456789abcdef', '2026-01-01', '2026-01-01')");
        $db->exec("INSERT INTO rpos_devices (name, public_key, unlock_key, paired_at) VALUES ('Tablet', 'pub', 'unlock-secret', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_device_people (device_id, person_id, token_hash, issued_at, expires_at) VALUES (1, 2, 'hash', 1, 2)");
        $db->exec("INSERT INTO rpos_device_links (code_hash, made_at, expires_at) VALUES ('code', '2026-01-01', '2026-01-02')");
        $db->exec("INSERT INTO rpos_device_sigs (sig_hash, device_id, at) VALUES ('sig', 1, 1)");
        $db->exec("INSERT INTO rpos_clock_devices (location_id, token_hash, set_at) VALUES (1, 'clock-hash', '2026-01-01')");
        $db->exec("INSERT INTO rpos_web_passes (token_hash, person_id, device_id, created_at, expires_at) VALUES ('pass', 2, 1, 1, 2)");
        $db->exec("INSERT INTO rpos_phone_links (code_hash, person_id, made_at, expires_at) VALUES ('plink', 2, '2026-01-01', '2026-01-02')");
        $db->exec("INSERT INTO rpos_phone_sigs (sig_hash, phone_id, at) VALUES ('psig', 1, 1)");

        return $db;
    }

    private function value(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    public function test_every_rule(): void
    {
        $done = rpos_staging_sanitize($this->db, $this->hash);
        // employees: all, super too (owner: one staging password), get the staging hash, as bcrypt (hash_version 2); the plain password is nowhere
        foreach (['super', 'olivia', 'oldtimer', 'marker'] as $user) {
            $row = $this->db->query("SELECT password, hash_version FROM employees WHERE username = '$user'")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($this->hash, $row['password'], $user);
            $this->assertSame(2, (int) $row['hash_version']);
            $this->assertTrue(password_verify('staging-pw', $row['password']));
        }
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM employees WHERE password = 'SUPER-OWN-HASH'"), 'super has no production hash left');
        $this->assertSame(4, $done['employees']);
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM employees WHERE password = '!radiance-id'"));
        // Radiance ID
        $state = $this->db->query('SELECT retired_at, back_at, back_pending, signed_step, signed_step_at FROM rpos_iam_cache_state')->fetch(PDO::FETCH_NUM);
        $this->assertSame([null, null, 0, null, 0], array_map(static fn ($v) => $v === null ? null : (int) $v, [$state[0], $state[1], $state[2], $state[3], $state[4]]));
        foreach (['rpos_iam_cache', 'rpos_iam_outbox', 'rpos_iam_compare', 'rpos_iam_decide', 'rpos_iam_epoch', 'rpos_iam_banned'] as $table) {
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $table"), $table);
        }
        // app_config
        foreach (['smtp_pass', 'mailchimp_api_key', 'mailchimp_list_id', 'gcaptcha_secret_key'] as $key) {
            $this->assertSame('', $this->value("SELECT value FROM app_config WHERE key = '$key'"), $key);
        }
        $this->assertSame('0', $this->value("SELECT value FROM app_config WHERE key = 'gcaptcha_enable'"));
        $this->assertSame('smtp.shop.example', $this->value("SELECT value FROM app_config WHERE key = 'smtp_host'"), 'other settings stay');
        $this->assertSame('STAGING · Juan Store', $this->value("SELECT value FROM app_config WHERE key = 'company'"));
        // people: contact masked, names kept
        $this->assertSame('p2@staging.invalid', $this->value('SELECT email FROM people WHERE person_id = 2'));
        $this->assertSame('09000000002', $this->value('SELECT phone_number FROM people WHERE person_id = 2'));
        $this->assertSame('090012345678', $this->value('SELECT phone_number FROM people WHERE person_id = 12345678'));
        $this->assertSame(['', '', '', ''], $this->db->query('SELECT address_1, address_2, zip, comments FROM people WHERE person_id = 2')->fetch(PDO::FETCH_NUM));
        $this->assertSame('Olivia', $this->value('SELECT first_name FROM people WHERE person_id = 2'));
        $this->assertSame(['', '', ''], $this->db->query('SELECT city, state, country FROM people WHERE person_id = 2')->fetch(PDO::FETCH_NUM));
        // devices and push: the paired phone is gone, not only its token
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_phones'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_push_queue'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_passkeys'));
    }

    public function test_contacts_are_masked_and_the_shape_stays(): void
    {
        rpos_staging_sanitize($this->db, $this->hash);
        // TINs: still 9+ digits so the BIR reports read one; empty stays empty
        $this->assertSame('000-000-002', $this->value('SELECT tax_id FROM customers WHERE person_id = 2'));
        $this->assertSame('', $this->value('SELECT tax_id FROM customers WHERE person_id = 3'));
        $this->assertSame('000-000-003', $this->value('SELECT tax_id FROM suppliers WHERE person_id = 3'));
        $this->assertSame('STG-2', $this->value('SELECT account_number FROM customers WHERE person_id = 2'));
        $this->assertNull($this->value('SELECT account_number FROM customers WHERE person_id = 3'));
        $this->assertSame('STG-3', $this->value('SELECT account_number FROM suppliers WHERE person_id = 3'));
        // names stay
        $this->assertSame('Santos Trading', $this->value('SELECT company_name FROM customers WHERE person_id = 2'));
        $this->assertSame('Dela Cruz Foods', $this->value('SELECT company_name FROM suppliers WHERE person_id = 3'));
        $this->assertSame('Agency X', $this->value('SELECT agency_name FROM suppliers WHERE person_id = 3'));
        $this->assertSame('Dela Cruz Foods Inc', $this->value('SELECT registered_name FROM rpos_bir_suppliers WHERE person_id = 3'));
        $this->assertSame('Maria Santos', $this->value('SELECT name FROM rpos_discount_buyers WHERE sale_id = 1'));
        // SC/PWD/SP buyers of a completed sale (a trigger locks them): ID non-empty, TIN-shaped, year kept
        $this->assertSame(['STG-1', '000-000-001', 'Child STG-1', '2023-01-01'], $this->db->query('SELECT id_number, tin, child_name, child_birth_date FROM rpos_discount_buyers WHERE sale_id = 1')->fetch(PDO::FETCH_NUM));
        $this->assertSame('STG-2', $this->value('SELECT id_number FROM rpos_discount_buyer_ids WHERE person_id = 2'));
        $this->assertSame(['', ''], $this->db->query('SELECT registered_address, zip FROM rpos_bir_suppliers WHERE person_id = 3')->fetch(PDO::FETCH_NUM));
        // free text, a completed sale's comment included (its lock trigger put back after)
        $this->assertSame('', $this->value('SELECT comment FROM sales WHERE sale_id = 1'));
        $this->assertSame('', $this->value('SELECT comment FROM sales WHERE sale_id = 2'));
        $this->assertSame('', $this->value('SELECT comment FROM receivings WHERE receiving_id = 1'));
        $this->assertSame('', $this->value('SELECT trans_comment FROM inventory'));
        $this->assertSame(['', 'order-1@staging.invalid'], $this->db->query('SELECT comment, sent_to FROM rpos_orders')->fetch(PDO::FETCH_NUM));
        $this->assertSame('', $this->value('SELECT note FROM rpos_cash_moves'));
        // sessions, sightings, events deleted
        foreach (['sessions', 'rpos_clock_seen', 'rpos_events'] as $table) {
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $table"), $table);
        }
        // the activity log: ip and before/after gone, rows stay, item.price rows keep their JSON
        $this->assertSame(2, (int) $this->value('SELECT COUNT(*) FROM rpos_activity'));
        $this->assertSame('', $this->value("SELECT group_concat(ip, '') FROM rpos_activity"));
        $this->assertNull($this->value("SELECT before_json FROM rpos_activity WHERE action = 'people.update'"));
        $this->assertNull($this->value("SELECT after_json FROM rpos_activity WHERE action = 'people.update'"));
        $this->assertSame('{"price":100}', $this->value("SELECT before_json FROM rpos_activity WHERE action = 'item.price'"));
        // the sync log's row JSON no longer undoes the people mask
        $this->assertSame([null, null, null], $this->db->query('SELECT data, cols, delta FROM rpos_sync_log')->fetch(PDO::FETCH_NUM));
        $this->assertNull($this->value('SELECT lost_value FROM rpos_sync_conflicts'));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM rpos_sync_log'));
        // the locks are back: a completed sale, its buyer and the log are still never changed
        foreach (['rpos_sales__locked_update', 'rpos_discount_buyers__locked_update', 'rpos_activity__no_update'] as $trigger) {
            $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = '$trigger'"), $trigger);
        }
        $this->expectException(PDOException::class);
        $this->db->exec("UPDATE sales SET comment = 'edited' WHERE sale_id = 1");
    }

    public function test_device_secrets_are_gone(): void
    {
        rpos_staging_sanitize($this->db, $this->hash);
        $this->assertNull($this->value('SELECT device_token FROM rpos_machines'), 'the BIR machine token');
        $this->assertSame('Till 1', $this->value('SELECT name FROM rpos_machines'));
        foreach (['rpos_devices', 'rpos_device_people', 'rpos_device_links', 'rpos_device_sigs', 'rpos_clock_devices', 'rpos_web_passes',
            'rpos_phones', 'rpos_phone_links', 'rpos_phone_sigs', 'rpos_push_queue', 'rpos_passkeys'] as $table) {
            $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $table"), $table);
        }
    }

    public function test_a_failed_run_keeps_the_lock_triggers(): void
    {
        $this->db->exec("DROP TABLE rpos_sync_conflicts");
        $this->db->exec('CREATE TABLE rpos_sync_conflicts (lost_value TEXT NOT NULL)'); // setting NULL now fails, after the triggers were dropped
        $this->db->exec("INSERT INTO rpos_sync_conflicts VALUES ('x')");
        try {
            rpos_staging_sanitize($this->db, $this->hash);
            $this->fail('the NOT NULL column should have failed the run');
        } catch (PDOException) {
            $this->assertSame(3, (int) $this->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN ('rpos_sales__locked_update', 'rpos_discount_buyers__locked_update', 'rpos_activity__no_update')"));
            $this->assertSame('call 0917 123 4567', $this->value('SELECT comment FROM sales WHERE sale_id = 1'), 'nothing of a failed run is kept');
        }
    }

    public function test_a_second_run_changes_nothing_and_the_name_is_prefixed_once(): void
    {
        rpos_staging_sanitize($this->db, $this->hash);
        $before = [$this->value('SELECT group_concat(password) FROM employees'), $this->value('SELECT group_concat(email || phone_number) FROM people')];
        $again = rpos_staging_sanitize($this->db, $this->hash);
        $this->assertSame($before, [$this->value('SELECT group_concat(password) FROM employees'), $this->value('SELECT group_concat(email || phone_number) FROM people')]);
        $this->assertSame('STAGING · Juan Store', $this->value("SELECT value FROM app_config WHERE key = 'company'"));
        $this->assertEquals(['config' => 0, 'people' => 0, 'iam' => 0, 'contacts' => 0, 'devices' => 0], array_diff_key($again, ['employees' => 1]));
    }

    public function test_a_copy_without_those_tables_or_columns_is_skipped_not_failed(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE people (person_id INTEGER PRIMARY KEY, email TEXT)'); // no phone_number: skipped whole
        $db->exec("INSERT INTO people VALUES (1, 'a@b.c')");
        $this->assertSame(['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'contacts' => 0, 'devices' => 0], rpos_staging_sanitize($db, $this->hash));
        $this->assertSame('a@b.c', $db->query('SELECT email FROM people')->fetchColumn());
    }

    public function test_only_a_bcrypt_hash_is_taken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        rpos_staging_sanitize($this->db, 'staging-pw');
    }

    public function test_the_command_line(): void
    {
        $this->db = new PDO('sqlite::memory:'); // close ours so the file is free
        $run = fn (string $dir, string $hash): array => (function () use ($dir, $hash): array {
            exec('RPOS_STAGING_PASSWORD_HASH=' . escapeshellarg($hash) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/staging-sanitize.php') . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);

            return [$code, implode("\n", $out)];
        })();
        [$code, $said] = $run($this->dir, $this->hash);
        $this->assertSame(0, $code, $said);
        $this->assertMatchesRegularExpression('/^staging-sanitize rpos-sanitize-[0-9a-f]+: employees=4 iam=\d+ config=\d+ people=\d+ contacts=\d+ devices=\d+$/', $said);
        [$code] = $run($this->dir, 'plain');
        $this->assertSame(2, $code, 'not a bcrypt hash');
        // a folder whose .env is not staging is never touched
        file_put_contents($this->dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\n");
        [$code, $said] = $run($this->dir, $this->hash);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('does not say RPOS_STAGING=1', $said);
    }
}

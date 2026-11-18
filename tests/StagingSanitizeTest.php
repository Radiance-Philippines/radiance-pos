<?php
use PHPUnit\Framework\TestCase;
use Radiance\TimeClock;

require_once dirname(__DIR__) . '/tools/migrate.php';
require_once dirname(__DIR__) . '/tools/staging-sanitize.php';

/*
 * tools/staging-sanitize.php (radiance-flow#16): a fixture shop file built from the real migrations, sanitized; every rule,
 * the second run, `super`, a copy older than some tables, and the command line's own refusals. Names, chat, notices and
 * punch GPS are hidden too (owner, 2026-11-17, Data Privacy Act); usernames and business names stay.
 */
final class StagingSanitizeTest extends TestCase
{
    private string $dir;
    private PDO $db;
    private string $hash;

    /** every trigger the sanitizer drops and creates again */
    private const LOCKS = ['rpos_sales__locked_update', 'rpos_discount_buyers__locked_update', 'rpos_activity__no_update', 'rpos_voids__no_update',
        'rpos_sale_returns__no_update', 'rpos_wallet_entries__locked_update', 'rpos_punches__no_update', 'rpos_punch_fixes__no_update'];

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
        // names, chat, notices, GPS (owner, 2026-11-17): a supplier's contact (4), a customer only (5), real-looking text everywhere
        $db->exec("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES (4, 'Ben', 'Reyes', '0917 000 0004', 'ben@supplier.example', '', '', '', '', '', '', ''), (5, 'Carla', 'Lim', '0917 000 0005', 'carla@mail.example', '', '', '', '', '', '', '')");
        $db->exec("INSERT INTO suppliers (person_id, company_name, agency_name, account_number, tax_id, category) VALUES (4, 'Reyes Wholesale', '', 'S-4', '', 0)");
        $db->exec("INSERT INTO customers (person_id, company_name, account_number, tax_id, employee_id) VALUES (5, 'Lim Sari-Sari', NULL, '', 1)");
        $db->exec("INSERT INTO rpos_chat_threads (thread_id, kind, location_id, created_at) VALUES (1, 'location', 1, '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_chat_messages (message_id, thread_id, person_id, body, created_at) VALUES (1, 1, 2, 'Ana Santos owes 500, call 0917 123 4567 @Olivia', '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_chat_files (file_id, message_id, thread_id, kind, name, path, thumb, mime, size, created_at) VALUES (7, 1, 1, 'document', 'Maria Santos receipt.pdf', 'ab/cd', NULL, 'application/pdf', 10, '2026-01-01 00:00:00')");
        $db->exec("INSERT INTO rpos_chat_mentions (message_id, kind, ref_id, label, sub) VALUES (1, 'sale', 1, 'POS 1 · Maria Santos', 'Maria Santos')");
        $db->exec("INSERT INTO rpos_chat_people (message_id, person_id, label) VALUES (1, 2, '@Olivia')");
        $db->exec("INSERT INTO notices (notice_id, category, title, message, author_id) VALUES (1, 'MEMO', 'Ana Santos is on leave', 'Reach Ana on 0917 123 4567', 2)");
        $db->exec("INSERT INTO rpos_punches (punch_id, person_id, location_id, kind, at, phone_id, lat, lng, accuracy, distance, \"window\", prev_hash, hash) VALUES (1, 2, 1, 'in', '2026-01-02 08:00:00', 1, 14.554729, 121.024445, 12.5, 37, 5, 'x', 'y'), (2, 2, 1, 'out', '2026-01-02 17:00:00', 1, 14.554801, 121.024501, 8.0, 41, 6, 'x', 'y')");
        $db->exec("INSERT INTO rpos_punches (person_id, location_id, kind, at, phone_id, lat, lng, accuracy, distance, \"window\", prev_hash, hash, proof) VALUES (2, 1, 'in', '2026-01-03 08:00:00', 1, 0, 0, 0, -1, 7, 'x', 'y', 'wifi')");
        $db->exec("INSERT INTO rpos_punch_fixes (punch_id, person_id, location_id, kind, at, reason, made_by, made_at, prev_hash, hash) VALUES (NULL, 2, 1, 'in', '2026-01-04 08:00:00', 'Ana saw him come in at 8', 1, '2026-01-04 09:00:00', 'x', 'y')");
        $db->exec("INSERT INTO rpos_punch_refusals (person_id, phone_id, location_id, at, reason, distance, accuracy) VALUES (2, 1, 1, '2026-01-02 07:00:00', 'away', 900, 15.5), (2, 1, 1, '2026-01-02 07:05:00', 'no_spot', NULL, NULL)");
        $db->exec("INSERT INTO rpos_voids (sale_id, was_status, voided_at, voided_by, reason_code, reason_text) VALUES (1, 0, '2026-01-01 10:00:00', 1, 'other', 'Maria Santos changed her mind')");
        $db->exec("INSERT INTO rpos_sale_returns (sale_id, reason_code, reason_text, created_by, created_at) VALUES (9, 'other', 'Carla Lim brought it back', 1, '2026-01-01 10:00:00')");
        $db->exec("INSERT INTO rpos_wallet_entries (wallet_id, kind, reason, customer_last4, created_at, voided_at, voided_by, void_reason) VALUES (1, 'cash_in', 'for Ana', '1234', '2026-01-01 00:00:00', '2026-01-01 01:00:00', 1, 'Ana typed it wrong')");
        $db->exec("INSERT INTO rpos_cash_moves (cashup_id, direction, amount, note, person_id, created_at, voided_at, voided_by, void_reason) VALUES (1, 'in', 100, '', 2, '2026-01-01 00:00:00', '2026-01-01 01:00:00', 1, 'told by Carlo')");
        $db->exec("INSERT INTO rpos_activity (at, person_id, action, summary) VALUES ('2026-01-01 00:00:02', 2, 'phone.approved', 'Olivia Santos · Pixel 7'), ('2026-01-01 00:00:03', 2, 'item.price', 'Coke 1.5L · price: 100 → 120')");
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
        // people: contact masked, names hidden (test_names_chat_notices_and_gps_are_hidden)
        $this->assertSame('p2@staging.invalid', $this->value('SELECT email FROM people WHERE person_id = 2'));
        $this->assertSame('09000000002', $this->value('SELECT phone_number FROM people WHERE person_id = 2'));
        $this->assertSame('090012345678', $this->value('SELECT phone_number FROM people WHERE person_id = 12345678'));
        $this->assertSame(['', '', '', ''], $this->db->query('SELECT address_1, address_2, zip, comments FROM people WHERE person_id = 2')->fetch(PDO::FETCH_NUM));
        $this->assertSame('Staff 2', $this->value("SELECT first_name || ' ' || last_name FROM people WHERE person_id = 2"), 'names are hidden now');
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
        $this->assertSame('Buyer 1', $this->value('SELECT name FROM rpos_discount_buyers WHERE sale_id = 1'));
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
        $this->assertSame(4, (int) $this->value('SELECT COUNT(*) FROM rpos_activity'));
        $this->assertSame('', $this->value("SELECT group_concat(ip, '') FROM rpos_activity"));
        $this->assertNull($this->value("SELECT before_json FROM rpos_activity WHERE action = 'people.update'"));
        $this->assertNull($this->value("SELECT after_json FROM rpos_activity WHERE action = 'people.update'"));
        $this->assertSame('{"price":100}', $this->value("SELECT before_json FROM rpos_activity WHERE action = 'item.price'"));
        // the sync log's row JSON no longer undoes the people mask
        $this->assertSame([null, null, null], $this->db->query('SELECT data, cols, delta FROM rpos_sync_log')->fetch(PDO::FETCH_NUM));
        $this->assertNull($this->value('SELECT lost_value FROM rpos_sync_conflicts'));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM rpos_sync_log'));
        // the locks are back: a completed sale, its buyer and the log are still never changed
        foreach (self::LOCKS as $trigger) {
            $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = '$trigger'"), $trigger);
        }
        $this->expectException(PDOException::class);
        $this->db->exec("UPDATE sales SET comment = 'edited' WHERE sale_id = 1");
    }

    private function chain(string $prev, array $fields): string
    {
        return hash('sha256', $prev . '|' . implode('|', $fields));
    }

    /** The kitchen's free text (migration 0076, #392; docs/KITCHEN.md section 6 "Staging"): every note and reason blank, the rest kept */
    public function test_the_kitchens_free_text_is_blank_and_the_names_stay(): void
    {
        $this->db->exec("INSERT INTO rpos_kitchen_stations (station_id, name, copies) VALUES (1, 'Kitchen', 2)");
        $this->db->exec("INSERT INTO rpos_kitchen_routes (category, station_id) VALUES ('Mains', 1)");
        $this->db->exec("INSERT INTO rpos_kitchen_sends (send_id, sale_id, sent_by, sent_at, note) VALUES ('s-1', 5, 2, '2026-11-18 10:00:00', 'for Mr. Cruz, birthday, call 0917 123 4567')");
        $this->db->exec("INSERT INTO rpos_kitchen_tickets (ticket_id, send_id, station_id, kind) VALUES (1, 's-1', 1, 'new')");
        $this->db->exec("INSERT INTO rpos_kitchen_lines (ticket_id, sale_id, line, item_id, name, qty, note) VALUES (1, 5, 1, 3, 'Adobo', 2, 'no onions, Ana is allergic'), (1, 5, 2, 4, 'Rice', 1, '')");
        $this->db->exec("INSERT INTO rpos_kitchen_voids (ticket_id, line, reason, \"by\", at) VALUES (1, 2, 'Ana changed her mind', 2, '2026-11-18 10:05:00')");
        rpos_staging_sanitize($this->db, $this->hash);
        $this->assertSame('', $this->value('SELECT note FROM rpos_kitchen_sends'));
        $this->assertSame(['', ''], $this->db->query('SELECT note FROM rpos_kitchen_lines ORDER BY line')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('', $this->value('SELECT reason FROM rpos_kitchen_voids'));
        // what is not free text stays: the business names, the quantities, who and when, the lines as sent
        $this->assertSame('Kitchen', $this->value('SELECT name FROM rpos_kitchen_stations'));
        $this->assertSame('Mains', $this->value('SELECT category FROM rpos_kitchen_routes'));
        $this->assertSame(['Adobo', 'Rice'], $this->db->query('SELECT name FROM rpos_kitchen_lines ORDER BY line')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(['s-1', '5', '2', '2026-11-18 10:00:00'], array_map('strval', $this->db->query('SELECT send_id, sale_id, sent_by, sent_at FROM rpos_kitchen_sends')->fetch(PDO::FETCH_NUM)));
        $this->assertSame(['2', '2026-11-18 10:05:00'], array_map('strval', $this->db->query('SELECT "by", at FROM rpos_kitchen_voids')->fetch(PDO::FETCH_NUM)));
        // safe twice: a second run has nothing left to change
        $again = rpos_staging_sanitize($this->db, $this->hash);
        $this->assertSame(0, $again['contacts']);
        $this->assertSame('', $this->value('SELECT note FROM rpos_kitchen_sends'));
    }

    /** A copy from before the kitchen has none of its tables: the steps are skipped, not failed (the file's own rule) */
    public function test_a_copy_before_the_kitchen_is_skipped_not_failed(): void
    {
        foreach (['rpos_kitchen_voids', 'rpos_kitchen_lines', 'rpos_kitchen_tickets', 'rpos_kitchen_sends'] as $table) {
            $this->db->exec('DROP TABLE ' . $table);
        }
        $done = rpos_staging_sanitize($this->db, $this->hash);
        $this->assertArrayHasKey('contacts', $done);
        $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM employees WHERE username = 'olivia'"));
    }

    public function test_names_chat_notices_and_gps_are_hidden(): void
    {
        $zero = str_repeat('0', 64);
        rpos_staging_sanitize($this->db, $this->hash);
        // people: a role and the id; usernames and business names stay
        $names = $this->db->query("SELECT person_id, first_name || ' ' || last_name FROM people ORDER BY person_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([1 => 'Staff 1', 2 => 'Staff 2', 3 => 'Staff 3', 4 => 'Supplier 4', 5 => 'Customer 5', 12345678 => 'Staff 12345678'], array_map('strval', $names));
        $this->assertSame(['marker', 'oldtimer', 'olivia', 'super'], $this->db->query('SELECT username FROM employees ORDER BY username')->fetchAll(PDO::FETCH_COLUMN), 'usernames stay');
        $this->assertSame('Reyes Wholesale', $this->value('SELECT company_name FROM suppliers WHERE person_id = 4'));
        $this->assertSame('Lim Sari-Sari', $this->value('SELECT company_name FROM customers WHERE person_id = 5'));
        $this->assertSame('Juan Store', substr((string) $this->value("SELECT value FROM app_config WHERE key = 'company'"), -10), 'the shop name stays');
        // chat
        $this->assertSame('(hidden on staging)', $this->value('SELECT body FROM rpos_chat_messages'));
        $this->assertSame('file-7', $this->value('SELECT name FROM rpos_chat_files'));
        $this->assertSame(['(hidden on staging)', ''], $this->db->query('SELECT label, sub FROM rpos_chat_mentions')->fetch(PDO::FETCH_NUM));
        $this->assertSame('Person 2', $this->value('SELECT label FROM rpos_chat_people'));
        // notices
        $this->assertSame(['Notice 1', '(hidden on staging)'], $this->db->query('SELECT title, message FROM notices')->fetch(PDO::FETCH_NUM));
        // punches: no place; a Wi-Fi punch keeps -1; the chains are whole again
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_punches WHERE lat <> 0 OR lng <> 0 OR accuracy <> 0 OR distance > 0'));
        $this->assertSame(-1, (int) $this->value("SELECT distance FROM rpos_punches WHERE proof = 'wifi'"));
        $h1 = $this->chain($zero, [2, 1, 'in', '2026-01-02 08:00:00', 1, '0.000000', '0.000000', '0', 0, 5]);
        $h2 = $this->chain($h1, [2, 1, 'out', '2026-01-02 17:00:00', 1, '0.000000', '0.000000', '0', 0, 6]);
        $h3 = $this->chain($h2, [2, 1, 'in', '2026-01-03 08:00:00', 1, '0.000000', '0.000000', '0', -1, 7, 'wifi']);
        $this->assertSame([$h1, $h2, $h3], $this->db->query('SELECT hash FROM rpos_punches ORDER BY punch_id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame($h1, $this->value('SELECT prev_hash FROM rpos_punches WHERE punch_id = 2'));
        $this->assertSame('(hidden on staging)', $this->value('SELECT reason FROM rpos_punch_fixes'));
        $this->assertSame($this->chain($zero, ['', 2, 1, 'in', '2026-01-04 08:00:00', '(hidden on staging)', 1, '2026-01-04 09:00:00']), $this->value('SELECT hash FROM rpos_punch_fixes'));
        $this->assertSame([[null, null], [null, null]], $this->db->query('SELECT distance, accuracy FROM rpos_punch_refusals')->fetchAll(PDO::FETCH_NUM));
        $this->assertSame('away', $this->value('SELECT reason FROM rpos_punch_refusals WHERE refusal_id = 1'), 'the refusal code stays');
        // the other copies of a name: the activity summary (an item.price row keeps its), reasons typed with a void, a return, a wallet entry
        $this->assertSame('', $this->value("SELECT summary FROM rpos_activity WHERE action = 'phone.approved'"));
        $this->assertSame('Coke 1.5L · price: 100 → 120', $this->value("SELECT summary FROM rpos_activity WHERE action = 'item.price' AND at = '2026-01-01 00:00:03'"));
        $this->assertSame('', $this->value('SELECT reason_text FROM rpos_voids'));
        $this->assertSame('other', $this->value('SELECT reason_code FROM rpos_voids'));
        $this->assertSame('', $this->value('SELECT reason_text FROM rpos_sale_returns'));
        $this->assertSame(['', '', ''], $this->db->query('SELECT reason, customer_last4, void_reason FROM rpos_wallet_entries')->fetch(PDO::FETCH_NUM));
        $this->assertSame('', $this->value('SELECT void_reason FROM rpos_cash_moves'));
        // every lock is back, and still bites
        foreach (self::LOCKS as $trigger) {
            $this->assertSame(1, (int) $this->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = '$trigger'"), $trigger);
        }
        $this->expectException(PDOException::class);
        $this->db->exec("UPDATE rpos_punches SET lat = 1 WHERE punch_id = 1");
    }

    public function test_a_second_run_changes_no_name_chat_notice_or_gps(): void
    {
        rpos_staging_sanitize($this->db, $this->hash);
        $dump = fn (): array => [
            $this->db->query('SELECT * FROM people ORDER BY person_id')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_chat_messages')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_chat_files')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_chat_mentions')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM notices')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_punches')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_punch_fixes')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_punch_refusals')->fetchAll(PDO::FETCH_NUM),
            $this->db->query('SELECT * FROM rpos_discount_buyers')->fetchAll(PDO::FETCH_NUM),
        ];
        $first = $dump();
        $again = rpos_staging_sanitize($this->db, $this->hash);
        $this->assertSame($first, $dump());
        $this->assertSame([0, 0], [$again['names'], $again['gps']]);
    }

    /** the punches and the fix made by core/TimeClock itself (its own hash and fields): after the sanitizer, TimeClock still reads both chains whole */
    public function test_the_real_time_clock_still_finds_both_chains_whole(): void
    {
        $file = $this->dir . '/clock.sqlite';
        $db = Db::connect('clocksanitize', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        foreach (['0028_time_clock.sql', '0036_clock_wifi.sql'] as $migration) {
            $db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(dirname(__DIR__) . '/migrations/' . $migration)));
        }
        $db->pdo()->exec('CREATE TABLE shop_app_config ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL)');
        $db->pdo()->exec("INSERT INTO shop_app_config (\"key\", \"value\") VALUES ('rpos_time_clock', '1')");
        $key = 'a-test-key-not-the-shops';
        $spot = [13.9411, 121.1631];
        TimeClock::set_spot($db, 1, $spot[0], $spot[1], 100, 2, '2026-10-31 08:00:00');
        TimeClock::set_device($db, 1, 'Front counter PC', 2, '2026-10-31 08:00:00');
        $phone = ['phone_id' => 5, 'person_id' => 3, 'attested' => 'tee'];
        $body = static fn (int $now, array $over = []): array => $over + ['qr' => TimeClock::qr('pgt', 1, TimeClock::window($now), $key), 'lat' => $spot[0] + 0.0002, 'lng' => $spot[1], 'accuracy' => 12.0, 'age' => 3, 'mock' => false];
        $now = strtotime('2026-11-01 08:00:00');
        $r1 = TimeClock::punch($db, 'pgt', $phone, $body($now), $now, $key);
        $now += 3600;
        TimeClock::seen($db, 1, '203.0.113.7', $now - 40);
        $r2 = TimeClock::punch($db, 'pgt', $phone, $body($now, ['lat' => null, 'lng' => null, 'accuracy' => null, 'age' => null]), $now, $key, '203.0.113.7');
        $now += 3600;
        $r3 = TimeClock::punch($db, 'pgt', $phone, $body($now), $now, $key);
        $this->assertSame(['location', 'wifi', 'location'], [$r1['proof'], $r2['proof'], $r3['proof']]);
        $this->assertNotNull(TimeClock::fix($db, $r3['punch_id'], 3, 1, 'void', '2026-11-01 10:00:00', 'Ana Santos tapped by mistake', 2, '2026-11-01 11:00:00'));
        $this->assertNotNull(TimeClock::fix($db, null, 3, 1, 'out', '2026-11-01 17:00:00', 'Phone died, Ben saw her leave', 2, '2026-11-01 18:00:00'));
        $this->assertNull(TimeClock::broken($db), 'the fixture itself is whole');
        $this->assertGreaterThan(0, (float) $db->value('SELECT MAX(lat) FROM {rpos_punches}'));

        rpos_staging_sanitize($db->pdo(), $this->hash, 'shop_');

        $this->assertNull(TimeClock::broken($db), 'both chains are whole after the sanitizer');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {rpos_punches} WHERE lat <> 0 OR lng <> 0 OR accuracy <> 0 OR distance > 0'));
        $this->assertSame(-1, (int) $db->value("SELECT distance FROM {rpos_punches} WHERE proof = 'wifi'"));
        $this->assertSame(['(hidden on staging)'], array_values(array_unique(array_column($db->select('SELECT reason FROM {rpos_punch_fixes}'), 'reason'))));
        $before = $db->select('SELECT hash FROM {rpos_punches} ORDER BY punch_id');
        rpos_staging_sanitize($db->pdo(), $this->hash, 'shop_');
        $this->assertSame($before, $db->select('SELECT hash FROM {rpos_punches} ORDER BY punch_id'));
        $this->assertNull(TimeClock::broken($db));
        $db = null;
    }

    public function test_a_readings_stored_cashier_name_is_hidden(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE people (person_id INTEGER PRIMARY KEY, first_name TEXT NOT NULL, last_name TEXT NOT NULL, email TEXT, phone_number TEXT, address_1 TEXT, address_2 TEXT, zip TEXT, comments TEXT)');
        $db->exec('CREATE TABLE employees (person_id INTEGER PRIMARY KEY)');
        $db->exec('CREATE TABLE rpos_z_readings (z_id INTEGER PRIMARY KEY, figures TEXT NOT NULL)');
        $db->exec("INSERT INTO people VALUES (7, 'Ana', 'Santos', '', '', '', '', '', '')");
        $db->exec('INSERT INTO employees VALUES (7)');
        $db->exec("INSERT INTO rpos_z_readings VALUES (1, '{\"head\":{\"company\":\"Juan Store\"},\"lines\":[[\"Cashier:\",\"Ana Santos\"]]}')");
        rpos_staging_sanitize($db, $this->hash);
        $figures = (string) $db->query('SELECT figures FROM rpos_z_readings')->fetchColumn();
        $this->assertStringNotContainsString('Ana', $figures);
        $this->assertSame(['head' => ['company' => 'Juan Store'], 'lines' => [['Cashier:', 'Staff 7']]], json_decode($figures, true));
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
            $this->assertSame(count(self::LOCKS), (int) $this->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN ('" . implode("', '", self::LOCKS) . "')"));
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
        $this->assertEquals(['config' => 0, 'people' => 0, 'iam' => 0, 'contacts' => 0, 'devices' => 0, 'names' => 0, 'gps' => 0], array_diff_key($again, ['employees' => 1]));
    }

    public function test_a_copy_without_those_tables_or_columns_is_skipped_not_failed(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE people (person_id INTEGER PRIMARY KEY, email TEXT)'); // no phone_number: skipped whole
        $db->exec("INSERT INTO people VALUES (1, 'a@b.c')");
        $this->assertSame(['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'contacts' => 0, 'devices' => 0, 'names' => 0, 'gps' => 0], rpos_staging_sanitize($db, $this->hash));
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
        // the command only touches a marked staging copy (see the next test): the fixture moves into that layout
        $root = sys_get_temp_dir() . '/rpos-sanitize-cli-' . bin2hex(random_bytes(4));
        mkdir($root . '/radiance-pos/tenants', 0777, true);
        file_put_contents($root . '/radiance-pos/STAGING', '');
        $moved = $root . '/radiance-pos/tenants/' . basename($this->dir);
        rename($this->dir, $moved);
        $this->dir = $moved; // tearDown removes it
        $run = fn (string $dir, string $hash): array => (function () use ($dir, $hash, $root): array {
            exec('RPOS_STAGING_SANITIZE_TEST_ROOT=' . escapeshellarg($root) . ' RPOS_STAGING_PASSWORD_HASH=' . escapeshellarg($hash) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/staging-sanitize.php') . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);

            return [$code, implode("\n", $out)];
        })();
        [$code, $said] = $run($this->dir, $this->hash);
        $this->assertSame(0, $code, $said);
        $this->assertMatchesRegularExpression('/^staging-sanitize rpos-sanitize-[0-9a-f]+: employees=4 iam=\d+ config=\d+ people=\d+ contacts=\d+ devices=\d+ names=\d+ gps=\d+$/', $said);
        [$code] = $run($this->dir, 'plain');
        $this->assertSame(2, $code, 'not a bcrypt hash');
        // a folder whose .env is not staging is never touched
        file_put_contents($this->dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\n");
        [$code, $said] = $run($this->dir, $this->hash);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('does not say RPOS_STAGING=1', $said);
        exec('rm -rf ' . escapeshellarg($root));
    }

    /** The CLI refuses anything but a staging copy (PM review): each guard on its own, and the file stays byte for byte */
    public function test_the_command_refuses_anything_but_a_marked_staging_copy(): void
    {
        $root = sys_get_temp_dir() . '/rpos-sanitize-root-' . bin2hex(random_bytes(4));
        $home = $root . '/radiance-pos';
        $tenant = $home . '/tenants/shop';
        $elsewhere = sys_get_temp_dir() . '/rpos-sanitize-elsewhere-' . bin2hex(random_bytes(4));
        mkdir($tenant, 0777, true);
        mkdir($elsewhere . '/radiance-pos/tenants/shop', 0777, true);
        $this->db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        foreach ([$tenant, $elsewhere . '/radiance-pos/tenants/shop'] as $d) {
            copy($this->dir . '/pos.sqlite', $d . '/pos.sqlite');
            copy($this->dir . '/.env', $d . '/.env');
        }
        $outside = $root . '/other.sqlite';
        copy($this->dir . '/pos.sqlite', $outside);
        $run = function (string $dir, string $file, bool $test_root = true): array {
            $env = 'RPOS_STAGING_PASSWORD_HASH=' . escapeshellarg($this->hash) . ($test_root ? ' RPOS_STAGING_SANITIZE_TEST_ROOT=' . escapeshellarg(dirname($dir, 3)) : ' RPOS_STAGING_SANITIZE_TEST_ROOT=');
            exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/staging-sanitize.php') . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

            return [$code, implode("\n", $out)];
        };
        $same = fn (string $file): string => (string) sha1_file($file);
        try {
            $before = $same($tenant . '/pos.sqlite');
            // 1. no STAGING marker in the home that holds the dir
            [$code, $said] = $run($tenant, $tenant . '/pos.sqlite');
            $this->assertSame(2, $code, $said);
            $this->assertStringContainsString('REFUSED: no STAGING marker', $said);
            $this->assertSame($before, $same($tenant . '/pos.sqlite'));
            file_put_contents($home . '/STAGING', '');
            // 2. a db file outside the tenant dir (e.g. a paying shop's file named next to a staging dir)
            [$code, $said] = $run($tenant, $outside);
            $this->assertSame(2, $code, $said);
            $this->assertStringContainsString('is not inside', $said);
            $this->assertSame($before, $same($outside));
            // 3. a tenant dir outside the staging root, even with its own marker
            file_put_contents($elsewhere . '/radiance-pos/STAGING', '');
            [$code, $said] = $run($elsewhere . '/radiance-pos/tenants/shop', $elsewhere . '/radiance-pos/tenants/shop/pos.sqlite', false);
            $this->assertSame(2, $code, $said);
            $this->assertStringContainsString('REFUSED', $said, 'without the test root: not ribs02, or not under /srv/data/staging/');
            $this->assertSame($before, $same($elsewhere . '/radiance-pos/tenants/shop/pos.sqlite'));
            // 4. all guards hold: it runs
            [$code, $said] = $run($tenant, $tenant . '/pos.sqlite');
            $this->assertSame(0, $code, $said);
            $this->assertNotSame($before, $same($tenant . '/pos.sqlite'));
        } finally {
            exec('rm -rf ' . escapeshellarg($root) . ' ' . escapeshellarg($elsewhere));
        }
    }
}

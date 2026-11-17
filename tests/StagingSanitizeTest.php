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

        return $db;
    }

    private function value(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    public function test_every_rule(): void
    {
        $done = rpos_staging_sanitize($this->db, $this->hash);
        // employees: all but super get the staging hash, as bcrypt (hash_version 2); the plain password is nowhere
        foreach (['olivia', 'oldtimer', 'marker'] as $user) {
            $row = $this->db->query("SELECT password, hash_version FROM employees WHERE username = '$user'")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame($this->hash, $row['password'], $user);
            $this->assertSame(2, (int) $row['hash_version']);
            $this->assertTrue(password_verify('staging-pw', $row['password']));
        }
        $this->assertSame('SUPER-OWN-HASH', $this->value("SELECT password FROM employees WHERE username = 'super'"), 'super untouched');
        $this->assertSame(3, $done['employees']);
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
        $this->assertSame('Makati', $this->value('SELECT city FROM people WHERE person_id = 2'));
        // devices and push
        $this->assertSame('', $this->value('SELECT push_token FROM rpos_phones'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_push_queue'));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM rpos_passkeys'));
    }

    public function test_a_second_run_changes_nothing_and_the_name_is_prefixed_once(): void
    {
        rpos_staging_sanitize($this->db, $this->hash);
        $before = [$this->value('SELECT group_concat(password) FROM employees'), $this->value('SELECT group_concat(email || phone_number) FROM people')];
        $again = rpos_staging_sanitize($this->db, $this->hash);
        $this->assertSame($before, [$this->value('SELECT group_concat(password) FROM employees'), $this->value('SELECT group_concat(email || phone_number) FROM people')]);
        $this->assertSame('STAGING · Juan Store', $this->value("SELECT value FROM app_config WHERE key = 'company'"));
        $this->assertEquals(['config' => 0, 'people' => 0, 'iam' => 0, 'devices' => 0], array_diff_key($again, ['employees' => 1]));
    }

    public function test_a_copy_without_those_tables_or_columns_is_skipped_not_failed(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE people (person_id INTEGER PRIMARY KEY, email TEXT)'); // no phone_number: skipped whole
        $db->exec("INSERT INTO people VALUES (1, 'a@b.c')");
        $this->assertSame(['employees' => 0, 'iam' => 0, 'config' => 0, 'people' => 0, 'devices' => 0], rpos_staging_sanitize($db, $this->hash));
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
        $this->assertMatchesRegularExpression('/^staging-sanitize rpos-sanitize-[0-9a-f]+: employees=3 iam=\d+ config=\d+ people=4 devices=\d+$/', $said);
        [$code] = $run($this->dir, 'plain');
        $this->assertSame(2, $code, 'not a bcrypt hash');
        // a folder whose .env is not staging is never touched
        file_put_contents($this->dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\n");
        [$code, $said] = $run($this->dir, $this->hash);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('does not say RPOS_STAGING=1', $said);
    }
}

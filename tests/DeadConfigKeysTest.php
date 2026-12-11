<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/tools/migrate.php';

/**
 * #393: twelve configuration keys nothing reads any more are off the Configuration screens, out of the code and the
 * language files, out of the new-shop seed, and migration 0077 deletes them from every shop. default_tax_1/2 name and
 * rate are NOT among them: new items (modules/items) and the wallet fees (modules/cashups) still read them.
 */
final class DeadConfigKeysTest extends TestCase
{
    private const DEAD = [
        'login_form', 'fax', 'currency_code', 'recv_invoice_format', 'bir_ptu_date',
        'print_silently', 'print_header', 'print_footer', 'print_top_margin', 'print_left_margin', 'print_bottom_margin', 'print_right_margin',
    ];
    private const KEPT = ['default_tax_1_name', 'default_tax_1_rate', 'default_tax_2_name', 'default_tax_2_rate', 'print_delay_autoreturn', 'print_receipt_check_behaviour', 'company', 'timezone'];

    public function test_the_migration_removes_the_dead_keys_and_leaves_the_others(): void
    {
        $dir = dirname(__DIR__) . '/migrations';
        $files = rpos_migration_files($dir);
        $this->assertArrayHasKey(77, $files, 'migration 0077 exists');

        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec((string) file_get_contents($files[1]));
        $db->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        // every migration before 0077, then the old values in, as a shop that has them
        $before = sys_get_temp_dir() . '/rpos-deadkeys-' . bin2hex(random_bytes(4));
        mkdir($before);
        try {
            foreach ($files as $n => $file) {
                if ($n < 77) {
                    copy($file, $before . '/' . basename($file));
                }
            }
            rpos_migrate($db, $before);
            $insert = $db->prepare('INSERT INTO app_config (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value');
            foreach (array_merge(self::DEAD, self::KEPT) as $key) {
                $insert->execute([$key, 'old-' . $key]);
            }
            // 0079 (Turnstile) takes the reCAPTCHA keys out: not counted among what this one must leave
            $count = (int) $db->query("SELECT COUNT(*) FROM app_config WHERE key NOT LIKE 'gcaptcha!_%' ESCAPE '!'")->fetchColumn();
            $lines = rpos_migrate($db, $dir);
            $this->assertNotEmpty(preg_grep('/^applied 0077_dead_config_keys/', $lines), implode("\n", $lines));
            // the later migrations' own rows (0078 adds the return policy's, 0079 Turnstile's) are not what this one deleted
            $left = array_values(array_filter($db->query('SELECT key FROM app_config')->fetchAll(PDO::FETCH_COLUMN), static fn (string $k): bool => !str_starts_with($k, 'return_policy_') && !str_starts_with($k, 'turnstile_')));
            $this->assertSame([], array_values(array_intersect(self::DEAD, $left)), 'the dead keys are gone');
            $this->assertSame($count - count(self::DEAD), count($left), 'nothing else was deleted');
            foreach (self::KEPT as $key) {
                $this->assertSame('old-' . $key, $db->query("SELECT value FROM app_config WHERE key = '$key'")->fetchColumn(), "$key kept its value");
            }
            // the file applied again by hand deletes nothing more
            $db->exec((string) file_get_contents($files[77]));
            $this->assertSame($count - count(self::DEAD), (int) $db->query("SELECT COUNT(*) FROM app_config WHERE key NOT LIKE 'return\\_policy\\_%' ESCAPE '\\' AND key NOT LIKE 'turnstile\\_%' ESCAPE '\\'")->fetchColumn());
        } finally {
            array_map('unlink', glob($before . '/*') ?: []);
            rmdir($before);
        }
    }

    public function test_a_new_shop_starts_without_them(): void
    {
        $seed = (string) file_get_contents(dirname(__DIR__) . '/deploy/new-shop-seed.sql');
        foreach (self::DEAD as $key) {
            $this->assertStringNotContainsString("VALUES ('$key',", $seed, "$key is not in the new-shop seed");
        }
        $this->assertStringContainsString("VALUES ('default_tax_1_rate',", $seed);
    }

    public function test_no_configuration_view_rule_or_language_file_mentions_them(): void
    {
        $root = dirname(__DIR__);
        $files = array_merge(
            glob($root . '/modules/config/*.php') ?: [],
            glob($root . '/modules/config/lib/*.php') ?: [],
            glob($root . '/modules/config/views/*.php') ?: [],
            glob($root . '/modules/config/views/sections/*.php') ?: [],
            glob($root . '/language/*/config_lang.php') ?: [],
            glob($root . '/language/*/rpos_setup_lang.php') ?: [],
            glob($root . '/language/*/rpos_bir_lang.php') ?: [],
            [$root . '/ts/rpos-config.ts']
        );
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            foreach (self::DEAD as $key) {
                $this->assertDoesNotMatchRegularExpression('/(?<![a-z_])(config_|rpos_setup_help_)?' . preg_quote($key, '/') . '(?![a-z])/', $text, basename($file) . " still mentions $key");
            }
            // the other strings of those fields, and the sign-in look's two choices
            foreach (['config_floating_labels', 'config_input_groups', 'rpos_setup_check_currency_not_php', 'rpos_bir_setting_ptu_date', 'LOGIN_FORMS'] as $needle) {
                $this->assertStringNotContainsString($needle, $text, basename($file) . " has $needle");
            }
        }
    }
}

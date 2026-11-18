<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use Radiance\ReturnPolicy;
use RposConfig\Form;
use RposConfig\Rules;

require_once dirname(__DIR__) . '/modules/sales/lang.php';
require_once dirname(__DIR__) . '/modules/config/lib/Options.php';
require_once dirname(__DIR__) . '/modules/config/lib/NumberLocale.php';
require_once dirname(__DIR__) . '/modules/config/lib/Crypt.php';
require_once dirname(__DIR__) . '/modules/config/lib/Rules.php';
require_once dirname(__DIR__) . '/modules/config/lib/Form.php';
require_once dirname(__DIR__) . '/tools/migrate.php';

/*
 * The receipt's Return policy (#414): four lawful choices (own text, no refund or exchange for change of mind,
 * exchange only, none), one resolver, the stored row the paired devices read, the migration's mapping, the warning on an
 * illegal own text. "No return, no exchange" is never offered (RA 7394).
 */
final class ReturnPolicyTest extends TestCase
{
    private const NO_CHANGE_EN = 'No refund or exchange for change of mind. Defective items are replaced or refunded under the Consumer Act (RA 7394).';
    private const EXCHANGE_EN = 'Change of mind: exchange only, no refund. Defective items are replaced or refunded under the Consumer Act (RA 7394).';
    private const NO_CHANGE_FIL = 'Walang refund o palit kung nagbago lang ang isip. Ang may sira ay papalitan o ire-refund ayon sa Consumer Act (RA 7394).';
    private const EXCHANGE_FIL = 'Kung nagbago ang isip: palit lang, walang refund. Ang may sira ay papalitan o ire-refund ayon sa Consumer Act (RA 7394).';
    private const ILLEGAL = '/no\s+returns?,?\s+no\s+exchanges?/i';

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'sales', 'rpos_sales', 'radiance', 'customers', 'config', 'rpos_config', 'rpos_setup'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    protected function setUp(): void
    {
        AppConfig::set_all([]);
    }

    /** @return array<string, array{string, string, string}> mode => [mode, English, Filipino] */
    public static function modes(): array
    {
        return [
            'own text' => ['custom', 'Salamat po!', 'Salamat po!'],
            'no refund or exchange for change of mind' => ['no_change_of_mind', self::NO_CHANGE_EN, self::NO_CHANGE_FIL],
            'exchange only' => ['exchange_only', self::EXCHANGE_EN, self::EXCHANGE_FIL],
            'none' => ['none', '', ''],
        ];
    }

    /** @dataProvider modes */
    public function test_resolver_gives_each_mode_in_both_languages(string $mode, string $en, string $fil): void
    {
        $this->assertSame($en, ReturnPolicy::effective($mode, 'Salamat po!', 'en-US'));
        $this->assertSame($fil, ReturnPolicy::effective($mode, 'Salamat po!', 'tl-PH'));
        $this->assertSame($en, ReturnPolicy::effective($mode, 'Salamat po!'), 'receipts print in English by default');
    }

    public function test_mode_falls_back_for_a_shop_from_before(): void
    {
        $this->assertSame('custom', ReturnPolicy::mode(['return_policy' => 'Thanks']));
        $this->assertSame('none', ReturnPolicy::mode(['return_policy' => '  ']));
        $this->assertSame('none', ReturnPolicy::mode([]));
        $this->assertSame('exchange_only', ReturnPolicy::mode(['return_policy_mode' => 'exchange_only', 'return_policy' => 'x']));
        $this->assertSame('custom', ReturnPolicy::mode(['return_policy_mode' => 'bogus', 'return_policy' => 'x']));
    }

    /** @dataProvider modes */
    public function test_for_shop_reads_the_shops_mode(string $mode, string $en): void
    {
        AppConfig::set_all(['return_policy_mode' => $mode, 'return_policy_custom' => 'Salamat po!', 'return_policy' => 'stale text']);
        $this->assertSame($en, ReturnPolicy::for_shop());
        // a shop that has never saved: its old return_policy row is its own text
        AppConfig::set_all(['return_policy' => 'Old text']);
        $this->assertSame('Old text', ReturnPolicy::for_shop());
    }

    private function receipt(string $view, string $policy): string
    {
        $display = new Display(new Shop(['currency_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1']));
        $n = static fn (string $v): Num => Num::of($v);
        $r = [
            'page' => ['total' => $n('300'), 'discount' => Num::zero(), 'display' => ['total' => '₱300.00', 'subtotal' => '₱267.86', 'amount_change' => '₱0.00']],
            'display' => $display, 'title' => 'Sales Receipt', 'number' => 'POS 7', 'sale_id' => 7, 'is_document' => false,
            'company' => 'Botika', 'show_company' => true, 'logo' => '', 'address' => 'Lipa', 'phone' => '0917', 'company_info' => 'Lipa',
            'font_size' => 12, 'time' => '10/25/2026 10:00:00 AM', 'date' => '10/25/2026', 'employee' => 'Ana R', 'customer' => '',
            'customer_info' => '', 'customer_email' => '', 'comments' => '', 'invoice_number' => null, 'quote_number' => null, 'work_order_number' => null,
            'lines' => [], 'taxes' => [], 'payments' => [], 'withholding' => Num::zero(), 'only_check' => false, 'amount_change' => Num::zero(),
            'giftcard_balance' => null, 'print_price_info' => true, 'return_policy' => $policy, 'payment_message' => '', 'invoice_default_comments' => '',
            'quote_default_comments' => '', 'include_hsn' => false, 'show_taxes' => false, 'show_total_discount' => false, 'show_tax_ind' => false,
            'show_description' => false, 'show_serialnumber' => false, 'units' => '1', 'barcode' => '', 'show_payment' => false, 'payment_type' => '',
            'amount_tendered' => null, 'reference' => '', 'special' => null, 'buyer' => null, 'vat_exempt' => false, 'template' => $view,
        ];
        ob_start();
        require dirname(__DIR__) . '/modules/sales/views/' . $view . '.php';

        return (string) ob_get_clean();
    }

    /** @dataProvider modes */
    public function test_every_receipt_prints_the_effective_text(string $mode, string $en): void
    {
        AppConfig::set_all(['return_policy_mode' => $mode, 'return_policy_custom' => 'Salamat po!', 'return_policy' => 'stale text']);
        $policy = ReturnPolicy::for_shop();
        foreach (['receipt_default', 'receipt_short', 'receipt_tablet_long', 'receipt_tablet_short'] as $view) {
            $html = $this->receipt($view, $policy);
            $this->assertMatchesRegularExpression('/id="sale_return_policy"/', $html, $view);
            if ($en === '') {
                $this->assertStringNotContainsString('Consumer Act', $html, $view . ' prints no policy for none');
                $this->assertStringNotContainsString('Salamat po!', $html, $view);
            } else {
                $this->assertStringContainsString(rpos_e($en), $html, $view . ' / ' . $mode);
            }
            $this->assertDoesNotMatchRegularExpression(self::ILLEGAL, $html, $view);
        }
    }

    /** The ESC/POS encoder reads the receipt's own HTML (#sale_return_policy, ts/rpos-escpos.ts): the same text goes to the printer */
    public function test_the_escpos_source_html_carries_the_policy_in_its_element(): void
    {
        $html = $this->receipt('receipt_default', ReturnPolicy::effective('exchange_only', ''));
        $this->assertMatchesRegularExpression('/<div id="sale_return_policy">' . preg_quote(rpos_e(self::EXCHANGE_EN), '/') . '<\/div>/', $html);
    }

    public function test_settings_save_stores_the_modes_and_the_effective_english_text(): void
    {
        foreach (self::modes() as [$mode, $en]) {
            $r = Rules::info(['company' => 'PGT', 'address' => 'Bago City', 'phone' => '', 'return_policy_mode' => $mode, 'return_policy_custom' => 'Salamat po!']);
            $this->assertSame([], $r['errors'], $mode);
            $this->assertSame($mode, $r['values']['return_policy_mode']);
            $this->assertSame('Salamat po!', $r['values']['return_policy_custom'], 'the own text is kept under every mode');
            $this->assertSame($en, $r['values']['return_policy'], 'the row the devices read is the effective text');
        }
    }

    public function test_own_text_is_required_only_on_own_text(): void
    {
        $base = ['company' => 'PGT', 'address' => 'Bago City', 'phone' => ''];
        $this->assertArrayHasKey('return_policy_custom', Rules::info($base + ['return_policy_mode' => 'custom', 'return_policy_custom' => ' '])['errors']);
        $this->assertSame([], Rules::info($base + ['return_policy_mode' => 'none', 'return_policy_custom' => ''])['errors']);
        $this->assertArrayHasKey('return_policy_mode', Rules::info($base + ['return_policy_mode' => 'no_return_no_exchange'])['errors']);
        // an older form or device posting only the text: it is the own text
        $old = Rules::info($base + ['return_policy' => 'Thanks']);
        $this->assertSame(['custom', 'Thanks', 'Thanks'], [$old['values']['return_policy_mode'], $old['values']['return_policy_custom'], $old['values']['return_policy']]);
    }

    public function test_an_illegal_own_text_warns_but_saves(): void
    {
        $base = ['company' => 'PGT', 'address' => 'Bago City', 'phone' => ''];
        foreach (['NO RETURN, NO EXCHANGE', 'No returns. No exchange.', 'Walang balik, walang palit!'] as $text) {
            $r = Rules::info($base + ['return_policy_mode' => 'custom', 'return_policy_custom' => $text]);
            $this->assertSame([], $r['errors'], $text);
            $this->assertSame($text, $r['values']['return_policy'], 'saved as typed');
            $this->assertCount(1, $r['warnings'], $text);
            $this->assertStringContainsString('RA 7394', $r['warnings'][0]);
        }
        $this->assertSame([], Rules::info($base + ['return_policy_mode' => 'custom', 'return_policy_custom' => 'No refunds after 7 days'])['warnings']);
        $this->assertSame([], Rules::info($base + ['return_policy_mode' => 'no_change_of_mind'])['warnings']);
        $this->assertTrue(ReturnPolicy::is_illegal_wording('No Return No Exchange'));
        $this->assertFalse(ReturnPolicy::is_illegal_wording('No exchange without receipt'));
    }

    public function test_the_literal_no_return_no_exchange_is_never_offered(): void
    {
        $v = static fn (string $key): string => '';
        foreach (['en-US', 'tl-PH'] as $code) {
            Lang::use($code);
            try {
                $html = Form::return_policy($v);
                // the hidden warning quotes the phrase to warn about it; every option and the preview must not offer it
                $offered = (string) preg_replace('/<p[^>]*data-rpos-retpol-warn.*?<\/p>/s', '', $html);
                $this->assertStringNotContainsString('no exchange', strtolower($offered) . '', $code . ' (' . $offered . ')');
                $this->assertDoesNotMatchRegularExpression(self::ILLEGAL, $offered, $code);
                $this->assertSame(4, substr_count($html, '<option '), $code . ': four choices');
                foreach (ReturnPolicy::MODES as $mode) {
                    $this->assertDoesNotMatchRegularExpression(self::ILLEGAL, ReturnPolicy::effective($mode, '', $code));
                }
            } finally {
                Lang::use('en-US');
            }
        }
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_setup_lang.php';
            foreach ($lang as $key => $text) {
                if (str_starts_with($key, 'rpos_setup_return_policy_mode_') || str_starts_with($key, 'rpos_setup_return_policy_text_')) {
                    $this->assertDoesNotMatchRegularExpression('/no\s+returns?,?\s+no\s+exchanges?|walang\s+balik,?\s+walang\s+palit/i', $text, $key);
                }
            }
        }
    }

    public function test_settings_shows_the_text_box_only_for_own_text_and_a_preview(): void
    {
        $v = static fn (string $key): string => ['return_policy_mode' => 'exchange_only'][$key] ?? '';
        $html = Form::return_policy($v);
        $this->assertStringContainsString('<option value="exchange_only" selected', $html);
        $this->assertStringContainsString('data-rpos-retpol-own hidden', $html);
        $this->assertStringContainsString(rpos_e(self::EXCHANGE_EN), $html, 'the preview line');
    }

    public function test_the_language_files_pair_up_and_say_it_the_owners_way(): void
    {
        $en = $fil = [];
        $lang = [];
        include dirname(__DIR__) . '/language/en-US/rpos_setup_lang.php';
        $en = $lang;
        $lang = [];
        include dirname(__DIR__) . '/language/tl-PH/rpos_setup_lang.php';
        $fil = $lang;
        $keys = static fn (array $l): array => array_values(array_filter(array_keys($l), static fn (string $k): bool => str_starts_with($k, 'rpos_setup_return_policy_')));
        $this->assertSame($keys($en), $keys($fil), 'same keys, same order');
        $this->assertSame(self::NO_CHANGE_EN, $en['rpos_setup_return_policy_text_no_change_of_mind']);
        $this->assertSame(self::EXCHANGE_FIL, $fil['rpos_setup_return_policy_text_exchange_only']);
        $this->assertSame('Patakaran sa pagbalik', $fil['rpos_setup_return_policy_label']);
    }

    private function migrated(array $config): PDO
    {
        $file = sys_get_temp_dir() . '/rpos-retpol-' . bin2hex(random_bytes(4)) . '.sqlite';
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        $pdo->prepare('INSERT INTO rpos_migrations (version, name, applied_at) VALUES (1, ?, ?)')->execute(['0001_schema', gmdate('Y-m-d H:i:s')]);
        $dir = dirname(__DIR__) . '/migrations';
        // everything before 0078 first, the shop's settings next, then 0078 alone
        $before = [];
        foreach (rpos_migration_files($dir) as $version => $path) {
            if ($version < 78) {
                $before[$version] = $path;
            }
        }
        $tmp = sys_get_temp_dir() . '/rpos-retpol-dir-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        foreach ($before as $path) {
            copy($path, $tmp . '/' . basename($path));
        }
        rpos_migrate($pdo, $tmp);
        foreach ($config as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $pdo->exec((string) file_get_contents($dir . '/0078_return_policy_mode.sql'));
        foreach (glob($tmp . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($tmp);
        register_shutdown_function(static function () use ($file): void {
            @unlink($file);
        });

        return $pdo;
    }

    private function config(PDO $pdo): array
    {
        return $pdo->query("SELECT key, value FROM app_config WHERE key LIKE 'return_policy%' ORDER BY key")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function test_migration_0078_maps_a_text_to_own_text_and_no_text_to_none(): void
    {
        $with = $this->migrated(['return_policy' => 'Thank you for choosing us!']);
        $this->assertSame(['return_policy' => 'Thank you for choosing us!', 'return_policy_custom' => 'Thank you for choosing us!', 'return_policy_mode' => 'custom'], $this->config($with));
        $without = $this->migrated(['return_policy' => '  ']);
        $this->assertSame('none', $this->config($without)['return_policy_mode']);
        $missing = $this->migrated([]);
        $this->assertSame(['return_policy_mode' => 'none'], $this->config($missing));
        // nothing prints differently after the upgrade
        AppConfig::set_all($this->config($with));
        $this->assertSame('Thank you for choosing us!', ReturnPolicy::for_shop());
        // a second run keeps a choice already made
        $with->exec("UPDATE app_config SET value = 'exchange_only' WHERE key = 'return_policy_mode'");
        $with->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0078_return_policy_mode.sql'));
        $this->assertSame('exchange_only', $this->config($with)['return_policy_mode']);
    }

    public function test_the_sync_log_carries_the_effective_text_under_return_policy(): void
    {
        $pdo = $this->migrated(['return_policy' => 'Thank you for choosing us!']);
        $pdo->exec('UPDATE rpos_sync_self SET enabled = 1 WHERE id = 1');
        $r = Rules::info(['company' => 'PGT', 'address' => 'Bago City', 'phone' => '', 'return_policy_mode' => 'exchange_only']);
        foreach ($r['values'] as $key => $value) {
            $pdo->prepare('UPDATE app_config SET value = ? WHERE key = ?')->execute([$value, $key]);
        }
        $rows = $pdo->query("SELECT data FROM rpos_sync_log WHERE tbl = 'app_config' AND pk = '[\"return_policy\"]'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotEmpty($rows, 'a device pulls the return_policy row');
        $this->assertSame(['key' => 'return_policy', 'value' => self::EXCHANGE_EN], json_decode((string) end($rows), true));
    }
}

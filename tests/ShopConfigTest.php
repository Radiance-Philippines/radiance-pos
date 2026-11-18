<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use RposConfig\Fields;
use RposConfig\Rules;
use RposConfig\Sections;

/*
 * tools/shop-config.php and modules/config/lib/Fields.php (owner, 2026-10-25: "allow edit config here", Edit config =
 * "Both": the shop's Settings as inside the POS, same checks, every change logged, plus the server file behind an
 * extra confirmation; #98): the sections exported as Settings draws them, a change applied through Settings' own rules
 * and checks or refused with nothing saved, every change logged old -> new with who asked, the server file changed
 * only through core/ServerFile with a copy kept first. Run on a new shop made by tools/new-shop.php.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/config/lib/Form.php';
require_once __DIR__ . '/../modules/config/lib/Fields.php';

final class ShopConfigTest extends TestCase
{
    /** A shop as the Settings tests know it (ConfigSectionsTest::VAT_SHOP's kind) */
    private const SHOP = [
        'company' => 'PGT Pharmacy', 'address' => 'Bago City', 'phone' => '0917 123 4567', 'bir_vat_status' => 'vat', 'business_tin' => '123-456-789', 'bir_branch_code' => '00000',
        'sc_pwd_vat_exempt' => '1', 'tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1', 'default_tax_jurisdiction' => '0',
        'receipt_template' => 'receipt_default', 'return_policy' => "No returns\nThank you", 'language_code' => 'tl-PH', 'language' => 'talong', 'timezone' => 'Asia/Manila',
        'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'currency_decimals' => '2', 'cash_decimals' => '2', 'cash_rounding_code' => '1', 'payment_options_order' => 'cashgcash',
        'tax_decimals' => '2', 'quantity_decimals' => '0', 'financial_year' => '1', 'number_locale' => 'en_PH', 'thousands_separator' => '1', 'currency_symbol' => '₱', 'currency_code' => 'PHP',
        'rpos_cash_open_required' => '1', 'rpos_cash_open_default' => '150000', 'bir_taxpayer_class' => 'micro', 'bir_twa' => '0',
    ];

    private const LISTS = ['tax_codes' => ['' => '', '1' => 'default'], 'tax_categories' => ['0' => '', '1' => 'VAT'], 'jurisdictions' => ['0' => '']];

    private static string $template = '';
    private static array $kept = [];
    private string $home;

    public static function setUpBeforeClass(): void
    {
        foreach (['lines', 'loaded', 'code'] as $prop) {
            self::$kept[$prop] = (new ReflectionProperty(Lang::class, $prop))->getValue();
        }
        (new ReflectionProperty(Lang::class, 'lines'))->setValue(null, []);
        (new ReflectionProperty(Lang::class, 'loaded'))->setValue(null, []);
        Lang::use('en-US');
        foreach (Fields::LANG_FILES as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        // one new shop, copied for each test
        self::$template = sys_get_temp_dir() . '/rpos-config-template-' . bin2hex(random_bytes(4));
        mkdir(self::$template . '/tenants', 0700, true);
        mkdir(self::$template . '/site', 0755, true);
        [$spec, $errors] = rpos_new_shop_check(['slug' => 'lr', 'company' => 'LR Pharmacy', 'address' => '12 Rizal St., Lipa City', 'phone' => '0917 000 0000', 'email' => 'owner@example.com',
            'location' => 'Lipa', 'admin_username' => 'owner1', 'admin_password_hash' => password_hash('a good password', PASSWORD_BCRYPT, ['cost' => 10])], self::$template, self::$template . '/site');
        [$ok, $steps] = rpos_new_shop($spec, self::$template, dirname(__DIR__), 'https://posv3.radianceph.com', static function (string $slug): void {
            mkdir(self::$template . '/site/posv3.radianceph.com/public_html/' . $slug, 0755, true);
            file_put_contents(self::$template . '/site/posv3.radianceph.com/public_html/' . $slug . '/index.php', "<?php\ndefine('RPOS_TENANT', '$slug');\n");
        });
        if ($errors !== [] || !$ok) {
            throw new RuntimeException('no test shop: ' . json_encode($errors) . implode(' ', $steps));
        }
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$template));
        foreach (self::$kept as $prop => $value) {
            (new ReflectionProperty(Lang::class, $prop))->setValue(null, $value);
        }
    }

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-config-' . bin2hex(random_bytes(4));
        exec('cp -a ' . escapeshellarg(self::$template) . ' ' . escapeshellarg($this->home));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    private static function tabs(array $config = self::SHOP): array
    {
        return Fields::tabs(['c' => $config, 'vat' => null, 'lists' => self::LISTS, 'example' => '₱1,234.56']);
    }

    /** The tool, as the admin's cron runs it */
    private function run_tool(string $args = '--all'): array
    {
        putenv('RPOS_HOME=' . $this->home);
        putenv('RPOS_SITE_GLOB=' . $this->home . '/site/*/public_html');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/shop-config.php') . ' ' . $args . ' 2>&1', $out, $code);
        putenv('RPOS_HOME');
        putenv('RPOS_SITE_GLOB');

        return [$code, implode("\n", $out)];
    }

    private function request(string $kind, array $changes, array $seen = [], string $confirm = 'lr'): string
    {
        $id = 'req-' . bin2hex(random_bytes(3));
        @mkdir($this->home . '/run/shop-config', 0700, true);
        file_put_contents($this->home . '/run/shop-config/lr.' . ($kind === 'env' ? 'env-request' : 'request') . '.json',
            json_encode(['id' => $id, 'by' => 'owner@radianceph.com', 'at' => '2026-10-25T10:00:00+08:00', 'changes' => $changes, 'seen' => $seen] + ($kind === 'env' ? ['confirm' => $confirm] : [])));

        return $id;
    }

    private function out(string $file): ?array
    {
        $data = json_decode((string) @file_get_contents($this->home . '/run/shop-config/' . $file), true);

        return is_array($data) ? $data : null;
    }

    private function config(): array
    {
        $db = new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite');

        return $db->query('SELECT key, value FROM app_config')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    // ------------------------------------------------------------ the sections as data

    public function test_every_section_is_on_a_tab_and_every_field_explains_itself(): void
    {
        $tabs = self::tabs();
        $this->assertSame(['info', 'general', 'tax', 'locale', 'receipt'], array_column($tabs, 'id'));
        $ids = array_merge(...array_map(static fn (array $t): array => array_column($t['sections'], 'id'), $tabs));
        sort($ids);
        $all = array_keys(Sections::ALL);
        sort($all);
        $this->assertSame($all, $ids, 'every Settings section, once');
        foreach ($tabs as $tab) {
            $this->assertStringNotContainsString('config_', $tab['title']);
            foreach ($tab['sections'] as $section) {
                $this->assertNotSame('', $section['title'], $section['id']);
                $fields = array_filter($section['items'], static fn (array $i): bool => $i['kind'] === 'field');
                $this->assertNotEmpty($fields, $section['id']);
                foreach ($fields as $f) {
                    $this->assertNotSame('', $f['label'], $f['key']);
                    $this->assertGreaterThan(20, mb_strlen((string) $f['help']), $f['key'] . ' explains itself');
                    $this->assertStringNotContainsString('rpos_', $f['label'] . $f['help'], $f['key'] . ' in words');
                }
            }
        }
        $by = Fields::by_key($tabs);
        // a field as the page draws it: its choices and what each does, its value as shown, its own kind
        $this->assertSame(['select', 'vat', 3], [$by['bir_vat_status']['type'], $by['bir_vat_status']['value'], count($by['bir_vat_status']['choices'])]);
        $this->assertSame(['checkbox', '1', 'rpos_cash_open_required'], [$by['rpos_cash_open_required']['type'], $by['rpos_cash_open_required']['value'], $by['rpos_cash_open_required']['on_value']]);
        $this->assertSame('1500.00', $by['rpos_cash_open_default']['value'], 'the amount as the page shows it, not its centavos');
        $this->assertSame("No returns\nThank you", $by['return_policy_custom']['value']);
        $this->assertSame('tl-PH:talong', $by['language']['value']);
        $this->assertSame(['bir_vat_status' => 'vat'], $by['sc_pwd_vat_exempt']['shown_when']);
        $this->assertSame($by['default_tax_1_name']['row'], $by['default_tax_1_rate']['row'], 'Tax 1\'s name and rate share a row');
        $this->assertTrue($by['company']['required']);
        // the logo is uploaded in the shop; destination tax decides "prices include VAT" (drawn disabled)
        $this->assertFalse($by['company_logo']['editable']);
        $this->assertFalse($by['tax_included']['editable']);
        $this->assertTrue($by['tax_included']['disabled']);
        foreach ($by as $key => $field) {
            if ($field['editable']) {
                $this->assertContains($key, Sections::ALL[$field['section']], "$key is one of its section's settings");
            }
        }
    }

    public function test_every_field_posted_back_as_shown_saves_the_stored_values(): void
    {
        $by = Fields::by_key(self::tabs());
        $changes = [];
        foreach ($by as $key => $field) {
            if ($field['editable']) {
                $changes[$key] = $field['value'];
            }
        }
        $asked = Fields::post($by, $changes, $changes);
        $this->assertSame([], $asked['errors']);
        $r = Rules::sections($asked['sections'], $asked['post'], self::LISTS, 'en_PH', true, self::SHOP, null, '2026-10-25');
        $this->assertSame([], $r['errors']);
        foreach ($r['values'] as $key => $value) {
            if (array_key_exists($key, self::SHOP)) {
                $this->assertSame(self::SHOP[$key], $value, "$key kept as stored");
            }
        }
    }

    public function test_what_is_refused_before_the_rules(): void
    {
        $by = Fields::by_key(self::tabs());
        $r = Fields::post($by, ['company_logo' => 'x.png', 'application_status' => '0', 'tax_included' => '1', 'bir_twa' => 'yes', 'company' => ['x'], 'business_tin' => '111-111-111'],
            ['business_tin' => '999-999-999']);
        $this->assertSame(['company_logo', 'application_status', 'tax_included', 'bir_twa', 'company', 'business_tin'], array_keys($r['errors']));
        $this->assertSame(Lang::line('rpos_admin_changed_since', 'Business TIN', '123-456-789'), $r['errors']['business_tin']);
        $this->assertSame([], $r['post']);
        // a box: '1' posts its own value, '0' its hidden ''
        $this->assertSame(['bir_twa' => 'bir_twa', 'sc_pwd_vat_exempt' => ''], Fields::post($by, ['bir_twa' => '1', 'sc_pwd_vat_exempt' => '0'], [])['post']);
    }

    // ------------------------------------------------------------ the tool

    public function test_the_admin_reads_the_same_checks_as_the_shop(): void
    {
        // the BIR receipt on: without a machine, MIN, serial no. and PTU are missing; with them on the shop's machine
        // (#86) the shop's own setup check finds nothing missing, so neither does the admin (Store::problems; found on
        // demo, 2026-10-25: the admin said MIN, serial and PTU missing while the machine had them)
        $db = new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite');
        $db->exec("DELETE FROM app_config WHERE key = 'receipt_template'");
        $db->exec("INSERT INTO app_config (key, value) VALUES ('receipt_template', 'receipt_bir')");
        $db = null;
        $this->run_tool();
        $this->assertContains('bir_receipt_missing', array_column($this->out('lr.json')['settings']['problems'], 'id'));
        $db = new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite');
        $db->exec("INSERT INTO rpos_machines (name, location_id, min, serial_no, ptu_no, ptu_date, created_at, updated_at) VALUES ('Counter 1', 1, '123456789012345', 'SN-0001', 'FP102026-043-0001234-00000', '2026-10-01', '2026-10-25 10:00:00', '2026-10-25 10:00:00')");
        $db = null;
        [$code, $out] = $this->run_tool();
        $this->assertSame(0, $code, $out);
        $this->assertNotContains('bir_receipt_missing', array_column($this->out('lr.json')['settings']['problems'], 'id'));
        // the tool asks the same list the shop's setup check shows
        $this->assertStringContainsString('RposConfig\\Store::problems($db, $stored)', (string) file_get_contents(dirname(__DIR__) . '/tools/shop-config.php'));
        $this->assertStringContainsString('Store::problems($db, $config', (string) file_get_contents(dirname(__DIR__) . '/modules/setup/Setup.php'));
    }

    public function test_the_export_the_admin_reads(): void
    {
        [$code, $out] = $this->run_tool();
        $this->assertSame(0, $code, $out);
        $dir = $this->home . '/run/shop-config';
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($dir . '/lr.json')), -4));
        $export = $this->out('lr.json');
        $this->assertSame(['lr', 'LR Pharmacy', 'en-US'], [$export['slug'], $export['company'], $export['language']]);
        $this->assertCount(5, $export['settings']['tabs']);
        // a new shop's BIR setup problems, each with the sections it is about
        $problems = array_column($export['settings']['problems'], null, 'id');
        $this->assertSame(['bir_business'], $problems['tin_missing']['sections']);
        // the server file: its secret is never in the export
        $env = (string) file_get_contents($this->home . '/tenants/lr/.env');
        preg_match('/^ENCRYPTION_KEY=(\S+)$/m', $env, $m);
        $this->assertStringNotContainsString($m[1], (string) file_get_contents($dir . '/lr.json'));
        $keys = array_column($export['server_file']['keys'], null, 'key');
        $this->assertSame([true, null], [$keys['ENCRYPTION_KEY']['set'], $keys['ENCRYPTION_KEY']['value']]);
        $this->assertSame(['posv3.radianceph.com'], $export['server_file']['hosts']);
        $index = $this->out('index.json');
        $this->assertSame([['lr', 'LR Pharmacy', count($problems), null]], array_map(static fn (array $l): array => [$l['slug'], $l['company'], $l['problems'], $l['error']], $index['shops']));
        // fresh: not made again
        $at = $export['at'];
        $this->run_tool('--all --stale 3600');
        $this->assertSame($at, $this->out('lr.json')['at']);
        $this->assertSame(1, $this->run_tool('--shop ../etc')[0]);
    }

    public function test_a_refused_change_saves_nothing(): void
    {
        $this->run_tool();
        $before = $this->config();
        $id = $this->request('settings', ['business_tin' => '12345-678', 'company' => 'LR Botika'], ['business_tin' => '', 'company' => 'LR Pharmacy']);
        [$code, $out] = $this->run_tool('--all --stale 3600');
        $this->assertSame(0, $code, $out);
        $result = $this->out('lr.result.json');
        $this->assertSame([$id, 'refused', 'settings'], [$result['id'], $result['state'], $result['kind']]);
        $this->assertSame(Lang::line('rpos_setup_check_tin_format', '12345-678'), $result['errors']['business_tin'], 'Settings\' own refusal');
        $this->assertSame($before, $this->config(), 'nothing half-saved: not even the name');
        $this->assertFileDoesNotExist($this->home . '/run/shop-config/lr.request.json');
        $this->assertFileDoesNotExist($this->home . '/run/shop-config/lr.log');
        // a request that is not one is refused and cleared too
        file_put_contents($this->home . '/run/shop-config/lr.request.json', '{"id": "x", "changes": "everything"}');
        $this->run_tool();
        $this->assertSame('refused', $this->out('lr.result.json')['state']);
        $this->assertArrayHasKey('request', $this->out('lr.result.json')['errors']);
        $this->assertFileDoesNotExist($this->home . '/run/shop-config/lr.request.json');
    }

    public function test_an_applied_change_is_saved_through_the_rules_and_logged(): void
    {
        $this->run_tool();
        $id = $this->request('settings', ['business_tin' => '123-456-789-00000', 'bir_vat_status' => 'vat', 'rpos_cash_open_required' => '1', 'rpos_cash_open_default' => '1,500.50', 'company' => 'LR Pharmacy'],
            ['business_tin' => '', 'bir_vat_status' => '', 'rpos_cash_open_required' => '0']);
        [$code, $out] = $this->run_tool();
        $this->assertSame(0, $code, $out);
        $result = $this->out('lr.result.json');
        $this->assertSame([$id, 'applied', ['activity', 'file']], [$result['id'], $result['state'], $result['logged_to']]);
        $config = $this->config();
        // stored as Settings stores it: the amount in centavos
        $this->assertSame(['123-456-789-00000', 'vat', '1', '150050'], [$config['business_tin'], $config['bir_vat_status'], $config['rpos_cash_open_required'], $config['rpos_cash_open_default']]);
        // the unchanged name is no change
        $this->assertSame(['bir_vat_status', 'business_tin', 'rpos_cash_open_required', 'rpos_cash_open_default'], array_column($result['changes'], 'key'));
        $log = array_map(static fn (string $l): array => json_decode($l, true), file($this->home . '/run/shop-config/lr.log', FILE_IGNORE_NEW_LINES));
        $this->assertCount(4, $log);
        $this->assertSame(['settings', 'owner@radianceph.com', $id, 'business_tin', 'Business TIN', null, '123-456-789-00000'],
            [$log[1]['kind'], $log[1]['by'], $log[1]['request'], $log[1]['key'], $log[1]['label'], $log[1]['old'], $log[1]['new']]);
        // and as the page shows them, for people to read
        $this->assertSame(['No', 'Yes'], [$log[2]['old_shown'], $log[2]['new_shown']]);
        $this->assertSame(['(empty)', '1500.50'], [$log[3]['old_shown'], $log[3]['new_shown']]);
        $this->assertSame('VAT-registered', $result['changes'][0]['new_shown']);
        // the export is made again at once: the new values, the problems gone, the change in its history
        $export = $this->out('lr.json');
        $by = Fields::by_key($export['settings']['tabs']);
        $this->assertSame(['123-456-789-00000', '1500.50'], [$by['business_tin']['value'], $by['rpos_cash_open_default']['value']]);
        $this->assertNotContains('tin_missing', array_column($export['settings']['problems'], 'id'));
        $this->assertSame('rpos_cash_open_default', $export['history'][0]['key'], 'newest first');
    }

    public function test_a_change_goes_into_the_shops_activity_log_when_it_has_one(): void
    {
        // migration 0014's log (#97): Settings' own row (old -> new) and the admin's (who asked, which request)
        $id = $this->request('settings', ['bir_rdo_code' => '043'], ['bir_rdo_code' => '']);
        $this->run_tool();
        $this->assertSame(['activity', 'file'], $this->out('lr.result.json')['logged_to']);
        $rows = (new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite'))->query("SELECT action, what_table, what_id, summary, before_json, after_json, person_id, device FROM rpos_activity WHERE action IN ('settings.saved', 'config.settings') ORDER BY activity_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(['settings.saved', 'config.settings'], array_column($rows, 'action'));
        $this->assertStringContainsString('bir_rdo_code', $rows[0]['summary']);
        $this->assertSame(['app_config', $id, 0, 'cli'], [$rows[1]['what_table'], $rows[1]['what_id'], (int) $rows[1]['person_id'], $rows[1]['device']]);
        $this->assertStringStartsWith('admin.radianceph.com (owner@radianceph.com): ', $rows[1]['summary']);
        $this->assertSame([['bir_rdo_code' => null], ['bir_rdo_code' => '043']], [json_decode($rows[1]['before_json'], true), json_decode($rows[1]['after_json'], true)]);
        // a shop file without the log yet (a release before tools/migrate.php): applied, the admin's log has it
        $db = new PDO('sqlite:' . $this->home . '/tenants/lr/pos.sqlite');
        $db->exec('DROP TABLE rpos_activity');
        $db = null;
        $this->request('settings', ['bir_rdo_code' => '044'], ['bir_rdo_code' => '043']);
        $this->run_tool();
        $this->assertSame(['applied', ['file']], [$this->out('lr.result.json')['state'], $this->out('lr.result.json')['logged_to']]);
        $this->assertSame('044', $this->config()['bir_rdo_code']);
    }

    public function test_the_server_file_changes_only_confirmed_with_a_copy_kept(): void
    {
        $env = $this->home . '/tenants/lr/.env';
        $before = (string) file_get_contents($env);
        $this->request('env', ['LIVE_HUB' => 'off'], ['LIVE_HUB' => 'on'], 'LR');
        $this->run_tool();
        $result = $this->out('lr.env-result.json');
        $this->assertSame(['refused', 'server_file'], [$result['state'], $result['kind']]);
        $this->assertArrayHasKey('confirm', $result['errors']);
        $this->assertSame($before, file_get_contents($env));
        $this->assertDirectoryDoesNotExist($this->home . '/tenants/lr/env-backups');
        // ENV=dev signs anyone in: never
        $this->request('env', ['ENV' => 'dev']);
        $this->run_tool();
        $this->assertSame(Lang::line('rpos_admin_env_live_only'), $this->out('lr.env-result.json')['errors']['ENV']);
        // a website without the shop's folder
        $this->request('env', ['BASE_URL' => 'https://stay.radianceph.com/lr/']);
        $this->run_tool();
        $this->assertArrayHasKey('BASE_URL', $this->out('lr.env-result.json')['errors']);
        $this->assertSame($before, file_get_contents($env));

        $id = $this->request('env', ['LIVE_HUB' => 'off', 'RADIANCE_LINKED' => 'true'], ['LIVE_HUB' => 'on', 'RADIANCE_LINKED' => null]);
        $this->run_tool();
        $result = $this->out('lr.env-result.json');
        $this->assertSame([$id, 'applied'], [$result['id'], $result['state']], json_encode($result['errors']));
        $read = Radiance\Env::parse((string) file_get_contents($env));
        $this->assertSame(['off', 'true', 'live'], [$read['LIVE_HUB'], $read['RADIANCE_LINKED'], $read['ENV']]);
        $this->assertSame(Radiance\Env::parse($before)['ENCRYPTION_KEY'], $read['ENCRYPTION_KEY'], 'the key kept');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($env)), -4));
        $copies = glob($this->home . '/tenants/lr/env-backups/.env-*');
        $this->assertCount(1, $copies);
        $this->assertSame($before, file_get_contents($copies[0]), 'the file as it was');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($copies[0])), -4));
        $this->assertSame(basename($copies[0]), $result['backup']);
        $log = array_map(static fn (string $l): array => json_decode($l, true), file($this->home . '/run/shop-config/lr.log', FILE_IGNORE_NEW_LINES));
        $this->assertSame([['server_file', 'LIVE_HUB', 'on', 'off'], ['server_file', 'RADIANCE_LINKED', null, 'true']], array_map(static fn (array $l): array => [$l['kind'], $l['key'], $l['old'], $l['new']], $log));
        $this->assertStringNotContainsString($read['ENCRYPTION_KEY'], (string) file_get_contents($this->home . '/run/shop-config/lr.log'));
        $this->assertSame(1, $this->out('lr.json')['server_file']['backups']);
    }
}

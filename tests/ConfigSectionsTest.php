<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Rules;
use RposConfig\Sections;
use RposConfig\Store;

/*
 * Settings > Buwis and > Wika at rehiyon in sections (#89, #90): the BIR setup checks (owner, 2026-10-25: "make sure
 * that clients will never have a penalty on BIR"), which of them refuse a save and which only warn (DECISIONS.md
 * "BIR setup checks"), what the shop's taxes charge (Store::vat_facts, on a real shop schema), every field explained in
 * both languages, and a tab posted back as drawn saving exactly the stored values (nothing changed unseen).
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/config/lib/Form.php';

final class ConfigSectionsTest extends TestCase
{
    private const LANG_FILES = ['common', 'module', 'config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'rpos_bir', 'rpos_setup'];

    /** A VAT-registered pharmacy on destination tax, as the shops are set (DEFAULT code, 12% VAT inside the price) */
    private const VAT_SHOP = [
        'company' => 'PGT Pharmacy', 'address' => 'Bago City', 'bir_vat_status' => 'vat', 'business_tin' => '123-456-789', 'bir_branch_code' => '00000',
        'sc_pwd_vat_exempt' => '1', 'tax_included' => '0', 'use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1',
        'default_tax_jurisdiction' => '1', 'default_tax_1_name' => '', 'default_tax_1_rate' => '', 'default_tax_2_name' => '', 'default_tax_2_rate' => '',
        'receipt_template' => 'receipt_default', 'return_policy' => 'No returns', 'tax_decimals' => '2', 'number_locale' => 'en_PH', 'thousands_separator' => '1',
        'language_code' => 'tl-PH', 'language' => 'talong', 'timezone' => 'Asia/Hong_Kong', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'date_or_time_format' => '',
        'financial_year' => '1', 'currency_symbol' => '₱', 'currency_code' => 'PHP', 'currency_decimals' => '2', 'cash_decimals' => '2', 'cash_rounding_code' => '1',
        'payment_options_order' => 'cashgcash', 'quantity_decimals' => '0', 'country_codes' => 'us', 'bir_inventory_method' => '', 'bir_income_tax_option' => '',
        'bir_taxpayer_class' => 'micro', 'bir_twa' => '0', 'bir_twa_since' => '', 'tax_id' => '',
    ];

    private const VAT_FACTS = [
        'system' => 'destination', 'items' => 1444, 'untaxed' => 0, 'included' => false, 'code' => 'DEFAULT', 'category' => 'VAT',
        'rates' => [['name' => 'VAT', 'rate' => '12', 'included' => true, 'items' => 1444, 'code' => 'DEFAULT', 'category' => 'VAT', 'new' => false]],
        'new_items' => [['name' => 'VAT', 'rate' => '12', 'included' => true, 'items' => 0, 'code' => 'DEFAULT', 'category' => 'VAT', 'new' => true]],
    ];

    private const LISTS = ['tax_codes' => ['' => '', '1' => 'default'], 'tax_categories' => ['0' => '', '1' => 'VAT'], 'jurisdictions' => ['0' => '', '1' => 'Philippines']];

    /** Lang as the other tests left it, put back afterwards */
    private static array $kept = [];

    public static function setUpBeforeClass(): void
    {
        foreach (['lines', 'loaded', 'code'] as $prop) {
            self::$kept[$prop] = (new ReflectionProperty(Lang::class, $prop))->getValue();
        }
        self::language('en-US');
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    protected function tearDown(): void
    {
        self::language('en-US');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$kept as $prop => $value) {
            (new ReflectionProperty(Lang::class, $prop))->setValue(null, $value);
        }
    }

    private static function language(string $code): void
    {
        $lines = new ReflectionProperty(Lang::class, 'lines');
        $lines->setValue(null, []);
        $loaded = new ReflectionProperty(Lang::class, 'loaded');
        $loaded->setValue(null, []);
        Lang::use($code);
        foreach (self::LANG_FILES as $file) {
            Lang::load($file);
        }
    }

    private static function ids(array $problems): array
    {
        return array_column($problems, 'id');
    }

    private static function tax(array $post, array $stored = self::VAT_SHOP, ?array $vat = self::VAT_FACTS): array
    {
        return Rules::tax($post, self::LISTS['tax_codes'], self::LISTS['tax_categories'], self::LISTS['jurisdictions'], 'en_PH', true, $stored, $vat, '2026-10-25');
    }

    // ------------------------------------------------------------ the TIN

    public function test_a_tin_is_9_digits_then_a_branch_code_of_3_or_5(): void
    {
        foreach (['123-456-789-00000', '123 456 789 000', '123456789', '123-456-789', '123456789000', '12345678900002', ' 123-456-789-00002 ', ''] as $ok) {
            $this->assertTrue(Checks::tin_ok($ok), $ok);
        }
        foreach (['12345678', '1234567890', '123-456-789-0000', '123-456-789-000000', 'TIN 123456789', '123.456.789', '123/456/789', 'none'] as $bad) {
            $this->assertFalse(Checks::tin_ok($bad), $bad);
        }
        $this->assertSame('00000', Checks::tin_branch('123-456-789-000'));
        $this->assertSame('00002', Checks::tin_branch('123-456-789-00002'));
        $this->assertSame('', Checks::tin_branch('123456789'));
        // what the BIR documents print (Bir_shop): the label follows the VAT registration, the branch the Branch code
        $this->assertSame('VAT REG TIN 123-456-789-00002', Checks::tin_line(['business_tin' => '123456789', 'bir_branch_code' => '00002', 'bir_vat_status' => 'vat']));
        $this->assertSame('NON-VAT REG TIN 123-456-789-00000', Checks::tin_line(['business_tin' => '123 456 789 000', 'bir_vat_status' => 'non_vat']));
        $this->assertSame('TIN 123-456-789', Checks::tin_line(['business_tin' => '123-456-789']));
        $this->assertSame('', Checks::tin_line([]));
    }

    public function test_a_malformed_tin_is_refused_and_nothing_is_saved(): void
    {
        $bad = self::tax(['business_tin' => '12345-678', 'bir_registered_name' => 'Juana Cruz']);
        $this->assertSame(['business_tin'], array_keys($bad['errors']));
        $this->assertSame(Lang::line('rpos_setup_check_tin_format', '12345-678'), $bad['errors']['business_tin']);
        $this->assertSame([], $bad['values'], 'a refused save writes nothing');
        // the same for the provider's and the signatory's TIN
        $this->assertArrayHasKey('provider_tin', self::tax(['provider_tin' => '987-654'])['errors']);
        $this->assertArrayHasKey('bir_signatory_tin', self::tax(['bir_signatory_tin' => '1-2-3'])['errors']);
        // right, or empty (missing is a warning, never a refusal)
        $this->assertSame([], self::tax(['business_tin' => '123-456-789-00000', 'bir_branch_code' => '00000'])['errors']);
        $empty = self::tax(['business_tin' => '']);
        $this->assertSame([], $empty['errors']);
        $this->assertSame('', $empty['values']['business_tin']);
        $this->assertContains('tin_missing', self::ids($empty['problems']));
    }

    public function test_two_branch_codes_are_refused(): void
    {
        $r = self::tax(['business_tin' => '123-456-789-00001', 'bir_branch_code' => '00002']);
        $this->assertSame(Lang::line('rpos_setup_check_tin_branch_differs', '00001', '00002'), $r['errors']['business_tin']);
        // the same branch written as 3 digits in one and 5 in the other agrees
        $this->assertSame([], self::tax(['business_tin' => '123-456-789-001', 'bir_branch_code' => '00001'])['errors']);
        $this->assertSame([], self::tax(['business_tin' => '123-456-789', 'bir_branch_code' => '00002'])['errors']);
        $this->assertContains('branch_missing', self::ids(Checks::tax(['business_tin' => '123-456-789'], null)));
    }

    public function test_ospos_tax_id_on_the_standard_receipts_only_warns(): void
    {
        $r = self::tax(['tax_id' => '999-999-999']);
        $this->assertSame([], $r['errors']);
        $this->assertContains('tax_id_differs', self::ids($r['problems']));
        $this->assertNotContains('tax_id_differs', self::ids(self::tax(['tax_id' => '123 456 789 000'])['problems']));
    }

    // ------------------------------------------------------------ VAT or non-VAT

    public function test_a_non_vat_shop_whose_sales_charge_vat_is_warned_with_what_to_change(): void
    {
        $r = self::tax(['bir_vat_status' => 'non_vat']);
        $this->assertSame([], $r['errors'], 'the true registration is never refused: the taxes are changed in Taxes');
        $this->assertSame('non_vat', $r['values']['bir_vat_status']);
        $problem = array_values(array_filter($r['problems'], static fn (array $p): bool => $p['id'] === 'non_vat_charges_vat'))[0];
        $this->assertSame('warn', $problem['level']);
        $this->assertStringContainsString('NIRC Sec. 113(D)', $problem['message']);
        // what to change, said once for the items and the new ones
        $this->assertStringContainsString(Lang::line('rpos_setup_where_rate_and_new', 'DEFAULT', '12', 'VAT', 'VAT', '1,444'), $problem['message']);
        $this->assertStringNotContainsString(Lang::line('rpos_setup_where_new_rate', 'DEFAULT', '12', 'VAT', 'VAT'), $problem['message']);
        // a new shop: only the rate every new item gets
        $new_shop = ['items' => 0, 'rates' => [['items' => 0] + self::VAT_FACTS['rates'][0]]] + self::VAT_FACTS;
        $this->assertStringContainsString(Lang::line('rpos_setup_where_new_rate', 'DEFAULT', '12', 'VAT', 'VAT'), Checks::where($new_shop, Checks::all_rates($new_shop)));
        // no tax anywhere: nothing to warn about
        $clean = ['rates' => [], 'new_items' => [], 'untaxed' => 1444] + self::VAT_FACTS;
        $this->assertNotContains('non_vat_charges_vat', self::ids(self::tax(['bir_vat_status' => 'non_vat'], self::VAT_SHOP, $clean)['problems']));
    }

    public function test_a_non_vat_shop_may_not_give_new_items_vat_on_this_tab(): void
    {
        $base = ['use_destination_based_tax' => '0', 'default_tax_1_name' => 'VAT', 'default_tax_1_rate' => '12'] + self::VAT_SHOP;
        $items = ['system' => 'items', 'rates' => [], 'new_items' => [['name' => 'VAT', 'rate' => '12', 'included' => false, 'items' => 0, 'code' => '', 'category' => '', 'new' => true]]] + self::VAT_FACTS;
        // the Tax tab posts the rate with the registration: refused, on the rate
        $r = self::tax(['bir_vat_status' => 'non_vat', 'default_tax_1_name' => 'VAT', 'default_tax_1_rate' => '12'], $base, $items);
        $this->assertSame(['default_tax_1_rate'], array_keys($r['errors']));
        $this->assertSame([], $r['values']);
        // the rate set to 0 with it: saved
        $this->assertSame([], self::tax(['bir_vat_status' => 'non_vat', 'default_tax_1_name' => '', 'default_tax_1_rate' => '0'], $base, $items)['errors']);
        // a save that does not post the rate (the setup wizard's step) is not refused; the problem is listed
        $wizard = Rules::sections(['bir_business'], ['bir_vat_status' => 'non_vat'], [], 'en_PH', true, $base, $items, '2026-10-25');
        $this->assertSame([], $wizard['errors']);
        $this->assertContains('non_vat_default_rate_1', self::ids($wizard['problems']));
        // destination tax ignores Tax 1 / Tax 2: no refusal from them
        $this->assertNotContains('non_vat_default_rate_1', self::ids(Checks::tax(['bir_vat_status' => 'non_vat', 'default_tax_1_rate' => '12', 'use_destination_based_tax' => '1'], null)));
    }

    public function test_a_vat_registered_shop_is_warned_without_12_percent_vat_and_on_other_rates(): void
    {
        $none = ['rates' => [], 'new_items' => [], 'untaxed' => 1444] + self::VAT_FACTS;
        $this->assertContains('vat_without_vat', self::ids(Checks::tax(self::VAT_SHOP, $none)));
        $this->assertNotContains('vat_without_vat', self::ids(Checks::tax(self::VAT_SHOP, self::VAT_FACTS)));
        $ten = ['rates' => [['rate' => '10', 'items' => 3] + self::VAT_FACTS['rates'][0]]] + self::VAT_FACTS;
        $this->assertContains('vat_odd_rate', self::ids(Checks::tax(self::VAT_SHOP, $ten)));
        // every item charged VAT: the VAT-exempt medicines are named
        $this->assertContains('vat_on_every_item', self::ids(Checks::tax(self::VAT_SHOP, self::VAT_FACTS)));
        $this->assertNotContains('vat_on_every_item', self::ids(Checks::tax(self::VAT_SHOP, ['untaxed' => 12] + self::VAT_FACTS)));
        // SC/PWD sales charging VAT at a VAT-registered shop
        $this->assertContains('sc_pwd_vat_off', self::ids(Checks::tax(['sc_pwd_vat_exempt' => '0'] + self::VAT_SHOP, self::VAT_FACTS)));
        $this->assertNotContains('sc_pwd_vat_off', self::ids(Checks::tax(self::VAT_SHOP, self::VAT_FACTS)));
        // all of them warnings: a VAT-registered save is never refused for them
        foreach (Checks::tax(['sc_pwd_vat_exempt' => '0'] + self::VAT_SHOP, $none) as $p) {
            $this->assertSame('warn', $p['level'], $p['id']);
        }
    }

    public function test_the_vat_registration_not_set_warns_louder_while_vat_is_charged(): void
    {
        $unset = ['bir_vat_status' => ''] + self::VAT_SHOP;
        $problem = array_values(array_filter(Checks::tax($unset, self::VAT_FACTS), static fn (array $p): bool => $p['id'] === 'vat_status_missing'))[0];
        $this->assertSame(['warn', Lang::line('rpos_setup_check_vat_status_missing_charging')], [$problem['level'], $problem['message']]);
        $quiet = array_values(array_filter(Checks::tax($unset, ['rates' => [], 'new_items' => []] + self::VAT_FACTS), static fn (array $p): bool => $p['id'] === 'vat_status_missing'))[0];
        $this->assertSame(Lang::line('rpos_setup_check_vat_status_missing'), $quiet['message']);
    }

    // ------------------------------------------------------------ the BIR receipt (invoice)

    public function test_the_bir_receipt_is_chosen_only_with_what_it_prints(): void
    {
        $shop = ['business_min' => '', 'business_sn' => '', 'provider_ptu_no' => ''] + self::VAT_SHOP;
        $refused = Rules::receipt(['receipt_template' => 'receipt_bir'], $shop);
        $this->assertArrayHasKey('receipt_template', $refused['errors']);
        $this->assertStringContainsString(Lang::line('config_business_min'), $refused['errors']['receipt_template']);
        $this->assertSame([], $refused['values']);
        // the TIN typed without its branch: the BIR receipt would print it so
        $complete = ['business_min' => 'MIN-1', 'business_sn' => 'SN-1', 'provider_ptu_no' => 'PTU-1'] + self::VAT_SHOP;
        $this->assertSame(Lang::line('rpos_setup_check_tin_without_branch', '123-456-789-00000'), Rules::receipt(['receipt_template' => 'receipt_bir'], $complete)['errors']['receipt_template']);
        $this->assertStringStartsWith(Lang::line('rpos_setup_check_tin_without_branch', '123-456-789-00000') . ' ', $refused['errors']['receipt_template'], 'two refusals: both said');
        $this->assertSame([], Rules::receipt(['receipt_template' => 'receipt_bir'], ['business_tin' => '123-456-789-00000'] + $complete)['errors']);
        $this->assertArrayHasKey('receipt_template', Rules::receipt(['receipt_template' => 'receipt_bir'], ['business_tin' => '123-456-789-00000', 'bir_vat_status' => ''] + $complete)['errors'], 'no VAT registration: refused too');
        // the other receipts never ask
        $this->assertSame([], Rules::receipt(['receipt_template' => 'receipt_default'], $shop)['errors']);
        // and while the BIR receipt is in use, the Tax tab cannot empty them
        $in_use = ['receipt_template' => 'receipt_bir', 'business_tin' => '123-456-789-00000'] + $complete;
        $this->assertArrayHasKey('business_min', self::tax(['business_min' => ''], $in_use)['errors']);
        $this->assertSame([], self::tax(['business_min' => 'MIN-2'], $in_use)['errors']);
    }

    // ------------------------------------------------------------ the rest of the tab

    public function test_the_other_checks_are_warnings(): void
    {
        $ids = self::ids(Checks::tax(['company' => 'Company Name', 'address' => 'Company Address', 'return_policy' => 'THIS RECEIPT SERVES AS A SALES INVOICE.',
            'provider_expire_date' => '07/31/2025', 'bir_twa' => '1', 'bir_twa_since' => '', 'bir_inventory_method' => 'weighted_average'] + self::VAT_SHOP, self::VAT_FACTS, '2026-10-25'));
        foreach (['placeholder_company', 'placeholder_address', 'footer_says_invoice', 'accreditation_expired', 'twa_since_missing', 'method_not_pos'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertNotContains('accreditation_expired', self::ids(Checks::tax(['provider_expire_date' => '2027-07-31'] + self::VAT_SHOP, null, '2026-10-25')));
        // FIFO is the closest to what the POS does: no warning; not set while the average-price box is ticked: warned
        $this->assertNotContains('method_not_pos', self::ids(Checks::tax(['bir_inventory_method' => 'fifo'] + self::VAT_SHOP, null)));
        $this->assertContains('method_fallback', self::ids(Checks::tax(['receiving_calculate_average_price' => '1'] + self::VAT_SHOP, null)));
        // the BIR receipt may say what it is
        $this->assertNotContains('footer_says_invoice', self::ids(Checks::tax(['receipt_template' => 'receipt_bir', 'return_policy' => 'THIS SERVES AS YOUR INVOICE'] + self::VAT_SHOP, null)));
    }

    public function test_the_locale_checks(): void
    {
        $now = strtotime('2026-10-25 12:00:00 UTC');
        $this->assertSame([], Checks::locale(['timezone' => 'Asia/Manila', 'currency_code' => 'PHP'], $now));
        $this->assertSame([], Checks::locale(['timezone' => 'Asia/Hong_Kong', 'currency_code' => 'php'], $now), 'the same UTC+8 clock');
        $this->assertSame(['timezone_not_ph', 'currency_not_php'], self::ids(Checks::locale(['timezone' => 'America/New_York', 'currency_code' => 'USD'], $now)));
        // warnings only: the save goes through
        $r = Rules::locale(['timezone' => 'America/New_York'], self::VAT_SHOP);
        $this->assertSame([], $r['errors']);
        $this->assertSame('America/New_York', $r['values']['timezone']);
    }

    public function test_refusals_need_their_field_posted(): void
    {
        $problems = [['id' => 'a', 'level' => 'refuse', 'fields' => ['business_tin', 'receipt_template'], 'message' => 'A'], ['id' => 'b', 'level' => 'warn', 'fields' => ['business_tin'], 'message' => 'B']];
        $this->assertSame(['receipt_template' => 'A'], Checks::refusals($problems, ['receipt_template', 'receipt_font_size']));
        $this->assertSame([], Checks::refusals($problems, ['bir_rdo_code']));
        $this->assertSame([], Checks::about($problems, ['tax_id']));
        $this->assertCount(2, Checks::about($problems, ['business_tin']));
    }

    // ------------------------------------------------------------ what the shop's taxes charge

    public function test_vat_facts_are_read_as_the_register_charges(): void
    {
        $file = sys_get_temp_dir() . '/rpos-sections-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('sectionstest', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        try {
            $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql');
            $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
            $tables[] = 'rpos_migrations';
            usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $db->pdo()->exec(preg_replace_callback('/"(' . implode('|', array_map('preg_quote', $tables)) . ')"/', static fn (array $m): string => '"' . DB_PREFIX . $m[1] . '"', $sql));
            $pdo = $db->pdo();
            $pdo->exec("INSERT INTO ospos_tax_codes (tax_code_id, tax_code, tax_code_name, city, state, deleted) VALUES (1, 'DEFAULT', 'default', '', '', 0)");
            $pdo->exec("INSERT INTO ospos_tax_categories (tax_category_id, tax_category, tax_group_sequence, deleted) VALUES (1, 'VAT', 10, 0), (2, 'EXEMPT', 20, 0)");
            $pdo->exec("INSERT INTO ospos_tax_jurisdictions (jurisdiction_id, jurisdiction_name, tax_group, tax_type, reporting_authority, tax_group_sequence, cascade_sequence, deleted) VALUES (1, 'Philippines', 'VAT', 0, 'BIR', 10, 1, 0)");
            $pdo->exec('INSERT INTO ospos_tax_rates (tax_rate_id, rate_tax_code_id, rate_tax_category_id, rate_jurisdiction_id, tax_rate, tax_rounding_code) VALUES (1, 1, 1, 1, 120000, 1), (2, 1, 2, 1, 0, 1)');
            // 3 items in no category (the default, VAT), 1 in VAT, 2 exempt, 1 deleted
            foreach ([null, null, null, 1, 2, 2] as $i => $cat) {
                $pdo->exec("INSERT INTO ospos_items (name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, deleted, tax_category_id) VALUES ('Item $i', 'Meds', '', 100, 150, 0, 0, 0, " . ($cat === null ? 'NULL' : $cat) . ')');
            }
            $pdo->exec("INSERT INTO ospos_items (name, category, description, cost_price, unit_price, allow_alt_description, is_serialized, deleted, tax_category_id) VALUES ('Gone', 'Meds', '', 100, 150, 0, 0, 1, 1)");
            $facts = Store::vat_facts($db, ['use_destination_based_tax' => '1', 'default_tax_code' => '1', 'default_tax_category' => '1']);
            $this->assertSame(['destination', 6, 2, 'DEFAULT', 'VAT'], [$facts['system'], $facts['items'], $facts['untaxed'], $facts['code'], $facts['category']]);
            $this->assertSame([['name' => 'VAT', 'rate' => '12', 'included' => true, 'items' => 4, 'code' => 'DEFAULT', 'category' => 'VAT', 'new' => false]], $facts['rates']);
            $this->assertCount(1, $facts['new_items']);
            $this->assertSame(Lang::line('rpos_setup_summary_rate_inside', '12', 'VAT', '4', '6', ' ' . Lang::line('rpos_setup_summary_in_category', 'VAT')), Checks::summary($facts)[1]);

            // the items' own taxes (destination tax off): 12% on two items, added on top (tax_included off), Tax 1 for new ones
            $pdo->exec('INSERT INTO ospos_items_taxes (item_id, name, percent) VALUES (1, \'VAT\', 12000), (2, \'VAT\', 12000), (3, \'VAT\', 0)');
            $own = Store::vat_facts($db, ['use_destination_based_tax' => '0', 'tax_included' => '0', 'default_tax_1_name' => 'VAT', 'default_tax_1_rate' => '12']);
            $this->assertSame(['items', 4], [$own['system'], $own['untaxed']]);
            $this->assertSame([['name' => 'VAT', 'rate' => '12', 'included' => false, 'items' => 2, 'code' => '', 'category' => '', 'new' => false]], $own['rates']);
            $this->assertSame('12', $own['new_items'][0]['rate']);
            $this->assertTrue(Checks::charges($own));
            // no Tax 1 for new items and the items' taxes gone: nothing charged
            $pdo->exec('DELETE FROM ospos_items_taxes');
            $this->assertFalse(Checks::charges(Store::vat_facts($db, ['use_destination_based_tax' => '0'])));
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    // ------------------------------------------------------------ the sections drawn

    /** @return array<string, list<string>> every section's HTML in en-US and tl-PH */
    private static function drawn(array $config = self::VAT_SHOP): array
    {
        $out = [];
        foreach (['en-US', 'tl-PH'] as $code) {
            self::language($code);
            foreach (array_keys(Sections::ALL) as $id) {
                $out[$code][$id] = Sections::render($id, ['c' => $config, 'vat' => self::VAT_FACTS, 'problems' => [], 'lists' => self::LISTS, 'example' => '₱1,234,567,890.12']);
            }
        }
        self::language('en-US');

        return $out;
    }

    private static function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($doc);
    }

    public function test_every_field_says_what_it_is_in_both_languages(): void
    {
        foreach (self::drawn() as $code => $sections) {
            foreach ($sections as $id => $html) {
                $x = self::dom($html);
                $this->assertSame(1, $x->query('//*[contains(concat(" ", @class, " "), " rpos-section-title ")]')->length, "$code $id has its title");
                $fields = $x->query('//input[@name and not(@type="hidden")] | //select[@name] | //textarea[@name]');
                $this->assertGreaterThan(0, $fields->length, "$code $id has fields");
                foreach ($fields as $field) {
                    $name = $field->getAttribute('name');
                    $described = trim($field->getAttribute('aria-describedby'));
                    $this->assertNotSame('', $described, "$code $id: $name explains itself");
                    foreach (preg_split('/\s+/', $described) as $help_id) {
                        $help = $x->query('//*[@id="' . $help_id . '"]')->item(0);
                        $this->assertNotNull($help, "$code $id: $name's line $help_id");
                        $text = trim($help->textContent);
                        $this->assertGreaterThan(20, mb_strlen($text), "$code $id: $name's line says something");
                        $this->assertStringNotContainsString('rpos_setup_', $text, "$code $id: $name's line is a language line");
                    }
                }
                $this->assertStringNotContainsString('>rpos_', $html, "$code $id: every word is a language line");
            }
        }
    }

    public function test_the_choices_say_what_each_does_and_what_the_pos_does(): void
    {
        foreach (self::drawn() as $code => $sections) {
            $x = self::dom($sections['bir_books']);
            $method = $x->query('//details[@id="bir_inventory_method_choices"]')->item(0);
            $this->assertNotNull($method, $code);
            $this->assertSame(5, $x->query('.//dt', $method)->length, "$code: the four methods and Not set");
            $this->assertSame(5, $x->query('.//dd', $method)->length, $code);
            self::language($code);
            $this->assertStringContainsString(Lang::line('rpos_setup_method_pos'), html_entity_decode($method->ownerDocument->saveHTML($method)), $code);
            self::language('en-US');
            foreach (['bir_business' => 'bir_vat_status', 'bir_books' => 'bir_income_tax_option', 'locale_money' => 'cash_rounding_code', 'locale_payments' => 'payment_options_order'] as $section => $field) {
                $this->assertSame(1, self::dom($sections[$section])->query('//details[@id="' . $field . '_choices"]')->length, "$code $field");
            }
        }
    }

    public function test_only_the_supported_languages_and_philippine_time_first(): void
    {
        $html = self::drawn()['en-US'];
        $x = self::dom($html['locale_language']);
        $this->assertSame(array_keys(Lang::SUPPORTED), array_map(static fn (DOMElement $o): string => $o->getAttribute('value'), iterator_to_array($x->query('//select[@name="language"]/option'))));
        $this->assertSame('tl-PH:talong', $x->query('//select[@name="language"]/option[@selected]')->item(0)->getAttribute('value'));
        $zones = self::dom($html['locale_time'])->query('//select[@name="timezone"]/option');
        $this->assertSame('Asia/Manila', $zones->item(0)->getAttribute('value'));
        // a zone the shop saved stays chosen
        $this->assertSame('Asia/Hong_Kong', self::dom($html['locale_time'])->query('//select[@name="timezone"]/option[@selected]')->item(0)->getAttribute('value'));
        // AM/PM only, each with an example
        $times = array_map(static fn (DOMElement $o): string => $o->getAttribute('value'), iterator_to_array(self::dom($html['locale_time'])->query('//select[@name="timeformat"]/option')));
        $this->assertSame(['h:i:s a', 'h:i:s A'], $times);
    }

    /** What a browser posts for $html: every enabled named field, a checkbox's own value over its hidden twin */
    private static function posted(string $html): array
    {
        $x = self::dom($html);
        $post = [];
        foreach ($x->query('//input[@name] | //select[@name] | //textarea[@name]') as $el) {
            if ($el->hasAttribute('disabled')) {
                continue;
            }
            $name = $el->getAttribute('name');
            if ($el->nodeName === 'select') {
                $chosen = $x->query('.//option[@selected]', $el)->item(0) ?? $x->query('.//option', $el)->item(0);
                $post[$name] = $chosen?->getAttribute('value') ?? '';
            } elseif ($el->nodeName === 'textarea') {
                $post[$name] = preg_replace('/^\n/', '', $el->textContent);
            } elseif ($el->getAttribute('type') === 'checkbox') {
                if ($el->hasAttribute('checked')) {
                    $post[$name] = $el->getAttribute('value');
                }
            } else {
                $post[$name] = $el->getAttribute('value');
            }
        }

        return $post;
    }

    public function test_a_tab_posted_back_as_drawn_saves_the_stored_values(): void
    {
        $shops = [
            self::VAT_SHOP,
            // a shop with odd and missing settings: the page must neither show another choice nor save one unseen
            ['cash_decimals' => '', 'payment_options_order' => 'cashdebitcredit', 'tax_included' => '1', 'use_destination_based_tax' => '0', 'default_tax_1_name' => 'VAT',
                'default_tax_1_rate' => '12', 'sc_pwd_vat_exempt' => '0', 'bir_vat_status' => '', 'timezone' => 'Asia/Manila', 'language_code' => 'en-US', 'language' => 'english'] + self::VAT_SHOP,
        ];
        foreach ($shops as $i => $shop) {
            $drawn = self::drawn($shop)['en-US'];
            foreach (['tax' => Sections::TABS['tax'], 'locale' => Sections::TABS['locale']] as $tab => $ids) {
                $post = self::posted(implode('', array_map(static fn (string $id): string => $drawn[$id], $ids)));
                $r = Rules::sections($ids, $post, self::LISTS, 'en_PH', true, $shop, self::VAT_FACTS, '2026-10-25');
                // what each section would write, refused or not
                $batch = new \RposConfig\Batch($post);
                foreach ($ids as $id) {
                    Rules::section($id, $batch, self::LISTS);
                }
                foreach ($batch->pending() as $key => $value) {
                    if (array_key_exists($key, $shop)) {
                        $this->assertSame((string) $shop[$key], $value, "shop $i, $tab: $key kept as stored");
                    }
                }
                if ($i === 1 && $tab === 'locale') {
                    // the missing cash decimals is shown as Not set and saving it is refused, never turned into a choice
                    $this->assertArrayHasKey('cash_decimals', $r['errors']);
                }
            }
        }
    }
}

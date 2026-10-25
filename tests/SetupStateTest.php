<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Rules;
use RposConfig\Sections;
use RposConfig\Store;

/*
 * The shop's setup (#91) and setup check (#95), modules/setup: when it shows (owner, 2026-10-25: only where the shop's
 * own switch is on, "for the setup wizard you are only allowed to deploy on test isntance"; a shop is fresh while it
 * has never sold or received; a shop that sells is NEVER sent to it), its steps made of Settings' sections saving
 * through Settings' own rules, the cash drawer's two settings, the SC/PWD customers with a fixed discount listed.
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/config/lib/Form.php';
require_once __DIR__ . '/../modules/setup/lib/Setup_state.php';

final class SetupStateTest extends TestCase
{
    private const PAGE = ['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_ACCEPT' => 'text/html'];
    private const ON = ['rpos_setup_wizard' => '1'];
    private const ADMIN = ['rpos_person_id' => 2];

    private string $file;
    private Db $db;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'module', 'config', 'rpos_config', 'enum', 'sales', 'rpos_bir', 'rpos_setup'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-setuptest-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('setuptest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql');
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $tables[] = 'rpos_migrations';
        usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->db->pdo()->exec(preg_replace_callback('/"(' . implode('|', array_map('preg_quote', $tables)) . ')"/', static fn (array $m): string => '"' . DB_PREFIX . $m[1] . '"', $sql));
        $pdo = $this->db->pdo();
        foreach ([1 => 'super', 2 => 'owner1'] as $id => $user) {
            $pdo->exec("INSERT INTO ospos_people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ($id, '$user', '', '', '', '', '', '', '', '', '', '')");
            $pdo->exec("INSERT INTO ospos_employees (username, password, person_id, deleted) VALUES ('$user', 'x', $id, 0)");
        }
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    /** sends() with counting callables: [the answer, how many times the database was asked] */
    private static function sends(array $config, array $server = self::PAGE, array $session = self::ADMIN, string $module = 'home', bool $grant = true, bool $fresh = true): array
    {
        $asked = 0;
        $answer = Setup_state::sends($config, $server, $session, $module,
            static function () use (&$asked, $grant): bool { $asked++; return $grant; },
            static function () use (&$asked, $fresh): bool { $asked++; return $fresh; });

        return [$answer, $asked];
    }

    public function test_a_fresh_shop_has_never_sold_nor_received(): void
    {
        $this->assertTrue(Setup_state::fresh($this->db));
        // one sale of any kind (here a suspended one) and the shop is no longer fresh, for good
        $this->db->pdo()->exec("INSERT INTO ospos_sales (sale_time, customer_id, employee_id, comment, invoice_number, quote_number, sale_status, dinner_table_id, work_order_number, sale_type) VALUES ('2026-10-25 09:00:00', NULL, 2, '', NULL, NULL, 1, NULL, NULL, 0)");
        $this->assertFalse(Setup_state::fresh($this->db));
        $this->db->pdo()->exec('DELETE FROM ospos_sales');
        $this->db->pdo()->exec("INSERT INTO ospos_receivings (receiving_time, supplier_id, employee_id, comment, payment_type, reference) VALUES ('2026-10-25 09:00:00', NULL, 2, '', 'Cash', NULL)");
        $this->assertFalse(Setup_state::fresh($this->db), 'a receiving is enough');
    }

    public function test_nothing_shows_without_the_shops_own_switch(): void
    {
        // a fresh shop, its admin, a page: without the switch never, and the database is not even asked
        foreach ([[], ['rpos_setup_wizard' => ''], ['rpos_setup_wizard' => '0'], ['rpos_setup_wizard' => 'yes']] as $config) {
            $this->assertSame([false, 0], self::sends($config));
        }
        $this->assertSame([true, 2], self::sends(self::ON));
        $this->assertFalse(Setup_state::offers_check([], true, static fn (): bool => false));
    }

    public function test_a_shop_that_sells_is_never_sent_to_the_setup(): void
    {
        $this->db->pdo()->exec("INSERT INTO ospos_sales (sale_time, customer_id, employee_id, comment, invoice_number, quote_number, sale_status, dinner_table_id, work_order_number, sale_type) VALUES ('2026-10-25 09:00:00', NULL, 2, '', NULL, NULL, 0, NULL, NULL, 0)");
        $db = $this->db;
        $this->assertFalse(Setup_state::sends(self::ON, self::PAGE, self::ADMIN, 'sales', static fn (): bool => true, static fn (): bool => Setup_state::fresh($db)));
        $this->assertSame('check', Setup_state::mode(self::ON, Setup_state::fresh($db)));
        // it is offered the setup check instead, from the banner, until the check is finished
        $this->assertTrue(Setup_state::offers_check(self::ON, true, static fn (): bool => Setup_state::fresh($db)));
        $this->assertFalse(Setup_state::offers_check(self::ON + ['rpos_setup_checked_at' => '2026-10-25 10:00:00'], true, static fn (): bool => false));
        $this->assertFalse(Setup_state::offers_check(self::ON, false, static fn (): bool => false), 'only to the shop\'s admin');
    }

    public function test_who_and_what_is_sent(): void
    {
        $this->assertSame([true, 2], self::sends(self::ON));
        // the setup is over (finished or skipped)
        $this->assertFalse(self::sends(self::ON + ['rpos_setup_done' => 'done'])[0]);
        $this->assertFalse(self::sends(self::ON + ['rpos_setup_done' => 'skipped'])[0]);
        // Later, for this sign-in (anyone: "super" can always look around)
        $this->assertFalse(self::sends(self::ON, self::PAGE, self::ADMIN + [Setup_state::LATER => true])[0]);
        // not signed in, no "config" grant
        $this->assertFalse(self::sends(self::ON, self::PAGE, [])[0]);
        $this->assertFalse(self::sends(self::ON, self::PAGE, self::ADMIN, 'home', false)[0]);
        // the setup itself, Settings, Taxes, signing in and out, the Radiance Store bridge, the live stream
        foreach (['setup', 'config', 'taxes', 'login', 'radiance_sync', 'live', 'Login'] as $module) {
            $this->assertFalse(self::sends(self::ON, self::PAGE, self::ADMIN, $module)[0], $module);
        }
        // only a page a browser opens: never HTMX, a POST, a script's fetch, an image or a download
        foreach ([
            ['HTTP_HX_REQUEST' => 'true'] + self::PAGE,
            ['REQUEST_METHOD' => 'POST'] + self::PAGE,
            ['HTTP_SEC_FETCH_MODE' => 'cors'] + self::PAGE,
            ['HTTP_SEC_FETCH_DEST' => 'image'] + self::PAGE,
            ['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'application/json'],
        ] as $server) {
            $this->assertFalse(self::sends(self::ON, $server)[0], json_encode($server));
        }
        $this->assertTrue(Setup_state::navigation(['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'text/html,application/xhtml+xml']), 'a browser without Sec-Fetch');
        // the switch is what config/config.php's interceptor reads: modules/setup runs after modules/guard
        $this->assertStringContainsString("define('INTERCEPTORS', ['guard' => 'check', 'setup' => 'check']);", (string) file_get_contents(__DIR__ . '/../config/config.php'));
    }

    public function test_the_steps_of_each_setup(): void
    {
        $this->assertSame(['business', 'bir', 'vat', 'receipt', 'cash', 'location', 'language'], Setup_state::steps('wizard'));
        $this->assertSame(['overview', 'business', 'bir', 'vat', 'receipt', 'cash', 'language'], Setup_state::steps('check'));
        $this->assertSame('wizard', Setup_state::mode([], true));
        $this->assertSame('check', Setup_state::mode(['rpos_setup_done' => 'done'], true));
        $this->assertSame('bir', Setup_state::next('wizard', 'business'));
        $this->assertSame('cash', Setup_state::next('check', 'language', -1));
        $this->assertNull(Setup_state::next('wizard', 'language'));
        $this->assertNull(Setup_state::next('check', 'location'));
        // every step is Settings' own sections; only BIR may be left for later in a new shop
        foreach (Setup_state::STEPS as $id => [$title, $intro, $sections, $part, $later]) {
            foreach ($sections as $section) {
                $this->assertArrayHasKey($section, Sections::ALL, $id);
            }
            $this->assertSame($id === 'bir', $later, $id);
            $this->assertNotSame($title, Lang::line($title), $id);
            $this->assertNotSame($intro, Lang::line($intro), $id);
        }
    }

    public function test_each_step_saves_through_settings_rules(): void
    {
        $save = static fn (string $step, array $post, array $stored = []): array => Rules::sections(Setup_state::STEPS[$step][2], $post, [], 'en_PH', true, $stored, null, '2026-10-25');
        // Your shop: Information's required fields
        $this->assertSame(['company', 'address'], array_keys($save('business', ['company' => '', 'address' => ' ', 'phone' => '0917 123 4567', 'email' => ''])['errors']));
        // BIR: the TIN in BIR's form, as on Settings > Buwis
        $this->assertArrayHasKey('business_tin', $save('bir', ['business_tin' => '123'])['errors']);
        $ok = $save('bir', ['business_tin' => '123-456-789-00000', 'bir_branch_code' => '00000', 'bir_vat_status' => 'non_vat', 'business_min' => 'M1']);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['123-456-789-00000', 'non_vat', 'M1'], [$ok['values']['business_tin'], $ok['values']['bir_vat_status'], $ok['values']['business_min']]);
        // Receipt: the BIR receipt only with what it prints; the bottom message required
        $this->assertArrayHasKey('receipt_template', $save('receipt', ['receipt_template' => 'receipt_bir', 'return_policy' => 'Salamat'])['errors']);
        $this->assertArrayHasKey('return_policy', $save('receipt', ['receipt_template' => 'receipt_default', 'return_policy' => ''])['errors']);
        // Language: only a language radiance-pos speaks
        $this->assertSame(['language_code' => 'en-US', 'language' => 'english'], array_intersect_key($save('language', ['language' => 'en-US:english'])['values'], ['language_code' => 1, 'language' => 1]));
        $this->assertArrayHasKey('language', $save('language', ['language' => 'fr-FR:french'])['errors']);
    }

    public function test_the_cash_drawer_settings(): void
    {
        $save = static fn (array $post): array => Rules::sections(['cash_open'], $post);
        $this->assertSame(['rpos_cash_open_required' => '1', 'rpos_cash_open_default' => '100050'], $save(['rpos_cash_open_required' => 'rpos_cash_open_required', 'rpos_cash_open_default' => '1,000.5'])['values']);
        $this->assertSame('150000', $save(['rpos_cash_open_default' => '₱1500.00'])['values']['rpos_cash_open_default']);
        $this->assertSame('0', $save(['rpos_cash_open_default' => '0'])['values']['rpos_cash_open_default']);
        $this->assertSame(['rpos_cash_open_required' => '0', 'rpos_cash_open_default' => ''], $save(['rpos_cash_open_required' => '', 'rpos_cash_open_default' => ''])['values']);
        foreach (['-5', '1.234', 'abc', '10.', '1e3'] as $bad) {
            $this->assertArrayHasKey('rpos_cash_open_default', $save(['rpos_cash_open_default' => $bad])['errors'], $bad);
        }
        // shown back in pesos
        $html = Sections::render('cash_open', ['c' => ['rpos_cash_open_required' => '1', 'rpos_cash_open_default' => '100050']]);
        $this->assertStringContainsString('value="1000.50"', $html);
        $this->assertStringContainsString('id="rpos_cash_open_required" value="rpos_cash_open_required" checked', $html);
        // the setup check names it while it is off
        $this->assertSame(['cash_open_off'], array_column(Checks::shop([]), 'id'));
        $this->assertSame([], Checks::shop(['rpos_cash_open_required' => '1']));
    }

    public function test_sc_pwd_customers_with_a_fixed_discount_are_listed_not_changed(): void
    {
        $pdo = $this->db->pdo();
        foreach ([[10, 'Ana', 'Cruz', 'SC', 1, 2000], [11, 'Ben', 'Reyes', 'PWD', 0, 2000], [12, 'Cora', 'Diaz', 'pwd', 1, 1500], [13, 'Dan', 'Uy', '', 1, 500], [14, 'Eve', 'Lim', 'SC', 1, 2000]] as [$id, $first, $last, $code, $type, $discount]) {
            $pdo->exec("INSERT INTO ospos_people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments) VALUES ($id, '$first', '$last', '', '', '', '', '', '', '', '', '')");
            $pdo->exec("INSERT INTO ospos_customers (person_id, discount, discount_type, discount_code, taxable, consent, deleted, date, employee_id, tax_id) VALUES ($id, $discount, $type, '$code', 1, 1, " . ($id === 14 ? 1 : 0) . ", '2026-01-01 00:00:00', 1, '')");
        }
        $before = $pdo->query('SELECT person_id, discount, discount_type, discount_code FROM ospos_customers ORDER BY person_id')->fetchAll(PDO::FETCH_ASSOC);
        $fixed = Store::fixed_sc_pwd($this->db);
        $this->assertSame([['person_id' => 10, 'name' => 'Ana Cruz', 'discount' => '20.00', 'code' => 'SC'], ['person_id' => 12, 'name' => 'Cora Diaz', 'discount' => '15.00', 'code' => 'PWD']], $fixed);
        $this->assertSame($before, $pdo->query('SELECT person_id, discount, discount_type, discount_code FROM ospos_customers ORDER BY person_id')->fetchAll(PDO::FETCH_ASSOC), 'nothing changed');
        $this->assertContains('sc_pwd_fixed', array_column(Checks::shop(['rpos_cash_open_required' => '1'], $fixed), 'id'));
    }
}

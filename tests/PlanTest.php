<?php
use PHPUnit\Framework\TestCase;
use Radiance\Features;
use Radiance\Plan;
use Radiance\PlanLimit;

/*
 * The free plan (owner, 2026-12-07: "payagan ang free tier na limited lang ang free"; core/Plan): the plan file (none, or one
 * that doesn't parse: paid, so every shop that exists today is untouched), the limits and what counts toward each on a real
 * shop file, the refusal and its words in both languages, the BIR addresses, and the union with the admin's features.
 */
require_once __DIR__ . '/PeopleShopTest.php';

final class PlanTest extends TestCase
{
    private string $home = '';

    protected function setUp(): void
    {
        Plan::given(null);
        Features::given(null);
        $this->home = sys_get_temp_dir() . '/rpos-plan-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run/plans', 0700, true);
    }

    protected function tearDown(): void
    {
        Plan::given(null);
        Features::given(null);
        foreach (glob($this->home . '/run/plans/*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->home . '/run/plans');
        @rmdir($this->home . '/run');
        @rmdir($this->home);
    }

    private function write(string $slug, string $text): void
    {
        file_put_contents(Plan::file($this->home, $slug), $text);
    }

    private static function logged(callable $run): string
    {
        $log = tempnam(sys_get_temp_dir(), 'rpos-plan-log-');
        $was = ini_set('error_log', $log);
        try {
            $run();
        } finally {
            ini_set('error_log', (string) $was);
        }
        $text = (string) file_get_contents($log);
        unlink($log);

        return $text;
    }

    public function test_the_limits_are_the_owners(): void
    {
        $this->assertSame(['locations' => 1, 'people' => 2, 'items' => 300, 'sales_month' => 500], Plan::LIMITS);
    }

    public function test_no_file_is_paid_and_a_plan_file_free(): void
    {
        $this->assertFalse(Plan::read($this->home, 'shop-a'), 'no file: paid');
        $this->write('shop-a', json_encode(['v' => 1, 'plan' => 'free', 'at' => 1765100000]));
        $this->assertTrue(Plan::read($this->home, 'shop-a'));
        $this->assertFalse(Plan::read($this->home, 'shop-b'), 'another shop: paid');
        $this->write('shop-c', json_encode(['v' => 1, 'plan' => 'paid', 'at' => 1]));
        $this->assertFalse(Plan::read($this->home, 'shop-c'), 'any plan but free is paid');
        $this->write('shop-d', json_encode(['v' => 2, 'plan' => 'free']));
        $this->assertTrue(Plan::read($this->home, 'shop-d'), 'a later format still says free');
    }

    public function test_a_file_that_is_not_a_plan_file_is_paid_with_a_log_line(): void
    {
        foreach (['not json', '{"v": 1}', '{"plan": "free"}', '{"v": 0, "plan": "free"}', '[]', '{"v": 1, "plan": 5}'] as $raw) {
            $this->write('shop-a', $raw);
            $log = self::logged(function () use ($raw): void {
                $this->assertFalse(Plan::read($this->home, 'shop-a'), $raw);
            });
            $this->assertStringContainsString('run/plans/shop-a.json is not a plan file', $log, $raw);
        }
        $this->assertFalse(Plan::read($this->home, '../escape'), 'a slug that is not one');
    }

    public function test_free_is_what_a_test_says_else_the_file(): void
    {
        $this->assertFalse(Plan::free(), 'no shop: paid');
        Plan::given(true);
        $this->assertTrue(Plan::free());
        Plan::given(false);
        $this->assertFalse(Plan::free());
    }

    public function test_free_has_every_switchable_feature_off_with_the_admins_file_kept_in_the_union(): void
    {
        Features::given(['chat']);
        $this->assertSame(['chat'], Features::off_list(), 'paid: the admin\'s file only');
        Plan::given(true);
        $this->assertSame(Features::MAY_BE_OFF, Features::off_list(), 'free: all of them, in the admin\'s order');
        foreach (Features::MAY_BE_OFF as $id) {
            $this->assertFalse(Features::on($id), $id);
        }
        foreach (Features::ALWAYS_ON as $id) {
            $this->assertTrue(Features::on($id), $id . ' is the core');
        }
        $this->assertNotNull(Features::route_off('giftcards', 'index'));
        Plan::given(false);
        Features::given(null);
        $this->assertSame([], Features::off_list());
    }

    public function test_the_bir_addresses_are_refused_only_for_a_free_shop(): void
    {
        $this->assertNull(Plan::route_off('reports', 'bir'), 'paid');
        Plan::given(true);
        foreach ([['reports', 'bir'], ['reports', 'close_z'], ['config', 'use_machine'], ['config', 'save_machine']] as [$module, $method]) {
            $this->assertSame(Plan::BIR_ID, Plan::route_off($module, $method), $module . '/' . $method);
        }
        $this->assertNull(Plan::route_off('reports', 'index'));
        $this->assertNull(Plan::route_off('sales', 'receipt'));
        $this->assertNotSame('', Features::name(Plan::BIR_ID));
    }

    /** @return array{0: Db, 1: string} the people test shop: super (1), three employees (2, 3, 4), one location, no item */
    private static function shop(): array
    {
        [$db, $file] = rpos_people_test_shop('plan_' . bin2hex(random_bytes(3)));
        Radiance\AppConfig::set_all([]);

        return [$db, $file];
    }

    private static function item(Db $db, string $name): void
    {
        $db->insert('items', ['name' => $name, 'category' => 'X', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0]);
    }

    public function test_what_each_limit_counts(): void
    {
        [$db, $file] = self::shop();
        try {
            $this->assertSame(1, Plan::used($db, 'locations'));
            $this->assertSame(3, Plan::used($db, 'people'), 'super is never counted');
            $this->assertSame(0, Plan::used($db, 'items'));
            $this->assertSame(0, Plan::used($db, 'sales_month'));

            self::item($db, 'A');
            self::item($db, 'B');
            $db->exec('UPDATE {items} SET deleted = 1 WHERE name = :n', ['n' => 'B']);
            $this->assertSame(1, Plan::used($db, 'items'), 'an archived item is not counted');
            $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 4');
            $this->assertSame(2, Plan::used($db, 'people'), 'a deleted employee is not counted');
            $db->insert('stock_locations', ['location_name' => 'old', 'deleted' => 1]);
            $this->assertSame(1, Plan::used($db, 'locations'), 'an archived branch is not counted');

            // sales: this month's completed ones; a held one, a return and last month's are not
            $now = (new DateTimeImmutable('now', new DateTimeZone(Plan::TZ)))->format('Y-m-d H:i:s');
            $last = (new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone(Plan::TZ)))->modify('-1 second')->format('Y-m-d H:i:s');
            foreach ([[$now, 0, 0], [$now, 0, 0], [$now, 1, 0], [$now, 0, 4], [$last, 0, 0]] as [$time, $status, $type]) {
                $db->insert('sales', ['sale_time' => $time, 'employee_id' => 2, 'sale_status' => $status, 'sale_type' => $type]);
            }
            $this->assertSame(2, Plan::used($db, 'sales_month'));
            // a held sale cancelled never took a slot; a completed one voided afterwards still has it
            $db->insert('sales', ['sale_time' => $now, 'employee_id' => 2, 'sale_status' => 2, 'sale_type' => 0]);
            $this->assertSame(2, Plan::used($db, 'sales_month'), 'a cancelled held sale is not counted');
            $voided = (int) $db->insert('sales', ['sale_time' => $now, 'employee_id' => 2, 'sale_status' => 2, 'sale_type' => 0]);
            $db->insert('sales_payments', ['sale_id' => $voided, 'payment_type' => 'Cash', 'payment_amount' => 100, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 2]);
            $this->assertSame(3, Plan::used($db, 'sales_month'), 'a voided sale keeps its slot');
        } finally {
            @unlink($file);
        }
    }

    public function test_check_refuses_only_a_free_shop_at_its_limit(): void
    {
        [$db, $file] = self::shop();
        try {
            // paid: never refused
            Plan::check($db, 'people');
            Plan::check($db, 'locations');
            Plan::given(true);
            // free: the shop has 3 people (limit 2) and 1 branch (limit 1)
            foreach (['people', 'locations'] as $limit) {
                try {
                    Plan::check($db, $limit);
                    $this->fail($limit . ' refused');
                } catch (PlanLimit $e) {
                    $this->assertSame($limit, $e->limit);
                }
            }
            // items: 299 fit one more, 300 do not; an import of several is counted whole
            for ($i = 0; $i < 299; $i++) {
                self::item($db, 'item ' . $i);
            }
            Plan::check($db, 'items');
            $this->assertTrue(Plan::room($db, 'items', 1));
            $this->assertFalse(Plan::room($db, 'items', 2), 'two more would pass 300');
            self::item($db, 'the 300th');
            $this->expectException(PlanLimit::class);
            Plan::check($db, 'items');
        } finally {
            @unlink($file);
        }
    }

    public function test_the_summary_is_for_a_free_shop_only(): void
    {
        [$db, $file] = self::shop();
        try {
            $this->assertSame([], Plan::summary($db));
            Plan::given(true);
            $this->assertSame([
                ['limit' => 'locations', 'used' => 1, 'max' => 1],
                ['limit' => 'people', 'used' => 3, 'max' => 2],
                ['limit' => 'items', 'used' => 0, 'max' => 300],
                ['limit' => 'sales_month', 'used' => 0, 'max' => 500],
            ], Plan::summary($db));
        } finally {
            @unlink($file);
        }
    }

    public function test_the_words_name_the_limit_and_the_paid_plan_in_both_languages(): void
    {
        foreach (['en-US' => 'Talk to Radiance to move to the full plan.', 'tl-PH' => 'lumipat sa buong plan'] as $code => $needle) {
            foreach (array_keys(Plan::LIMITS) as $limit) {
                $this->assertStringContainsStringIgnoringCase($needle, Radiance\Lang::in($code, 'rpos_plan', 'rpos_plan_limit_' . $limit), $code . ' ' . $limit);
            }
        }
        $this->assertStringContainsString('up to 300 items', Radiance\Lang::in('en-US', 'rpos_plan', 'rpos_plan_limit_items'));
        $this->assertSame('This is not an official receipt.', Radiance\Lang::in('en-US', 'rpos_plan', 'rpos_plan_not_official'));
        $this->assertSame('Hindi ito opisyal na resibo.', Radiance\Lang::in('tl-PH', 'rpos_plan', 'rpos_plan_not_official'));
        $this->assertSame((new PlanLimit('items'))->text(), Plan::message('items'));
        // same keys, same order, in both languages, none of them empty
        $keys = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_plan_lang.php';

            return $lang;
        };
        $en = $keys('en-US');
        $tl = $keys('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl));
        foreach ([$en, $tl] as $lines) {
            foreach ($lines as $key => $text) {
                $this->assertNotSame('', $text, $key);
                $this->assertStringStartsWith('rpos_plan_', $key);
            }
        }
        // the sync's own refusal, in both languages
        foreach (['en-US', 'tl-PH'] as $code) {
            $this->assertNotSame('rpos_sync_error_plan_free', Radiance\Lang::in($code, 'rpos_sync', 'rpos_sync_error_plan_free'), $code);
        }
    }

    public function test_a_new_employee_and_a_new_branch_are_refused_at_the_limit_and_nothing_is_written(): void
    {
        require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';
        require_once __DIR__ . '/../modules/config/lib/Store.php';
        [$db, $file] = self::shop();
        try {
            Plan::given(true);
            $people = static fn (): int => (int) $db->value('SELECT COUNT(*) FROM {employees}');
            $before = $people();
            $person = ['first_name' => 'New', 'last_name' => 'Person', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '', 'gender' => null];
            try {
                (new Employee_store($db))->save(null, $person, ['username' => 'newbie', 'password' => 'x', 'language' => '', 'language_code' => ''], []);
                $this->fail('a third person refused');
            } catch (PlanLimit $e) {
                $this->assertSame('people', $e->limit);
            }
            $this->assertSame($before, $people(), 'nothing written');

            try {
                RposConfig\Store::save_locations($db, [['id' => 1, 'name' => 'stock', 'field' => 'stock_location_1'], ['id' => null, 'name' => 'Second', 'field' => 'stock_location_new_0']]);
                $this->fail('a second branch refused');
            } catch (PlanLimit $e) {
                $this->assertSame('locations', $e->limit);
            }
            $this->assertSame(1, Plan::used($db, 'locations'), 'no branch made');
        } finally {
            @unlink($file);
        }
    }
}

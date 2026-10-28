<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * Recurring expenses as due reminders (#167; owner's dialog 2026-10-29: "Due reminders to confirm"): the days of the
 * month a recurring expense is due (a day the month lacks is its last day), what is due and not dealt with, each due
 * day recorded or skipped once, the form's checks, and nothing ever written as an expense by itself.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/expenses/lib/Expense_schedules.php';

final class ExpenseSchedulesTest extends TestCase
{
    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'expenses', 'expenses_categories', 'rpos_office'] as $file) {
            Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        \Radiance\AppConfig::set_all([]);
        [$this->db, $this->file] = rpos_catalogue_test_shop('schedules');
        rpos_test_live_tables($this->db);
        $this->db->insert('expense_categories', ['category_name' => 'Rent', 'category_description' => '', 'deleted' => 0]);
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    public function test_due_days_take_the_last_day_for_a_day_the_month_lacks(): void
    {
        $this->assertSame(['2026-09-15', '2026-09-30', '2026-10-15', '2026-10-31'], Expense_schedules::due_days('15,last', '2026-09-01', '2026-10-31'));
        $this->assertSame(['2026-09-30', '2026-10-31'], Expense_schedules::due_days('31', '2026-09-01', '2026-10-31'));
        $this->assertSame(['2026-10-01'], Expense_schedules::due_days('1', '2026-10-01', '2026-10-01'));
        $this->assertSame([], Expense_schedules::due_days('5', '2026-10-06', '2026-10-31'));
    }

    public function test_the_form_is_checked(): void
    {
        $ctx = ['category' => fn (int $id): ?array => $id === 1 ? ['expense_category_id' => 1] : null, 'payment_options' => ['Cash' => 'Cash', 'GCash' => 'GCash'], 'today' => '2026-10-29'];
        $ok = Expense_schedules::parse(['expense_category_id' => '1', 'description' => ' Rent, Lacson ', 'amount' => '35,000.00', 'payment_type' => 'GCash', 'day' => ['last', '15'], 'starts' => ''], $ctx);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['expense_category_id' => 1, 'description' => 'Rent, Lacson', 'amount' => 3500000, 'payment_type' => 'GCash', 'days' => '15,last', 'starts' => '2026-10-29'], $ok['schedule']);
        $bad = Expense_schedules::parse(['expense_category_id' => '9', 'description' => '', 'amount' => 'abc', 'payment_type' => 'Bitcoin', 'day' => ['32', 'x'], 'starts' => '10/29/2026'], $ctx);
        $this->assertSame(['expense_category_id', 'description', 'amount', 'payment_type', 'day', 'starts'], array_keys($bad['errors']));
        $this->assertSame(0, Expense_schedules::parse(['expense_category_id' => '1', 'description' => 'Power', 'amount' => '', 'payment_type' => 'Cash', 'day' => ['10']], $ctx)['schedule']['amount'], 'blank: typed each time');
    }

    public function test_due_until_recorded_or_skipped_once_and_never_an_expense_by_itself(): void
    {
        $s = new Expense_schedules($this->db);
        $this->assertTrue($s->ready());
        $rent = $s->save(null, ['expense_category_id' => 1, 'description' => 'Rent, Lacson', 'amount' => 3500000, 'payment_type' => 'GCash', 'days' => '1', 'starts' => '2026-09-01'], 1, '2026-09-01 08:00:00');
        $pay = $s->save(null, ['expense_category_id' => 1, 'description' => 'Salaries', 'amount' => 0, 'payment_type' => 'Cash', 'days' => '15,last', 'starts' => '2026-10-01'], 1, '2026-10-01 08:00:00');
        $due = array_map(static fn (array $d): array => [(int) $d['schedule']['schedule_id'], $d['due_date']], $s->due('2026-10-20'));
        $this->assertSame([[$rent, '2026-09-01'], [$rent, '2026-10-01'], [$pay, '2026-10-15']], $due, 'oldest first, from each one\'s first day');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {expenses}'), 'nothing recorded by itself');

        $this->assertTrue($s->is_due($rent, '2026-10-01', '2026-10-20'));
        $this->assertTrue($s->mark($rent, '2026-10-01', 77, 1, '2026-10-01 09:00:00'));
        $this->assertFalse($s->mark($rent, '2026-10-01', 78, 1, '2026-10-01 09:01:00'), 'once');
        $this->assertTrue($s->mark($rent, '2026-09-01', null, 1, '2026-10-20 09:00:00'), 'skipped');
        $this->assertSame([[$pay, '2026-10-15']], array_map(static fn (array $d): array => [(int) $d['schedule']['schedule_id'], $d['due_date']], $s->due('2026-10-20')));
        $this->assertFalse($s->is_due($rent, '2026-10-01', '2026-10-20'));
        $this->assertFalse($s->is_due($pay, '2026-10-16', '2026-10-20'), 'not one of its days');

        $this->assertTrue($s->stop($pay, 1));
        $this->assertFalse($s->stop($pay, 1));
        $this->assertSame([], $s->due('2026-10-20'), 'a stopped one reminds no more');
        $this->assertSame('Rent, Lacson · October 2026', Expense_schedules::expense_description($s->get($rent), '2026-10-01'));
        $this->assertSame('Salaries · Oct 15, 2026', Expense_schedules::expense_description($s->get($pay), '2026-10-15'));
    }
}

<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\SqliteStore;

require_once __DIR__ . '/SqliteStoreTest.php';
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/sales/Sales_list.php';
require_once __DIR__ . '/../modules/items/Items_list.php';
require_once __DIR__ . '/../modules/items/Item_store.php';
require_once __DIR__ . '/../modules/home/lib/Home_dashboard.php';
require_once __DIR__ . '/../modules/home/lib/Home_remittance.php';
require_once __DIR__ . '/../modules/orders/lib/Order_suggest.php';

/**
 * The plans the hot screens rely on (migrations/0011 and the queries written for it; the DBA report of 2026-10-25): each
 * query is run as the code sends it, through a Db that keeps what it ran, and SQLite is asked how it reads it. A shop
 * has no sqlite_stat1, so SQLite plans from the schema alone: an empty file plans as the biggest shop does. What must
 * hold: the index that answers the screen is used, and the low-cardinality index that made it read everything is not.
 */
final class QueryPlanTest extends TestCase
{
    private string $file;
    private Db $db;
    private QueryPlanRecorder $rec;

    protected function setUp(): void
    {
        $this->file = SqliteGoldenReplay::fresh_file();
        $this->db = SqliteGoldenReplay::connect($this->file, 'plans');
        // migrations/0011 on the test file (its tables carry the tests' prefix)
        $tables = array_merge(array_keys(require dirname(__DIR__) . '/core/schema_map.php'), ['rpos_migrations']);
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0011_indexes.sql');
        $this->db->pdo()->exec((string) preg_replace_callback('/ON "([a-z0-9_]+)"/', fn ($m) => in_array($m[1], $tables, true) ? 'ON "' . DB_PREFIX . $m[1] . '"' : $m[0], $sql));
        $this->rec = new QueryPlanRecorder($this->db);
    }

    protected function tearDown(): void
    {
        SqliteGoldenReplay::remove($this->file);
    }

    /** The plan of each statement the recorder saw since the last call, one text per statement */
    private function plans(): array
    {
        $out = [];
        foreach ($this->rec->take() as [$sql]) {
            $out[] = implode("\n", array_column($this->db->pdo()->query('EXPLAIN QUERY PLAN ' . Db::sql($sql))->fetchAll(PDO::FETCH_ASSOC), 'detail'));
        }

        return $out;
    }

    private function plan_of(string $sql): string
    {
        return implode("\n", array_column($this->db->pdo()->query('EXPLAIN QUERY PLAN ' . Db::sql($sql))->fetchAll(PDO::FETCH_ASSOC), 'detail'));
    }

    public function test_the_register_finds_an_item_by_its_indexes_not_by_the_deleted_flag(): void
    {
        $store = new SqliteStore($this->rec);
        $store->find_item('4800016123456', false);
        $store->find_item('2468', false);
        $store->find_item('2468', true);
        $store->receivable_item_id('4800016123456', false);
        foreach ($this->plans() as $plan) {
            $this->assertStringNotContainsString('items__deleted', $plan);
            $this->assertStringNotContainsString('SCAN', preg_replace('/SCAN CONSTANT ROW/', '', $plan), $plan);
        }
    }

    public function test_the_customer_total_is_one_indexed_sum(): void
    {
        (new SqliteStore($this->rec))->customer_paid(101);
        [$plan] = $this->plans();
        $this->assertStringContainsString('sales__customer_id', $plan);
        $this->assertStringContainsString('sales_payments__payment_sale', $plan);
    }

    public function test_the_items_list_date_filter_and_the_stock_card_use_the_item_date_index(): void
    {
        $filters = Items_list::filters(['start_date' => '2026-10-25', 'end_date' => '2026-10-25'], [1], 1, '2026-10-25');
        $query = new Table_query(Items_list::spec($filters, []));
        $state = $query->state([], 25);
        $this->assertStringContainsString('inventory__trans_items_trans_date (trans_items=? AND trans_date>? AND trans_date<?)', $this->plan_of($query->count_sql($state)[0]));
        $this->assertStringContainsString('inventory__trans_items_trans_date (trans_items=? AND trans_date>? AND trans_date<?)', $this->plan_of($query->rows_sql($state)[0]));
        // the stock card, a page at a time (Item_store::moves, moves_count: Items::count_details, #119)
        $this->rec->take();
        (new Item_store($this->rec, 1))->moves(2468, 1, 25, 50);
        (new Item_store($this->rec, 1))->moves_count(2468, 1);
        [$card, $count] = $this->plans();
        $this->assertStringContainsString('inventory__trans_items_trans_date', $card);
        $this->assertStringContainsString('inventory__trans_items', $count);
        $this->assertStringNotContainsString('TEMP B-TREE', $card, 'newest first straight from the index');
    }

    public function test_a_cashiers_day_reads_only_that_day(): void
    {
        $remittance = new Home_remittance($this->rec);
        $remittance->branches(9, '2026-10-25', '2026-10-25');
        $remittance->sales(9, '2026-10-25', '2026-10-25');
        foreach ($this->plans() as $plan) {
            $this->assertStringContainsString('sales__employee_id_sale_time (employee_id=? AND sale_time>? AND sale_time<?)', $plan);
        }
    }

    public function test_the_notice_badge_counts_from_the_index(): void
    {
        $this->db->insert('rpos_notice_seen', ['person_id' => 1, 'notice_id' => 0]);
        \Radiance\Badges::notices($this->rec, 1);
        \Radiance\Badges::seen_notices($this->rec, 1);
        $plans = $this->plans();
        $this->assertStringContainsString('COVERING INDEX notice_persons__person_id_notice_id (person_id=? AND notice_id>?)', $plans[1]);
        $this->assertStringContainsString('notice_persons__person_id_notice_id', $plans[2]);
    }

    public function test_the_chat_badge_reads_only_the_unread_messages(): void
    {
        \Radiance\Badges::chat($this->rec, 1);
        [$plan] = $this->plans();
        $this->assertStringContainsString('rpos_chat_messages__thread (thread_id=? AND message_id>?)', $plan);
        $this->assertStringNotContainsString('SCAN m', $plan);
    }

    public function test_home_expiring_and_the_order_suggestions_read_their_window(): void
    {
        (new Home_dashboard($this->rec))->expiring('2026-10-25');
        foreach ($this->plans() as $plan) {
            $this->assertStringContainsString('receivings_items__expiration', $plan);
            $this->assertStringNotContainsString('items__deleted', $plan);
        }
        (new Order_suggest($this->rec))->sold(1, 30, new DateTimeImmutable('2026-10-25 12:00:00'));
        [$plan] = $this->plans();
        $this->assertStringContainsString('sales__sale_time', $plan);
        $this->assertStringNotContainsString('sales_items__item_location', $plan);
    }

    public function test_the_suspended_sales_come_from_the_partial_index(): void
    {
        $sales = (string) file_get_contents(dirname(__DIR__) . '/modules/sales/Sales.php');
        $this->assertMatchesRegularExpression('/WHERE s\.sale_status = " \. SaveRows::SUSPENDED;/', $sales, 'the status written in the SQL, so the partial index applies');
        $this->assertStringContainsString('sales__suspended', $this->plan_of('SELECT s.sale_id FROM {sales} s WHERE s.sale_status = 1 ORDER BY s.sale_id'));
    }

    public function test_the_daily_sales_count_reads_no_payment_or_tax_rows_without_a_payment_filter(): void
    {
        foreach ([[], ['filters' => ['only_invoices']], ['search' => 'santos'], ['filters' => ['only_cash']]] as $get) {
            $get += ['start_date' => '2026-10-01', 'end_date' => '2026-10-25'];
            $filters = Sales_list::filters($get, '2026-10-25', false, fn () => false, fn () => null);
            $query = new Table_query(Sales_list::spec($filters, 2));
            $plan = $this->plan_of($query->count_sql($query->state($get, 25))[0]);
            if (isset($get['filters']) && $get['filters'] === ['only_cash']) {
                $this->assertStringContainsString('sales_payments', $plan, 'a payment filter reads the payments');
            } else {
                $this->assertStringNotContainsString('sales_payments', $plan, json_encode($get));
                $this->assertStringNotContainsString('sales_items_taxes', $plan, json_encode($get));
            }
        }
    }
}

/** A Db that keeps the SQL it is asked to run (then runs it) */
final class QueryPlanRecorder
{
    /** @var list<array{0: string, 1: array}> */
    private array $log = [];

    public function __construct(private Db $db)
    {
    }

    public function __call(string $method, array $args): mixed
    {
        if (in_array($method, ['select', 'row', 'value', 'exec'], true)) {
            $this->log[] = [(string) $args[0], $args[1] ?? []];
        }

        return $this->db->$method(...$args);
    }

    /** @return list<array{0: string, 1: array}> */
    public function take(): array
    {
        [$log, $this->log] = [$this->log, []];

        return $log;
    }
}

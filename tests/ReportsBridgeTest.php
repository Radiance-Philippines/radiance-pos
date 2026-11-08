<?php
use PHPUnit\Framework\TestCase;
use Radiance\Reports;

/**
 * core/Reports.php, the bridge to the Rust report engine: runs the real binary on a tiny shop file made from
 * migrations/0001_schema.sql. Skips when the engine is not built (RPOS_REPORT_BIN, bin/rpos-report or
 * reports/target/{release,debug}/rpos-report) or pdo_sqlite is missing. The figures against the reference are proven
 * by tests/reports-golden (real shops, outside git).
 */
final class ReportsBridgeTest extends TestCase
{
    private static ?string $dir = null;
    private static string $db = '';

    private static function engine(): ?string
    {
        $root = dirname(__DIR__);
        foreach (array_filter([getenv('RPOS_REPORT_BIN') ?: null, $root . '/bin/rpos-report',
            $root . '/reports/target/release/rpos-report', $root . '/reports/target/debug/rpos-report']) as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }

        return null;
    }

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite') || self::engine() === null) {
            return;
        }
        self::$dir = sys_get_temp_dir() . '/rpos-bridge-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700);
        self::$db = self::$dir . '/pos.sqlite';
        $pdo = new PDO('sqlite:' . self::$db);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/0001_schema.sql'));
        foreach (['currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'tax_included' => '0',
            'currency_symbol' => '₱', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'date_or_time_format' => '',
            'multi_pack_enabled' => '0'] as $k => $v) {
            $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)')->execute([$k, $v]);
        }
        $person = $pdo->prepare("INSERT INTO people (person_id, first_name, last_name, phone_number, email, address_1, address_2, city, state, zip, country, comments)
            VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '')");
        $person->execute([1, 'Ana', 'Cashier']);
        $person->execute([2, 'Ben', 'Buyer']);
        $pdo->exec("INSERT INTO employees (username, password, person_id) VALUES ('ana', '-', 1)");
        $pdo->exec("INSERT INTO customers (person_id, employee_id) VALUES (2, 1)");
        $pdo->exec("INSERT INTO stock_locations (location_id, location_name, deleted) VALUES (1, 'stock', 0)");
        $pdo->exec("INSERT INTO items (item_id, name, category, description, cost_price, unit_price, allow_alt_description, is_serialized)
            VALUES (1, 'Paracetamol', 'MED', '', 8000, 11200, 0, 0), (2, 'Vitamin C', 'SUPP', '', 500, 750, 0, 0)");
        $pdo->exec("INSERT INTO item_quantities (item_id, location_id, quantity) VALUES (1, 1, 5000), (2, 1, -2000)");
        // sale 1: 2 x 112.00 with the VAT inside (24.00); sale 2: 3 x 7.50 less 10% (2.25), customer Ben
        $pdo->exec("INSERT INTO sales (sale_id, sale_time, customer_id, employee_id, comment, sale_status, sale_type)
            VALUES (1, '2025-03-01 10:00:00', NULL, 1, '', 0, 0), (2, '2025-03-01 15:30:00', 2, 1, 'promo', 0, 0)");
        $pdo->exec("INSERT INTO sales_items (sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type, item_location)
            VALUES (1, 1, 1, 2000, 8000, 11200, 0, 0, 1), (2, 2, 1, 3000, 500, 750, 1000, 0, 1)");
        $pdo->exec("INSERT INTO sales_items_taxes (sale_id, item_id, line, name, percent, tax_type, item_tax_amount)
            VALUES (1, 1, 1, 'VAT', 120000, 0, 240000), (2, 2, 1, 'VAT', 120000, 0, 21696)");
        $pdo->exec("INSERT INTO sales_payments (sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, payment_time)
            VALUES (1, 'Cash', 22400, 0, 0, '2025-03-01 10:00:00'), (2, 'GCash', 2025, 0, 0, '2025-03-01 15:30:00')");
        $pdo = null;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dir !== null) {
            foreach (glob(self::$dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir(self::$dir);
        }
    }

    private function engine_or_skip(): string
    {
        $bin = self::engine();
        if ($bin === null || self::$dir === null) {
            $this->markTestSkipped('rpos-report is not built (cargo build in reports/) or pdo_sqlite is missing');
        }

        return $bin;
    }

    public function test_summary_sales_figures_are_scaled_integers(): void
    {
        $bin = $this->engine_or_skip();
        $r = Reports::run('summary_sales', ['start_date' => '2025-03-01', 'end_date' => '2025-03-01', 'sale_type' => 'complete', 'location_id' => 'all'], self::$db, $bin);
        $this->assertSame('summary_sales', $r['report']);
        $this->assertCount(1, $r['rows']);
        $row = $r['rows'][0];
        $this->assertSame('2025-03-01', $row['sale_date']);
        $this->assertSame(2, $row['sales']);
        $this->assertSame(5, $row['quantity']);
        // sale prices 224.00 + (22.50 - 2.25) = 244.25; VAT inside 24.00 + 2.17 = 26.17 (each line rounded first)
        // owner, 2026-11-08 (Q15 / C-042): the total is what was paid, the subtotal the total less the VAT inside
        $this->assertSame(21808, $row['subtotal']);
        $this->assertSame(2617, $row['tax']);
        $this->assertSame(24425, $row['total']);
        $this->assertSame(17500, $row['cost']);
        $this->assertSame(6925, $row['profit']);
        // profit never deducts the tax (4fa2c5f); the "After tax" figure under it (17ace1a) is profit - tax
        $this->assertSame(['subtotal' => 21808, 'tax' => 2617, 'total' => 24425, 'cost' => 17500, 'profit' => 6925,
            'profit_after_tax' => 4308], $r['summary']);
        $columns = array_column($r['columns'], null, 'key');
        $this->assertSame(['key' => 'subtotal', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'], $columns['subtotal']);
        $this->assertIsFloat($r['timing_ms'] + 0.0);
    }

    public function test_specific_customer_lists_the_sale_and_its_lines(): void
    {
        $bin = $this->engine_or_skip();
        $r = Reports::run('specific_customer', ['start_date' => '2025-03-01', 'end_date' => '2025-03-31', 'customer_id' => 2,
            'sale_type' => 'complete', 'payment_type' => 'all'], self::$db, $bin);
        $this->assertCount(1, $r['rows']);
        $this->assertSame(2, $r['rows'][0]['id']);
        $this->assertSame('POS', $r['rows'][0]['type_code']);
        $this->assertSame('GCash 20.25', $r['rows'][0]['payment_type']);
        $line = $r['details']['2'][0];
        $this->assertSame('Vitamin C', $line['name']);
        $this->assertSame(1000, $line['discount']); // 10.00 (%), discount_type 0
        $this->assertSame(0, $line['discount_type']);
        // the payment list is filtered with LIKE '%Cash%': a GCash payment is also "cash"
        $cash = Reports::run('specific_customer', ['start_date' => '2025-03-01', 'end_date' => '2025-03-31', 'customer_id' => 2,
            'sale_type' => 'complete', 'payment_type' => 'cash'], self::$db, $bin);
        $this->assertSame([2], array_column($cash['rows'], 'id'));
        // a payment type filter that matches nothing
        $none = Reports::run('specific_customer', ['start_date' => '2025-03-01', 'end_date' => '2025-03-31', 'customer_id' => 2,
            'sale_type' => 'complete', 'payment_type' => 'debit'], self::$db, $bin);
        $this->assertSame([], $none['rows']);
        $this->assertSame(0, $none['summary']['total']); // an empty summary shows as 0.00
    }

    public function test_inventory_low_and_labels_from_the_shop_language(): void
    {
        $bin = $this->engine_or_skip();
        $r = Reports::run('inventory_low', [], self::$db, $bin);
        // at or below the reorder level (0): only the item with -2 in stock
        $this->assertSame(['Vitamin C'], array_column($r['rows'], 'item_name'));
        $this->assertSame(-2, $r['rows'][0]['quantity']);
        $labels = Reports::labels();
        $this->assertSame('POS', $labels['reports_code_pos']);
        $this->assertSame('Gift Card', $labels['sales_giftcard']);
    }

    public function test_engine_errors_become_runtime_exceptions(): void
    {
        $bin = $this->engine_or_skip();
        try {
            Reports::run('summary_sales', ['start_date' => '01/03/2025', 'end_date' => '2025-03-01'], self::$db, $bin);
            $this->fail('a bad date must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('dates must be YYYY-MM-DD', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no shop database');
        Reports::run('summary_sales', [], self::$dir . '/missing.sqlite', $bin);
    }

    public function test_unknown_report_and_missing_engine_are_refused(): void
    {
        try {
            Reports::run('summary_sales; rm -rf /', [], '/nonexistent', '/nonexistent');
            $this->fail('not a report name');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not a report name', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not installed');
        Reports::run('summary_sales', [], '/nonexistent', '/nonexistent/bin/rpos-report');
    }

    public function test_the_command_quotes_every_value(): void
    {
        $cmd = Reports::command('summary_sales', "/tmp/a shop's/pos.sqlite", '{"note":"it\'s; $(x)"}', '/app/bin/rpos-report', 30);
        $this->assertStringContainsString(escapeshellarg("/tmp/a shop's/pos.sqlite"), $cmd);
        $this->assertStringContainsString(escapeshellarg('{"note":"it\'s; $(x)"}'), $cmd);
        $this->assertStringContainsString('--timeout 30', $cmd);
        $this->assertStringContainsString('--threads 2', $cmd);
        $this->assertStringNotContainsString('--no-rollup', $cmd);
        $live = Reports::command('summary_sales', '/tmp/pos.sqlite', '{}', '/app/bin/rpos-report', 30, 1, false);
        $this->assertStringContainsString('--threads 1 --no-rollup', $live);
        $this->assertTrue(Reports::exec_enabled());
        $this->assertStringEndsWith('/bin/rpos-report', Reports::binary());
    }
}

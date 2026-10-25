<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * tools/seed-bir-demo.php (#111): who it may run on (the demo shop or a local copy, --yes, once unless --again, a
 * migrated file), and a seeded copy of the catalogue test shop (12% VAT inside the prices, as a new shop): the BIR setup
 * checks all pass, every sample sale is paid in full, the machine's E-1 adds up day after day and agrees with the Z it
 * closed and with the machine's counters, and the books, the 2550Q and the 2307 have their figures.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../tools/seed-bir-demo.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/ReportsPageTest.php: whichever loads first sets it
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class SeedBirDemoTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rpos-seed-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/home/tenants/demo', 0700, true);
        mkdir($this->tmp . '/home/tenants/pgt', 0700, true);
        mkdir($this->tmp . '/repo/dev/tenants/copy', 0700, true);
        foreach (['home/tenants/demo', 'home/tenants/pgt', 'repo/dev/tenants/copy'] as $dir) {
            touch($this->tmp . '/' . $dir . '/pos.sqlite');
        }
    }

    protected function tearDown(): void
    {
        foreach (['home/tenants/demo', 'home/tenants/pgt', 'repo/dev/tenants/copy'] as $dir) {
            @unlink($this->tmp . '/' . $dir . '/pos.sqlite');
        }
        foreach (['home/tenants/demo', 'home/tenants/pgt', 'home/tenants', 'home', 'repo/dev/tenants/copy', 'repo/dev/tenants', 'repo/dev', 'repo', ''] as $dir) {
            @rmdir(rtrim($this->tmp . '/' . $dir, '/'));
        }
    }

    private function target(array $o): array
    {
        return rpos_seed_target($o, $this->tmp . '/home', $this->tmp . '/repo');
    }

    public function test_it_runs_only_on_the_demo_shop_or_a_local_copy_and_only_with_yes(): void
    {
        $this->assertSame(['file' => $this->tmp . '/home/tenants/demo/pos.sqlite', 'slug' => 'demo'], $this->target(['shop' => 'demo', 'yes' => true]));
        $this->assertSame(['file' => realpath($this->tmp . '/repo/dev/tenants/copy/pos.sqlite'), 'slug' => 'copy'], $this->target(['file' => $this->tmp . '/repo/dev/tenants/copy/pos.sqlite', 'yes' => true]));
        foreach ([
            'another shop' => ['shop' => 'pgt', 'yes' => true],
            'no --yes' => ['shop' => 'demo'],
            'neither' => ['yes' => true],
            'both' => ['shop' => 'demo', 'file' => $this->tmp . '/repo/dev/tenants/copy/pos.sqlite', 'yes' => true],
            'a live shop as a file' => ['file' => $this->tmp . '/home/tenants/pgt/pos.sqlite', 'yes' => true],
            'the dev folder itself' => ['file' => $this->tmp . '/repo/dev/tenants/pos.sqlite', 'yes' => true],
            'a file that is not there' => ['file' => $this->tmp . '/repo/dev/tenants/copy/other.sqlite', 'yes' => true],
        ] as $what => $o) {
            try {
                $this->target($o);
                $this->fail('not refused: ' . $what);
            } catch (Rpos_seed_refusal $e) {
                $this->addToAssertionCount(1);
            }
        }
        // a demo shop not there yet
        @unlink($this->tmp . '/home/tenants/demo/pos.sqlite');
        $this->expectException(Rpos_seed_refusal::class);
        $this->target(['shop' => 'demo', 'yes' => true]);
    }

    public function test_the_options_as_typed(): void
    {
        $this->assertSame(['shop' => 'demo', 'yes' => true, 'days' => '7', 'again' => true], rpos_seed_options(['seed', '--shop', 'demo', '--yes', '--days', '7', '--again']));
    }

    public function test_a_seeded_copy_has_a_complete_setup_and_an_e1_that_adds_up(): void
    {
        [$db, $file] = rpos_catalogue_test_shop('seed_bir');
        try {
            rpos_test_live_tables($db);
            // not migrated yet: refused, nothing written
            try {
                rpos_seed_ready($db, false);
                $this->fail('a file without the machines migration is seeded');
            } catch (Rpos_seed_refusal $e) {
                $this->assertStringContainsString('0010_machines', $e->getMessage());
            }
            foreach (RPOS_SEED_MIGRATIONS as $version => $name) {
                $db->insert('rpos_migrations', ['version' => $version, 'name' => $name, 'applied_at' => '2026-10-25 00:00:00']);
            }
            rpos_seed_ready($db, false);

            $made = rpos_seed_bir($db, ['days' => 14, 'end' => '2026-10-24', 'now' => '2026-10-25 08:00:00']);
            $this->assertSame([14, 14, 28, 2, 2, 4, '2026-10-11', '2026-10-24'], [$made['days'], $made['z_readings'], $made['cash_counts'], $made['returns'], $made['voids'], $made['receivings'], $made['first'], $made['end']]);
            $this->assertGreaterThan(80, $made['sales']);
            // the cash counts as the Cash count page makes them (#110): two shifts a day, each opened and its closing verified
            $this->assertSame([28, 28], [(int) $db->value('SELECT COUNT(*) FROM {rpos_cash_shifts}'), (int) $db->value("SELECT COUNT(*) FROM {rpos_cash_shifts} WHERE closed_at <> ''")]);
            // the voids as Daily Sales voids them (#97): each with its reason, before the day's Z
            $this->assertSame(['customer_cancelled', 'wrong_item'], array_column($db->select('SELECT reason_code FROM {rpos_voids} ORDER BY reason_code'), 'reason_code'));
            // once: a second run is refused unless --again
            try {
                rpos_seed_ready($db, false);
                $this->fail('seeded twice');
            } catch (Rpos_seed_refusal $e) {
                $this->assertStringContainsString('--again', $e->getMessage());
            }
            rpos_seed_ready($db, true);
            $this->assertStringContainsString('14 days 2026-10-11 to 2026-10-24', (string) $db->value("SELECT `value` FROM {app_config} WHERE `key` = 'rpos_bir_sample'"));

            // the BIR setup is complete: every setup check passes, and every value says SAMPLE
            $config = rpos_seed_config($db);
            $badge = \RposConfig\Checks::bir_badge($config, \RposConfig\Store::vat_facts($db, $config), \RposConfig\Store::machines($db), '2026-10-25');
            $this->assertSame([], array_column($badge['problems'], 'id'));
            $this->assertSame(['Radiance Demo Pharmacy (SAMPLE)', '000-000-000-00000', 'vat', 'receipt_bir', '1'], [$config['bir_registered_name'], $config['business_tin'], $config['bir_vat_status'], $config['receipt_template'], $config['sc_pwd_vat_exempt']]);
            $machine = (new Bir_machines($db))->get((int) $made['machine']);
            $this->assertSame(['SAMPLE Counter 1', 'SAMPLE-MIN-0000000001', 14], [$machine['name'], $machine['min'], $machine['z_count']]);

            // every sale is paid in full (what the customer owed = what was paid, Withholding Tax included)
            $engine = new Bir_sales($db, $config);
            $sales = $engine->by_ids(array_map('intval', array_column($db->select('SELECT sale_id FROM {sales} WHERE sale_status = 0'), 'sale_id')));
            $paid = array_map('intval', array_column($db->select("SELECT sale_id, SUM(payment_amount - cash_refund) AS paid FROM {sales_payments} WHERE payment_type <> 'Cash Adjustment' GROUP BY sale_id"), 'paid', 'sale_id'));
            foreach ($sales as $id => $sale) {
                $this->assertSame($sale['amount'], $paid[$id] ?? 0, 'POS ' . $id . ' paid in full');
            }
            $this->assertSame(2, (int) $db->value("SELECT COUNT(*) FROM {sales_payments} WHERE payment_type = 'Withholding Tax' AND payment_amount > 0"));
            $this->assertSame(['NAAC' => 1, 'PWD' => 2, 'SC' => 4, 'SP' => 1], array_map('intval', array_column($db->select('SELECT code, COUNT(*) AS n FROM {rpos_discount_buyers} GROUP BY code ORDER BY code'), 'n', 'code')));

            // the machine's E-1, day after day
            $page = new Bir_page('sales_summary', $db, $config, ['now' => '2026-10-25 08:00:00', 'user' => 'super', 'locations' => [1 => 'stock'], 'machines' => (new Bir_machines($db))->all(true)]);
            $rows = (fn (array $in): array => $this->summary_rows($in))->call($page, $page->inputs(['machine' => (string) $made['machine'], 'from' => '2026-10-11', 'to' => '2026-10-24']));
            $this->assertCount(14, $rows);
            $prev = null;
            foreach ($rows as $n => $r) {
                $day = $r['day'];
                $this->assertSame($r['sc_disc'] + $r['pwd_disc'] + $r['naac_disc'] + $r['sp_disc'] + $r['other_disc'] + $r['returns'] + $r['voids'], $r['deductions'], $day . ' [16]');
                $this->assertSame($r['sc_vat'] + $r['pwd_vat'] + $r['other_vat'] + $r['return_vat'] + $r['others_vat'], $r['vat_adjustment'], $day . ' [22] = 17+18+19+20+21');
                $this->assertSame($r['vat'] - $r['vat_adjustment'], $r['vat_payable'], $day . ' [23] = 8-22');
                $this->assertSame($r['gross'] - $r['deductions'] - $r['vat'], $r['net'], $day . ' [24] = 6-16-8');
                $this->assertSame(0, $r['residual'], $day . ' net = VATable + exempt + zero-rated');
                $this->assertSame($r['gross'], $r['acc_end'] - $r['acc_beg'], $day . ' the grand total grew by the day\'s gross');
                $this->assertSame($n + 1, $r['z'], $day . ' one Z a day');
                if ($prev !== null) {
                    $this->assertSame($prev['acc_end'], $r['acc_beg'], $day . ' carries the grand total on');
                    $this->assertSame((int) $prev['end_si'] + 1, (int) $r['beg_si'], $day . ' the invoices run on');
                }
                $prev = $r;
            }
            $this->assertSame($machine['grand_total'], end($rows)['acc_end']);
            $this->assertSame($machine['grand_total'], array_sum(array_column($rows, 'gross')));
            $this->assertSame($machine['last_invoice'], (int) end($rows)['end_si']);
            $this->assertGreaterThan(0, array_sum(array_column($rows, 'exempt')), 'VAT-exempt sales');
            $this->assertGreaterThan(0, array_sum(array_column($rows, 'voids')), 'voids');
            $this->assertGreaterThan(0, array_sum(array_column($rows, 'returns')), 'returns');
            foreach (['sc_disc', 'pwd_disc', 'naac_disc', 'sp_disc', 'other_disc', 'sc_vat', 'pwd_vat'] as $key) {
                $this->assertGreaterThan(0, array_sum(array_column($rows, $key)), $key);
            }
            // each day's stored Z says what that day's E-1 row says
            $amount = static fn (int $c): string => Bir_format::amount($c);
            foreach ((new Bir_machines($db))->zs((int) $made['machine']) as $z) {
                $stored = (new Bir_machines($db))->z((int) $z['z_id']);
                $row = $rows[(int) $z['z_counter'] - 1];
                $this->assertContains(['Present Accumulated Sales:', $amount($row['acc_end'])], $stored['figures']['lines'], 'Z ' . $z['z_counter']);
                $this->assertContains(['Sales for the Day:', $amount($row['gross'])], $stored['figures']['lines'], 'Z ' . $z['z_counter']);
            }
            // the whole shop, worked out from the sales, has the same gross (every sample sale was rung on the machine)
            $whole = $engine->days('2026-10-11', '2026-10-24');
            $this->assertSame(array_sum(array_column($rows, 'gross')), array_sum(array_column($whole, 'gross')));

            // the forms that read the seeded books and purchases have figures
            Lang::load('rpos_bir');
            $context = ['now' => '2026-10-25 08:00:00', 'user' => 'super', 'receivings' => true, 'locations' => [1 => 'stock'], 'machines' => (new Bir_machines($db))->all(true)];
            foreach (['sc' => 4, 'pwd' => 2] as $book => $count) {
                $books = new Bir_page('sales_book', $db, $config, $context);
                [, $csv] = $books->csv($books->inputs(['book' => $book, 'from' => '2026-10-11', 'to' => '2026-10-24']));
                $this->assertGreaterThanOrEqual($count - 1, substr_count($csv, 'SAMPLE'), $book . ' book');
                // its SI / OR number [4] is the invoice number the machine issued (#86), never "POS n"
                $this->assertDoesNotMatchRegularExpression('/POS \d/', $csv, $book . ' book numbers');
                $this->assertMatchesRegularExpression('/,"?\d{9}"?,/', $csv, $book . ' book numbers');
            }
            $vat = new Bir_page('vat_return', $db, $config, $context);
            [, $csv] = $vat->csv($vat->inputs(['quarter' => '2026-10']));
            $lines = [];
            foreach (explode("\r\n", $csv) as $line) {
                $cells = str_getcsv($line, ',', '"', '');
                $lines[$cells[0]] = $cells;
            }
            $this->assertGreaterThan(0, (float) $lines['31'][2], '31A VATable sales');
            $this->assertGreaterThan(0, (float) $lines['33'][2], '33A exempt sales');
            $this->assertGreaterThan(0, (float) $lines['44'][3], '44B input VAT from the VAT-registered supplier');
            $this->assertGreaterThan(0, (float) $lines['48'][2], '48A purchases from the non-VAT supplier');
            $this->assertGreaterThan(0, (float) $lines['61'][3], '61 a VAT payable, not an excess input tax');
            $certificates = (new Bir_purchases($db))->certificates(Bir_period::quarter('2026-10', 1), (string) $config['bir_twa_since']);
            $this->assertCount(2, $certificates);
            foreach ($certificates as $certificate) {
                $this->assertGreaterThan(0, $certificate['tax'], $certificate['name']);
            }
            // the stock never went below 0
            $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {item_quantities} q JOIN {items} i ON i.item_id = q.item_id WHERE i.item_number LIKE 'SAMPLE-BIR-%' AND q.quantity < 0"));
        } finally {
            rpos_catalogue_test_remove($file);
        }
    }
}

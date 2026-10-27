<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/shop-views.php (owner, 2026-10-25: "pa preview ng mga invoice / receipts per client", "check mo yung permission
 * ng depende sa mga user ng client ko"): every shop's email samples and people, for the admin, from the shop's own
 * rules; one PHP process per shop, read-only. Run here on a copy of the people test shop as a shop folder.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/SqliteStoreTest.php';
require_once __DIR__ . '/../modules/sales/Sales_receipt.php';
require_once __DIR__ . '/../modules/sales/lang.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/');
}

final class ShopViewsTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-views-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/tenants/shop1', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    public function test_every_shop_gets_its_samples_and_its_peoples_screens(): void
    {
        $tool = dirname(__DIR__) . '/tools/shop-views.php';
        $source = (string) file_get_contents($tool);
        // read-only, and a made-up customer in the emails
        $this->assertStringContainsString("'readonly' => true", $source);
        $this->assertStringContainsString("'name' => 'Juan Dela Cruz'", $source);
        // a shop that is not one, and an address that is not a shop's, are refused
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' --shop ../etc 2>&1', $out, $code);
        $this->assertSame(1, $code);
        // no shop file: nothing in the index, no error
        putenv('RPOS_HOME=' . $this->home);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' --all 2>&1', $out, $code);
        putenv('RPOS_HOME');
        $this->assertSame(0, $code, implode("\n", $out));
        $index = json_decode((string) file_get_contents($this->home . '/run/shop-views/index.json'), true);
        $this->assertSame([], $index['shops']);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->home . '/run/shop-views')), -4));
    }

    public function test_a_sale_shown_as_the_quote_or_work_order_the_shop_has_not_made_keeps_no_payments(): void
    {
        $file = SqliteGoldenReplay::fresh_file();
        $db = SqliteGoldenReplay::connect($file, 'views_sample');
        try {
            SqliteGoldenReplay::seed_basic($db);
            $store = new Radiance\Pos\SqliteStore($db);
            $register = new Radiance\Pos\Register($store, 1, new DateTimeImmutable('2026-10-25 10:00:00'));
            $page = $register->add('1');
            $register->add_payment('Cash', $page['total']->text());
            $store->transaction(fn () => $register->complete());
            Radiance\AppConfig::set_all(['dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'company' => 'Botika'] + $store->config());
            Radiance\Lang::use('en-US');
            foreach (['common', 'sales', 'rpos_sales', 'customers', 'employees', 'giftcards'] as $lang) {
                Radiance\Lang::load($lang);
            }
            $receipts = new Sales_receipt($db, $store, new Radiance\Pos\Register($store, 1, new DateTimeImmutable('2026-10-25 12:00:00')), 1);
            $sample = ['name' => 'Juan Dela Cruz', 'first' => 'Juan', 'email' => 'juan.delacruz@example.com'];
            $text = static fn (array $mail): string => (string) preg_replace('/\s+/', ' ', strip_tags($mail[2]));
            $receipt = $text($receipts->email(1, 'receipt', null, $sample));
            $this->assertStringContainsString('Cash', $receipt);
            foreach (['quote' => 'Quote', 'work_order' => 'Work Order'] as $kind => $title) {
                $mail = $receipts->email(1, $kind, null, $sample + ['as_document' => true]);
                $this->assertStringStartsWith($title . ' POS 1 from Botika', $mail[1], $kind);
                $this->assertStringNotContainsString('Cash', $text($mail), $kind . ': a quote or work order is paid by none');
                $this->assertStringNotContainsString('Change Due', $text($mail), $kind);
                $this->assertStringContainsString('Juan Dela Cruz', $text($mail), $kind . ': the made-up customer');
            }
        } finally {
            SqliteGoldenReplay::remove($file);
        }
    }
}

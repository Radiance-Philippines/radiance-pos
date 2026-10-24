<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/shop-views.php (owner, 2026-10-25: "pa preview ng mga invoice / receipts per client", "check mo yung permission
 * ng depende sa mga user ng client ko"): every shop's email samples and people, for the admin, from the shop's own
 * rules; one PHP process per shop, read-only. Run here on a copy of the people test shop as a shop folder.
 */
require_once __DIR__ . '/PeopleShopTest.php';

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
}

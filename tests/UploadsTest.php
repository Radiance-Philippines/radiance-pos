<?php
use PHPUnit\Framework\TestCase;
use Radiance\Uploads;

/*
 * The shop's uploads folder (owner, 2026-10-25, on phd's sample email: "the brand hex is not being followed???"):
 * every shop on the host keeps its logo in <public_html>/<slug>/uploads; a tool run from the command line finds it
 * there, so the email's brand colour comes from the shop's own logo.
 */
final class UploadsTest extends TestCase
{
    public function test_a_tool_finds_the_shops_web_uploads_folder(): void
    {
        $home = sys_get_temp_dir() . '/rpos-uploads-' . bin2hex(random_bytes(4));
        mkdir($home . '/domains/posv3.example.com/public_html/phd/uploads', 0777, true);
        mkdir($home . '/domains/posv3.example.com/public_html/kxp', 0777, true);
        try {
            $this->assertSame($home . '/domains/posv3.example.com/public_html/phd/uploads', Uploads::find($home, 'phd'));
            $this->assertNull(Uploads::find($home, 'kxp'), 'a shop folder without uploads');
            $this->assertNull(Uploads::find($home, 'nope'));
            $this->assertNull(Uploads::find($home, '../phd'), 'only a slug');
        } finally {
            rmdir($home . '/domains/posv3.example.com/public_html/phd/uploads');
            rmdir($home . '/domains/posv3.example.com/public_html/phd');
            rmdir($home . '/domains/posv3.example.com/public_html/kxp');
            rmdir($home . '/domains/posv3.example.com/public_html');
            rmdir($home . '/domains/posv3.example.com');
            rmdir($home . '/domains');
            rmdir($home);
        }
    }

    public function test_the_email_and_the_shop_views_read_the_logo_where_the_shop_keeps_it(): void
    {
        $root = dirname(__DIR__);
        foreach (['modules/sales/Sales_mail.php', 'tools/shop-views.php'] as $file) {
            $code = (string) file_get_contents($root . '/' . $file);
            $this->assertStringNotContainsString("RPOS_TENANT_DIR . '/uploads/'", $code, $file);
            $this->assertStringNotContainsString("\$dir . '/uploads/'", $code, $file);
            $this->assertStringContainsString('Uploads::dir()', $code, $file);
        }
        $this->assertStringContainsString('Radiance\\Uploads::find(', (string) file_get_contents($root . '/tools/shop-views.php'));
    }
}

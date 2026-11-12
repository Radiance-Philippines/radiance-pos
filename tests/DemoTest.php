<?php
use PHPUnit\Framework\TestCase;

/*
 * The demo shop (#169, core/Demo): on only for ENV=demo on the shop called demo; its shown sign-ins and their one
 * password from the shop's .env; the next reset at :07; the wording in both languages; the sign-in screen and the
 * guards read it.
 */
final class DemoTest extends TestCase
{
    public function test_the_sign_ins_and_the_next_reset(): void
    {
        $env = ['DEMO_SIGNIN' => 'admin:owner, rose:manager,mark:inventory,ana:cashier,x:nobody', 'DEMO_PASSWORD' => ' demo2026 '];
        $this->assertSame([['username' => 'admin', 'role' => 'owner'], ['username' => 'rose', 'role' => 'manager'], ['username' => 'mark', 'role' => 'inventory'], ['username' => 'ana', 'role' => 'cashier']],
            Radiance\Demo::signins($env), 'an unknown role is left out');
        $this->assertSame('demo2026', Radiance\Demo::password($env));
        $this->assertSame([], Radiance\Demo::signins([]));
        date_default_timezone_set('Asia/Manila');
        $this->assertSame('2026-10-29 13:07:00', date('Y-m-d H:i:s', Radiance\Demo::next_reset(strtotime('2026-10-29 12:10:00'))));
        $this->assertSame('2026-10-29 14:07:00', date('Y-m-d H:i:s', Radiance\Demo::next_reset(strtotime('2026-10-29 13:07:00'))), 'at the reset: the next one');
        $this->assertSame('2026-10-29 13:07:00', date('Y-m-d H:i:s', Radiance\Demo::next_reset(strtotime('2026-10-29 13:06:59'))));
    }

    public function test_never_on_outside_the_demo_shop(): void
    {
        // the tests run as no shop (no RPOS_TENANT), and ENV is not demo: off, and no sign-in is ever locked
        $this->assertFalse(Radiance\Demo::on());
        $this->assertFalse(Radiance\Demo::is_signin('admin'));
        $code = (string) file_get_contents(dirname(__DIR__) . '/core/Demo.php');
        $this->assertStringContainsString("ENV === 'demo' && defined('RPOS_TENANT') && RPOS_TENANT === 'demo'", $code, 'ENV=demo and the shop called demo, both');
        $config = (string) file_get_contents(dirname(__DIR__) . '/config/config.php');
        $this->assertStringContainsString("ENV === 'demo' && defined('RPOS_TENANT') && RPOS_TENANT === 'demo'", $config, 'mail captured and the reset pause on the demo shop only');
    }

    public function test_the_wording_in_both_languages_and_every_guard_in_place(): void
    {
        $keys = [];
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_demo_lang.php';
            $keys[$code] = array_keys($lang);
            $sorted = $keys[$code];
            sort($sorted);
            $this->assertSame($sorted, $keys[$code], $code . ' in key order');
        }
        $this->assertSame($keys['en-US'], $keys['tl-PH']);
        foreach (Radiance\Demo::ROLES as $line) {
            $this->assertContains($line, $keys['en-US']);
        }
        // each guard reads core/Demo where it refuses
        foreach ([
            'modules/chat/Chat.php' => 'rpos_demo_no_upload', 'modules/supplier_papers/Supplier_papers.php' => 'rpos_demo_no_upload',
            'modules/items/Items.php' => 'rpos_demo_no_upload', 'modules/items/Item_scan_photos.php' => 'rpos_demo_no_upload', 'modules/config/Config.php' => 'rpos_demo_no_backup',
            'modules/home/Home.php' => 'rpos_demo_signin_locked', 'modules/employees/lib/Employee_form.php' => 'Demo::is_signin',
            'modules/login/views/signin.php' => 'Demo::signins', 'modules/templates/views/radiance.php' => 'rpos_demo_bar',
        ] as $file => $needle) {
            $this->assertStringContainsString($needle, (string) file_get_contents(dirname(__DIR__) . '/' . $file), $file);
        }
    }

    public function test_the_sign_ins_are_one_button_that_opens_them_without_motion(): void
    {
        // #223 (owner, 2026-11-07: "pede ba button nalang tas may mag pop-up??? ang lakas kumain sa space")
        $view = (string) file_get_contents(dirname(__DIR__) . '/modules/login/views/signin.php');
        $this->assertSame(1, substr_count($view, '<button type="button" class="rpos-demo-signin-open"'), 'one button');
        $this->assertStringContainsString('aria-haspopup="true" aria-expanded="false" aria-controls="rpos-demo-signin-menu" data-rpos-demo-open', $view);
        $this->assertStringContainsString('role="menu" aria-labelledby="rpos-demo-signin-open" hidden data-rpos-demo-menu', $view, 'closed until the button opens it');
        $this->assertStringContainsString('role="menuitem" data-rpos-demo-user=', $view, 'the same sign-ins inside');
        $this->assertStringContainsString("event.key === 'Escape'", $view);
        // nothing moves on the sign-in page (#220): no transition or animation in its stylesheet, no transform on hover
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-demo.css'));
        $this->assertDoesNotMatchRegularExpression('/transition|animation|translate/', $css);
        $this->assertStringContainsString('.rpos-demo-signin-menu[hidden] { display: none; }', $css);
    }
}

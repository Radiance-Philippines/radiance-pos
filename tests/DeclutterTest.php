<?php
use PHPUnit\Framework\TestCase;

/*
 * Less on a touch screen (#246; owner, 2026-11-08: "over load naman sa information ang nakikita sa POS lalo na sa android
 * tablet"; his dialog picked all four). A PC with a mouse keeps every one as it was:
 * Sinag's row folds into Sinag, the top bar shows icons, the register's extra buttons go into "More", and a notice
 * shows once a sign-in then folds into a dot (the unpaid balance never folds).
 */
final class DeclutterTest extends TestCase
{
    private const TOUCH = '(max-width: 767px), (hover: none) and (pointer: coarse)';

    public function test_a_touch_screen_shows_less_and_a_pc_keeps_it_all(): void
    {
        $root = __DIR__ . '/..';
        $tutorials = (string) file_get_contents($root . '/public/js/rpos-tutorials.js');
        $this->assertStringContainsString("window.matchMedia('" . self::TOUCH . "')", $tutorials, 'Sinag\'s row folds on a touch screen');
        $this->assertStringContainsString("!offer.classList.contains('is-card')", $tutorials, 'Home\'s card stays');
        $topbar = (string) file_get_contents($root . '/public/css/rpos-topbar.css');
        $this->assertStringContainsString('@media screen and (min-width: 768px) and (hover: none) and (pointer: coarse) {', $topbar, 'a tablet: icons');
        $this->assertStringContainsString('clip-path: inset(50%)', $topbar, 'the words stay for screen readers');

        $register = (string) file_get_contents($root . '/modules/sales/views/register.php');
        $this->assertStringContainsString('hidden data-rpos-more>', $register, 'More is hidden until a touch screen fills it');
        $sales = (string) file_get_contents($root . '/public/js/rpos-sales.js');
        $this->assertStringContainsString("var MORE = ['show_suspended_sales_button', 'sales_takings_button', 'rpos_drawer_button', 'rpos_ewallet_button', 'show_keyboard_help'];", $sales);
        $this->assertStringContainsString("window.matchMedia('" . self::TOUCH . "')", $sales);
        foreach (['en-US' => 'More', 'tl-PH' => 'Iba pa'] as $code => $word) {
            $lang = [];
            require $root . '/language/' . $code . '/rpos_sales_lang.php';
            $this->assertSame($word, $lang['rpos_sales_more'], $code);
        }

        $rpos = (string) file_get_contents($root . '/public/js/rpos.js');
        $this->assertStringContainsString("['#rpos-register-machine-notice', 'machine', 'warning']", $rpos);
        $this->assertStringNotContainsString('rpos-balance-bar', substr($rpos, (int) strpos($rpos, 'var NOTICES'), 400), 'money owed never folds');
        $this->assertStringContainsString("var noticeTouch = window.matchMedia ? window.matchMedia('" . self::TOUCH . "')", $rpos);
        $this->assertStringContainsString('#rpos .rpos-fold-dot { display: none; }', $topbar, 'a PC never folds one');
    }
}

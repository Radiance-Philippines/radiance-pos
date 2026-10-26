<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Auth;
use Radiance\ShopMode;

/*
 * A shop's mode from the admin (core/ShopMode; owner, 2026-10-25: maintenance "Full stop, Radiance gets in", ban
 * "Closed, data kept", pay balance "Banner, then lock on a due date" with "number 1 + mop and qr"):
 * - the file the admin writes, and what a broken or missing one means (normal);
 * - maintenance and a ban stop every page and every sign-in but Radiance support's ("super", with its pass from the
 *   admin since #124: never with a password, tests/SupportSsoHttpTest.php has the pass in a closed shop);
 * - a balance stops new sign-ins only after its due date;
 * - the bar says the amount, the due date and how to pay.
 */
require_once __DIR__ . '/KillSwitchTest.php';

final class ShopModeTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-mode-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run/modes', 0700, true);
        AppConfig::set_all(['application_status' => '1', 'dateformat' => 'm/d/Y']);
    }

    protected function tearDown(): void
    {
        ShopMode::given(null);
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    public function test_the_admins_file(): void
    {
        $this->assertSame('normal', ShopMode::read($this->home, 'lr')['mode'], 'no file');
        file_put_contents($this->home . '/run/modes/lr.json', '{not json');
        $this->assertSame('normal', ShopMode::read($this->home, 'lr')['mode'], 'a broken file');
        file_put_contents($this->home . '/run/modes/lr.json', json_encode(['mode' => 'balance', 'balance' => ['amount' => 199900, 'due' => '2026-11-05', 'mop' => "GCash 0917 000 0000\nBDO 0012 3456 7890", 'qr' => 'lr-qr-20261025T120000.png'], 'set_at' => '2026-10-25T12:00:00+08:00']));
        $m = ShopMode::read($this->home, 'lr');
        $this->assertSame(['balance', 199900, '2026-11-05', 'lr-qr-20261025T120000.png'], [$m['mode'], $m['amount'], $m['due'], $m['qr']]);
        $this->assertStringContainsString('BDO', $m['mop']);
        $this->assertNull(ShopMode::qr_path($this->home, $m), 'no QR file yet');
        file_put_contents($this->home . '/run/modes/lr-qr-20261025T120000.png', 'png');
        $this->assertSame($this->home . '/run/modes/lr-qr-20261025T120000.png', ShopMode::qr_path($this->home, $m));
        // nothing outside the modes folder, nothing that is not a picture, no other shop's address
        $this->assertNull(ShopMode::normalize(['mode' => 'balance', 'balance' => ['qr' => '../../tenants/lr/pos.sqlite']])['qr']);
        $this->assertNull(ShopMode::normalize(['mode' => 'balance', 'balance' => ['qr' => 'lr-qr-1.php']])['qr']);
        $this->assertSame('normal', ShopMode::read($this->home, '../lr')['mode']);
        $this->assertSame('normal', ShopMode::normalize(['mode' => 'delete-everything'])['mode']);
        // the balance's details belong to the balance only
        $this->assertNull(ShopMode::normalize(['mode' => 'maintenance', 'balance' => ['amount' => 5]])['amount']);
        $this->assertSame(dirname(__DIR__) . '/dev', ShopMode::home(dirname(__DIR__) . '/dev/tenants/chat'));
    }

    public function test_what_each_mode_stops(): void
    {
        $this->assertNull(ShopMode::stop(ShopMode::normalize(null)));
        $this->assertSame('maintenance', ShopMode::stop(ShopMode::normalize(['mode' => 'maintenance'])));
        $this->assertSame('ban', ShopMode::stop(ShopMode::normalize(['mode' => 'ban'])));
        $balance = ShopMode::normalize(['mode' => 'balance', 'balance' => ['due' => '2026-11-05']]);
        $this->assertNull(ShopMode::stop($balance), 'a balance never closes the pages');
        $this->assertFalse(ShopMode::overdue($balance, '2026-11-05'), 'the due date itself is still open');
        $this->assertTrue(ShopMode::overdue($balance, '2026-11-06'));
        $this->assertFalse(ShopMode::overdue(ShopMode::normalize(['mode' => 'balance']), '2030-01-01'), 'no due date: never locks');
    }

    public function test_sign_in_under_each_mode(): void
    {
        $hash = password_hash('pw', PASSWORD_DEFAULT);
        $db = new KillSwitchEmployeesDb([
            ['person_id' => 1, 'username' => 'super', 'password' => $hash, 'hash_version' => '2', 'deleted' => 0],
            ['person_id' => 4, 'username' => 'johanna', 'password' => $hash, 'hash_version' => '2', 'deleted' => 0],
        ]);
        foreach (['maintenance', 'ban'] as $mode) {
            ShopMode::given(['mode' => $mode]);
            $this->assertSame([Auth::STOPPED, 0], Auth::attempt($db, 'johanna', 'pw'), $mode);
            $this->assertSame([Auth::STOPPED, 0], Auth::attempt($db, 'super', 'pw'), $mode . ': super is answered as anyone (Radiance gets in with its pass, modules/sso)');
        }
        ShopMode::given(['mode' => 'balance', 'balance' => ['due' => date('Y-m-d', strtotime('+3 days'))]]);
        $this->assertSame([Auth::OK, 4], Auth::attempt($db, 'johanna', 'pw'), 'before the due date: working as usual');
        ShopMode::given(['mode' => 'balance', 'balance' => ['due' => date('Y-m-d', strtotime('-1 day'))]]);
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'johanna', 'pw'), 'past it: OSPOS\'s subscription switch');
        $this->assertSame([Auth::UNPAID, 0], Auth::attempt($db, 'super', 'pw'), 'answered as anyone');
        ShopMode::given(['mode' => 'normal']);
        $this->assertSame([Auth::OK, 4], Auth::attempt($db, 'johanna', 'pw'));
    }

    public function test_the_balance_bar(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_radiance');
        $render = static function (array $mode): string {
            $rpos_mode = ShopMode::normalize($mode);
            ob_start();
            require dirname(__DIR__) . '/modules/templates/views/balance_bar.php';

            return (string) ob_get_clean();
        };
        $this->assertSame('', $render(['mode' => 'normal']));
        $html = $render(['mode' => 'balance', 'balance' => ['amount' => 199900, 'due' => date('Y-m-d', strtotime('+5 days')), 'mop' => "GCash <b>0917</b>"]]);
        $this->assertStringContainsString('<strong>Unpaid balance ₱1,999.00</strong>', $html);
        $this->assertStringContainsString('Please settle it to keep using the POS.', $html);
        $this->assertStringContainsString('How to pay', $html);
        $this->assertStringContainsString('GCash &lt;b&gt;0917&lt;/b&gt;', $html);
        $this->assertStringContainsString('<div class="rpos-balance-bar" role="status"', $html, 'not overdue yet');
        $late = $render(['mode' => 'balance', 'balance' => ['amount' => 199900, 'due' => '2020-01-01']]);
        $this->assertStringContainsString('rpos-balance-bar is-overdue', $late);
        $this->assertStringContainsString('New sign-ins are closed until it is settled.', $late);
        $this->assertStringNotContainsString('How to pay', $late, 'no ways to pay given, no QR: no button');
    }
}

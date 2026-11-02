<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/seed-demo.php (#164): what it may write (a new folder inside dev/tenants or /srv/build for a build; the demo
 * shop or a seeded copy for a catch-up; never another shop), and two days of the demo built and lived: both branches
 * sell, each opens and closes its own shifts (#165) with GCash read from the app (#166), each machine closes its Z,
 * the recurring expenses remind (#167), nothing is written with a time after the moment lived, and a catch-up lives
 * on from where the build stopped without doing anything twice. The demo's time clock is on (#210: every shop starts
 * off, the demo on), from its first morning, and a demo file from before the switch is turned on before it lives on.
 * Its expenses have branches (#211: the fiber internet the whole shop's), and a demo file from before has them given
 * once before it lives on. Its GCash is tracked (#212: every shop starts off, the demo on): Lacson's wallet, its
 * cash-ins and cash-outs with their invoiced fees, its balance at each opening and closing in the place of "GCash
 * received"; a demo file from before is turned on before it lives on.
 */
require_once __DIR__ . '/../tools/seed-demo.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/');
}
if (!defined('APPPATH')) {
    define('APPPATH', dirname(__DIR__) . '/');
}

final class SeedDemoTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rpos-seed-demo-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/repo/dev/tenants/copy', 0700, true);
        mkdir($this->tmp . '/home/tenants/demo', 0700, true);
        mkdir($this->tmp . '/home/tenants/pgt', 0700, true);
        foreach (['home/tenants/demo', 'home/tenants/pgt', 'repo/dev/tenants/copy'] as $dir) {
            touch($this->tmp . '/' . $dir . '/pos.sqlite');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function test_it_writes_only_a_new_folder_the_demo_or_a_copy(): void
    {
        $repo = $this->tmp . '/repo';
        $this->assertSame(realpath($repo . '/dev/tenants') . '/new', rpos_demo_build_dir($repo . '/dev/tenants/new', $repo, []));
        foreach (['outside' => $this->tmp . '/home/tenants/new', 'a shop file already there' => $repo . '/dev/tenants/copy'] as $what => $dir) {
            try {
                rpos_demo_build_dir($dir, $repo, []);
                $this->fail('not refused: ' . $what);
            } catch (Rpos_demo_refusal $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('demo', rpos_demo_target(['shop' => 'demo'], $this->tmp . '/home', $repo)['slug']);
        $this->assertSame('copy', rpos_demo_target(['file' => $repo . '/dev/tenants/copy/pos.sqlite'], $this->tmp . '/home', $repo)['slug']);
        foreach ([['shop' => 'pgt'], ['file' => $this->tmp . '/home/tenants/pgt/pos.sqlite'], []] as $o) {
            try {
                rpos_demo_target($o, $this->tmp . '/home', $repo);
                $this->fail('not refused: ' . json_encode($o));
            } catch (Rpos_demo_refusal $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_two_days_built_and_lived_on_both_branches(): void
    {
        // the tool as it is run (a shop file has no table prefix; the tests' own files do): a build, then a catch-up
        $repo = dirname(__DIR__);
        $name = '.seed-test-' . bin2hex(random_bytes(3));
        $dir = $repo . '/dev/tenants/' . $name;
        $php = escapeshellarg(PHP_BINARY);
        $tool = escapeshellarg($repo . '/tools/seed-demo.php');
        try {
            exec("$php $tool --build " . escapeshellarg($dir) . " --yes --start 2026-08-01 --until '2026-08-02 12:00:00' 2>&1", $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $built = json_decode(implode("\n", array_filter($out, static fn (string $l): bool => !preg_match('/^\d{4}-\d{2}-\d{2}  /', $l))), true);
            $this->assertSame('ok', $built['integrity']);
            $this->assertGreaterThan(100, $built['made']['sale']);
            $this->assertSame(16, $built['made']['opening_stock'], 'eight suppliers at two branches');

            $db = new PDO('sqlite:' . $dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            // each branch its own shifts (#165): two days, the second day's Shift 1 still open at noon; GCash read (#166) at
            // Mandalagan, Lacson's GCash a wallet (#212) counted at each opening and closing instead
            $shifts = $db->query("SELECT location_id, COUNT(*), SUM(closed_at <> ''), SUM(gcash_counted IS NOT NULL) FROM rpos_cash_shifts GROUP BY location_id ORDER BY location_id")->fetchAll(PDO::FETCH_NUM);
            $this->assertSame([[1, 3, 2, 0], [2, 3, 2, 2]], array_map(static fn (array $r): array => array_map('intval', $r), $shifts));
            // e-wallets on (#212), by the owner in the first morning's setup, with the Lacson GCash wallet
            $this->assertSame('1', $db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn());
            $this->assertSame([['Lacson GCash', 'GCash', 1, 1]], array_map(static fn (array $r): array => [$r[0], $r[1], (int) $r[2], (int) $r[3]],
                $db->query('SELECT name, payment_type, takes_sales, location_id FROM rpos_wallets')->fetchAll(PDO::FETCH_NUM)));
            $this->assertSame([['closing', 2], ['opening', 3], ['start', 1]], array_map(static fn (array $r): array => [$r[0], (int) $r[1]],
                $db->query('SELECT moment, COUNT(*) FROM rpos_wallet_counts GROUP BY moment ORDER BY moment')->fetchAll(PDO::FETCH_NUM)));
            $services = (int) $db->query("SELECT COUNT(*) FROM rpos_wallet_entries WHERE kind IN ('cash_in', 'cash_out') AND voided_at IS NULL")->fetchColumn();
            $this->assertGreaterThan(2, $services, 'a day of cash-ins and cash-outs');
            $this->assertSame($services, (int) $db->query("SELECT COUNT(*) FROM rpos_wallet_entries e JOIN sales s ON s.sale_id = e.sale_id WHERE e.voided_at IS NULL AND s.sale_status = 0")->fetchColumn(),
                'each fee invoiced as a sale');
            $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM rpos_wallet_entries e JOIN rpos_cash_shifts s ON s.cashup_id = e.cashup_id WHERE s.location_id <> 1')->fetchColumn(), 'Lacson\'s drawer only');
            $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM rpos_z_readings')->fetchColumn(), "each machine's Z of the first day");
            // the catalogue's items as a pharmacy keeps them: no serial number, no other description (#176: the item
            // form's unticked checkboxes were sent, and every item came out serialized, no +/- at the register)
            $this->assertSame([0, 0], array_map('intval', $db->query('SELECT SUM(is_serialized), SUM(allow_alt_description) FROM items')->fetch(PDO::FETCH_NUM)));
            // the demo in English (#186), its people following the shop
            $this->assertSame(['en-US', 'english'], [$db->query("SELECT value FROM app_config WHERE key = 'language_code'")->fetchColumn(), $db->query("SELECT value FROM app_config WHERE key = 'language'")->fetchColumn()]);
            $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM employees WHERE language_code <> ''")->fetchColumn());
            $this->assertSame(9, (int) $db->query('SELECT COUNT(*) FROM rpos_expense_schedules')->fetchColumn(), 'the recurring expenses set up (#167)');
            $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_expense_schedule_done')->fetchColumn(), "Lacson's rent recorded the day after; Mandalagan's still due");
            // expenses have branches (#211): each recurring expense its branch's, the fiber internet the whole shop's; the
            // rent recorded from its reminder is Lacson's (passed on)
            $lacson = (int) $db->query("SELECT location_id FROM stock_locations WHERE location_name = 'Lacson'")->fetchColumn();
            $branches = "SELECT description, location_id FROM rpos_expense_schedules ORDER BY schedule_id";
            $where = $db->query($branches)->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->assertSame(['Fiber internet, both branches'], array_keys(array_filter($where, static fn ($l): bool => $l === null)), 'one shop-wide, the other eight a branch\'s');
            $this->assertNull($where['Fiber internet, both branches']);
            $this->assertSame($lacson, (int) $where['Rent, Lacson branch']);
            $expenses = "SELECT description, location_id FROM expenses ORDER BY expense_id";
            $this->assertSame([['Rent, Lacson branch · August 2026', $lacson]], array_map(static fn (array $r): array => [$r[0], (int) $r[1]], $db->query($expenses)->fetchAll(PDO::FETCH_NUM)));
            // the time clock on (#210), by the owner in the first morning's setup, in the activity log
            $on = "SELECT value FROM app_config WHERE key = 'rpos_time_clock'";
            $turned = "SELECT at, person_id, summary FROM rpos_activity WHERE action = 'clock.turned_on' ORDER BY activity_id";
            $this->assertSame('1', $db->query($on)->fetchColumn());
            $this->assertSame([['at' => '2026-08-01 06:00:00', 'person_id' => 2, 'summary' => 'off → on']], $db->query($turned)->fetchAll(PDO::FETCH_ASSOC));

            exec("$php $tool --check --file " . escapeshellarg($dir . '/pos.sqlite') . ' 2>&1', $check);
            $this->assertContains('no time after now', $check, 'nothing written after the moment lived');

            // the catch-up lives on from where it stopped, and only once
            $sales = (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn();
            exec("$php $tool --catch-up --file " . escapeshellarg($dir . '/pos.sqlite') . " --yes --until '2026-08-02 12:00:00' 2>&1", $again, $code);
            $this->assertSame(0, $code, implode("\n", $again));
            $this->assertSame($sales, (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn(), 'nothing twice');
            // a demo file from before the switch (no value: off) is turned on before it lives on, at the moment it was lived to
            $db->exec("DELETE FROM app_config WHERE key = 'rpos_time_clock'");
            // and one from before #212 (e-wallets off) is turned on again before it lives on (its wallet kept)
            $db->exec("DELETE FROM app_config WHERE key = 'rpos_ewallets'");
            // and one from before #211 (no expense has a branch) has its expenses' branches given once, as the tool records them now
            $db->exec('UPDATE expenses SET location_id = NULL');
            $db->exec('UPDATE rpos_expense_schedules SET location_id = NULL');
            $db->exec("DELETE FROM app_config WHERE key = 'rpos_demo_expense_branches'");
            exec("$php $tool --catch-up --file " . escapeshellarg($dir . '/pos.sqlite') . " --yes --until '2026-08-02 15:00:00' 2>&1", $later, $code);
            $this->assertSame(0, $code, implode("\n", $later));
            $this->assertSame('1', $db->query($on)->fetchColumn());
            $this->assertSame(['at' => '2026-08-02 12:00:00', 'person_id' => 2, 'summary' => 'off → on'], $db->query($turned)->fetchAll(PDO::FETCH_ASSOC)[1] ?? null);
            $this->assertSame('1', $db->query("SELECT value FROM app_config WHERE key = 'rpos_ewallets'")->fetchColumn(), 'e-wallets on again (#212)');
            $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM rpos_wallets')->fetchColumn(), 'its one wallet kept');
            $this->assertGreaterThan($sales, (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn());
            $this->assertSame('2026-08-02 15:00:00', $db->query("SELECT value FROM app_config WHERE key = 'rpos_demo_seeded_to'")->fetchColumn());
            $this->assertSame($where, $db->query($branches)->fetchAll(PDO::FETCH_KEY_PAIR), 'the recurring expenses\' branches given back');
            $this->assertSame([['Rent, Lacson branch · August 2026', $lacson]], array_map(static fn (array $r): array => [$r[0], (int) $r[1]], $db->query($expenses)->fetchAll(PDO::FETCH_NUM)));
            $this->assertNotFalse($db->query("SELECT value FROM app_config WHERE key = 'rpos_demo_expense_branches'")->fetchColumn(), 'once');
            $db = null;

            // the hourly reset (#169): a visitor's change is wiped, the shop lived on to the reset, the shown sign-ins on
            // the one public password, the seeded copy kept apart
            $shop = $this->tmp . '/home2/tenants/demo';
            mkdir(dirname($shop), 0700, true);
            exec('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($shop)); // another disk: a copy
            // the demo as it was before the switch (#210): its seeded copy is made from it by the first reset, and turned on
            $old = new PDO('sqlite:' . $shop . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $old->exec("DELETE FROM app_config WHERE key = 'rpos_time_clock'");
            $old = null;
            file_put_contents($shop . '/.env', "BASE_URL=http://shop.test/demo/\nENV=demo\nDB_DRIVER=sqlite\nDEMO_SIGNIN=admin:owner,rose:manager,mark:inventory,ana:cashier\nDEMO_PASSWORD=demo2026\n");
            // the first reset keeps the shop as it is as the seeded copy; a visitor comes after it
            exec('RPOS_HOME=' . escapeshellarg($this->tmp . '/home2') . " $php $tool --reset --shop demo --yes --until '2026-08-02 15:30:00' 2>&1", $first, $code);
            $this->assertSame(0, $code, implode("\n", $first));
            $visitor = new PDO('sqlite:' . $shop . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $visitor->exec("UPDATE app_config SET value = 'A visitor was here' WHERE key = 'company'");
            $this->assertSame('1', $visitor->query($on)->fetchColumn(), 'the first reset: on');
            $visitor->exec("UPDATE app_config SET value = '0' WHERE key = 'rpos_time_clock'"); // a visitor turns it off
            $visitor = null;
            exec('RPOS_HOME=' . escapeshellarg($this->tmp . '/home2') . " $php $tool --reset --shop demo --yes --until '2026-08-02 16:00:00' 2>&1", $reset, $code);
            $this->assertSame(0, $code, implode("\n", $reset));
            $db = new PDO('sqlite:' . $shop . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->assertSame('Radiance Demo Pharmacy', $db->query("SELECT value FROM app_config WHERE key = 'company'")->fetchColumn(), "the visitor's change wiped");
            $this->assertSame('1', $db->query($on)->fetchColumn(), 'the time clock on again (#210)');
            $this->assertSame('2026-08-02 16:00:00', $db->query("SELECT value FROM app_config WHERE key = 'rpos_demo_seeded_to'")->fetchColumn());
            foreach (['admin', 'rose', 'mark', 'ana'] as $user) {
                $this->assertTrue(password_verify('demo2026', (string) $db->query("SELECT password FROM employees WHERE username = '$user'")->fetchColumn()), $user);
            }
            $this->assertFileExists($shop . '/pristine.sqlite');
            $this->assertFileDoesNotExist($shop . '/' . Radiance\Demo::RESETTING, 'open again');
            $db = null;
            exec('RPOS_HOME=' . escapeshellarg($this->tmp . '/home2') . " $php $tool --reset --shop pgt --yes 2>&1", $refused, $code);
            $this->assertSame(2, $code, 'only the demo shop is reset');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir)); // the build folder inside dev/tenants (a test's own)
        }
    }
}

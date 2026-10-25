<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use RposConfig\Checks;
use RposConfig\Form;
use RposConfig\Rules;
use RposConfig\Store;

/*
 * The "BIR Compliant" badge (#100, owner 2026-10-25: "add a BIR Compliant badge", earned: "setup checks pass"):
 * Checks::bir_badge decides it. A fully set-up shop earns it; each missing item fails it with the right count; a shop
 * with BIR machines (#86) may have the MIN, serial no. and PTU on each machine instead of on the shop; the public
 * sign-in never shows the problems; the admin's file gets exactly {ok, problems, ptu, checked_at}.
 */
require_once __DIR__ . '/../modules/config/lib/Options.php';
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/config/lib/Crypt.php';
require_once __DIR__ . '/../modules/config/lib/Rules.php';
require_once __DIR__ . '/../modules/config/lib/Store.php';
require_once __DIR__ . '/../modules/config/lib/Form.php';

final class BirBadgeTest extends TestCase
{
    /** A VAT-registered pharmacy whose BIR setup is complete, on the BIR receipt */
    private const SHOP = [
        'company' => 'PGT Pharmacy', 'address' => 'Bago City', 'bir_registered_name' => 'Juana Cruz', 'business_tin' => '123-456-789-00000', 'bir_branch_code' => '00000',
        'bir_vat_status' => 'vat', 'sc_pwd_vat_exempt' => '1', 'business_min' => 'MIN-1', 'business_sn' => 'SN-1', 'provider_ptu_no' => 'PTU-1',
        'receipt_template' => 'receipt_bir', 'return_policy' => 'Salamat po!', 'use_destination_based_tax' => '1', 'provider_expire_date' => '2030-07-31',
        'bir_inventory_method' => 'fifo', 'receiving_calculate_average_price' => '0', 'tax_id' => '',
    ];

    /** 12% VAT inside the price on most items, VAT-exempt medicines without */
    private const VAT = [
        'system' => 'destination', 'items' => 100, 'untaxed' => 12, 'included' => false, 'code' => 'DEFAULT', 'category' => 'VAT',
        'rates' => [['name' => 'VAT', 'rate' => '12', 'included' => true, 'items' => 88, 'code' => 'DEFAULT', 'category' => 'VAT', 'new' => false]],
        'new_items' => [['name' => 'VAT', 'rate' => '12', 'included' => true, 'items' => 0, 'code' => 'DEFAULT', 'category' => 'VAT', 'new' => true]],
    ];

    private const MACHINE = ['machine_id' => 1, 'name' => 'Counter 1', 'min' => 'M-1', 'serial_no' => 'S-1', 'ptu_no' => 'P-1'];

    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'module', 'config', 'rpos_config', 'rpos_bir', 'rpos_setup'] as $file) {
            Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    private static function badge(array $over = [], array $vat = self::VAT, array $machines = []): array
    {
        return Checks::bir_badge($over + self::SHOP, $vat, $machines, '2026-10-25');
    }

    private static function ids(array $badge): array
    {
        return array_column($badge['problems'], 'id');
    }

    public function test_a_fully_set_up_shop_earns_it(): void
    {
        $badge = self::badge();
        $this->assertSame([true, 0, [], 'PTU-1'], [$badge['ok'], $badge['count'], $badge['problems'], $badge['ptu']]);
        $this->assertStringContainsString(Lang::line('rpos_setup_badge_ok'), Form::bir_badge(true, 0));
        $this->assertStringContainsString('rpos-bir-badge-ok', Form::bir_badge(true, 0));
    }

    public function test_each_missing_item_fails_it_with_the_right_count(): void
    {
        foreach ([
            // the TIN, its form, its branch
            [['business_tin' => ''], ['tin_missing']],
            [['business_tin' => '123-45'], ['tin_format']],
            [['business_tin' => '123-456-789', 'bir_branch_code' => ''], ['branch_missing']],
            [['business_tin' => '123-456-789'], ['tin_without_branch']],
            // the VAT registration, and the VAT charged agreeing with it
            [['bir_vat_status' => ''], ['vat_status_missing']],
            [['bir_vat_status' => 'non_vat'], ['non_vat_charges_vat']],
            [['sc_pwd_vat_exempt' => '0'], ['sc_pwd_vat_off']],
            // the machine's permit
            [['business_min' => ''], ['bir_receipt_missing']],
            [['business_min' => '', 'business_sn' => '', 'provider_ptu_no' => ''], ['bir_receipt_missing']],
            // the BIR receipt as the invoice (the permit still counted while it is not)
            [['receipt_template' => 'receipt_default'], ['bir_receipt_off']],
            [['receipt_template' => 'receipt_default', 'provider_ptu_no' => ''], ['bir_receipt_off', 'permit_missing']],
            // two at once: two to fix
            [['business_tin' => '', 'bir_vat_status' => ''], ['tin_missing', 'vat_status_missing']],
            // any other BIR setup check
            [['company' => 'Company Name'], ['placeholder_company']],
            [['provider_expire_date' => '2025-07-31'], ['accreditation_expired']],
        ] as [$over, $ids]) {
            $badge = self::badge($over);
            $this->assertFalse($badge['ok'], json_encode($over));
            $this->assertSame($ids, self::ids($badge), json_encode($over));
            $this->assertSame(count($ids), $badge['count'], json_encode($over));
        }
        // VAT-registered with nothing charging 12% VAT: not consistent either
        $none = ['rates' => [], 'new_items' => [], 'untaxed' => 100] + self::VAT;
        $this->assertSame(['vat_without_vat'], self::ids(self::badge([], $none)));
        // a non-VAT shop charging no VAT is consistent
        $this->assertTrue(self::badge(['bir_vat_status' => 'non_vat'], $none)['ok']);
        $this->assertSame(['ok' => false, 'count' => 3], Checks::badge_view(['ok' => false, 'count' => 3], true));
        $this->assertStringContainsString(Lang::line('rpos_setup_badge_fix', '3'), Form::bir_badge(false, 3, 'http://x/setup'));
    }

    public function test_the_permit_may_be_on_each_bir_machine(): void
    {
        $shop = ['business_min' => '', 'business_sn' => '', 'provider_ptu_no' => ''];
        // every machine has its MIN, serial no. and PTU: the shop's own are not needed, and the badge names its PTUs
        $badge = self::badge($shop, self::VAT, [self::MACHINE, ['machine_id' => 2, 'name' => 'Counter 2', 'ptu_no' => 'P-2'] + self::MACHINE]);
        $this->assertSame([true, 'P-1, P-2'], [$badge['ok'], $badge['ptu']]);
        // a machine without its PTU: one to fix, naming it
        $badge = self::badge($shop, self::VAT, [self::MACHINE, ['machine_id' => 2, 'name' => 'Counter 2', 'ptu_no' => ''] + self::MACHINE]);
        $this->assertSame(['machine_incomplete_2'], self::ids($badge));
        $this->assertSame(Lang::line('rpos_setup_check_machine_incomplete', 'Counter 2', Lang::line('config_provider_ptu_no')), $badge['problems'][0]['message']);
        // and the BIR receipt cannot be chosen while a machine lacks it (it would print an invoice without its PTU)
        $this->assertArrayHasKey('receipt_template', Rules::receipt(['receipt_template' => 'receipt_bir'], $shop + self::SHOP, [['ptu_no' => ''] + self::MACHINE])['errors']);
        $this->assertSame([], Rules::receipt(['receipt_template' => 'receipt_bir'], $shop + self::SHOP, [self::MACHINE])['errors']);
        // no machine and no permit: none
        $this->assertNull(self::badge($shop)['ptu']);
    }

    public function test_the_public_sign_in_never_shows_the_problems(): void
    {
        $failing = ['ok' => false, 'count' => 4];
        // the sign-in: the earned badge or nothing, whoever looks
        $this->assertNull(Checks::badge_view($failing, true, true));
        $this->assertNull(Checks::badge_view($failing, false, true));
        $this->assertSame(['ok' => true, 'count' => 0], Checks::badge_view(['ok' => true, 'count' => 0], false, true));
        // a page inside: "N to fix" only for who may fix it (the config grant), nothing for the others
        $this->assertNull(Checks::badge_view($failing, false));
        $this->assertSame(['ok' => true, 'count' => 0], Checks::badge_view(['ok' => true, 'count' => 0], false));
        // the sign-in page draws only the earned one, and only from that decision
        $view = (string) file_get_contents(__DIR__ . '/../modules/login/views/signin.php');
        $this->assertStringContainsString("<?php if (!empty(\$bir_compliant)) :", $view);
        $this->assertStringContainsString('Form::bir_badge(true, 0)', $view);
        $this->assertStringNotContainsString('Form::bir_badge(false', $view);
        $this->assertStringNotContainsString('problems', $view);
        $this->assertStringContainsString('Checks::badge_view(\\RposConfig\\Store::bir_badge(new Db()), false, true)', (string) file_get_contents(__DIR__ . '/../modules/login/Login.php'));
    }

    public function test_the_footer_keeps_it_a_while_and_a_save_works_it_out_again(): void
    {
        $file = sys_get_temp_dir() . '/rpos-badge-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('badgetest', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        try {
            $sql = (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql');
            $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
            $tables[] = 'rpos_migrations';
            usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $db->pdo()->exec(preg_replace_callback('/"(' . implode('|', array_map('preg_quote', $tables)) . ')"/', static fn (array $m): string => '"' . DB_PREFIX . $m[1] . '"', $sql));
            Store::save_config($db, ['use_destination_based_tax' => '0', 'tax_included' => '1'] + self::SHOP);
            $session = [];
            $first = Store::bir_badge_cached($db, $session, 1000);
            // the shop has no VAT on any item: VAT-registered without VAT, one to fix
            $this->assertSame(['ok' => false, 'count' => 1], $first);
            Store::save_config($db, ['bir_vat_status' => 'non_vat']);
            $this->assertSame($first, Store::bir_badge_cached($db, $session, 1000 + Store::BIR_BADGE_TTL - 1), 'kept a while');
            $this->assertSame(['ok' => true, 'count' => 0], Store::bir_badge_cached($db, $session, 1000 + Store::BIR_BADGE_TTL), 'then worked out again');
            Store::save_config($db, ['business_min' => '']);
            Store::forget_bir_badge($session);
            $this->assertSame(['ok' => false, 'count' => 1], Store::bir_badge_cached($db, $session, 1000 + Store::BIR_BADGE_TTL + 1), 'a save: at once');
            // no machines table (before migration 0010): none
            $this->assertSame([], Store::machines($db));
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    public function test_the_admins_file_gets_exactly_its_shape(): void
    {
        $home = sys_get_temp_dir() . '/rpos-badge-views-' . bin2hex(random_bytes(4));
        mkdir($home . '/tenants/shop1', 0700, true);
        file_put_contents($home . '/tenants/shop1/.env', "BASE_URL=https://posv3.radianceph.com/shop1/\nENV=live\nDB_DRIVER=sqlite\n");
        $pdo = new PDO('sqlite:' . $home . '/tenants/shop1/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql'));
        $pdo->exec((string) file_get_contents(__DIR__ . '/../migrations/0010_machines.sql'));
        $insert = $pdo->prepare('INSERT INTO app_config (key, value) VALUES (?, ?)');
        foreach (['business_min' => '', 'business_sn' => '', 'provider_ptu_no' => '', 'use_destination_based_tax' => '0', 'tax_included' => '1', 'bir_vat_status' => 'non_vat', 'timezone' => 'Asia/Manila'] + self::SHOP as $key => $value) {
            $insert->execute([$key, $value]);
        }
        $pdo->exec("INSERT INTO rpos_machines (name, min, serial_no, ptu_no, created_at, updated_at) VALUES ('Counter 1', 'M-1', 'S-1', 'PTU-9', '2026-10-25 08:00:00', '2026-10-25 08:00:00')");
        $pdo = null;
        try {
            putenv('RPOS_HOME=' . $home);
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/shop-views.php') . ' --shop shop1 2>&1', $out, $code);
            putenv('RPOS_HOME');
            $this->assertSame(0, $code, implode("\n", $out));
            $line = json_decode((string) end($out), true);
            $this->assertSame(['ok', 'problems', 'ptu', 'checked_at'], array_keys($line['bir']));
            $this->assertSame([true, 0, 'PTU-9'], [$line['bir']['ok'], $line['bir']['problems'], $line['bir']['ptu']]);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $line['bir']['checked_at']);
        } finally {
            exec('rm -rf ' . escapeshellarg($home));
        }
    }
}

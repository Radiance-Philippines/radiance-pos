<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/new-shop.php (owner, 2026-10-24: "i should be able to setup a new pos v3 instance easily via the
 * admin/radianceph.com"): a request from the admin becomes a shop: the install rows, every migration, the
 * shop's details and the owner's rulings, its .env and its website folder. Bad requests and existing shops are refused
 * and left alone; a failure leaves nothing in the way (the half-made folder is moved aside, never deleted).
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class NewShopTest extends TestCase
{
    private string $root;
    private string $site;
    private string $repo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rpos-newshop-' . bin2hex(random_bytes(4));
        $this->site = $this->root . '/public_html';
        $this->repo = dirname(__DIR__);
        mkdir($this->root . '/tenants', 0700, true);
        mkdir($this->site, 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function request(array $over = []): array
    {
        return $over + [
            'slug' => 'bagong-botika',
            'company' => 'Bagong Botika',
            'address' => '12 Rizal St., Lipa City',
            'phone' => '0917 000 0000',
            'email' => 'owner@example.com',
            'location' => 'Lipa',
            'admin_username' => 'owner1',
            'admin_password_hash' => password_hash('a good password', PASSWORD_BCRYPT, ['cost' => 10]),
        ];
    }

    private function folder(): callable
    {
        return function (string $slug): void {
            mkdir($this->site . '/' . $slug);
            file_put_contents($this->site . '/' . $slug . '/index.php', "<?php // $slug\n");
        };
    }

    public function testABadOrTakenRequestIsRefused(): void
    {
        [, $errors] = rpos_new_shop_check($this->request(), $this->root, $this->site);
        $this->assertSame([], $errors);
        $cases = [
            'slug' => ['slug' => 'Bad Slug!'],
            'slug ' => ['slug' => '-dash'],
            'slug  ' => ['slug' => 'css'],
            'company' => ['company' => '   '],
            'email' => ['email' => 'not-an-email'],
            'admin_username' => ['admin_username' => 'super'],
            'admin_username ' => ['admin_username' => 'abc'],
            'admin_password' => ['admin_password_hash' => 'plain text'],
        ];
        foreach ($cases as $field => $over) {
            [, $errors] = rpos_new_shop_check($this->request($over), $this->root, $this->site);
            $this->assertArrayHasKey(trim($field), $errors, json_encode($over));
        }
        mkdir($this->site . '/lr');
        [, $errors] = rpos_new_shop_check($this->request(['slug' => 'lr']), $this->root, $this->site);
        $this->assertSame('A shop with that address already exists.', $errors['slug']);
        mkdir($this->root . '/tenants/pgt');
        [, $errors] = rpos_new_shop_check($this->request(['slug' => 'pgt']), $this->root, $this->site);
        $this->assertSame('A shop with that address already exists.', $errors['slug']);
    }

    public function testARequestBecomesAShop(): void
    {
        [$spec] = rpos_new_shop_check($this->request(['company' => '  Bagong   Botika ']), $this->root, $this->site);
        [$ok, $steps] = rpos_new_shop($spec, $this->root, $this->repo, 'https://posv3.radianceph.com', $this->folder());
        $this->assertTrue($ok, implode("\n", $steps));
        $this->assertCount(3, $steps);
        $tenant = $this->root . '/tenants/bagong-botika';
        $this->assertFileExists($this->site . '/bagong-botika/index.php');
        $this->assertFileDoesNotExist($tenant . '/pos.sqlite.partial');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($tenant . '/.env')), -4));
        $env = (string) file_get_contents($tenant . '/.env');
        $this->assertStringContainsString("BASE_URL=https://posv3.radianceph.com/bagong-botika/\nENV=live\nDB_DRIVER=sqlite\n", $env);
        $this->assertStringContainsString("\nLIVE_HUB=on\n", $env);
        $this->assertMatchesRegularExpression('/\nENCRYPTION_KEY=[0-9a-f]{64}\n/', $env);

        $db = new PDO('sqlite:' . $tenant . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $config = $db->query('SELECT key, value FROM app_config')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['Bagong Botika', '12 Rizal St., Lipa City', '0917 000 0000', 'owner@example.com', 'tl-PH', 'talong', '10'],
            [$config['company'], $config['address'], $config['phone'], $config['email'], $config['language_code'], $config['language'], $config['lines_per_page']]);
        // the rest is the install as it is (C-060: Philippine defaults)
        $this->assertSame(['₱', 'en_PH', '0', 'Radiance POS'], [$config['currency_symbol'], $config['number_locale'], $config['turnstile_enable'], $config['application_name']]);
        $this->assertSame('Lipa', $db->query('SELECT location_name FROM stock_locations WHERE location_id = 1')->fetchColumn());
        $counts = [];
        foreach (['modules', 'permissions', 'grants', 'people', 'employees', 'tax_rates', 'sessions', 'notices', 'notice_persons'] as $t) {
            $counts[$t] = (int) $db->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        }
        // no notices: the install carries a 2024 "Update Version 3.4.3" one (owner, 2026-10-25: "leave it out on new shops.", #63)
        // the install's 39 permissions and 78 grants, "See the whole shop's sales" (#96, migrations/0012), the Operations
        // heatmap (#112, migrations/0019), Approve receivings (#195, migrations/0031), Change or delete receivings
        // (#199, migrations/0033) and Cash-in and cash-out (#212, migrations/0039) for super and the admin
        $this->assertSame(['modules' => 19, 'permissions' => 44, 'grants' => 88, 'people' => 2, 'employees' => 2, 'tax_rates' => 1, 'sessions' => 0, 'notices' => 0, 'notice_persons' => 0], $counts);
        $this->assertSame([1, 2], array_map('intval', $db->query("SELECT person_id FROM grants WHERE permission_id = 'reports_sales_all' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN)),
            'a new shop\'s admin sees the whole shop\'s sales');
        $this->assertSame([1, 2], array_map('intval', $db->query("SELECT person_id FROM grants WHERE permission_id = 'reports_operations' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN)),
            'and its Operations heatmap');
        $this->assertSame([1, 2], array_map('intval', $db->query("SELECT person_id FROM grants WHERE permission_id = 'receivings_edit' ORDER BY person_id")->fetchAll(PDO::FETCH_COLUMN)),
            'and a saved receiving\'s Edit and Delete');
        $this->assertSame('reports', $db->query("SELECT module_id FROM permissions WHERE permission_id = 'reports_sales_all'")->fetchColumn());
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM sqlite_sequence WHERE name IN ('notices', 'notice_persons')")->fetchColumn(), 'the first notice is number 1');
        // the admin signs in with the password typed in the admin (Auth: hash_version 2 = password_verify)
        $admin = $db->query("SELECT username, password, hash_version, deleted FROM employees WHERE person_id = 2")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['owner1', 2, 0], [$admin['username'], (int) $admin['hash_version'], (int) $admin['deleted']]);
        $this->assertTrue(password_verify('a good password', $admin['password']));
        // super (Radiance support, #124) has no usable password: it signs in from admin.radianceph.com, never here; the
        // seed carries none either (not the install's hash)
        $this->assertSame(['super', \Radiance\Support::UNUSABLE_HASH], $db->query('SELECT username, password FROM employees WHERE person_id = 1')->fetch(PDO::FETCH_NUM));
        $seed = (string) file_get_contents($this->repo . '/deploy/new-shop-seed.sql');
        $this->assertStringContainsString("VALUES ('super', '" . \Radiance\Support::UNUSABLE_HASH . "', 1,", $seed);
        $this->assertStringNotContainsString('$2y$10$PsqNFfb9EpC2GfkdzHEk', $seed, 'the install\'s super hash is gone');
        $this->assertStringNotContainsString('$2y$', $seed, 'no password hash at all: the admin\'s is set from the one given');
        // nor the install's credentials: its reCAPTCHA pair was every new shop's (Aikido, 2026-12-11)
        $this->assertStringContainsString("VALUES ('turnstile_secret_key', '');", $seed);
        $this->assertStringContainsString("VALUES ('turnstile_site_key', '');", $seed);
        $this->assertDoesNotMatchRegularExpression("/VALUES \\('(smtp_pass|mailchimp_api_key|order_server_api_key|encryption_key)', '[^']/", $seed);
        // every migration, and the live tables
        $versions = $db->query('SELECT version FROM rpos_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(array_keys(rpos_migration_files($this->repo . '/migrations')), array_map('intval', $versions));
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'rpos_chat_messages'")->fetchColumn());
        $this->assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
        $this->assertSame('wal', $db->query('PRAGMA journal_mode')->fetchColumn());
        // ids go on from the install's counters
        $this->assertSame(2, (int) $db->query("SELECT seq FROM sqlite_sequence WHERE name = 'people'")->fetchColumn());
        // a new shop is fresh (no sale, no receiving, its setup not over) and its setup switch is off: the setup (#91)
        // shows only where Radiance turns rpos_setup_wizard on by hand (owner, 2026-10-25: the "test" shop only)
        $this->assertSame([0, 0], [(int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn(), (int) $db->query('SELECT COUNT(*) FROM receivings')->fetchColumn()]);
        $this->assertArrayNotHasKey('rpos_setup_wizard', $config);
        $this->assertArrayNotHasKey('rpos_setup_done', $config);
        require_once $this->repo . '/modules/setup/lib/Setup_state.php';
        $this->assertFalse(Setup_state::enabled($config));
        $this->assertSame('wizard', Setup_state::mode($config, true));

        [, $errors] = rpos_new_shop_check($this->request(), $this->root, $this->site);
        $this->assertSame('A shop with that address already exists.', $errors['slug'], 'never made twice');
    }

    public function testAFailureLeavesTheAddressFree(): void
    {
        [$spec] = rpos_new_shop_check($this->request(), $this->root, $this->site);
        [$ok, $steps] = rpos_new_shop($spec, $this->root, $this->repo, 'https://posv3.radianceph.com', function (): void {
            throw new RuntimeException('tenant.sh: no release');
        });
        $this->assertFalse($ok);
        $this->assertStringContainsString('Failed: tenant.sh: no release', implode("\n", $steps));
        $this->assertDirectoryDoesNotExist($this->root . '/tenants/bagong-botika');
        $aside = glob($this->root . '/run/provision/failed/bagong-botika-*');
        $this->assertCount(1, $aside, 'moved aside, not deleted');
        $this->assertFileExists($aside[0] . '/pos.sqlite');
        [, $errors] = rpos_new_shop_check($this->request(), $this->root, $this->site);
        $this->assertSame([], $errors, 'the same address can be asked for again');
    }

    public function testTheQueueTheAdminWritesTo(): void
    {
        $requests = $this->root . '/run/provision/requests';
        mkdir($requests, 0700, true);
        file_put_contents($requests . '/bagong-botika.json', json_encode($this->request() + ['requested_at' => '2026-10-24T12:00:00+00:00']));
        file_put_contents($requests . '/x.json', json_encode($this->request(['slug' => 'lr2', 'company' => ''])));
        $this->assertSame(0, rpos_new_shop_request($requests . '/bagong-botika.json', $this->root, $this->repo, $this->site, 'https://posv3.radianceph.com', $this->folder()));
        $this->assertSame(2, rpos_new_shop_request($requests . '/x.json', $this->root, $this->repo, $this->site, 'https://posv3.radianceph.com', $this->folder()));
        $this->assertSame([], glob($requests . '/*.json'), 'a request (it holds the password hash) is gone once read');
        $done = json_decode((string) file_get_contents($this->root . '/run/provision/status/bagong-botika.json'), true);
        $this->assertSame(['done', 'Bagong Botika', 'https://posv3.radianceph.com/bagong-botika/'], [$done['state'], $done['company'], $done['url']]);
        $this->assertCount(3, $done['steps']);
        $this->assertStringNotContainsString('$2y$', json_encode($done));
        $refused = json_decode((string) file_get_contents($this->root . '/run/provision/status/lr2.json'), true);
        $this->assertSame('refused', $refused['state']);
        $this->assertArrayHasKey('company', $refused['errors']);
    }
}

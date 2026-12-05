<?php
use PHPUnit\Framework\TestCase;

/*
 * tools/shops.php: the shops list admin.radianceph.com shows (run/shops.json). Read from the shops' files read-only and
 * from their website folders; a shop without a folder, or whose file cannot be read, is still listed with the reason.
 */
require_once __DIR__ . '/../tools/shops.php';
require_once __DIR__ . '/../tools/shop-index.php';

final class ShopsListTest extends TestCase
{
    public function testEveryShopWithItsLineAndLastSale(): void
    {
        $root = sys_get_temp_dir() . '/rpos-shops-' . bin2hex(random_bytes(4));
        $site = $root . '/domains/posv3.radianceph.com/public_html';
        mkdir($root . '/core/releases/20261024-abc1234', 0755, true);
        mkdir($root . '/core/releases/20261024-def5678', 0755, true);
        symlink($root . '/core/releases/20261024-abc1234', $root . '/core/current');
        symlink($root . '/core/releases/20261024-def5678', $root . '/core/canary');
        foreach (['demo' => 'canary', 'lr' => 'current', 'orphan' => null] as $slug => $line) {
            mkdir($root . '/tenants/' . $slug . '/backups', 0700, true);
            file_put_contents($root . '/tenants/' . $slug . '/.env', "BASE_URL=https://posv3.radianceph.com/$slug/\n" . ($slug === 'lr' ? "LIVE_HUB=on\n" : ''));
            $db = new PDO('sqlite:' . $root . '/tenants/' . $slug . '/pos.sqlite');
            $db->exec('CREATE TABLE app_config (key TEXT PRIMARY KEY, value TEXT)');
            $db->exec('CREATE TABLE sales (sale_id INTEGER PRIMARY KEY, sale_time TEXT)');
            $db->exec("INSERT INTO app_config VALUES ('company', '" . strtoupper($slug) . " Pharmacy')");
            if ($slug === 'lr') {
                $db->exec("INSERT INTO sales (sale_time) VALUES ('2026-10-24 09:00:00'), ('2026-10-24 18:30:00')");
                touch($root . '/tenants/lr/backups/pos-20261023.sqlite', 1761300000);
            }
            $db = null;
            if ($line !== null) {
                mkdir($site . '/' . $slug, 0755, true);
                // demo: the index.php that reads its line's link (#330, tools/shop-index.php); lr: the one before it
                file_put_contents($site . '/' . $slug . '/index.php', $slug === 'demo' ? rpos_shop_index($slug, "$root/tenants/$slug", "$root/core", $line)
                    : "<?php\ndefine('RPOS_TENANT', '$slug');\ndefine('RPOS_TENANT_DIR', '$root/tenants/$slug');\nrequire '$root/core/$line/public/boot.php';\n");
            }
        }
        mkdir($site . '/otherapp', 0755, true);
        file_put_contents($site . '/otherapp/index.php', "<?php // another app's folder\n");

        $shops = rpos_shops_list($root, $root . '/domains/*/public_html');
        $this->assertSame(['demo', 'lr', 'orphan'], array_column($shops, 'slug'));
        [$demo, $lr, $orphan] = $shops;
        $this->assertSame(['DEMO Pharmacy', 'canary', '20261024-def5678', false, null], [$demo['company'], $demo['line'], $demo['release'], $demo['live_hub'], $demo['last_sale_at']]);
        $this->assertSame(['LR Pharmacy', 'current', '20261024-abc1234', true, '2026-10-24 18:30:00', 'https://posv3.radianceph.com/lr/'], [$lr['company'], $lr['line'], $lr['release'], $lr['live_hub'], $lr['last_sale_at'], $lr['url']]);
        $this->assertSame(gmdate('c', 1761300000), $lr['last_snapshot_at']);
        $this->assertGreaterThan(0, $lr['db_bytes']);
        $this->assertNull($lr['error']);
        $this->assertSame('no website folder', $orphan['error']);
        exec('rm -rf ' . escapeshellarg($root));
    }

    /** @return array{0: string, 1: PDO} */
    private function onlineShop(): array
    {
        $dir = sys_get_temp_dir() . '/rpos-online-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $db = new PDO('sqlite:' . $dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE app_config (key TEXT PRIMARY KEY, value TEXT)');
        $db->exec("INSERT INTO app_config VALUES ('timezone', 'Asia/Manila')");

        return [$dir, $db];
    }

    private function onlineTables(PDO $db): void
    {
        $db->exec('CREATE TABLE sessions (id TEXT, data TEXT NOT NULL DEFAULT \'\', timestamp INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE rpos_devices (device_id INTEGER PRIMARY KEY, last_seen_at TEXT, revoked_at TEXT)');
        $db->exec('CREATE TABLE rpos_activity (activity_id INTEGER PRIMARY KEY, at TEXT NOT NULL, person_id INTEGER NOT NULL DEFAULT 0, device TEXT NOT NULL DEFAULT \'web\')');
        $db->exec('CREATE INDEX rpos_activity__at ON rpos_activity (at)');
        $db->exec('CREATE TABLE sales (sale_id INTEGER PRIMARY KEY, sale_time TEXT)');
    }

    public function testLastOnlineFromPersonSessionsOnly(): void
    {
        [$dir, $db] = $this->onlineShop();
        $this->onlineTables($db);
        $db->exec("INSERT INTO sessions VALUES ('a', 'person_id|i:3;', 1761300000), ('b', 'person_id|i:3;', 1761300600), ('c', 'person_id|i:3;', 0)");
        // anonymous session, newer: ignored
        $db->exec("INSERT INTO sessions VALUES ('d', 'csrf|s:5:\"abcde\";', 1761399999)");
        // 1761300600 = 2025-10-24 10:10:00 UTC = 18:10:00 in Manila
        $this->assertSame('2025-10-24 18:10:00', rpos_shops_last_online($db));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testDeviceLastSeenIsIgnored(): void
    {
        [$dir, $db] = $this->onlineShop();
        $this->onlineTables($db);
        $db->exec("INSERT INTO rpos_devices VALUES (1, '2026-11-01 08:00:00', NULL)");
        $this->assertNull(rpos_shops_last_online($db));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testSystemOnlyActivityIsNull(): void
    {
        [$dir, $db] = $this->onlineShop();
        $this->onlineTables($db);
        $db->exec("INSERT INTO rpos_activity (at, person_id, device) VALUES ('2026-12-01 10:00:00', 0, 'cli'), ('2026-12-02 10:00:00', 5, 'cli'), ('2026-12-03 10:00:00', 0, 'web')");
        $this->assertNull(rpos_shops_last_online($db));
        $db->exec("INSERT INTO rpos_activity (at, person_id, device) VALUES ('2026-11-30 09:00:00', 5, 'web')");
        $this->assertSame('2026-11-30 09:00:00', rpos_shops_last_online($db));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testLastOnlineIsTheNewestOfSessionActivityAndSale(): void
    {
        [$dir, $db] = $this->onlineShop();
        $this->onlineTables($db);
        $db->exec("INSERT INTO sessions VALUES ('a', 'person_id|i:3;', 1761300000)"); // 2025-10-24 18:00:00 Manila
        $db->exec("INSERT INTO rpos_activity (at, person_id, device) VALUES ('2025-10-24 19:30:00', 3, 'web'), ('2025-10-23 10:00:00', 3, 'web')");
        $this->assertSame('2025-10-24 19:30:00', rpos_shops_last_online($db));
        $db->exec("INSERT INTO sales VALUES (1, '2025-10-25 07:00:00')");
        $this->assertSame('2025-10-25 07:00:00', rpos_shops_last_online($db));
        $db->exec("INSERT INTO rpos_devices VALUES (1, '2025-10-26 07:00:00', NULL)");
        $this->assertSame('2025-10-25 07:00:00', rpos_shops_last_online($db));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testLastOnlineNullWithNoTablesOrRows(): void
    {
        [$dir, $db] = $this->onlineShop();
        $this->assertNull(rpos_shops_last_online($db));
        $this->onlineTables($db);
        $this->assertNull(rpos_shops_last_online($db));
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
